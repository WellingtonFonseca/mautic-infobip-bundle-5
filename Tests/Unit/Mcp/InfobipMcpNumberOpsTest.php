<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumberRepository;
use MauticPlugin\MauticInfobipBundle\Mcp\SendTestSmsTool;
use MauticPlugin\MauticInfobipBundle\Mcp\TestNumberTool;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * MAU-144: number ops tools (test connection with dryRun default, send test SMS).
 */
#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipMcpNumberOpsTest extends TestCase
{
    private function security(array $denied = []): CorePermissions
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('isGranted')->willReturnCallback(static fn ($p) => !in_array($p, $denied, true));
        $security->method('hasEntityAccess')->willReturnCallback(static fn ($own) => !in_array($own, $denied, true));

        return $security;
    }

    private function controller(CorePermissions $security): InfobipApiController
    {
        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CommonController::class, 'security'))->setValue($c, $security);

        return $c;
    }

    private function number(bool $published = true): InfobipNumber
    {
        $n = (new InfobipNumber())->setName('number-ops · number')->setSender('S1')->setBaseUrl('https://a.api.infobip.com')->setApiKey('k');
        $n->setIsPublished($published);
        (new \ReflectionProperty($n, 'id'))->setValue($n, 4);

        return $n;
    }

    private function em(?InfobipNumber $number): EntityManagerInterface
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('find')->willReturnCallback(static fn ($id) => $number && 4 === $id ? $number : null);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        return $em;
    }

    private function translator(): TranslatorInterface
    {
        $t = $this->createMock(TranslatorInterface::class);
        $t->method('trans')->willReturnCallback(static fn ($k) => $k);

        return $t;
    }

    private function client(): InfobipClient
    {
        $client = $this->createMock(InfobipClient::class);
        $client->method('checkPermissions')->willReturn(['error' => null, 'passed' => ['p1'], 'failed' => [], 'flags' => ['send' => true]]);

        return $client;
    }

    private function testTool(?InfobipNumber $n, InfobipNumberModel $model, array $denied = []): TestNumberTool
    {
        $sec = $this->security($denied);

        return new TestNumberTool($this->controller($sec), $this->em($n), $model, $this->client(), $this->translator(), $sec);
    }

    private function modelExpectingSaves(int $times): InfobipNumberModel
    {
        $repo = $this->createMock(InfobipNumberRepository::class);
        $repo->expects($this->exactly($times))->method('saveEntity');
        $model = $this->createMock(InfobipNumberModel::class);
        $model->method('getRepository')->willReturn($repo);

        return $model;
    }

    public function testTestNumberDefaultIsDryRunAndSavesNothing(): void
    {
        $n   = $this->number();
        $out = $this->testTool($n, $this->modelExpectingSaves(0))->call(['id' => 4]);

        $this->assertFalse($out['isError']);
        $this->assertTrue($out['structuredContent']['dryRun']);
        $this->assertFalse($out['structuredContent']['saved']);
        $this->assertTrue($out['structuredContent']['ok']);
        $this->assertNull($n->permissionFlag('send'));
    }

    public function testTestNumberRealRunSavesFlags(): void
    {
        $n   = $this->number();
        $out = $this->testTool($n, $this->modelExpectingSaves(1))->call(['id' => 4, 'dryRun' => false]);

        $this->assertFalse($out['isError']);
        $this->assertFalse($out['structuredContent']['dryRun']);
        $this->assertTrue($out['structuredContent']['saved']);
        $this->assertTrue($n->permissionFlag('send'));
    }

    public function testTestNumberRealRunWithViewOnlyDoesNotSave(): void
    {
        $out = $this->testTool($this->number(), $this->modelExpectingSaves(0), ['infobip:numbers:editown'])->call(['id' => 4, 'dryRun' => false]);

        $this->assertFalse($out['structuredContent']['saved']);
    }

    public function testTestNumberUnknownIdIsError(): void
    {
        $this->assertTrue($this->testTool(null, $this->modelExpectingSaves(0))->call(['id' => 99])['isError']);
        $this->assertTrue($this->testTool(null, $this->modelExpectingSaves(0))->call(['id' => 99, 'dryRun' => false])['isError']);
    }

    private function smsTool(?InfobipNumber $n, InfobipSmsSender $sender, array $denied = []): SendTestSmsTool
    {
        $sec = $this->security($denied);

        return new SendTestSmsTool($this->controller($sec), $this->em($n), $sender, $this->translator(), $sec);
    }

    private function sender(int $sends, bool $accepted = true): InfobipSmsSender
    {
        $s = $this->createMock(InfobipSmsSender::class);
        $s->expects($this->exactly($sends))->method('send')->willReturn(['accepted' => $accepted, 'messageId' => 'm-1', 'code' => null, 'error' => null]);

        return $s;
    }

    public function testSendTestSmsDefaultIsPreviewAndNeverSends(): void
    {
        $out = $this->smsTool($this->number(), $this->sender(0))->call(['id' => 4, 'phone' => '+55 (11) 91234-5678']);

        $this->assertFalse($out['isError']);
        $this->assertTrue($out['structuredContent']['dryRun']);
        $this->assertSame('5511912345678', $out['structuredContent']['phone']);
        $this->assertNotSame('', $out['structuredContent']['text']);
    }

    public function testSendTestSmsRealRunSendsOnceAndReportsPhoneTextDryRun(): void
    {
        $out = $this->smsTool($this->number(), $this->sender(1))->call(['id' => 4, 'phone' => '+5511912345678', 'dryRun' => false]);

        $this->assertFalse($out['isError']);
        $sc = $out['structuredContent'];
        $this->assertFalse($sc['dryRun']);
        $this->assertTrue($sc['ok']);
        $this->assertSame('5511912345678', $sc['phone']);
        $this->assertSame('mautic.infobip.number.sendtest.message', $sc['text']);
        $this->assertSame('m-1', $sc['messageId']);
    }

    public function testSendTestSmsRefusedByInfobipShowsOkFalse(): void
    {
        $out = $this->smsTool($this->number(), $this->sender(1, false))->call(['id' => 4, 'phone' => '5511912345678', 'dryRun' => false]);

        $this->assertFalse($out['structuredContent']['ok']);
    }

    public function testSendTestSmsGuardsHoldInBothModes(): void
    {
        foreach ([true, false] as $dry) {
            $a = ['id' => 4, 'phone' => '5511912345678', 'dryRun' => $dry];
            $this->assertTrue($this->smsTool($this->number(), $this->sender(0), ['infobip:numbers:editown'])->call($a)['isError'], 'edit denied');
            $this->assertTrue($this->smsTool($this->number(false), $this->sender(0))->call($a)['isError'], 'unpublished');
            $this->assertTrue($this->smsTool($this->number(), $this->sender(0))->call(['phone' => '12'] + $a)['isError'], 'bad phone');
            $this->assertTrue($this->smsTool(null, $this->sender(0))->call($a)['isError'], 'unknown number');
        }
    }
}
