<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Query\FilterBuilder;
use Argus\Query\JobSummary;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class PostgresTransitionQueryTest extends IntegrationTestCase
{
    private const A = '00000000-0000-4000-8000-00000000000a'; // tenant-1 failed fp-boom emails

    private const B = '00000000-0000-4000-8000-00000000000b'; // tenant-1 processed emails

    private const C = '00000000-0000-4000-8000-00000000000c'; // tenant-2 failed fp-boom default

    private const D = '00000000-0000-4000-8000-00000000000d'; // tenant-1 in-flight (processing)

    private const E = '00000000-0000-4000-8000-00000000000e'; // tenant-1 failed fp-other emails

    private function store(): PostgresTransitionStore
    {
        return new PostgresTransitionStore($this->db(), new PartitionManager($this->db()));
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedJobs();
    }

    private function seedJobs(): void
    {
        $store = $this->store();

        $store->record($this->failed(self::A, 'tenant-1', 'emails', 'fp-boom', '2026-05-10', ['request_id' => 'r-A']));
        $store->record($this->processed(self::B, 'tenant-1', 'emails', '2026-05-11', ['request_id' => 'r-B']));
        $store->record($this->failed(self::C, 'tenant-2', 'default', 'fp-boom', '2026-05-12', ['request_id' => 'r-C']));
        $store->record($this->inflight(self::D, 'tenant-1', 'default', '2026-05-13', ['request_id' => 'r-D']));
        $store->record($this->failed(self::E, 'tenant-1', 'emails', 'fp-other', '2026-05-20', ['request_id' => 'r-E']));
    }

    /** @return list<JobTransition> queued -> processing -> failed */
    private function failed(string $uuid, string $tenant, string $queue, string $fp, string $day, array $corr): array
    {
        $at = CarbonImmutable::parse($day.'T10:00:00+00:00');

        return [
            new JobTransition($uuid, 0, TransitionType::QUEUED, 'App\\Jobs\\X', $queue, $tenant, 0, $at, null, null, null, $corr),
            new JobTransition($uuid, 11, TransitionType::PROCESSING, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(1), null, null, null, []),
            new JobTransition($uuid, 23, TransitionType::FAILED, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(2), 50, $fp, 'boom', []),
        ];
    }

    /** @return list<JobTransition> queued -> processing -> processed */
    private function processed(string $uuid, string $tenant, string $queue, string $day, array $corr): array
    {
        $at = CarbonImmutable::parse($day.'T10:00:00+00:00');

        return [
            new JobTransition($uuid, 0, TransitionType::QUEUED, 'App\\Jobs\\X', $queue, $tenant, 0, $at, null, null, null, $corr),
            new JobTransition($uuid, 11, TransitionType::PROCESSING, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(1), null, null, null, []),
            new JobTransition($uuid, 22, TransitionType::PROCESSED, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(2), 40, null, null, []),
        ];
    }

    /** @return list<JobTransition> queued -> processing (no terminal) */
    private function inflight(string $uuid, string $tenant, string $queue, string $day, array $corr): array
    {
        $at = CarbonImmutable::parse($day.'T10:00:00+00:00');

        return [
            new JobTransition($uuid, 0, TransitionType::QUEUED, 'App\\Jobs\\X', $queue, $tenant, 0, $at, null, null, null, $corr),
            new JobTransition($uuid, 11, TransitionType::PROCESSING, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(1), null, null, null, []),
        ];
    }

    /** @param list<JobSummary> $results @return list<string> */
    private function uuids(array $results): array
    {
        $ids = array_map(static fn ($r) => $r->jobUuid, $results);
        sort($ids);

        return $ids;
    }

    #[Test]
    public function search_by_tenant_status_and_time_returns_exactly_the_matching_jobs(): void
    {
        $filter = FilterBuilder::make()
            ->tenant('tenant-1')
            ->status(TransitionType::FAILED)
            ->between(CarbonImmutable::parse('2026-05-10'), CarbonImmutable::parse('2026-05-21'))
            ->build();

        // A (failed, tenant-1) and E (failed, tenant-1) match. B processed, C tenant-2, D in-flight.
        $this->assertSame([self::A, self::E], $this->uuids($this->store()->search($filter)));
    }

    #[Test]
    public function search_by_correlation_id_finds_the_right_job(): void
    {
        $filter = FilterBuilder::make()->correlation('request_id', 'r-A')->build();

        $this->assertSame([self::A], $this->uuids($this->store()->search($filter)));
    }

    #[Test]
    public function combined_filters_are_anded_together(): void
    {
        $filter = FilterBuilder::make()
            ->tenant('tenant-1')
            ->queue('emails')
            ->status(TransitionType::FAILED)
            ->build();

        // Only A is tenant-1 AND emails AND failed (E is failed+emails+tenant-1 too -> include E).
        $this->assertSame([self::A, self::E], $this->uuids($this->store()->search($filter)));
    }

    #[Test]
    public function an_attempt_range_filters_correctly(): void
    {
        $filter = FilterBuilder::make()->attemptBetween(2, 5)->build();

        // All seeded jobs reach at most attempt 1, so none match.
        $this->assertSame([], $this->store()->search($filter));
    }

    #[Test]
    public function a_search_matching_nothing_returns_an_empty_array(): void
    {
        $filter = FilterBuilder::make()->tenant('tenant-does-not-exist')->build();

        $this->assertSame([], $this->store()->search($filter));
    }

    #[Test]
    public function in_flight_jobs_are_distinguishable_from_completed_ones(): void
    {
        $inflight = $this->store()->search(FilterBuilder::make()->status(TransitionType::PROCESSING)->build());
        $this->assertSame([self::D], $this->uuids($inflight));
        $this->assertTrue($inflight[0]->isInFlight());

        $completed = $this->store()->search(FilterBuilder::make()->status(TransitionType::FAILED)->tenant('tenant-2')->build());
        $this->assertSame([self::C], $this->uuids($completed));
        $this->assertFalse($completed[0]->isInFlight());
    }

    #[Test]
    public function history_returns_transitions_in_sequence_order(): void
    {
        $history = $this->store()->history(self::A);

        $this->assertCount(3, $history);
        $this->assertSame(
            [TransitionType::QUEUED, TransitionType::PROCESSING, TransitionType::FAILED],
            array_map(static fn ($r) => $r->transition, $history),
        );
        $this->assertSame([0, 11, 23], array_map(static fn ($r) => $r->sequence, $history));
    }

    #[Test]
    public function history_for_an_unknown_job_is_empty(): void
    {
        $this->assertSame([], $this->store()->history('00000000-0000-4000-8000-0000000000ff'));
    }

    #[Test]
    public function failure_grouping_collapses_same_fingerprint_and_counts_across_the_window(): void
    {
        $filter = FilterBuilder::make()
            ->between(CarbonImmutable::parse('2026-05-10'), CarbonImmutable::parse('2026-05-21'))
            ->build();

        $groups = $this->store()->groupFailures($filter);

        // fp-boom: A (tenant-1) + C (tenant-2) = 2; fp-other: E = 1. Ordered by count desc.
        $this->assertCount(2, $groups);
        $this->assertSame('fp-boom', $groups[0]->fingerprint);
        $this->assertSame(2, $groups[0]->count);
        $this->assertSame('fp-other', $groups[1]->fingerprint);
        $this->assertSame(1, $groups[1]->count);
    }

    #[Test]
    public function failure_grouping_respects_filter_criteria(): void
    {
        $filter = FilterBuilder::make()
            ->tenant('tenant-1')
            ->between(CarbonImmutable::parse('2026-05-10'), CarbonImmutable::parse('2026-05-21'))
            ->build();

        $groups = $this->store()->groupFailures($filter);

        // tenant-1 only: fp-boom (A) = 1, fp-other (E) = 1. C is tenant-2, excluded.
        $byFp = [];
        foreach ($groups as $g) {
            $byFp[$g->fingerprint] = $g->count;
        }
        $this->assertSame(['fp-boom' => 1, 'fp-other' => 1], $byFp);
    }
}
