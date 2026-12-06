<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use MauticPlugin\MauticInfobipBundle\Controller\NumberController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class NumberControllerSendTestTest extends TestCase
{
    private function number(bool $published = true, int $id = 5): InfobipNumber
    {
        $n = (new InfobipNumber())->setName('number-controller-send-test · number');
        $n->setIsPublished($published);
        (new \ReflectionProperty($n, 'id'))->setValue($n, $id);

        return $n;
    }

    private function controller(?InfobipNumber $number, InfobipSmsSender $sender, bool $allowed = true): NumberController
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('getEntity')->willReturn($number);
        $factory = $this->createMock(ModelFactory::class);
        $factory->method('getModel')->willReturn($model);
        $translator = $this->createMock(Translator::class);
        $translator->method('trans')->willReturnCallback(static fn (string $id, array $p = []): string => $id.('' !== implode('', $p) ? '|'.implode(',', $p) : ''));
        $security = $this->createMock(CorePermissions::class);
        $security->method('hasEntityAccess')->willReturn($allowed);

        $c = (new \ReflectionClass(NumberController::class))->newInstanceWithoutConstructor();
        foreach (['modelFactory' => $factory, 'translator' => $translator, 'security' => $security] as $prop => $value) {
            (new \ReflectionProperty(\Mautic\CoreBundle\Controller\CommonController::class, $prop))->setValue($c, $value);
        }
        $c->setSender($sender);

        return $c;
    }

    private function post(string $phone): Request
    {
        return new Request([], ['phone' => $phone], [], [], [], ['REQUEST_METHOD' => 'POST']);
    }

    public function testValidPhoneIsSentToDigitsOnlyThroughTheNumberAsTest(): void
    {
        $n      = $this->number();
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->once())->method('send')
            ->with($n, null, '5511988887777', 'mautic.infobip.number.sendtest.message', ['source' => 'test'])
            ->willReturn(['accepted' => true, 'messageId' => 'mid-1', 'error' => null, 'code' => null]);

        $r    = $this->controller($n, $sender)->sendTestAction($this->post('+55 (11) 98888-7777'), 5);
        $json = json_decode((string) $r->getContent(), true);

        $this->assertSame(200, $r->getStatusCode());
        $this->assertTrue($json['ok']);
        $this->assertStringContainsString('mid-1', $json['message']);
    }

    public function testApiRejectionIsReportedAsNotOkWithTheCode(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->method('send')->willReturn(['accepted' => false, 'messageId' => null, 'error' => 'rejected', 'code' => 'EC_INVALID_DESTINATION_ADDRESS']);

        $json = json_decode((string) $this->controller($this->number(), $sender)->sendTestAction($this->post('5511988887777'), 5)->getContent(), true);

        $this->assertFalse($json['ok']);
        $this->assertStringContainsString('EC_INVALID_DESTINATION_ADDRESS', $json['message']);
    }

    /** @return iterable<string, array{string}> */
    public static function badPhones(): iterable
    {
        yield 'empty' => [''];
        yield 'letters' => ['abc12345678'];
        yield 'too short' => ['1234567'];
        yield 'too long' => ['1234567890123456'];
    }

    #[DataProvider('badPhones')]
    public function testInvalidPhoneNeverReachesTheApi(string $phone): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller($this->number(), $sender)->sendTestAction($this->post($phone), 5);

        $this->assertSame(422, $r->getStatusCode());
        $this->assertFalse(json_decode((string) $r->getContent(), true)['ok']);
    }

    public function testInactiveNumberNeverSends(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller($this->number(false), $sender)->sendTestAction($this->post('5511988887777'), 5);

        $this->assertSame(422, $r->getStatusCode());
    }

    public function testWithoutEditPermissionIsForbiddenAndNeverSends(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller($this->number(), $sender, false)->sendTestAction($this->post('5511988887777'), 5);

        $this->assertSame(403, $r->getStatusCode());
    }

    public function testGetRequestIsForbiddenAndNeverSends(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller($this->number(), $sender)->sendTestAction(new Request(['phone' => '5511988887777']), 5);

        $this->assertSame(403, $r->getStatusCode());
    }

    public function testUnknownNumberIs404(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $this->assertSame(404, $this->controller(null, $sender)->sendTestAction($this->post('5511988887777'), 99)->getStatusCode());
    }
}
