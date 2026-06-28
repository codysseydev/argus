<?php

declare(strict_types=1);

namespace Argus\Storage\Postgres;

use Argus\Alerting\AlertComparison;
use Argus\Alerting\AlertConditionType;
use Argus\Alerting\AlertRule;
use Argus\Alerting\AlertState;
use Argus\Contracts\AlertRuleStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * The Postgres-backed {@see AlertRuleStore}. Rules are tiny operator-authored
 * records (one row per alert), so this is plain row CRUD over the alert_rules
 * table rather than the partitioned, high-volume path the transition store needs.
 *
 * Two storage decisions encode the contract's intent:
 *
 *  - sinks are persisted as a JSON array of stable sink names. The rule only ever
 *    references a sink by name, so storing the names directly keeps the row
 *    self-describing and avoids a join to a sink registry that lives in code.
 *  - recordEvaluation() writes ONLY the runtime columns (state, last_notified_at,
 *    last_result_count, last_evaluated_at, updated_at). It never touches the
 *    configuration columns, so an evaluation pass and an operator edit can race
 *    without either stomping the other's fields.
 *
 * Timestamps are formatted with the offset ('Y-m-d H:i:sP') to match the rest of
 * the package and round-trip cleanly through timestamptz columns.
 */
final class PostgresAlertRuleStore implements AlertRuleStore
{
    public function __construct(private ConnectionInterface $db) {}

    public function create(string $savedSearchId, string $name, int $threshold, int $windowSeconds, int $cooldownSeconds, array $sinks, bool $enabled, AlertConditionType $conditionType = AlertConditionType::COUNT, AlertComparison $comparison = AlertComparison::GREATER_THAN, ?int $stuckSeconds = null): AlertRule
    {
        $now = CarbonImmutable::now();
        $id = Str::uuid()->toString();

        $this->db->table('alert_rules')->insert([
            'id' => $id,
            'saved_search_id' => $savedSearchId,
            'name' => $name,
            'threshold' => $threshold,
            'condition_type' => $conditionType->value,
            'comparison' => $comparison->value,
            'stuck_seconds' => $stuckSeconds,
            'window_seconds' => $windowSeconds,
            'cooldown_seconds' => $cooldownSeconds,
            'sinks' => json_encode(array_values($sinks)),
            'enabled' => $enabled,
            'state' => AlertState::OK->value,
            'last_notified_at' => null,
            'last_result_count' => null,
            'last_evaluated_at' => null,
            'created_at' => $this->ts($now),
            'updated_at' => $this->ts($now),
        ]);

        return new AlertRule(
            id: $id,
            savedSearchId: $savedSearchId,
            name: $name,
            threshold: $threshold,
            conditionType: $conditionType,
            comparison: $comparison,
            stuckSeconds: $stuckSeconds,
            windowSeconds: $windowSeconds,
            cooldownSeconds: $cooldownSeconds,
            sinks: array_values($sinks),
            enabled: $enabled,
            state: AlertState::OK,
            lastNotifiedAt: null,
            lastResultCount: null,
            lastEvaluatedAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
    }

    public function all(): array
    {
        $rows = $this->db->table('alert_rules')
            ->orderBy('created_at')
            ->get();

        return array_map($this->toDto(...), $rows->all());
    }

    public function enabled(): array
    {
        $rows = $this->db->table('alert_rules')
            ->where('enabled', true)
            ->orderBy('created_at')
            ->get();

        return array_map($this->toDto(...), $rows->all());
    }

    public function find(string $id): ?AlertRule
    {
        $row = $this->db->table('alert_rules')->where('id', $id)->first();

        return $row !== null ? $this->toDto($row) : null;
    }

    public function forSavedSearch(string $savedSearchId): array
    {
        $rows = $this->db->table('alert_rules')
            ->where('saved_search_id', $savedSearchId)
            ->orderBy('created_at')
            ->get();

        return array_map($this->toDto(...), $rows->all());
    }

    public function update(string $id, string $name, int $threshold, int $windowSeconds, int $cooldownSeconds, array $sinks, bool $enabled, AlertConditionType $conditionType = AlertConditionType::COUNT, AlertComparison $comparison = AlertComparison::GREATER_THAN, ?int $stuckSeconds = null): AlertRule
    {
        $this->db->table('alert_rules')->where('id', $id)->update([
            'name' => $name,
            'threshold' => $threshold,
            'condition_type' => $conditionType->value,
            'comparison' => $comparison->value,
            'stuck_seconds' => $stuckSeconds,
            'window_seconds' => $windowSeconds,
            'cooldown_seconds' => $cooldownSeconds,
            'sinks' => json_encode(array_values($sinks)),
            'enabled' => $enabled,
            'updated_at' => $this->ts(CarbonImmutable::now()),
        ]);

        $rule = $this->find($id);

        if ($rule === null) {
            throw new \RuntimeException("Alert rule {$id} not found after update.");
        }

        return $rule;
    }

    public function delete(string $id): void
    {
        $this->db->table('alert_rules')->where('id', $id)->delete();
    }

    public function recordEvaluation(AlertRule $rule): void
    {
        // Runtime state only. Configuration columns are intentionally absent so an
        // evaluation pass can never overwrite a concurrent operator edit.
        $this->db->table('alert_rules')->where('id', $rule->id)->update([
            'state' => $rule->state->value,
            'last_notified_at' => $rule->lastNotifiedAt !== null ? $this->ts($rule->lastNotifiedAt) : null,
            'last_result_count' => $rule->lastResultCount,
            'last_evaluated_at' => $rule->lastEvaluatedAt !== null ? $this->ts($rule->lastEvaluatedAt) : null,
            'updated_at' => $this->ts(CarbonImmutable::now()),
        ]);
    }

    private function toDto(object $row): AlertRule
    {
        /** @var list<string> $sinks */
        $sinks = $row->sinks !== null ? (array) json_decode((string) $row->sinks, true) : [];

        return new AlertRule(
            id: (string) $row->id,
            savedSearchId: (string) $row->saved_search_id,
            name: (string) $row->name,
            threshold: (int) $row->threshold,
            conditionType: AlertConditionType::from((string) $row->condition_type),
            comparison: AlertComparison::from((string) $row->comparison),
            stuckSeconds: $row->stuck_seconds !== null ? (int) $row->stuck_seconds : null,
            windowSeconds: (int) $row->window_seconds,
            cooldownSeconds: (int) $row->cooldown_seconds,
            sinks: array_values($sinks),
            enabled: (bool) $row->enabled,
            state: AlertState::from((string) $row->state),
            lastNotifiedAt: $this->parse($row->last_notified_at),
            lastResultCount: $row->last_result_count !== null ? (int) $row->last_result_count : null,
            lastEvaluatedAt: $this->parse($row->last_evaluated_at),
            createdAt: CarbonImmutable::parse((string) $row->created_at),
            updatedAt: CarbonImmutable::parse((string) $row->updated_at),
        );
    }

    private function parse(?string $value): ?CarbonImmutable
    {
        return $value !== null ? CarbonImmutable::parse($value) : null;
    }

    private function ts(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:sP');
    }
}
