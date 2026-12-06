<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use MauticPlugin\MauticInfobipBundle\Service\SendListReader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('area:plugin-settings')]
#[Group('risk:DADOS')]
class SendListReaderStatusTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, ?string, bool, string}>
     */
    public static function cases(): iterable
    {
        yield 'test step never calls Infobip' => [['infobip' => ['status' => 'test', 'sent' => true]], null, false, SendListReader::STATUS_NOT_SENT];
        yield 'paused step' => [['infobip' => ['status' => 'paused']], null, false, SendListReader::STATUS_NOT_SENT];
        yield 'report delivered' => [['infobip' => ['sent' => true], 'infobip_report' => ['state' => 'delivered']], null, false, SendListReader::STATUS_DELIVERED];
        yield 'report undelivered' => [['infobip' => ['sent' => true], 'infobip_report' => ['state' => 'undelivered']], null, false, SendListReader::STATUS_FAILED];
        yield 'report expired' => [['infobip_report' => ['state' => 'expired']], null, false, SendListReader::STATUS_FAILED];
        yield 'report rejected' => [['infobip_report' => ['state' => 'rejected']], null, false, SendListReader::STATUS_FAILED];
        yield 'report pending keeps sent' => [['infobip' => ['sent' => true], 'infobip_report' => ['state' => 'pending']], null, false, SendListReader::STATUS_SENT];
        yield 'accepted by Infobip, no report yet' => [['infobip' => ['sent' => true]], null, false, SendListReader::STATUS_SENT];
        yield 'Infobip refused' => [['infobip' => ['sent' => false, 'error' => 'x']], null, false, SendListReader::STATUS_FAILED];
        yield 'failed before sending' => [[], 'No number', false, SendListReader::STATUS_FAILED];
        yield 'scheduled' => [[], null, true, SendListReader::STATUS_PENDING];
        yield 'nothing recorded' => [[], null, false, SendListReader::STATUS_NOT_SENT];
    }

    /**
     * @param array<string, mixed> $metadata
     */
    #[DataProvider('cases')]
    public function testStatusFollowsWhatTheLogRecorded(array $metadata, ?string $failedReason, bool $scheduled, string $expected): void
    {
        $this->assertSame($expected, SendListReader::statusOf($metadata, $failedReason, $scheduled));
    }

    public function testEveryStatusIsFilterable(): void
    {
        $this->assertSame(
            [SendListReader::STATUS_PENDING, SendListReader::STATUS_SENT, SendListReader::STATUS_DELIVERED, SendListReader::STATUS_FAILED, SendListReader::STATUS_NOT_SENT],
            SendListReader::STATUSES
        );
    }
}
