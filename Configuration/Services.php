<?php

declare(strict_types=1);

use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Taketool\Siteforms\Widgets\LatestSubmissionsWidget;
use TYPO3\CMS\Dashboard\WidgetRegistry;

return static function (ContainerConfigurator $configurator, ContainerBuilder $containerBuilder): void {
    // EXT:dashboard is optional; registering the widget without it would break the container
    if (!$containerBuilder->hasDefinition(WidgetRegistry::class)) {
        return;
    }
    $configurator->services()
        ->set('dashboard.widget.siteforms_latest_submissions')
        ->class(LatestSubmissionsWidget::class)
        ->autowire()
        ->arg('$options', ['limit' => 5])
        ->tag('dashboard.widget', [
            'identifier' => 'siteforms_latest_submissions',
            'groupNames' => 'general',
            'title' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang.xlf:widget.latestSubmissions.title',
            'description' => 'LLL:EXT:siteforms/Resources/Private/Language/locallang.xlf:widget.latestSubmissions.description',
            'iconIdentifier' => 'siteforms-module-submissions',
            'height' => 'medium',
            'width' => 'medium',
        ]);
};
