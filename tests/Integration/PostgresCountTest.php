<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Query\FilterBuilder;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

/**
 * Exercises PostgresTransitionStore::count() against real Postgres. count() is
 * the input to threshold alerting, so the two properties that matter are that
 * it applies exactly the same predicates as search() and that it reports the
 * full match set rather than a single capped page.
 */
final class PostgresCountTest extends IntegrationTestCase
{
    private const A = '00000000-0000-4000-8000-00000000010a'; // tenant-1 failed emails

    private const B = '00000000-0000-4000-8000-00000000010b'; // tenant-1 processed emails

    private const C = '00000000-0000-4000-8000-00000000010c'; // tenant-2 failed default

    private const D = '00000000-0000-4000-8000-00000000010d'; // tenant-1 failed default

    private const E = '00000000-0000-4000-8000-00000000010e'; // tenant-1 failed emails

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

        $store->record($this->failed(self::A, 'tenant-1', 'emails', 'fp-boom', '2026-05-10'));
        $store->record($this->processed(self::B, 'tenant-1', 'emails', '2026-05-11'));
        $store->record($this->failed(self::C, 'tenant-2', 'default', 'fp-boom', '2026-05-12'));
        $store->record($this->failed(self::D, 'tenant-1', 'default', 'fp-boom', '2026-05-13'));
        $store->record($this->failed(self::E, 'tenant-1', 'emails', 'fp-other', '2026-05-20'));
    }

    /** @return list<JobTransition> queued -> processing -> failed */
    private function failed(string $uuid, string $tenant, string $queue, string $fp, string $day): array
    {
        $at = CarbonImmutable::parse($day.'T10:00:00+00:00');

        return [
            new JobTransition($uuid, 0, TransitionType::QUEUED, 'App\\Jobs\\X', $queue, $tenant, 0, $at, null, null, null, []),
            new JobTransition($uuid, 11, TransitionType::PROCESSING, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(1), null, null, null, []),
            new JobTransition($uuid, 23, TransitionType::FAILED, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(2), 50, $fp, 'boom', []),
        ];
    }

    /** @return list<JobTransition> queued -> processing -> processed */
    private function processed(string $uuid, string $tenant, string $queue, string $day): array
    {
        $at = CarbonImmutable::parse($day.'T10:00:00+00:00');

        return [
            new JobTransition($uuid, 0, TransitionType::QUEUED, 'App\\Jobs\\X', $queue, $tenant, 0, $at, null, null, null, []),
            new JobTransition($uuid, 11, TransitionType::PROCESSING, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(1), null, null, null, []),
            new JobTransition($uuid, 22, TransitionType::PROCESSED, 'App\\Jobs\\X', $queue, $tenant, 1, $at->addSeconds(2), 40, null, null, []),
        ];
    }

    #[Test]
    public function count_returns_the_number_of_rows_matching_tenant_and_status(): void
    {
        $filter = FilterBuilder::make()
            ->tenant('tenant-1')
            ->status(TransitionType::FAILED)
            ->build();

        // tenant-1 failed: A, D, E = 3. B is processed, C is tenant-2.
        $this->assertSame(3, $this->store()->count($filter));
    }

    #[Test]
    public function count_applies_the_same_predicates_as_search(): void
    {
        $filter = FilterBuilder::make()
            ->tenant('tenant-1')
            ->queue('emails')
            ->status(TransitionType::FAILED)
            ->build();

        // tenant-1 + emails + failed: A and E.
        $this->assertSame(2, $this->store()->count($filter));
        $this->assertCount(2, $this->store()->search($filter));
    }

    #[Test]
    public function count_matching_nothing_is_zero(): void
    {
        $filter = FilterBuilder::make()->tenant('tenant-does-not-exist')->build();

        $this->assertSame(0, $this->store()->count($filter));
    }

    #[Test]
    public function count_is_not_capped_by_the_filter_limit(): void
    {
        // limit(1) caps search() to a single page, but count() must report the
        // full match set the alert threshold is evaluated against.
        $filter = FilterBuilder::make()
            ->tenant('tenant-1')
            ->status(TransitionType::FAILED)
            ->limit(1)
            ->build();

        $this->assertCount(1, $this->store()->search($filter));
        $this->assertSame(3, $this->store()->count($filter));
    }
}
