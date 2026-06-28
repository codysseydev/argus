<?php

declare(strict_types=1);

namespace Argus\Alerting;

use Argus\Contracts\AlertSink;
use Carbon\CarbonImmutable;

/**
 * The immutable payload a fired alert hands to every {@see AlertSink}.
 *
 * It is deliberately flat: only scalars plus a single {@see CarbonImmutable}. An
 * {@see AlertNotification} rides through a queued delivery job, so it must survive
 * PHP/JSON serialization without depending on a live store, an Eloquent model, or
 * any object that re-hydrates lazily. Everything a sink needs to render a human
 * message (rule, saved search, the count that breached, the threshold, the window,
 * and when it was observed) is copied in by value at fire time. Sinks never call
 * back into the store, which keeps delivery decoupled from evaluation.
 */
final readonly class AlertNotification
{
    public function __construct(
        public string $ruleId,
        public string $ruleName,
        public string $savedSearchId,
        public string $savedSearchName,
        public int $threshold,
        public int $count,
        public int $windowSeconds,
        public CarbonImmutable $observedAt,
        public float $observedValue,
        public string $conditionType,
    ) {}
}
