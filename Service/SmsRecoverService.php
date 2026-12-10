<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Event\SmsStatusChangedEvent;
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
    ) {
    }

    /** The one check for every entry (REST, MCP). The console command is a trusted entry and does not use it. */
    public function isAllowed(): bool
    {
        return $this->security->isGranted(self::PERMISSION);
    }

    /**
     * @param int|null $maxCalls cap of Infobip calls in this run (REST uses it so a request cannot run for minutes); null = unlimited (CLI).
     *                           When the cap stops the run, truncated is true and remaining counts the sends not asked yet: run again
     * @param bool $dryRun true: only counts the sends that would be asked about; Infobip is not called, nothing is changed
     *
     * @return array{dryRun: bool, maxAgeHours: int, candidates: int, numbers: int, asked: int, applied: int, unknown: int, calls: int, skippedNumbers: int, errors: int, truncated: bool, remaining: int}
     *
     * @throws \InvalidArgumentException when $maxAgeHours is not 1 to 48
     */
    public function recover(int $maxAgeHours = self::MAX_AGE_HOURS, bool $dryRun = false, ?int $maxCalls = null): array
    {
        if ($maxAgeHours < 1 || $maxAgeHours > self::MAX_AGE_HOURS) {
            throw new \InvalidArgumentException('maxAgeHours must be a whole number from 1 to 48.');
        }

        $pending = $this->pendingByNumber(new \DateTimeImmutable(sprintf('-%d hours', $maxAgeHours), new \DateTimeZone('UTC')));
        $summary = ['dryRun' => $dryRun, 'maxAgeHours' => $maxAgeHours, 'candidates' => 0, 'numbers' => 0, 'asked' => 0, 'applied' => 0, 'unknown' => 0, 'calls' => 0, 'skippedNumbers' => 0, 'errors' => 0, 'truncated' => false, 'remaining' => 0];

        foreach ($pending as $numberId => $sends) {
            $number = $this->em->getRepository(InfobipNumber::class)->find($numberId);

            if (!$number instanceof InfobipNumber || !$number->getIsPublished()) {
                continue;
            }

            $summary['candidates'] += count($sends);
            ++$summary['numbers'];

            if (!$dryRun) {
                $this->recoverNumber($number, $sends, $summary, $maxCalls);
            }
        }

        if ($summary['truncated']) {
            $summary['remaining'] = $summary['candidates'] - $summary['asked'];
        }

        return $summary;
    }

    /**
     * @param array<string, int> $sends   message id => send id
     * @param array<string, int|bool> $summary
     */
    private function recoverNumber(InfobipNumber $number, array $sends, array &$summary, ?int $maxCalls): void
    {
        $numberId = (int) $number->getId();

        foreach (array_chunk($sends, InfobipClient::LOGS_MAX_IDS, true) as $chunk) {
            if (null !== $maxCalls && $summary['calls'] >= $maxCalls) {
                $summary['truncated'] = true;

                return;
            }

            $answer = $this->client->fetchLogs($number, array_map('strval', array_keys($chunk)));
            ++$summary['calls'];
            $summary['asked'] += count($chunk);

            if (!$answer['ok']) {
                if (403 === $answer['status']) {
                    ++$summary['skippedNumbers'];
                    $this->logger->warning('Infobip: the key of the number cannot read message logs (scope sms:logs:read); delivery status recovery skipped.', ['number_id' => $numberId]);
                } else {
                    ++$summary['errors'];
                    $this->logger->warning('Infobip: message logs could not be read.', ['number_id' => $numberId, 'status' => $answer['status']]);

                    continue;
                }

                return;
            }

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
        }
    }

    /**
     * @return array<int, array<string, int>> number id => message id => send id
     */
    private function pendingByNumber(\DateTimeImmutable $since): array
    {
        $pending = [];

        foreach ($this->em->getRepository(InfobipSmsSend::class)->findUnsettledRows($since) as $row) {
            $pending[(int) $row['numberId']][(string) $row['messageId']] = (int) $row['id'];
        }

        return $pending;
    }
}
