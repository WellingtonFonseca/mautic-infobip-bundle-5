<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\EventListener\SmsSendSubscriber;
use MauticPlugin\MauticInfobipBundle\Model\InfobipNumberModel;
use MauticPlugin\MauticInfobipBundle\Model\InfobipSmsTemplateModel;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\InfobipSmsSender;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class SmsSendSubscriberTest extends TestCase
{
    private InfobipSmsTemplateModel&MockObject $templateModel;
    private InfobipNumberModel&MockObject $numberModel;
    private InfobipClient&MockObject $client;
    private DncModel&MockObject $dnc;
    private PendingEvent&MockObject $event;
    private LeadEventLog&MockObject $log;
    private Lead $contact;

    protected function setUp(): void
    {
        $this->templateModel = $this->createMock(InfobipSmsTemplateModel::class);
        $this->numberModel   = $this->createMock(InfobipNumberModel::class);
        $this->client        = $this->createMock(InfobipClient::class);
        $this->dnc           = $this->createMock(DncModel::class);
        $this->dnc->method('isContactable')->willReturn(DoNotContact::IS_CONTACTABLE);
        $this->log     = $this->createMock(LeadEventLog::class);
        $this->log->method('getId')->willReturn(77);
        $this->event   = $this->createMock(PendingEvent::class);
        $this->contact = new Lead();
        $this->contact->setFields(['core' => ['firstname' => ['value' => 'Ana', 'type' => 'text'], 'mobile' => ['value' => '+55 (11) 9', 'type' => 'tel']]]);
        $this->contact->setPhone('+55 (11) 98888-7777');
    }

    private function fire(string $status, ?InfobipSmsTemplate $template, ?InfobipNumber $number = null): void
    {
        $this->templateModel->method('getEntity')->willReturn($template);
        $this->numberModel->method('getEntity')->willReturn($number);
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        $campaignEvent = $this->createMock(Event::class);
        $campaignEvent->method('getProperties')->willReturn(['status' => $status, 'smsTemplate' => 5]);
        $this->event->method('checkContext')->willReturn(true);
        $this->event->method('getEvent')->willReturn($campaignEvent);
        $this->event->method('getContacts')->willReturn([77 => $this->contact]);
        $this->event->method('getPending')->willReturn(new ArrayCollection([77 => $this->log]));

        (new SmsSendSubscriber($this->templateModel, $this->numberModel, new InfobipSmsSender($this->createMock(EntityManagerInterface::class), $this->client, $this->createMock(\MauticPlugin\MauticInfobipBundle\Service\SmsStatusNotifier::class)), $this->dnc, $translator))->onSmsSend($this->event);
    }

    private function template(): InfobipSmsTemplate
    {
        $t = $this->getMockBuilder(InfobipSmsTemplate::class)->onlyMethods(['getId'])->getMock();
        $t->method('getId')->willReturn(5);
        $t->setText('Oi {{1}}, codigo {{2}}')->setInfobipNumberId(9)
            ->setVariablesJson((string) json_encode(['1' => ['source' => 'field', 'field' => 'firstname'], '2' => ['source' => 'static', 'value' => 'X1']]));

        return $t;
    }

    private function number(bool $published = true): InfobipNumber
    {
        $n = $this->getMockBuilder(InfobipNumber::class)->onlyMethods(['getId', 'isPublished'])->getMock();
        $n->method('getId')->willReturn(9);
        $n->method('isPublished')->willReturn($published);

        return $n;
    }

    public function testProductionSendsFilledTextToDigitsOnlyPhoneAndTagsCallback(): void
    {
        $number = $this->number();
        $this->client->expects($this->once())->method('sendSms')
            ->with($number, '5511988887777', 'Oi Ana, codigo X1', $this->stringStartsWith('ibs:'))
            ->willReturn(['accepted' => true, 'messageId' => 'm1', 'error' => null, 'request' => '{}', 'response' => '{}']);
        $this->log->expects($this->once())->method('appendToMetadata')
            ->with($this->callback(static fn (array $m): bool => true === $m['infobip']['sent'] && 'm1' === $m['infobip']['messageId']));

        $this->fire('production', $this->template(), $number);
    }

    public function testTestStatusSendsNothingButPassesAndRecordsText(): void
    {
        $this->client->expects($this->never())->method('sendSms');
        $this->log->expects($this->once())->method('appendToMetadata')
            ->with($this->callback(static fn (array $m): bool => false === $m['infobip']['sent'] && 'Oi Ana, codigo X1' === $m['infobip']['text']));
        $this->event->expects($this->never())->method('fail');
        $this->event->expects($this->once())->method('pass')->with($this->log);

        $this->fire('test', $this->template(), $this->number());
    }


    public function testUnpublishedNumberNeverReachesTheApi(): void
    {
        $this->client->expects($this->never())->method('sendSms');
        $this->event->expects($this->once())->method('fail')->with($this->log, 'mautic.infobip.campaign.sms.error.number_unavailable');
        $this->fire('production', $this->template(), $this->number(false));
    }

    public function testDeletedTemplateFailsEverythingEvenInTestStatus(): void
    {
        $this->client->expects($this->never())->method('sendSms');
        $this->event->expects($this->once())->method('failAll');
        $this->fire('test', null);
    }

    public function testRefusedMessageFailsTheContact(): void
    {
        $this->client->method('sendSms')->willReturn(['accepted' => false, 'messageId' => null, 'error' => 'bad number', 'code' => null, 'request' => '{}', 'response' => '{}']);
        $this->event->expects($this->once())->method('fail')->with($this->log, 'bad number');
        $this->event->expects($this->never())->method('pass');
        $this->fire('production', $this->template(), $this->number());
    }

    public function testContactWithoutPhoneFailsWithoutCallingApi(): void
    {
        $this->contact->setPhone('');
        $this->client->expects($this->never())->method('sendSms');
        $this->event->expects($this->once())->method('fail')->with($this->log, 'mautic.infobip.campaign.sms.error.no_phone');
        $this->fire('production', $this->template(), $this->number());
    }

    public function testDoNotContactPassesWithErrorAndNeverSends(): void
    {
        $dnc = $this->createMock(DncModel::class);
        $dnc->method('isContactable')->willReturn(DoNotContact::UNSUBSCRIBED);
        $this->dnc = $dnc;
        $this->client->expects($this->never())->method('sendSms');
        $this->event->expects($this->once())->method('passWithError')->with($this->log, 'mautic.infobip.campaign.sms.error.dnc');
        $this->fire('production', $this->template(), $this->number());
    }
}
