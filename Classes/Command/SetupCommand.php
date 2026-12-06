<?php

declare(strict_types=1);

namespace Mignuti\Consent\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Schema\SchemaMigrator;
use TYPO3\CMS\Core\Database\Schema\SqlReader;
use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * vendor/bin/typo3 mignuti-consent:setup – creates the tables of this extension (ext_tables.sql) and adds missing
 * columns. Only CREATE TABLE / ADD COLUMN for tx_mignuticonsent_* – never changes or drops anything, other tables
 * are not touched. Schedulable, so editors without SSH or system-maintainer rights can run it once via
 * Scheduler → "Execute console commands" (core's extension:setup is not schedulable). Safe to run repeatedly.
 */
final class SetupCommand extends Command
{
    private const PREFIX = 'tx_mignuticonsent_';

    public function __construct(
        private readonly SqlReader $sqlReader,
        private readonly SchemaMigrator $schemaMigrator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Mignuti Consent: create the database tables of this extension (only tx_mignuticonsent_*, nothing is changed or dropped)')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what is missing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $file = ExtensionManagementUtility::extPath('mignuti_consent') . 'ext_tables.sql';
        $sql = is_file($file) ? (string) file_get_contents($file) : '';
        $statements = array_values(array_filter(
            $this->sqlReader->getCreateTableStatementArray($sql),
            static fn (string $s): bool => (bool) preg_match('/^\s*CREATE\s+TABLE\s+`?' . self::PREFIX . '\w+/i', $s)
        ));
        if ($statements === []) {
            $output->writeln('<error>No table definitions found in ' . $file . '</error>');
            return 1;
        }

        $wanted = [];
        foreach ($statements as $s) {
            if (preg_match('/^\s*CREATE\s+TABLE\s+`?(\w+)/i', $s, $m)) {
                $wanted[] = $m[1];
            }
        }
        $before = $this->existing($wanted);

        // Only additions: CREATE TABLE and ADD COLUMN/INDEX for the statements above.
        $suggestions = $this->schemaMigrator->getUpdateSuggestions($statements);
        $todo = [];
        foreach ($suggestions as $connectionSuggestions) {
            foreach (['create_table', 'add'] as $key) {
                foreach ($connectionSuggestions[$key] ?? [] as $hash => $statement) {
                    if (stripos($statement, self::PREFIX) !== false) {
                        $todo[$hash] = $statement;
                    }
                }
            }
        }

        if ($todo === []) {
            $output->writeln('Nothing to do: ' . implode(', ', $wanted) . ' are up to date.');
            return 0;
        }
        foreach ($todo as $statement) {
            $output->writeln(($input->getOption('dry-run') ? '[dry-run] ' : '') . $statement);
        }
        if ($input->getOption('dry-run')) {
            return 0;
        }

        $errors = $this->schemaMigrator->migrate($statements, array_fill_keys(array_keys($todo), true));
        foreach ($errors as $statement => $message) {
            $output->writeln('<error>' . $message . '</error>');
        }
        $after = $this->existing($wanted);
        foreach ($wanted as $table) {
            $touched = (bool) array_filter($todo, static fn (string $s): bool => (bool) preg_match('/\b' . $table . '\b/', $s));
            $state = !in_array($table, $after, true) ? 'MISSING' : (!in_array($table, $before, true) ? 'created' : ($touched ? 'updated' : 'up to date'));
            $output->writeln(sprintf('%s: %s', $table, $state));
        }

        return $errors === [] && count($after) === count($wanted) ? 0 : 1;
    }

    /**
     * @param list<string> $tables
     * @return list<string>
     */
    private function existing(array $tables): array
    {
        $pool = GeneralUtility::makeInstance(ConnectionPool::class);
        $found = [];
        foreach ($tables as $table) {
            $connection = $pool->getConnectionForTable($table);
            // DBAL 3/4 (TYPO3 12–14) vs. DBAL 2.13 (TYPO3 11)
            $sm = method_exists($connection, 'createSchemaManager') ? $connection->createSchemaManager() : $connection->getSchemaManager();
            if ($sm->tablesExist([$table])) {
                $found[] = $table;
            }
        }
        return $found;
    }
}
