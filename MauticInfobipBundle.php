<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Factory\MauticFactory;
use Mautic\PluginBundle\Bundle\PluginBundleBase;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;

class MauticInfobipBundle extends PluginBundleBase
{
    /**
     * Mautic only creates a plugin's tables on first install: an install that already had the plugin gets the
     * numbers table here, on the version bump that introduced it, and only when missing.
     *
     * @param array<string, \Doctrine\ORM\Mapping\ClassMetadata<object>>|null $metadata
     */
    public static function onPluginUpdate(Plugin $plugin, MauticFactory $factory, $metadata = null, ?Schema $installedSchema = null): void
    {
        if (!empty($metadata[InfobipNumber::class]) && (null === $installedSchema || !$installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME))) {
            self::installPluginSchema([$metadata[InfobipNumber::class]], $factory);
            // The table was just created with every column of this version: the steps below are for the older ones.
            $installedSchema = null;
        }

        // 0.7.0: the table of an install that had it gets the column of the permissions the test saves.
        if (null !== $installedSchema && $installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME) && !$installedSchema->getTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME)->hasColumn('permissions')) {
            $factory->getDatabase()->executeStatement('ALTER TABLE '.MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME.' ADD permissions LONGTEXT DEFAULT NULL');
        }

        // 0.8.0: the secret of the URL of the delivery reports; the numbers already saved get theirs now.
        if (null !== $installedSchema && $installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME) && !$installedSchema->getTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME)->hasColumn('report_token')) {
            $connection = $factory->getDatabase();
            $table      = MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME;
            $connection->executeStatement('ALTER TABLE '.$table.' ADD report_token VARCHAR(255) DEFAULT NULL');

            foreach ($connection->fetchFirstColumn('SELECT id FROM '.$table) as $id) {
                $connection->executeStatement('UPDATE '.$table.' SET report_token = ? WHERE id = ?', [bin2hex(random_bytes(16)), $id]);
            }
        }

        // 0.10.0: the opt-out words of the SMS replies.
        if (null !== $installedSchema && $installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME) && !$installedSchema->getTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME)->hasColumn('opt_out_keywords')) {
            $factory->getDatabase()->executeStatement('ALTER TABLE '.MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME.' ADD opt_out_keywords LONGTEXT DEFAULT NULL');
        }

        // 0.11.0: the table of the SMS templates, for an install that had the plugin before it.
        if (!empty($metadata[InfobipSmsTemplate::class]) && (null === $installedSchema || !$installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipSmsTemplate::TABLE_NAME))) {
            self::installPluginSchema([$metadata[InfobipSmsTemplate::class]], $factory);
        }

        // 0.13.0: the plugin's own send log. The sends the campaign action logged before it are copied in, so the screen keeps them.
        if (!empty($metadata[InfobipSmsSend::class]) && (null === $installedSchema || !$installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME))) {
            self::installPluginSchema([$metadata[InfobipSmsSend::class]], $factory);
            self::backfillSends($factory->getDatabase());
        } elseif (null !== $installedSchema && $installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME) && !$installedSchema->getTable(MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME)->hasColumn('alert_raised_at')) {
            // The marker of the account alert that was really dispatched (the cooldown counts only these).
            $factory->getDatabase()->executeStatement('ALTER TABLE '.MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME.' ADD alert_raised_at DATETIME DEFAULT NULL COMMENT \'(DC2Type:datetime_immutable)\'');
        }

        // The body sent to Infobip and the body it answered, kept per send for the details modal.
        if (null !== $installedSchema && $installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME) && !$installedSchema->getTable(MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME)->hasColumn('request_body')) {
            $factory->getDatabase()->executeStatement('ALTER TABLE '.MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME.' ADD request_body LONGTEXT DEFAULT NULL, ADD response_body LONGTEXT DEFAULT NULL');
        }

        // 0.40.0: the table of the Log tab (step-by-step log of every SMS).
        if (!empty($metadata[InfobipEventLogEntry::class]) && (null === $installedSchema || !$installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipEventLogEntry::TABLE_NAME))) {
            self::installPluginSchema([$metadata[InfobipEventLogEntry::class]], $factory);
        }

        self::addOrigin($installedSchema, $factory);
    }

    /**
     * 0.37.0: the origin of every send (campaign, segment or direct). The sends that already exist get it from the campaign log they hold.
     */
    private static function addOrigin(?Schema $installedSchema, MauticFactory $factory): void
    {
        $sends = MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME;

        if (null !== $installedSchema && $installedSchema->hasTable($sends) && !$installedSchema->getTable($sends)->hasColumn('origin')) {
            $connection = $factory->getDatabase();
            $connection->executeStatement('ALTER TABLE '.$sends.' ADD origin VARCHAR(255) NOT NULL DEFAULT \'direct\'');
            $connection->executeStatement('UPDATE '.$sends.' SET origin = \'campaign\' WHERE campaign_log_id IS NOT NULL');
            $connection->executeStatement('CREATE INDEX infobip_sms_origin ON '.$sends.' (origin)');
        }
    }

    /**
     * Copies the campaign logs of the "Enviar SMS (Infobip)" action into the send log (once, right after the table is created).
     * The metadata of a log is PHP-serialized: infobip (the send) and infobip_report (the delivery report).
     */
    private static function backfillSends(\Doctrine\DBAL\Connection $connection): void
    {
        $table = MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME;
        $rows  = $connection->fetchAllAssociative(
            'SELECT l.id, l.lead_id, l.date_triggered, l.metadata, e.properties FROM '.MAUTIC_TABLE_PREFIX.'campaign_lead_event_log l INNER JOIN '.MAUTIC_TABLE_PREFIX.'campaign_events e ON e.id = l.event_id WHERE e.type = ? AND l.metadata LIKE ?',
            ['infobip.sms.send', '%"infobip"%']
        );

        foreach ($rows as $row) {
            $metadata = @unserialize((string) $row['metadata'], ['allowed_classes' => false]);
            $send     = is_array($metadata) && is_array($metadata['infobip'] ?? null) ? $metadata['infobip'] : null;

            if (null === $send) {
                continue;
            }

            $report = is_array($metadata['infobip_report'] ?? null) ? $metadata['infobip_report'] : [];
            $state  = (string) ($report['state'] ?? '');
            $status = in_array($send['status'] ?? null, ['test', 'paused'], true) ? InfobipSmsSend::STATUS_NOT_SENT : match (true) {
                [] !== $report && 'delivered' === $state                                   => InfobipSmsSend::STATUS_DELIVERED,
                [] !== $report && in_array($state, ['undelivered', 'expired', 'rejected'], true) => InfobipSmsSend::STATUS_FAILED,
                true === ($send['sent'] ?? false)                                          => InfobipSmsSend::STATUS_SENT,
                default                                                                    => InfobipSmsSend::STATUS_FAILED,
            };
            $date = (string) $row['date_triggered'];

            $connection->insert($table, [
                'source'          => InfobipSmsSend::SOURCE_INFOBIP,
                'origin'          => InfobipSmsSend::ORIGIN_CAMPAIGN,
                'lead_id'         => (int) $row['lead_id'],
                'number_id'       => isset($send['number']) ? (int) $send['number'] : null,
                'template_id'     => isset($send['template']) ? (int) $send['template'] : null,
                'campaign_log_id' => (int) $row['id'],
                'phone'           => (string) ($send['to'] ?? ''),
                'text'            => (string) ($send['text'] ?? ''),
                'message_id'      => isset($send['messageId']) ? (string) $send['messageId'] : null,
                'status'          => $status,
                'error'           => InfobipSmsSend::STATUS_FAILED === $status ? (string) ($report['description'] ?? $send['error'] ?? '') : null,
                'error_code'      => InfobipSmsSend::STATUS_FAILED === $status && isset($report['error']) ? (string) $report['error'] : null,
                'history'         => json_encode([['status' => InfobipSmsSend::STATUS_NOT_SENT === $status ? $status : (true === ($send['sent'] ?? false) ? InfobipSmsSend::STATUS_SENT : InfobipSmsSend::STATUS_FAILED), 'date' => $date, 'note' => (string) ($send['messageId'] ?? '')]]),
                'report'          => json_encode($report),
                'date_added'      => $date,
                'date_modified'   => $date,
            ]);
        }
    }
}
