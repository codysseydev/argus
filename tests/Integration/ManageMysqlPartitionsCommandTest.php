<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Mysql\ManageMysqlPartitionsCommand;
use Argus\Storage\Mysql\MysqlPartitionManager;
use Argus\Tests\MysqlIntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class ManageMysqlPartitionsCommandTest extends MysqlIntegrationTestCase
{
    #[Test]
    public function it_precreates_upcoming_and_drops_aged_partitions(): void
    {
        // Seed an old partition that should be dropped.
        (new MysqlPartitionManager($this->db()))->ensurePartition(CarbonImmutable::parse('2026-01-01T00:00:00+00:00'));

        // Freeze "now" so the test is deterministic.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'));

        $this->artisan(ManageMysqlPartitionsCommand::class)->assertExitCode(0);

        CarbonImmutable::setTestNow();

        $names = (new MysqlPartitionManager($this->db()))->partitionNames();
        $this->assertContains('p_20260531', $names);   // today, precreated
        $this->assertContains('p_20260602', $names);   // ahead=2
        $this->assertNotContains('p_20260101', $names); // aged out (> 30 days)
    }
}
