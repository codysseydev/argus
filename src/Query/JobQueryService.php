<?php

declare(strict_types=1);

namespace Argus\Query;

use Argus\Contracts\TransitionQuery;
use Carbon\CarbonImmutable;

/**
 * The entrypoint the consuming application injects to read recorded job data.
 * It depends only on the backend-agnostic {@see TransitionQuery} contract, so the
 * app is decoupled from the storage backend.
 *
 * This package deliberately ships NO HTTP routes, controllers, auth, or UI. The
 * enterprise app owns its own RBAC/SSO/HTTP layer and calls this service. Every
 * method returns DTOs ({@see JobSummary}, {@see TransitionRecord},
 * {@see FailureGroup}), never raw rows, and never customer payload data.
 */
final readonly class JobQueryService
{
    public function __construct(private TransitionQuery $store) {}

    /**
     * Search current job state by any combination of filter criteria (ANDed).
     * Returns an empty list when nothing matches.
     *
     * @return list<JobSummary>
     */
    public function search(JobFilter $filter): array
    {
        return $this->store->search($filter);
    }

    /**
     * Total number of current-state rows matching the filter, ignoring its
     * limit/offset paging. This is the signal threshold alert rules compare
     * against, so it must reflect the full match set, not just one page.
     */
    public function count(JobFilter $filter): int
    {
        return $this->store->count($filter);
    }

    /**
     * The full ordered lifecycle of a single job, ascending by sequence. Empty
     * for an unknown job_uuid.
     *
     * @return list<TransitionRecord>
     */
    public function getHistory(string $jobUuid): array
    {
        return $this->store->history($jobUuid);
    }

    /**
     * Failures grouped by exception fingerprint within the filter's window and
     * criteria, most frequent first.
     *
     * @return list<FailureGroup>
     */
    public function groupFailures(JobFilter $filter): array
    {
        return $this->store->groupFailures($filter);
    }

    /**
     * Percentage (0-100) of jobs in the filter's scope and window that failed.
     */
    public function failureRate(JobFilter $filter): float
    {
        return $this->store->failureRate($filter);
    }

    /**
     * Count of jobs in the filter's scope still processing and dispatched at or
     * before $stuckBefore.
     */
    public function countStuck(JobFilter $filter, CarbonImmutable $stuckBefore): int
    {
        return $this->store->countStuck($filter, $stuckBefore);
    }

    /**
     * The $percentile (0-1) execution duration (ms) over matching jobs with a
     * recorded duration, or null when none do.
     */
    public function latencyPercentile(JobFilter $filter, float $percentile): ?float
    {
        return $this->store->latencyPercentile($filter, $percentile);
    }
}
