<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSendRepository;
use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\Event\SmsStatusChangedEvent;
use MauticPlugin\MauticInfobipBundle\Service\SmsReportProcessor;
use MauticPlugin\MauticInfobipBundle\Service\SmsStatusNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

/** MED-1: the webhook token of number A must not touch the sends or the DNC of number B. */
#[Group('area:plugin-settings')]
#[Group('risk:CRITICO')]
class SmsReportProcessorNumberScopeTest extends TestCase
{
    /** sms-report-number-scope · callback of another number by send id: send untouched, no DNC. */
    public function testCallbackDataOfAnotherNumberChangesNothing(): void
    {
        $send = $this->send(2, 'm1');
        $dnc  = $this->createMock(DncModel::class);
        $dnc->expects($this->never())->method('addDncForContact');

        $this->processor($send, $dnc)->process($this->report(1, 'm1', InfobipSmsSend::CALLBACK_PREFIX.'5'));

        $this->assertSame('sent', $send->getStatus());
    }

    /** sms-report-number-scope · bare message id of another number: send untouched, no DNC. */
    public function testMessageIdOfAnotherNumberChangesNothing(): void
    {
        $send = $this->send(2, 'm1');
        $dnc  = $this->createMock(DncModel::class);
        $dnc->expects($this->never())->method('addDncForContact');

        $this->processor($send, $dnc)->process($this->report(1, 'm1', null));

        $this->assertSame('sent', $send->getStatus());
    }

    /** sms-report-number-scope · same number: report is applied (by send id and by message id). */
    public function testSameNumberStillUpdatesTheSend(): void
    {
        $byId = $this->send(1, 'm1');
        $this->processor($byId)->process($this->report(1, 'm1', InfobipSmsSend::CALLBACK_PREFIX.'5', true));
        $this->assertSame('delivered', $byId->getStatus());

        $byMsg = $this->send(1, 'm2');
        $this->processor($byMsg)->process($this->report(1, 'm2', null, true));
        $this->assertSame('delivered', $byMsg->getStatus());
    }

    /** sms-report-number-scope · legacy ibsms:<logId> through the webhook is dropped; recover still reaches it. */
    public function testLegacyLogIsNotReachableByWebhook(): void
    {
        $log = $this->createMock(LeadEventLog::class);
        $log->method('getId')->willReturn(9);
        $log->expects($this->never())->method('appendToMetadata');

        $this->processor(null, null, $log)->process($this->report(1, 'mx', 'ibsms:9'));

        $log2 = $this->createMock(LeadEventLog::class);
        $log2->method('getId')->willReturn(9);
        $log2->expects($this->atLeastOnce())->method('appendToMetadata');
        $this->processor(null, null, $log2)->process($this->report(1, 'mx', 'ibsms:9'), SmsStatusChangedEvent::SOURCE_RECOVER);
    }

    private function send(int $numberId, string $messageId): InfobipSmsSend
    {
        return (new InfobipSmsSend())->setNumberId($numberId)->setMessageId($messageId)->setStatus(InfobipSmsSend::STATUS_SENT)->setPhone('5511')->setLeadId(9);
    }

    private function processor(?InfobipSmsSend $send, ?DncModel $dnc = null, ?LeadEventLog $log = null): SmsReportProcessor
    {
        $sendRepo = $this->createMock(InfobipSmsSendRepository::class);
        // find(): the row as is; findOneByMessageId(): honours the number scope like the real query.
        $sendRepo->method('find')->willReturnCallback(fn ($id) => 5 === $id ? $send : null);
        $sendRepo->method('findOneByMessageId')->willReturnCallback(
            fn (string $m, ?int $n = null) => $send && $send->getMessageId() === $m && (null === $n || $send->getNumberId() === $n) ? $send : null
        );
        $logRepo = $this->createMock(EntityRepository::class);
        $logRepo->method('find')->willReturn($log);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(fn (string $c) => InfobipSmsSend::class === $c ? $sendRepo : $logRepo);
        $dispatcher = new EventDispatcher();

        return new SmsReportProcessor($em, $dnc ?? $this->createMock(DncModel::class), $dispatcher, new NullLogger(), new SmsStatusNotifier($dispatcher, new NullLogger()));
    }

    private function report(int $numberId, string $messageId, ?string $callback, bool $ok = false): SmsReportEvent
    {
        return new SmsReportEvent($numberId, $messageId, $callback, $ok ? 'delivered' : 'rejected', $ok ? 'DELIVERED_TO_HANDSET' : 'REJECTED_NETWORK', null, null, $ok ? null : 'contact_bounce', null, '', '2026-12-09T10:00:00.000+0000', []);
    }
}
