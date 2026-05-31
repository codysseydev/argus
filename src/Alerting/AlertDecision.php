<?php

declare(strict_types=1);

namespace Argus\Alerting;

/**
 * The result of evaluating an {@see AlertRule} against a count: whether a
 * notification should be sent right now, and the rule with its evaluation
 * outcome already applied (next state, lastNotifiedAt, lastResultCount,
 * lastEvaluatedAt). The caller persists $rule and, when $shouldFire is true,
 * dispatches the notification. decide() is pure, so the side effects stay in
 * the caller.
 */
final readonly class AlertDecision
{
    public function __construct(
        public bool $shouldFire,
        public AlertRule $rule,
    ) {}
}
