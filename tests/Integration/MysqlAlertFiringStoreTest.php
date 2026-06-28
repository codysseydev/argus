<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Mysql\MysqlAlertFiringStore;
use Argus\Tests\MysqlIntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

/**
 * Exercises MysqlAlertFiringStore against real MySQL. The firing log is
 * append-only: record() assigns an id and returns the row; forRule() and recent()
 * read most-recent-first, forRule() scoped to a single rule.
 */
final class MysqlAlertFiringStoreTest extends MysqlIntegrationTestCase
{
    private const RULE_A = '00000000-0000-4000-8000-0000000005a1';

    private const RULE_B = '00000000-0000-4000-8000-0000000005b2';

    private function store(): MysqlAlertFiringStore
    {
        return new MysqlAlertFiringStore($this->db());
    }

    #[Test]
    public function record_appends_a_firing_and_returns_it_with_an_id(): void
    {
        $at = CarbonImmutable::parse('2026-05-31T12:00:00+00:00');

        $firing = $this->store()->record(self::RULE_A, 42.0, 10, 3600, $at);

        $this->assertGreaterThan(0, $firing->id);
        $this->assertSame(self::RULE_A, $firing->alertRuleId);
        $this->assertSame(42.0, $firing->observedValue);
        $this->assertSame(10, $firing->threshold);
        $this->assertSame(3600, $firing->windowSeconds);
        $this->assertTrue($at->equalTo($firing->firedAt));
    }

    #[Test]
    public function for_rule_returns_only_that_rules_firings_most_recent_first(): void
    {
        $store = $this->store();
        $store->record(self::RULE_A, 1.0, 1, 60, CarbonImmutable::parse('2026-05-31T10:00:00+00:00'));
        $store->record(self::RULE_A, 2.0, 1, 60, CarbonImmutable::parse('2026-05-31T11:00:00+00:00'));
        $store->record(self::RULE_B, 9.0, 1, 60, CarbonImmutable::parse('2026-05-31T12:00:00+00:00'));

        $firings = $store->forRule(self::RULE_A);

        $this->assertCount(2, $firings);
        $this->assertSame(2.0, $firings[0]->observedValue);
        $this->assertSame(1.0, $firings[1]->observedValue);
    }

    #[Test]
    public function recent_returns_firings_across_rules_most_recent_first(): void
    {
        $store = $this->store();
        $store->record(self::RULE_A, 1.0, 1, 60, CarbonImmutable::parse('2026-05-31T10:00:00+00:00'));
        $store->record(self::RULE_B, 2.0, 1, 60, CarbonImmutable::parse('2026-05-31T11:00:00+00:00'));

        $firings = $store->recent();

        $this->assertCount(2, $firings);
        $this->assertSame(2.0, $firings[0]->observedValue);
        $this->assertSame(1.0, $firings[1]->observedValue);
    }

    #[Test]
    public function recent_respects_the_limit(): void
    {
        $store = $this->store();
        $store->record(self::RULE_A, 1.0, 1, 60, CarbonImmutable::parse('2026-05-31T10:00:00+00:00'));
        $store->record(self::RULE_A, 2.0, 1, 60, CarbonImmutable::parse('2026-05-31T11:00:00+00:00'));
        $store->record(self::RULE_A, 3.0, 1, 60, CarbonImmutable::parse('2026-05-31T12:00:00+00:00'));

        $this->assertCount(2, $store->recent(2));
    }
}
