<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Alerting\AlertNotification;
use Argus\Alerting\AlertRule;
use Argus\Alerting\AlertSinkRegistry;

/**
 * A pluggable delivery channel for fired alerts (Slack, generic webhook, and any
 * future PagerDuty/email destination). The package ships no hardcoded list of
 * channels: a sink is any class implementing this interface that gets register()-ed
 * into the {@see AlertSinkRegistry}. An {@see AlertRule}
 * references a sink only by its stable {@see name()}, so adding a destination never
 * touches the evaluator or the rule store.
 *
 * {@see send()} MUST throw on a delivery failure. The queued delivery job relies on
 * that exception to trigger its retry/backoff, so swallowing errors here would
 * silently drop alerts.
 */
interface AlertSink
{
    /**
     * Stable identifier a rule references, e.g. "slack". Must be unique within a
     * registry and constant for the lifetime of the rule that points at it.
     */
    public function name(): string;

    /**
     * Deliver the notification to this channel. Throws on any delivery failure so
     * the queued job can retry.
     */
    public function send(AlertNotification $notification): void;
}
