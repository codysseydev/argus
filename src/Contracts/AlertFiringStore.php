<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Alerting\AlertFiring;
use Carbon\CarbonImmutable;

/**
 * Persistence seam for the append-only alert firing log. Like every store in the
 * package this is a contract first: the evaluator records through it and the
 * management surface reads through it, so a backend can be swapped without
 * touching alerting logic.
 *
 * The log is write-once: a firing is recorded and never mutated. Reads are always
 * most-recent-first so the newest incident is at the top.
 */
interface AlertFiringStore
{
    /**
     * Append one firing for a rule and return it with its assigned id.
     */
    public function record(
        string $alertRuleId,
        float $observedValue,
        int $threshold,
        int $windowSeconds,
        CarbonImmutable $firedAt,
        string $conditionType = 'count',
    ): AlertFiring;

    /**
     * The firing history for one rule, most recent first.
     *
     * @return list<AlertFiring>
     */
    public function forRule(string $alertRuleId, int $limit = 100): array;

    /**
     * The most recent firings across every rule, most recent first.
     *
     * @return list<AlertFiring>
     */
    public function recent(int $limit = 100): array;
}
