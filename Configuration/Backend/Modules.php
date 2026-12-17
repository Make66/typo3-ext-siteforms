<?php

declare(strict_types=1);

use Taketool\Siteforms\Controller\SubmissionModuleController;

return [
    'siteforms_submissions' => [
        'parent' => 'content',
        'position' => ['after' => 'web_FormFormbuilder'],
        'access' => 'user',
        'workspaces' => 'live',
        'path' => '/module/siteforms/submissions',
        'iconIdentifier' => 'siteforms-module-submissions',
        'labels' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang_mod.xlf',
        'navigationComponent' => '@typo3/backend/tree/page-tree-element',
        'moduleData' => [
            'collapsedForms' => [],
        ],
        'routes' => [
            '_default' => [
                'target' => SubmissionModuleController::class . '::indexAction',
            ],
            'form' => [
                'target' => SubmissionModuleController::class . '::formAction',
            ],
            'show' => [
                'target' => SubmissionModuleController::class . '::showAction',
            ],
            'export' => [
                'target' => SubmissionModuleController::class . '::exportAction',
                'methods' => ['GET', 'POST'],
            ],
            'deleteSelected' => [
                'target' => SubmissionModuleController::class . '::deleteSelectedAction',
                'methods' => ['POST'],
            ],
            'delete' => [
                'target' => SubmissionModuleController::class . '::deleteAction',
                'methods' => ['POST'],
            ],
            'purge' => [
                'target' => SubmissionModuleController::class . '::purgeAction',
                'methods' => ['POST'],
            ],
        ],
    ],
];
