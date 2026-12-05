<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\EventListener;

use Mautic\CoreBundle\CoreEvents;
use Mautic\CoreBundle\Event\CustomContentEvent;
use MauticPlugin\MauticInfobipBundle\EventListener\AssetInjectionSubscriber;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class AssetInjectionSubscriberTest extends TestCase
{
    public function testSubscribesToCustomContentInjection(): void
    {
        $this->assertArrayHasKey(CoreEvents::VIEW_INJECT_CUSTOM_CONTENT, AssetInjectionSubscriber::getSubscribedEvents());
    }

    public function testOtherContextsGetNothing(): void
    {
        $event = new CustomContentEvent('view', 'page.header.right');
        (new AssetInjectionSubscriber())->injectViewCustomContent($event);

        $this->assertSame([], $event->getContent());
    }
}
