<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use Doctrine\DBAL\Connection;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Model\DoNotContact;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Service\InboundOptOut;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class InboundOptOutTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('MAUTIC_TABLE_PREFIX')) {
            define('MAUTIC_TABLE_PREFIX', '');
        }
    }

    public function testBlankKeywordListFallsBackToTheDefaultWords(): void
    {
        $o = new InboundOptOut($this->createMock(Connection::class), $this->createMock(DoNotContact::class));

        $this->assertSame('SAIR', $o->matchWord($this->number(''), 'sair'));
        $this->assertNull($o->matchWord($this->number(''), 'bom dia'));
    }

    private function number(string $words): InfobipNumber
    {
        return (new InfobipNumber())->setOptOutKeywords($words);
    }

    public function testReplyMatchesIgnoringCaseAccentsAndSpaces(): void
    {
        $o = new InboundOptOut($this->createMock(Connection::class), $this->createMock(DoNotContact::class));
        $n = $this->number("SAIR, parar\nNão quero");

        $this->assertSame('SAIR', $o->matchWord($n, '  sáir '));
        $this->assertSame('PARAR', $o->matchWord($n, 'Parar'));
        $this->assertSame('NAO QUERO', $o->matchWord($n, "nao   quero"));
    }

    public function testSentenceContainingTheWordIsNotAnOptOut(): void
    {
        $o = new InboundOptOut($this->createMock(Connection::class), $this->createMock(DoNotContact::class));

        $this->assertNull($o->matchWord($this->number('SAIR'), 'quero sair do curso'));
        $this->assertNull($o->matchWord($this->number('SAIR'), ''));
    }

    public function testOptOutWordMarksEveryContactWithThatMobileAsSmsUnsubscribed(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())->method('fetchFirstColumn')
            ->with($this->anything(), [['5511987654321', '11987654321']])
            ->willReturn(['7', '9']);
        $dnc = $this->createMock(DoNotContact::class);
        $calls = [];
        $dnc->method('addDncForContact')->willReturnCallback(function (...$a) use (&$calls) {
            $calls[] = $a;

            return true;
        });

        $marked = (new InboundOptOut($conn, $dnc))->handle($this->number('SAIR'), ['from' => '5511987654321', 'text' => 'sair']);

        $this->assertSame(2, $marked);
        $this->assertSame([7, 'sms', DNC::UNSUBSCRIBED, 'SMS reply: SAIR'], array_slice($calls[0], 0, 4));
        $this->assertSame(9, $calls[1][0]);
    }

    public function testOrdinaryReplyDoesNotTouchTheDatabaseOrDnc(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->never())->method('fetchFirstColumn');
        $dnc = $this->createMock(DoNotContact::class);
        $dnc->expects($this->never())->method('addDncForContact');

        $this->assertSame(0, (new InboundOptOut($conn, $dnc))->handle($this->number('SAIR'), ['from' => '5511987654321', 'text' => 'obrigado']));
    }

    public function testTooShortSenderNeverMatchesContacts(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->never())->method('fetchFirstColumn');
        $dnc = $this->createMock(DoNotContact::class);
        $dnc->expects($this->never())->method('addDncForContact');

        $this->assertSame(0, (new InboundOptOut($conn, $dnc))->handle($this->number('SAIR'), ['from' => '123', 'text' => 'SAIR']));
    }

    public function testContactAlreadyBlockedIsNotCounted(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('fetchFirstColumn')->willReturn(['7']);
        $dnc = $this->createMock(DoNotContact::class);
        $dnc->method('addDncForContact')->willReturn(false);

        $this->assertSame(0, (new InboundOptOut($conn, $dnc))->handle($this->number('SAIR'), ['from' => '5511987654321', 'text' => 'SAIR']));
    }
}
