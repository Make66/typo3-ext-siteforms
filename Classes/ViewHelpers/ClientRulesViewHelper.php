<?php

declare(strict_types=1);

namespace Taketool\Siteforms\ViewHelpers;

use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Validation\Validator\AbstractValidator;
use TYPO3\CMS\Extbase\Validation\Validator\AlphanumericValidator;
use TYPO3\CMS\Extbase\Validation\Validator\EmailAddressValidator;
use TYPO3\CMS\Extbase\Validation\Validator\FloatValidator;
use TYPO3\CMS\Extbase\Validation\Validator\IntegerValidator;
use TYPO3\CMS\Extbase\Validation\Validator\NotEmptyValidator;
use TYPO3\CMS\Extbase\Validation\Validator\NumberRangeValidator;
use TYPO3\CMS\Extbase\Validation\Validator\NumberValidator;
use TYPO3\CMS\Extbase\Validation\Validator\RegularExpressionValidator;
use TYPO3\CMS\Extbase\Validation\Validator\StringLengthValidator;
use TYPO3\CMS\Extbase\Validation\Validator\TextValidator;
use TYPO3\CMS\Extbase\Validation\Validator\ValidatorInterface;
use TYPO3\CMS\Form\Domain\Model\FormElements\FormElementInterface;
use TYPO3\CMS\Form\Domain\Runtime\FormRuntime;
use TYPO3\CMS\Form\Mvc\Validation\CountValidator;
use TYPO3\CMS\Form\Mvc\Validation\DateRangeValidator;
use TYPO3\CMS\Form\Mvc\Validation\FileSizeValidator;
use TYPO3\CMS\Form\Mvc\Validation\MimeTypeValidator;
use TYPO3\CMS\Form\Service\TranslationService;
use TYPO3\CMS\Form\Utility\DateRangeValidatorPatterns;
use TYPO3\CMS\Form\ViewHelpers\RenderRenderableViewHelper;
use TYPO3Fluid\Fluid\Core\ViewHelper\AbstractViewHelper;

/**
 * Returns the client-side validation rules of a form element as JSON. See README.md.
 */
final class ClientRulesViewHelper extends AbstractViewHelper
{
    public const ARGUMENT_PLACEHOLDER = '{siteforms:value}';

    private const FILE_SIZE_LABELS = ' Bytes| Kilobyte| Megabyte| Gigabyte';

    /** Element types whose value is an array */
    private const MULTI_VALUE_TYPES = ['MultiCheckbox', 'MultiSelect'];

    public function __construct(private readonly TranslationService $translationService) {}

    public function initializeArguments(): void
    {
        $this->registerArgument('element', FormElementInterface::class, 'Form element', true);
    }

    public function render(): string
    {
        /** @var FormElementInterface $element */
        $element = $this->arguments['element'];
        $formRuntime = $this->renderingContext
            ->getViewHelperVariableContainer()
            ->get(RenderRenderableViewHelper::class, 'formRuntime');
        if (!$formRuntime instanceof FormRuntime) {
            return '';
        }

        $mapped = [];
        $hasMimeTypeValidator = false;
        foreach ($element->getValidators() as $validator) {
            $hasMimeTypeValidator = $hasMimeTypeValidator || $validator instanceof MimeTypeValidator;
            array_push($mapped, ...$this->mapValidator($validator, $element));
        }
        if (!$hasMimeTypeValidator) {
            array_push($mapped, ...$this->allowedMimeTypesRule($element));
        }

        $rules = [];
        foreach ($mapped as [$rule, $code, $arguments]) {
            $rule['message'] = $this->translationService->translateFormElementError(
                $element,
                $code,
                $arguments,
                '',
                $formRuntime
            );
            // NumberRange and Number both add the "number" rule.
            $rules[json_encode($rule)] = $rule;
        }
        if ($rules === []) {
            return '';
        }
        return (string)json_encode(array_values($rules), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Core attaches the MimeTypeValidator only while mapping the submitted file
     * (PropertyMappingConfiguration), so it is not yet on the element when the form renders.
     *
     * @return list<array{0: array<string, mixed>, 1: int, 2: list<mixed>}>
     */
    private function allowedMimeTypesRule(FormElementInterface $element): array
    {
        $allowed = $element->getProperties()['allowedMimeTypes'] ?? null;
        if (!in_array($element->getType(), ['FileUpload', 'ImageUpload'], true) || !is_array($allowed)) {
            return [];
        }
        $allowed = array_values(array_filter($allowed));
        if ($allowed === []) {
            return [];
        }
        return [[['type' => 'mimeType', 'allowed' => $allowed], 1471708998, [self::ARGUMENT_PLACEHOLDER]]];
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: int, 2: list<mixed>}>
     */
    private function mapValidator(ValidatorInterface $validator, FormElementInterface $element): array
    {
        $options = $validator instanceof AbstractValidator ? $validator->getOptions() : [];
        $minimum = $options['minimum'] ?? null;
        $maximum = $options['maximum'] ?? null;

        return match (true) {
            $validator instanceof NotEmptyValidator => [[
                ['type' => 'required'],
                $this->requiredErrorCode($element),
                [],
            ]],
            $validator instanceof EmailAddressValidator => [[['type' => 'email'], 1221559976, []]],
            $validator instanceof StringLengthValidator => [$this->stringLengthRule((int)$minimum, (int)$maximum)],
            $validator instanceof NumberRangeValidator => [
                [['type' => 'number'], 1221563685, []],
                [
                    ['type' => 'range', 'min' => min((float)$minimum, (float)$maximum), 'max' => max((float)$minimum, (float)$maximum)],
                    1221561046,
                    [min($minimum, $maximum), max($minimum, $maximum)],
                ],
            ],
            $validator instanceof IntegerValidator => [[['type' => 'integer'], 1221560494, []]],
            $validator instanceof FloatValidator => [[['type' => 'float'], 1221560288, []]],
            $validator instanceof NumberValidator => [[['type' => 'number'], 1221563685, []]],
            $validator instanceof AlphanumericValidator => [[['type' => 'alphanumeric'], 1221551320, []]],
            $validator instanceof TextValidator => [[['type' => 'text'], 1221565786, []]],
            $validator instanceof RegularExpressionValidator => $this->regularExpressionRule((string)($options['regularExpression'] ?? '')),
            $validator instanceof CountValidator => [[
                ['type' => 'count', 'min' => (int)$minimum, 'max' => (int)$maximum],
                1475002994,
                [$minimum, $maximum],
            ]],
            $validator instanceof FileSizeValidator => $this->fileSizeRules((string)$minimum, (string)$maximum),
            $validator instanceof MimeTypeValidator => [[
                ['type' => 'mimeType', 'allowed' => array_values((array)($options['allowedMimeTypes'] ?? []))],
                1471708998,
                [self::ARGUMENT_PLACEHOLDER],
            ]],
            $validator instanceof DateRangeValidator && $element->getType() === 'Date' => $this->dateRangeRules(
                (string)$minimum,
                (string)$maximum,
                (string)($options['format'] ?? 'Y-m-d')
            ),
            default => [],
        };
    }

    /**
     * The code NotEmptyValidator reports for the value this element type submits when empty.
     */
    private function requiredErrorCode(FormElementInterface $element): int
    {
        if (in_array($element->getType(), self::MULTI_VALUE_TYPES, true)) {
            return 1347992400;
        }
        if (in_array($element->getType(), ['FileUpload', 'ImageUpload'], true)) {
            return 1221560910;
        }
        return 1221560718;
    }

    /**
     * @return array{0: array<string, mixed>, 1: int, 2: list<mixed>}
     */
    private function stringLengthRule(int $minimum, int $maximum): array
    {
        $rule = ['type' => 'length', 'min' => $minimum, 'max' => $maximum >= PHP_INT_MAX ? null : $maximum];
        if ($minimum > 0 && $maximum < PHP_INT_MAX) {
            return [$rule, 1428504122, [$minimum, $maximum]];
        }
        if ($minimum > 0) {
            return [$rule, 1238108068, [$minimum]];
        }
        return [$rule, 1238108069, [$maximum]];
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: int, 2: list<mixed>}>
     */
    private function regularExpressionRule(string $pattern): array
    {
        if (strlen($pattern) < 2) {
            return [];
        }
        $start = $pattern[0];
        $end = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'][$start] ?? $start;
        $endPosition = strrpos($pattern, $end);
        if ($endPosition === false || $endPosition === 0 || ctype_alnum($start) || $start === '\\') {
            return [];
        }
        $source = substr($pattern, 1, $endPosition - 1);
        $flags = substr($pattern, $endPosition + 1);
        if (preg_match('/^[imsu]*$/', $flags) !== 1) {
            return [];
        }
        return [[
            ['type' => 'pattern', 'source' => $source, 'flags' => str_replace('u', '', $flags)],
            1221565130,
            [],
        ]];
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: int, 2: list<mixed>}>
     */
    private function fileSizeRules(string $minimum, string $maximum): array
    {
        $rules = [];
        $minimumBytes = (int)GeneralUtility::getBytesFromSizeMeasurement($minimum);
        $maximumBytes = (int)GeneralUtility::getBytesFromSizeMeasurement($maximum);
        if ($minimumBytes > 0) {
            $rules[] = [
                ['type' => 'minFileSize', 'bytes' => $minimumBytes],
                1505305752,
                [GeneralUtility::formatSize($minimumBytes, self::FILE_SIZE_LABELS)],
            ];
        }
        if ($maximumBytes > 0 && $maximumBytes < PHP_INT_MAX) {
            $rules[] = [
                ['type' => 'maxFileSize', 'bytes' => $maximumBytes],
                1505305753,
                [GeneralUtility::formatSize($maximumBytes, self::FILE_SIZE_LABELS)],
            ];
        }
        return $rules;
    }

    /**
     * @return list<array{0: array<string, mixed>, 1: int, 2: list<mixed>}>
     */
    private function dateRangeRules(string $minimum, string $maximum, string $format): array
    {
        $rules = [];
        $minimumDate = $this->parseDate($minimum, $format);
        if ($minimumDate !== null) {
            $rules[] = [
                ['type' => 'minDate', 'date' => $minimumDate->format('Y-m-d')],
                1521293687,
                [$minimumDate->format($format)],
            ];
        }
        $maximumDate = $this->parseDate($maximum, $format);
        if ($maximumDate !== null) {
            $rules[] = [
                ['type' => 'maxDate', 'date' => $maximumDate->format('Y-m-d')],
                1521293686,
                [$maximumDate->format($format)],
            ];
        }
        return $rules;
    }

    private function parseDate(string $value, string $format): ?\DateTime
    {
        if ($value === '') {
            return null;
        }
        $date = \DateTime::createFromFormat($format, $value);
        if (!$date instanceof \DateTime) {
            $date = DateRangeValidatorPatterns::parseRelativeDateExpression($value);
        }
        return $date?->modify('midnight');
    }
}
