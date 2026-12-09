<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Event;

use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * The status of one send row (InfobipSmsSend) really changed and was saved. Payload: see InfobipEvents::SMS_STATUS_CHANGED.
 */
class SmsStatusChangedEvent extends Event
{
    public const SOURCE_SEND     = 'send';
    public const SOURCE_CALLBACK = 'callback';
    public const SOURCE_RECOVER  = 'recover';

    public function __construct(
        private readonly InfobipSmsSend $send,
        private readonly ?string $oldStatus,
        private readonly string $source,
        private readonly \DateTimeImmutable $occurredAt,
    ) {
    }

    public function getSend(): InfobipSmsSend
    {
        return $this->send;
    }

    public function getSendId(): ?int
    {
        return $this->send->getId();
    }

    public function getMessageId(): ?string
    {
        return $this->send->getMessageId();
    }

    public function getContactId(): ?int
    {
        return $this->send->getLeadId();
    }

    public function getPhone(): string
    {
        return $this->send->getPhone();
    }

    public function getNumberId(): ?int
    {
        return $this->send->getNumberId();
    }

    /** Null on the first status of a new row. */
    public function getOldStatus(): ?string
    {
        return $this->oldStatus;
    }

    public function getNewStatus(): string
    {
        return $this->send->getStatus();
    }

    public function getError(): ?string
    {
        return $this->send->getError();
    }

    public function getErrorCode(): ?string
    {
        return $this->send->getErrorCode();
    }

    public function getCampaignLogId(): ?int
    {
        return $this->send->getCampaignLogId();
    }

    /** send|callback|recover */
    public function getSource(): string
    {
        return $this->source;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
