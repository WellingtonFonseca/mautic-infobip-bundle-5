<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Command;

use Doctrine\ORM\EntityManagerInterface;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Event\SmsStatusChangedEvent;
use MauticPlugin\MauticInfobipBundle\Service\InfobipClient;
use MauticPlugin\MauticInfobipBundle\Service\SmsReportMapper;
use MauticPlugin\MauticInfobipBundle\Service\SmsReportProcessor;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The redundancy of the report webhook: when Mautic was down while Infobip pushed a delivery report, the report is lost. This asks
 * Infobip for the status of the sends that are still not final (GET /sms/3/logs by message id: read-only, nothing is consumed, so the
 * webhook keeps working; never /sms/1/reports) and applies each answer through SmsReportProcessor, the path of the webhook.
 * Infobip keeps the logs of the last 48 hours, so older sends are not asked about. A key without the logs scope (403) is a warning
 * in the log, never a failed run.
 *
 * Cron (hourly): 0 * * * * php /var/www/html/bin/console infobip:sms:recover
 */
#[AsCommand(name: self::NAME, description: 'Recovers the delivery status of Infobip SMS whose report did not arrive (reads the last 48h of Infobip logs).')]
class RecoverCommand extends Command
{
    public const NAME = 'infobip:sms:recover';

    public const MAX_AGE_HOURS = 48;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly InfobipClient $client,
        private readonly SmsReportProcessor $processor,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('max-age-hours', null, InputOption::VALUE_REQUIRED, 'Only SMS sent in the last N hours are asked about (1 to 48: Infobip keeps 48h of logs).', (string) self::MAX_AGE_HOURS);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hours = filter_var($input->getOption('max-age-hours'), FILTER_VALIDATE_INT);

        if (false === $hours || $hours < 1 || $hours > self::MAX_AGE_HOURS) {
            $output->writeln('<error>--max-age-hours must be a whole number from 1 to 48.</error>');

            return Command::INVALID;
        }

        $summary = ['asked' => 0, 'applied' => 0, 'unknown' => 0, 'calls' => 0, 'skipped_numbers' => 0, 'errors' => 0];

        foreach ($this->pendingByNumber(new \DateTimeImmutable(sprintf('-%d hours', $hours), new \DateTimeZone('UTC'))) as $numberId => $sends) {
            $number = $this->em->getRepository(InfobipNumber::class)->find($numberId);

            if ($number instanceof InfobipNumber && $number->getIsPublished()) {
                $this->recoverNumber($number, $sends, $summary);
            }
        }

        $output->writeln(sprintf('infobip: asked %d, applied %d, unknown %d, %d calls, %d numbers without logs scope, %d errors', $summary['asked'], $summary['applied'], $summary['unknown'], $summary['calls'], $summary['skipped_numbers'], $summary['errors']));

        return 0 === $summary['errors'] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param array<string, int> $sends   message id => send id
     * @param array<string, int> $summary
     */
    private function recoverNumber(InfobipNumber $number, array $sends, array &$summary): void
    {
        $numberId = (int) $number->getId();

        foreach (array_chunk($sends, InfobipClient::LOGS_MAX_IDS, true) as $chunk) {
            $answer = $this->client->fetchLogs($number, array_map('strval', array_keys($chunk)));
            ++$summary['calls'];
            $summary['asked'] += count($chunk);

            if (!$answer['ok']) {
                if (403 === $answer['status']) {
                    ++$summary['skipped_numbers'];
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

        foreach ($this->em->getRepository(InfobipSmsSend::class)->findUnsettled($since) as $send) {
            if (null !== $send->getNumberId() && null !== $send->getMessageId()) {
                $pending[$send->getNumberId()][$send->getMessageId()] = (int) $send->getId();
            }
        }

        return $pending;
    }
}
