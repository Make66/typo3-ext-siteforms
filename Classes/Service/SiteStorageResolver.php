<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Service;

use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Maps sites to the page their database forms are stored on (the site root page).
 */
final readonly class SiteStorageResolver
{
    public function __construct(
        private SiteFinder $siteFinder,
    ) {}

    public function getStoragePid(Site $site): int
    {
        return $site->getRootPageId();
    }

    /**
     * @return array<int, Site> storage pid => site
     */
    public function getAllStorageLocations(): array
    {
        $locations = [];
        foreach ($this->siteFinder->getAllSites() as $site) {
            $locations[$this->getStoragePid($site)] ??= $site;
        }
        return $locations;
    }

    public function getSiteForStoragePid(int $pid): ?Site
    {
        return $this->getAllStorageLocations()[$pid] ?? null;
    }

    public function getSiteForPage(int $pageId): ?Site
    {
        if ($pageId <= 0) {
            return null;
        }
        try {
            return $this->siteFinder->getSiteByPageId($pageId);
        } catch (SiteNotFoundException) {
            return null;
        }
    }

    public function getSiteByIdentifier(string $identifier): ?Site
    {
        try {
            return $this->siteFinder->getSiteByIdentifier($identifier);
        } catch (SiteNotFoundException) {
            return null;
        }
    }

    public function getSiteLabel(Site $site): string
    {
        $title = trim((string)($site->getConfiguration()['websiteTitle'] ?? ''));
        return $title !== '' ? $title . ' (' . $site->getIdentifier() . ')' : $site->getIdentifier();
    }
}
