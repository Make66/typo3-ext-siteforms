<?php

declare(strict_types=1);

namespace Taketool\Siteforms\EventListener;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Cache\Frontend\FrontendInterface;
use TYPO3\CMS\Form\Event\AfterCurrentPageIsResolvedEvent;

/**
 * Lets a form submission run its finishers only once per request. See README.md.
 */
final readonly class RepeatedFinishGuard
{
    private const CACHE_PREFIX = 'siteforms-finished-';

    public function __construct(
        #[Autowire(service: 'cache.runtime')]
        private FrontendInterface $runtimeCache,
        private LoggerInterface $logger,
    ) {}

    #[AsEventListener('siteforms/repeated-finish-guard')]
    public function __invoke(AfterCurrentPageIsResolvedEvent $event): void
    {
        // A current page means the form is displayed, not finished
        if ($event->currentPage !== null) {
            return;
        }
        $formIdentifier = $event->formRuntime->getIdentifier();
        $cacheIdentifier = self::CACHE_PREFIX . md5($formIdentifier);
        if (!$this->runtimeCache->has($cacheIdentifier)) {
            $this->runtimeCache->set($cacheIdentifier, true);
            return;
        }

        $this->logger->warning(
            'Form "{form}" was finished a second time in the same request, most likely because a finisher (for example the confirmation) renders the form again. The finishers were not run again; the form is shown instead.',
            ['form' => $formIdentifier]
        );
        $event->currentPage = $event->formRuntime->getFormDefinition()->getPageByIndex(0);
    }
}
