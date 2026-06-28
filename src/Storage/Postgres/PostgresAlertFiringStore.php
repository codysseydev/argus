<?php

declare(strict_types=1);

namespace Argus\Storage\Postgres;

use Argus\Alerting\AlertFiring;
use Argus\Contracts\AlertFiringStore;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

/**
 * Postgres-backed {@see AlertFiringStore}. Append-only history of rule breaches.
 * Mirrors MysqlAlertFiringStore; timestamps use the offset form ('Y-m-d H:i:sP')
 * to round-trip cleanly through timestamptz, matching the rest of the package.
 */
final class PostgresAlertFiringStore implements AlertFiringStore
{
    public function __construct(private ConnectionInterface $db) {}

    public function record(
        string $alertRuleId,
        float $observedValue,
        int $threshold,
        int $windowSeconds,
        CarbonImmutable $firedAt,
        string $conditionType = 'count',
    ): AlertFiring {
        $id = $this->db->table('alert_firings')->insertGetId([
            'alert_rule_id' => $alertRuleId,
            'condition_type' => $conditionType,
            'observed_value' => $observedValue,
            'threshold' => $threshold,
            'window_seconds' => $windowSeconds,
            'fired_at' => $firedAt->format('Y-m-d H:i:sP'),
        ]);

        return new AlertFiring(
            id: $id,
            alertRuleId: $alertRuleId,
            conditionType: $conditionType,
            observedValue: $observedValue,
            threshold: $threshold,
            windowSeconds: $windowSeconds,
            firedAt: $firedAt,
        );
    }

    public function forRule(string $alertRuleId, int $limit = 100): array
    {
        $rows = $this->db->table('alert_firings')
            ->where('alert_rule_id', $alertRuleId)
            ->orderByDesc('fired_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return array_map($this->toDto(...), $rows->all());
    }

    public function recent(int $limit = 100): array
    {
        $rows = $this->db->table('alert_firings')
            ->orderByDesc('fired_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        return array_map($this->toDto(...), $rows->all());
    }

    private function toDto(object $row): AlertFiring
    {
        return new AlertFiring(
            id: (int) $row->id,
            alertRuleId: (string) $row->alert_rule_id,
            conditionType: (string) $row->condition_type,
            observedValue: (float) $row->observed_value,
            threshold: (int) $row->threshold,
            windowSeconds: (int) $row->window_seconds,
            firedAt: CarbonImmutable::parse((string) $row->fired_at),
        );
    }
}
