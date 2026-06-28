<?php

declare(strict_types=1);

namespace Argus\Alerting;

use Carbon\CarbonImmutable;

/**
 * A threshold alert attached to a saved search. Periodically the evaluator
 * measures the rule's {@see AlertConditionType} over the saved search's filter in
 * the rule's window, then asks the rule to {@see decide()}.
 *
 * The point of the embedded state machine is to make alerts useful instead of
 * noisy:
 *
 *  - We alert ONLY on the transition OK -> BREACHING. Crossing the threshold is
 *    the event worth paging on; staying above it is not a new event.
 *  - While the rule stays continuously BREACHING we never re-alert, no matter
 *    how many evaluations run. One incident, one page.
 *  - After the value recovers the rule returns to OK. A later re-breach is a
 *    genuinely new incident and fires again.
 *  - A cooldown damps flapping: a fresh OK -> BREACHING within cooldownSeconds of
 *    the last notification is suppressed.
 *
 * decide() is pure: it computes the next state and whether to fire, and returns
 * an {@see AlertDecision} carrying a cloned rule with the evaluation outcome
 * applied. Persistence and notification dispatch live in the caller.
 */
final readonly class AlertRule
{
    /**
     * @param  list<string>  $sinks
     */
    public function __construct(
        public string $id,
        public string $savedSearchId,
        public string $name,
        public int $threshold,
        public AlertConditionType $conditionType,
        public AlertComparison $comparison,
        public ?int $stuckSeconds,
        public int $windowSeconds,
        public int $cooldownSeconds,
        public array $sinks,
        public bool $enabled,
        public AlertState $state,
        public ?CarbonImmutable $lastNotifiedAt,
        public ?int $lastResultCount,
        public ?CarbonImmutable $lastEvaluatedAt,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}

    /**
     * Evaluate this rule against an observed value at $now.
     *
     * State machine:
     *   - breaching = comparison of observed against threshold
     *   - if breaching and we were OK: this is the OK -> BREACHING edge. Fire
     *     unless we are still inside the cooldown window of the last
     *     notification. Move to BREACHING.
     *   - if breaching and we were already BREACHING: same ongoing incident,
     *     never fire, stay BREACHING.
     *   - if not breaching: never fire, return to OK.
     *
     * The returned decision carries this rule cloned with the new state,
     * lastNotifiedAt, lastResultCount and lastEvaluatedAt already applied.
     */
    public function decide(float $observed, CarbonImmutable $now): AlertDecision
    {
        $breaching = $this->comparison->breaches($observed, (float) $this->threshold);

        if ($breaching) {
            if ($this->state === AlertState::OK) {
                $fire = $this->lastNotifiedAt === null
                    || abs($now->diffInSeconds($this->lastNotifiedAt)) >= $this->cooldownSeconds;

                $nextState = AlertState::BREACHING;
                $nextNotifiedAt = $fire ? $now : $this->lastNotifiedAt;
            } else {
                $fire = false;
                $nextState = AlertState::BREACHING;
                $nextNotifiedAt = $this->lastNotifiedAt;
            }
        } else {
            $fire = false;
            $nextState = AlertState::OK;
            $nextNotifiedAt = $this->lastNotifiedAt;
        }

        return new AlertDecision(
            $fire,
            $this->withEvaluation($nextState, $nextNotifiedAt, (int) round($observed), $now),
        );
    }

    /**
     * Clone this rule with the evaluation outcome applied. Everything else
     * (identity, configuration, createdAt) is preserved.
     */
    private function withEvaluation(
        AlertState $state,
        ?CarbonImmutable $lastNotifiedAt,
        int $lastResultCount,
        CarbonImmutable $lastEvaluatedAt,
    ): self {
        return new self(
            $this->id,
            $this->savedSearchId,
            $this->name,
            $this->threshold,
            $this->conditionType,
            $this->comparison,
            $this->stuckSeconds,
            $this->windowSeconds,
            $this->cooldownSeconds,
            $this->sinks,
            $this->enabled,
            $state,
            $lastNotifiedAt,
            $lastResultCount,
            $lastEvaluatedAt,
            $this->createdAt,
            $this->updatedAt,
        );
    }
}
