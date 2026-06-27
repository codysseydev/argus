<?php

declare(strict_types=1);

namespace Argus\Storage\Mysql;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Manages daily RANGE COLUMNS partitions on the MySQL job_transitions table.
 *
 * The migration creates two sentinel partitions:
 *  - p_init: VALUES LESS THAN ('2000-01-01') — absorbs any pre-epoch rows
 *  - p_future: VALUES LESS THAN MAXVALUE — catch-all for all current/future days
 *
 * New day partitions are carved out via REORGANIZE PARTITION. Because MySQL
 * enforces globally-ascending `VALUES LESS THAN` boundaries, adding a day
 * partition whose boundary would fall between two already-declared partitions
 * requires reorganizing the one partition whose range currently contains the
 * target date.
 *
 * The algorithm:
 *  1. Find the partition that currently "covers" the target day (the one whose
 *     PARTITION_DESCRIPTION > target date).
 *  2. Reorganize that single partition by splitting it into
 *     (p_YYYYMMDD, <original-partition>) — or for p_future, into
 *     (p_YYYYMMDD, p_future MAXVALUE).
 *
 * This keeps the partition list ordered and supports arbitrary creation order.
 */
final class MysqlPartitionManager
{
    public function __construct(private ConnectionInterface $db) {}

    public function ensurePartition(CarbonImmutable $day): void
    {
        $name = $this->partitionName($day);

        if ($this->partitionExists($name)) {
            return;
        }

        $dayStart = $day->startOfDay();
        $lessThan = $dayStart->addDay()->format('Y-m-d H:i:s');

        // Find which existing partition currently contains the target day.
        $covering = $this->findCoveringPartition($dayStart);

        if ($covering === null) {
            return; // should not happen with p_future always present
        }

        if ($covering['name'] === 'p_future') {
            $this->db->statement(sprintf(
                "ALTER TABLE job_transitions REORGANIZE PARTITION p_future INTO (
                    PARTITION %s VALUES LESS THAN ('%s'),
                    PARTITION p_future VALUES LESS THAN MAXVALUE
                )",
                $name,
                $lessThan,
            ));
        } else {
            // Split the covering daily partition: add a new daily slice before it.
            $this->db->statement(sprintf(
                "ALTER TABLE job_transitions REORGANIZE PARTITION %s INTO (
                    PARTITION %s VALUES LESS THAN ('%s'),
                    PARTITION %s VALUES LESS THAN ('%s')
                )",
                $covering['name'],
                $name,
                $lessThan,
                $covering['name'],
                $covering['description'],
            ));
        }
    }

    public function precreate(CarbonImmutable $from, int $daysAhead): void
    {
        for ($i = 0; $i <= $daysAhead; $i++) {
            $this->ensurePartition($from->addDays($i));
        }
    }

    /**
     * Drop partitions whose day is older than ($now - $retentionDays).
     *
     * @return list<string> dropped partition names
     */
    public function dropAged(CarbonImmutable $now, int $retentionDays): array
    {
        $cutoff = $now->subDays($retentionDays)->startOfDay();
        $dropped = [];

        $rows = $this->db->select(
            "SELECT PARTITION_NAME
             FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'job_transitions'
               AND PARTITION_NAME LIKE 'p_%'
               AND PARTITION_NAME NOT IN ('p_init', 'p_future')"
        );

        foreach ($rows as $row) {
            $partitionName = (string) $row->PARTITION_NAME;

            if (preg_match('/^p_(\d{8})$/', $partitionName, $m) !== 1) {
                continue;
            }
            $day = CarbonImmutable::createFromFormat('!Ymd', $m[1]);
            if ($day->lessThan($cutoff)) {
                $this->db->statement("ALTER TABLE job_transitions DROP PARTITION {$partitionName}");
                $dropped[] = $partitionName;
            }
        }

        return $dropped;
    }

    /** @return list<string> */
    public function partitionNames(): array
    {
        $rows = $this->db->select(
            "SELECT PARTITION_NAME
             FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'job_transitions'
               AND PARTITION_NAME IS NOT NULL"
        );

        return array_map(static fn ($r) => (string) $r->PARTITION_NAME, $rows);
    }

    /**
     * Find the single partition whose range currently covers $day. Returns the
     * partition's name and its raw PARTITION_DESCRIPTION (e.g.
     * "'2026-06-01 00:00:00'" — quoted — or 'MAXVALUE').
     *
     * MySQL information_schema.PARTITIONS stores RANGE COLUMNS boundaries with
     * their SQL literal quotes included (e.g. "'2026-05-29 00:00:00'"), so we
     * strip them with TRIM before CAST to compare against the target date.
     *
     * @return array{name: string, description: string}|null
     */
    private function findCoveringPartition(CarbonImmutable $day): ?array
    {
        $dayStr = $day->format('Y-m-d H:i:s');

        $row = $this->db->selectOne(
            "SELECT PARTITION_NAME, PARTITION_DESCRIPTION
             FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'job_transitions'
               AND PARTITION_NAME != 'p_init'
               AND (PARTITION_DESCRIPTION = 'MAXVALUE'
                    OR CAST(TRIM(BOTH '''' FROM PARTITION_DESCRIPTION) AS DATETIME) > CAST(? AS DATETIME))
             ORDER BY IF(PARTITION_DESCRIPTION = 'MAXVALUE', 1, 0),
                      CAST(TRIM(BOTH '''' FROM PARTITION_DESCRIPTION) AS DATETIME)
             LIMIT 1",
            [$dayStr],
        );

        if ($row === null) {
            return null;
        }

        // Strip the surrounding quotes from the description so it can be used
        // directly in DDL (the REORGANIZE INTO clause expects the bare datetime).
        $description = (string) $row->PARTITION_DESCRIPTION;
        $rawDescription = trim($description, "'");

        return [
            'name' => (string) $row->PARTITION_NAME,
            'description' => $rawDescription,
        ];
    }

    private function partitionExists(string $name): bool
    {
        $row = $this->db->selectOne(
            "SELECT 1 FROM information_schema.PARTITIONS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'job_transitions'
               AND PARTITION_NAME = ?",
            [$name],
        );

        return $row !== null;
    }

    private function partitionName(CarbonImmutable $day): string
    {
        return 'p_'.$day->startOfDay()->format('Ymd');
    }
}
