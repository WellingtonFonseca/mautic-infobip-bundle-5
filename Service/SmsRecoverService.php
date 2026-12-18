<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipEventLogEntry;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Event\SmsStatusChangedEvent;
use MauticPlugin\MauticInfobipBundle\Service\Log\EventLog;
use Psr\Log\LoggerInterface;

/**
 * The redundancy of the report webhook: when Mautic was down while Infobip pushed a delivery report, the report is lost. This asks
 * Infobip for the status of the sends that are still not final (GET /sms/3/logs by message id: read-only, nothing is consumed, so the
 * webhook keeps working; never /sms/1/reports) and applies each answer through SmsReportProcessor, the path of the webhook.
 * Infobip keeps the logs of the last 48 hours, so older sends are not asked about. A key without the logs scope (403) is a warning
 * in the log, never a failed run. Used by the infobip:sms:recover command and by POST /api/infobip/sms-sends/recover.
 * The answer carries counts only: no API key, no message text.
 */
class SmsRecoverService
{
    public const MAX_AGE_HOURS = 48;

    /** Infobip calls allowed in one REST request. */
    public const REST_MAX_CALLS = 10;

    /** Dedicated permission (not admin-only): roles grant it in Settings > Roles > Infobip. */
    public const PERMISSION = 'infobip:sendsrecover:recover';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InfobipClient $client,
        private readonly SmsReportProcessor $processor,
        private readonly LoggerInterface $logger,
        private readonly CorePermissions $security,
        private readonly ?EventLog $eventLog = null,
    ) {
    }

    /** The one check for every entry (REST, MCP). The console command is a trusted entry and does not use it. */
    public function isAllowed(): bool
    {
        return $this->security->isGranted(self::PERMISSION);
    }

    /**
     * @param int|null $maxCalls cap of Infobip calls in this run (REST uses it so a request cannot run for minutes); null = unlimited (CLI).
     *                           When the cap stops the run, truncated is true, remaining counts the sends not asked yet and nextAfterId
     *                           is the cursor to pass as $afterId in the next run (sends asked but still open are not asked again)
     * @param bool $dryRun true: only counts the sends that would be asked about; Infobip is not called, nothing is changed
     * @param int $afterId only sends with id greater than this are considered (cursor from a truncated run); 0 = from the start
     *
     * @return array{dryRun: bool, maxAgeHours: int, candidates: int, numbers: int, asked: int, applied: int, unknown: int, calls: int, skippedNumbers: int, skippedSends: int, errors: int, truncated: bool, remaining: int, nextAfterId: int|null}
     *
     * @throws \InvalidArgumentException when $maxAgeHours is not 1 to 48, or $afterId is negative
     */
    public function recover(int $maxAgeHours = self::MAX_AGE_HOURS, bool $dryRun = false, ?int $maxCalls = null, int $afterId = 0): array
    {
        // Log tab: only the start and the end of a run, never a line per status (Wellington 2026-12-18); a dry run changes nothing and logs nothing.
        $logged = !$dryRun && $maxAgeHours >= 1 && $maxAgeHours <= self::MAX_AGE_HOURS && $afterId >= 0;

        if ($logged) {
            EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_RECOVER, 'recover start', null, null, sprintf('max age %d h%s', $maxAgeHours, null === $maxCalls ? '' : ', max calls '.$maxCalls));
        }

        try {
            $summary = $this->run($maxAgeHours, $dryRun, $maxCalls, $afterId);
        } catch (\Throwable $e) {
            if ($logged) {
                EventLog::note($this->eventLog, InfobipEventLogEntry::SOURCE_RECOVER, 'recover end', null, null, 'run aborted: '.get_debug_type($e), true);
            }

            throw $e;
        }

        if ($logged) {
            EventLog::note(
                $this->eventLog,
                InfobipEventLogEntry::SOURCE_RECOVER,
                'recover end',
                null,
                null,
                sprintf('asked %d, applied %d, unknown %d, calls %d, numbers without logs scope %d, errors %d, truncated %s', $summary['asked'], $summary['applied'], $summary['unknown'], $summary['calls'], $summary['skippedNumbers'], $summary['errors'], $summary['truncated'] ? 'yes' : 'no'),
                $summary['errors'] > 0,
            );
        }

        return $summary;
    }

    /**
     * @return array{dryRun: bool, maxAgeHours: int, candidates: int, numbers: int, asked: int, applied: int, unknown: int, calls: int, skippedNumbers: int, skippedSends: int, errors: int, truncated: bool, remaining: int, nextAfterId: int|null}
     */
    private function run(int $maxAgeHours, bool $dryRun, ?int $maxCalls, int $afterId): array
    {
        if ($maxAgeHours < 1 || $maxAgeHours > self::MAX_AGE_HOURS) {
            throw new \InvalidArgumentException('maxAgeHours must be a whole number from 1 to 48.');
        }

        if ($afterId < 0) {
            throw new \InvalidArgumentException('afterId must be a whole number, 0 or more.');
        }

        $pending = $this->pendingByNumber(new \DateTimeImmutable(sprintf('-%d hours', $maxAgeHours), new \DateTimeZone('UTC')), $afterId);
        $summary = ['dryRun' => $dryRun, 'maxAgeHours' => $maxAgeHours, 'candidates' => 0, 'numbers' => 0, 'asked' => 0, 'applied' => 0, 'unknown' => 0, 'calls' => 0, 'skippedNumbers' => 0, 'skippedSends' => 0, 'errors' => 0, 'truncated' => false, 'remaining' => 0, 'nextAfterId' => null];

        /** @var array<int, InfobipNumber> $numbers */
        $numbers = [];
        $chunks  = [];

        foreach ($pending as $numberId => $sends) {
            $number = $this->em->getRepository(InfobipNumber::class)->find($numberId);

            if (!$number instanceof InfobipNumber || !$number->getIsPublished()) {
                continue;
            }

            $numbers[$numberId] = $number;
            $summary['candidates'] += count($sends);
            ++$summary['numbers'];

            foreach (array_chunk($sends, InfobipClient::LOGS_MAX_IDS, true) as $chunk) {
                $chunks[] = [$numberId, $chunk];
            }
        }

        if ($dryRun) {
            return $summary;
        }

        // Oldest send first, whatever its number: the cursor of a truncated run is then the first send not asked yet.
        usort($chunks, static fn (array $x, array $y): int => min($x[1]) <=> min($y[1]));
        $skipped = [];

        foreach ($chunks as [$numberId, $chunk]) {
            if (isset($skipped[$numberId])) {
                $summary['skippedSends'] += count($chunk);

                continue;
            }

            if (null !== $maxCalls && $summary['calls'] >= $maxCalls) {
                $summary['truncated']   = true;
                $summary['nextAfterId'] = min($chunk) - 1;
                $summary['remaining']   = $summary['candidates'] - $summary['asked'] - $summary['skippedSends'];

                return $summary;
            }

            if (!$this->recoverChunk($numbers[$numberId], $chunk, $summary)) {
                $skipped[$numberId] = true;
            }
        }

        return $summary;
    }

    /**
     * @param array<string, int> $chunk   message id => send id
     * @param array<string, int|bool|null> $summary
     *
     * @return bool false when the key cannot read the logs (403): the other sends of the number are skipped
     */
    private function recoverChunk(InfobipNumber $number, array $chunk, array &$summary): bool
    {
        $numberId = (int) $number->getId();

        $answer = $this->client->fetchLogs($number, array_map('strval', array_keys($chunk)));
        ++$summary['calls'];

        if (!$answer['ok']) {
            if (403 === $answer['status']) {
                ++$summary['skippedNumbers'];
                $summary['skippedSends'] += count($chunk);
                $this->logger->warning('Infobip: the key of the number cannot read message logs (scope sms:logs:read); delivery status recovery skipped.', ['number_id' => $numberId]);

                return false;
            }

            $summary['asked'] += count($chunk);
            ++$summary['errors'];
            $this->logger->warning('Infobip: message logs could not be read.', ['number_id' => $numberId, 'status' => $answer['status']]);

            return true;
        }

        $summary['asked'] += count($chunk);

        $found = [];

        foreach ($answer['results'] as $result) {
            $messageId = (string) ($result['messageId'] ?? '');
            // The logs do not echo callbackData: the send id is what we selected the message by.
            $event = isset($chunk[$messageId]) ? SmsReportMapper::toEvent($numberId, $result, InfobipSmsSend::CALLBACK_PREFIX.$chunk[$messageId]) : null;

            if (null === $event) {
                continue;
            }

            $found[$messageId] = true;

            try {
                $this->processor->process($event, SmsStatusChangedEvent::SOURCE_RECOVER);
                ++$summary['applied'];
            } catch (\Throwable $e) {
                ++$summary['errors'];
                $this->logger->warning('Infobip: a logged status could not be applied.', ['message_id' => $messageId, 'error' => $e->getMessage()]);
            }
        }

        $summary['unknown'] += count($chunk) - count($found);

        return true;
    }

    /**
     * @return array<int, array<string, int>> number id => message id => send id
     */
    private function pendingByNumber(\DateTimeImmutable $since, int $afterId): array
    {
        $pending = [];

        foreach ($this->em->getRepository(InfobipSmsSend::class)->findUnsettledRows($since, $afterId) as $row) {
            $pending[(int) $row['numberId']][(string) $row['messageId']] = (int) $row['id'];
        }

        return $pending;
    }
}
