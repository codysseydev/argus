<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Query;

use Argus\Contracts\TransitionQuery;
use Argus\Query\FailureGroup;
use Argus\Query\FilterBuilder;
use Argus\Query\JobFilter;
use Argus\Query\JobQueryService;
use Argus\Query\JobSummary;
use Argus\Query\TransitionRecord;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * A fake store that records the calls it received so we can assert the service
 * delegates verbatim and returns the DTOs unchanged.
 */
final class FakeTransitionQuery implements TransitionQuery
{
    public ?JobFilter $searchedWith = null;

    public ?string $historyOf = null;

    public ?JobFilter $groupedWith = null;

    /** @param list<JobSummary> $summaries @param list<TransitionRecord> $records @param list<FailureGroup> $groups */
    public function __construct(
        public array $summaries = [],
        public array $records = [],
        public array $groups = [],
    ) {}

    public function search(JobFilter $filter): array
    {
        $this->searchedWith = $filter;

        return $this->summaries;
    }

    public function history(string $jobUuid): array
    {
        $this->historyOf = $jobUuid;

        return $this->records;
    }

    public function groupFailures(JobFilter $filter): array
    {
        $this->groupedWith = $filter;

        return $this->groups;
    }
}

final class JobQueryServiceTest extends TestCase
{
    #[Test]
    public function search_delegates_to_the_store_and_returns_its_summaries(): void
    {
        $expected = [new JobSummary('u-1', 'X', 'q', null, 'failed', 1, null, null, null, 'fp')];
        $store = new FakeTransitionQuery(summaries: $expected);
        $filter = FilterBuilder::make()->tenant('t-1')->build();

        $result = (new JobQueryService($store))->search($filter);

        $this->assertSame($expected, $result);
        $this->assertSame($filter, $store->searchedWith);
    }

    #[Test]
    public function get_history_delegates_with_the_job_uuid(): void
    {
        $store = new FakeTransitionQuery(records: []);

        $result = (new JobQueryService($store))->getHistory('u-9');

        $this->assertSame([], $result);
        $this->assertSame('u-9', $store->historyOf);
    }

    #[Test]
    public function group_failures_delegates_to_the_store(): void
    {
        $store = new FakeTransitionQuery(groups: []);
        $filter = FilterBuilder::make()->build();

        (new JobQueryService($store))->groupFailures($filter);

        $this->assertSame($filter, $store->groupedWith);
    }
}
