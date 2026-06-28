<?php

declare(strict_types=1);

namespace Argus\Alerting;

/**
 * How an {@see AlertRule}'s observed value is compared against its threshold to
 * decide whether the rule is breaching. GREATER_THAN is the common case (too many
 * failures, latency too high); LESS_THAN supports "fell below" alerts.
 */
enum AlertComparison: string
{
    case GREATER_THAN = 'gt';
    case LESS_THAN = 'lt';

    public function breaches(float $observed, float $threshold): bool
    {
        return match ($this) {
            self::GREATER_THAN => $observed > $threshold,
            self::LESS_THAN => $observed < $threshold,
        };
    }
}
