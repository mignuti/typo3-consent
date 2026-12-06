<?php

declare(strict_types=1);

namespace Mignuti\Consent\Command;

use Mignuti\Consent\Frontend\Renderer;
use Mignuti\Consent\Log\LogRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * vendor/bin/typo3 mignuti-consent:cleanup – deletes consent log rows older than the retention period of
 * their site (site setting plugin.tx_mignuticonsent.logRetentionDays, default 1095 days, 0 = keep).
 * Schedulable: Scheduler → "Execute console commands".
 */
final class CleanupCommand extends Command
{
    protected function configure(): void
    {
        $this->setDescription('Mignuti Consent: delete consent log entries older than the retention period');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $repo = GeneralUtility::makeInstance(LogRepository::class);
        $total = 0;
        foreach (GeneralUtility::makeInstance(SiteFinder::class)->getAllSites() as $site) {
            $days = 1095;
            try {
                $v = $site->getSettings()->get(Renderer::PREFIX . 'logRetentionDays');
                if (is_numeric($v)) {
                    $days = max(0, (int) $v);
                }
            } catch (\Throwable $e) {
            }
            $n = $repo->purge($site->getIdentifier(), $days);
            $total += $n;
            $output->writeln(sprintf('%s: %d entries deleted (retention %s)', $site->getIdentifier(), $n, $days > 0 ? $days . ' days' : 'unlimited'));
        }
        $output->writeln('Total: ' . $total);

        return 0;
    }
}
