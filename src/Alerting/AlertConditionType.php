<?php

declare(strict_types=1);

namespace Argus\Alerting;

/**
 * What an {@see AlertRule} measures over its saved search and rolling window.
 *
 *  - COUNT: number of matching jobs (the original behaviour).
 *  - FAILURE_RATE: percentage of matching jobs that failed (0-100).
 *  - STUCK_COUNT: matching jobs still processing past a staleness age.
 *  - LATENCY_P95: 95th-percentile execution duration (ms) of matching jobs.
 *
 * The evaluator dispatches on this to pick which measurement to take; the rule's
 * threshold and comparison are interpreted in the unit the condition produces.
 */
enum AlertConditionType: string
{
    case COUNT = 'count';
    case FAILURE_RATE = 'failure_rate';
    case STUCK_COUNT = 'stuck_count';
    case LATENCY_P95 = 'latency_p95';
}
