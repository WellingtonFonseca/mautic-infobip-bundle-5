<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Mcp\CloneNumberTool;
use MauticPlugin\MauticInfobipBundle\Mcp\DeleteNumberTool;
use MauticPlugin\MauticInfobipBundle\Mcp\SaveNumberTool;
use MauticPlugin\MauticInfobipBundle\Mcp\SetNumberPublishedTool;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * MAU-130: number write tools (save without apiKey, publish toggle, clone, delete with template guard).
 */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipMcpNumberWritesTest extends TestCase
{
    private function controller(array $denied = []): InfobipApiController
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('isGranted')->willReturnCallback(static fn ($p) => !in_array($p, $denied, true));
        $security->method('hasEntityAccess')->willReturnCallback(static fn ($own) => !in_array($own, $denied, true));
        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CommonController::class, 'security'))->setValue($c, $security);

        return $c;
    }

    private function number(string $key = 'k', bool $published = true): InfobipNumber
    {
        $n = (new InfobipNumber())->setName('number-writes · number')->setSender('S1')->setBaseUrl('https://a.api.infobip.com')->setApiKey($key);
        $n->setIsPublished($published);
        (new \ReflectionProperty($n, 'id'))->setValue($n, 4);

        return $n;
    }

    private function em(?InfobipNumber $number, array $templates = []): EntityManagerInterface
    {
        $numbers = $this->createMock(EntityRepository::class);
        $numbers->method('find')->willReturnCallback(static fn ($id) => $number && 4 === $id ? $number : null);
        $tpls = $this->createMock(EntityRepository::class);
        $tpls->method('findBy')->willReturn($templates);
        $sends = $this->createMock(EntityRepository::class);
        $sends->method('count')->willReturn(7);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $c) => match ($c) {
            InfobipNumber::class      => $numbers,
            InfobipSmsTemplate::class => $tpls,
            InfobipSmsSend::class     => $sends,
            default                   => $tpls,
        });

        return $em;
    }

    private function validator(): ValidatorInterface
    {
        $v = $this->createMock(ValidatorInterface::class);
        $v->method('validate')->willReturn(new ConstraintViolationList());

        return $v;
    }

    private function save(?InfobipNumber $n, InfobipNumberModel $model, array $denied = []): SaveNumberTool
    {
        return new SaveNumberTool($this->controller($denied), $this->em($n), $model, $this->validator(), $this->createMock(TranslatorInterface::class));
    }

    private function publish(?InfobipNumber $n, InfobipNumberModel $model, array $denied = []): SetNumberPublishedTool
    {
        return new SetNumberPublishedTool($this->controller($denied), $this->em($n), $model, $this->validator(), $this->createMock(TranslatorInterface::class));
    }

    private function tpl(): InfobipSmsTemplate
    {
        $t = (new InfobipSmsTemplate())->setName('number-writes · tpl')->setInfobipNumberId(4)->setText('hi');
        (new \ReflectionProperty($t, 'id'))->setValue($t, 11);

        return $t;
    }

    public function testSaveCreateDryRunByDefaultWritesNothingRealRunSavesUnpublishedWithoutKey(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('saveEntity');
        $args = ['name' => 'number-writes · new', 'baseUrl' => 'https://b.api.infobip.com'];
        $dry  = $this->save(null, $model)->call($args);
        $this->assertFalse($dry['isError']);
        $this->assertTrue($dry['structuredContent']['dryRun']);

        $real = $this->save(null, $model)->call($args + ['dryRun' => false]);
        $this->assertFalse($real['isError']);
        $this->assertFalse($real['structuredContent']['dryRun']);
        $this->assertFalse($real['structuredContent']['number']['hasApiKey']);
        $this->assertFalse($real['structuredContent']['number']['published']);
        $this->assertStringNotContainsString('"apiKey"', json_encode($real));
    }

    public function testSaveRefusesApiKeyAndPublishWithoutKeyAndNeverSaves(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');
        $this->assertTrue($this->save(null, $model)->call(['name' => 'x', 'baseUrl' => 'u', 'apiKey' => 'secret', 'dryRun' => false])['isError'], 'apiKey is not a field');
        $this->assertTrue($this->save(null, $model)->call(['name' => 'x', 'baseUrl' => 'u', 'isPublished' => true, 'dryRun' => false])['isError'], 'publish without key');
        $this->assertTrue($this->save($this->number(''), $model)->call(['id' => 4, 'isPublished' => true, 'dryRun' => false])['isError'], 'update publish without key');
    }

    public function testSaveUpdateDryRunPreviewsChangesRealRunPersists(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('saveEntity');
        $dry = $this->save($this->number(), $model)->call(['id' => 4, 'sender' => 'S2']);
        $this->assertFalse($dry['isError']);
        $this->assertTrue($dry['structuredContent']['dryRun']);
        $this->assertSame(['from' => 'S1', 'to' => 'S2'], $dry['structuredContent']['changes']['sender']);

        $real = $this->save($this->number(), $model)->call(['id' => 4, 'sender' => 'S2', 'dryRun' => false]);
        $this->assertFalse($real['isError']);
        $this->assertFalse($real['structuredContent']['dryRun']);
    }

    public function testSaveArgumentValidation(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');
        $tool = $this->save($this->number(), $model);
        foreach ([['name' => 'x'], ['baseUrl' => 'u'], ['id' => 4], ['id' => 0, 'name' => 'x'], ['id' => 4, 'name' => 5], ['id' => 4, 'isPublished' => 'yes'], ['id' => 4, 'name' => 'x', 'dryRun' => 'no'], ['id' => 4, 'bogus' => 1]] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
        $this->assertTrue($this->save(null, $model)->call(['id' => 99, 'name' => 'x', 'dryRun' => false])['isError'], 'unknown id');
    }

    public function testSavePermissionRefusals(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');
        $this->assertTrue($this->save(null, $model, ['infobip:numbers:create'])->call(['name' => 'x', 'baseUrl' => 'u', 'dryRun' => false])['isError']);
        $this->assertTrue($this->save($this->number(), $model, ['infobip:numbers:editown'])->call(['id' => 4, 'name' => 'x', 'dryRun' => false])['isError']);
        $this->assertTrue($this->save($this->number(), $model, ['infobip:numbers:viewown'])->call(['id' => 4, 'name' => 'x', 'dryRun' => false])['isError'], 'cannot view = not found');
    }

    public function testPublishToggleDryRunDefaultAndRealOnlyWithDryRunFalse(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('saveEntity');
        $dry = $this->publish($this->number(), $model)->call(['id' => 4, 'isPublished' => false]);
        $this->assertFalse($dry['isError']);
        $this->assertTrue($dry['structuredContent']['dryRun']);
        $this->assertSame(['from' => true, 'to' => false], $dry['structuredContent']['changes']['isPublished']);

        $real = $this->publish($this->number(), $model)->call(['id' => 4, 'isPublished' => false, 'dryRun' => false]);
        $this->assertFalse($real['isError']);
        $this->assertFalse($real['structuredContent']['dryRun']);
    }

    public function testPublishArgChecksPermissionAndNoKey(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');
        $tool = $this->publish($this->number(), $model);
        foreach ([['id' => 4], ['isPublished' => true], ['id' => 4, 'isPublished' => 'x'], ['id' => 0, 'isPublished' => true], ['id' => 4, 'isPublished' => true, 'dryRun' => 1], ['id' => 4, 'isPublished' => true, 'x' => 1]] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
        $this->assertTrue($this->publish($this->number(), $model, ['infobip:numbers:editown'])->call(['id' => 4, 'isPublished' => false, 'dryRun' => false])['isError']);
        $this->assertTrue($this->publish($this->number('', false), $model)->call(['id' => 4, 'isPublished' => true, 'dryRun' => false])['isError'], 'no key');
    }

    public function testCloneDryRunDoesNotSaveRealSavesUnpublishedCopyWithoutLeakingKey(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('saveEntity');
        $tool = new CloneNumberTool($this->controller(), $this->em($this->number()), $model);
        $dry  = $tool->call(['id' => 4]);
        $this->assertFalse($dry['isError']);
        $this->assertTrue($dry['structuredContent']['dryRun']);

        $real = $tool->call(['id' => 4, 'dryRun' => false]);
        $this->assertFalse($real['isError']);
        $this->assertFalse($real['structuredContent']['number']['published']);
        $this->assertFalse($real['structuredContent']['number']['hasApiKey']);
        $this->assertFalse($dry['structuredContent']['number']['hasApiKey'] ?? false);
        $this->assertStringNotContainsString('"apiKey"', json_encode($real));

        foreach ([[], ['id' => 0], ['id' => 4, 'dryRun' => 'x'], ['id' => 4, 'z' => 1]] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
    }

    public function testClonePermissionRefusal(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('saveEntity');
        $this->assertTrue((new CloneNumberTool($this->controller(['infobip:numbers:create']), $this->em($this->number()), $model))->call(['id' => 4, 'dryRun' => false])['isError']);
        $this->assertTrue((new CloneNumberTool($this->controller(), $this->em(null), $model))->call(['id' => 4, 'dryRun' => false])['isError'], 'unknown id');
    }

    public function testDeleteWithTemplatesDryIsOkWouldDeleteFalseRealIsErrorNeverDeletes(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('deleteEntity');
        $em  = $this->em($this->number(), [$this->tpl()]);
        $dry = (new DeleteNumberTool($this->controller(), $em, $model))->call(['id' => 4]);
        $this->assertFalse($dry['isError']);
        $this->assertFalse($dry['structuredContent']['wouldDelete']);
        $this->assertSame(1, $dry['structuredContent']['templateCount']);
        $this->assertSame('number-writes · tpl', $dry['structuredContent']['templates'][0]['name']);

        $real = (new DeleteNumberTool($this->controller(), $em, $model))->call(['id' => 4, 'dryRun' => false]);
        $this->assertTrue($real['isError']);
        $this->assertStringContainsString('number-writes · tpl', json_encode($real, JSON_UNESCAPED_UNICODE));
    }

    public function testDeleteFreeNumberDryRunKeepsRealDeletes(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->once())->method('deleteEntity');
        $tool = new DeleteNumberTool($this->controller(), $this->em($this->number()), $model);
        $dry  = $tool->call(['id' => 4]);
        $this->assertFalse($dry['isError']);
        $this->assertTrue($dry['structuredContent']['wouldDelete']);
        $this->assertSame(7, $dry['structuredContent']['sendCount']);

        $real = $tool->call(['id' => 4, 'dryRun' => false]);
        $this->assertTrue($real['structuredContent']['deleted']);
    }

    public function testDeleteArgChecksAndPermissionRefusal(): void
    {
        $model = $this->createMock(InfobipNumberModel::class);
        $model->expects($this->never())->method('deleteEntity');
        $tool = new DeleteNumberTool($this->controller(), $this->em($this->number()), $model);
        foreach ([[], ['id' => 0], ['id' => 'a'], ['id' => 4, 'dryRun' => 'x'], ['id' => 4, 'k' => 1]] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
        $this->assertTrue((new DeleteNumberTool($this->controller(['infobip:numbers:deleteown']), $this->em($this->number()), $model))->call(['id' => 4, 'dryRun' => false])['isError']);
        $this->assertTrue((new DeleteNumberTool($this->controller(), $this->em(null), $model))->call(['id' => 4, 'dryRun' => false])['isError'], 'unknown id');
    }
}
