<?php

declare(strict_types=1);

namespace Taketool\Siteforms\EventListener;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Configuration\ExtensionConfiguration;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Core\Utility\MailUtility;
use TYPO3\CMS\Form\Event\BeforeEmailFinisherInitializedEvent;

/**
 * Sends form mails from the installation's sender address and keeps the configured sender as
 * Reply-To. See README.md, "Sender address".
 */
final readonly class EnforcedSenderAddress
{
    public function __construct(
        private ExtensionConfiguration $extensionConfiguration,
        private LoggerInterface $logger,
    ) {}

    #[AsEventListener('siteforms/enforced-sender-address')]
    public function __invoke(BeforeEmailFinisherInitializedEvent $event): void
    {
        $systemAddress = trim((string)($GLOBALS['TYPO3_CONF_VARS']['MAIL']['defaultMailFromAddress'] ?? ''));
        if (!GeneralUtility::validEmail($systemAddress) || !$this->isEnabled()) {
            return;
        }
        $formRuntime = $event->getFinisherContext()->getFormRuntime();
        if (($formRuntime->getFormDefinition()->getRenderingOptions()['siteformsEnforceSender'] ?? true) === false) {
            return;
        }

        $options = $event->getOptions();
        $sender = trim(is_string($options['senderAddress'] ?? null) ? $options['senderAddress'] : '');
        if ($this->isAllowed($sender, $systemAddress)) {
            return;
        }

        $senderName = is_string($options['senderName'] ?? null) ? $options['senderName'] : '';
        if ($sender !== '' && empty($options['replyToRecipients'])) {
            $options['replyToRecipients'] = [$sender => $senderName];
        }
        $options['senderAddress'] = $systemAddress;
        if ($senderName === '') {
            $options['senderName'] = MailUtility::getSystemFromName() ?? '';
        }
        $event->setOptions($options);

        if ($sender !== '') {
            $this->logger->warning(
                'Form "{form}": the sender address "{sender}" is not allowed and was replaced by "{system}". The original sender is used as Reply-To unless the form sets one.',
                ['form' => $formRuntime->getIdentifier(), 'sender' => $sender, 'system' => $systemAddress]
            );
        }
    }

    private function isEnabled(): bool
    {
        try {
            return (bool)$this->extensionConfiguration->get('siteforms', 'enforceSender');
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Placeholders such as {email} are never allowed: their value comes from the visitor.
     */
    private function isAllowed(string $sender, string $systemAddress): bool
    {
        if ($sender === '' || !GeneralUtility::validEmail($sender)) {
            return false;
        }
        $sender = strtolower($sender);
        if ($sender === strtolower($systemAddress)) {
            return true;
        }
        try {
            $list = (string)$this->extensionConfiguration->get('siteforms', 'allowedSenderAddresses');
        } catch (\Throwable) {
            return false;
        }
        $domain = substr($sender, (int)strrpos($sender, '@'));
        foreach (GeneralUtility::trimExplode(',', strtolower($list), true) as $entry) {
            if ($entry === $sender || ($entry[0] === '@' && $entry === $domain)) {
                return true;
            }
        }
        return false;
    }
}
