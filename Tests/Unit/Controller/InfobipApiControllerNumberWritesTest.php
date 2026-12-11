<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipApiControllerNumberWritesTest extends TestCase
{
    private function controller(): InfobipApiController
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('hasEntityAccess')->willReturn(true);
        $security->method('isGranted')->willReturn(true);

        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CommonController::class, 'security'))->setValue($c, $security);

        return $c;
    }

    private function number(string $key, bool $published, array $permissions = []): InfobipNumber
    {
        $n = (new InfobipNumber())->setName('infobip-api-number-writes · number')->setBaseUrl('https://a.api.infobip.com')->setApiKey($key);
        $n->setIsPublished($published);
        $n->setPermissions($permissions);
        (new \ReflectionProperty($n, 'id'))->setValue($n, 7);

        return $n;
    }

    private function em(?InfobipNumber $number, array $templates = []): EntityManagerInterface
    {
        $numbers = $this->createMock(EntityRepository::class);
        $numbers->method('find')->willReturn($number);
        $tpl = $this->createMock(EntityRepository::class);
        $tpl->method('findBy')->willReturn($templates);
        $sends = $this->createMock(EntityRepository::class);
        $sends->method('count')->willReturn(3);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(fn (string $c) => match ($c) {
            InfobipNumber::class      => $numbers,
            InfobipSmsTemplate::class => $tpl,
            InfobipSmsSend::class     => $sends,
        });

        return $em;
    }

    private function validator(): ValidatorInterface
    {
        $v = $this->createMock(ValidatorInterface::class);
        $v->method('validate')->willReturn(new ConstraintViolationList());

        return $v;
    }

    private function req(array $body): Request
    {
        return new Request([], [], [], [], [], ['REQUEST_METHOD' => 'POST'], json_encode($body));
    }

    private function json(JsonResponse $r): array
    {
        return json_decode((string) $r->getContent(), true);
    }

    public function testPostCreatesUnpublishedNumberWithEmptySenderAndNoKey(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('saveEntity')->with($this->callback(
            fn (InfobipNumber $n) => '' === $n->getSender() && !$n->isPublished() && '' === (string) $n->getApiKey()
        ));

        $r = $this->controller()->createNumberAction(
            $this->req(['name' => 'infobip-api-number-writes · create', 'baseUrl' => 'https://a.api.infobip.com']),
            $this->em(null), $model, $this->validator(), $this->createMock(TranslatorInterface::class)
        );

        $b = $this->json($r);
        $this->assertSame(201, $r->getStatusCode());
        $this->assertFalse($b['number']['published']);
        $this->assertSame('', $b['number']['sender']);
        $this->assertFalse($b['number']['hasApiKey']);
    }

    public function testPostPublishedWithoutKeyIs422AndNothingSaved(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');

        $r = $this->controller()->createNumberAction(
            $this->req(['name' => 'infobip-api-number-writes · publish', 'baseUrl' => 'https://a.api.infobip.com', 'isPublished' => true]),
            $this->em(null), $model, $this->validator(), $this->createMock(TranslatorInterface::class)
        );

        $this->assertSame(422, $r->getStatusCode());
        $this->assertStringContainsString('isPublished', $this->json($r)['errors'][0]['message']);
    }

    public function testPostWithApiKeyIsRefused(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');

        $r = $this->controller()->createNumberAction(
            $this->req(['name' => 'x', 'apiKey' => 'secret']),
            $this->em(null), $model, $this->validator(), $this->createMock(TranslatorInterface::class)
        );

        $this->assertSame(422, $r->getStatusCode());
    }

    public function testPatchPublishWithoutKeyIs422AndNumberStaysUnpublishedInDb(): void
    {
        $n  = $this->number('', false);
        $em = $this->em($n);
        $em->expects($this->once())->method('refresh')->with($n);
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');

        $r = $this->controller()->updateNumberAction(
            $this->req(['isPublished' => true]), $em, $model, $this->validator(), $this->createMock(TranslatorInterface::class), 7
        );

        $this->assertSame(422, $r->getStatusCode());
    }

    public function testPatchPublishWithKeyIsSaved(): void
    {
        $n     = $this->number('enc-key', false);
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('saveEntity');

        $r = $this->controller()->updateNumberAction(
            $this->req(['isPublished' => true]), $this->em($n), $model, $this->validator(), $this->createMock(TranslatorInterface::class), 7
        );

        $this->assertSame(200, $r->getStatusCode());
        $this->assertTrue($this->json($r)['number']['published']);
    }

    public function testPatchBaseUrlDryRunShowsPermissionsClearedAndSavesNothing(): void
    {
        $n  = $this->number('enc-key', true, ['send' => true, 'balance' => true]);
        $em = $this->em($n);
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');

        $r = $this->controller()->updateNumberAction(
            $this->req(['baseUrl' => 'https://b.api.infobip.com', 'dryRun' => true]), $em, $model, $this->validator(), $this->createMock(TranslatorInterface::class), 7
        );

        $b = $this->json($r);
        $this->assertTrue($b['dryRun']);
        $this->assertSame('https://b.api.infobip.com', $b['changes']['baseUrl']['to']);
        $this->assertSame([], $b['changes']['permissions']['to']);
        $this->assertSame(['send' => true, 'balance' => true], $b['changes']['permissions']['from']);
        $this->assertSame([], $b['number']['permissions']);
    }

    public function testPatchBaseUrlDryRunKeepsUnpublishedNumberUnpublished(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');

        $r = $this->controller()->updateNumberAction(
            $this->req(['baseUrl' => 'https://b.api.infobip.com', 'isPublished' => true, 'dryRun' => true]),
            $this->em($this->number('enc-key', false)), $model, $this->validator(), $this->createMock(TranslatorInterface::class), 7
        );

        $b = $this->json($r);
        $this->assertFalse($b['number']['published']);
        $this->assertFalse($b['number']['hasApiKey']);
        $this->assertArrayNotHasKey('isPublished', $b['changes']);
    }

    public function testPatchBaseUrlAndPublishSavesOnceAndReturnsRealSavedChanges(): void
    {
        $n     = $this->number('enc-key', false, ['send' => true]);
        $model = $this->createMock(InfobipNumberModel::class);
        // like the real model: a Base URL change clears key, permissions and the published flag
        $model->expects($this->once())->method('saveEntity')->willReturnCallback(static function (InfobipNumber $x): void {
            $x->setApiKey('');
            $x->setPermissions([]);
            $x->setIsPublished(false);
        });

        $r = $this->controller()->updateNumberAction(
            $this->req(['baseUrl' => 'https://b.api.infobip.com', 'isPublished' => true]),
            $this->em($n), $model, $this->validator(), $this->createMock(TranslatorInterface::class), 7
        );

        $b = $this->json($r);
        $this->assertSame(200, $r->getStatusCode());
        $this->assertFalse($b['dryRun']);
        $this->assertSame('https://b.api.infobip.com', $b['changes']['baseUrl']['to']);
        $this->assertSame(['from' => true, 'to' => false], $b['changes']['hasApiKey']);
        $this->assertSame([], $b['changes']['permissions']['to']);
        $this->assertArrayNotHasKey('isPublished', $b['changes']);
        $this->assertFalse($b['number']['published']);
        $this->assertFalse($b['number']['hasApiKey']);
    }

    public function testCloneDryRunHasNoApiKeyAndSavesNothing(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');

        $r = $this->controller()->cloneNumberAction($this->req(['dryRun' => true]), $this->em($this->number('enc-key', true)), $model, 7);

        $b = $this->json($r);
        $this->assertTrue($b['dryRun']);
        $this->assertFalse($b['number']['hasApiKey']);
        $this->assertStringNotContainsString('enc-key', (string) $r->getContent());
    }

    public function testDeleteWithTemplatesIs409AndNothingDeleted(): void
    {
        $t = (new InfobipSmsTemplate())->setName('infobip-api-number-writes · template');
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('deleteEntity');

        $r = $this->controller()->deleteNumberAction(new Request(), $this->em($this->number('k', true), [$t]), $model, 7);

        $b = $this->json($r);
        $this->assertSame(409, $r->getStatusCode());
        $this->assertSame(1, $b['templateCount']);
        $this->assertSame(3, $b['sendCount']);
        $this->assertFalse($b['wouldDelete']);
    }

    public function testDeleteWithoutTemplatesDeletes(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('deleteEntity');

        $r = $this->controller()->deleteNumberAction(new Request(), $this->em($this->number('k', true)), $model, 7);

        $this->assertSame(200, $r->getStatusCode());
        $this->assertTrue($this->json($r)['deleted']);
    }

    public function testCloneIsUnpublishedWithClearedPermissionsAndDropsApiKey(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('saveEntity');

        $r = $this->controller()->cloneNumberAction(
            $this->req([]), $this->em($this->number('enc-key', true, ['send' => true])), $model, 7
        );

        $b = $this->json($r);
        $this->assertSame(201, $r->getStatusCode());
        $this->assertFalse($b['number']['published']);
        $this->assertSame([], $b['number']['permissions']);
        $this->assertFalse($b['number']['hasApiKey']);
        $this->assertStringNotContainsString('enc-key', (string) $r->getContent());
    }
}
