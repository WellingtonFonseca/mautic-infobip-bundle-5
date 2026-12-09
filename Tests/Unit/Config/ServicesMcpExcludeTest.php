<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class ServicesMcpExcludeTest extends TestCase
{
    /**
     * Site without the MCP plugin: Mcp/ tools implement its AnnotatedToolInterface, so autoloading them as services breaks the container.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMcpToolsAreNotRegisteredAsServicesWhenTheMcpPluginIsAbsent(): void
    {
        $loaders = spl_autoload_functions();
        foreach ($loaders as $loader) {
            spl_autoload_unregister($loader);
        }
        spl_autoload_register(static function (string $class) use ($loaders): void {
            if (str_starts_with($class, 'MauticPlugin\\MauticMcpBundle\\')) {
                return; // plugin not installed
            }
            foreach ($loaders as $loader) {
                $loader($class);
                if (class_exists($class, false) || interface_exists($class, false) || trait_exists($class, false)) {
                    return;
                }
            }
        });

        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(__DIR__.'/../../../Config')))->load('services.php');

        $ids = array_keys($container->getDefinitions());
        $this->assertSame([], array_values(array_filter($ids, static fn (string $id): bool => str_contains($id, 'MauticInfobipBundle\\Mcp\\'))));
        $this->assertNotEmpty(
            array_filter($ids, static fn (string $id): bool => str_contains($id, 'MauticInfobipBundle\\Service\\')),
            'the exclude must not stop the rest of the plugin from being autoloaded'
        );
    }
}
