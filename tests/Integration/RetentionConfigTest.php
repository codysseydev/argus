<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Postgres\ManagePartitionsCommand;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class RetentionConfigTest extends IntegrationTestCase
{
    private function partitionNames(): array
    {
        $rows = $this->db()->select(
            "SELECT inhrelid::regclass::text AS name
             FROM pg_inherits WHERE inhparent = 'job_transitions'::regclass"
        );

        return array_map(static fn ($r) => $r->name, $rows);
    }

    private function seedAgedPartitions(): void
    {
        $manager = new PartitionManager($this->db());
        $manager->ensurePartition(CarbonImmutable::parse('2026-05-28T00:00:00+00:00')); // 3 days old
        $manager->ensurePartition(CarbonImmutable::parse('2026-05-21T00:00:00+00:00')); // 10 days old
        $manager->ensurePartition(CarbonImmutable::parse('2026-04-21T00:00:00+00:00')); // 40 days old
    }

    #[Test]
    public function a_short_retention_window_drops_more_partitions(): void
    {
        $this->seedAgedPartitions();
        $this->app['config']->set('argus.retention_days', 7);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'));
        $this->artisan(ManagePartitionsCommand::class)->assertExitCode(0);
        CarbonImmutable::setTestNow();

        $names = $this->partitionNames();
        $this->assertContains('job_transitions_20260528', $names);    // 3 days <= 7 kept
        $this->assertNotContains('job_transitions_20260521', $names); // 10 days > 7 dropped
        $this->assertNotContains('job_transitions_20260421', $names); // 40 days > 7 dropped
    }

    #[Test]
    public function a_long_retention_window_keeps_more_partitions(): void
    {
        $this->seedAgedPartitions();
        $this->app['config']->set('argus.retention_days', 30);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'));
        $this->artisan(ManagePartitionsCommand::class)->assertExitCode(0);
        CarbonImmutable::setTestNow();

        $names = $this->partitionNames();
        $this->assertContains('job_transitions_20260528', $names);    // 3 days kept
        $this->assertContains('job_transitions_20260521', $names);    // 10 days <= 30 kept
        $this->assertNotContains('job_transitions_20260421', $names); // 40 days > 30 dropped
    }
}
