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

        // getFormNotes() reads the locale to pick the Log tab's date format.
        $translator = new class() implements \Symfony\Contracts\Translation\TranslatorInterface, \Symfony\Contracts\Translation\LocaleAwareInterface {
            public function trans(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
            {
                return $id;
            }

            public function getLocale(): string
            {
                return 'pt_BR';
            }

            public function setLocale(string $locale): void
            {
            }
        };
        (new \ReflectionProperty(AbstractIntegration::class, 'translator'))->setValue($integration, $translator);

        return $integration;
    }

    public function testNameDisplayNameAndAuthFollowCoreConventions(): void
    {
        $integration = $this->integration();

        $this->assertSame('MauticInfobip', $integration->getName());
        $this->assertSame('Infobip', $integration->getDisplayName());
        $this->assertSame('none', $integration->getAuthenticationType());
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

    public function testCustomNoteCarriesAboutBlockParameters(): void
    {
        $notes = $this->integration()->getFormNotes('custom');

        $this->assertTrue($notes['custom']);
        $this->assertSame('@MauticInfobip/Integration/_notes.html.twig', $notes['template']);
        $config = require __DIR__.'/../../../Config/config.php';
        $this->assertSame($config['version'], $notes['parameters']['version'], 'the About version must come from Config/config.php');
        $this->assertSame(MauticInfobipIntegration::ICON, $notes['parameters']['icon']);
        $this->assertSame(MauticInfobipIntegration::DOCS_URL, $notes['parameters']['docsUrl']);
        $this->assertArrayHasKey('days', $notes['parameters'], 'the change log must keep working');
    }
}
