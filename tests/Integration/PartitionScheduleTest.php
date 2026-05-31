<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use PHPUnit\Framework\Attributes\Test;

final class PartitionScheduleTest extends TestCase
{
    private function scheduledExpressions(): array
    {
        $schedule = $this->app->make(Schedule::class);

        $out = [];
        foreach ($schedule->events() as $event) {
            if (str_contains((string) $event->command, 'argus:partitions')) {
                $out[] = $event->expression;
            }
        }

        return $out;
    }

    #[Test]
    public function partition_maintenance_is_scheduled_daily_at_the_configured_time(): void
    {
        // Default config: 00:10 -> cron "10 0 * * *".
        $this->assertSame(['10 0 * * *'], $this->scheduledExpressions());
    }
}
