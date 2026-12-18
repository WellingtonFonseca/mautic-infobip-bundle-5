<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Event\SmsStatusChangedEvent;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;

/**
 * The one way an SMS leaves through this plugin, for any caller (the campaign action, the n8n dispatch, anything else): it writes
 * the send log row (the screen "Disparos SMS" reads it), sends through InfobipClient with the id of that row as callbackData, and
 * records what Infobip answered. From there the plugin owns the message: the delivery report (SmsReportProcessor) and the recovery
 * cron (Command/RecoverCommand) update the row, mark Do Not Contact on a permanent error and raise the account alert.
 *
 * Context keys (all optional): source (caller name, default 'infobip'), campaignLogId (campaign_lead_event_log.id: the status is
 * written back there), templateId, origin (InfobipSmsSend::ORIGIN_*; default: campaign when campaignLogId is set,
 * else direct).
 */
class InfobipSmsSender
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InfobipClient $client,
        private readonly SmsStatusNotifier $notifier,
        private readonly ?EventLog $log = null,
    ) {
    }

    /**
     * Sends one SMS. Never throws for a refusal; the row is kept either way.
     *
     * @param array{source?: string, campaignLogId?: ?int, templateId?: ?int} $context
     *
     * @return array{accepted: bool, status: ?int, messageId: ?string, error: ?string, response: string, code: ?string, sendId: ?int}
     */
    public function send(InfobipNumber $number, ?int $contactId, string $phone, string $text, array $context = []): array
    {
        $send = $this->newRow($number, $contactId, $phone, $text, $context)->addHistory(InfobipSmsSend::STATUS_PENDING);
        $this->em->persist($send);
        // Flushed before the call: its id is the callbackData, and a send that dies half way still leaves its trace.
        $this->em->flush();

        $sendId = $send->getId();
        EventLog::note($this->log, InfobipEventLogEntry::SOURCE_SEND, 'send start', $contactId, null, sprintf('number #%s, source %s, origin %s', (string) $number->getId(), $send->getSource(), $send->getOrigin()), false, null, $sendId);

        try {
            $answer = $this->client->sendSms($number, $phone, $text, InfobipSmsSend::CALLBACK_PREFIX.$send->getId());
        } catch (\Throwable $e) {
            EventLog::note($this->log, InfobipEventLogEntry::SOURCE_SEND, 'send failed with an exception', $contactId, null, get_debug_type($e).': '.$e->getMessage(), true, null, $sendId);
            // The pending row exists: its event is not lost when the call dies.
            $this->notifier->notify($send, null, SmsStatusChangedEvent::SOURCE_SEND, null, InfobipSmsSend::STATUS_PENDING);

            throw $e;
        }

        $send->setRequestBody($answer['request'] ?? '')->setResponseBody($answer['response'])->setMessageId($answer['messageId'])->setStatus($answer['accepted'] ? InfobipSmsSend::STATUS_SENT : InfobipSmsSend::STATUS_FAILED)->touch();

        if (!$answer['accepted']) {
            $send->setError((string) $answer['error'])->setErrorCode($answer['code']);
        }

        $accepted = (bool) $answer['accepted'];
        EventLog::note(
            $this->log,
            InfobipEventLogEntry::SOURCE_SEND,
            $accepted ? 'accepted by Infobip' : 'refused by Infobip',
            $contactId,
            $answer['messageId'] ?? null,
            $accepted
                ? sprintf('HTTP %s, message id %s', (string) ($answer['status'] ?? '-'), (string) $answer['messageId'])
                : sprintf('HTTP %s, code %s, error: %s', (string) ($answer['status'] ?? '-'), (string) ($answer['code'] ?? '-'), (string) $answer['error']),
            !$accepted,
            '' === (string) ($answer['response'] ?? '') ? null : (string) $answer['response'],
            $sendId,
        );

        $send->addHistory($send->getStatus(), (string) ($answer['messageId'] ?? $answer['error'] ?? ''));
        // Persist again: the mapping tracks changes only on persist (Mautic's ClassMetadataBuilder: deferred explicit).
        $this->em->persist($send);

        try {
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->notifier->notify($send, null, SmsStatusChangedEvent::SOURCE_SEND, null, InfobipSmsSend::STATUS_PENDING);

            throw $e;
        }

        // Notified only after the final flush: a listener never runs between the pending row and the call to Infobip.
        // Explicit new status: the row already holds the final one, so 1st = null -> pending, 2nd = pending -> sent/failed.
        $this->notifier->notify($send, null, SmsStatusChangedEvent::SOURCE_SEND, null, InfobipSmsSend::STATUS_PENDING);
        $this->notifier->notify($send, InfobipSmsSend::STATUS_PENDING, SmsStatusChangedEvent::SOURCE_SEND);

        return $answer + ['sendId' => $send->getId()];
    }

    /**
     * A row for a send that was prepared and not sent on purpose (the campaign step in 'test' or 'paused'): the screen shows what
     * would have gone out. Nothing is sent to Infobip.
     *
     * @param array{source?: string, campaignLogId?: ?int, templateId?: ?int} $context
     */
    public function recordNotSent(?InfobipNumber $number, ?int $contactId, string $phone, string $text, array $context = []): InfobipSmsSend
    {
        $send = $this->newRow($number, $contactId, $phone, $text, $context)->setStatus(InfobipSmsSend::STATUS_NOT_SENT)->addHistory(InfobipSmsSend::STATUS_NOT_SENT);
        $this->em->persist($send);
        $this->em->flush();
        $this->notifier->notify($send, null, SmsStatusChangedEvent::SOURCE_SEND);

        return $send;
    }

    /**
     * @param array{source?: string, campaignLogId?: ?int, templateId?: ?int} $context
     */
    private function newRow(?InfobipNumber $number, ?int $contactId, string $phone, string $text, array $context): InfobipSmsSend
    {
        return (new InfobipSmsSend())
            ->setSource((string) ($context['source'] ?? InfobipSmsSend::SOURCE_INFOBIP))
            ->setLeadId($contactId)
            ->setNumberId($number?->getId())
            ->setTemplateId($context['templateId'] ?? null)
            ->setCampaignLogId($context['campaignLogId'] ?? null)
            ->setOrigin($context['origin'] ?? match (true) {
                null !== ($context['campaignLogId'] ?? null) => InfobipSmsSend::ORIGIN_CAMPAIGN,
                default                                      => InfobipSmsSend::ORIGIN_DIRECT,
            })
            ->setPhone($phone)
            ->setText($text);
    }
}
