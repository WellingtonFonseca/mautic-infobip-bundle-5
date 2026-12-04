<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle;

use Doctrine\DBAL\Schema\Schema;
use Mautic\CoreBundle\Factory\MauticFactory;
use Mautic\PluginBundle\Bundle\PluginBundleBase;
use Mautic\PluginBundle\Entity\Plugin;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;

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

            return;
        }

        // 0.7.0: the table of an install that had it gets the column of the permissions the test saves.
        if (null !== $installedSchema && $installedSchema->hasTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME) && !$installedSchema->getTable(MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME)->hasColumn('permissions')) {
            $factory->getDatabase()->executeStatement('ALTER TABLE '.MAUTIC_TABLE_PREFIX.InfobipNumber::TABLE_NAME.' ADD permissions LONGTEXT DEFAULT NULL');
        }
    }
}
