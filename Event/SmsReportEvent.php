<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * One delivery report of one SMS, read from the body Infobip posts to the notifyUrl.
 */
class SmsReportEvent extends Event
{
    /**
     * @param string               $state       delivered|pending|undelivered|expired|rejected (Infobip's status group, lower case)
     * @param string|null          $errorName   Infobip's error name (EC_*), null when there is no error
     * @param bool|null            $permanent   Infobip's "permanent" flag of the error, null when none
     * @param string|null          $kind        InfobipErrorCodes::KIND_*, null when there is no error
     * @param array<string, mixed> $raw         the result as posted
     */
    public function __construct(
        private readonly int $numberId,
        private readonly string $messageId,
        private readonly ?string $callbackData,
        private readonly string $state,
        private readonly string $statusName,
        private readonly ?string $errorName,
        private readonly ?bool $permanent,
        private readonly ?string $kind,
        private readonly ?string $textKey,
        private readonly string $description,
        private readonly ?string $doneAt,
        private readonly array $raw,
    ) {
    }

    public function getNumberId(): int
    {
        return $this->numberId;
    }

    public function getMessageId(): string
    {
        return $this->messageId;
    }

    /** What the sender put in callbackData when it sent the message (the n8n dispatch sends its log id). */
    public function getCallbackData(): ?string
    {
        return $this->callbackData;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function getStatusName(): string
    {
        return $this->statusName;
    }

    public function getErrorName(): ?string
    {
        return $this->errorName;
    }

    public function isPermanent(): ?bool
    {
        return $this->permanent;
    }

    public function getKind(): ?string
    {
        return $this->kind;
    }

    /** Translation key of the pt-BR/en text of the error, null when there is no error. */
    public function getTextKey(): ?string
    {
        return $this->textKey;
    }

    /** Infobip's own description of the status or the error (English). */
    public function getDescription(): string
    {
        return $this->description;
    }

    public function getDoneAt(): ?string
    {
        return $this->doneAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function getRaw(): array
    {
        return $this->raw;
    }
}
