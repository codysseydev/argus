<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Mysql\ManageMysqlPartitionsCommand;
use Argus\Storage\Mysql\MysqlPartitionManager;
use Argus\Tests\MysqlIntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class MysqlRetentionConfigTest extends MysqlIntegrationTestCase
{
    private function seedAgedPartitions(): void
    {
        $manager = new MysqlPartitionManager($this->db());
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
        $this->artisan(ManageMysqlPartitionsCommand::class)->assertExitCode(0);
        CarbonImmutable::setTestNow();

        $names = (new MysqlPartitionManager($this->db()))->partitionNames();
        $this->assertContains('p_20260528', $names);    // 3 days <= 7 kept
        $this->assertNotContains('p_20260521', $names); // 10 days > 7 dropped
        $this->assertNotContains('p_20260421', $names); // 40 days > 7 dropped
    }

    #[Test]
    public function a_long_retention_window_keeps_more_partitions(): void
    {
        $this->seedAgedPartitions();
        $this->app['config']->set('argus.retention_days', 30);

        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'));
        $this->artisan(ManageMysqlPartitionsCommand::class)->assertExitCode(0);
        CarbonImmutable::setTestNow();

        $names = (new MysqlPartitionManager($this->db()))->partitionNames();
        $this->assertContains('p_20260528', $names);    // 3 days kept
        $this->assertContains('p_20260521', $names);    // 10 days <= 30 kept
        $this->assertNotContains('p_20260421', $names); // 40 days > 30 dropped
    }
}
