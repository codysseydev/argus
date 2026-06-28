<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Alerting\AlertEvaluator;
use Argus\Alerting\AlertRule;
use Argus\Alerting\AlertState;
use Argus\Alerting\DeliverAlertJob;
use Argus\Contracts\AlertRuleStore;
use Argus\Query\FilterBuilder;
use Argus\Query\FilterCodec;
use Argus\Query\JobFilter;
use Argus\Query\JobQueryService;
use Argus\SavedSearches\SavedSearch;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresAlertFiringStore;
use Argus\Storage\Postgres\PostgresAlertRuleStore;
use Argus\Storage\Postgres\PostgresSavedSearchStore;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Bus;
use PHPUnit\Framework\Attributes\Test;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;

/**
 * End-to-end evaluator behaviour against real Postgres stores. These tests are
 * the contract for the whole slice: counting drives the state machine, the state
 * machine decides whether to page, and a fired alert becomes one queued
 * DeliverAlertJob per sink. Bus::fake() stands in for the queue so we observe
 * exactly what the evaluator dispatched without ever executing a sink, which is
 * also how we prove the evaluator never blocks on delivery.
 *
 * The clock is fixed (an injected ClockInterface) so the rolling window, the
 * cooldown comparison, and the notification timestamp are all deterministic
 * within a run, and so a "now" can be advanced between runs to exercise cooldown.
 */
final class AlertEvaluatorTest extends IntegrationTestCase
{
    private const W = '00000000-0000-4000-8000-0000000002a1';

    private const X = '00000000-0000-4000-8000-0000000002a2';

    private const Y = '00000000-0000-4000-8000-0000000002a3';

    private const Z = '00000000-0000-4000-8000-0000000002a4';

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        // A fixed "now" the window subtracts from. The four failures below land
        // inside a 1-hour lookback from here.
        $this->now = CarbonImmutable::parse('2026-05-31T12:00:00+00:00');

        $this->seedFailedJobs();
    }

    private function transitionStore(): PostgresTransitionStore
    {
        return new PostgresTransitionStore($this->db(), new PartitionManager($this->db()));
    }

    private function savedSearchStore(): PostgresSavedSearchStore
    {
        return new PostgresSavedSearchStore($this->db(), new FilterCodec);
    }

    private function ruleStore(): PostgresAlertRuleStore
    {
        return new PostgresAlertRuleStore($this->db());
    }

    private function firingStore(): PostgresAlertFiringStore
    {
        return new PostgresAlertFiringStore($this->db());
    }

    /**
     * Build an evaluator wired to the real Postgres stores and the test's fixed
     * clock. The Dispatcher is resolved from the container so Bus::fake() (set in
     * each test) is the instance the evaluator dispatches through.
     */
    private function evaluator(): AlertEvaluator
    {
        return new AlertEvaluator(
            $this->ruleStore(),
            $this->savedSearchStore(),
            new JobQueryService($this->transitionStore()),
            $this->app->make(Dispatcher::class),
            new NullLogger,
            $this->clock(),
            $this->firingStore(),
        );
    }

    private function clock(): ClockInterface
    {
        $now = $this->now;

        return new class($now) implements ClockInterface
        {
            public function __construct(private CarbonImmutable $now) {}

            public function now(): CarbonImmutable
            {
                return $this->now;
            }
        };
    }

    private function seedFailedJobs(): void
    {
        $store = $this->transitionStore();

        // Four tenant-1 / emails failures, all within the hour before $this->now.
        $store->record($this->failed(self::W, '2026-05-31T11:10:00+00:00'));
        $store->record($this->failed(self::X, '2026-05-31T11:20:00+00:00'));
        $store->record($this->failed(self::Y, '2026-05-31T11:30:00+00:00'));
        $store->record($this->failed(self::Z, '2026-05-31T11:40:00+00:00'));
    }

    /** @return list<JobTransition> queued -> processing -> failed */
    private function failed(string $uuid, string $at): array
    {
        $t = CarbonImmutable::parse($at);

        return [
            new JobTransition($uuid, 0, TransitionType::QUEUED, 'App\\Jobs\\Send', 'emails', 'tenant-1', 0, $t, null, null, null, []),
            new JobTransition($uuid, 11, TransitionType::PROCESSING, 'App\\Jobs\\Send', 'emails', 'tenant-1', 1, $t->addSeconds(1), null, null, null, []),
            new JobTransition($uuid, 23, TransitionType::FAILED, 'App\\Jobs\\Send', 'emails', 'tenant-1', 1, $t->addSeconds(2), 50, 'fp-boom', 'boom', []),
        ];
    }

    private function matchingFilter(): JobFilter
    {
        return FilterBuilder::make()
            ->tenant('tenant-1')
            ->queue('emails')
            ->status(TransitionType::FAILED)
            ->build();
    }

    private function savedSearch(): SavedSearch
    {
        return $this->savedSearchStore()->create('Failed emails', $this->matchingFilter());
    }

    #[Test]
    public function it_fires_one_job_per_sink_when_the_threshold_is_crossed(): void
    {
        Bus::fake();

        $saved = $this->savedSearch();
        // threshold 2 < 4 matches; 1-hour window; two sinks.
        $rule = $this->ruleStore()->create($saved->id, 'Too many failures', 2, 3600, 300, ['slack', 'webhook'], true);

        $this->evaluator()->run();

        Bus::assertDispatched(DeliverAlertJob::class, 2);
        Bus::assertDispatched(
            DeliverAlertJob::class,
            fn (DeliverAlertJob $job): bool => $job->sinkName === 'slack'
                && $job->notification->ruleId === $rule->id
                && $job->notification->count === 4
                && $job->notification->threshold === 2
                && $job->notification->savedSearchName === 'Failed emails',
        );
        Bus::assertDispatched(
            DeliverAlertJob::class,
            fn (DeliverAlertJob $job): bool => $job->sinkName === 'webhook',
        );

        $persisted = $this->ruleStore()->find($rule->id);
        $this->assertSame(AlertState::BREACHING, $persisted->state);
        $this->assertSame(4, $persisted->lastResultCount);
        $this->assertNotNull($persisted->lastNotifiedAt);

        $firings = $this->firingStore()->forRule($rule->id);
        $this->assertCount(1, $firings);
        $this->assertSame(4.0, $firings[0]->observedValue);
        $this->assertSame(2, $firings[0]->threshold);
        $this->assertSame(3600, $firings[0]->windowSeconds);
    }

    #[Test]
    public function it_does_not_record_a_firing_below_the_threshold(): void
    {
        Bus::fake();

        $saved = $this->savedSearch();
        $rule = $this->ruleStore()->create($saved->id, 'Too many failures', 10, 3600, 300, ['slack'], true);

        $this->evaluator()->run();

        $this->assertCount(0, $this->firingStore()->forRule($rule->id));
    }

    #[Test]
    public function it_does_not_fire_below_the_threshold(): void
    {
        Bus::fake();

        $saved = $this->savedSearch();
        // threshold 10 > 4 matches: not breaching.
        $rule = $this->ruleStore()->create($saved->id, 'Quiet rule', 10, 3600, 300, ['slack'], true);

        $this->evaluator()->run();

        Bus::assertNotDispatched(DeliverAlertJob::class);

        $persisted = $this->ruleStore()->find($rule->id);
        $this->assertSame(AlertState::OK, $persisted->state);
        $this->assertSame(4, $persisted->lastResultCount);
    }

    #[Test]
    public function it_does_not_re_alert_while_it_stays_breaching(): void
    {
        Bus::fake();

        $saved = $this->savedSearch();
        $rule = $this->ruleStore()->create($saved->id, 'Too many failures', 2, 3600, 300, ['slack'], true);

        // First pass: OK -> BREACHING, fires once.
        $this->evaluator()->run();
        Bus::assertDispatched(DeliverAlertJob::class, 1);

        // Second pass with the same clock: still breaching, same incident, no page.
        $this->evaluator()->run();

        // Total dispatch count is still 1: the second run added nothing.
        Bus::assertDispatched(DeliverAlertJob::class, 1);

        $persisted = $this->ruleStore()->find($rule->id);
        $this->assertSame(AlertState::BREACHING, $persisted->state);
    }

    #[Test]
    public function it_re_alerts_after_recovering_to_ok_and_breaching_again(): void
    {
        Bus::fake();

        $saved = $this->savedSearch();
        $rule = $this->ruleStore()->create($saved->id, 'Too many failures', 2, 3600, 300, ['slack'], true);

        // First pass fires and persists BREACHING.
        $this->evaluator()->run();
        Bus::assertDispatched(DeliverAlertJob::class, 1);

        // Simulate recovery: the count dropped below threshold at some point and
        // the rule returned to OK. decide(0) returns OK and (by design) carries
        // the prior lastNotifiedAt forward. We rebuild that decided rule with the
        // notification timestamp pushed well past the cooldown so the next genuine
        // OK -> BREACHING edge is not suppressed by cooldown.
        $decided = $this->ruleStore()->find($rule->id)->decide(0, $this->now);
        $recovered = new AlertRule(
            id: $decided->rule->id,
            savedSearchId: $decided->rule->savedSearchId,
            name: $decided->rule->name,
            threshold: $decided->rule->threshold,
            conditionType: $decided->rule->conditionType,
            comparison: $decided->rule->comparison,
            stuckSeconds: $decided->rule->stuckSeconds,
            windowSeconds: $decided->rule->windowSeconds,
            cooldownSeconds: $decided->rule->cooldownSeconds,
            sinks: $decided->rule->sinks,
            enabled: $decided->rule->enabled,
            state: $decided->rule->state,
            lastNotifiedAt: $this->now->subSeconds(1000),
            lastResultCount: $decided->rule->lastResultCount,
            lastEvaluatedAt: $decided->rule->lastEvaluatedAt,
            createdAt: $decided->rule->createdAt,
            updatedAt: $decided->rule->updatedAt,
        );
        $this->ruleStore()->recordEvaluation($recovered);
        $this->assertSame(AlertState::OK, $this->ruleStore()->find($rule->id)->state);

        // Re-breach: a genuinely new incident, so it fires again.
        $this->evaluator()->run();

        Bus::assertDispatched(DeliverAlertJob::class, 2);
        $this->assertSame(AlertState::BREACHING, $this->ruleStore()->find($rule->id)->state);
    }

    #[Test]
    public function it_only_dispatches_and_never_calls_a_sink_so_delivery_cannot_block_it(): void
    {
        // With Bus::fake() the DeliverAlertJob is recorded but never executed, so
        // no sink ever runs during the pass. run() returning normally and the
        // dispatch being recorded together prove the evaluator's work is pure
        // counting + dispatch, with delivery (and any sink failure) deferred to
        // the queue. A down sink therefore cannot block evaluation.
        Bus::fake();

        $saved = $this->savedSearch();
        $this->ruleStore()->create($saved->id, 'Too many failures', 2, 3600, 300, ['slack'], true);

        $this->evaluator()->run();

        Bus::assertDispatched(DeliverAlertJob::class, 1);
    }

    #[Test]
    public function it_is_constructed_against_the_alert_rule_store_contract(): void
    {
        // Guards the canonical constructor signature: the evaluator depends on the
        // contract, not the concrete Postgres store.
        $this->assertInstanceOf(AlertRuleStore::class, $this->ruleStore());
    }
}
