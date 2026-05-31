<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Query\FailureGroup;
use Argus\Query\JobFilter;
use Argus\Query\JobSummary;
use Argus\Query\TransitionRecord;

/**
 * Read side of the storage backend. Implemented by the same concrete store as
 * {@see TransitionStore} (e.g. PostgresTransitionStore), but kept a separate
 * interface so ingestion depends only on the write contract and a future
 * OpenSearch backend can be dropped in by implementing these three methods.
 *
 * Implementations receive only backend-agnostic {@see JobFilter} objects and
 * return DTOs, never raw rows. ALL backend-specific query construction lives in
 * the implementation; nothing above this seam emits SQL.
 */
interface TransitionQuery
{
    /**
     * Current-state rows matching every supplied filter criterion (AND semantics).
     * A filter matching nothing returns an empty array, never an error.
     *
     * @return list<JobSummary>
     */
    public function search(JobFilter $filter): array;

    /**
     * Total rows matching the filter (same predicates as search() minus
     * limit/offset). Used by threshold alerting.
     */
    public function count(JobFilter $filter): int;

    /**
     * Full ordered transition history for one job, ascending by sequence.
     * An unknown job_uuid returns an empty array.
     *
     * @return list<TransitionRecord>
     */
    public function history(string $jobUuid): array;

    /**
     * Failures within the filter (its time window and other criteria) grouped by
     * exception fingerprint, ordered by descending count.
     *
     * @return list<FailureGroup>
     */
    public function groupFailures(JobFilter $filter): array;
}
