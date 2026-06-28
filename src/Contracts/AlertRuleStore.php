<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Alerting\AlertComparison;
use Argus\Alerting\AlertConditionType;
use Argus\Alerting\AlertRule;
use Argus\Alerting\AlertState;

/**
 * The persistence seam for {@see AlertRule}s. Like every store in the package this
 * is a contract first: the evaluator and the management surface depend on this
 * interface, never on a concrete table, so the Postgres backend can be swapped for
 * any other without touching alerting logic.
 *
 * The split between create()/update() and recordEvaluation() is deliberate. The
 * first two own the rule's CONFIGURATION (name, threshold, window, cooldown, sinks,
 * enabled) and are driven by an operator editing the rule. recordEvaluation() owns
 * only the rule's RUNTIME state (state, lastNotifiedAt, lastResultCount,
 * lastEvaluatedAt) and is driven by the evaluator after each pass. Keeping them
 * apart means an evaluation pass can never clobber an operator's configuration edit,
 * and an edit can never reset the live alert state machine.
 *
 * enabled() returns the evaluator's work-list: disabled rules are skipped entirely,
 * so they cost nothing per pass and never fire.
 */
interface AlertRuleStore
{
    /**
     * Create a new rule attached to a saved search. New rules start in
     * {@see AlertState::OK} with no recorded evaluation
     * (lastNotifiedAt, lastResultCount and lastEvaluatedAt all null).
     *
     * @param  list<string>  $sinks
     */
    public function create(string $savedSearchId, string $name, int $threshold, int $windowSeconds, int $cooldownSeconds, array $sinks, bool $enabled, AlertConditionType $conditionType = AlertConditionType::COUNT, AlertComparison $comparison = AlertComparison::GREATER_THAN, ?int $stuckSeconds = null): AlertRule;

    /** @return list<AlertRule> */
    public function all(): array;

    /**
     * The evaluator's work-list: enabled rules only.
     *
     * @return list<AlertRule>
     */
    public function enabled(): array;

    public function find(string $id): ?AlertRule;

    /** @return list<AlertRule> */
    public function forSavedSearch(string $savedSearchId): array;

    /**
     * Update a rule's configuration. Runtime state (the alert state machine and its
     * last-evaluation fields) is untouched; that is the sole concern of
     * {@see recordEvaluation()}.
     *
     * @param  list<string>  $sinks
     */
    public function update(string $id, string $name, int $threshold, int $windowSeconds, int $cooldownSeconds, array $sinks, bool $enabled, AlertConditionType $conditionType = AlertConditionType::COUNT, AlertComparison $comparison = AlertComparison::GREATER_THAN, ?int $stuckSeconds = null): AlertRule;

    public function delete(string $id): void;

    /**
     * Persist the outcome of one evaluation pass: the rule's state, lastNotifiedAt,
     * lastResultCount and lastEvaluatedAt. Configuration columns are never written
     * here, so a concurrent operator edit is preserved.
     */
    public function recordEvaluation(AlertRule $rule): void;
}
