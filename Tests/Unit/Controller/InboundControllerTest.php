<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use MauticPlugin\MauticInfobipBundle\Controller\InboundController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumberRepository;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InboundOptOut;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InboundControllerTest extends TestCase
{
    private function controller(?InfobipNumber $number, InboundOptOut $optOut, ?LoggerInterface $logger = null): InboundController
    {
        $repo = $this->createMock(InfobipNumberRepository::class);
        $repo->method('find')->willReturn($number);
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('getRepository')->willReturn($repo);

        return new InboundController($model, $optOut, $logger ?? $this->createMock(LoggerInterface::class));
    }

    private function number(): InfobipNumber
    {
        return (new InfobipNumber())->ensureReportToken();
    }

    public function testWrongTokenIsForbiddenAndNothingIsProcessed(): void
    {
        $optOut = $this->createMock(InboundOptOut::class);
        $optOut->expects($this->never())->method('handle');
        $n = $this->number();

        $r = $this->controller($n, $optOut)->inboundAction(new Request([], [], [], [], [], [], '{"results":[{"text":"SAIR"}]}'), '1', 'wrong');

        $this->assertSame(403, $r->getStatusCode());
    }

    public function testUnknownNumberIsForbidden(): void
    {
        $optOut = $this->createMock(InboundOptOut::class);
        $optOut->expects($this->never())->method('handle');

        $this->assertSame(403, $this->controller(null, $optOut)->inboundAction(new Request(), '99', 'x')->getStatusCode());
    }

    public function testEachResultIsHandledAndMalformedBodyIsStill200(): void
    {
        $n = $this->number();
        $optOut = $this->createMock(InboundOptOut::class);
        $optOut->expects($this->exactly(2))->method('handle');
        $body = '{"results":[{"from":"5511999999999","text":"SAIR"}, "junk", {"from":"5511888888888","text":"oi"}]}';

        $this->assertSame(200, $this->controller($n, $optOut)->inboundAction(new Request([], [], [], [], [], [], $body), '1', $n->getReportToken())->getStatusCode());

        $none = $this->createMock(InboundOptOut::class);
        $none->expects($this->never())->method('handle');
        $this->assertSame(200, $this->controller($n, $none)->inboundAction(new Request([], [], [], [], [], [], 'not json'), '1', $n->getReportToken())->getStatusCode());
    }

    public function testFailureInOneResultIsLoggedAndStill200SoInfobipDoesNotRetry(): void
    {
        $n = $this->number();
        $optOut = $this->createMock(InboundOptOut::class);
        $optOut->method('handle')->willThrowException(new \RuntimeException('db down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $r = $this->controller($n, $optOut, $logger)->inboundAction(new Request([], [], [], [], [], [], '{"results":[{"text":"SAIR"}]}'), '1', $n->getReportToken());

        $this->assertSame(200, $r->getStatusCode());
    }
}
