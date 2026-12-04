<?php

declare(strict_types=1);

use Mautic\CoreBundle\DependencyInjection\MauticCoreExtension;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

return function (ContainerConfigurator $configurator): void {
    $services = $configurator->services()
        ->defaults()
        ->autowire()
        ->autoconfigure()
        ->public();

    // Integration/MauticInfobipIntegration.php is registered in Config/config.php (services.integrations) with core's service ids, as every
    // Mautic Integration is, so autowiring does not load it.
    $services->load('MauticPlugin\\MauticInfobipBundle\\', '../')
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, ['Integration/MauticInfobipIntegration.php'])).'}');

    // The permission set is found by this tag (core does not autoconfigure it for plugins).
    $services->get(MauticPlugin\MauticInfobipBundle\Security\Permissions\InfobipPermissions::class)
        ->tag('mautic.permissions');

    // Mautic's standard CRUD controller (Controller/NumberController.php) resolves its model by the 'mautic.<bundle>.model.<name>' id.
    $services->alias('mautic.infobip.model.number', MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel::class);
};
