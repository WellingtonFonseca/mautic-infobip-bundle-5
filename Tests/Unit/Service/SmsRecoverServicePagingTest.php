<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Tests\Unit\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSendRepository;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\SmsRecoverService;
use MauticPlugin\MauticInfobipBundle\Service\SmsReportProcessor;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('area:plugin-settings')]
#[Group('risk:FLUXO')]
class SmsRecoverServicePagingTest extends TestCase
{
    /** @var array<int, array{id: int, numberId: int, messageId: string}> */
    private array $open = [];
    /** @var list<int> send ids applied, in order */
    private array $applied = [];

    private function service(): SmsRecoverService
    {
        // numbers 1 and 2 are readable, number 3 answers 403 (key without the logs scope); sends interleaved 1,2,3,1,2,3...
        foreach (range(1, 9) as $id) {
            $this->open[$id] = ['id' => $id, 'numberId' => (($id - 1) % 3) + 1, 'messageId' => 'sms-recover-paging · m'.$id];
        }

        $numbers = [];
        foreach ([1, 2, 3] as $nid) {
            $n = (new InfobipNumber())->setName('sms-recover-paging · number '.$nid);
            $n->setIsPublished(true);
            (new \ReflectionProperty($n, 'id'))->setValue($n, $nid);
            $numbers[$nid] = $n;
        }

        $sends = $this->createMock(InfobipSmsSendRepository::class);
        $sends->method('findUnsettledRows')->willReturnCallback(
            fn (\DateTimeImmutable $since, int $after = 0): array => array_values(array_filter($this->open, static fn (array $r): bool => $r['id'] > $after))
        );
        $nums = $this->createMock(EntityRepository::class);
        $nums->method('find')->willReturnCallback(static fn ($id) => $numbers[(int) $id] ?? null);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(static fn (string $c) => InfobipSmsSend::class === $c ? $sends : $nums);

        $client = $this->createMock(InfobipClient::class);
        $client->method('fetchLogs')->willReturnCallback(static function (InfobipNumber $n, array $ids): array {
            if (3 === $n->getId()) {
                return ['ok' => false, 'status' => 403, 'results' => []];
            }

            return ['ok' => true, 'status' => 200, 'results' => array_map(static fn (string $m): array => ['messageId' => $m, 'status' => ['groupName' => 'DELIVERED', 'name' => 'DELIVERED_TO_HANDSET']], $ids)];
        });

        $processor = $this->createMock(SmsReportProcessor::class);
        $processor->method('process')->willReturnCallback(function ($event): void {
            $id = (int) substr((string) strrchr($event->getMessageId(), 'm'), 1);
            $this->applied[] = $id;
            unset($this->open[$id]); // settled: no longer a candidate
        });

        $security = $this->createMock(CorePermissions::class);

        return new SmsRecoverService($em, $client, $processor, new NullLogger(), $security);
    }

    public function testWalkingTheCursorSettlesEverySendOnceAndTheLoopEnds(): void
    {
        $service = $this->service();
        $after   = 0;
        $pages   = 0;
        $cursors = [];

        do {
            $r = $service->recover(48, false, 1, $after);
            ++$pages;
            $this->assertLessThan(20, $pages, 'the cursor loop must end');

            if (!$r['truncated']) {
                $this->assertNull($r['nextAfterId']);
                break;
            }

            $this->assertNotNull($r['nextAfterId']);
            $this->assertGreaterThan($after, $r['nextAfterId'], 'the cursor must advance');
            $cursors[] = $after = $r['nextAfterId'];
        } while (true);

        sort($this->applied);
        $this->assertSame([1, 2, 4, 5, 7, 8], $this->applied, 'sends of numbers 1 and 2, each applied exactly once, none of the 403 number');
        $this->assertSame(array_unique($cursors), $cursors);
        $this->assertGreaterThan(1, $pages);
    }

    public function testPageReportsSkippedSendsOfThe403NumberOutsideRemaining(): void
    {
        $r = $this->service()->recover(48, false, 10, 0);

        $this->assertFalse($r['truncated']);
        $this->assertSame(1, $r['skippedNumbers']);
        $this->assertSame(3, $r['skippedSends']);
        $this->assertSame(6, $r['applied']);
    }

    public function testNegativeCursorIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->service()->recover(48, false, 1, -1);
    }
}
