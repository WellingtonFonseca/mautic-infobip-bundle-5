<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Model\DoNotContact as DncModel;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Event\SmsReportEvent;
use MauticPlugin\MauticInfobipBundle\EventListener\SmsSendSubscriber;
use MauticPlugin\MauticInfobipBundle\InfobipEvents;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Applies one delivery report (from the webhook or the recovery command, same path) to the send log of the plugin:
 *
 * - the row is found by the callbackData (InfobipSmsSend::CALLBACK_PREFIX + id), else by the message id; the old callbacks
 *   of messages already in flight are still read: ibsms:<campaign log id> (the campaign action before the send log existed).
 *   A report of a message that is not ours (a bare id of another sender) is ignored;
 * - the status and the history are updated (a replayed report is not written twice, a final state is not undone by a pending one)
 *   and written back to the campaign log the send came from (metadata.infobip_report), where the contact timeline reads it;
 * - a failure about the contact (InfobipErrorCodes contact kinds: number gone, STOP) puts the contact on Do Not Contact for sms;
 * - a failure about the account raises InfobipEvents::SMS_ACCOUNT_ERROR and a notification, once per number and error in 6 hours.
 *
 * Any exception goes up: the webhook answers 503 and Infobip sends the report again.
 */
class SmsReportProcessor
{
    private const ALERT_COOLDOWN = 21600;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly DncModel $dncModel,
        private readonly NotificationModel $notifications,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function process(SmsReportEvent $event): void
    {
        $data   = (string) $event->getCallbackData();
        $send   = $this->find($data, $event->getMessageId());
        $legacy = null;

        if (!$send instanceof InfobipSmsSend) {
            // Before the send log existed the callback was ibsms:<campaign log id>: there is no row, only the log.
            $legacy = str_starts_with($data, SmsSendSubscriber::CALLBACK_PREFIX) ? $this->em->getRepository(LeadEventLog::class)->find((int) substr($data, strlen(SmsSendSubscriber::CALLBACK_PREFIX))) : null;

            if (!$legacy instanceof LeadEventLog) {
                return;
            }
        }

        $failed = in_array($event->getState(), ['undelivered', 'expired', 'rejected'], true);
        $kind   = $event->getKind();
        $leadId = $send?->getLeadId() ?? (int) $legacy?->getLead()?->getId();

        $changed = true;

        if ($send instanceof InfobipSmsSend) {
            $changed = $this->applyToRow($send, $event, $failed);

            if ($changed) {
                $this->writeBack($send->getCampaignLogId(), $event);
            }
        } else {
            $this->writeBack((int) $legacy->getId(), $event);
        }

        // A fact about the phone: applied for any report of a known message, the model does not mark twice.
        if ($failed && $leadId > 0 && InfobipErrorCodes::isContactKind($kind)) {
            $reason = InfobipErrorCodes::KIND_CONTACT_UNSUBSCRIBE === $kind ? DoNotContact::UNSUBSCRIBED : DoNotContact::BOUNCED;
            $this->dncModel->addDncForContact($leadId, 'sms', $reason, 'Infobip: '.($event->getErrorName() ?? $event->getStatusName()));
        }

        if ($changed && $failed && InfobipErrorCodes::KIND_ACCOUNT === $kind) {
            $this->raiseAccountError($event, $send);
        }
    }

    private function find(string $callbackData, string $messageId): ?InfobipSmsSend
    {
        $repository = $this->em->getRepository(InfobipSmsSend::class);

        if (str_starts_with($callbackData, InfobipSmsSend::CALLBACK_PREFIX) && ctype_digit($id = substr($callbackData, strlen(InfobipSmsSend::CALLBACK_PREFIX)))) {
            $send = $repository->find((int) $id);

            if ($send instanceof InfobipSmsSend) {
                return $send;
            }
        }

        return $repository->findOneByMessageId($messageId);
    }

    /**
     * @return bool whether the row changed (a replay or a stale pending report changes nothing)
     */
    private function applyToRow(InfobipSmsSend $send, SmsReportEvent $event, bool $failed): bool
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
            return false;
        }

        $note = trim($event->getStatusName().('' !== $event->getDescription() ? ' - '.$event->getDescription() : ''));
        $last = $send->getHistory()[count($send->getHistory()) - 1] ?? null;

        if (null !== $last && $last['status'] === $status && $send->getStatus() === $status && ($send->getReport()['status'] ?? null) === $event->getStatusName()) {
            return false;
        }

        $send->setStatus($status)->setReport([
            'messageId'   => $event->getMessageId(),
            'state'       => $event->getState(),
            'status'      => $event->getStatusName(),
            'error'       => $event->getErrorName(),
            'description' => $event->getDescription(),
            'doneAt'      => $event->getDoneAt(),
        ])->setError($failed ? ('' !== $event->getDescription() ? $event->getDescription() : $event->getStatusName()) : null)
            ->setErrorCode($failed ? ($event->getErrorName() ?? ('' !== $event->getStatusName() ? $event->getStatusName() : null)) : null)
            ->addHistory($status, $note, $this->utc($event->getDoneAt()))
            ->touch();
        $this->em->flush();

        return true;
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

    private function raiseAccountError(SmsReportEvent $event, ?InfobipSmsSend $send): void
    {
        $code = (string) ($event->getErrorName() ?? $event->getStatusName());

        // Once per number and error in 6 hours: a campaign hits the same wall for every contact. The other failed rows of the
        // same number and code tell whether it was already raised.
        if (null !== $send) {
            $since   = new \DateTimeImmutable('-'.self::ALERT_COOLDOWN.' seconds');
            $earlier = (int) $this->em->getRepository(InfobipSmsSend::class)->createQueryBuilder('s')
                ->select('COUNT(s.id)')
                ->where('s.numberId = :n')->andWhere('s.errorCode = :c')->andWhere('s.id <> :id')->andWhere('s.dateModified >= :since')
                ->setParameter('n', $send->getNumberId())->setParameter('c', $code)->setParameter('id', $send->getId())->setParameter('since', $since)
                ->getQuery()->getSingleScalarResult();

            if ($earlier > 0) {
                return;
            }
        }

        $key  = 'mautic.infobip.report.error.'.$code;
        $text = $this->translator->trans($key);
        $text = $text !== $key ? $text : $event->getDescription();

        $this->dispatcher->dispatch($event, InfobipEvents::SMS_ACCOUNT_ERROR);
        $this->notifications->addNotification($this->translator->trans('mautic.infobip.report.account_error', ['%number%' => $event->getNumberId(), '%error%' => $text]), 'error', false, $this->translator->trans('mautic.infobip.report.account_error.header'), 'ri-error-warning-line');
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
