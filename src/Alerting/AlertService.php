<?php

declare(strict_types=1);

namespace Argus\Alerting;

use Argus\Contracts\AlertFiringStore;
use Argus\Contracts\AlertRuleStore;
use Argus\SavedSearches\SavedSearchService;

/**
 * The public management surface for alert rules, mirroring
 * {@see SavedSearchService}. Like every other entrypoint in
 * this package it ships no HTTP, auth, or UI: the enterprise app owns those and
 * injects this service to wire up its own admin screens or console commands.
 *
 * CRUD delegates straight through to the {@see AlertRuleStore} so persistence
 * stays behind the swappable storage seam. The runtime evaluation columns
 * (state, lastNotifiedAt, ...) are owned exclusively by the evaluator via
 * recordEvaluation(); this service only ever touches operator-authored
 * configuration, which is why neither attach() nor update() can set them.
 */
final readonly class AlertService
{
    public function __construct(
        private AlertRuleStore $rules,
        private AlertFiringStore $firings,
    ) {}

    /**
     * Create and persist a new alert rule against an existing saved search.
     *
     * @param  list<string>  $sinks
     */
    public function attach(
        string $savedSearchId,
        string $name,
        int $threshold,
        int $windowSeconds,
        int $cooldownSeconds,
        array $sinks,
        bool $enabled = true,
        AlertConditionType $conditionType = AlertConditionType::COUNT,
        AlertComparison $comparison = AlertComparison::GREATER_THAN,
        ?int $stuckSeconds = null,
    ): AlertRule {
        return $this->rules->create(
            $savedSearchId,
            $name,
            $threshold,
            $windowSeconds,
            $cooldownSeconds,
            $sinks,
            $enabled,
            $conditionType,
            $comparison,
            $stuckSeconds,
        );
    }

    /** @return list<AlertRule> */
    public function all(): array
    {
        return $this->rules->all();
    }

    public function find(string $id): ?AlertRule
    {
        return $this->rules->find($id);
    }

    /** @return list<AlertRule> */
    public function forSavedSearch(string $savedSearchId): array
    {
        return $this->rules->forSavedSearch($savedSearchId);
    }

    /**
     * @param  list<string>  $sinks
     */
    public function update(
        string $id,
        string $name,
        int $threshold,
        int $windowSeconds,
        int $cooldownSeconds,
        array $sinks,
        bool $enabled,
        AlertConditionType $conditionType = AlertConditionType::COUNT,
        AlertComparison $comparison = AlertComparison::GREATER_THAN,
        ?int $stuckSeconds = null,
    ): AlertRule {
        return $this->rules->update(
            $id,
            $name,
            $threshold,
            $windowSeconds,
            $cooldownSeconds,
            $sinks,
            $enabled,
            $conditionType,
            $comparison,
            $stuckSeconds,
        );
    }

    public function delete(string $id): void
    {
        $this->rules->delete($id);
    }

    /**
     * The firing history for one rule, most recent first.
     *
     * @return list<AlertFiring>
     */
    public function listFirings(string $ruleId, int $limit = 100): array
    {
        return $this->firings->forRule($ruleId, $limit);
    }

    /**
     * The most recent firings across every rule, most recent first.
     *
     * @return list<AlertFiring>
     */
    public function recentFirings(int $limit = 100): array
    {
        return $this->firings->recent($limit);
    }
}
