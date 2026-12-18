<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\Event\SmsStatusChangedEvent;
use MauticPlugin\MauticInfobipBundle\EventListener\SmsSendSubscriber;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Applies one delivery report (from the webhook or the recovery command, same path) to the send log of the plugin:
 *
 * - the row is found by the callbackData (InfobipSmsSend::CALLBACK_PREFIX + id), else by the message id; the old callbacks
 *   of messages already in flight are still read: ibsms:<campaign log id> (the campaign action before the send log existed).
 *   A report of a message that is not ours (a bare id of another sender) is ignored;
 * - the status and the history are updated (a replayed report is not written twice, a final state is not undone by a pending one)
 *   and written back to the campaign log the send came from (metadata.infobip_report), where the contact timeline reads it;
 * - a failure about the contact (InfobipErrorCodes contact kinds: number gone, STOP) puts the contact on Do Not Contact for sms;
 * - a failure about the account logs an error and dispatches InfobipEvents::SMS_ACCOUNT_ERROR, once per number and error in 6 hours.
 *
 * Any exception goes up: the webhook answers 503 and Infobip sends the report again.
 */
class SmsReportProcessor
{
    private const ALERT_COOLDOWN = 21600;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DncModel $dncModel,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly LoggerInterface $logger,
        private readonly SmsStatusNotifier $notifier,
        private readonly ?EventLog $eventLog = null,
    ) {
    }

    /**
     * @param string $source SmsStatusChangedEvent::SOURCE_CALLBACK (webhook) or SOURCE_RECOVER (infobip:sms:recover)
     */
    public function process(SmsReportEvent $event, string $source = SmsStatusChangedEvent::SOURCE_CALLBACK): void
    {
        $data   = (string) $event->getCallbackData();
        $send   = $this->find($data, $event->getMessageId(), $event->getNumberId());
        $legacy = null;

        if (!$send instanceof InfobipSmsSend) {
            // Before the send log existed the callback was ibsms:<campaign log id>: there is no row, only the log.
            $legacy = str_starts_with($data, SmsSendSubscriber::CALLBACK_PREFIX) ? $this->em->getRepository(LeadEventLog::class)->find((int) substr($data, strlen(SmsSendSubscriber::CALLBACK_PREFIX))) : null;

            // A legacy log has no number: a webhook never reaches a legacy log; only infobip:sms:recover does.
            if (SmsStatusChangedEvent::SOURCE_CALLBACK === $source) {
                $legacy = null;
            }

            if (!$legacy instanceof LeadEventLog) {
                $this->note($source, $event, null, 'skipped', sprintf('no send for message id (number #%d)', $event->getNumberId()));

                return;
            }
        }

        $failed = in_array($event->getState(), ['undelivered', 'expired', 'rejected'], true);
        $kind   = $event->getKind();
        $leadId = $send?->getLeadId() ?? (int) $legacy?->getLead()?->getId();

        $changed = true;
        $old     = null;

        try {
            if ($send instanceof InfobipSmsSend) {
                $old     = $this->applyToRow($send, $event, $failed);
                $changed = null !== $old;
                $this->note($source, $event, $send, $changed ? 'status changed' : 'skipped', $changed ? sprintf('%s -> %s (%s)', $old, $send->getStatus(), (string) ($event->getErrorName() ?? $event->getStatusName())) : 'replayed or out-of-order report, no change');

                if ($changed) {
                    $this->writeBack($send->getCampaignLogId(), $event);
                }
            } else {
                $this->writeBack((int) $legacy->getId(), $event);
            }

            // A fact about the phone: applied for any report of a known message, the model does not mark twice.
            if ($failed && $leadId > 0 && InfobipErrorCodes::isContactKind($kind)) {
                $reason = InfobipErrorCodes::KIND_CONTACT_UNSUBSCRIBE === $kind ? DoNotContact::UNSUBSCRIBED : DoNotContact::BOUNCED;
                $added = $this->dncModel->addDncForContact($leadId, 'sms', $reason, 'Infobip: '.($event->getErrorName() ?? $event->getStatusName()));

                if (false !== $added) {
                    $this->note($source, $event, $send, 'contact marked do-not-contact', sprintf('%s: %s', DoNotContact::UNSUBSCRIBED === $reason ? 'unsubscribed' : 'bounced', (string) ($event->getErrorName() ?? $event->getStatusName())), false, $leadId);
                }
            }

            if ($changed && $failed && InfobipErrorCodes::KIND_ACCOUNT === $kind) {
                $this->raiseAccountError($event, $send, $source);
            }
        } finally {
            // Last, and also when the write-back, DNC or account error throws: the status is already saved, and the retry of the
            // report is a replay (no change, no event), so this is the only moment the event can go out. The notifier never throws.
            if ($send instanceof InfobipSmsSend && null !== $old) {
                $this->notifier->notify($send, $old, $source, $this->occurredAt($event));
            }
        }
    }

    /**
     * One line of the Log tab. Nothing from the recovery cron (Wellington 2026-12-18: it logs only its start and end).
     */
    private function note(string $source, SmsReportEvent $event, ?InfobipSmsSend $send, string $step, string $message, bool $error = false, ?int $contactId = null): void
    {
        if (SmsStatusChangedEvent::SOURCE_RECOVER === $source) {
            return;
        }

        EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_REPORT, $step, $contactId ?? $send?->getLeadId(), $event->getMessageId(), $message, $error, null, $send?->getId());
    }

    private function find(string $callbackData, string $messageId, int $numberId): ?InfobipSmsSend
    {
        $repository = $this->em->getRepository(InfobipSmsSend::class);

        if (str_starts_with($callbackData, InfobipSmsSend::CALLBACK_PREFIX) && ctype_digit($id = substr($callbackData, strlen(InfobipSmsSend::CALLBACK_PREFIX)))) {
            $send = $repository->find((int) $id);

            if ($send instanceof InfobipSmsSend && $send->getNumberId() === $numberId) {
                return $send;
            }
        }

        return $repository->findOneByMessageId($messageId, $numberId);
    }

    /**
     * @return string|null the status the row had before this report, null when nothing changed (a replay or a stale pending report changes nothing)
     */
    private function applyToRow(InfobipSmsSend $send, SmsReportEvent $event, bool $failed): ?string
    {
        $status = match (true) {
            'delivered' === $event->getState() => InfobipSmsSend::STATUS_DELIVERED,
            $failed                            => InfobipSmsSend::STATUS_FAILED,
            default                            => InfobipSmsSend::STATUS_SENT,
        };
        $final = in_array($send->getStatus(), [InfobipSmsSend::STATUS_DELIVERED, InfobipSmsSend::STATUS_FAILED], true);

        if (null === $send->getMessageId()) {
            $send->setMessageId($event->getMessageId());
        }

        // A message id other than the row's current one is an old message (history only); a non-final report never undoes a final one.
        if ($send->getMessageId() !== $event->getMessageId() || ($final && InfobipSmsSend::STATUS_SENT === $status)) {
            return null;
        }

        $note = trim($event->getStatusName().('' !== $event->getDescription() ? ' - '.$event->getDescription() : ''));
        $last = $send->getHistory()[count($send->getHistory()) - 1] ?? null;

        if (null !== $last && $last['status'] === $status && $send->getStatus() === $status && ($send->getReport()['status'] ?? null) === $event->getStatusName()) {
            return null;
        }

        $old = $send->getStatus();
        $send->setStatus($status)->setReport($this->reportOf($event))->setError($failed ? ('' !== $event->getDescription() ? $event->getDescription() : $event->getStatusName()) : null)
            ->setErrorCode($failed ? ($event->getErrorName() ?? ('' !== $event->getStatusName() ? $event->getStatusName() : null)) : null)
            ->addHistory($status, $note, $this->utc($event->getDoneAt()))
            ->touch();
        // The mapping tracks changes only on persist (Mautic's ClassMetadataBuilder: deferred explicit).
        $this->em->persist($send);
        $this->em->flush();

        return $old;
    }

    /**
     * The status goes back to the campaign log the send came from, where the contact timeline reads it (same key as before).
     */
    private function writeBack(?int $logId, SmsReportEvent $event): void
    {
        $log = $logId > 0 ? $this->em->getRepository(LeadEventLog::class)->find($logId) : null;

        if (!$log instanceof LeadEventLog) {
            return;
        }

        $log->appendToMetadata(['infobip_report' => $this->reportOf($event)]);
        $this->em->persist($log);
        $this->em->flush();
    }

    private function raiseAccountError(SmsReportEvent $event, ?InfobipSmsSend $send, string $source): void
    {
        $code = (string) ($event->getErrorName() ?? $event->getStatusName());

        // Once per number and error in 6 hours: a campaign hits the same wall for every contact. The other failed rows of the
        // same number and code tell whether it was already raised; only rows marked when the alert was dispatched count,
        // by that moment (a refusal at send time raises no alert, and a later touch of a row does not renew the window).
        if (null !== $send) {
            $since   = new \DateTimeImmutable('-'.self::ALERT_COOLDOWN.' seconds', new \DateTimeZone('UTC'));
            $earlier = (int) $this->em->getRepository(InfobipSmsSend::class)->createQueryBuilder('s')
                ->select('COUNT(s.id)')
                ->where('s.numberId = :n')->andWhere('s.errorCode = :c')->andWhere('s.id <> :id')->andWhere('s.alertRaisedAt >= :since')
                ->setParameter('n', $send->getNumberId())->setParameter('c', $code)->setParameter('id', $send->getId())->setParameter('since', $since)
                ->getQuery()->getSingleScalarResult();

            if ($earlier > 0) {
                // The recover cron logs only its start and end (Wellington #4).
                if (SmsStatusChangedEvent::SOURCE_RECOVER !== $source) {
                    EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_ALERT, 'account alert skipped', null, $event->getMessageId(), sprintf('already raised in the last 6 hours (%s, number #%d)', $code, $event->getNumberId()), false, null, $send->getId());
                }

                return;
            }
        }

        if (null !== $send) {
            $send->markAlertRaised();
            $this->em->persist($send);
            $this->em->flush();
        }

        $this->logger->error('Infobip: an SMS was refused because of the account.', ['number_id' => $event->getNumberId(), 'code' => $code, 'description' => $event->getDescription()]);

        if (SmsStatusChangedEvent::SOURCE_RECOVER !== $source) {
            EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_ALERT, 'account alert raised', null, $event->getMessageId(), sprintf('%s (number #%d)', $code, $event->getNumberId()), true, null, $send?->getId());
        }

        $this->dispatcher->dispatch($event, InfobipEvents::SMS_ACCOUNT_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    private function reportOf(SmsReportEvent $event): array
    {
        return [
            'messageId'   => $event->getMessageId(),
            'state'       => $event->getState(),
            'status'      => $event->getStatusName(),
            'error'       => $event->getErrorName(),
            'description' => $event->getDescription(),
            'doneAt'      => $event->getDoneAt(),
        ];
    }

    private function occurredAt(SmsReportEvent $event): ?\DateTimeImmutable
    {
        $utc = $this->utc($event->getDoneAt());

        return null === $utc ? null : new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    private function utc(?string $iso): ?string
    {
        if (null === $iso || '' === $iso) {
            return null;
        }

        try {
            return (new \DateTimeImmutable($iso))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }
}
