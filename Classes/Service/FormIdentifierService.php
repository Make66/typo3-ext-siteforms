<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Service;

use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;

/**
 * Builds site-prefixed form identifiers ("<site>-<identifier>") that are unique in form_definition.
 */
final readonly class FormIdentifierService
{
    private const TABLE = 'form_definition';
    private const MAX_ATTEMPTS = 100;

    public function __construct(
        private ConnectionPool $connectionPool,
        private SiteFinder $siteFinder,
    ) {}

    public function buildSiteIdentifier(Site $site, string $identifier, ?int $ignoreUid = null): string
    {
        $prefixed = $this->prefix($site, $identifier);
        if (!$this->exists($prefixed, $ignoreUid)) {
            return $prefixed;
        }
        for ($attempt = 1; $attempt < self::MAX_ATTEMPTS; $attempt++) {
            $candidate = $prefixed . '_' . $attempt;
            if (!$this->exists($candidate, $ignoreUid)) {
                return $candidate;
            }
        }
        return $prefixed . '_' . time();
    }

    public function prefix(Site $site, string $identifier): string
    {
        $prefix = $site->getIdentifier() . '-';
        if (str_starts_with($identifier, $prefix)) {
            return $identifier;
        }
        foreach ($this->siteFinder->getAllSites() as $otherSite) {
            $otherPrefix = $otherSite->getIdentifier() . '-';
            if (str_starts_with($identifier, $otherPrefix)) {
                $identifier = substr($identifier, strlen($otherPrefix));
                break;
            }
        }
        return $prefix . $identifier;
    }

    private function exists(string $identifier, ?int $ignoreUid): bool
    {
        $queryBuilder = $this->connectionPool->getQueryBuilderForTable(self::TABLE);
        $queryBuilder
            ->count('uid')
            ->from(self::TABLE)
            ->where($queryBuilder->expr()->eq('identifier', $queryBuilder->createNamedParameter($identifier)));
        if ($ignoreUid !== null) {
            $queryBuilder->andWhere($queryBuilder->expr()->neq('uid', $queryBuilder->createNamedParameter($ignoreUid, \Doctrine\DBAL\ParameterType::INTEGER)));
        }
        return (int)$queryBuilder->executeQuery()->fetchOne() > 0;
    }
}
