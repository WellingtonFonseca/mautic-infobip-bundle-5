<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInfobipBundle\Entity;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Plain-SQL access to the step log (infobip_event_log). Same shape as the n8n Dispatch plugin's log, copied on purpose: plugins are independent.
 *
 * @extends ServiceEntityRepository<InfobipEventLogEntry>
 */
class InfobipEventLogEntryRepository extends ServiceEntityRepository
{
    public const KEEP_DAYS = 30;

    /** Rows a downloaded file may hold: the filter narrows it, the cap keeps a file sendable. */
    public const MAX_ROWS = 50000;

    /** Rows of the Excel file: the whole sheet is built in memory, so it holds far fewer than the CSV. */
    public const XLSX_MAX_ROWS = 5000;

    private const CHUNK = 1000;

    /** The old rows are dropped at most once per this many seconds (a send writes many rows). */
    private const PRUNE_EVERY_SECONDS = 600;

    private const COLUMNS = 'id, created_at, source, step, level, contact_id, send_id, message_id, message, response';

    /** Rows dropped per DELETE: a big backlog never holds a long lock. */
    private const PRUNE_BATCH = 1000;

    /** Key of the persisted last-prune time (Mautic cache dir, shared by every request and the drain command). */
    private const PRUNE_FILE = 'infobip_event_log_prune';

    private ?bool $exists = null;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, InfobipEventLogEntry::class);
    }

    private function table(): string
    {
        return $this->getEntityManager()->getClassMetadata(InfobipEventLogEntry::class)->getTableName();
    }

    /** The table comes from the entity metadata (fresh install) or MauticInfobipBundle::onPluginUpdate (upgrade): reads survive until it exists. */
    private function tableExists(): bool
    {
        if (true !== $this->exists) {
            $this->exists = $this->getEntityManager()->getConnection()->createSchemaManager()->tablesExist([$this->table()]);
        }

        return $this->exists;
    }

    /** Last prune time of this process: the fallback when the throttle file cannot be written (never DELETE on every record()). */
    private static int $lastPruneInProcess = 0;

    /** Most DELETE batches of one prune: a huge backlog drains over a few runs, never one endless request. */
    private const PRUNE_MAX_BATCHES = 20;

    /** True at most once per PRUNE_EVERY_SECONDS across processes: the last time is kept in a file in the Mautic cache dir (shared by web and CLI; a per-process static is 0 on every web request). */
    private function pruneDue(int $now, ?string $cacheDir): bool
    {
        $dir  = null !== $cacheDir && '' !== $cacheDir ? $cacheDir : sys_get_temp_dir();
        $file = $dir.'/'.self::PRUNE_FILE.'_'.md5($this->table().__DIR__);
        $last = max(self::$lastPruneInProcess, is_file($file) ? (int) @file_get_contents($file) : 0);

        if ($now - $last < self::PRUNE_EVERY_SECONDS) {
            return false;
        }

        // due only if the time was stored; otherwise the per-process value below still throttles
        self::$lastPruneInProcess = $now;
        @file_put_contents($file, (string) $now, LOCK_EX);

        return true;
    }

    public function record(\DateTimeImmutable $now, string $source, string $step, string $level, ?int $contactId, ?int $sendId, ?string $messageId, ?string $message, ?string $response = null, ?string $cacheDir = null): void
    {
        if (!$this->tableExists()) {
            return;
        }

        $connection = $this->getEntityManager()->getConnection();
        $table      = $this->table();
        $utcNow     = $now->setTimezone(new \DateTimeZone('UTC'));

        if ($this->pruneDue($utcNow->getTimestamp(), $cacheDir)) {
            $oldest = $utcNow->modify('-'.self::KEEP_DAYS.' days')->format('Y-m-d H:i:s');
            // LIMITed batches, repeated while a batch is full (capped): never one unbounded DELETE, and a backlog still drains
            for ($i = 0; $i < self::PRUNE_MAX_BATCHES; ++$i) {
                $deleted = (int) $connection->executeStatement("DELETE FROM `{$table}` WHERE created_at < :oldest LIMIT ".self::PRUNE_BATCH, ['oldest' => $oldest]);

                if ($deleted < self::PRUNE_BATCH) {
                    break;
                }
            }
        }

        $connection->insert($table, [
            'created_at' => $utcNow->format('Y-m-d H:i:s'),
            'source'     => mb_substr($source, 0, 32),
            'step'       => mb_substr($step, 0, 191),
            'level'      => $level,
            'contact_id' => $contactId,
            'send_id'    => $sendId,
            'message_id' => null === $messageId ? null : mb_substr($messageId, 0, 255),
            'message'    => null === $message ? null : mb_substr($message, 0, InfobipEventLogEntry::MESSAGE_MAX),
            'response'   => null === $response ? null : mb_substr($response, 0, InfobipEventLogEntry::RESPONSE_MAX),
        ]);
    }

    /**
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter from/to in UTC
     *
     * @return array{list<string>, array<string, mixed>}
     */
    private function conditions(array $filter): array
    {
        $where  = [];
        $params = [];

        if (($filter['from'] ?? null) instanceof \DateTimeImmutable) {
            $where[]        = 'created_at >= :from';
            $params['from'] = $filter['from']->format('Y-m-d H:i:s');
        }

        if (($filter['to'] ?? null) instanceof \DateTimeImmutable) {
            $where[]      = 'created_at <= :to';
            $params['to'] = $filter['to']->format('Y-m-d H:i:s');
        }

        return [$where, $params];
    }

    /**
     * Oldest first inside the filter; with a cap, the newest rows are kept. A limit of cap + 1 lets the caller tell the cap was hit.
     * Loads every row in memory: for a small cap only (the Excel file); the CSV reads stream().
     *
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter
     *
     * @return list<array<string, mixed>>
     */
    public function filtered(array $filter, int $limit = self::MAX_ROWS, ?int $responseMax = null): array
    {
        if (!$this->tableExists()) {
            return [];
        }
        [$where, $params] = $this->conditions($filter);

        $columns = null === $responseMax ? self::COLUMNS : str_replace(' response', ' LEFT(response, '.max(1, $responseMax).') AS response', self::COLUMNS);
        $sql     = 'SELECT '.$columns.' FROM `'.$this->table().'`'
            .($where ? ' WHERE '.implode(' AND ', $where) : '')
            .' ORDER BY created_at DESC, id DESC LIMIT '.max(1, min($limit, self::MAX_ROWS + 1));

        return array_reverse($this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params));
    }

    /**
     * Where the newest $limit rows of the filter start, and whether older rows were left out.
     *
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter
     *
     * @return array{truncated: bool, start: array{string, int}|null} start: [created_at, id] of the oldest kept row; null = from the first row
     */
    public function window(array $filter, int $limit): array
    {
        if (!$this->tableExists()) {
            return ['truncated' => false, 'start' => null];
        }
        $limit            = max(1, $limit);
        [$where, $params] = $this->conditions($filter);

        $sql = 'SELECT created_at, id FROM `'.$this->table().'`'
            .($where ? ' WHERE '.implode(' AND ', $where) : '')
            .' ORDER BY created_at DESC, id DESC LIMIT 2 OFFSET '.($limit - 1);

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative($sql, $params);

        if ([] === $rows) {
            return ['truncated' => false, 'start' => null];
        }

        return ['truncated' => isset($rows[1]), 'start' => [(string) $rows[0]['created_at'], (int) $rows[0]['id']]];
    }

    /**
     * The rows from $start on, oldest first, read in small chunks (never the whole set in memory): for the CSV.
     *
     * @param array{from?: \DateTimeImmutable|null, to?: \DateTimeImmutable|null} $filter
     * @param array{string, int}|null                                             $start from window()
     *
     * @return \Generator<int, array<string, mixed>>
     */
    public function stream(array $filter, ?array $start, int $limit): \Generator
    {
        if (!$this->tableExists()) {
            return;
        }
        $connection       = $this->getEntityManager()->getConnection();
        [$where, $params] = $this->conditions($filter);
        $after            = null;
        $sent             = 0;

        while ($sent < $limit) {
            $conditions = $where;
            $bound      = $params;

            if (null !== $after) {
                $conditions[] = '(created_at > :c OR (created_at = :c AND id > :i))';
                $bound['c']   = $after[0];
                $bound['i']   = $after[1];
            } elseif (null !== $start) {
                $conditions[] = '(created_at > :c OR (created_at = :c AND id >= :i))';
                $bound['c']   = $start[0];
                $bound['i']   = $start[1];
            }

            $want = min(self::CHUNK, $limit - $sent);
            $sql  = 'SELECT '.self::COLUMNS.' FROM `'.$this->table().'`'
                .($conditions ? ' WHERE '.implode(' AND ', $conditions) : '')
                .' ORDER BY created_at ASC, id ASC LIMIT '.$want;

            $rows = $connection->fetchAllAssociative($sql, $bound);

            foreach ($rows as $row) {
                ++$sent;
                $after = [(string) $row['created_at'], (int) $row['id']];

                yield $row;
            }

            if (count($rows) < $want) {
                return;
            }
        }
    }
}
