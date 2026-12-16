<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Site forms',
    'description' => 'Stores EXT:form database forms on the root page of their site, prefixes form identifiers with the site identifier and shows only the current site\'s forms in the form plugin; adds accessible client-side validation to frontend forms; stores form submissions per site with a backend module and 30/60/90-day retention cleanup',
    'category' => 'be',
    'state' => 'stable',
    'author' => 'Martin Keller',
    'author_email' => 'martin.keller@taketool.de',
    'author_company' => 'Taketool GmbH',
    'version' => '1.4.0',
    'constraints' => [
        'depends' => [
            'typo3' => '14.3.0-14.99.99',
            'form' => '14.3.0-14.99.99',
        ],
        'conflicts' => [],
        'suggests' => [
            'scheduler' => '14.3.0-14.99.99',
            'dashboard' => '14.3.0-14.99.99',
        ],
    ],
];
