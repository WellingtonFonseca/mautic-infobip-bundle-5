<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\Mcp\AbstractInfobipTool;
use MauticPlugin\MauticInfobipBundle\Mcp\CloneSmsTemplateTool;
use MauticPlugin\MauticInfobipBundle\Mcp\DeleteSmsTemplateTool;
use MauticPlugin\MauticInfobipBundle\Mcp\SaveSmsTemplateTool;
use MauticPlugin\MauticInfobipBundle\Mcp\SetSmsTemplatePublishedTool;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use MauticPlugin\MauticInfobipBundle\Service\SmsTemplateUsageFinder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * MAU-111: template write tools (save, publish toggle, clone, delete with in-use guard).
 */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipMcpTemplateWritesTest extends TestCase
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

    private function number(): InfobipNumber
    {
        $n = (new InfobipNumber())->setName('template-writes · number')->setSender('S1')->setApiKey('k');
        $n->setIsPublished(true);
        (new \ReflectionProperty($n, 'id'))->setValue($n, 4);

        return $n;
    }

    private function template(bool $published = false): InfobipSmsTemplate
    {
        $t = (new InfobipSmsTemplate())->setName('template-writes · tpl')->setInfobipNumberId(4)->setText('hello');
        $t->setIsPublished($published);
        (new \ReflectionProperty($t, 'id'))->setValue($t, 11);

        return $t;
    }

    private function em(?InfobipSmsTemplate $tpl): EntityManagerInterface
    {
        $numbers = $this->createMock(EntityRepository::class);
        $numbers->method('find')->willReturnCallback(fn ($id) => 4 === $id ? $this->number() : null);
        $templates = $this->createMock(EntityRepository::class);
        $templates->method('find')->willReturnCallback(static fn ($id) => $tpl && 11 === $id ? $tpl : null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $c) => InfobipNumber::class === $c ? $numbers : $templates);

        return $em;
    }

    private function validator(): ValidatorInterface
    {
        $v = $this->createMock(ValidatorInterface::class);
        $v->method('validate')->willReturn(new ConstraintViolationList());

        return $v;
    }

    private function usages(bool $inUse, array $list = []): SmsTemplateUsageFinder
    {
        $u = $this->createMock(SmsTemplateUsageFinder::class);
        $u->method('isInUse')->willReturn($inUse);
        $u->method('findUsages')->willReturn($list);

        return $u;
    }

    private function save(?InfobipSmsTemplate $tpl, ?InfobipSmsTemplateModel $model = null, array $denied = []): SaveSmsTemplateTool
    {
        return new SaveSmsTemplateTool($this->controller($denied), $this->em($tpl), $model ?? $this->createMock(InfobipSmsTemplateModel::class), $this->validator(), $this->createMock(TranslatorInterface::class));
    }

    private function publish(?InfobipSmsTemplate $tpl, InfobipSmsTemplateModel $model): SetSmsTemplatePublishedTool
    {
        return new SetSmsTemplatePublishedTool($this->controller(), $this->em($tpl), $model, $this->validator(), $this->createMock(TranslatorInterface::class));
    }

    public function testSaveUpdateDryRunDoesNotPersistAndRealRunPersistsChanges(): void
    {
        $model = $this->createMock(InfobipSmsTemplateModel::class);
        $model->expects($this->once())->method('saveEntity');
        $dry = $this->save($this->template(), $model)->call(['id' => 11, 'text' => 'bye']);
        $this->assertFalse($dry['isError']);
        $this->assertTrue($dry['structuredContent']['dryRun']);
        $this->assertSame(['from' => 'hello', 'to' => 'bye'], $dry['structuredContent']['changes']['text']);

        $real = $this->save($this->template(), $model)->call(['id' => 11, 'text' => 'bye', 'dryRun' => false]);
        $this->assertFalse($real['isError']);
        $this->assertFalse($real['structuredContent']['dryRun']);
    }

    public function testNoOpChangesIsEmptyObjectNotListAndNothingSaved(): void
    {
        $model = $this->createMock(InfobipSmsTemplateModel::class);
        $model->expects($this->never())->method('saveEntity');
        $r = $this->save($this->template(), $model)->call(['id' => 11, 'text' => 'hello', 'dryRun' => false]);
        $this->assertFalse($r['isError']);
        $this->assertInstanceOf(\stdClass::class, $r['structuredContent']['changes']);
        $this->assertSame('{}', json_encode($r['structuredContent']['changes']));

        $p = $this->publish($this->template(true), $model)->call(['id' => 11, 'isPublished' => true, 'dryRun' => false]);
        $this->assertInstanceOf(\stdClass::class, $p['structuredContent']['changes']);
    }

    public function testSaveArgumentValidation(): void
    {
        $tool = $this->save($this->template());
        foreach ([['name' => 'x'], ['id' => 11], ['id' => 0, 'text' => 'x'], ['id' => 11, 'text' => 5], ['id' => 11, 'text' => 'x', 'dryRun' => 'no'], ['id' => 11, 'bogus' => 1]] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
        $this->assertTrue($this->save(null)->call(['id' => 99, 'text' => 'x'])['isError'], 'unknown id');
    }

    public function testSaveWithoutEditPermissionIsRefusedAndNothingSaved(): void
    {
        $model = $this->createMock(InfobipSmsTemplateModel::class);
        $model->expects($this->never())->method('saveEntity');
        $r = $this->save($this->template(), $model, ['infobip:smstemplates:editown'])->call(['id' => 11, 'text' => 'x', 'dryRun' => false]);
        $this->assertTrue($r['isError']);
    }

    public function testCloneRealRunSavesUnpublishedCopyDryRunDoesNot(): void
    {
        $model = $this->createMock(InfobipSmsTemplateModel::class);
        $model->expects($this->once())->method('saveEntity');
        $tool = new CloneSmsTemplateTool($this->controller(), $this->em($this->template(true)), $model);
        $dry  = $tool->call(['id' => 11]);
        $this->assertFalse($dry['isError']);
        $real = $tool->call(['id' => 11, 'dryRun' => false]);
        $this->assertFalse($real['isError']);
        $this->assertFalse($real['structuredContent']['template']['isPublished'] ?? false);
        $this->assertTrue((new CloneSmsTemplateTool($this->controller(['infobip:smstemplates:create']), $this->em($this->template()), $model))->call(['id' => 11, 'dryRun' => false])['isError']);
    }

    public function testDeleteDryRunInUseIsOkWithWouldDeleteFalseAndUsages(): void
    {
        $model = $this->createMock(InfobipSmsTemplateModel::class);
        $model->expects($this->never())->method('deleteEntity');
        $tool = new DeleteSmsTemplateTool($this->controller(), $this->em($this->template()), $model, $this->usages(true, [['id' => 3, 'name' => 'camp']]));
        $r    = $tool->call(['id' => 11]);
        $this->assertFalse($r['isError']);
        $this->assertFalse($r['structuredContent']['wouldDelete']);
        $this->assertSame([['id' => 3, 'name' => 'camp']], $r['structuredContent']['usages']);
    }

    public function testDeleteRealInUseIsErrorAndNeverDeletes(): void
    {
        $model = $this->createMock(InfobipSmsTemplateModel::class);
        $model->expects($this->never())->method('deleteEntity');
        $with = (new DeleteSmsTemplateTool($this->controller(), $this->em($this->template()), $model, $this->usages(true, [['id' => 3, 'name' => 'camp']])))->call(['id' => 11, 'dryRun' => false]);
        $this->assertTrue($with['isError']);
        $this->assertStringContainsString('camp', json_encode($with));

        $hidden = (new DeleteSmsTemplateTool($this->controller(['campaign:campaigns:viewother']), $this->em($this->template()), $model, $this->usages(true)))->call(['id' => 11, 'dryRun' => false]);
        $this->assertTrue($hidden['isError']);
        $this->assertStringContainsString('hidden', json_encode($hidden));

        $empty = (new DeleteSmsTemplateTool($this->controller(), $this->em($this->template()), $model, $this->usages(true, [])))->call(['id' => 11, 'dryRun' => false]);
        $this->assertTrue($empty['isError']);
        $this->assertStringContainsString('No campaign could be listed', json_encode($empty));
    }

    public function testDeleteUnusedRealDeletesDryRunDoesNot(): void
    {
        $model = $this->createMock(InfobipSmsTemplateModel::class);
        $model->expects($this->once())->method('deleteEntity');
        $tool = new DeleteSmsTemplateTool($this->controller(), $this->em($this->template()), $model, $this->usages(false));
        $dry  = $tool->call(['id' => 11]);
        $this->assertTrue($dry['structuredContent']['wouldDelete']);
        $real = $tool->call(['id' => 11, 'dryRun' => false]);
        $this->assertTrue($real['structuredContent']['deleted']);
        $this->assertTrue($tool->call(['id' => 11, 'dryRun' => 'x'])['isError']);
    }

    public function testFromApiResponseJoinsAllErrorsAsFieldMessage(): void
    {
        $tool = new class() extends AbstractInfobipTool {
            public function name(): string { return 't'; }
            public function annotations(): array { return []; }
            public function description(): string { return ''; }
            public function inputSchema(): array { return []; }
            public function outputSchema(): array { return []; }
            public function call(array $args): array { return $this->fromApiResponse(new JsonResponse(['errors' => [['field' => 'name', 'message' => 'is blank'], ['message' => 'plain'], ['field' => 'text', 'message' => 'too long']]], 422)); }
        };
        $r = $tool->call([]);
        $this->assertTrue($r['isError']);
        $this->assertStringContainsString('name: is blank; plain; text: too long', json_encode($r));
    }
}
