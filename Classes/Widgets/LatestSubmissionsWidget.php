<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Widgets;

use Taketool\Siteforms\Domain\Repository\SubmissionRepository;
use Taketool\Siteforms\Service\SiteStorageResolver;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Backend\View\BackendViewFactory;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Settings\SettingDefinition;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Type\Bitmask\Permission;
use TYPO3\CMS\Dashboard\Widgets\WidgetConfigurationInterface;
use TYPO3\CMS\Dashboard\Widgets\WidgetContext;
use TYPO3\CMS\Dashboard\Widgets\WidgetRendererInterface;
use TYPO3\CMS\Dashboard\Widgets\WidgetResult;

/**
 * Dashboard widget "Latest form submissions" of one site or of all sites the user may read.
 * See README.md.
 */
final readonly class LatestSubmissionsWidget implements WidgetRendererInterface
{
    private const LLL = 'LLL:EXT:siteforms/Resources/Private/Language/locallang.xlf:';

    /**
     * @param array{limit?: int} $options
     */
    public function __construct(
        private WidgetConfigurationInterface $configuration,
        private BackendViewFactory $backendViewFactory,
        private SubmissionRepository $submissionRepository,
        private SiteStorageResolver $siteStorageResolver,
        private array $options = [],
    ) {}

    /**
     * @return SettingDefinition[]
     */
    public function getSettingsDefinitions(): array
    {
        $enum = ['' => self::LLL . 'widget.latestSubmissions.setting.site.all'];
        foreach ($this->getReadableSites() as $site) {
            $enum[$site->getIdentifier()] = $this->siteStorageResolver->getSiteLabel($site);
        }
        return [
            new SettingDefinition(
                key: 'site',
                type: 'string',
                default: '',
                label: self::LLL . 'widget.latestSubmissions.setting.site',
                enum: $enum,
            ),
        ];
    }

    public function renderWidget(WidgetContext $context): WidgetResult
    {
        $sites = $this->getReadableSites();
        $siteIdentifier = (string)$context->settings->get('site');
        if ($siteIdentifier !== '') {
            // A site the user lost access to (or that was removed) shows nothing rather than everything
            $sites = array_filter($sites, static fn(Site $site): bool => $site->getIdentifier() === $siteIdentifier);
        }

        $sitesByPid = [];
        foreach ($sites as $site) {
            $sitesByPid[$this->siteStorageResolver->getStoragePid($site)] = $site;
        }
        $entries = [];
        foreach ($this->submissionRepository->findLatest(array_keys($sitesByPid), (int)($this->options['limit'] ?? 5)) as $submission) {
            $site = $sitesByPid[(int)$submission['pid']];
            $submission['siteLabel'] = $this->siteStorageResolver->getSiteLabel($site);
            $submission['preview'] = $this->getPreview($submission);
            $entries[] = $submission;
        }

        $view = $this->backendViewFactory->create($context->request, ['typo3/cms-dashboard', 'taketool/siteforms']);
        $view->assignMultiple([
            'entries' => $entries,
            'showSite' => count($sitesByPid) > 1,
            'moduleId' => count($sitesByPid) === 1 ? array_key_first($sitesByPid) : null,
            'configuration' => $this->configuration,
            'dateFormat' => $GLOBALS['TYPO3_CONF_VARS']['SYS']['ddmmyy'] . ' ' . $GLOBALS['TYPO3_CONF_VARS']['SYS']['hhmm'],
        ]);

        $label = null;
        if ($siteIdentifier !== '' && $sitesByPid !== []) {
            $label = sprintf(
                $this->getLanguageService()->sL(self::LLL . 'widget.latestSubmissions.titleForSite'),
                $this->siteStorageResolver->getSiteLabel(reset($sitesByPid))
            );
        }
        return new WidgetResult(
            content: $view->render('Widget/LatestSubmissions'),
            label: $label,
            refreshable: true,
        );
    }

    /**
     * Sites whose submissions the user may read: the same rule as the submissions module.
     *
     * @return list<Site>
     */
    private function getReadableSites(): array
    {
        $backendUser = $this->getBackendUser();
        if (!$backendUser->isAdmin() && !$backendUser->check('tables_select', SubmissionRepository::TABLE)) {
            return [];
        }
        $sites = [];
        foreach ($this->siteStorageResolver->getAllStorageLocations() as $pid => $site) {
            if ($backendUser->isAdmin()
                || BackendUtility::readPageAccess($pid, $backendUser->getPagePermsClause(Permission::PAGE_SHOW)) !== false
            ) {
                $sites[] = $site;
            }
        }
        return $sites;
    }

    /**
     * @param array<string, mixed> $submission
     */
    private function getPreview(array $submission): string
    {
        foreach ((array)($submission['data']['fields'] ?? []) as $field) {
            $display = trim((string)($field['display'] ?? ''));
            if ($display !== '') {
                return $display;
            }
        }
        return '';
    }

    private function getBackendUser(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }

    private function getLanguageService(): LanguageService
    {
        return $GLOBALS['LANG'];
    }
}
