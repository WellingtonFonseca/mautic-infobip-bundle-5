<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * The plugin's own log of one SMS it sent, whoever asked for it (the campaign action, the n8n dispatch, any other caller of
 * Service/InfobipSmsSender). The delivery reports and the recovery cron update this row; the screen "Disparos SMS" reads it.
 *
 * The table is created by MauticInfobipBundle::onPluginUpdate() for installs that already had the plugin.
 */
class InfobipSmsSend
{
    public const TABLE_NAME = 'infobip_sms_sends';

    public const SOURCE_INFOBIP = 'infobip';

    /**
     * Where the send came from, kept apart from 'source' (the caller's name) so the sends can be split into campaign vs transactional
     * later (a flag on the Mirror, other CRMs): a campaign step, a segment send, or a direct call (the number test).
     */
    public const ORIGIN_CAMPAIGN  = 'campaign';
    public const ORIGIN_SEGMENT   = 'segment';
    public const ORIGIN_DIRECT    = 'direct';

    /** What a caller of the plugin may declare (ORIGIN_DIRECT is only for the plugin's own number test). */
    public const ORIGINS = [self::ORIGIN_CAMPAIGN, self::ORIGIN_SEGMENT, self::ORIGIN_DIRECT];

    /** callbackData of the messages sent by the plugin: PREFIX + the id of this row. */
    public const CALLBACK_PREFIX = 'ibs:';

    public const STATUS_PENDING   = 'pending';
    public const STATUS_SENT      = 'sent';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_NOT_SENT  = 'not_sent';

    private ?int $id = null;

    /** Who asked for the send: 'infobip' (the campaign action), 'n8n-dispatch' or any caller's own name. */
    private string $source = self::SOURCE_INFOBIP;

    /** ORIGIN_* of the send. */
    private string $origin = self::ORIGIN_DIRECT;

    private ?int $leadId = null;

    private ?int $numberId = null;

    private ?int $templateId = null;

    /** The campaign log (campaign_lead_event_log.id) the status is written back to, when the send came from a campaign. */
    private ?int $campaignLogId = null;

    private string $phone = '';

    private ?string $text = null;

    private ?string $messageId = null;

    private string $status = self::STATUS_PENDING;

    private ?string $error = null;

    /** Infobip's error name of the last report (EC_*) or of the refusal. */
    private ?string $errorCode = null;

    /** @var list<array{status: string, date: string, note: string}> */
    private array $history = [];

    /** @var array<string, mixed> the last delivery report, as mapped (state, status, error, description, doneAt) */
    private array $report = [];

    /** The JSON body sent to Infobip (never the Authorization header); null on rows from before it was kept. */
    private ?string $requestBody = null;

    /** The body Infobip answered (cut at 2000 characters); null on rows from before it was kept. */
    private ?string $responseBody = null;

    private \DateTimeImmutable $dateAdded;

    private \DateTimeImmutable $dateModified;

    /** UTC moment the account alert of this row was dispatched; null when it never raised one. */
    private ?\DateTimeImmutable $alertRaisedAt = null;

    public function __construct()
    {
        $this->dateAdded    = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->dateModified = $this->dateAdded;
    }

    /**
     * @param ORM\ClassMetadata<InfobipSmsSend> $metadata
     */
    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(InfobipSmsSendRepository::class)
            ->addIndex(['status', 'date_added'], 'infobip_sms_status')
            ->addIndex(['message_id'], 'infobip_sms_message')
            ->addIndex(['campaign_log_id'], 'infobip_sms_campaign_log')
            ->addIndex(['source'], 'infobip_sms_source')
            ->addIndex(['origin'], 'infobip_sms_origin');

        $builder->addId();
        $builder->addNamedField('source', 'string', 'source');
        $builder->createField('origin', 'string')->columnName('origin')->option('default', self::ORIGIN_DIRECT)->build();
        $builder->addNamedField('leadId', 'integer', 'lead_id', true);
        $builder->addNamedField('numberId', 'integer', 'number_id', true);
        $builder->addNamedField('templateId', 'integer', 'template_id', true);
        $builder->addNamedField('campaignLogId', 'integer', 'campaign_log_id', true);
        $builder->addNamedField('phone', 'string', 'phone');
        $builder->addNamedField('text', 'text', 'text', true);
        $builder->addNamedField('messageId', 'string', 'message_id', true);
        $builder->addNamedField('status', 'string', 'status');
        $builder->addNamedField('error', 'text', 'error', true);
        $builder->addNamedField('errorCode', 'string', 'error_code', true);
        $builder->addNamedField('history', 'json', 'history');
        $builder->addNamedField('report', 'json', 'report');
        $builder->addNamedField('requestBody', 'text', 'request_body', true);
        $builder->addNamedField('responseBody', 'text', 'response_body', true);
        $builder->addNamedField('dateAdded', 'datetime_immutable', 'date_added');
        $builder->addNamedField('dateModified', 'datetime_immutable', 'date_modified');
        $builder->addNamedField('alertRaisedAt', 'datetime_immutable', 'alert_raised_at', true);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function setSource(string $source): self
    {
        $this->source = '' === trim($source) ? self::SOURCE_INFOBIP : mb_substr(trim($source), 0, 64);

        return $this;
    }

    public function getLeadId(): ?int
    {
        return $this->leadId;
    }

    public function setLeadId(?int $leadId): self
    {
        $this->leadId = $leadId;

        return $this;
    }

    public function getNumberId(): ?int
    {
        return $this->numberId;
    }

    public function setNumberId(?int $numberId): self
    {
        $this->numberId = $numberId;

        return $this;
    }

    public function getTemplateId(): ?int
    {
        return $this->templateId;
    }

    public function setTemplateId(?int $templateId): self
    {
        $this->templateId = $templateId;

        return $this;
    }

    public function getOrigin(): string
    {
        return $this->origin;
    }

    public function setOrigin(string $origin): self
    {
        $this->origin = in_array($origin, [self::ORIGIN_CAMPAIGN, self::ORIGIN_SEGMENT, self::ORIGIN_DIRECT], true) ? $origin : self::ORIGIN_DIRECT;

        return $this;
    }

    public function getCampaignLogId(): ?int
    {
        return $this->campaignLogId;
    }

    public function setCampaignLogId(?int $campaignLogId): self
    {
        $this->campaignLogId = $campaignLogId;

        return $this;
    }

    public function getPhone(): string
    {
        return $this->phone;
    }

    public function setPhone(string $phone): self
    {
        $this->phone = $phone;

        return $this;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(?string $text): self
    {
        $this->text = $text;

        return $this;
    }

    public function getMessageId(): ?string
    {
        return $this->messageId;
    }

    public function setMessageId(?string $messageId): self
    {
        $this->messageId = $messageId;

        return $this;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): self
    {
        $this->status = $status;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): self
    {
        $this->error = $error;

        return $this;
    }

    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }

    public function setErrorCode(?string $errorCode): self
    {
        $this->errorCode = $errorCode;

        return $this;
    }

    /**
     * @return list<array{status: string, date: string, note: string}>
     */
    public function getHistory(): array
    {
        return $this->history;
    }

    public function addHistory(string $status, string $note = '', ?string $date = null): self
    {
        $this->history[] = ['status' => $status, 'date' => $date ?? gmdate('Y-m-d H:i:s'), 'note' => $note];

        return $this;
    }

    public function getRequestBody(): ?string
    {
        return $this->requestBody;
    }

    public function setRequestBody(?string $requestBody): self
    {
        $this->requestBody = '' === (string) $requestBody ? null : $requestBody;

        return $this;
    }

    public function getResponseBody(): ?string
    {
        return $this->responseBody;
    }

    public function setResponseBody(?string $responseBody): self
    {
        $this->responseBody = '' === (string) $responseBody ? null : $responseBody;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getReport(): array
    {
        return $this->report;
    }

    /**
     * @param array<string, mixed> $report
     */
    public function setReport(array $report): self
    {
        $this->report = $report;

        return $this;
    }

    public function getDateAdded(): \DateTimeImmutable
    {
        return $this->dateAdded;
    }

    public function setDateAdded(\DateTimeImmutable $dateAdded): self
    {
        $this->dateAdded = $dateAdded;

        return $this;
    }

    public function getDateModified(): \DateTimeImmutable
    {
        return $this->dateModified;
    }

    public function getAlertRaisedAt(): ?\DateTimeImmutable
    {
        return $this->alertRaisedAt;
    }

    public function markAlertRaised(): self
    {
        $this->alertRaisedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this;
    }

    public function touch(): self
    {
        $this->dateModified = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $this;
    }
}
