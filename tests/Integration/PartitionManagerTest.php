<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Postgres\PartitionManager;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class PartitionManagerTest extends IntegrationTestCase
{
    private function partitionNames(): array
    {
        $rows = $this->db()->select(
            "SELECT inhrelid::regclass::text AS name
             FROM pg_inherits WHERE inhparent = 'job_transitions'::regclass"
        );

        return array_map(static fn ($r) => $r->name, $rows);
    }

    #[Test]
    public function it_creates_a_daily_partition_idempotently(): void
    {
        $manager = new PartitionManager($this->db());
        $day = CarbonImmutable::parse('2026-05-31T12:00:00+00:00');

        $manager->ensurePartition($day);
        $manager->ensurePartition($day); // second call must not error

        $this->assertContains('job_transitions_20260531', $this->partitionNames());
    }

    #[Test]
    public function precreate_makes_today_plus_ahead_days(): void
    {
        $manager = new PartitionManager($this->db());

        $manager->precreate(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'), 2);

        $names = $this->partitionNames();
        $this->assertContains('job_transitions_20260531', $names);
        $this->assertContains('job_transitions_20260601', $names);
        $this->assertContains('job_transitions_20260602', $names);
    }

    #[Test]
    public function it_drops_partitions_older_than_retention(): void
    {
        $manager = new PartitionManager($this->db());
        $manager->ensurePartition(CarbonImmutable::parse('2026-04-01T00:00:00+00:00')); // old
        $manager->ensurePartition(CarbonImmutable::parse('2026-05-31T00:00:00+00:00')); // recent

        $dropped = $manager->dropAged(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'), 30);

        $this->assertContains('job_transitions_20260401', $dropped);
        $names = $this->partitionNames();
        $this->assertNotContains('job_transitions_20260401', $names);
        $this->assertContains('job_transitions_20260531', $names);
    }
}
