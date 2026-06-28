<?php

declare(strict_types=1);

namespace Argus\Alerting;

use Argus\Contracts\AlertFiringStore;
use Argus\Contracts\AlertRuleStore;
use Argus\Contracts\SavedSearchStore;
use Argus\Query\JobFilter;
use Argus\Query\JobQueryService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The periodic engine behind saved-search threshold alerts. One {@see run()} is
 * one evaluation pass over every enabled rule; the scheduler drives it via
 * {@see EvaluateAlertsCommand}.
 *
 * For each rule the evaluator re-runs the saved search's filter over the rule's
 * rolling window, counts the matches, and lets the pure {@see AlertRule::decide()}
 * state machine work out whether this is a fresh OK -> BREACHING edge worth
 * paging on. The evaluator owns side effects the rule deliberately does not:
 * persisting the new state via {@see AlertRuleStore::recordEvaluation()} and
 * dispatching delivery.
 *
 * Two non-blocking guarantees are baked in here, both about isolation:
 *
 *  - Per rule: the body is wrapped in try/catch(Throwable). A single broken rule
 *    (a deleted saved search, a malformed filter, a transient query error) is
 *    logged and skipped so it cannot stall the rest of the work-list.
 *  - Per pass: the evaluator NEVER calls a sink. It only dispatches
 *    {@see DeliverAlertJob}s onto the queue, so counting stays cheap and a down
 *    or slow sink can never block the loop or delay the next rule.
 *
 * Time comes from an injected {@see ClockInterface} rather than CarbonImmutable::now()
 * so a run is deterministic under test: the same clock drives the window
 * boundaries, the cooldown comparison inside decide(), and the notification's
 * observedAt, keeping all three consistent within a single pass.
 */
final readonly class AlertEvaluator
{
    public function __construct(
        private AlertRuleStore $rules,
        private SavedSearchStore $searches,
        private JobQueryService $query,
        private Dispatcher $bus,
        private LoggerInterface $logger,
        private ClockInterface $clock,
        private AlertFiringStore $firings,
    ) {}

    public function run(): void
    {
        $now = CarbonImmutable::instance($this->clock->now());

        foreach ($this->rules->enabled() as $rule) {
            try {
                $this->evaluate($rule, $now);
            } catch (Throwable $e) {
                // One bad rule must not stall the rest. Log and move on; the next
                // pass re-evaluates it from its last persisted state.
                $this->logger->error('Argus alert rule evaluation failed.', [
                    'rule_id' => $rule->id,
                    'exception' => $e,
                ]);
            }
        }
    }

    private function evaluate(AlertRule $rule, CarbonImmutable $now): void
    {
        $saved = $this->searches->find($rule->savedSearchId);

        if ($saved === null) {
            // The rule outlived its saved search. Nothing to count against, so
            // skip it rather than guess at a filter.
            $this->logger->warning('Argus alert rule references an unknown saved search.', [
                'rule_id' => $rule->id,
                'saved_search_id' => $rule->savedSearchId,
            ]);

            return;
        }

        $filter = $saved->filter->withWindow($now->subSeconds($rule->windowSeconds), $now);
        $observed = $this->measure($rule, $filter, $now);

        $decision = $rule->decide($observed, $now);
        $this->rules->recordEvaluation($decision->rule);

        if (! $decision->shouldFire) {
            return;
        }

        // Append the breach to the firing log before fanning out delivery, so the
        // incident is recorded even if every sink is down.
        $this->firings->record($rule->id, $observed, $rule->threshold, $rule->windowSeconds, $now, $rule->conditionType->value);

        // Fan the fired alert out to every configured sink as an independent,
        // independently-retried delivery job. Dispatch only; never deliver here.
        foreach ($rule->sinks as $sinkName) {
            $this->bus->dispatch(new DeliverAlertJob(
                new AlertNotification(
                    ruleId: $rule->id,
                    ruleName: $rule->name,
                    savedSearchId: $saved->id,
                    savedSearchName: $saved->name,
                    threshold: $rule->threshold,
                    count: (int) round($observed),
                    windowSeconds: $rule->windowSeconds,
                    observedAt: $now,
                    observedValue: $observed,
                    conditionType: $rule->conditionType->value,
                ),
                $sinkName,
            ));
        }
    }

    /**
     * Take the rule's condition-specific measurement over the windowed filter.
     * STUCK_COUNT ignores the window (staleness is absolute) and uses stuckSeconds,
     * falling back to the rule's window when unset.
     */
    private function measure(AlertRule $rule, JobFilter $filter, CarbonImmutable $now): float
    {
        return match ($rule->conditionType) {
            AlertConditionType::COUNT => (float) $this->query->count($filter),
            AlertConditionType::FAILURE_RATE => $this->query->failureRate($filter),
            AlertConditionType::STUCK_COUNT => (float) $this->query->countStuck(
                $filter,
                $now->subSeconds($rule->stuckSeconds ?? $rule->windowSeconds),
            ),
            AlertConditionType::LATENCY_P95 => $this->query->latencyPercentile($filter, 0.95) ?? 0.0,
        };
    }
}
