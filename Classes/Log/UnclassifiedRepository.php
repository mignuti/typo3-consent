<?php

declare(strict_types=1);

namespace Mignuti\Consent\Log;

use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Database\Query\QueryBuilder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Names of cookies and storage items that browsers found on the site but that no configured service declares
 * (table tx_mignuticonsent_unclassified). Only name, type, dates and a counter – no values, no IP address.
 */
final class UnclassifiedRepository
{
    public const TABLE = 'tx_mignuticonsent_unclassified';
    public const NEW = 0;
    public const ASSIGNED = 1;
    public const IGNORED = 2;
    /** Upper limit of rows per site, so a flood of invented names cannot fill the table. */
    public const MAX_PER_SITE = 500;

    /**
     * Records reported names: known rows get last_seen/hits updated, new ones are inserted while the site has fewer
     * than MAX_PER_SITE rows. Returns the number of inserted rows.
     *
     * @param list<array{0: string, 1: string}> $names [name, type c|l|s]
     */
    public function report(string $site, array $names): int
    {
        if ($names === []) {
            return 0;
        }
        $conn = $this->connection();
        $now = time();
        $inserted = 0;
        $count = $this->countSite($site);
        foreach ($names as [$name, $type]) {
            $qb = $conn->createQueryBuilder();
            $qb->select('uid')->from(self::TABLE)->where(
                $qb->expr()->eq('site', $qb->createNamedParameter($site)),
                $qb->expr()->eq('name', $qb->createNamedParameter($name)),
                $qb->expr()->eq('type', $qb->createNamedParameter($type))
            )->setMaxResults(1);
            $uid = (int) $this->one($qb);
            if ($uid > 0) {
                $u = $conn->createQueryBuilder();
                $u->update(self::TABLE)
                    ->set('last_seen', $now, true, Connection::PARAM_INT)
                    ->set('hits', 'hits + 1', false)
                    ->where($u->expr()->eq('uid', $u->createNamedParameter($uid, Connection::PARAM_INT)));
                \method_exists($u, 'executeStatement') ? $u->executeStatement() : $u->execute();
                continue;
            }
            if ($count >= self::MAX_PER_SITE) {
                continue;
            }
            $conn->insert(self::TABLE, [
                'site' => $site, 'name' => $name, 'type' => $type, 'first_seen' => $now, 'last_seen' => $now,
                'hits' => 1, 'status' => self::NEW, 'service' => '',
            ], [Connection::PARAM_STR, Connection::PARAM_STR, Connection::PARAM_STR, Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_INT, Connection::PARAM_STR]);
            $count++;
            $inserted++;
        }

        return $inserted;
    }

    /**
     * Rows for the backend module (newest report first). $status null = all.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?int $status = null, int $limit = 200): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->select('*')->from(self::TABLE)->orderBy('status', 'ASC')->addOrderBy('last_seen', 'DESC')->setMaxResults($limit);
        if ($status !== null) {
            $qb->where($qb->expr()->eq('status', $qb->createNamedParameter($status, Connection::PARAM_INT)));
        }

        return $this->all($qb);
    }

    /**
     * Assigned and ignored rows of one site (for the dialog data).
     *
     * @return list<array<string, mixed>>
     */
    public function decided(string $site): array
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->select('name', 'type', 'status', 'service')->from(self::TABLE)->where(
            $qb->expr()->eq('site', $qb->createNamedParameter($site)),
            $qb->expr()->gt('status', $qb->createNamedParameter(self::NEW, Connection::PARAM_INT))
        )->orderBy('name')->setMaxResults(self::MAX_PER_SITE);

        return $this->all($qb);
    }

    public function setStatus(int $uid, int $status, string $service = ''): void
    {
        $this->connection()->update(self::TABLE, ['status' => $status, 'service' => $status === self::ASSIGNED ? $service : ''], ['uid' => $uid]);
    }

    public function delete(int $uid): void
    {
        $this->connection()->delete(self::TABLE, ['uid' => $uid]);
    }

    public function countNew(): int
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->count('uid')->from(self::TABLE)->where($qb->expr()->eq('status', $qb->createNamedParameter(self::NEW, Connection::PARAM_INT)));

        return (int) $this->one($qb);
    }

    private function countSite(string $site): int
    {
        $qb = $this->connection()->createQueryBuilder();
        $qb->count('uid')->from(self::TABLE)->where($qb->expr()->eq('site', $qb->createNamedParameter($site)));

        return (int) $this->one($qb);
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
