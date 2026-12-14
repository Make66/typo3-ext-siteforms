<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Service;

use Doctrine\DBAL\ArrayParameterType;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Lightweight reads on form_definition (metadata only, never the configuration JSON).
 */
final readonly class FormDefinitionLookup
{
    private const TABLE = 'form_definition';

    public function __construct(
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * @param array<int> $uids
     * @return array<int, int> uid => pid
     */
    public function getPidsByUid(array $uids): array
    {
        $uids = array_values(array_unique(array_filter(array_map('intval', $uids), static fn(int $uid) => $uid > 0)));
        if ($uids === []) {
            return [];
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $queryBuilder
            ->select('uid', 'pid')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($uids, ArrayParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAllAssociative();
        $pids = [];
        foreach ($rows as $row) {
            $pids[(int)$row['uid']] = (int)$row['pid'];
        }
        return $pids;
    }

    /**
     * @return array{uid: int, pid: int, identifier: string}|null
     */
    public function findMetadata(int $uid): ?array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $row = $queryBuilder
            ->select('uid', 'pid', 'identifier')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, \Doctrine\DBAL\ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAssociative();
        if ($row === false) {
            return null;
        }
        return ['uid' => (int)$row['uid'], 'pid' => (int)$row['pid'], 'identifier' => (string)$row['identifier']];
    }
}
