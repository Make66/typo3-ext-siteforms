<?php

declare(strict_types=1);

namespace Taketool\Siteforms\EventListener;

use Taketool\Siteforms\Service\FormDefinitionLookup;
use Taketool\Siteforms\Service\SiteStorageResolver;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Configuration\Event\AfterFlexFormDataStructureIdentifierInitializedEvent;
use TYPO3\CMS\Core\Configuration\Event\AfterFlexFormDataStructureParsedEvent;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Utility\MathUtility;

/**
 * Limits the database forms in the form plugin's picker to the forms of the content element's site.
 * See README.md.
 */
final readonly class FormPickerSiteFilter
{
    private const IDENTIFIER_KEY = 'siteforms-pageId';
    private const LLL = 'LLL:EXT:siteforms/Resources/Private/Language/locallang.xlf:';

    public function __construct(
        private SiteStorageResolver $siteStorageResolver,
        private FormDefinitionLookup $formDefinitionLookup,
    ) {}

    #[AsEventListener('siteforms/add-page-to-identifier', after: 'form-framework/modify-data-structure-identifier')]
    public function addPageToIdentifier(AfterFlexFormDataStructureIdentifierInitializedEvent $event): void
    {
        $row = $event->getRow();
        if (($row['CType'] ?? '') !== 'form_formframework' || $event->getTableName() !== 'tt_content' || $event->getFieldName() !== 'pi_flexform') {
            return;
        }
        $identifier = $event->getIdentifier();
        $identifier[self::IDENTIFIER_KEY] = $this->resolvePageId($row);
        $event->setIdentifier($identifier);
    }

    #[AsEventListener('siteforms/filter-form-picker', after: 'form-framework/modify-data-structure')]
    public function filterFormPicker(AfterFlexFormDataStructureParsedEvent $event): void
    {
        $identifier = $event->getIdentifier();
        if (!isset($identifier['ext-form-persistenceIdentifier'], $identifier[self::IDENTIFIER_KEY])) {
            return;
        }
        $site = $this->siteStorageResolver->getSiteForPage((int)$identifier[self::IDENTIFIER_KEY]);
        if ($site === null) {
            return;
        }
        $storagePid = $this->siteStorageResolver->getStoragePid($site);
        $selected = (string)$identifier['ext-form-persistenceIdentifier'];

        $dataStructure = $event->getDataStructure();
        $items = $dataStructure['sheets']['sDEF']['ROOT']['el']['settings.persistenceIdentifier']['config']['items'] ?? [];
        $databaseUids = [];
        foreach ($items as $item) {
            $value = (string)($item['value'] ?? '');
            if (MathUtility::canBeInterpretedAsInteger($value)) {
                $databaseUids[] = (int)$value;
            }
        }
        if ($databaseUids === []) {
            return;
        }
        $pids = $this->formDefinitionLookup->getPidsByUid($databaseUids);

        $filtered = [];
        foreach ($items as $item) {
            $value = (string)($item['value'] ?? '');
            $isForeign = MathUtility::canBeInterpretedAsInteger($value)
                && ($pids[(int)$value] ?? null) !== $storagePid;
            if ($isForeign && $value !== $selected) {
                continue;
            }
            if ($isForeign && isset($pids[(int)$value])) {
                $item['label'] .= ' ' . ($this->getLanguageService()?->sL(self::LLL . 'picker.otherSite') ?: '(other site)');
            }
            $filtered[] = $item;
        }
        $dataStructure['sheets']['sDEF']['ROOT']['el']['settings.persistenceIdentifier']['config']['items'] = $filtered;
        $event->setDataStructure($dataStructure);
    }

    private function resolvePageId(array $row): int
    {
        $pid = (int)(is_array($row['pid'] ?? null) ? ($row['pid'][0] ?? 0) : ($row['pid'] ?? 0));
        if ($pid < 0) {
            // "Insert after record" – the negative pid is the uid of the preceding tt_content record
            $pid = (int)(BackendUtility::getRecord('tt_content', abs($pid), 'pid')['pid'] ?? 0);
        }
        return $pid;
    }

    private function getLanguageService(): ?LanguageService
    {
        return $GLOBALS['LANG'] ?? null;
    }
}
