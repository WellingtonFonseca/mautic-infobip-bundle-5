<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticInfobipBundle\Controller\Api\InfobipApiController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Mcp\GetSmsSendTool;
use MauticPlugin\MauticInfobipBundle\Mcp\ListContactSmsSendsTool;
use MauticPlugin\MauticInfobipBundle\Mcp\ListNumbersTool;
use MauticPlugin\MauticInfobipBundle\Mcp\ListSmsTemplatesTool;
use MauticPlugin\MauticInfobipBundle\Mcp\SendSmsTool;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InfobipMcpToolsTest extends TestCase
{
    private function controller(bool $granted = true): InfobipApiController
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('isGranted')->willReturn($granted);
        $security->method('hasEntityAccess')->willReturn($granted);
        $c = (new \ReflectionClass(InfobipApiController::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(CommonController::class, 'security'))->setValue($c, $security);

        return $c;
    }

    private function lead(?int $id = 9): LeadModel
    {
        $lead = new Lead();
        (new \ReflectionProperty($lead, 'id'))->setValue($lead, 9);
        $leads = $this->createMock(LeadModel::class);
        $leads->method('getEntity')->willReturn(9 === $id ? $lead : null);

        return $leads;
    }

    private function sendTool(array $answer, int $dnc = DoNotContact::IS_CONTACTABLE, ?InfobipSmsSender &$sender = null, bool $expectSend = true): SendSmsTool
    {
        $number = (new InfobipNumber())->setName('infobip-mcp-tools · number');
        $number->setIsPublished(true);
        (new \ReflectionProperty($number, 'id'))->setValue($number, 5);
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('find')->willReturn($number);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $dncModel = $this->createMock(DncModel::class);
        $dncModel->method('isContactable')->willReturn($dnc);
        $sender = $this->createMock(InfobipSmsSender::class);
        $sender->expects($expectSend ? $this->once() : $this->never())->method('send')->willReturn($answer);

        return new SendSmsTool($this->controller(), $em, $this->lead(), $sender, $dncModel, $this->createMock(EventLog::class));
    }

    private const OK_ANSWER = ['accepted' => true, 'sendId' => 77, 'messageId' => 'mid-1', 'error' => null, 'code' => null];

    public function testSendSmsDefaultsToDryRunAndSendsNothing(): void
    {
        $r = $this->sendTool(self::OK_ANSWER, DoNotContact::IS_CONTACTABLE, $s, false)
            ->call(['number' => 5, 'contactId' => 9, 'origin' => 'segment', 'text' => 'hello', 'phone' => '+5511988887777']);
        $this->assertFalse($r['isError']);
        $this->assertTrue($r['structuredContent']['dryRun']);
        $this->assertFalse($r['structuredContent']['sent']);
        $this->assertSame('hello', $r['structuredContent']['text']);
    }

    public function testSendSmsReallySendsOnlyWithDryRunFalse(): void
    {
        $r = $this->sendTool(self::OK_ANSWER)->call(['number' => 5, 'contactId' => 9, 'origin' => 'segment', 'text' => 'hello', 'phone' => '5511988887777', 'dryRun' => false]);
        $this->assertFalse($r['isError']);
        $this->assertTrue($r['structuredContent']['sent']);
        $this->assertSame(77, $r['structuredContent']['sendId']);
    }

    public function testSendSmsProviderRejectionKeepsSentFalseSendIdAndError(): void
    {
        $r = $this->sendTool(['accepted' => false, 'sendId' => 78, 'messageId' => null, 'error' => 'rejected', 'code' => 'REJECTED_NETWORK'])
            ->call(['number' => 5, 'contactId' => 9, 'origin' => 'segment', 'text' => 'hello', 'phone' => '5511988887777', 'dryRun' => false]);
        $this->assertFalse($r['isError'], '502 with sent=false is a result, not a tool error');
        $this->assertFalse($r['structuredContent']['sent']);
        $this->assertSame(78, $r['structuredContent']['sendId']);
        $this->assertSame('REJECTED_NETWORK', $r['structuredContent']['error']);
    }

    public function testSendSmsRefusesContactUnderDoNotContactWithoutSending(): void
    {
        $r = $this->sendTool(self::OK_ANSWER, DoNotContact::UNSUBSCRIBED, $s, false)
            ->call(['number' => 5, 'contactId' => 9, 'origin' => 'segment', 'text' => 'hello', 'phone' => '5511988887777', 'dryRun' => false]);
        $this->assertTrue($r['isError']);
        $this->assertStringContainsString('do not contact', $r['content'][0]['text']);
    }

    public function testSendSmsRejectsBadArgumentsBeforeAnySend(): void
    {
        $tool = $this->sendTool(self::OK_ANSWER, DoNotContact::IS_CONTACTABLE, $s, false);
        foreach ([
            ['contactId' => 9],
            ['number' => 5],
            ['number' => 0, 'contactId' => 9],
            ['number' => 5, 'contactId' => 9, 'dryRun' => 'false'],
            ['number' => 5, 'contactId' => 9, 'text' => 12],
            ['number' => 5, 'contactId' => 9, 'bogus' => 1],
            ['number' => 5, 'contactId' => 9, 'text' => 'hello'],
            ['number' => 5, 'contactId' => 9, 'text' => 'hello', 'origin' => 'bogus'],
            ['number' => 5, 'contactId' => 9, 'text' => 'hello', 'origin' => 'direct'],
        ] as $args) {
            $this->assertTrue($tool->call($args)['isError'], json_encode($args));
        }
    }

    public function testSendSmsWithoutTextOrTemplateIsAnError(): void
    {
        $r = $this->sendTool(self::OK_ANSWER, DoNotContact::IS_CONTACTABLE, $s, false)->call(['number' => 5, 'contactId' => 9, 'origin' => 'campaign', 'dryRun' => false]);
        $this->assertTrue($r['isError']);
    }

    private function reader(): SendListReader
    {
        $reader = $this->createMock(SendListReader::class);
        $reader->method('findByMessageId')->willReturnCallback(static fn (string $id) => 'mid-1' === $id ? ['id' => 3, 'status' => 'delivered'] : null);
        $reader->method('find')->willReturnCallback(static fn (int $id) => 3 === $id ? ['id' => 3, 'status' => 'delivered'] : null);
        $reader->method('search')->willReturn(['total' => 1, 'items' => [['id' => 3]]]);

        return $reader;
    }

    public function testGetSmsSendFindsByMessageIdAndByPluginId(): void
    {
        $tool = new GetSmsSendTool($this->controller(), $this->reader());
        $this->assertSame('delivered', $tool->call(['id' => 'mid-1'])['structuredContent']['send']['status']);
        $this->assertSame(3, $tool->call(['id' => '3'])['structuredContent']['send']['id']);
    }

    public function testGetSmsSendUnknownDeniedAndInvalid(): void
    {
        $this->assertTrue((new GetSmsSendTool($this->controller(), $this->reader()))->call(['id' => '999'])['isError']);
        $this->assertTrue((new GetSmsSendTool($this->controller(), $this->reader()))->call(['id' => '  '])['isError']);
        $this->assertTrue((new GetSmsSendTool($this->controller(), $this->reader()))->call([])['isError']);
        $denied = (new GetSmsSendTool($this->controller(false), $this->reader()))->call(['id' => 'mid-1']);
        $this->assertTrue($denied['isError']);
        $this->assertStringContainsString('Access denied', $denied['content'][0]['text']);
    }

    public function testListContactSendsPagesAndClampsLimit(): void
    {
        $tool = new ListContactSmsSendsTool($this->controller(), $this->reader(), $this->lead());
        $r    = $tool->call(['contactId' => 9, 'start' => 5, 'limit' => 500]);
        $this->assertFalse($r['isError']);
        $this->assertSame(100, $r['structuredContent']['limit']);
        $this->assertSame(5, $r['structuredContent']['start']);
        $this->assertSame(1, $r['structuredContent']['total']);
    }

    public function testListContactSendsErrorPaths(): void
    {
        $tool = new ListContactSmsSendsTool($this->controller(), $this->reader(), $this->lead());
        $this->assertTrue($tool->call(['contactId' => 9, 'start' => -1])['isError']);
        $this->assertTrue($tool->call(['contactId' => 9, 'limit' => 0])['isError']);
        $this->assertTrue($tool->call([])['isError']);
        $missing = (new ListContactSmsSendsTool($this->controller(), $this->reader(), $this->lead(null)))->call(['contactId' => 1]);
        $this->assertTrue($missing['isError']);
        $this->assertTrue((new ListContactSmsSendsTool($this->controller(false), $this->reader(), $this->lead()))->call(['contactId' => 9])['isError']);
    }

    public function testListNumbersAndTemplatesRejectArgumentsAndAnswerLists(): void
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('findBy')->willReturn([]);
        $repo->method('findAll')->willReturn([]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        $numbers = new ListNumbersTool($this->controller(), $em);
        $this->assertTrue($numbers->call(['x' => 1])['isError']);
        $r = $numbers->call([]);
        $this->assertFalse($r['isError']);
        $this->assertSame(0, $r['structuredContent']['total']);

        $templates = new ListSmsTemplatesTool($this->controller(), $em);
        $this->assertTrue($templates->call(['x' => 1])['isError']);
        $this->assertFalse($templates->call([])['isError']);
    }

    public function testToolNamesAndReadOnlyHints(): void
    {
        $c = $this->controller();
        $em = $this->createMock(EntityManagerInterface::class);
        $tools = [
            new GetSmsSendTool($c, $this->reader()), new ListContactSmsSendsTool($c, $this->reader(), $this->lead()),
            new ListNumbersTool($c, $em), new ListSmsTemplatesTool($c, $em),
        ];
        foreach ($tools as $t) {
            $this->assertTrue($t->annotations()['readOnlyHint'], $t->name());
        }
        $send = $this->sendTool(self::OK_ANSWER, DoNotContact::IS_CONTACTABLE, $s, false);
        $this->assertFalse($send->annotations()['readOnlyHint']);
        $this->assertSame('infobip_send_sms', $send->name());
    }
}
