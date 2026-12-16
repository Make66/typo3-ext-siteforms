<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Service;

use Doctrine\DBAL\ParameterType;
use Psr\Log\LoggerInterface;
use Taketool\Siteforms\Domain\Repository\SubmissionRepository;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Resource\Folder;
use TYPO3\CMS\Core\Resource\ResourceFactory;

/**
 * Deletes stored submissions and their uploaded files. Used by the module and by siteforms:cleanup.
 * See README.md.
 */
final readonly class SubmissionCleanupService
{
    public const ALLOWED_DAYS = [30, 60, 90];

    public function __construct(
        private SubmissionRepository $submissionRepository,
        private ResourceFactory $resourceFactory,
        private ConnectionPool $connectionPool,
        private LoggerInterface $logger,
    ) {}

    public static function isAllowedDays(int $days): bool
    {
        return in_array($days, self::ALLOWED_DAYS, true);
    }

    /**
     * Deletes the submissions on the given storage pids that are older than $days days.
     *
     * @param array<int> $pids
     */
    public function purge(array $pids, int $days, bool $dryRun = false): CleanupResult
    {
        if (!self::isAllowedDays($days)) {
            throw new \InvalidArgumentException(
                sprintf('Retention must be one of %s days, %d given.', implode('/', self::ALLOWED_DAYS), $days),
                1797240201
            );
        }
        $threshold = (new \DateTimeImmutable('today'))->modify('-' . $days . ' days')->getTimestamp();
        return $this->deleteSubmissions($this->submissionRepository->findOlderThan($pids, $threshold), $dryRun);
    }

    public function deleteSubmission(int $uid): CleanupResult
    {
        $submission = $this->submissionRepository->findByUid($uid);
        return $this->deleteSubmissions($submission === null ? [] : [$submission], false);
    }

    /**
     * Deletes already loaded submissions (rows with decoded "data") and their uploaded files.
     *
     * @param list<array<string, mixed>> $submissions
     */
    public function deleteRows(array $submissions): CleanupResult
    {
        return $this->deleteSubmissions($submissions, false);
    }

    /**
     * @param list<array<string, mixed>> $submissions rows with decoded "data"
     */
    private function deleteSubmissions(array $submissions, bool $dryRun): CleanupResult
    {
        $fileUids = [];
        foreach ($submissions as $submission) {
            foreach ($this->extractFileUids($submission['data'] ?? []) as $fileUid) {
                $fileUids[$fileUid] = (int)$submission['uid'];
            }
        }
        if ($dryRun) {
            return new CleanupResult(count($submissions), count($fileUids), 0);
        }

        $deletedFiles = 0;
        $failedFiles = 0;
        foreach ($fileUids as $fileUid => $submissionUid) {
            if ($this->deleteFile($fileUid, $submissionUid)) {
                $deletedFiles++;
            } else {
                $failedFiles++;
            }
        }
        $deleted = $this->submissionRepository->deleteByUids(array_map(static fn(array $row): int => (int)$row['uid'], $submissions));
        return new CleanupResult($deleted, $deletedFiles, $failedFiles);
    }

    /**
     * @param array<string, mixed> $data
     * @return list<int>
     */
    private function extractFileUids(array $data): array
    {
        $uids = [];
        foreach ((array)($data['fields'] ?? []) as $field) {
            foreach ((array)($field['files'] ?? []) as $file) {
                $uid = (int)($file['uid'] ?? 0);
                if ($uid > 0) {
                    $uids[] = $uid;
                }
            }
        }
        return $uids;
    }

    /**
     * @return bool false if the file could not be deleted; true if deleted, already gone or still in use
     */
    private function deleteFile(int $fileUid, int $submissionUid): bool
    {
        try {
            $file = $this->resourceFactory->getFileObject($fileUid);
        } catch (FileDoesNotExistException) {
            return true;
        }
        if ($file->isDeleted() || !$file->exists()) {
            return true;
        }
        if ($this->isReferenced($fileUid)) {
            $this->logger->info('Uploaded file {file} of form submission {submission} is still referenced and was kept.', [
                'file' => $file->getCombinedIdentifier(),
                'submission' => $submissionUid,
            ]);
            return true;
        }
        try {
            $folder = $file->getParentFolder();
            $file->delete();
            $this->deleteEmptyUploadFolder($folder);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('Could not delete uploaded file {file} of form submission {submission}: {message}', [
                'file' => $file->getCombinedIdentifier(),
                'submission' => $submissionUid,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
            return false;
        }
    }

    private function isReferenced(int $fileUid): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable('sys_file_reference');
        return (int)$queryBuilder
            ->count('uid')
            ->from('sys_file_reference')
            ->where($queryBuilder->expr()->eq('uid_local', $queryBuilder->createNamedParameter($fileUid, ParameterType::INTEGER)))
            ->executeQuery()
            ->fetchOne() > 0;
    }

    /**
     * Only folders created by EXT:form for one upload session ("form_<hash>").
     */
    private function deleteEmptyUploadFolder(Folder $folder): void
    {
        if (!str_starts_with($folder->getName(), 'form_')) {
            return;
        }
        try {
            if ($folder->getFileCount() === 0 && $folder->getStorage()->countFoldersInFolder($folder) === 0) {
                $folder->delete();
            }
        } catch (\Throwable $e) {
            $this->logger->warning('Could not delete empty upload folder {folder}: {message}', [
                'folder' => $folder->getCombinedIdentifier(),
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
        }
    }
}
