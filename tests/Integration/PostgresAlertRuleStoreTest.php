<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Alerting\AlertRule;
use Argus\Alerting\AlertState;
use Argus\Storage\Postgres\PostgresAlertRuleStore;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

/**
 * Exercises PostgresAlertRuleStore against real Postgres. The properties that
 * matter: new rules start clean (OK, no recorded evaluation); enabled() is the
 * evaluator work-list and excludes disabled rules; forSavedSearch() filters by
 * owner; update() rewrites configuration only; and recordEvaluation() persists
 * runtime state WITHOUT touching configuration columns.
 */
final class PostgresAlertRuleStoreTest extends IntegrationTestCase
{
    private const SEARCH_A = '00000000-0000-4000-8000-0000000002a1';

    private const SEARCH_B = '00000000-0000-4000-8000-0000000002b2';

    private function store(): PostgresAlertRuleStore
    {
        return new PostgresAlertRuleStore($this->db());
    }

    #[Test]
    public function create_starts_a_rule_in_ok_state_with_no_recorded_evaluation(): void
    {
        $rule = $this->store()->create(self::SEARCH_A, 'Too many failures', 100, 300, 600, ['slack', 'webhook'], true);

        $this->assertNotSame('', $rule->id);
        $this->assertSame(self::SEARCH_A, $rule->savedSearchId);
        $this->assertSame('Too many failures', $rule->name);
        $this->assertSame(100, $rule->threshold);
        $this->assertSame(300, $rule->windowSeconds);
        $this->assertSame(600, $rule->cooldownSeconds);
        $this->assertSame(['slack', 'webhook'], $rule->sinks);
        $this->assertTrue($rule->enabled);
        $this->assertSame(AlertState::OK, $rule->state);
        $this->assertNull($rule->lastNotifiedAt);
        $this->assertNull($rule->lastResultCount);
        $this->assertNull($rule->lastEvaluatedAt);
    }

    #[Test]
    public function find_returns_a_persisted_rule_and_null_for_an_unknown_id(): void
    {
        $created = $this->store()->create(self::SEARCH_A, 'Rule', 10, 60, 120, ['slack'], true);

        $found = $this->store()->find($created->id);

        $this->assertInstanceOf(AlertRule::class, $found);
        $this->assertSame($created->id, $found->id);
        $this->assertSame(['slack'], $found->sinks);
        $this->assertSame(AlertState::OK, $found->state);

        $this->assertNull($this->store()->find('00000000-0000-4000-8000-000000000fff'));
    }

    #[Test]
    public function all_returns_every_rule(): void
    {
        $this->store()->create(self::SEARCH_A, 'One', 10, 60, 120, ['slack'], true);
        $this->store()->create(self::SEARCH_B, 'Two', 20, 60, 120, ['webhook'], false);

        $this->assertCount(2, $this->store()->all());
    }

    #[Test]
    public function enabled_excludes_disabled_rules(): void
    {
        $on = $this->store()->create(self::SEARCH_A, 'On', 10, 60, 120, ['slack'], true);
        $this->store()->create(self::SEARCH_A, 'Off', 10, 60, 120, ['slack'], false);

        $enabled = $this->store()->enabled();

        $this->assertCount(1, $enabled);
        $this->assertSame($on->id, $enabled[0]->id);
        $this->assertTrue($enabled[0]->enabled);
    }

    #[Test]
    public function for_saved_search_filters_by_saved_search_id(): void
    {
        $a1 = $this->store()->create(self::SEARCH_A, 'A1', 10, 60, 120, ['slack'], true);
        $a2 = $this->store()->create(self::SEARCH_A, 'A2', 10, 60, 120, ['slack'], true);
        $this->store()->create(self::SEARCH_B, 'B1', 10, 60, 120, ['slack'], true);

        $forA = $this->store()->forSavedSearch(self::SEARCH_A);

        $this->assertCount(2, $forA);
        $ids = array_map(static fn (AlertRule $r): string => $r->id, $forA);
        $this->assertContains($a1->id, $ids);
        $this->assertContains($a2->id, $ids);
    }

    #[Test]
    public function update_changes_configuration_fields(): void
    {
        $rule = $this->store()->create(self::SEARCH_A, 'Old', 10, 60, 120, ['slack'], true);

        $updated = $this->store()->update($rule->id, 'New', 250, 900, 1800, ['webhook', 'pagerduty'], false);

        $this->assertSame($rule->id, $updated->id);
        $this->assertSame('New', $updated->name);
        $this->assertSame(250, $updated->threshold);
        $this->assertSame(900, $updated->windowSeconds);
        $this->assertSame(1800, $updated->cooldownSeconds);
        $this->assertSame(['webhook', 'pagerduty'], $updated->sinks);
        $this->assertFalse($updated->enabled);

        $reloaded = $this->store()->find($rule->id);
        $this->assertSame('New', $reloaded->name);
        $this->assertSame(250, $reloaded->threshold);
        $this->assertSame(['webhook', 'pagerduty'], $reloaded->sinks);
    }

    #[Test]
    public function record_evaluation_persists_runtime_state_without_altering_configuration(): void
    {
        $rule = $this->store()->create(self::SEARCH_A, 'Config preserved', 100, 300, 600, ['slack'], true);

        $now = CarbonImmutable::parse('2026-05-31T12:00:00+00:00');
        $decision = $rule->decide(250, $now); // 250 > 100 threshold, OK -> BREACHING, fires.

        $this->assertTrue($decision->shouldFire);
        $this->assertSame(AlertState::BREACHING, $decision->rule->state);

        $this->store()->recordEvaluation($decision->rule);

        $reloaded = $this->store()->find($rule->id);

        // Runtime state persisted.
        $this->assertSame(AlertState::BREACHING, $reloaded->state);
        $this->assertSame(250, $reloaded->lastResultCount);
        $this->assertNotNull($reloaded->lastNotifiedAt);
        $this->assertSame($now->getTimestamp(), $reloaded->lastNotifiedAt->getTimestamp());
        $this->assertNotNull($reloaded->lastEvaluatedAt);
        $this->assertSame($now->getTimestamp(), $reloaded->lastEvaluatedAt->getTimestamp());

        // Configuration untouched.
        $this->assertSame('Config preserved', $reloaded->name);
        $this->assertSame(100, $reloaded->threshold);
        $this->assertSame(300, $reloaded->windowSeconds);
        $this->assertSame(600, $reloaded->cooldownSeconds);
        $this->assertSame(['slack'], $reloaded->sinks);
        $this->assertTrue($reloaded->enabled);
    }

    #[Test]
    public function delete_removes_the_rule(): void
    {
        $rule = $this->store()->create(self::SEARCH_A, 'Doomed', 10, 60, 120, ['slack'], true);

        $this->store()->delete($rule->id);

        $this->assertNull($this->store()->find($rule->id));
        $this->assertCount(0, $this->store()->all());
    }
}
