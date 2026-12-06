<?php

declare(strict_types=1);

namespace Mignuti\Consent\Command;

use Mignuti\Consent\Import\Importer;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * vendor/bin/typo3 mignuti-consent:import <site> --cookiebot=<cbid> | --sg [--apply] [--texts] [--color]
 * Shows what would be imported from Cookiebot (public configuration of the domain group, fetched on the server)
 * or sg_cookie_optin (its tables); --apply writes it like the site scan (site settings or constants).
 * The other tool is never changed.
 *
 * @license GPL-2.0-or-later
 */
final class ImportCommand extends Command
{
    protected function configure(): void
    {
        $this->setDescription('Mignuti Consent: import services from Cookiebot or sg_cookie_optin');
        $this->addArgument('site', InputArgument::REQUIRED, 'Site identifier');
        $this->addOption('cookiebot', null, InputOption::VALUE_REQUIRED, 'Cookiebot domain group ID (cbid)');
        $this->addOption('referer', null, InputOption::VALUE_REQUIRED, 'Domain registered in the Cookiebot domain group (default: host of the site)');
        $this->addOption('cookiebot-file', null, InputOption::VALUE_REQUIRED, 'Read the Cookiebot configuration (cc.js) from a file instead');
        $this->addOption('sg', null, InputOption::VALUE_NONE, 'Import from sg_cookie_optin');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Write all services shown');
        $this->addOption('texts', null, InputOption::VALUE_NONE, 'With --apply: also take over banner title and text');
        $this->addOption('color', null, InputOption::VALUE_NONE, 'With --apply: also take over the accent colour');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $siteId = (string) $input->getArgument('site');
        $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByIdentifier($siteId);
        $importer = GeneralUtility::makeInstance(Importer::class);
        try {
            if ($input->getOption('sg')) {
                $source = 'sg_cookie_optin';
                $data = $importer->readSg($site->getRootPageId());
            } elseif ((string) $input->getOption('cookiebot-file') !== '') {
                $source = 'cookiebot';
                $data = Importer::parseCookiebot((string) file_get_contents((string) $input->getOption('cookiebot-file')));
            } elseif ((string) $input->getOption('cookiebot') !== '') {
                $source = 'cookiebot';
                $referer = (string) ($input->getOption('referer') ?: $site->getBase()->getHost());
                $data = Importer::parseCookiebot($importer->fetchCookiebot((string) $input->getOption('cookiebot'), $referer));
            } else {
                $output->writeln('<error>Give --cookiebot=<cbid>, --cookiebot-file=<cc.js> or --sg.</error>');

                return 1;
            }
        } catch (\Throwable $e) {
            $output->writeln('<error>Reading failed: ' . $e->getMessage() . '</error>');

            return 1;
        }
        $preview = $importer->preview($siteId, $source, $data);
        if ($preview['rows'] === [] && $data['title'] === '' && $data['color'] === '') {
            $output->writeln('No services found.');

            return 0;
        }
        foreach ($preview['rows'] as $row) {
            $output->writeln(sprintf('  %-32s %-12s %3d cookies  → %s', mb_substr($row['name'], 0, 32), $row['category'], $row['cookies'], $row['key'] !== '' ? 'catalog: ' . $row['key'] : 'own service'));
        }
        if ($data['title'] !== '' || $data['color'] !== '') {
            $output->writeln(sprintf('  banner title "%s", accent colour %s', mb_substr($data['title'], 0, 60), $data['color'] !== '' ? $data['color'] : '-'));
        }
        if ($input->getOption('apply')) {
            $res = $importer->apply($siteId, array_column($preview['rows'], 'i'), (bool) $input->getOption('texts'), (bool) $input->getOption('color'));
            $output->writeln(sprintf('Imported %d catalog services and %d own services (%s).', $res['catalog'], $res['custom'], $res['where'] !== '' ? $res['where'] : 'nothing written'));
        } else {
            $output->writeln('Preview only – add --apply to write it.');
        }

        return 0;
    }
}
