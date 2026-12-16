<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Domain\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use TYPO3\CMS\Core\Database\Connection;
use TYPO3\CMS\Core\Database\ConnectionPool;

/**
 * Reads and deletes stored form submissions (table tx_siteforms_submission). See README.md.
 */
final readonly class SubmissionRepository
{
    public const TABLE = 'tx_siteforms_submission';

    public function __construct(
        private ConnectionPool $connectionPool,
    ) {}

    /**
     * @param array{pid: int, site_identifier: string, form_identifier: string, form_persistence_identifier: string, form_label: string, page_uid: int, language_id: int, data: array<string, mixed>} $submission
     */
    public function add(array $submission): int
    {
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        $connection->insert(
            self::TABLE,
            [
                'pid' => $submission['pid'],
                'crdate' => time(),
                'site_identifier' => $submission['site_identifier'],
                'form_identifier' => $submission['form_identifier'],
                'form_persistence_identifier' => $submission['form_persistence_identifier'],
                'form_label' => $submission['form_label'],
                'page_uid' => $submission['page_uid'],
                'language_id' => $submission['language_id'],
                'data' => $submission['data'],
            ],
            [
                'pid' => Connection::PARAM_INT,
                'crdate' => Connection::PARAM_INT,
                'page_uid' => Connection::PARAM_INT,
                'language_id' => Connection::PARAM_INT,
            ]
        );
        return (int)$connection->lastInsertId();
    }

    /**
     * One entry per form of the site, the form with the most recent submission first.
     *
     * @return list<array{form_identifier: string, form_label: string, form_persistence_identifier: string, count: int, latest: int}>
     */
    public function findFormsByPid(int $pid): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $queryBuilder
            ->select('form_identifier')
            ->addSelectLiteral(
                'COUNT(*) AS ' . $queryBuilder->quoteIdentifier('count'),
                'MAX(' . $queryBuilder->quoteIdentifier('crdate') . ') AS ' . $queryBuilder->quoteIdentifier('latest'),
                'MAX(' . $queryBuilder->quoteIdentifier('uid') . ') AS ' . $queryBuilder->quoteIdentifier('latest_uid')
            )
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER)))
            ->groupBy('form_identifier')
            ->orderBy('latest', 'DESC')
            ->addOrderBy('latest_uid', 'DESC')
            ->executeQuery()
            ->fetchAllAssociative();
        if ($rows === []) {
            return [];
        }

        // Label and persistence identifier of the most recent submission per form
        $latest = $this->findMetadataByUids(array_map(static fn(array $row): int => (int)$row['latest_uid'], $rows));
        $forms = [];
        foreach ($rows as $row) {
            $meta = $latest[(int)$row['latest_uid']] ?? [];
            $forms[] = [
                'form_identifier' => (string)$row['form_identifier'],
                'form_label' => (string)($meta['form_label'] ?? ''),
                'form_persistence_identifier' => (string)($meta['form_persistence_identifier'] ?? ''),
                'count' => (int)$row['count'],
                'latest' => (int)$row['latest'],
            ];
        }
        return $forms;
    }

    /**
     * @return list<array<string, mixed>> newest first, with "data" decoded
     */
    public function findByForm(int $pid, string $formIdentifier, int $limit = 0, int $offset = 0): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder
            ->select('*')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER)),
                $queryBuilder->expr()->eq('form_identifier', $queryBuilder->createNamedParameter($formIdentifier))
            )
            ->orderBy('crdate', 'DESC')
            ->addOrderBy('uid', 'DESC');
        if ($limit > 0) {
            $queryBuilder->setMaxResults($limit)->setFirstResult($offset);
        }
        return array_map($this->decode(...), $queryBuilder->executeQuery()->fetchAllAssociative());
    }

    /**
     * Returns the submissions among $uids that belong to the given site root page and form.
     *
     * @param array<int> $uids
     * @return list<array<string, mixed>> newest first, with "data" decoded
     */
    public function findByUidsOfForm(int $pid, string $formIdentifier, array $uids): array
    {
        $rows = [];
        foreach (array_chunk(array_values($uids), 500) as $chunk) {
            $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
            $rows = array_merge($rows, $queryBuilder
                ->select('*')
                ->from(self::TABLE)
                ->where(
                    $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER)),
                    $queryBuilder->expr()->eq('form_identifier', $queryBuilder->createNamedParameter($formIdentifier)),
                    $queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($chunk, ArrayParameterType::INTEGER))
                )
                ->executeQuery()
                ->fetchAllAssociative());
        }
        usort($rows, static fn(array $a, array $b): int => [(int)$b['crdate'], (int)$b['uid']] <=> [(int)$a['crdate'], (int)$a['uid']]);
        return array_map($this->decode(...), $rows);
    }

    /**
     * @param array<int> $pids
     * @return list<array<string, mixed>> newest first, with "data" decoded
     */
    public function findLatest(array $pids, int $limit): array
    {
        if ($pids === []) {
            return [];
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $queryBuilder
            ->select('*')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter(array_values($pids), ArrayParameterType::INTEGER)))
            ->orderBy('crdate', 'DESC')
            ->addOrderBy('uid', 'DESC')
            ->setMaxResults($limit)
            ->executeQuery()
            ->fetchAllAssociative();
        return array_map($this->decode(...), $rows);
    }

    public function countByForm(int $pid, string $formIdentifier): int
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        return (int)$queryBuilder
            ->count('uid')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->eq('pid', $queryBuilder->createNamedParameter($pid, ParameterType::INTEGER)),
                $queryBuilder->expr()->eq('form_identifier', $queryBuilder->createNamedParameter($formIdentifier))
            )
            ->executeQuery()
            ->fetchOne();
    }

    /**
     * @return array<string, mixed>|null with "data" decoded
     */
    public function findByUid(int $uid): ?array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $row = $queryBuilder
            ->select('*')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->eq('uid', $queryBuilder->createNamedParameter($uid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAssociative();
        return $row === false ? null : $this->decode($row);
    }

    /**
     * @param array<int> $pids
     * @return list<array<string, mixed>> with "data" decoded
     */
    public function findOlderThan(array $pids, int $timestamp): array
    {
        if ($pids === []) {
            return [];
        }
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $queryBuilder
            ->select('uid', 'pid', 'data')
            ->from(self::TABLE)
            ->where(
                $queryBuilder->expr()->in('pid', $queryBuilder->createNamedParameter(array_values($pids), ArrayParameterType::INTEGER)),
                $queryBuilder->expr()->lt('crdate', $queryBuilder->createNamedParameter($timestamp, ParameterType::INTEGER))
            )
            ->executeQuery()
            ->fetchAllAssociative();
        return array_map($this->decode(...), $rows);
    }

    /**
     * @param array<int> $uids
     */
    public function deleteByUids(array $uids): int
    {
        $deleted = 0;
        $connection = $this->connectionPool->getConnectionForTable(self::TABLE);
        // Chunked to stay below the placeholder limits of the database platforms
        foreach (array_chunk(array_values($uids), 500) as $chunk) {
            $queryBuilder = $connection->createQueryBuilder();
            $deleted += (int)$queryBuilder
                ->delete(self::TABLE)
                ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter($chunk, ArrayParameterType::INTEGER)))
                ->executeStatement();
        }
        return $deleted;
    }

    /**
     * @param array<int> $uids
     * @return array<int, array{form_label: string, form_persistence_identifier: string}>
     */
    private function findMetadataByUids(array $uids): array
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $rows = $queryBuilder
            ->select('uid', 'form_label', 'form_persistence_identifier')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->in('uid', $queryBuilder->createNamedParameter(array_values($uids), ArrayParameterType::INTEGER)))
            ->executeQuery()
            ->fetchAllAssociative();
        $result = [];
        foreach ($rows as $row) {
            $result[(int)$row['uid']] = [
                'form_label' => (string)$row['form_label'],
                'form_persistence_identifier' => (string)$row['form_persistence_identifier'],
            ];
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decode(array $row): array
    {
        $data = json_decode((string)($row['data'] ?? ''), true);
        $row['data'] = is_array($data) ? $data : [];
        return $row;
    }
}
