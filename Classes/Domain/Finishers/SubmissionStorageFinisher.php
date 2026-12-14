<?php

declare(strict_types=1);

namespace Taketool\Siteforms\Domain\Finishers;

use Taketool\Siteforms\Domain\Repository\SubmissionRepository;
use Taketool\Siteforms\Service\SiteStorageResolver;
use TYPO3\CMS\Core\Routing\PageArguments;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\Entity\SiteLanguage;
use TYPO3\CMS\Extbase\Domain\Model\FileReference;
use TYPO3\CMS\Extbase\Persistence\ObjectStorage;
use TYPO3\CMS\Form\Domain\Finishers\AbstractFinisher;
use TYPO3\CMS\Form\Domain\Finishers\Exception\FinisherException;
use TYPO3\CMS\Form\Domain\Model\Renderable\RootRenderableInterface;
use TYPO3\CMS\Form\Domain\Model\FormElements\FormElementInterface;
use TYPO3\CMS\Form\Domain\Model\Renderable\CompositeRenderableInterface;
use TYPO3\CMS\Form\Domain\Runtime\FormRuntime;
use TYPO3\CMS\Form\Service\FormValueResolver;
use TYPO3\CMS\Form\Service\TranslationService;

/**
 * Stores the submitted values as JSON snapshot on the root page of the current site. See README.md.
 */
final class SubmissionStorageFinisher extends AbstractFinisher
{
    public const DATA_VERSION = 1;

    /** Element types whose values are never stored */
    private const SKIPPED_TYPES = ['Honeypot', 'Password', 'AdvancedPassword', 'StaticText', 'ContentElement'];

    public function __construct(
        private readonly SubmissionRepository $submissionRepository,
        private readonly SiteStorageResolver $siteStorageResolver,
        private readonly FormValueResolver $displayValueResolver,
        private readonly TranslationService $labelTranslator,
    ) {}

    protected function executeInternal()
    {
        $formRuntime = $this->finisherContext->getFormRuntime();
        $request = $this->finisherContext->getRequest();
        $site = $request->getAttribute('site');
        if (!$site instanceof Site) {
            throw new FinisherException('The submission can only be stored for forms rendered inside a site.', 1797240101);
        }
        $language = $formRuntime->getCurrentSiteLanguage() ?? $request->getAttribute('language');
        $routing = $request->getAttribute('routing');
        $formDefinition = $formRuntime->getFormDefinition();
        $formIdentifier = $this->stripContentElementSuffix($formDefinition->getIdentifier(), $request->getAttribute('currentContentObject')?->data['uid'] ?? null);

        $this->submissionRepository->add([
            'pid' => $this->siteStorageResolver->getStoragePid($site),
            'site_identifier' => $site->getIdentifier(),
            'form_identifier' => $formIdentifier,
            'form_persistence_identifier' => $formDefinition->getPersistenceIdentifier(),
            'form_label' => $this->translate($formDefinition, $formRuntime) ?: $formIdentifier,
            'page_uid' => $routing instanceof PageArguments ? $routing->getPageId() : 0,
            'language_id' => $language instanceof SiteLanguage ? $language->getLanguageId() : 0,
            'data' => [
                'version' => self::DATA_VERSION,
                'fields' => $this->collectFields($formRuntime),
            ],
        ]);
        return null;
    }

    /**
     * The form plugin renders the form as "<identifier>-<content element uid>".
     */
    private function stripContentElementSuffix(string $identifier, mixed $contentElementUid): string
    {
        $suffix = '-' . (string)$contentElementUid;
        if ($contentElementUid !== null && $suffix !== '-' && str_ends_with($identifier, $suffix)) {
            return substr($identifier, 0, -strlen($suffix));
        }
        return $identifier;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function collectFields(FormRuntime $formRuntime): array
    {
        $fields = [];
        foreach ($formRuntime->getFormDefinition()->getPages() as $page) {
            if (!$page->isEnabled()) {
                continue;
            }
            foreach ($page->getElementsRecursively() as $element) {
                if ($element instanceof CompositeRenderableInterface
                    || !$element->isEnabled()
                    || in_array($element->getType(), self::SKIPPED_TYPES, true)
                ) {
                    continue;
                }
                $fields[] = $this->buildField($element, $formRuntime->getElementValue($element->getIdentifier()), $formRuntime);
            }
        }
        return $fields;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildField(FormElementInterface $element, mixed $value, FormRuntime $formRuntime): array
    {
        $field = [
            'identifier' => $element->getIdentifier(),
            'label' => $this->translate($element, $formRuntime) ?: $element->getIdentifier(),
            'type' => $element->getType(),
        ];

        $files = $this->extractFiles($value);
        if ($files !== null) {
            $field['value'] = null;
            $field['display'] = implode(', ', array_column($files, 'name'));
            $field['files'] = $files;
            return $field;
        }

        $field['value'] = $this->normalize($value);
        $field['display'] = $this->stringify($this->displayValueResolver->resolveDisplayValue($element, $value, $formRuntime));
        return $field;
    }

    /**
     * @return list<array{uid: int, name: string, size: int, mime: string}>|null null if the value is no upload
     */
    private function extractFiles(mixed $value): ?array
    {
        $references = match (true) {
            $value instanceof FileReference => [$value],
            $value instanceof ObjectStorage => $value->toArray(),
            default => null,
        };
        if ($references === null) {
            return null;
        }
        $files = [];
        foreach ($references as $reference) {
            if (!$reference instanceof FileReference) {
                continue;
            }
            $file = $reference->getOriginalResource()->getOriginalFile();
            $files[] = [
                'uid' => (int)$file->getUid(),
                'name' => $file->getName(),
                'size' => (int)$file->getSize(),
                'mime' => $file->getMimeType(),
            ];
        }
        return $files;
    }

    private function normalize(mixed $value): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::W3C),
            is_array($value) => array_map($this->normalize(...), $value),
            $value instanceof \Stringable => (string)$value,
            default => null,
        };
    }

    private function stringify(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_scalar($value) => (string)$value,
            $value instanceof \DateTimeInterface => $value->format(\DateTimeInterface::W3C),
            is_array($value) => implode(', ', array_filter(array_map($this->stringify(...), $value), static fn(string $item): bool => $item !== '')),
            $value instanceof \Stringable => (string)$value,
            default => '',
        };
    }

    private function translate(RootRenderableInterface $renderable, FormRuntime $formRuntime): string
    {
        $label = $this->labelTranslator->translateFormElementValue($renderable, ['label'], $formRuntime);
        return is_string($label) ? trim($label) : '';
    }
}
