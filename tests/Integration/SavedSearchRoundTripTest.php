<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Query\FilterBuilder;
use Argus\Query\FilterCodec;
use Argus\Query\JobQueryService;
use Argus\Query\JobSummary;
use Argus\SavedSearches\SavedSearchService;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresSavedSearchStore;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

/**
 * The guarantee that justifies persisting filters at all: a saved search re-runs
 * to the same result set as the inline filter it was created from. The transition
 * store is seeded exactly as PostgresTransitionQueryTest seeds it, an inline filter
 * is run directly, then the same filter is saved and re-run through
 * SavedSearchService::results(). The two job_uuid lists must match.
 */
final class SavedSearchRoundTripTest extends IntegrationTestCase
{
    private const A = '00000000-0000-4000-8000-00000000000a'; // tenant-1 failed fp-boom emails

    private const B = '00000000-0000-4000-8000-00000000000b'; // tenant-1 processed emails

    private const C = '00000000-0000-4000-8000-00000000000c'; // tenant-2 failed fp-boom default

    private const D = '00000000-0000-4000-8000-00000000000d'; // tenant-1 in-flight (processing)

    private const E = '00000000-0000-4000-8000-00000000000e'; // tenant-1 failed fp-other emails

    private PostgresTransitionStore $transitions;

    protected function setUp(): void
    {
        parent::setUp();
        $this->transitions = new PostgresTransitionStore($this->db(), new PartitionManager($this->db()));
        $this->seedJobs();
    }

    private function seedJobs(): void
    {
        $this->transitions->record($this->failed(self::A, 'tenant-1', 'emails', 'fp-boom', '2026-05-10', ['request_id' => 'r-A']));
        $this->transitions->record($this->processed(self::B, 'tenant-1', 'emails', '2026-05-11', ['request_id' => 'r-B']));
        $this->transitions->record($this->failed(self::C, 'tenant-2', 'default', 'fp-boom', '2026-05-12', ['request_id' => 'r-C']));
        $this->transitions->record($this->inflight(self::D, 'tenant-1', 'default', '2026-05-13', ['request_id' => 'r-D']));
        $this->transitions->record($this->failed(self::E, 'tenant-1', 'emails', 'fp-other', '2026-05-20', ['request_id' => 'r-E']));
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
    public function a_saved_search_re_runs_to_the_same_result_as_the_inline_filter(): void
    {
        $query = new JobQueryService($this->transitions);

        $filter = FilterBuilder::make()
            ->tenant('tenant-1')
            ->status(TransitionType::FAILED)
            ->between(CarbonImmutable::parse('2026-05-10'), CarbonImmutable::parse('2026-05-21'))
            ->build();

        $inline = $query->search($filter);

        $service = new SavedSearchService(
            new PostgresSavedSearchStore($this->db(), new FilterCodec),
            $query,
        );

        $saved = $service->create('failed tenant-1', $filter);
        $reRun = $service->results($saved->id);

        // A and E (failed, tenant-1, in window); both runs see the same jobs.
        $this->assertSame([self::A, self::E], $this->uuids($inline));
        $this->assertSame($this->uuids($inline), $this->uuids($reRun));
    }
}
