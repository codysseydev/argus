<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Mysql\MysqlPartitionManager;
use Argus\Tests\MysqlIntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class MysqlPartitionManagerTest extends MysqlIntegrationTestCase
{
    private function manager(): MysqlPartitionManager
    {
        return new MysqlPartitionManager($this->db());
    }

    #[Test]
    public function it_creates_a_daily_partition_idempotently(): void
    {
        $manager = $this->manager();
        $day = CarbonImmutable::parse('2026-05-31T12:00:00+00:00');

        $manager->ensurePartition($day);
        $manager->ensurePartition($day); // second call must not error

        $this->assertContains('p_20260531', $manager->partitionNames());
    }

    #[Test]
    public function precreate_makes_today_plus_ahead_days(): void
    {
        $manager = $this->manager();

        $manager->precreate(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'), 2);

        $names = $manager->partitionNames();
        $this->assertContains('p_20260531', $names);
        $this->assertContains('p_20260601', $names);
        $this->assertContains('p_20260602', $names);
    }

    #[Test]
    public function it_drops_partitions_older_than_retention(): void
    {
        $manager = $this->manager();
        $manager->ensurePartition(CarbonImmutable::parse('2026-04-01T00:00:00+00:00')); // old
        $manager->ensurePartition(CarbonImmutable::parse('2026-05-31T00:00:00+00:00')); // recent

        $dropped = $manager->dropAged(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'), 30);

        $this->assertContains('p_20260401', $dropped);
        $names = $manager->partitionNames();
        $this->assertNotContains('p_20260401', $names);
        $this->assertContains('p_20260531', $names);
    }
}
