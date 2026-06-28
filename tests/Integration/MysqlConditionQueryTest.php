<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Query\FilterBuilder;
use Argus\Query\JobFilter;
use Argus\Storage\Mysql\MysqlPartitionManager;
use Argus\Storage\Mysql\MysqlTransitionStore;
use Argus\Support\TransitionType;
use Argus\Tests\MysqlIntegrationTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;

/**
 * Exercises the alert-condition measurements (failure rate, stuck count, latency
 * percentile) of MysqlTransitionStore against real MySQL.
 */
final class MysqlConditionQueryTest extends MysqlIntegrationTestCase
{
    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-05-31T12:00:00+00:00');
    }

    private function store(): MysqlTransitionStore
    {
        return new MysqlTransitionStore($this->db(), new MysqlPartitionManager($this->db()));
    }

    /** @param array<string, mixed> $overrides */
    private function insertState(array $overrides = []): void
    {
        $this->db()->table('job_state')->insert(array_merge([
            'job_uuid' => Str::uuid()->toString(),
            'job_class' => 'App\\Jobs\\Send',
            'queue' => 'emails',
            'tenant_id' => null,
            'status' => TransitionType::PROCESSED->value,
            'attempts' => 1,
            'dispatched_at' => $this->now->subMinutes(10)->format('Y-m-d H:i:s'),
            'finished_at' => $this->now->subMinutes(9)->format('Y-m-d H:i:s'),
            'duration_ms' => null,
            'exception_fp' => null,
            'last_sequence' => 1,
        ], $overrides));
    }

    private function windowed(): JobFilter
    {
        return FilterBuilder::make()
            ->queue('emails')
            ->between($this->now->subHour(), $this->now)
            ->build();
    }

    #[Test]
    public function failure_rate_is_the_percentage_of_matching_jobs_that_failed(): void
    {
        $this->insertState(['status' => TransitionType::PROCESSED->value]);
        $this->insertState(['status' => TransitionType::PROCESSED->value]);
        $this->insertState(['status' => TransitionType::PROCESSED->value]);
        $this->insertState(['status' => TransitionType::FAILED->value]);

        $this->assertSame(25.0, $this->store()->failureRate($this->windowed()));
    }

    #[Test]
    public function failure_rate_is_zero_when_nothing_matches(): void
    {
        $this->assertSame(0.0, $this->store()->failureRate($this->windowed()));
    }

    #[Test]
    public function count_stuck_counts_only_unfinished_processing_jobs_older_than_the_cutoff(): void
    {
        // Stuck: processing, unfinished, dispatched 2h ago.
        $this->insertState([
            'status' => TransitionType::PROCESSING->value,
            'finished_at' => null,
            'dispatched_at' => $this->now->subHours(2)->format('Y-m-d H:i:s'),
        ]);
        // Fresh processing job — not stuck yet.
        $this->insertState([
            'status' => TransitionType::PROCESSING->value,
            'finished_at' => null,
            'dispatched_at' => $this->now->subMinute()->format('Y-m-d H:i:s'),
        ]);
        // Finished job — never stuck.
        $this->insertState(['status' => TransitionType::PROCESSED->value]);

        $stuckBefore = $this->now->subMinutes(15);

        $this->assertSame(1, $this->store()->countStuck($this->windowed(), $stuckBefore));
    }

    #[Test]
    public function latency_percentile_returns_the_nearest_rank_duration(): void
    {
        foreach (range(10, 100, 10) as $ms) {
            $this->insertState(['status' => TransitionType::PROCESSED->value, 'duration_ms' => $ms]);
        }

        $this->assertSame(100.0, $this->store()->latencyPercentile($this->windowed(), 0.95));
    }

    #[Test]
    public function latency_percentile_is_null_without_duration_data(): void
    {
        $this->insertState(['duration_ms' => null]);

        $this->assertNull($this->store()->latencyPercentile($this->windowed(), 0.95));
    }
}
