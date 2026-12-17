<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Controller;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Taketool\Siteforms\Domain\Repository\SubmissionRepository;
use Taketool\Siteforms\Service\SiteStorageResolver;
use Taketool\Siteforms\Service\SubmissionCleanupService;
use TYPO3\CMS\Backend\Attribute\AsController;
use TYPO3\CMS\Backend\Module\ModuleData;
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\Components\ComponentFactory;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\RedirectResponse;
use TYPO3\CMS\Core\Http\Response;
use TYPO3\CMS\Core\Imaging\IconFactory;
use TYPO3\CMS\Core\Imaging\IconSize;
use TYPO3\CMS\Core\Localization\LanguageService;
use TYPO3\CMS\Core\Resource\Exception\FileDoesNotExistException;
use TYPO3\CMS\Core\Resource\ResourceFactory;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Type\ContextualFeedbackSeverity;
use TYPO3\CMS\Core\Type\Bitmask\Permission;

/**
 * Backend module "Form submissions": lists the stored submissions of the selected page's site.
 * See README.md.
 */
#[AsController]
final readonly class SubmissionModuleController
{
    private const LLL = 'LLL:EXT:siteforms/Resources/Private/Language/locallang.xlf:';
    private const MODULE = 'siteforms_submissions';
    private const ENTRIES_PER_GROUP = 20;
    private const ENTRIES_PER_PAGE = 50;
    private const PREVIEW_FIELDS = 3;
    private const EXPORT_CHUNK = 500;
    private const CSV_SEPARATOR = ';';

    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private ComponentFactory $componentFactory,
        private UriBuilder $uriBuilder,
        private SubmissionRepository $submissionRepository,
        private SubmissionCleanupService $cleanupService,
        private SiteStorageResolver $siteStorageResolver,
        private ResourceFactory $resourceFactory,
        private IconFactory $iconFactory,
        private LoggerInterface $logger,
    ) {}

    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->createView($request);
        $context = $this->resolveContext($request, $view);
        if ($context === null) {
            return $view->renderResponse('SubmissionModule/Message');
        }

        $moduleData = $request->getAttribute('moduleData');
        $collapsedForms = $moduleData instanceof ModuleData ? $moduleData->get('collapsedForms', []) : [];
        $forms = $this->submissionRepository->findFormsByPid($context['pid']);
        foreach ($forms as $index => $form) {
            $forms[$index]['collapsed'] = is_array($collapsedForms) && !empty($collapsedForms[$form['form_identifier']]);
            $entries = $this->submissionRepository->findByForm($context['pid'], $form['form_identifier'], self::ENTRIES_PER_GROUP);
            $forms[$index]['entries'] = array_map($this->addPreview(...), $entries);
            $forms[$index]['hasMore'] = $form['count'] > self::ENTRIES_PER_GROUP;
            $forms[$index]['actions'] = $this->buildSelectionActions($context, $form['form_identifier'], 0);
        }

        if ($context['canModify']) {
            $this->addPurgeButton($view, $context);
        }
        $view->assignMultiple($context + [
            'forms' => $forms,
        ]);
        return $view->renderResponse('SubmissionModule/Index');
    }

    public function formAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->createView($request);
        $context = $this->resolveContext($request, $view);
        if ($context === null) {
            return $view->renderResponse('SubmissionModule/Message');
        }

        $formIdentifier = (string)($request->getQueryParams()['form'] ?? '');
        $total = $this->submissionRepository->countByForm($context['pid'], $formIdentifier);
        $pageCount = max(1, (int)ceil($total / self::ENTRIES_PER_PAGE));
        $currentPage = min($pageCount, max(1, (int)($request->getQueryParams()['page'] ?? 1)));
        $entries = $this->submissionRepository->findByForm(
            $context['pid'],
            $formIdentifier,
            self::ENTRIES_PER_PAGE,
            ($currentPage - 1) * self::ENTRIES_PER_PAGE
        );

        $this->addBackButton($view, $this->moduleUri('_default', ['id' => $context['id']]));
        $view->assignMultiple($context + [
            'formIdentifier' => $formIdentifier,
            'formLabel' => (string)($entries[0]['form_label'] ?? $formIdentifier),
            'entries' => array_map($this->addPreview(...), $entries),
            'actions' => $this->buildSelectionActions($context, $formIdentifier, $currentPage),
            'currentPage' => $currentPage,
            'total' => $total,
            'pagination' => [
                'current' => $currentPage,
                'count' => $pageCount,
                'previous' => $currentPage > 1 ? $currentPage - 1 : null,
                'next' => $currentPage < $pageCount ? $currentPage + 1 : null,
            ],
        ]);
        return $view->renderResponse('SubmissionModule/Form');
    }

    public function showAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->createView($request);
        $context = $this->resolveContext($request, $view);
        if ($context === null) {
            return $view->renderResponse('SubmissionModule/Message');
        }

        $submission = $this->findSubmissionOfSite((int)($request->getQueryParams()['uid'] ?? 0), $context['pid']);
        if ($submission === null) {
            $view->assign('message', $this->translate('module.message.notFound'));
            return $view->renderResponse('SubmissionModule/Message');
        }

        $page = BackendUtility::getRecord('pages', (int)$submission['page_uid'], 'uid, title');
        $this->addBackButton($view, $this->moduleUri('form', ['id' => $context['id'], 'form' => $submission['form_identifier']]));
        $view->assignMultiple($context + [
            'submission' => $submission,
            'fields' => $this->resolveFiles((array)($submission['data']['fields'] ?? [])),
            'page' => $page,
            'languageTitle' => $context['languages'][(int)$submission['language_id']] ?? (string)$submission['language_id'],
        ]);
        return $view->renderResponse('SubmissionModule/Show');
    }

    public function deleteAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->createView($request);
        $context = $this->resolveContext($request, $view);
        if ($context === null) {
            return $view->renderResponse('SubmissionModule/Message');
        }
        $uid = (int)($request->getParsedBody()['uid'] ?? 0);
        $submission = $this->findSubmissionOfSite($uid, $context['pid']);
        if (!$context['canModify'] || $submission === null) {
            return $this->denyModification($view, $context, 'delete', ['uid' => $uid]);
        }

        $result = $this->cleanupService->deleteSubmission($uid);
        $this->flashResult($view, $result->failedFiles, 'module.flash.deleted', $result->submissions, $result->files);
        $remaining = $this->submissionRepository->countByForm($context['pid'], (string)$submission['form_identifier']);
        return new RedirectResponse($remaining > 0
            ? $this->moduleUri('form', ['id' => $context['id'], 'form' => $submission['form_identifier']])
            : $this->moduleUri('_default', ['id' => $context['id']]));
    }

    public function purgeAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->createView($request);
        $context = $this->resolveContext($request, $view);
        if ($context === null) {
            return $view->renderResponse('SubmissionModule/Message');
        }
        $days = (int)($request->getParsedBody()['days'] ?? 0);
        if (!$context['canModify'] || !SubmissionCleanupService::isAllowedDays($days)) {
            return $this->denyModification($view, $context, 'purge', ['days' => $days]);
        }

        $result = $this->cleanupService->purge([$context['pid']], $days);
        $this->flashResult($view, $result->failedFiles, 'module.flash.purged', $result->submissions, $result->files, $days);
        return new RedirectResponse($this->moduleUri('_default', ['id' => $context['id']]));
    }

    /**
     * Sends the submissions of one form as CSV: all of them, or only the posted "uids".
     */
    public function exportAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->createView($request);
        $context = $this->resolveContext($request, $view);
        if ($context === null) {
            return $view->renderResponse('SubmissionModule/Message');
        }
        $formIdentifier = $this->getFormIdentifier($request);
        $uids = $this->getPostedUids($request);
        if ($formIdentifier === '' || $this->submissionRepository->countByForm($context['pid'], $formIdentifier) === 0) {
            $view->assign('message', $this->translate('module.message.notFound'));
            return $view->renderResponse('SubmissionModule/Message');
        }

        if ($request->getMethod() === 'POST') {
            if ($uids === []) {
                $view->addFlashMessage($this->translate('module.flash.noneSelected'), '', ContextualFeedbackSeverity::INFO);
                return new RedirectResponse($this->moduleUri('_default', ['id' => $context['id']]));
            }
            $entries = $this->submissionRepository->findByUidsOfForm($context['pid'], $formIdentifier, $uids);
            if (count($entries) !== count($uids)) {
                return $this->denyModification($view, $context, 'export', ['uids' => count($uids), 'found' => count($entries)]);
            }
        } else {
            $entries = [];
            $offset = 0;
            do {
                $chunk = $this->submissionRepository->findByForm($context['pid'], $formIdentifier, self::EXPORT_CHUNK, $offset);
                $entries = array_merge($entries, $chunk);
                $offset += self::EXPORT_CHUNK;
            } while (count($chunk) === self::EXPORT_CHUNK);
        }

        $this->logger->info('Backend user {user} exported {count} submission(s) of form "{form}" on site {site} ({scope}).', [
            'user' => (int)($this->getBackendUser()->user['uid'] ?? 0),
            'count' => count($entries),
            'form' => $formIdentifier,
            'site' => $context['site']->getIdentifier(),
            'scope' => $uids === [] ? 'all' : 'selection',
        ]);

        $fileName = (preg_replace('/[^A-Za-z0-9_-]+/', '-', $formIdentifier) ?: 'submissions') . '-' . date('Y-m-d') . '.csv';
        $response = new Response('php://temp', 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
            'Cache-Control' => 'no-store',
        ]);
        $response->getBody()->write($this->buildCsv($entries, $context));
        return $response;
    }

    public function deleteSelectedAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->createView($request);
        $context = $this->resolveContext($request, $view);
        if ($context === null) {
            return $view->renderResponse('SubmissionModule/Message');
        }
        $formIdentifier = $this->getFormIdentifier($request);
        $uids = $this->getPostedUids($request);
        $returnPage = max(0, (int)($request->getParsedBody()['returnPage'] ?? 0));
        if (!$context['canModify']) {
            return $this->denyModification($view, $context, 'deleteSelected', ['uids' => count($uids)]);
        }
        if ($uids === []) {
            $view->addFlashMessage($this->translate('module.flash.noneSelected'), '', ContextualFeedbackSeverity::INFO);
            return new RedirectResponse($this->moduleUri('_default', ['id' => $context['id']]));
        }
        $entries = $this->submissionRepository->findByUidsOfForm($context['pid'], $formIdentifier, $uids);
        if (count($entries) !== count($uids)) {
            return $this->denyModification($view, $context, 'deleteSelected', ['uids' => count($uids), 'found' => count($entries)]);
        }

        $result = $this->cleanupService->deleteRows($entries);
        $this->flashResult($view, $result->failedFiles, 'module.flash.deleted', $result->submissions, $result->files);

        $remaining = $this->submissionRepository->countByForm($context['pid'], $formIdentifier);
        if ($returnPage > 0 && $remaining > 0) {
            $page = min($returnPage, (int)ceil($remaining / self::ENTRIES_PER_PAGE));
            return new RedirectResponse($this->moduleUri('form', ['id' => $context['id'], 'form' => $formIdentifier, 'page' => $page]));
        }
        return new RedirectResponse($this->moduleUri('_default', ['id' => $context['id']]));
    }

    private function createView(ServerRequestInterface $request): ModuleTemplate
    {
        $view = $this->moduleTemplateFactory->create($request);
        $view->setTitle($this->translate('module.title'));
        return $view;
    }

    /**
     * Resolves the site of the selected page and the user's permissions on it. Assigns an
     * explanatory message to the view and returns null if the module can't show anything.
     *
     * @return array{id: int, pid: int, site: Site, siteLabel: string, canModify: bool, languages: array<int, string>, dateFormat: string}|null
     */
    private function resolveContext(ServerRequestInterface $request, ModuleTemplate $view): ?array
    {
        $id = (int)($request->getQueryParams()['id'] ?? $request->getParsedBody()['id'] ?? 0);
        $site = $this->siteStorageResolver->getSiteForPage($id);
        if ($site === null) {
            $view->assign('message', $this->translate('module.message.noSite'));
            return null;
        }
        $pid = $this->siteStorageResolver->getStoragePid($site);
        $backendUser = $this->getBackendUser();
        $rootPage = BackendUtility::readPageAccess($pid, $backendUser->getPagePermsClause(Permission::PAGE_SHOW));
        $canRead = $backendUser->isAdmin()
            || ($rootPage !== false && $backendUser->check('tables_select', SubmissionRepository::TABLE));
        if (!$canRead) {
            $view->assign('message', $this->translate('module.message.noAccess'));
            return null;
        }
        if (is_array($rootPage)) {
            $view->getDocHeaderComponent()->setPageBreadcrumb($rootPage);
        }

        $languages = [];
        foreach ($site->getAllLanguages() as $language) {
            $languages[$language->getLanguageId()] = $language->getTitle();
        }
        return [
            'id' => $id,
            'pid' => $pid,
            'site' => $site,
            'siteLabel' => $this->siteStorageResolver->getSiteLabel($site),
            'canModify' => $backendUser->isAdmin() || $backendUser->check('tables_modify', SubmissionRepository::TABLE),
            'languages' => $languages,
            'dateFormat' => $GLOBALS['TYPO3_CONF_VARS']['SYS']['ddmmyy'] . ' ' . $GLOBALS['TYPO3_CONF_VARS']['SYS']['hhmm'],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSubmissionOfSite(int $uid, int $pid): ?array
    {
        $submission = $uid > 0 ? $this->submissionRepository->findByUid($uid) : null;
        return $submission !== null && (int)$submission['pid'] === $pid ? $submission : null;
    }

    /**
     * @param array<string, mixed> $submission
     * @return array<string, mixed>
     */
    private function addPreview(array $submission): array
    {
        $preview = [];
        foreach ((array)($submission['data']['fields'] ?? []) as $field) {
            if (trim((string)($field['display'] ?? '')) === '') {
                continue;
            }
            $preview[] = $field;
            if (count($preview) === self::PREVIEW_FIELDS) {
                break;
            }
        }
        $submission['preview'] = $preview;
        return $submission;
    }

    /**
     * Adds the public URL of each uploaded file, or marks it as missing.
     *
     * @param array<int, mixed> $fields
     * @return list<array<string, mixed>>
     */
    private function resolveFiles(array $fields): array
    {
        $result = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            foreach ((array)($field['files'] ?? []) as $index => $file) {
                $field['files'][$index]['url'] = null;
                $field['files'][$index]['exists'] = false;
                try {
                    $fileObject = $this->resourceFactory->getFileObject((int)($file['uid'] ?? 0));
                    if (!$fileObject->isDeleted() && $fileObject->exists()) {
                        $field['files'][$index]['url'] = $fileObject->getPublicUrl();
                        $field['files'][$index]['exists'] = true;
                    }
                } catch (FileDoesNotExistException) {
                    // Shown as "file no longer available"
                }
            }
            $result[] = $field;
        }
        return $result;
    }

    private function getFormIdentifier(ServerRequestInterface $request): string
    {
        return trim((string)($request->getParsedBody()['form'] ?? $request->getQueryParams()['form'] ?? ''));
    }

    /**
     * @return list<int>
     */
    private function getPostedUids(ServerRequestInterface $request): array
    {
        $uids = $request->getParsedBody()['uids'] ?? [];
        if (!is_array($uids)) {
            return [];
        }
        return array_values(array_unique(array_filter(array_map(intval(...), $uids), static fn(int $uid): bool => $uid > 0)));
    }

    /**
     * Actions for the core multi-record selection bar of one form group.
     *
     * @param array{id: int, canModify: bool} $context
     * @return list<array{name: string, label: string, icon: string, configuration: string}>
     */
    private function buildSelectionActions(array $context, string $formIdentifier, int $returnPage): array
    {
        $base = [
            'idField' => 'uid',
            'id' => $context['id'],
            'form' => $formIdentifier,
            'returnPage' => $returnPage,
        ];
        $actions = [[
            'name' => 'siteforms-export',
            'label' => $this->translate('module.action.exportSelected'),
            'icon' => $this->iconFactory->getIcon('actions-download', IconSize::SMALL)->render(),
            'configuration' => (string)json_encode($base + ['url' => $this->moduleUri('export', [])], JSON_THROW_ON_ERROR),
        ]];
        if ($context['canModify']) {
            $actions[] = [
                'name' => 'siteforms-delete',
                'label' => $this->translate('module.action.deleteSelected'),
                'icon' => $this->iconFactory->getIcon('actions-edit-delete', IconSize::SMALL)->render(),
                'configuration' => (string)json_encode($base + [
                    'url' => $this->moduleUri('deleteSelected', []),
                    'title' => $this->translate('module.deleteSelected.confirm.title'),
                    'content' => $this->translate('module.deleteSelected.confirm.message'),
                    'ok' => $this->getLanguageService()->sL('LLL:EXT:core/Resources/Private/Language/locallang_common.xlf:delete'),
                    'cancel' => $this->getLanguageService()->sL('LLL:EXT:core/Resources/Private/Language/locallang_common.xlf:cancel'),
                ], JSON_THROW_ON_ERROR),
            ];
        }
        return $actions;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array{languages: array<int, string>, dateFormat: string} $context
     */
    private function buildCsv(array $entries, array $context): string
    {
        // Union of all field identifiers in order of first appearance; labels from the newest entry
        $columns = [];
        foreach ($entries as $entry) {
            foreach ((array)($entry['data']['fields'] ?? []) as $field) {
                $identifier = (string)($field['identifier'] ?? '');
                if ($identifier !== '' && !isset($columns[$identifier])) {
                    $label = trim(html_entity_decode(strip_tags((string)($field['label'] ?? '')), ENT_QUOTES | ENT_HTML5));
                    $columns[$identifier] = $label !== '' ? $label : $identifier;
                }
            }
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            throw new \RuntimeException('Could not open a temporary stream for the CSV export.', 1797240201);
        }
        $write = fn(array $row) => fputcsv($stream, array_map($this->escapeCsvValue(...), $row), self::CSV_SEPARATOR, '"', '');
        $write(array_merge([
            $this->translate('module.export.column.date'),
            $this->translate('module.export.column.language'),
            $this->translate('module.export.column.page'),
        ], array_values($columns)));

        foreach ($entries as $entry) {
            $values = array_fill_keys(array_keys($columns), '');
            foreach ((array)($entry['data']['fields'] ?? []) as $field) {
                $identifier = (string)($field['identifier'] ?? '');
                if ($identifier === '') {
                    continue;
                }
                $files = array_map(static fn(mixed $file): string => (string)($file['name'] ?? ''), (array)($field['files'] ?? []));
                $values[$identifier] = $files !== [] ? implode(', ', $files) : (string)($field['display'] ?? '');
            }
            $write(array_merge([
                date($context['dateFormat'], (int)$entry['crdate']),
                $context['languages'][(int)$entry['language_id']] ?? (string)$entry['language_id'],
                (string)$entry['page_uid'],
            ], array_values($values)));
        }

        rewind($stream);
        $csv = "\xEF\xBB\xBF" . stream_get_contents($stream);
        fclose($stream);
        return $csv;
    }

    /**
     * Prevents spreadsheet programs from interpreting a submitted value as a formula.
     */
    private function escapeCsvValue(string $value): string
    {
        return $value !== '' && str_contains("=+-@\t\r", $value[0]) ? "'" . $value : $value;
    }

    /**
     * @param array{id: int, site: Site} $context
     * @param array<string, int> $details
     */
    private function denyModification(ModuleTemplate $view, array $context, string $action, array $details): ResponseInterface
    {
        $this->logger->warning('Form submission {action} denied for backend user {user} on site {site}.', [
            'action' => $action,
            'user' => (int)($this->getBackendUser()->user['uid'] ?? 0),
            'site' => $context['site']->getIdentifier(),
        ] + $details);
        $view->addFlashMessage($this->translate('module.flash.denied'), '', ContextualFeedbackSeverity::ERROR);
        return new RedirectResponse($this->moduleUri('_default', ['id' => $context['id']]));
    }

    private function flashResult(ModuleTemplate $view, int $failedFiles, string $key, int $submissions, int $files, int $days = 0): void
    {
        $view->addFlashMessage(sprintf($this->translate($key), $submissions, $files, $days));
        if ($failedFiles > 0) {
            $view->addFlashMessage(
                sprintf($this->translate('module.flash.filesFailed'), $failedFiles),
                '',
                ContextualFeedbackSeverity::WARNING
            );
        }
    }

    /**
     * Docheader dropdown "Delete old submissions" with one item per allowed age. The items carry
     * their configuration for submission-selection.js, which confirms and posts to the purge route.
     *
     * @param array{id: int, siteLabel: string} $context
     */
    private function addPurgeButton(ModuleTemplate $view, array $context): void
    {
        $languageService = $this->getLanguageService();
        $dropDown = $this->componentFactory->createDropDownButton()
            ->setLabel($this->translate('module.purge.button'))
            ->setShowLabelText(true)
            ->setIcon($this->iconFactory->getIcon('actions-delete', IconSize::SMALL))
            ->addItem($this->componentFactory->createDropDownHeader()->setLabel($this->translate('module.purge.label')));
        foreach (SubmissionCleanupService::ALLOWED_DAYS as $days) {
            $configuration = [
                'url' => $this->moduleUri('purge', []),
                'id' => $context['id'],
                'days' => $days,
                'title' => $this->translate('module.purge.confirm.title'),
                'content' => sprintf($this->translate('module.purge.confirm.message'), $context['siteLabel'], $days),
                'ok' => $languageService->sL('LLL:EXT:core/Resources/Private/Language/locallang_common.xlf:delete'),
                'cancel' => $languageService->sL('LLL:EXT:core/Resources/Private/Language/locallang_common.xlf:cancel'),
            ];
            $dropDown->addItem(
                $this->componentFactory->createDropDownItem()
                    ->setTag('button')
                    ->setLabel(sprintf($this->translate('module.purge.days'), $days))
                    ->setAttribute('data-siteforms-purge', (string)json_encode($configuration, JSON_THROW_ON_ERROR))
            );
        }
        $view->addButtonToButtonBar($dropDown);
    }

    private function addBackButton(ModuleTemplate $view, string $uri): void
    {
        $view->addButtonToButtonBar($this->componentFactory->createBackButton($uri));
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function moduleUri(string $route, array $parameters): string
    {
        $routeIdentifier = $route === '_default' ? self::MODULE : self::MODULE . '.' . $route;
        return (string)$this->uriBuilder->buildUriFromRoute($routeIdentifier, $parameters);
    }

    private function translate(string $key): string
    {
        return $this->getLanguageService()->sL(self::LLL . $key);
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
