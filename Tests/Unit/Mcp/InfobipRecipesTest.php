<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Mcp;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipRecipesTest extends TestCase
{
    private const DIR = __DIR__.'/../../../Mcp/Recipes';

    public function testBothRecipesAreRegisteredAsMcpPromptsPointingAtTheirFile(): void
    {
        if (!class_exists(\MauticPlugin\MauticMcpBundle\Mcp\Prompt\MarkdownPrompt::class)) {
            $this->markTestSkipped('MCP plugin not installed: recipes are intentionally not registered');
        }
        $container = new ContainerBuilder();
        (new PhpFileLoader($container, new FileLocator(self::DIR.'/../../Config')))->load('services.php');

        foreach (['infobip-send-sms', 'infobip-sms-troubleshoot'] as $name) {
            $this->assertTrue($container->hasDefinition('infobip.mcp.recipe.'.$name), $name);
            $def = $container->getDefinition('infobip.mcp.recipe.'.$name);
            $this->assertArrayHasKey('mautic_mcp.prompt', $def->getTags());
            $this->assertFileExists($def->getArgument(0));
            $this->assertSame(realpath(self::DIR.'/'.$name.'.md'), realpath($def->getArgument(0)));
        }
    }

    public function testSendRecipeSimulatesFirstAndNeverRetriesTheRealSend(): void
    {
        $text = (string) file_get_contents(self::DIR.'/infobip-send-sms.md');
        $this->assertMatchesRegularExpression('/^name: infobip-send-sms$/m', $text);
        $this->assertGreaterThan(strpos($text, '"dryRun": true'), strpos($text, '"dryRun": false'), 'simulation comes before the real send');
        $this->assertStringContainsString('never retry', $text);
        $this->assertMatchesRegularExpression('/\byes\b/i', $text, 'waits for the user confirmation');
    }

    public function testTroubleshootRecipeUsesTheReadToolsAndDoesNotRetryOptOuts(): void
    {
        $text = (string) file_get_contents(self::DIR.'/infobip-sms-troubleshoot.md');
        $this->assertMatchesRegularExpression('/^name: infobip-sms-troubleshoot$/m', $text);
        $this->assertStringContainsString('infobip_list_contact_sms_sends', $text);
        $this->assertStringContainsString('infobip_get_sms_send', $text);
        $this->assertStringContainsString('do not retry; the contact opted out', $text);
    }
}
