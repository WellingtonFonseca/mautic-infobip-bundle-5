<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use MauticPlugin\MauticInfobipBundle\EventListener\CampaignSubscriber;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Feeds Infobip > SMS sends: one row per campaign log of the "Send SMS (Infobip)" action, newest first. Nothing is stored for the screen:
 * the send is the log's metadata['infobip'] (SmsSendSubscriber) and the delivery report is metadata['infobip_report'] (SmsReportSubscriber).
 *
 * The period, campaign, template, number and search filters run in SQL; the status is derived from the metadata, so a status filter
 * scans the newest STATUS_SCAN_LIMIT matches in PHP (past that the screen asks to narrow the period).
 *
 * @phpstan-type SendRow array{id: int, date: string, campaignId: int, campaignName: string, contactId: int, contactName: string, phone: string, templateId: ?int, templateName: string, numberId: ?int, numberName: string, status: string, error: string, text: string, metadata: array<string, mixed>, history: list<array{status: string, date: string, note: string}>}
 */
class SendListReader
{
    public const STATUS_SENT      = 'sent';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED    = 'failed';
    public const STATUS_PENDING   = 'pending';
    public const STATUS_NOT_SENT  = 'not_sent';

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_SENT, self::STATUS_DELIVERED, self::STATUS_FAILED, self::STATUS_NOT_SENT];

    public const STATUS_SCAN_LIMIT = 5000;

    private const COLUMNS = 'l.id, l.date_triggered, l.is_scheduled, l.trigger_date, l.metadata, e.properties, c.id AS campaign_id, c.name AS campaign_name, l.lead_id, ld.firstname, ld.lastname, ld.email, fl.reason AS failed_reason';

    /** @var array<int, string>|null campaign id => prefix, read once per request */
    private ?array $prefixes = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator
    ) {
    }

    /**
     * @param array{campaign?: int, template?: int, number?: int, status?: string, from?: \DateTimeImmutable, to?: \DateTimeImmutable, search?: string} $filters
     *
     * @return array{items: list<SendRow>, total: int, capped: bool}
     */
    public function search(array $filters, int $page, int $limit): array
    {
        $offset = max(0, ($page - 1) * $limit);
        $status = $filters['status'] ?? null;

        if (null === $status) {
            $total = (int) $this->filtered($filters)->select('COUNT(l.id)')->executeQuery()->fetchOne();
            $rows  = $this->filtered($filters)->select(self::COLUMNS)
                ->orderBy('l.date_triggered', 'DESC')->addOrderBy('l.id', 'DESC')
                ->setFirstResult($offset)->setMaxResults($limit)
                ->executeQuery()->fetchAllAssociative();

            return ['items' => $this->mapRows($rows), 'total' => $total, 'capped' => false];
        }

        $rows = $this->filtered($filters)->select(self::COLUMNS)
            ->orderBy('l.date_triggered', 'DESC')->addOrderBy('l.id', 'DESC')
            ->setMaxResults(self::STATUS_SCAN_LIMIT + 1)
            ->executeQuery()->fetchAllAssociative();

        $capped = count($rows) > self::STATUS_SCAN_LIMIT;
        $rows   = array_slice($rows, 0, self::STATUS_SCAN_LIMIT);
        $rows   = array_values(array_filter($rows, fn (array $row): bool => $this->statusOfRow($row) === $status));

        return ['items' => $this->mapRows(array_slice($rows, $offset, $limit)), 'total' => count($rows), 'capped' => $capped];
    }

    /**
     * @return SendRow|null
     */
    public function find(int $id): ?array
    {
        $row = $this->baseQuery()->select(self::COLUMNS)->andWhere('l.id = :id')->setParameter('id', $id)->executeQuery()->fetchAssociative();

        return false === $row ? null : $this->mapRows([$row])[0];
    }

    /**
     * What the filter bar offers.
     *
     * @return array{campaigns: array<int, string>, templates: array<int, string>, numbers: array<int, string>}
     */
    public function filterOptions(): array
    {
        $connection = $this->em->getConnection();
        $campaigns  = [];

        $events = $connection->createQueryBuilder()
            ->select('DISTINCT c.id, c.name')
            ->from(MAUTIC_TABLE_PREFIX.'campaign_events', 'e')
            ->innerJoin('e', MAUTIC_TABLE_PREFIX.'campaigns', 'c', 'c.id = e.campaign_id')
            ->where('e.type = :type')->setParameter('type', CampaignSubscriber::EVENT_TYPE)
            ->executeQuery()->fetchAllAssociative();

        foreach ($events as $event) {
            $campaigns[(int) $event['id']] = $this->campaignName((int) $event['id'], (string) $event['name']);
        }

        asort($campaigns, SORT_NATURAL | SORT_FLAG_CASE);

        return [
            'campaigns' => $campaigns,
            'templates' => $this->names(InfobipSmsTemplate::TABLE_NAME),
            'numbers'   => $this->names(InfobipNumber::TABLE_NAME),
        ];
    }

    /**
     * The status of a send, from what its log recorded.
     *
     * @param array<string, mixed> $metadata
     */
    public static function statusOf(array $metadata, ?string $failedReason, bool $scheduled): string
    {
        $send   = is_array($metadata['infobip'] ?? null) ? $metadata['infobip'] : null;
        $report = is_array($metadata['infobip_report'] ?? null) ? $metadata['infobip_report'] : null;

        // 'test' and 'paused' steps record the message and never call Infobip.
        if (null !== $send && in_array($send['status'] ?? null, ['test', 'paused'], true)) {
            return self::STATUS_NOT_SENT;
        }

        if (null !== $report) {
            return match ((string) ($report['state'] ?? '')) {
                'delivered'                          => self::STATUS_DELIVERED,
                'undelivered', 'expired', 'rejected' => self::STATUS_FAILED,
                default                              => self::STATUS_SENT,
            };
        }

        if (null !== $send) {
            return true === ($send['sent'] ?? false) ? self::STATUS_SENT : self::STATUS_FAILED;
        }

        if (null !== $failedReason) {
            return self::STATUS_FAILED;
        }

        return $scheduled ? self::STATUS_PENDING : self::STATUS_NOT_SENT;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function statusOfRow(array $row): string
    {
        return self::statusOf(self::metadataOf($row['metadata']), $row['failed_reason'] ?? null, (bool) $row['is_scheduled']);
    }

    /**
     * @param array{campaign?: int, template?: int, number?: int, from?: \DateTimeImmutable, to?: \DateTimeImmutable, search?: string} $filters
     */
    private function filtered(array $filters): QueryBuilder
    {
        $qb = $this->baseQuery();

        if (isset($filters['campaign'])) {
            $qb->andWhere('e.campaign_id = :campaignId')->setParameter('campaignId', $filters['campaign']);
        }

        // metadata is PHP-serialized (a:1:{s:7:"infobip";a:..:{s:8:"template";i:5;s:6:"number";i:2;...}})
        if (isset($filters['template'])) {
            // A log that failed before the send has no infobip block: the template is the one on the campaign step (see mapRows)
            $qb->andWhere('(l.metadata LIKE :template OR (l.metadata NOT LIKE :anyTemplate AND e.properties REGEXP :stepTemplate))')
                ->setParameter('template', '%s:8:"template";i:'.(int) $filters['template'].';%')
                ->setParameter('anyTemplate', '%s:8:"template";i:%')
                ->setParameter('stepTemplate', 's:11:"smsTemplate";(i:'.(int) $filters['template'].';|s:[0-9]+:"'.(int) $filters['template'].'";)');
        }

        if (isset($filters['number'])) {
            $qb->andWhere('l.metadata LIKE :number')->setParameter('number', '%s:6:"number";i:'.(int) $filters['number'].';%');
        }

        if (isset($filters['from'])) {
            $qb->andWhere('l.date_triggered >= :from')->setParameter('from', $filters['from']->format('Y-m-d H:i:s'));
        }

        if (isset($filters['to'])) {
            $qb->andWhere('l.date_triggered <= :to')->setParameter('to', $filters['to']->format('Y-m-d H:i:s'));
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ('' !== $search) {
            $like   = '%'.addcslashes($search, '%_\\').'%';
            $digits = preg_replace('/\D+/', '', $search);
            $or     = ['ld.firstname LIKE :q', 'ld.lastname LIKE :q', 'ld.email LIKE :q', "CONCAT_WS(' ', ld.firstname, ld.lastname) LIKE :q", 'ld.phone LIKE :q', 'ld.mobile LIKE :q'];
            $qb->setParameter('q', $like);

            if ('' !== $digits) {
                $or[] = 'l.metadata LIKE :phone';
                $qb->setParameter('phone', '%s:2:"to";s:%:"%'.$digits.'%";%');
            }

            $qb->andWhere('('.implode(' OR ', $or).')');
        }

        return $qb;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->em->getConnection()->createQueryBuilder()
            ->from(MAUTIC_TABLE_PREFIX.'campaign_lead_event_log', 'l')
            ->innerJoin('l', MAUTIC_TABLE_PREFIX.'campaign_events', 'e', 'e.id = l.event_id')
            ->innerJoin('e', MAUTIC_TABLE_PREFIX.'campaigns', 'c', 'c.id = e.campaign_id')
            ->innerJoin('l', MAUTIC_TABLE_PREFIX.'leads', 'ld', 'ld.id = l.lead_id')
            ->leftJoin('l', MAUTIC_TABLE_PREFIX.'campaign_lead_event_failed_log', 'fl', 'fl.log_id = l.id')
            ->where('e.type = :type')
            ->setParameter('type', CampaignSubscriber::EVENT_TYPE);
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return list<SendRow>
     */
    private function mapRows(array $rows): array
    {
        $templates = $this->names(InfobipSmsTemplate::TABLE_NAME);
        $numbers   = $this->names(InfobipNumber::TABLE_NAME);
        $items     = [];

        foreach ($rows as $row) {
            $metadata = self::metadataOf($row['metadata']);
            $send     = is_array($metadata['infobip'] ?? null) ? $metadata['infobip'] : [];
            $report   = is_array($metadata['infobip_report'] ?? null) ? $metadata['infobip_report'] : [];
            $status   = $this->statusOfRow($row);
            // A log that failed before the send (template deleted, ...) has no block: the template is still on the campaign step.
            $template = isset($send['template']) ? (int) $send['template'] : $this->templateOfProperties((string) $row['properties']);
            $number   = isset($send['number']) ? (int) $send['number'] : null;
            $contact  = trim(((string) $row['firstname']).' '.((string) $row['lastname']));

            $items[] = [
                'id'           => (int) $row['id'],
                'date'         => $this->date($row['date_triggered']),
                'campaignId'   => (int) $row['campaign_id'],
                'campaignName' => $this->campaignName((int) $row['campaign_id'], (string) $row['campaign_name']),
                'contactId'    => (int) $row['lead_id'],
                'contactName'  => '' !== $contact ? $contact : ('' !== trim((string) $row['email']) ? (string) $row['email'] : '#'.$row['lead_id']),
                'phone'        => (string) ($send['to'] ?? ''),
                'templateId'   => $template,
                'templateName' => null === $template ? '-' : ($templates[$template] ?? '#'.$template),
                'numberId'     => $number,
                'numberName'   => null === $number ? '-' : ($numbers[$number] ?? '#'.$number),
                'status'       => $status,
                'error'        => $this->errorText($status, $send, $report, $row['failed_reason'] ?? null),
                'text'         => (string) ($send['text'] ?? ''),
                'metadata'     => $metadata,
                'history'      => $this->history($row, $send, $report, $status),
            ];
        }

        return $items;
    }

    /**
     * The failure in Portuguese when we know the Infobip error name (Service/InfobipErrorCodes), else the description Infobip gave, else
     * what our own send recorded, else the reason Mautic's failed log holds. Empty when there is no failure.
     *
     * @param array<string, mixed> $send
     * @param array<string, mixed> $report
     */
    private function errorText(string $status, array $send, array $report, ?string $failedReason): string
    {
        if (self::STATUS_FAILED !== $status) {
            return '';
        }

        $name = (string) ($report['error'] ?? '');
        $key  = '' !== $name ? InfobipErrorCodes::textKey($name) : null;

        if (null !== $key) {
            return $this->translator->trans($key);
        }

        foreach ([$report['description'] ?? '', $report['status'] ?? '', $name, $send['error'] ?? '', $failedReason ?? ''] as $text) {
            if ('' !== trim((string) $text)) {
                return (string) $text;
            }
        }

        return '';
    }

    /**
     * The life of the send, oldest first: what the log recorded at the step, then the delivery report (Infobip only reports the last state).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $send
     * @param array<string, mixed> $report
     *
     * @return list<array{status: string, date: string, note: string}>
     */
    private function history(array $row, array $send, array $report, string $status): array
    {
        if (self::STATUS_PENDING === $status) {
            return [['status' => self::STATUS_PENDING, 'date' => $this->date($row['trigger_date']), 'note' => '']];
        }

        $history = [];
        $first = self::STATUS_NOT_SENT === $status ? self::STATUS_NOT_SENT : (true === ($send['sent'] ?? false) ? self::STATUS_SENT : self::STATUS_FAILED);
        if ([] !== $send || self::STATUS_FAILED === $status) {
            $history[] = ['status' => $first, 'date' => $this->date($row['date_triggered']), 'note' => (string) ($send['messageId'] ?? '')];
        }

        if ([] !== $report) {
            $history[] = ['status' => $status, 'date' => $this->date($report['doneAt'] ?? null), 'note' => (string) ($report['status'] ?? '')];
        }

        return $history;
    }

    private function date(mixed $utc): string
    {
        if (!is_string($utc) || '' === trim($utc)) {
            return '';
        }

        try {
            $helper = new DateTimeHelper(str_contains($utc, 'T') ? (new \DateTimeImmutable($utc))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s') : $utc, 'Y-m-d H:i:s', 'UTC');
        } catch (\Throwable) {
            return $utc;
        }

        // dd/mm/yyyy hh:mm in Portuguese, like the dates of the other Mautic screens in this system; ISO elsewhere.
        return $helper->toLocalString(str_starts_with($this->translator->getLocale(), 'pt') ? 'd/m/Y H:i' : 'Y-m-d H:i');
    }

    private function templateOfProperties(string $properties): ?int
    {
        $data = @unserialize($properties, ['allowed_classes' => false]);
        $id   = is_array($data) ? (int) ($data['smsTemplate'] ?? 0) : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function metadataOf(mixed $raw): array
    {
        $data = is_string($raw) && '' !== $raw ? @unserialize($raw, ['allowed_classes' => false]) : (is_array($raw) ? $raw : null);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<int, string> id => name
     */
    private function names(string $table): array
    {
        $names = [];
        foreach ($this->em->getConnection()->fetchAllAssociative('SELECT id, name FROM '.MAUTIC_TABLE_PREFIX.$table.' ORDER BY name') as $row) {
            $names[(int) $row['id']] = (string) $row['name'];
        }

        return $names;
    }

    /**
     * "PREFIX - Name" as the rest of the admin shows it (the prefix of MauticPatchesBundle, table campaign_prefix); the name when none.
     */
    private function campaignName(int $id, string $name): string
    {
        if (null === $this->prefixes) {
            $this->prefixes = [];
            $connection     = $this->em->getConnection();
            $table          = MAUTIC_TABLE_PREFIX.'campaign_prefix';

            if ($connection->createSchemaManager()->tablesExist([$table])) {
                foreach ($connection->fetchAllAssociative('SELECT campaign_id, prefix FROM '.$table) as $row) {
                    $this->prefixes[(int) $row['campaign_id']] = trim((string) $row['prefix']);
                }
            }
        }

        $prefix = $this->prefixes[$id] ?? '';

        return '' === $prefix ? $name : $prefix.' - '.$name;
    }
}
