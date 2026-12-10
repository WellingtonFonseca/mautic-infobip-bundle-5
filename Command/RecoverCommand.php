<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Command;

use MauticPlugin\MauticInfobipBundle\Service\SmsRecoverService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The redundancy of the report webhook (logic in Service/SmsRecoverService): asks Infobip for the status of the sends that are still
 * not final and applies each answer through the path of the webhook.
 *
 * Cron (hourly): 0 * * * * php /var/www/html/bin/console infobip:sms:recover
 */
#[AsCommand(name: self::NAME, description: 'Recovers the delivery status of Infobip SMS whose report did not arrive (reads the last 48h of Infobip logs).')]
class RecoverCommand extends Command
{
    public const NAME = 'infobip:sms:recover';

    public const MAX_AGE_HOURS = SmsRecoverService::MAX_AGE_HOURS;

    public function __construct(private readonly SmsRecoverService $recover)
    {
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

        $summary = $this->recover->recover($hours);

        $output->writeln(sprintf('infobip: asked %d, applied %d, unknown %d, %d calls, %d numbers without logs scope, %d errors', $summary['asked'], $summary['applied'], $summary['unknown'], $summary['calls'], $summary['skipped_numbers'], $summary['errors']));

        return 0 === $summary['errors'] ? Command::SUCCESS : Command::FAILURE;
    }
}
