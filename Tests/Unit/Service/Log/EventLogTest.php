<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service\Log;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Controller\EventLogController;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntryRepository;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class EventLogTest extends TestCase
{
    public function testMaskHidesSecretsPhonesEmailsUrlsAndTextInAnInfobipAnswer(): void
    {
        // Arrange
        $body = '{"to":"5511987654321","text":"quero sair","token":"abc123","messages":[{"status":{"name":"PENDING_ACCEPTED"},"messageId":"m-1"}],"notifyUrl":"https://x.test/cb?t=1","contact":"a@b.com"}';

        // Act
        $masked = EventLog::mask($body);

        // Assert
        foreach (['5511987654321', 'quero sair', 'abc123', 'https://x.test', 'a@b.com'] as $secret) {
            $this->assertStringNotContainsString($secret, $masked);
        }
        $this->assertStringContainsString('PENDING_ACCEPTED', $masked);
        $this->assertStringContainsString('m-1', $masked);
    }

    public function testMaskHidesPhoneEmailAndUrlInsideAFreeTextReply(): void
    {
        // Arrange
        $note = 'reply: ligue +55 11 98765-4321 ou (11) 98765-4321, escreva a x@y.com ou veja http://sp.am/z';

        // Act
        $masked = EventLog::mask($note);

        // Assert
        $this->assertStringNotContainsString('98765', $masked);
        $this->assertStringNotContainsString('x@y.com', $masked);
        $this->assertStringNotContainsString('sp.am', $masked);
        $this->assertStringContainsString('reply:', $masked);
    }

    public function testWrongTokenWritesOneErrorLineWithTheNumberIdAndNoTokenThenThrottles(): void
    {
        // Arrange
        $calls = [];
        $log   = $this->logWithRepo(function (...$args) use (&$calls): void {
            $calls[] = $args;
        }, 'EventLogTest-throttle-'.getmypid());
        @unlink(sys_get_temp_dir().'/never');

        // Act
        EventLog::noteRejected($log, 'inbound', 'rejected', 7, true);
        EventLog::noteRejected($log, 'inbound', 'rejected', 7, true);

        // Assert
        $this->assertCount(1, $calls, 'second call inside a minute is throttled');
        $this->assertSame(InfobipEventLogEntry::LEVEL_ERROR, $calls[0][3]);
        $this->assertSame('wrong token (number #7)', $calls[0][7]);
    }

    public function testWrongTokenForAnUnknownNumberWritesNothing(): void
    {
        // Arrange
        $calls = [];
        $log   = $this->logWithRepo(function (...$args) use (&$calls): void {
            $calls[] = $args;
        }, 'EventLogTest-unknown-'.getmypid());

        // Act
        EventLog::noteRejected($log, 'inbound', 'rejected', 99999, false);

        // Assert
        $this->assertSame([], $calls);
    }

    public function testAFailureWritingTheLogNeverBreaksTheCaller(): void
    {
        // Arrange
        $repo = $this->createMock(InfobipEventLogEntryRepository::class);
        $repo->method('record')->willThrowException(new \RuntimeException('db down'));
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');
        $log = new EventLog($em, $logger);

        // Act
        $log->info('send', 'accepted', 1, 2, 'm', 'ok');

        // Assert: reaching here without exception, logger told once (expects above)
        $this->addToAssertionCount(1);
    }

    public function testNoteWithoutALogDoesNothing(): void
    {
        // Act
        EventLog::note(null, 'send', 'x');
        EventLog::noteRejected(null, 'inbound', 'x', 1, true);

        // Assert
        $this->addToAssertionCount(1);
    }

    public function testDownloadNeedsThePluginsManagePermission(): void
    {
        // Assert
        $this->assertSame('plugin:plugins:manage', EventLogController::PERMISSION);
    }

    public function testSpreadsheetFormulaCellsAreQuoted(): void
    {
        // Act + Assert
        $this->assertSame("'=SUM(A1)", EventLogController::safeCell('=SUM(A1)'));
        $this->assertSame('plain', EventLogController::safeCell('plain'));
    }

    private function logWithRepo(callable $record, string $cacheTag): EventLog
    {
        $dir = sys_get_temp_dir().'/'.$cacheTag;
        @mkdir($dir);
        array_map('unlink', glob($dir.'/*') ?: []);
        $repo = $this->createMock(InfobipEventLogEntryRepository::class);
        $repo->method('record')->willReturnCallback($record);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repo);

        return new EventLog($em, $this->createMock(LoggerInterface::class), $dir);
    }
}
