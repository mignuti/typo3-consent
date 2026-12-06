<?php

declare(strict_types=1);

namespace Mignuti\Consent\Command;

use Mignuti\Consent\Log\LogRepository;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * vendor/bin/typo3 mignuti-consent:show [<consent-id>] [--limit=20] – lists consent log entries, e.g. to answer
 * a visitor's request for proof (the visitor finds the ID in the settings dialog).
 */
final class ShowCommand extends Command
{
    protected function configure(): void
    {
        $this->setDescription('Mignuti Consent: show consent log entries (optionally of one consent ID)')
            ->addArgument('consent-id', InputArgument::OPTIONAL, 'Consent ID (32 hex characters)', '')
            ->addOption('limit', 'l', InputOption::VALUE_REQUIRED, 'Maximum number of rows', '20');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = strtolower(trim((string) $input->getArgument('consent-id')));
        $rows = GeneralUtility::makeInstance(LogRepository::class)->find($id, (int) $input->getOption('limit'));
        $table = new Table($output);
        $table->setHeaders(['time (UTC)', 'site', 'consent id', 'version', 'pref', 'stat', 'mkt', 'action', 'lang', 'page']);
        foreach ($rows as $r) {
            $table->addRow([gmdate('Y-m-d H:i:s', (int) $r['crdate']), $r['site'], $r['consent_id'], $r['config_version'],
                $r['preferences'], $r['statistics'], $r['marketing'], $r['action'], $r['language'], $r['page']]);
        }
        $table->render();

        return 0;
    }
}
