<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\ClassMetadata;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;

/**
 * One step of a Infobip send, for the "Log" tab of the plugin settings: what the plugin did, in which order, and how it ended.
 * Rows are written by InfobipEventLogEntryRepository::record() (plain SQL), never through the entity manager, and dropped after
 * InfobipEventLogEntryRepository::KEEP_DAYS days. A fresh install creates the table from this metadata; an upgrade, MauticInfobipBundle::onPluginUpdate.
 */
class InfobipEventLogEntry
{
    public const TABLE_NAME = 'infobip_event_log';

    public const LEVEL_INFO  = 'info';
    public const LEVEL_ERROR = 'error';

    public const SOURCE_CAMPAIGN = 'campaign';
    public const SOURCE_API      = 'api';
    public const SOURCE_SEND     = 'send';
    public const SOURCE_REPORT   = 'report';
    public const SOURCE_INBOUND  = 'inbound';
    public const SOURCE_RECOVER  = 'recover';
    public const SOURCE_ALERT    = 'alert';

    /** Longest short note (message column) and longest masked Infobip answer (response column), in characters. */
    public const MESSAGE_MAX  = 2000;
    public const RESPONSE_MAX = 100000;

    private ?int $id = null;
    private \DateTimeImmutable $createdAt;
    private string $source = '';
    private string $step = '';
    private string $level = self::LEVEL_INFO;
    private ?int $contactId = null;
    private ?int $sendId = null;
    private ?string $messageId = null;
    private ?string $message = null;
    private ?string $response = null;

    public static function loadMetadata(ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);
        $builder->setTable(self::TABLE_NAME)->setCustomRepositoryClass(InfobipEventLogEntryRepository::class);
        $builder->addId();
        $builder->createField('createdAt', Types::DATETIME_IMMUTABLE)->columnName('created_at')->build();
        $builder->createField('source', Types::STRING)->columnName('source')->length(32)->build();
        $builder->createField('step', Types::STRING)->columnName('step')->length(191)->build();
        $builder->createField('level', Types::STRING)->columnName('level')->length(8)->build();
        $builder->createField('contactId', Types::INTEGER)->columnName('contact_id')->nullable()->build();
        $builder->createField('sendId', Types::INTEGER)->columnName('send_id')->nullable()->build();
        $builder->createField('messageId', Types::STRING)->columnName('message_id')->length(255)->nullable()->build();
        $builder->createField('message', Types::TEXT)->columnName('message')->nullable()->build();
        $builder->createField('response', Types::TEXT)->columnName('response')->length(16777215)->nullable()->build();
        $builder->addIndex(['created_at'], 'infobip_event_log_created');
        $builder->addIndex(['send_id'], 'infobip_event_log_send');
        $builder->addIndex(['message_id'], 'infobip_event_log_message');
    }
}
