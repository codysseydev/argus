<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Tests\TestCase;
use Illuminate\Console\Scheduling\Schedule;
use Orchestra\Testbench\Attributes\WithConfig;
use PHPUnit\Framework\Attributes\Test;

final class AlertScheduleTest extends TestCase
{
    /** @return list<string> */
    private function alertExpressions(): array
    {
        $schedule = $this->app->make(Schedule::class);

        $out = [];
        foreach ($schedule->events() as $event) {
            if (str_contains((string) $event->command, 'argus:evaluate-alerts')) {
                $out[] = $event->expression;
            }
        }

        return $out;
    }

    #[Test]
    public function alert_evaluation_is_scheduled_at_the_configured_cadence(): void
    {
        // Default config cadence: every five minutes.
        $this->assertSame(['*/5 * * * *'], $this->alertExpressions());
    }

    #[Test]
    #[WithConfig('argus.alerting.cadence', '*/10 * * * *')]
    public function a_custom_cadence_is_honoured(): void
    {
        $this->assertSame(['*/10 * * * *'], $this->alertExpressions());
    }

    #[Test]
    #[WithConfig('argus.alerting.enabled', false, defer: false)]
    public function disabling_alerting_unregisters_the_schedule(): void
    {
        $this->assertSame([], $this->alertExpressions());
    }
}
