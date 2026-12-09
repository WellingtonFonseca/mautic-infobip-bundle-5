<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipApiControllerTestNumberTest extends TestCase
{
    /** @param array<string,bool> $grants permission-key => granted */
    private function controller(array $grants = []): InfobipApiController
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('hasEntityAccess')->willReturnCallback(
            fn (string $own) => $grants[$own] ?? true
        );

        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CommonController::class, 'security'))->setValue($c, $security);

        return $c;
    }

    private function number(bool $published = true): InfobipNumber
    {
        $n = (new InfobipNumber())->setName('infobip-api-test-number · number')->setBaseUrl('https://a.api.infobip.com')->setApiKey('secret-key');
        $n->setIsPublished($published);
        (new \ReflectionProperty($n, 'id'))->setValue($n, 7);

        return $n;
    }

    private function em(?InfobipNumber $number): EntityManagerInterface
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('find')->willReturn($number);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        return $em;
    }

    private function translator(): TranslatorInterface
    {
        $t = $this->createMock(TranslatorInterface::class);
        $t->method('trans')->willReturnCallback(fn (string $k) => $k);

        return $t;
    }

    private function req(array $body): Request
    {
        return new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST'], json_encode($body));
    }

    private function json(JsonResponse $r): array
    {
        return json_decode((string) $r->getContent(), true);
    }

    public function testTestNumberNotViewableIs404AndNoProbe(): void
    {
        $client = $this->createMock(InfobipClient::class);
        $client->expects($this->never())->method('checkPermissions');

        $r = $this->controller(['infobip:numbers:viewown' => false])->testNumberAction(
            $this->em($this->number()), $this->createMock(InfobipNumberModel::class), $client, $this->translator(), 7
        );

        $this->assertSame(404, $r->getStatusCode());
    }

    public function testTestNumberMissingIs404(): void
    {
        $r = $this->controller()->testNumberAction(
            $this->em(null), $this->createMock(InfobipNumberModel::class), $this->createMock(InfobipClient::class), $this->translator(), 7
        );

        $this->assertSame(404, $r->getStatusCode());
    }

    public function testTestNumberWithoutEditAccessDoesNotSaveFlags(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('getRepository');
        $client = $this->createMock(InfobipClient::class);
        $client->method('checkPermissions')->willReturn(['error' => null, 'passed' => ['a'], 'failed' => [], 'flags' => []]);

        $r = $this->controller(['infobip:numbers:editown' => false])->testNumberAction(
            $this->em($this->number()), $model, $client, $this->translator(), 7
        );

        $b = $this->json($r);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertFalse($b['saved']);
        $this->assertTrue($b['ok']);
        $this->assertStringNotContainsString('secret-key', (string) $r->getContent());
    }

    public function testSendTestNumberNotViewableIs404AndNothingSent(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller(['infobip:numbers:viewown' => false])->sendTestNumberAction(
            $this->req(['phone' => '+5511999998888']), $this->em($this->number()), $sender, $this->translator(), 7
        );

        $this->assertSame(404, $r->getStatusCode());
    }

    public function testSendTestNumberWithoutEditAccessIs403(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller(['infobip:numbers:editown' => false])->sendTestNumberAction(
            $this->req(['phone' => '+5511999998888']), $this->em($this->number()), $sender, $this->translator(), 7
        );

        $this->assertSame(403, $r->getStatusCode());
    }

    public function testSendTestNumberUnpublishedIs422(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller()->sendTestNumberAction(
            $this->req(['phone' => '+5511999998888']), $this->em($this->number(false)), $sender, $this->translator(), 7
        );

        $this->assertSame(422, $r->getStatusCode());
    }

    public static function nonStringPhones(): iterable
    {
        yield 'array' => [['5511999998888']];
        yield 'bool true' => [true];
        yield 'bool false' => [false];
        yield 'float' => [5511999998888.5];
    }

    #[DataProvider('nonStringPhones')]
    public function testSendTestNumberNonStringPhoneIs422AndNothingSent(mixed $phone): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller()->sendTestNumberAction(
            $this->req(['phone' => $phone]), $this->em($this->number()), $sender, $this->translator(), 7
        );

        $this->assertSame(422, $r->getStatusCode());
        $this->assertStringContainsString('phone: must be a string', (string) $r->getContent());
    }

    public function testSendTestNumberInvalidPhoneIs422(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->never())->method('send');

        $r = $this->controller()->sendTestNumberAction(
            $this->req(['phone' => '123']), $this->em($this->number()), $sender, $this->translator(), 7
        );

        $this->assertSame(422, $r->getStatusCode());
    }

    public function testSendTestNumberValidPhoneSendsStrippedWithSourceTest(): void
    {
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($this->once())->method('send')->with(
            $this->isInstanceOf(InfobipNumber::class), null, '5511999998888', $this->anything(), ['source' => 'test']
        )->willReturn(['accepted' => true, 'messageId' => 'm-1']);

        $r = $this->controller()->sendTestNumberAction(
            $this->req(['phone' => '+55 (11) 99999-8888']), $this->em($this->number()), $sender, $this->translator(), 7
        );

        $this->assertSame(200, $r->getStatusCode());
        $this->assertTrue($this->json($r)['ok']);
        $this->assertSame('m-1', $this->json($r)['messageId']);
    }
}
