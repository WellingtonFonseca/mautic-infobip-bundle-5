<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Integration;

use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Integration\AbstractIntegration;
use MauticPlugin\MauticInfobipBundle\Integration\MauticInfobipIntegration;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class MauticInfobipIntegrationTest extends TestCase
{
    private function integration(): MauticInfobipIntegration
    {
        // The core constructor needs 16 services; none matters to the rules under test.
        $integration = (new \ReflectionClass(MauticInfobipIntegration::class))->newInstanceWithoutConstructor();

        // setIntegrationSettings() decrypts the keys, which dispatches an event: hand the event back untouched.
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnArgument(0);
        $property = new \ReflectionProperty(AbstractIntegration::class, 'dispatcher');
        $property->setValue($integration, $dispatcher);

        return $integration;
    }

    public function testNameAndTileIconFollowCoreConventions(): void
    {
        $integration = $this->integration();

        $this->assertSame('MauticInfobip', $integration->getName());
        $this->assertSame('Infobip', $integration->getDisplayName());
        $this->assertSame('none', $integration->getAuthenticationType());
        // Core looks for the tile icon at <integration name in lower case>.png inside the plugin.
        $this->assertSame(
            'plugins/MauticInfobipBundle/Assets/img/'.strtolower(MauticInfobipIntegration::NAME).'.png',
            MauticInfobipIntegration::ICON
        );
        $this->assertFileExists(__DIR__.'/../../../Assets/img/'.strtolower(MauticInfobipIntegration::NAME).'.png');
    }

    public function testNewIntegrationIsBornPublished(): void
    {
        $settings = new Integration();
        $settings->setIsPublished(false);

        $this->integration()->setIntegrationSettings($settings);

        $this->assertTrue($settings->getIsPublished());
    }

    public function testExistingIntegrationKeepsItsPublishedState(): void
    {
        $settings = new class() extends Integration {
            public function getId(): ?int
            {
                return 7;
            }
        };
        $settings->setIsPublished(false);

        $this->integration()->setIntegrationSettings($settings);

        $this->assertFalse($settings->getIsPublished(), 'an admin who unpublished the plugin must not be overridden');
    }

    public function testExtendsCoreIntegration(): void
    {
        $this->assertInstanceOf(AbstractIntegration::class, $this->integration());
    }

    public function testCustomNoteCarriesTheChangelogDays(): void
    {
        $note = $this->integration()->getFormNotes('custom');

        $this->assertTrue($note['custom']);
        $this->assertSame('@MauticInfobip/Integration/_notes.html.twig', $note['template']);
        $this->assertSame(\MauticPlugin\MauticInfobipBundle\Service\Changelog::days(), $note['parameters']['days']);
    }

    public function testOtherSectionsKeepCoreNotes(): void
    {
        $note = $this->integration()->getFormNotes('authorization');

        $this->assertArrayNotHasKey('custom', (array) $note);
    }
}
