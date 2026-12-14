<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taketool\Siteforms\Service\SiteStorageResolver;
use Taketool\Siteforms\Service\SubmissionCleanupService;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;

#[AsCommand(
    name: 'siteforms:cleanup',
    description: 'Deletes stored form submissions (and their uploaded files) older than 30, 60 or 90 days, for all or the given sites.',
)]
final class CleanupSubmissionsCommand extends Command
{
    public function __construct(
        private readonly SubmissionCleanupService $cleanupService,
        private readonly SiteStorageResolver $siteStorageResolver,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption(
                'days',
                'd',
                InputOption::VALUE_REQUIRED,
                'Delete submissions older than this many days: ' . implode(', ', SubmissionCleanupService::ALLOWED_DAYS)
            )
            ->addOption(
                'sites',
                's',
                InputOption::VALUE_REQUIRED,
                'Comma-separated site identifiers (folder names in config/sites/). Empty: all sites.',
                ''
            )
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only count what would be deleted');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = (int)$input->getOption('days');
        if (!SubmissionCleanupService::isAllowedDays($days)) {
            $io->error(sprintf('--days must be one of %s.', implode(', ', SubmissionCleanupService::ALLOWED_DAYS)));
            return Command::INVALID;
        }

        $sites = $this->resolveSites((string)$input->getOption('sites'), $io);
        if ($sites === null) {
            return Command::INVALID;
        }

        $dryRun = (bool)$input->getOption('dry-run');
        $rows = [];
        $failed = 0;
        foreach ($sites as $site) {
            $result = $this->cleanupService->purge([$this->siteStorageResolver->getStoragePid($site)], $days, $dryRun);
            $rows[] = [$site->getIdentifier(), $result->submissions, $result->files, $result->failedFiles];
            $failed += $result->failedFiles;
        }

        $io->title(sprintf('%s submissions older than %d days', $dryRun ? 'Would delete' : 'Deleted', $days));
        $io->table(['Site', 'Submissions', 'Files', 'Files failed'], $rows);
        if ($failed > 0) {
            $io->warning(sprintf('%d uploaded file(s) could not be deleted, see the TYPO3 log.', $failed));
        }
        return Command::SUCCESS;
    }

    /**
     * @return list<Site>|null null if an identifier is unknown
     */
    private function resolveSites(string $identifiers, SymfonyStyle $io): ?array
    {
        $identifiers = GeneralUtility::trimExplode(',', $identifiers, true);
        if ($identifiers === []) {
            return array_values($this->siteStorageResolver->getAllStorageLocations());
        }
        $sites = [];
        $unknown = [];
        foreach (array_unique($identifiers) as $identifier) {
            $site = $this->siteStorageResolver->getSiteByIdentifier($identifier);
            if ($site === null) {
                $unknown[] = $identifier;
                continue;
            }
            $sites[] = $site;
        }
        if ($unknown !== []) {
            $io->error(sprintf('Unknown site(s): %s', implode(', ', $unknown)));
            return null;
        }
        return $sites;
    }
}
