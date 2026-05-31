<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Postgres\ManagePartitionsCommand;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class ManagePartitionsCommandTest extends IntegrationTestCase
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
    public function it_precreates_upcoming_and_drops_aged_partitions(): void
    {
        // Seed an old partition that should be dropped.
        (new PartitionManager($this->db()))->ensurePartition(CarbonImmutable::parse('2026-01-01T00:00:00+00:00'));

        // Freeze "now" so the test is deterministic.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'));

        $this->artisan(ManagePartitionsCommand::class)->assertExitCode(0);

        CarbonImmutable::setTestNow();

        $names = $this->partitionNames();
        $this->assertContains('job_transitions_20260531', $names);   // today, precreated
        $this->assertContains('job_transitions_20260602', $names);   // ahead=2
        $this->assertNotContains('job_transitions_20260101', $names); // aged out (> 30 days)
    }
}
