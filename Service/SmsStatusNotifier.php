<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Event\SmsStatusChangedEvent;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * The one place that dispatches InfobipEvents::SMS_STATUS_CHANGED. Call it AFTER the flush of the new status. It does nothing when
 * the status did not change; a listener that throws is logged and never undoes the saved status or stops the caller.
 */
class SmsStatusNotifier
{
    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
        private readonly ?EventLog $eventLog = null,
    ) {
    }

    public function notify(InfobipSmsSend $send, ?string $oldStatus, string $source, ?\DateTimeImmutable $occurredAt = null, ?string $newStatus = null): void
    {
        $newStatus ??= $send->getStatus();

        if ($oldStatus === $newStatus) {
            return;
        }

        try {
            $this->dispatcher->dispatch(new SmsStatusChangedEvent($send, $oldStatus, $source, $occurredAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')), $newStatus), InfobipEvents::SMS_STATUS_CHANGED);
        } catch (\Throwable $e) {
            $this->logger->error('Infobip: a listener of the SMS status event failed.', ['send_id' => $send->getId(), 'source' => $source, 'error' => $e->getMessage()]);
            if (SmsStatusChangedEvent::SOURCE_RECOVER !== $source) {
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_SEND, 'status listener failed', $send->getLeadId(), $send->getMessageId(), sprintf('a listener of the SMS status event failed (%s): %s', $source, get_debug_type($e)), true, null, $send->getId());
            }
        }
    }
}
