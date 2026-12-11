<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\Event\SmsStatusChangedEvent;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use MauticPlugin\MauticInfobipBundle\Service\SmsReportProcessor;
use MauticPlugin\MauticInfobipBundle\Service\SmsStatusNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class SmsStatusChangedEventTest extends TestCase
{
    /** @var list<SmsStatusChangedEvent> */
    private array $events = [];
    private EventDispatcher $dispatcher;
    private SmsStatusNotifier $notifier;

    protected function setUp(): void
    {
        $this->events     = [];
        $this->dispatcher = new EventDispatcher();
        $this->dispatcher->addListener(InfobipEvents::SMS_STATUS_CHANGED, function (SmsStatusChangedEvent $e): void {
            $this->events[] = $e;
        });
        $this->notifier = new SmsStatusNotifier($this->dispatcher, new NullLogger());
    }

    /** sms-status-changed-event · send accepted: pending (null -> pending) then sent, both source send. */
    public function testAcceptedSendDispatchesPendingThenSent(): void
    {
        $this->sender(['accepted' => true, 'messageId' => 'm1', 'response' => '{}'])->send($this->createMock(InfobipNumber::class), 7, '5511', 'oi');

        $this->assertSame([[null, 'pending'], ['pending', 'sent']], array_map(fn ($e) => [$e->getOldStatus(), $e->getNewStatus()], $this->events));
        $this->assertSame('send', $this->events[1]->getSource());
        $this->assertSame('m1', $this->events[1]->getMessageId());
        $this->assertSame(7, $this->events[1]->getContactId());
        $this->assertNull($this->events[0]->getMessageId(), 'the pending event is not the final row snapshot');
    }

    /** sms-status-changed-event · send refused: pending then failed carrying the error. */
    public function testRefusedSendDispatchesFailedWithError(): void
    {
        $this->sender(['accepted' => false, 'messageId' => null, 'error' => 'bad', 'response' => '', 'code' => 'X'])->send($this->createMock(InfobipNumber::class), 7, '5511', 'oi');

        $this->assertSame(['pending', 'failed'], array_map(fn ($e) => $e->getNewStatus(), $this->events));
    }

    /** sms-status-changed-event · client throws: the pending event is still dispatched and the exception goes up. */
    public function testClientExceptionStillDispatchesPendingAndRethrows(): void
    {
        $client = $this->createMock(InfobipClient::class);
        $client->method('sendSms')->willThrowException(new \RuntimeException('boom'));
        $sender = new InfobipSmsSender($this->createMock(EntityManagerInterface::class), $client, $this->notifier);

        try {
            $sender->send($this->createMock(InfobipNumber::class), 7, '5511', 'oi');
            $this->fail('exception expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame(['pending'], array_map(fn ($e) => $e->getNewStatus(), $this->events));
    }

    /** sms-status-changed-event · callback: delivered report dispatches sent -> delivered, source callback. */
    public function testCallbackDispatchesStatusChange(): void
    {
        $send = (new InfobipSmsSend())->setNumberId(1)->setMessageId('m1')->setStatus(InfobipSmsSend::STATUS_SENT)->setPhone('5511');
        $this->processor($send)->process($this->report('m1', 'delivered', 'DELIVERED_TO_HANDSET'));

        $this->assertCount(1, $this->events);
        $this->assertSame('sent', $this->events[0]->getOldStatus());
        $this->assertSame('delivered', $this->events[0]->getNewStatus());
        $this->assertSame('callback', $this->events[0]->getSource());
    }

    /** sms-status-changed-event · recover: same write, source recover. */
    public function testRecoverSourceIsPassedThrough(): void
    {
        $send = (new InfobipSmsSend())->setNumberId(1)->setMessageId('m1')->setStatus(InfobipSmsSend::STATUS_SENT)->setPhone('5511');
        $this->processor($send)->process($this->report('m1', 'delivered', 'DELIVERED_TO_HANDSET'), SmsStatusChangedEvent::SOURCE_RECOVER);

        $this->assertSame('recover', $this->events[0]->getSource());
    }

    /** sms-status-changed-event · replay: the same report twice dispatches once. */
    public function testReplayDispatchesOnce(): void
    {
        $send = (new InfobipSmsSend())->setNumberId(1)->setMessageId('m1')->setStatus(InfobipSmsSend::STATUS_SENT)->setPhone('5511');
        $proc = $this->processor($send);
        $proc->process($this->report('m1', 'delivered', 'DELIVERED_TO_HANDSET'));
        $proc->process($this->report('m1', 'delivered', 'DELIVERED_TO_HANDSET'));

        $this->assertCount(1, $this->events);
    }

    /** sms-status-changed-event · old message: a report for another message id changes nothing and dispatches nothing. */
    public function testReportOfOldMessageDispatchesNothing(): void
    {
        $send = (new InfobipSmsSend())->setMessageId('m2')->setStatus(InfobipSmsSend::STATUS_SENT)->setPhone('5511');
        $this->processor($send)->process($this->report('m1', 'delivered', 'DELIVERED_TO_HANDSET'));

        $this->assertSame([], $this->events);
        $this->assertSame('sent', $send->getStatus());
    }

    /** sms-status-changed-event · failure after save: DNC throws, the event still goes out and the exception goes up. */
    public function testEventGoesOutEvenWhenDncThrows(): void
    {
        $send = (new InfobipSmsSend())->setNumberId(1)->setMessageId('m1')->setStatus(InfobipSmsSend::STATUS_SENT)->setPhone('5511')->setLeadId(9);
        $dnc  = $this->createMock(DncModel::class);
        $dnc->method('addDncForContact')->willThrowException(new \RuntimeException('dnc down'));

        try {
            $this->processor($send, $dnc)->process($this->report('m1', 'rejected', 'REJECTED_NETWORK', 'contact_bounce'));
            $this->fail('exception expected');
        } catch (\RuntimeException $e) {
            $this->assertSame('dnc down', $e->getMessage());
        }

        $this->assertCount(1, $this->events);
        $this->assertSame('failed', $this->events[0]->getNewStatus());
    }

    /** sms-status-changed-event · listener fails: the status write is not undone, nothing propagates. */
    public function testFailingListenerNeverBreaksTheWrite(): void
    {
        $this->dispatcher->addListener(InfobipEvents::SMS_STATUS_CHANGED, static function (): void {
            throw new \RuntimeException('listener down');
        }, 10);
        $send = (new InfobipSmsSend())->setNumberId(1)->setMessageId('m1')->setStatus(InfobipSmsSend::STATUS_SENT)->setPhone('5511');
        $this->processor($send)->process($this->report('m1', 'delivered', 'DELIVERED_TO_HANDSET'));

        $this->assertSame('delivered', $send->getStatus());
    }

    /** sms-status-changed-event · no change: notifier skips equal old and new. */
    public function testNotifierSkipsWhenStatusUnchanged(): void
    {
        $send = (new InfobipSmsSend())->setStatus(InfobipSmsSend::STATUS_SENT)->setPhone('5511');
        $this->notifier->notify($send, 'sent', 'callback');

        $this->assertSame([], $this->events);
    }

    /** @param array<string, mixed> $answer */
    private function sender(array $answer): InfobipSmsSender
    {
        $client = $this->createMock(InfobipClient::class);
        $client->method('sendSms')->willReturn($answer);

        return new InfobipSmsSender($this->createMock(EntityManagerInterface::class), $client, $this->notifier);
    }

    private function processor(InfobipSmsSend $send, ?DncModel $dnc = null): SmsReportProcessor
    {
        $repo = $this->createMock(EntityRepository::class);
        $repo->method('find')->willReturn($send);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        return new SmsReportProcessor($em, $dnc ?? $this->createMock(DncModel::class), $this->dispatcher, new NullLogger(), $this->notifier);
    }

    private function report(string $messageId, string $state, string $status, ?string $kind = null): SmsReportEvent
    {
        return new SmsReportEvent(1, $messageId, InfobipSmsSend::CALLBACK_PREFIX.'5', $state, $status, null, null, $kind, null, '', '2026-12-09T10:00:00.000+0000', []);
    }
}
