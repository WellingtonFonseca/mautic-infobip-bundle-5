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

    public function testTranslationsHaveTheSameKeysInEveryLanguage(): void
    {
        $en = parse_ini_file(self::ROOT.'/Translations/en_US/messages.ini');
        $pt = parse_ini_file(self::ROOT.'/Translations/pt_BR/messages.ini');

        $this->assertNotFalse($en);
        $this->assertNotFalse($pt);
        $this->assertArrayHasKey('mautic.infobip.name', $en);
        $this->assertArrayHasKey('mautic.infobip.description', $en);
        $this->assertSame(array_keys($en), array_keys($pt));
        foreach ($pt as $key => $value) {
            $this->assertNotSame('', trim($value), $key);
        }
    }

    public function testIconsAreValidSquarePngs(): void
    {
        foreach (['icon.png', 'mauticinfobip.png'] as $file) {
            $info = getimagesize(self::ROOT.'/Assets/img/'.$file);
            $this->assertNotFalse($info, $file);
            $this->assertSame(IMAGETYPE_PNG, $info[2], $file);
            $this->assertSame($info[0], $info[1], $file.' must be square');
        }
        $this->assertFileEquals(self::ROOT.'/Assets/img/icon.png', self::ROOT.'/Assets/img/mauticinfobip.png');
    }
}
