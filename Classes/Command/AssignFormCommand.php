<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Taketool\Siteforms\Service\FormDefinitionLookup;
use Taketool\Siteforms\Service\FormIdentifierService;
use Taketool\Siteforms\Service\SiteStorageResolver;
use TYPO3\CMS\Core\Cache\CacheManager;
use TYPO3\CMS\Core\Database\ConnectionPool;

#[AsCommand(
    name: 'siteforms:assign',
    description: 'Moves a database form to the root page of a site and prefixes its identifier with the site identifier.',
)]
final class AssignFormCommand extends Command
{
    public function __construct(
        private readonly FormDefinitionLookup $formDefinitionLookup,
        private readonly FormIdentifierService $formIdentifierService,
        private readonly SiteStorageResolver $siteStorageResolver,
        private readonly ConnectionPool $connectionPool,
        private readonly CacheManager $cacheManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('uid', InputArgument::REQUIRED, 'uid of the form_definition record')
            ->addArgument('site', InputArgument::REQUIRED, 'Site identifier (folder name in config/sites/)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $uid = (int)$input->getArgument('uid');
        $siteIdentifier = (string)$input->getArgument('site');

        $form = $this->formDefinitionLookup->findMetadata($uid);
        if ($form === null) {
            $io->error(sprintf('Form definition with uid %d not found.', $uid));
            return Command::FAILURE;
        }
        $site = $this->siteStorageResolver->getSiteByIdentifier($siteIdentifier);
        if ($site === null) {
            $io->error(sprintf('Site "%s" not found.', $siteIdentifier));
            return Command::FAILURE;
        }

        $pid = $this->siteStorageResolver->getStoragePid($site);
        $identifier = $this->formIdentifierService->buildSiteIdentifier($site, $form['identifier'], $uid);
        $this->connectionPool->getConnectionForTable('form_definition')->update(
            'form_definition',
            ['pid' => $pid, 'identifier' => $identifier, 'tstamp' => time()],
            ['uid' => $uid]
        );
        // Pages rendering this form still contain the old identifier in their HTML.
        $this->cacheManager->flushCachesInGroup('pages');

        $io->success(sprintf(
            'Form %d moved from pid %d to pid %d (site "%s"), identifier "%s" -> "%s".',
            $uid,
            $form['pid'],
            $pid,
            $site->getIdentifier(),
            $form['identifier'],
            $identifier
        ));
        return Command::SUCCESS;
    }
}
