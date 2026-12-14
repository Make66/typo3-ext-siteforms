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
use TYPO3\CMS\Backend\Routing\UriBuilder;
use TYPO3\CMS\Backend\Template\Components\ComponentFactory;
use TYPO3\CMS\Backend\Template\ModuleTemplate;
use TYPO3\CMS\Backend\Template\ModuleTemplateFactory;
use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Http\RedirectResponse;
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

    public function __construct(
        private ModuleTemplateFactory $moduleTemplateFactory,
        private ComponentFactory $componentFactory,
        private UriBuilder $uriBuilder,
        private SubmissionRepository $submissionRepository,
        private SubmissionCleanupService $cleanupService,
        private SiteStorageResolver $siteStorageResolver,
        private ResourceFactory $resourceFactory,
        private LoggerInterface $logger,
    ) {}

    public function indexAction(ServerRequestInterface $request): ResponseInterface
    {
        $view = $this->createView($request);
        $context = $this->resolveContext($request, $view);
        if ($context === null) {
            return $view->renderResponse('SubmissionModule/Message');
        }

        $forms = $this->submissionRepository->findFormsByPid($context['pid']);
        foreach ($forms as $index => $form) {
            $entries = $this->submissionRepository->findByForm($context['pid'], $form['form_identifier'], self::ENTRIES_PER_GROUP);
            $forms[$index]['entries'] = array_map($this->addPreview(...), $entries);
            $forms[$index]['hasMore'] = $form['count'] > self::ENTRIES_PER_GROUP;
        }

        $view->assignMultiple($context + [
            'forms' => $forms,
            'allowedDays' => SubmissionCleanupService::ALLOWED_DAYS,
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
