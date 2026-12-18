<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Integration;

use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Integration\AbstractIntegration;
use MauticPlugin\MauticInfobipBundle\Service\Changelog;
use MauticPlugin\MauticInfobipBundle\Service\SendFilters;

/**
 * Gives the plugin its tile on Settings > Plugins. The plugin has no keys and no features yet, so a new integration is born on, and
 * its tile is colored. The tile's icon is Assets/img/mauticinfobip.png (core looks for <integration name in lower case>.png, not for
 * icon.png; icon.png is the same file, for the plugin's own page).
 */
class MauticInfobipIntegration extends AbstractIntegration
{
    public const NAME = 'MauticInfobip';

    public const DOCS_URL = 'https://wellingtonfonseca.github.io/mautic-infobip-bundle-5/';

    public const ICON = 'plugins/MauticInfobipBundle/Assets/img/mauticinfobip.png';

    public function getName(): string
    {
        return self::NAME;
    }

    public function getDisplayName(): string
    {
        return 'Infobip';
    }

    /**
     * Core builds the row of a new integration (no id yet) and hands it here before saving it, unpublished. It is published here.
     */
    public function setIntegrationSettings(Integration $settings): void
    {
        if (null === $settings->getId()) {
            $settings->setIsPublished(true);
        }

        parent::setIntegrationSettings($settings);
    }

    public function getAuthenticationType(): string
    {
        return 'none';
    }

    /**
     * The About block and the change log under the fields of the first tab (core draws the 'custom' note there).
     * Core asks for the other sections too, and wants its own [text, type] pair for them.
     *
     * @return array<int|string, mixed>
     */
    public function getFormNotes($section)
    {
        if ('custom' !== $section) {
            return parent::getFormNotes($section);
        }

        return [
            'custom'     => true,
            'template'   => '@MauticInfobip/Integration/_notes.html.twig',
            'parameters' => ['days' => Changelog::days(), 'icon' => self::ICON, 'version' => self::version(), 'docsUrl' => self::DOCS_URL, 'logDateFormat' => $this->logDateFormat()],
        ];
    }

    /**
     * The installed version, read from Config/config.php so it is never repeated here.
     */
    private static function version(): string
    {
        $config = require __DIR__.'/../Config/config.php';

        return (string) ($config['version'] ?? '');
    }

    /** The date format the Log tab's period fields use: the same table as the Disparos SMS screen (SendFilters::DATE_FORMATS). */
    private function logDateFormat(): string
    {
        $locale = $this->translator->getLocale();

        return SendFilters::DATE_FORMATS[$locale] ?? SendFilters::DATE_FORMATS[explode('_', $locale)[0]] ?? SendFilters::DATE_FORMATS['pt_BR'];
    }
}
