<?php

declare(strict_types=1);

namespace Mignuti\Consent\Log;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Consent proof table tx_mignuticonsent_log (ext_tables.sql). Append-only from the frontend; rows are only
 * deleted after the retention period. Stores no IP address and no user agent.
 *
 * Hash chain (tamper evidence, as in the WordPress plugin): every row stores the hash of its predecessor
 * (prev_hash) and entry_hash = SHA-256(prev_hash | canonical row data). The first row of the table chains to an
 * anchor derived from the TYPO3 encryption key. Changing, inserting or deleting a row in the middle breaks the
 * chain from that row on (see verifyChain()). Deleting the oldest rows (retention) only shortens the chain.
 */
final class LogRepository
{
    public const TABLE = 'tx_mignuticonsent_log';
    public const ACTIONS = ['accept', 'reject', 'save', 'api', 'implied'];

    private const TYPES = [
        'site' => Connection::PARAM_STR,
        'consent_id' => Connection::PARAM_STR,
        'config_version' => Connection::PARAM_STR,
        'preferences' => Connection::PARAM_INT,
        'statistics' => Connection::PARAM_INT,
        'marketing' => Connection::PARAM_INT,
        'action' => Connection::PARAM_STR,
        'language' => Connection::PARAM_STR,
        'page' => Connection::PARAM_STR,
        'crdate' => Connection::PARAM_INT,
        'prev_hash' => Connection::PARAM_STR,
        'entry_hash' => Connection::PARAM_STR,
    ];

    /**
     * @param array{site: string, consent_id: string, config_version: string, preferences: int, statistics: int, marketing: int, action: string, language: string, page: string} $row
     */
    public function add(array $row): void
    {
        $row['crdate'] = time();
        $conn = $this->connection();
        $conn->beginTransaction();
        try {
            $qb = $conn->createQueryBuilder();
            $prev = (string) $this->one($qb->select('entry_hash')->from(self::TABLE)->orderBy('uid', 'DESC')->setMaxResults(1));
            $row['prev_hash'] = $prev !== '' ? $prev : self::anchor();
            $row['entry_hash'] = self::hash($row['prev_hash'], $row);
            $conn->insert(self::TABLE, $row, self::TYPES);
            $conn->commit();
        } catch (\Throwable $e) {
            $conn->rollBack();
            throw $e;
        }
    }

    /** Deletes the rows of one site (null = all sites) older than $days days. Returns the number of rows. */
    public function purge(?string $site, int $days): int
    {
        if ($days <= 0) {
            return 0;
        }
        $qb = $this->connection()->createQueryBuilder();
        $qb->delete(self::TABLE)->where(
            $qb->expr()->lt('crdate', $qb->createNamedParameter(time() - $days * 86400, Connection::PARAM_INT))
        );
        if ($site !== null) {
            $qb->andWhere($qb->expr()->eq('site', $qb->createNamedParameter($site)));
        }

        return (int) (\method_exists($qb, 'executeStatement') ? $qb->executeStatement() : $qb->execute());
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function find(string $consentId, int $limit): array
    {
        return $this->search(['id' => $consentId], max(1, min(1000, $limit)), 0);
    }

    /**
     * Filter keys: since (timestamp, 0 = all), action, id (hex prefix of the consent ID), site.
     *
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    public function search(array $filter, int $limit, int $offset): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->select('*')->from(self::TABLE)->orderBy('uid', 'DESC')->setMaxResults($limit)->setFirstResult($offset);
        $this->applyFilter($qb, $filter);

        return $this->all($qb);
    }

    /** @param array<string, mixed> $filter */
    public function count(array $filter): int
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->count('uid')->from(self::TABLE);
        $this->applyFilter($qb, $filter);

        return (int) $this->one($qb);
    }

    /**
     * Number of decisions per action since $since.
     *
     * @return array<string, int>
     */
    public function stats(int $since): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->select('action')->addSelectLiteral('COUNT(*) AS n')->from(self::TABLE)
            ->where($qb->expr()->gte('crdate', $qb->createNamedParameter($since, Connection::PARAM_INT)))
            ->groupBy('action');
        $out = array_fill_keys(self::ACTIONS, 0);
        foreach ($this->all($qb) as $r) {
            $out[(string) $r['action']] = (int) $r['n'];
        }

        return $out;
    }

    /**
     * Decisions per day and action since $since (server time zone), one entry per day up to today – also days
     * without decisions. Counted in PHP (crdate + action only), so it works the same on MySQL/MariaDB, PostgreSQL
     * and SQLite without date functions.
     *
     * @return array<string, array<string, int>> 'Y-m-d' => action => count
     */
    public function daily(int $since, ?int $now = null): array
    {
        $now ??= time();
        $out = [];
        for ($d = strtotime(date('Y-m-d', $since)); $d <= $now; $d = strtotime('+1 day', $d)) {
            $out[date('Y-m-d', $d)] = array_fill_keys(self::ACTIONS, 0);
        }
        $last = 0;
        do {
            $qb = $this->connection()->createQueryBuilder();
            $qb->select('uid', 'crdate', 'action')->from(self::TABLE)->orderBy('uid', 'ASC')->setMaxResults(5000)
                ->where(
                    $qb->expr()->gt('uid', $qb->createNamedParameter($last, Connection::PARAM_INT)),
                    $qb->expr()->gte('crdate', $qb->createNamedParameter($since, Connection::PARAM_INT))
                );
            $rows = $this->all($qb);
            foreach ($rows as $r) {
                $last = (int) $r['uid'];
                $day = date('Y-m-d', (int) $r['crdate']);
                $action = (string) $r['action'];
                if (isset($out[$day][$action])) {
                    ++$out[$day][$action];
                }
            }
        } while (\count($rows) === 5000);

        return $out;
    }

    /** @return list<string> */
    public function sites(): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->select('site')->from(self::TABLE)->groupBy('site')->orderBy('site');

        return array_map(static fn (array $r): string => (string) $r['site'], $this->all($qb));
    }

    /**
     * Calls $callback for every matching row (oldest first), in batches – for the CSV export.
     *
     * @param array<string, mixed> $filter
     */
    public function each(array $filter, callable $callback, int $max = 200000): int
    {
        $last = 0;
        $n = 0;
        do {
            $qb = $this->connection()->createQueryBuilder();
            $qb->select('*')->from(self::TABLE)->orderBy('uid', 'ASC')->setMaxResults(1000)
                ->where($qb->expr()->gt('uid', $qb->createNamedParameter($last, Connection::PARAM_INT)));
            $this->applyFilter($qb, $filter);
            $rows = $this->all($qb);
            foreach ($rows as $r) {
                $last = (int) $r['uid'];
                $callback($r);
                if (++$n >= $max) {
                    return $n;
                }
            }
        } while (\count($rows) === 1000);

        return $n;
    }

    /**
     * Verifies the hash chain over the whole table.
     *
     * @return array{ok: bool, checked: int, legacy: int, breakUid: int, shortened: bool, firstUid: int, firstDate: int}
     */
    public function verifyChain(): array
    {
        $result = ['ok' => true, 'checked' => 0, 'legacy' => 0, 'breakUid' => 0, 'shortened' => false, 'firstUid' => 0, 'firstDate' => 0];
        $expectedPrev = null; // null = next row starts (or restarts) the chain
        $first = true;
        $last = 0;
        do {
            $qb = $this->connection()->createQueryBuilder();
            $qb->select('*')->from(self::TABLE)->orderBy('uid', 'ASC')->setMaxResults(1000)
                ->where($qb->expr()->gt('uid', $qb->createNamedParameter($last, Connection::PARAM_INT)));
            $rows = $this->all($qb);
            foreach ($rows as $r) {
                $last = (int) $r['uid'];
                if ((string) ($r['entry_hash'] ?? '') === '') {
                    $result['legacy']++; // written before 0.99.0, cannot be checked
                    $expectedPrev = null;
                    continue;
                }
                if ($first) {
                    $first = false;
                    $result['firstUid'] = $last;
                    $result['firstDate'] = (int) $r['crdate'];
                    $result['shortened'] = !hash_equals(self::anchor(), (string) $r['prev_hash']);
                }
                $prevOk = $expectedPrev === null || hash_equals($expectedPrev, (string) $r['prev_hash']);
                $hashOk = hash_equals(self::hash((string) $r['prev_hash'], $r), (string) $r['entry_hash']);
                if (!$prevOk || !$hashOk) {
                    $result['ok'] = false;
                    $result['breakUid'] = $last;

                    return $result;
                }
                $expectedPrev = (string) $r['entry_hash'];
                $result['checked']++;
            }
        } while (\count($rows) === 1000);

        return $result;
    }

    /** @param array<string, mixed> $row */
    public static function hash(string $prev, array $row): string
    {
        $fields = ['crdate', 'site', 'consent_id', 'config_version', 'preferences', 'statistics', 'marketing', 'action', 'language', 'page'];
        $data = array_map(static fn (string $f): string => (string) ($row[$f] ?? ''), $fields);

        return hash('sha256', $prev . '|' . implode('|', $data));
    }

    public static function anchor(): string
    {
        return hash_hmac('sha256', 'mignuti_consent genesis', (string) ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? ''));
    }

    /** @param array<string, mixed> $f */
    private function applyFilter(QueryBuilder $qb, array $f): void
    {
        $since = (int) ($f['since'] ?? 0);
        if ($since > 0) {
            $qb->andWhere($qb->expr()->gte('crdate', $qb->createNamedParameter($since, Connection::PARAM_INT)));
        }
        $action = (string) ($f['action'] ?? '');
        if (\in_array($action, self::ACTIONS, true)) {
            $qb->andWhere($qb->expr()->eq('action', $qb->createNamedParameter($action)));
        }
        $id = strtolower((string) ($f['id'] ?? ''));
        if ($id !== '' && preg_match('/^[a-f0-9]{1,32}$/', $id) === 1) {
            $qb->andWhere($qb->expr()->like('consent_id', $qb->createNamedParameter($id . '%')));
        }
        $site = (string) ($f['site'] ?? '');
        if ($site !== '') {
            $qb->andWhere($qb->expr()->eq('site', $qb->createNamedParameter($site)));
        }
    }

    /** @return list<array<string, mixed>> */
    private function all(QueryBuilder $qb): array
    {
        $result = \method_exists($qb, 'executeQuery') ? $qb->executeQuery() : $qb->execute();

        return $result->fetchAllAssociative();
    }

    private function one(QueryBuilder $qb): mixed
    {
        $result = \method_exists($qb, 'executeQuery') ? $qb->executeQuery() : $qb->execute();

        return $result->fetchOne();
    }

    private function connection(): Connection
    {
        return GeneralUtility::makeInstance(ConnectionPool::class)->getConnectionForTable(self::TABLE);
    }
}
