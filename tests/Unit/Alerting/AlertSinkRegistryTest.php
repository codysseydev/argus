<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Alerting;

use Argus\Alerting\AlertNotification;
use Argus\Alerting\AlertSinkRegistry;
use Argus\Contracts\AlertSink;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A do-nothing sink whose only job is to report a fixed name, so we can assert the
 * registry keys, looks up, and lists purely by {@see AlertSink::name()}.
 */
final readonly class FakeAlertSink implements AlertSink
{
    public function __construct(private string $name) {}

    public function name(): string
    {
        return $this->name;
    }

    public function send(AlertNotification $notification): void
    {
        // no-op: this fake never delivers anywhere.
    }
}

final class AlertSinkRegistryTest extends TestCase
{
    #[Test]
    public function it_registers_and_resolves_sinks_by_name(): void
    {
        $slack = new FakeAlertSink('slack');
        $webhook = new FakeAlertSink('webhook');

        $registry = new AlertSinkRegistry;
        $registry->register($slack);
        $registry->register($webhook);

        $this->assertSame($slack, $registry->get('slack'));
        $this->assertSame($webhook, $registry->get('webhook'));
    }

    #[Test]
    public function has_reports_whether_a_named_sink_is_registered(): void
    {
        $registry = new AlertSinkRegistry;
        $registry->register(new FakeAlertSink('slack'));

        $this->assertTrue($registry->has('slack'));
        $this->assertFalse($registry->has('pagerduty'));
    }

    #[Test]
    public function names_lists_every_registered_sink_in_registration_order(): void
    {
        $registry = new AlertSinkRegistry;
        $registry->register(new FakeAlertSink('slack'));
        $registry->register(new FakeAlertSink('webhook'));

        $this->assertSame(['slack', 'webhook'], $registry->names());
    }

    #[Test]
    public function get_throws_for_an_unknown_sink(): void
    {
        $registry = new AlertSinkRegistry;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown argus alert sink [pagerduty]');

        $registry->get('pagerduty');
    }
}
