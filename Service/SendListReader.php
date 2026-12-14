<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Service;

use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipNumber;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsSend;
use MauticPlugin\MauticInfobipBundle\Entity\InfobipSmsTemplate;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Feeds Infobip > SMS sends: one row per message of the plugin's send log (Entity/InfobipSmsSend), whoever sent it (the campaign
 * action, the n8n dispatch, any caller of InfobipSmsSender), newest first. The campaign, when there is one, comes from the campaign
 * log the row points to. Every filter runs in SQL.
 *
 * @phpstan-type SendRow array{id: int, date: string, source: string, origin: string, originLabel: string, campaignId: ?int, campaignName: string, contactId: ?int, contactName: string, phone: string, templateId: ?int, templateName: string, numberId: ?int, numberName: string, status: string, error: string, text: string, messageId: string, requestBody: string, responseBody: string, report: array<string, mixed>, history: list<array{status: string, date: string, note: string}>}
 */
class SendListReader
{
    public const STATUS_SENT      = InfobipSmsSend::STATUS_SENT;
    public const STATUS_DELIVERED = InfobipSmsSend::STATUS_DELIVERED;
    public const STATUS_FAILED    = InfobipSmsSend::STATUS_FAILED;
    public const STATUS_PENDING   = InfobipSmsSend::STATUS_PENDING;
    public const STATUS_NOT_SENT  = InfobipSmsSend::STATUS_NOT_SENT;

    public const STATUSES = [self::STATUS_PENDING, self::STATUS_SENT, self::STATUS_DELIVERED, self::STATUS_FAILED, self::STATUS_NOT_SENT];

    private const COLUMNS = 's.*, c.id AS campaign_id, c.name AS campaign_name, ld.firstname, ld.lastname, ld.email';

    /** @var array<int, string>|null campaign id => prefix, read once per request */
    private ?array $prefixes = null;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator
    ) {
    }

    /**
     * @param array{campaign?: int, template?: int, number?: int, contact?: int, source?: string, origin?: string, status?: string, from?: \DateTimeImmutable, to?: \DateTimeImmutable, search?: string} $filters
     *
     * @return array{items: list<SendRow>, total: int}
     */
    public function search(array $filters, int $page, int $limit, ?int $offset = null): array
    {
        $offset = max(0, $offset ?? ($page - 1) * $limit);
        $total  = (int) $this->filtered($filters)->select('COUNT(s.id)')->executeQuery()->fetchOne();
        $rows   = $this->filtered($filters)->select(self::COLUMNS)
            ->orderBy('s.date_added', 'DESC')->addOrderBy('s.id', 'DESC')
            ->setFirstResult($offset)->setMaxResults($limit)
            ->executeQuery()->fetchAllAssociative();

        return ['items' => $this->mapRows($rows), 'total' => $total];
    }

    /**
     * Every send that matches, newest first, read in blocks so a long period does not fill the memory.
     *
     * @param array{campaign?: int, template?: int, number?: int, contact?: int, source?: string, origin?: string, status?: string, from?: \DateTimeImmutable, to?: \DateTimeImmutable, search?: string} $filters
     *
     * @return \Generator<int, SendRow>
     */
    public function export(array $filters, int $block = 500): \Generator
    {
        $maxId = (int) $this->filtered($filters)->select('MAX(s.id)')->executeQuery()->fetchOne();
        $last  = null;

        if (0 === $maxId) {
            return;
        }

        // Keyset on (date_added, id) under a ceiling of the id seen at the start: sends inserted or deleted meanwhile cannot shift a block.
        while (true) {
            $qb = $this->filtered($filters)->select(self::COLUMNS)->andWhere('s.id <= :maxId')->setParameter('maxId', $maxId)
                ->orderBy('s.date_added', 'DESC')->addOrderBy('s.id', 'DESC')->setMaxResults($block);

            if (null !== $last) {
                $qb->andWhere('(s.date_added < :lastDate OR (s.date_added = :lastDate AND s.id < :lastId))')
                    ->setParameter('lastDate', $last['date_added'])->setParameter('lastId', $last['id']);
            }

            $rows = $qb->executeQuery()->fetchAllAssociative();

            yield from $this->mapRows($rows);

            if (count($rows) < $block) {
                return;
            }

            $last = end($rows);
        }
    }

    /**
     * @return SendRow|null
     */
    public function find(int $id): ?array
    {
        $row = $this->baseQuery()->select(self::COLUMNS)->andWhere('s.id = :id')->setParameter('id', $id)->executeQuery()->fetchAssociative();

        return false === $row ? null : $this->mapRows([$row])[0];
    }

    /**
     * A send by the id Infobip gave the message (the REST API accepts it where the plugin's own id is not known).
     *
     * @return SendRow|null
     */
    public function findByMessageId(string $messageId): ?array
    {
        $row = $this->baseQuery()->select(self::COLUMNS)->andWhere('s.message_id = :messageId')->setParameter('messageId', $messageId)
            ->orderBy('s.id', 'DESC')->setMaxResults(1)->executeQuery()->fetchAssociative();

        return false === $row ? null : $this->mapRows([$row])[0];
    }

    /**
     * What the filter bar offers.
     *
     * @return array{campaigns: array<int, string>, templates: array<int, string>, numbers: array<int, string>, sources: array<string, string>, origins: array<string, string>}
     */
    public function filterOptions(): array
    {
        $connection = $this->em->getConnection();
        $campaigns  = [];
        $sources    = [];

        $events = $connection->createQueryBuilder()
            ->select('DISTINCT c.id, c.name')
            ->from(MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME, 's')
            ->innerJoin('s', MAUTIC_TABLE_PREFIX.'campaign_lead_event_log', 'l', 'l.id = s.campaign_log_id')
            ->innerJoin('l', MAUTIC_TABLE_PREFIX.'campaign_events', 'e', 'e.id = l.event_id')
            ->innerJoin('e', MAUTIC_TABLE_PREFIX.'campaigns', 'c', 'c.id = e.campaign_id')
            ->executeQuery()->fetchAllAssociative();

        foreach ($events as $event) {
            $campaigns[(int) $event['id']] = $this->campaignName((int) $event['id'], (string) $event['name']);
        }

        asort($campaigns, SORT_NATURAL | SORT_FLAG_CASE);

        $names = array_unique(array_merge([InfobipSmsSend::SOURCE_INFOBIP], $connection->fetchFirstColumn('SELECT DISTINCT source FROM '.MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME)));

        foreach ($names as $name) {
            $sources[(string) $name] = $this->sourceLabel((string) $name);
        }

        return [
            'campaigns' => $campaigns,
            'templates' => $this->names(InfobipSmsTemplate::TABLE_NAME),
            'numbers'   => $this->names(InfobipNumber::TABLE_NAME),
            'sources'   => $sources,
            'origins'   => array_combine(InfobipSmsSend::ORIGINS, array_map(fn (string $o): string => $this->translator->trans('mautic.infobip.send.origin.'.$o), InfobipSmsSend::ORIGINS)),
        ];
    }

    /**
     * @param array{campaign?: int, template?: int, number?: int, contact?: int, source?: string, origin?: string, status?: string, from?: \DateTimeImmutable, to?: \DateTimeImmutable, search?: string} $filters
     */
    private function filtered(array $filters): QueryBuilder
    {
        $qb = $this->baseQuery();

        if (isset($filters['campaign'])) {
            $qb->andWhere('e.campaign_id = :campaignId')->setParameter('campaignId', $filters['campaign']);
        }

        foreach (['template' => 's.template_id', 'number' => 's.number_id', 'contact' => 's.lead_id'] as $key => $column) {
            if (isset($filters[$key])) {
                $qb->andWhere($column.' = :'.$key)->setParameter($key, $filters[$key]);
            }
        }

        foreach (['source' => 's.source', 'origin' => 's.origin', 'status' => 's.status'] as $key => $column) {
            if (isset($filters[$key])) {
                $qb->andWhere($column.' = :'.$key)->setParameter($key, $filters[$key]);
            }
        }

        if (isset($filters['from'])) {
            $qb->andWhere('s.date_added >= :from')->setParameter('from', $filters['from']->format('Y-m-d H:i:s'));
        }

        if (isset($filters['to'])) {
            $qb->andWhere('s.date_added <= :to')->setParameter('to', $filters['to']->format('Y-m-d H:i:s'));
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ('' !== $search) {
            $like   = '%'.addcslashes($search, '%_\\').'%';
            $digits = preg_replace('/\D+/', '', $search);
            $or     = ['ld.firstname LIKE :q', 'ld.lastname LIKE :q', 'ld.email LIKE :q', "CONCAT_WS(' ', ld.firstname, ld.lastname) LIKE :q", 'ld.phone LIKE :q', 'ld.mobile LIKE :q'];
            $qb->setParameter('q', $like);

            if ('' !== $digits) {
                $or[] = 's.phone LIKE :phone';
                $qb->setParameter('phone', '%'.$digits.'%');
            }

            $qb->andWhere('('.implode(' OR ', $or).')');
        }

        return $qb;
    }

    private function baseQuery(): QueryBuilder
    {
        return $this->em->getConnection()->createQueryBuilder()
            ->from(MAUTIC_TABLE_PREFIX.InfobipSmsSend::TABLE_NAME, 's')
            ->leftJoin('s', MAUTIC_TABLE_PREFIX.'campaign_lead_event_log', 'l', 'l.id = s.campaign_log_id')
            ->leftJoin('l', MAUTIC_TABLE_PREFIX.'campaign_events', 'e', 'e.id = l.event_id')
            ->leftJoin('e', MAUTIC_TABLE_PREFIX.'campaigns', 'c', 'c.id = e.campaign_id')
            ->leftJoin('s', MAUTIC_TABLE_PREFIX.'leads', 'ld', 'ld.id = s.lead_id');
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
            $template = isset($row['template_id']) ? (int) $row['template_id'] : null;
            $number   = isset($row['number_id']) ? (int) $row['number_id'] : null;
            $contact  = trim(((string) $row['firstname']).' '.((string) $row['lastname']));
            $report   = json_decode((string) $row['report'], true);
            $history  = json_decode((string) $row['history'], true);

            $items[] = [
                'id'           => (int) $row['id'],
                'date'         => $this->date($row['date_added']),
                'source'       => $this->sourceLabel((string) $row['source']),
                'origin'       => (string) $row['origin'],
                'originLabel'  => $this->translator->trans('mautic.infobip.send.origin.'.$row['origin']),
                'campaignId'   => isset($row['campaign_id']) ? (int) $row['campaign_id'] : null,
                'campaignName' => isset($row['campaign_id']) ? $this->campaignName((int) $row['campaign_id'], (string) $row['campaign_name']) : '-',
                'contactId'    => isset($row['lead_id']) ? (int) $row['lead_id'] : null,
                'contactName'  => isset($row['lead_id']) ? ('' !== $contact ? $contact : ('' !== trim((string) $row['email']) ? (string) $row['email'] : '#'.$row['lead_id'])) : '-',
                'phone'        => (string) $row['phone'],
                'templateId'   => $template,
                'templateName' => null === $template ? '-' : ($templates[$template] ?? '#'.$template),
                'numberId'     => $number,
                'numberName'   => null === $number ? '-' : ($numbers[$number] ?? '#'.$number),
                'status'       => (string) $row['status'],
                'error'        => $this->errorText((string) $row['status'], (string) $row['error_code'], (string) $row['error']),
                'text'         => (string) $row['text'],
                'messageId'    => (string) $row['message_id'],
                'requestBody'  => $this->prettyJson((string) $row['request_body']),
                'responseBody' => $this->prettyJson((string) $row['response_body']),
                'report'       => is_array($report) ? $report : [],
                'history'      => array_map(fn (array $entry): array => ['status' => (string) $entry['status'], 'date' => $this->date($entry['date'] ?? null), 'note' => (string) ($entry['note'] ?? '')], is_array($history) ? array_values(array_filter($history, 'is_array')) : []),
            ];
        }

        return $items;
    }

    /**
     * A JSON body pretty-printed; anything that is not JSON (or was cut) comes back as it is. Empty when nothing was kept.
     */
    private function prettyJson(string $body): string
    {
        $decoded = '' === $body ? null : json_decode($body, true);

        return is_array($decoded) ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : $body;
    }

    /**
     * 'infobip' (the campaign action) and 'n8n-dispatch' have a name; another caller shows as it called itself.
     */
    private function sourceLabel(string $source): string
    {
        $key  = 'mautic.infobip.send.source.'.$source;
        $text = $this->translator->trans($key);

        return $text !== $key ? $text : $source;
    }

    /**
     * The failure in Portuguese when we know the Infobip error name (Service/InfobipErrorCodes), else the description Infobip gave
     * or what the send recorded. Empty when there is no failure.
     */
    private function errorText(string $status, string $code, string $error): string
    {
        if (self::STATUS_FAILED !== $status) {
            return '';
        }

        $key = '' !== $code ? InfobipErrorCodes::textKey($code) : null;

        return null !== $key ? $this->translator->trans($key) : ('' !== $error ? $error : $code);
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
