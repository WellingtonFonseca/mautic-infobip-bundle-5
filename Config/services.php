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
        ->exclude('../{'.implode(',', array_merge(MauticCoreExtension::DEFAULT_EXCLUDES, ['Integration/MauticInfobipIntegration.php', 'Mcp'])).'}');

    // Excluded above: the MCP tools implement MauticMcpBundle's AnnotatedToolInterface, so they exist only when that plugin is installed.
    if (interface_exists(\MauticPlugin\MauticMcpBundle\Mcp\Tool\AnnotatedToolInterface::class)) {
        foreach (['GetSmsSendTool', 'ListContactSmsSendsTool', 'SendSmsTool', 'ListNumbersTool', 'ListSmsTemplatesTool', 'GetNumberTool', 'GetSmsTemplateTool', 'ListSmsSendsTool', 'ListSmsSendFilterOptionsTool', 'SaveSmsTemplateTool', 'SetSmsTemplatePublishedTool', 'CloneSmsTemplateTool', 'DeleteSmsTemplateTool', 'SaveNumberTool', 'SetNumberPublishedTool', 'CloneNumberTool', 'DeleteNumberTool', 'TestNumberTool', 'SendTestSmsTool', 'RecoverSmsSendsTool'] as $tool) {
            $services->set('MauticPlugin\\MauticInfobipBundle\\Mcp\\'.$tool)->tag('mautic_mcp.tool');
        }
        // Recipes need MarkdownPrompt, which older MCP bundles lack.
        if (class_exists(\MauticPlugin\MauticMcpBundle\Mcp\Prompt\MarkdownPrompt::class)) {
            array_map(static fn (string $mcpRecipe) => $services->set('infobip.mcp.recipe.'.$mcpRecipe, \MauticPlugin\MauticMcpBundle\Mcp\Prompt\MarkdownPrompt::class)->args([__DIR__.'/../Mcp/Recipes/'.$mcpRecipe.'.md'])->tag('mautic_mcp.prompt'), ['infobip-send-sms', 'infobip-sms-troubleshoot', 'infobip-manage-templates', 'infobip-onboard-number', 'infobip-recover-statuses']);
        }
    }

    // Entity repositories (CommonRepository is a ServiceEntityRepository) are services tagged for Doctrine, as in core bundles.
    $services->load('MauticPlugin\\MauticInfobipBundle\\Entity\\', '../Entity/*Repository.php')
        ->tag(Doctrine\Bundle\DoctrineBundle\DependencyInjection\Compiler\ServiceRepositoryCompilerPass::REPOSITORY_SERVICE_TAG);

    // The permission set is found by this tag (core does not autoconfigure it for plugins).
    $services->set(MauticPlugin\MauticInfobipBundle\Security\Permissions\InfobipPermissions::class)
        ->tag('mautic.permissions');

    // Mautic's standard CRUD controller (Controller/NumberController.php) resolves its model by the 'mautic.<bundle>.model.<name>' id.
    $services->alias('mautic.infobip.model.number', MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel::class);

    $services->alias('mautic.infobip.model.smstemplate', MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel::class);
};
