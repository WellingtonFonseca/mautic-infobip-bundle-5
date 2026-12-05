<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Factory\MauticFactory;
use Mautic\PluginBundle\Bundle\PluginBundleBase;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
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
    }
}
