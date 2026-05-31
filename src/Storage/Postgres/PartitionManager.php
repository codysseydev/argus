<?php

declare(strict_types=1);

namespace Argus\Storage\Postgres;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

final class PartitionManager
{
    public function __construct(private ConnectionInterface $db) {}

    public function ensurePartition(CarbonImmutable $day): void
    {
        $start = $day->startOfDay();
        $end = $start->addDay();
        $name = $this->partitionName($start);

        $this->db->statement(sprintf(
            "CREATE TABLE IF NOT EXISTS %s PARTITION OF job_transitions FOR VALUES FROM ('%s') TO ('%s')",
            $name,
            $start->format('Y-m-d H:i:sP'),
            $end->format('Y-m-d H:i:sP'),
        ));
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
            "SELECT inhrelid::regclass::text AS name
             FROM pg_inherits WHERE inhparent = 'job_transitions'::regclass"
        );

        foreach ($rows as $row) {
            if (preg_match('/job_transitions_(\d{8})$/', (string) $row->name, $m) !== 1) {
                continue;
            }
            $day = CarbonImmutable::createFromFormat('!Ymd', $m[1]);
            if ($day->lessThan($cutoff)) {
                $this->db->statement('DROP TABLE IF EXISTS '.$row->name);
                $dropped[] = $row->name;
            }
        }

        return $dropped;
    }

    private function partitionName(CarbonImmutable $start): string
    {
        return 'job_transitions_'.$start->format('Ymd');
    }
}
