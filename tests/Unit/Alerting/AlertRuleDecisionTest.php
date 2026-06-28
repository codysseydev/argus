<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Alerting;

use Argus\Alerting\AlertComparison;
use Argus\Alerting\AlertConditionType;
use Argus\Alerting\AlertRule;
use Argus\Alerting\AlertState;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AlertRuleDecisionTest extends TestCase
{
    #[Test]
    public function it_fires_when_the_count_exceeds_the_threshold_from_the_ok_state(): void
    {
        $now = CarbonImmutable::parse('2026-05-31 12:00:00');
        $rule = $this->rule(state: AlertState::OK, lastNotifiedAt: null);

        $decision = $rule->decide(11, $now);

        $this->assertTrue($decision->shouldFire);
        $this->assertSame(AlertState::BREACHING, $decision->rule->state);
        $this->assertTrue($now->equalTo($decision->rule->lastNotifiedAt));
        $this->assertSame(11, $decision->rule->lastResultCount);
        $this->assertTrue($now->equalTo($decision->rule->lastEvaluatedAt));
    }

    #[Test]
    public function it_does_not_fire_when_the_count_is_at_or_below_the_threshold(): void
    {
        $now = CarbonImmutable::parse('2026-05-31 12:00:00');
        $rule = $this->rule(state: AlertState::OK, lastNotifiedAt: null);

        $atThreshold = $rule->decide(10, $now);
        $belowThreshold = $rule->decide(3, $now);

        $this->assertFalse($atThreshold->shouldFire);
        $this->assertSame(AlertState::OK, $atThreshold->rule->state);
        $this->assertNull($atThreshold->rule->lastNotifiedAt);

        $this->assertFalse($belowThreshold->shouldFire);
        $this->assertSame(AlertState::OK, $belowThreshold->rule->state);
        $this->assertSame(3, $belowThreshold->rule->lastResultCount);
    }

    #[Test]
    public function it_does_not_fire_again_while_continuously_breaching(): void
    {
        $now = CarbonImmutable::parse('2026-05-31 12:05:00');
        $notifiedAt = CarbonImmutable::parse('2026-05-31 12:00:00');
        $rule = $this->rule(state: AlertState::BREACHING, lastNotifiedAt: $notifiedAt);

        $decision = $rule->decide(50, $now);

        $this->assertFalse($decision->shouldFire);
        $this->assertSame(AlertState::BREACHING, $decision->rule->state);
        $this->assertTrue($notifiedAt->equalTo($decision->rule->lastNotifiedAt));
        $this->assertSame(50, $decision->rule->lastResultCount);
        $this->assertTrue($now->equalTo($decision->rule->lastEvaluatedAt));
    }

    #[Test]
    public function it_fires_again_after_recovery_and_a_fresh_re_breach(): void
    {
        $start = CarbonImmutable::parse('2026-05-31 12:00:00');

        // First breach from OK fires and moves to BREACHING.
        $firstBreach = $this->rule(state: AlertState::OK, lastNotifiedAt: null)
            ->decide(20, $start);
        $this->assertTrue($firstBreach->shouldFire);
        $this->assertSame(AlertState::BREACHING, $firstBreach->rule->state);

        // Count recovers below threshold: back to OK, no fire.
        $recovered = $firstBreach->rule->decide(2, $start->addMinutes(5));
        $this->assertFalse($recovered->shouldFire);
        $this->assertSame(AlertState::OK, $recovered->rule->state);

        // A later re-breach is a new incident and fires again (cooldown elapsed).
        $reBreachAt = $start->addMinutes(30);
        $reBreach = $recovered->rule->decide(20, $reBreachAt);
        $this->assertTrue($reBreach->shouldFire);
        $this->assertSame(AlertState::BREACHING, $reBreach->rule->state);
        $this->assertTrue($reBreachAt->equalTo($reBreach->rule->lastNotifiedAt));
    }

    #[Test]
    public function the_cooldown_suppresses_an_ok_to_breaching_edge_until_it_has_elapsed(): void
    {
        // cooldown is 300s. Last notification was at 12:00:00.
        $notifiedAt = CarbonImmutable::parse('2026-05-31 12:00:00');
        $recoveredRule = $this->rule(
            state: AlertState::OK,
            lastNotifiedAt: $notifiedAt,
            cooldownSeconds: 300,
        );

        // Re-breach 200s later: inside cooldown, suppressed even though it is a
        // genuine OK -> BREACHING edge.
        $withinCooldown = $recoveredRule->decide(20, $notifiedAt->addSeconds(200));
        $this->assertFalse($withinCooldown->shouldFire);
        $this->assertSame(AlertState::BREACHING, $withinCooldown->rule->state);
        // lastNotifiedAt is unchanged because nothing was sent.
        $this->assertTrue($notifiedAt->equalTo($withinCooldown->rule->lastNotifiedAt));

        // Re-breach once the full cooldown has elapsed: a fresh OK -> BREACHING fires.
        $afterCooldownAt = $notifiedAt->addSeconds(300);
        $afterCooldown = $recoveredRule->decide(20, $afterCooldownAt);
        $this->assertTrue($afterCooldown->shouldFire);
        $this->assertSame(AlertState::BREACHING, $afterCooldown->rule->state);
        $this->assertTrue($afterCooldownAt->equalTo($afterCooldown->rule->lastNotifiedAt));
    }

    /**
     * @param  list<string>  $sinks
     */
    private function rule(
        AlertState $state,
        ?CarbonImmutable $lastNotifiedAt,
        int $threshold = 10,
        int $cooldownSeconds = 0,
        array $sinks = ['slack'],
    ): AlertRule {
        $createdAt = CarbonImmutable::parse('2026-05-31 00:00:00');

        return new AlertRule(
            id: 'rule-1',
            savedSearchId: 'search-1',
            name: 'Too many failures',
            threshold: $threshold,
            conditionType: AlertConditionType::COUNT,
            comparison: AlertComparison::GREATER_THAN,
            stuckSeconds: null,
            windowSeconds: 300,
            cooldownSeconds: $cooldownSeconds,
            sinks: $sinks,
            enabled: true,
            state: $state,
            lastNotifiedAt: $lastNotifiedAt,
            lastResultCount: null,
            lastEvaluatedAt: null,
            createdAt: $createdAt,
            updatedAt: $createdAt,
        );
    }
}
