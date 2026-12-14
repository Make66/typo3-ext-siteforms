<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Service;

/**
 * Counts of a submission cleanup. In a dry run, the counts are what would be deleted.
 */
final readonly class CleanupResult
{
    public function __construct(
        public int $submissions,
        public int $files,
        public int $failedFiles,
    ) {}

    public function add(self $other): self
    {
        return new self(
            $this->submissions + $other->submissions,
            $this->files + $other->files,
            $this->failedFiles + $other->failedFiles,
        );
    }
}
