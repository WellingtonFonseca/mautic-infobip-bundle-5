<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\EventListener;

use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use MauticPlugin\MauticInfobipBundle\Service\SmsReportProcessor;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Hands every delivery report to the plugin's own send log (Service/SmsReportProcessor). A failure goes up: the webhook answers 503
 * and Infobip sends the report again.
 */
class SmsReportSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly SmsReportProcessor $processor,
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
        $this->processor->process($event);
    }
}
