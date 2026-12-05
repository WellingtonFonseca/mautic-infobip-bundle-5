<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\EventListener;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Writes the delivery report of a message sent by the campaign action (SmsSendSubscriber) on its campaign log, where the contact's
 * timeline reads it. Reports of messages other senders put their own callbackData on are not ours and are ignored.
 */
class SmsReportSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            InfobipEvents::SMS_REPORT => ['onSmsReport', 0],
        ];
    }

    public function onSmsReport(SmsReportEvent $event): void
    {
        $data = (string) $event->getCallbackData();

        if (!str_starts_with($data, SmsSendSubscriber::CALLBACK_PREFIX)) {
            return;
        }

        $log = $this->em->getRepository(LeadEventLog::class)->find((int) substr($data, strlen(SmsSendSubscriber::CALLBACK_PREFIX)));

        if (!$log instanceof LeadEventLog) {
            return;
        }

        $log->appendToMetadata(['infobip_report' => [
            'messageId'   => $event->getMessageId(),
            'state'       => $event->getState(),
            'status'      => $event->getStatusName(),
            'error'       => $event->getErrorName(),
            'description' => $event->getDescription(),
            'doneAt'      => $event->getDoneAt(),
        ]]);

        $this->em->persist($log);
        $this->em->flush();
    }
}
