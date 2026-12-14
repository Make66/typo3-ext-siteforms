<?php

return [
    'ctrl' => [
        'title' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_db.xlf:tx_siteforms_submission',
        'label' => 'form_label',
        'label_alt' => 'form_identifier',
        'crdate' => 'crdate',
        'default_sortby' => 'crdate DESC',
        'readOnly' => true,
        'hideTable' => true,
        'typeicon_classes' => [
            'default' => 'content-form',
        ],
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'columns' => [
        'site_identifier' => [
            'label' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_db.xlf:tx_siteforms_submission.site_identifier',
            'config' => ['type' => 'input', 'size' => 30, 'max' => 255, 'readOnly' => true],
        ],
        'form_identifier' => [
            'label' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_db.xlf:tx_siteforms_submission.form_identifier',
            'config' => ['type' => 'input', 'size' => 30, 'max' => 255, 'readOnly' => true],
        ],
        'form_persistence_identifier' => [
            'label' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_db.xlf:tx_siteforms_submission.form_persistence_identifier',
            'config' => ['type' => 'input', 'size' => 30, 'max' => 255, 'readOnly' => true],
        ],
        'form_label' => [
            'label' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_db.xlf:tx_siteforms_submission.form_label',
            'config' => ['type' => 'input', 'size' => 30, 'max' => 255, 'readOnly' => true],
        ],
        'page_uid' => [
            'label' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_db.xlf:tx_siteforms_submission.page_uid',
            'config' => ['type' => 'number', 'readOnly' => true],
        ],
        'language_id' => [
            'label' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_db.xlf:tx_siteforms_submission.language_id',
            'config' => ['type' => 'number', 'readOnly' => true],
        ],
        'data' => [
            'label' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_db.xlf:tx_siteforms_submission.data',
            'config' => ['type' => 'json', 'readOnly' => true],
        ],
    ],
    'types' => [
        '0' => [
            'showitem' => 'form_label, form_identifier, form_persistence_identifier, site_identifier, page_uid, language_id, data',
        ],
    ],
];
