<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Domain\Finishers;

use TYPO3\CMS\Form\Domain\Finishers\ConfirmationFinisher;

/**
 * Core's Confirmation finisher, but a content element that is the form itself is replaced by the
 * confirmation message. See README.md.
 */
final class SafeConfirmationFinisher extends ConfirmationFinisher
{
    protected function executeInternal(): string
    {
        $contentElementUid = (int)$this->parseOption('contentElementUid');
        $ownUid = (int)($this->finisherContext->getRequest()->getAttribute('currentContentObject')?->data['uid'] ?? 0);
        if ($contentElementUid > 0 && $contentElementUid === $ownUid) {
            $this->logger?->warning(
                'The confirmation of form "{form}" shows content element {contentElement}, which is the form itself. The confirmation message is shown instead. Choose another content element.',
                [
                    'form' => $this->finisherContext->getFormRuntime()->getFormDefinition()->getPersistenceIdentifier(),
                    'contentElement' => $contentElementUid,
                ]
            );
            $this->options['contentElementUid'] = 0;
            if (trim((string)$this->parseOption('message')) === '') {
                unset($this->options['message']);
            }
        }
        return parent::executeInternal();
    }
}
