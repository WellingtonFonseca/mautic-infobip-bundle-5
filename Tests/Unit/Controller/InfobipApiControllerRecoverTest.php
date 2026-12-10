<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Service\SmsRecoverService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipApiControllerRecoverTest extends TestCase
{
    private function call(array $body, bool $allowed, ?SmsRecoverService $service = null): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $service ??= $this->createMock(SmsRecoverService::class);
        $service->method('isAllowed')->willReturn($allowed);
        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();

        return $c->recoverSendsAction(new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST'], json_encode($body)), $service);
    }

    /** @return array<string, array{0: mixed}> */
    public static function badCursors(): array
    {
        return ['letters' => ['abc'], 'negative' => [-1], 'negative string' => ['-5'], 'decimal' => ['1.5'], 'array' => [[1]], 'float' => [2.5]];
    }

    #[DataProvider('badCursors')]
    public function testInvalidAfterIdIs422AndNothingRuns(mixed $afterId): void
    {
        $service = $this->createMock(SmsRecoverService::class);
        $service->expects($this->never())->method('recover');

        $this->assertSame(422, $this->call(['afterId' => $afterId], true, $service)->getStatusCode());
    }

    public function testValidCursorIsPassedToTheService(): void
    {
        $service = $this->createMock(SmsRecoverService::class);
        $service->expects($this->once())->method('recover')->with(48, false, SmsRecoverService::REST_MAX_CALLS, 42)->willReturn(['nextAfterId' => null]);

        $this->assertSame(200, $this->call(['afterId' => '42', 'dryRun' => false], true, $service)->getStatusCode());
    }

    public function testWithoutPermissionIs403(): void
    {
        $service = $this->createMock(SmsRecoverService::class);
        $service->expects($this->never())->method('recover');

        $this->assertSame(403, $this->call(['afterId' => 1], false, $service)->getStatusCode());
    }
}
