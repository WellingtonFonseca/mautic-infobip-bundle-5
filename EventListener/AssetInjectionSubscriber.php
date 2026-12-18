<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Loads the plugin's script and style on every page, so the change log tab of the plugin's settings modal
 * (opened by ajax, with no page load of its own) is there when the modal comes up.
 */
class AssetInjectionSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [
            CoreEvents::VIEW_INJECT_CUSTOM_CONTENT => 'injectViewCustomContent',
        ];
    }

    public function injectViewCustomContent(CustomContentEvent $customContentEvent): void
    {
        if ('page.header.left' !== $customContentEvent->getContext()) {
            return;
        }

        $jsRelativePath        = 'Assets/js/plugin-changelog-tab.js';
        $logJsRelativePath     = 'Assets/js/plugin-log-tab.js';
        $aboutJsRelativePath   = 'Assets/js/plugin-about-tab.js';
        $numbersJsRelativePath = 'Assets/js/infobip-numbers.js';
        $statusJsRelativePath  = 'Assets/js/number-status-toggle.js';
        $chipsJsRelativePath   = 'Assets/js/optout-chips.js';
        $smsJsRelativePath     = 'Assets/js/sms-template.js';
        $cssRelativePath       = 'Assets/css/mauticinfobip.css';

        $customContentEvent->addContent(
            '<script src="/plugins/MauticInfobipBundle/'.$jsRelativePath.'?v='.$this->assetVersion($jsRelativePath).'"></script>'
            .'<script src="/plugins/MauticInfobipBundle/'.$logJsRelativePath.'?v='.$this->assetVersion($logJsRelativePath).'"></script>'
            .'<script src="/plugins/MauticInfobipBundle/'.$aboutJsRelativePath.'?v='.$this->assetVersion($aboutJsRelativePath).'"></script>'
            .'<script src="/plugins/MauticInfobipBundle/'.$numbersJsRelativePath.'?v='.$this->assetVersion($numbersJsRelativePath).'"></script>'
            .'<script src="/plugins/MauticInfobipBundle/'.$statusJsRelativePath.'?v='.$this->assetVersion($statusJsRelativePath).'"></script>'
            .'<script src="/plugins/MauticInfobipBundle/'.$chipsJsRelativePath.'?v='.$this->assetVersion($chipsJsRelativePath).'"></script>'
            .'<script src="/plugins/MauticInfobipBundle/'.$smsJsRelativePath.'?v='.$this->assetVersion($smsJsRelativePath).'"></script>'
            .'<link rel="stylesheet" href="/plugins/MauticInfobipBundle/'.$cssRelativePath.'?v='.$this->assetVersion($cssRelativePath).'">'
        );
    }

    /**
     * A filemtime()-based ?v= busts the browser's cache of the plain static files when they change.
     */
    private function assetVersion(string $relativePath): int
    {
        $mtime = @filemtime(dirname(__DIR__).'/'.$relativePath);

        return false !== $mtime ? $mtime : time();
    }
}
