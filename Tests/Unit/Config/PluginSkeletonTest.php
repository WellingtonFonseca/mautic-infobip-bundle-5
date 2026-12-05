<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Config;

use MauticPlugin\MauticInfobipBundle\Integration\MauticInfobipIntegration;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class PluginSkeletonTest extends TestCase
{
    private const ROOT = __DIR__.'/../../..';

    public function testIntegrationServiceIsRegisteredWithEveryConstructorArgument(): void
    {
        $config = require self::ROOT.'/Config/config.php';

        $service = $config['services']['integrations']['mautic.integration.mauticinfobip'] ?? null;
        $this->assertNotNull($service, 'core resolves the integration by mautic.integration.<name in lower case>');
        $this->assertSame(MauticInfobipIntegration::class, $service['class']);

        $required = (new \ReflectionClass(MauticInfobipIntegration::class))->getConstructor()->getNumberOfRequiredParameters();
        $this->assertCount($required, $service['arguments'], 'a missing argument breaks the whole container');
    }

    public function testComposerDeclaresAMauticPluginInstalledAsMauticInfobipBundle(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('mautic-plugin', $composer['type']);
        $this->assertSame('MauticInfobipBundle', $composer['extra']['install-directory-name']);
    }
}
