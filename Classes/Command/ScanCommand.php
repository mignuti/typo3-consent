<?php

declare(strict_types=1);

namespace Mignuti\Consent\Command;

use Mignuti\Consent\Scan\Scanner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Mail\MailMessage;
use TYPO3\CMS\Core\Mail\Mailer;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * vendor/bin/typo3 mignuti-consent:scan [site] [--apply] [--mail=a@example.org,b@example.org] – fetches up to 40
 * pages of a site (own host only), lists the catalog services found and other third-party hosts. The result
 * (with its time) also appears in the backend module. --apply adds all found services to the setting "services"
 * (catalog category). --mail sends a short text report (new services, unknown hosts, pages) with the TYPO3 mailer.
 * Schedulable (Scheduler → "Execute console commands").
 */
final class ScanCommand extends Command
{
    protected function configure(): void
    {
        $this->setDescription('Mignuti Consent: scan the pages of a site for third-party services');
        $this->addArgument('site', InputArgument::OPTIONAL, 'Site identifier (default: all sites)');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Add the services found to the setting "services"');
        $this->addOption('mail', null, InputOption::VALUE_REQUIRED, 'Send a short report to these addresses (comma separated)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $scanner = GeneralUtility::makeInstance(Scanner::class);
        $wanted = (string) ($input->getArgument('site') ?? '');
        $rc = 0;
        $to = [];
        $mailOption = (string) ($input->getOption('mail') ?? '');
        if ($mailOption !== '') {
            foreach (array_filter(array_map('trim', explode(',', $mailOption))) as $address) {
                if (filter_var($address, \FILTER_VALIDATE_EMAIL) === false) {
                    $output->writeln(sprintf('<error>--mail: invalid address "%s"</error>', $address));

                    return 1;
                }
                $to[] = $address;
            }
        }
        $report = [];
        $de = false;
        foreach (GeneralUtility::makeInstance(SiteFinder::class)->getAllSites() as $site) {
            $id = $site->getIdentifier();
            if ($wanted !== '' && $wanted !== $id) {
                continue;
            }
            $locale = $site->getDefaultLanguage()->getLocale();
            $de = $de || str_starts_with(strtolower(\is_object($locale) && method_exists($locale, 'getLanguageCode') ? (string) $locale->getLanguageCode() : (string) $locale), 'de');
            $state = $scanner->run($id);
            if (($state['error'] ?? '') === 'base') {
                $output->writeln(sprintf('<error>%s: the site base has no host – the scan needs an absolute base URL.</error>', $id));
                $report[] = [$id, null, [], [], ''];
                $rc = 1;
                continue;
            }
            $output->writeln(sprintf('%s: %d pages scanned, %d not reachable', $id, (int) $state['scanned'], (int) $state['failed']));
            if (Scanner::needsAuth($state)) {
                $output->writeln('<comment>  some pages answered 401/403 (login, e.g. Basic Auth) – they could not be checked</comment>');
            }
            if ((int) $state['scanned'] === 0) {
                $rc = 1; // nothing could be checked
            }
            $new = [];
            $newNames = [];
            foreach ($scanner->suggestions($id) as $s) {
                $output->writeln(sprintf('  service  %-28s %-12s %s (%d pages)', $s['name'], $s['category'], $s['active'] ? 'configured' : 'NEW', $s['count']));
                if (!$s['active']) {
                    $new[] = $s['key'];
                    $newNames[] = [$s['name'], $s['category'], (int) $s['count'], $s['firstPage']];
                }
            }
            $hosts = [];
            foreach ((array) ($state['hosts'] ?? []) as $host => $r) {
                $output->writeln(sprintf('  host     %-28s %s (%d pages)', $host, $r['label'] !== '' ? $r['label'] : '-', $r['count']));
                $hosts[] = [(string) $host, (string) $r['label'], (int) $r['count'], (string) ($r['pages'][0] ?? '')];
            }
            $applied = '';
            if ($input->getOption('apply') && $new !== []) {
                $where = $scanner->apply($id, $new, []);
                $applied = implode(', ', $new);
                $output->writeln(sprintf('  added to the setting "services" (%s): %s', $where !== '' ? $where : 'nothing', $applied));
            }
            $report[] = [$id, $state, $newNames, $hosts, $applied];
        }
        if ($to !== []) {
            $texts = array_map(static fn (array $r): string => self::siteReport($de ? 'de' : 'en', ...$r), $report);
            $rc = $this->mail($to, $texts, $de ? 'de' : 'en', $output) ? $rc : 1;
        }

        return $rc;
    }

    private const T = [
        'de' => [
            'auth' => 'Achtung: Seiten verlangten eine Anmeldung (HTTP 401/403, z. B. Basic Auth) und konnten nicht geprüft werden.',
            'nobase' => 'Site %s: nicht geprüft – die Basis-URL der Site hat keinen Host (absolute URL nötig).',
            'head' => 'Site %s: %d Seiten geprüft, %d nicht erreichbar.',
            'new' => 'Gefundene Dienste, die noch nicht eingetragen sind (%d):',
            'newNone' => 'Gefundene Dienste, die noch nicht eingetragen sind: keine.',
            'svc' => '  - %s (%s), auf %d Seiten, z. B. %s',
            'applied' => '  → in die Einstellung „services“ übernommen: %s',
            'hosts' => 'Weitere Drittanbieter-Hosts (nicht im Katalog, %d):',
            'hostsNone' => 'Weitere Drittanbieter-Hosts: keine.',
            'host' => '  - %s%s, auf %d Seiten, z. B. %s',
            'probably' => ' (vermutlich %s)',
            'title' => 'Mignuti Consent – Website-Prüfung vom %s',
            'footer' => 'Details und Übernahme der Dienste: TYPO3-Backend → System → Mignuti Consent → Website-Prüfung.',
            'subject' => 'Mignuti Consent: Website-Prüfung %s',
        ],
        'en' => [
            'auth' => 'Note: pages asked for a login (HTTP 401/403, e.g. Basic Auth) and could not be checked.',
            'nobase' => 'Site %s: not scanned – the site base has no host (absolute base URL needed).',
            'head' => 'Site %s: %d pages scanned, %d not reachable.',
            'new' => 'Services found that are not configured yet (%d):',
            'newNone' => 'Services found that are not configured yet: none.',
            'svc' => '  - %s (%s), on %d pages, e.g. %s',
            'applied' => '  → added to the setting "services": %s',
            'hosts' => 'Other third-party hosts (not in the catalog, %d):',
            'hostsNone' => 'Other third-party hosts: none.',
            'host' => '  - %s%s, on %d pages, e.g. %s',
            'probably' => ' (probably %s)',
            'title' => 'Mignuti Consent – site scan of %s',
            'footer' => 'Details and taking over services: TYPO3 backend → System → Mignuti Consent → Site scan.',
            'subject' => 'Mignuti Consent: site scan %s',
        ],
    ];

    /**
     * Text of one site for the mail report (pure function).
     *
     * @param array<string, mixed>|null                     $state null = not scanned (no host)
     * @param list<array{0: string, 1: string, 2: int, 3: string}> $newServices
     * @param list<array{0: string, 1: string, 2: int, 3: string}> $hosts
     */
    public static function siteReport(string $lang, string $id, ?array $state, array $newServices, array $hosts, string $applied): string
    {
        $t = self::T[$lang] ?? self::T['en'];
        if ($state === null) {
            return sprintf($t['nobase'], $id);
        }
        $lines = [sprintf($t['head'], $id, (int) ($state['scanned'] ?? 0), (int) ($state['failed'] ?? 0))];
        if (Scanner::needsAuth($state)) {
            $lines[] = $t['auth'];
        }
        $lines[] = '';
        $lines[] = $newServices !== [] ? sprintf($t['new'], \count($newServices)) : $t['newNone'];
        foreach ($newServices as [$name, $cat, $count, $page]) {
            $lines[] = sprintf($t['svc'], $name, $cat, $count, $page);
        }
        if ($applied !== '') {
            $lines[] = sprintf($t['applied'], $applied);
        }
        $lines[] = '';
        $lines[] = $hosts !== [] ? sprintf($t['hosts'], \count($hosts)) : $t['hostsNone'];
        foreach ($hosts as [$host, $label, $count, $page]) {
            $lines[] = sprintf($t['host'], $host, $label !== '' ? sprintf($t['probably'], $label) : '', $count, $page);
        }

        return implode("\n", $lines);
    }

    /**
     * @param list<string> $to
     * @param list<string> $report
     */
    private function mail(array $to, array $report, string $lang, OutputInterface $output): bool
    {
        $t = self::T[$lang] ?? self::T['en'];
        $from = trim((string) ($GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] ?? ''));
        if ($from === '' || filter_var($from, \FILTER_VALIDATE_EMAIL) === false) {
            $output->writeln('<error>Report not sent: no sender – set $GLOBALS[\'TYPO3_CONF_VARS\'][\'MAIL\'][\'defaultMailFromAddress\'] (Admin Tools → Settings → Configure Installation-Wide Options → MAIL).</error>');

            return false;
        }
        $name = trim((string) ($GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromName'] ?? ''));
        $body = sprintf($t['title'], date('Y-m-d H:i')) . "\n\n" . implode("\n\n", $report) . "\n\n" . $t['footer'] . "\n";
        try {
            $message = GeneralUtility::makeInstance(MailMessage::class);
            $message->from($name !== '' ? new \Symfony\Component\Mime\Address($from, $name) : $from)
                ->to(...$to)
                ->subject(sprintf($t['subject'], date('Y-m-d')))
                ->text($body);
            GeneralUtility::makeInstance(Mailer::class)->send($message);
        } catch (\Throwable $e) {
            $output->writeln('<error>Report not sent: ' . $e->getMessage() . '</error>');

            return false;
        }
        $output->writeln('Report sent to ' . implode(', ', $to));

        return true;
    }
}
