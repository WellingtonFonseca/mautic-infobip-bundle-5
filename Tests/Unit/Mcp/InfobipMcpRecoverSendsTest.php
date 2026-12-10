<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Mcp;

use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Mcp\RecoverSmsSendsTool;
use MauticPlugin\MauticInfobipBundle\Service\SmsRecoverService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * MAU-160: infobip_recover_sms_sends (dryRun default, arg validation, 403/422 -> error).
 */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipMcpRecoverSendsTest extends TestCase
{
    private const RESULT = ['dryRun' => true, 'maxAgeHours' => 48, 'candidates' => 3, 'numbers' => 1];

    private function tool(bool $allowed, ?array $expect = null): RecoverSmsSendsTool
    {
        $recover = $this->createMock(SmsRecoverService::class);
        $recover->method('isAllowed')->willReturn($allowed);
        if (null === $expect) {
            $recover->expects($this->never())->method('recover');
        } else {
            $recover->expects($this->once())->method('recover')->with(...$expect)->willReturn(self::RESULT);
        }
        $controller = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();

        return new RecoverSmsSendsTool($controller, $recover);
    }

    public function testDefaultIsDryRunWithMaxAgeAndCursorFromStart(): void
    {
        $out = $this->tool(true, [48, true, SmsRecoverService::REST_MAX_CALLS, 0])->call([]);

        $this->assertFalse($out['isError']);
        $this->assertSame(3, $out['structuredContent']['candidates']);
    }

    public function testRealRunPassesArgumentsThrough(): void
    {
        $out = $this->tool(true, [6, false, SmsRecoverService::REST_MAX_CALLS, 120])->call(['maxAgeHours' => 6, 'dryRun' => false, 'afterId' => 120]);

        $this->assertFalse($out['isError']);
    }

    public static function badArgs(): array
    {
        return [
            'unknown arg'      => [['foo' => 1]],
            'hours zero'       => [['maxAgeHours' => 0]],
            'hours over 48'    => [['maxAgeHours' => 49]],
            'hours string'     => [['maxAgeHours' => '6']],
            'afterId negative' => [['afterId' => -1]],
            'afterId string'   => [['afterId' => 'x']],
            'dryRun string'    => [['dryRun' => 'false']],
        ];
    }

    #[DataProvider('badArgs')]
    public function testInvalidArgumentsAreErrorsAndNeverRecover(array $args): void
    {
        $this->assertTrue($this->tool(true)->call($args)['isError']);
    }

    public function testPermissionDeniedIsErrorInBothModes(): void
    {
        $this->assertTrue($this->tool(false)->call([])['isError']);
        $this->assertTrue($this->tool(false)->call(['dryRun' => false])['isError']);
    }
}
