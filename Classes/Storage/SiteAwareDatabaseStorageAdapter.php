<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Storage;

use Psr\Http\Message\ServerRequestInterface;
use Taketool\Siteforms\Service\FormDefinitionLookup;
use Taketool\Siteforms\Service\FormIdentifierService;
use Taketool\Siteforms\Service\SiteStorageResolver;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\MathUtility;
use TYPO3\CMS\Form\Domain\DTO\FormData;
use TYPO3\CMS\Form\Domain\DTO\SearchCriteria;
use TYPO3\CMS\Form\Domain\DTO\StorageContext;
use TYPO3\CMS\Form\Domain\Repository\FormDefinitionRepository;
use TYPO3\CMS\Form\Domain\ValueObject\FormIdentifier;
use TYPO3\CMS\Form\Mvc\Persistence\Exception\PersistenceManagerException;
use TYPO3\CMS\Form\Storage\Permission\DatabasePermissionChecker;
use TYPO3\CMS\Form\Storage\StorageAdapterInterface;

/**
 * Decorates the core database storage adapter: new forms are stored on the root page of the
 * chosen site and get the site identifier as prefix. See README.md.
 */
final readonly class SiteAwareDatabaseStorageAdapter implements StorageAdapterInterface
{
    private const LLL = 'LLL:EXT:siteforms/Resources/Private/Language/locallang.xlf:';

    public function __construct(
        private StorageAdapterInterface $inner,
        private FormDefinitionRepository $repository,
        private DatabasePermissionChecker $permissionChecker,
        private SiteStorageResolver $siteStorageResolver,
        private FormIdentifierService $formIdentifierService,
        private FormDefinitionLookup $formDefinitionLookup,
    ) {}

    public function getLabel(): string
    {
        return $this->inner->getLabel();
    }

    public function getDescription(): string
    {
        return $this->inner->getDescription();
    }

    public function getIconIdentifier(): string
    {
        return $this->inner->getIconIdentifier();
    }

    public function getTypeIdentifier(): string
    {
        return $this->inner->getTypeIdentifier();
    }

    public function supports(string $identifier): bool
    {
        return $this->inner->supports($identifier);
    }

    public function getPriority(): int
    {
        return $this->inner->getPriority();
    }

    public function read(FormIdentifier $identifier, ?ServerRequestInterface $request = null): FormData
    {
        return $this->inner->read($identifier, $request);
    }

    public function write(FormIdentifier $identifier, FormData $data, ?StorageContext $context = null): FormIdentifier
    {
        if (!str_starts_with($identifier->identifier, 'NEW')) {
            return $this->inner->write($identifier, $data, $context);
        }

        $pid = $context?->pid;
        $site = $pid !== null ? $this->siteStorageResolver->getSiteForStoragePid($pid) : null;
        if ($site === null) {
            throw new PersistenceManagerException(
                sprintf('Forms can only be created on the root page of a site, "%s" is none.', (string)$pid),
                1797240001
            );
        }
        if (!$this->permissionChecker->hasWritePermission($pid)) {
            throw new PersistenceManagerException(
                sprintf('Access denied: You do not have permission to create a form on page "%d".', $pid),
                1797240002
            );
        }

        $formArray = $data->toArray();
        $formArray['identifier'] = $this->formIdentifierService->buildSiteIdentifier($site, $data->identifier);
        $uid = $this->repository->add($identifier->identifier, $pid, FormData::fromArray($formArray));
        if (!$uid) {
            throw new PersistenceManagerException('Failed to create form definition in database.', 1797240003);
        }

        return new FormIdentifier((string)$uid);
    }

    public function delete(FormIdentifier $identifier): void
    {
        $this->inner->delete($identifier);
    }

    public function exists(FormIdentifier $identifier): bool
    {
        return $this->inner->exists($identifier);
    }

    public function existsByFormIdentifier(string $formIdentifier): bool
    {
        return $this->inner->existsByFormIdentifier($formIdentifier);
    }

    public function findAll(SearchCriteria $criteria): array
    {
        $forms = $this->inner->findAll($criteria);
        if ($forms === []) {
            return [];
        }

        $pids = $this->formDefinitionLookup->getPidsByUid(array_map(static fn($form) => (int)$form->persistenceIdentifier, $forms));
        $locations = $this->siteStorageResolver->getAllStorageLocations();
        foreach ($forms as $index => $form) {
            $pid = $pids[(int)$form->persistenceIdentifier] ?? 0;
            $site = $locations[$pid] ?? null;
            $forms[$index] = $form->withStorageLocation($this->buildLocationLabel($site));
        }
        return $forms;
    }

    public function getFormManagerOptions(): array
    {
        $locations = $this->getWritableLocations();
        if ($locations === []) {
            return [];
        }
        $options = [];
        foreach ($locations as $pid => $site) {
            $options[] = ['value' => (string)$pid, 'label' => $this->buildLocationLabel($site)];
        }
        return ['allowedStorageLocations' => $options];
    }

    public function isAccessible(): bool
    {
        return $this->getWritableLocations() !== [];
    }

    public function isAllowedStorageLocation(string $storageLocation): bool
    {
        return MathUtility::canBeInterpretedAsInteger($storageLocation)
            && isset($this->getWritableLocations()[(int)$storageLocation]);
    }

    public function isAllowedPersistenceIdentifier(string $persistenceIdentifier): bool
    {
        return $this->inner->isAllowedPersistenceIdentifier($persistenceIdentifier);
    }

    public function getUniquePersistenceIdentifier(string $formIdentifier, string $storageLocation): string
    {
        return $this->inner->getUniquePersistenceIdentifier($formIdentifier, $storageLocation);
    }

    /**
     * @return array<int, Site>
     */
    private function getWritableLocations(): array
    {
        return array_filter(
            $this->siteStorageResolver->getAllStorageLocations(),
            fn(int $pid): bool => $this->permissionChecker->hasWritePermission($pid),
            ARRAY_FILTER_USE_KEY
        );
    }

    private function buildLocationLabel(?Site $site): string
    {
        $languageService = $this->getLanguageService();
        if ($site === null) {
            return $languageService?->sL(self::LLL . 'storage.global') ?: 'Database – all sites';
        }
        $prefix = $languageService?->sL(self::LLL . 'storage.site') ?: 'Database – %s';
        return sprintf($prefix, $this->siteStorageResolver->getSiteLabel($site));
    }

    private function getLanguageService(): ?LanguageService
    {
        return $GLOBALS['LANG'] ?? null;
    }
}
