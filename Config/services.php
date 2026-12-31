<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use MauticPlugin\KopexaMcpBundle\Security\Permissions\McpPermissions;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    $services->load('MauticPlugin\\KopexaMcpBundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, ['Tests', 'DependencyInjection', 'Handler'])).'}');

    $services->load('MauticPlugin\\KopexaMcpBundle\\Controller\\', '../Controller')
        ->tag('controller.service_arguments');

    $services->set(McpPermissions::class)
        ->tag('mautic.permissions');
};
