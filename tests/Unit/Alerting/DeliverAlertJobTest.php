<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Alerting;

use Argus\Alerting\AlertNotification;
use Argus\Alerting\AlertSinkRegistry;
use Argus\Alerting\DeliverAlertJob;
use Argus\Contracts\AlertSink;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A sink that hands the notification it was given back to the test and can be
 * told to blow up. The two behaviours we assert about DeliverAlertJob are the
 * whole of its contract: it resolves the named sink and forwards the exact
 * notification, and it lets a delivery failure propagate so Laravel's retry
 * machinery (tries/backoff) takes over instead of the alert being silently lost.
 */
final class RecordingAlertSink implements AlertSink
{
    public ?AlertNotification $received = null;

    public function __construct(
        private string $name,
        private bool $throws = false,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function send(AlertNotification $notification): void
    {
        if ($this->throws) {
            throw new RuntimeException('sink is down');
        }

        $this->received = $notification;
    }
}

final class DeliverAlertJobTest extends TestCase
{
    private function notification(): AlertNotification
    {
        return new AlertNotification(
            ruleId: 'rule-1',
            ruleName: 'Too many failures',
            savedSearchId: 'search-1',
            savedSearchName: 'Failed emails',
            threshold: 10,
            count: 42,
            windowSeconds: 300,
            observedAt: CarbonImmutable::parse('2026-05-31T10:00:00+00:00'),
            observedValue: 42.0,
            conditionType: 'count',
        );
    }

    #[Test]
    public function it_sends_the_exact_notification_to_the_resolved_sink(): void
    {
        $sink = new RecordingAlertSink('slack');
        $registry = new AlertSinkRegistry;
        $registry->register($sink);

        $notification = $this->notification();
        $job = new DeliverAlertJob($notification, 'slack');

        $job->handle($registry);

        $this->assertSame($notification, $sink->received);
    }

    #[Test]
    public function it_lets_a_delivery_failure_propagate_so_the_job_can_retry(): void
    {
        $registry = new AlertSinkRegistry;
        $registry->register(new RecordingAlertSink('slack', throws: true));

        $job = new DeliverAlertJob($this->notification(), 'slack');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sink is down');

        $job->handle($registry);
    }

    #[Test]
    public function it_is_configured_for_retry_with_escalating_backoff(): void
    {
        $job = new DeliverAlertJob($this->notification(), 'slack');

        $this->assertSame(5, $job->tries);
        $this->assertSame([10, 30, 60, 120], $job->backoff());
    }
}
