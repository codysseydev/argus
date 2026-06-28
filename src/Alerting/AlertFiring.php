<?php

declare(strict_types=1);

namespace Argus\Alerting;

use Carbon\CarbonImmutable;

/**
 * One recorded breach of an {@see AlertRule}: an append-only history row written
 * by the evaluator every time a rule fires (the OK -> BREACHING edge that pages).
 *
 * It captures the observed value that crossed the line, the threshold it crossed,
 * the window the value was measured over, and when the breach was observed, so an
 * operator can reconstruct an incident timeline without re-running the query. The
 * rule's live state machine still owns "are we breaching right now"; this owns
 * "when did we fire, and how hard".
 */
final readonly class AlertFiring
{
    public function __construct(
        public int $id,
        public string $alertRuleId,
        public string $conditionType,
        public float $observedValue,
        public int $threshold,
        public int $windowSeconds,
        public CarbonImmutable $firedAt,
    ) {}
}
