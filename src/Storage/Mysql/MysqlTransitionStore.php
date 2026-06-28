<?php

declare(strict_types=1);

namespace Argus\Storage\Mysql;

use Argus\Contracts\TransitionQuery;
use Argus\Contracts\TransitionStore;
use Argus\Query\FailureGroup;
use Argus\Query\JobFilter;
use Argus\Query\JobSummary;
use Argus\Query\TransitionRecord;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

final class MysqlTransitionStore implements TransitionQuery, TransitionStore
{
    public function __construct(
        private ConnectionInterface $db,
        private MysqlPartitionManager $partitions,
    ) {}

    public function record(iterable $transitions): void
    {
        $list = is_array($transitions) ? $transitions : iterator_to_array($transitions);
        if ($list === []) {
            return;
        }

        $days = [];
        foreach ($list as $transition) {
            $days[$transition->occurredAt->format('Ymd')] = $transition->occurredAt;
        }
        foreach ($days as $day) {
            $this->partitions->ensurePartition($day);
        }

        $this->db->transaction(function () use ($list) {
            foreach ($list as $transition) {
                $this->insertTransition($transition);
                $this->upsertState($transition);
                $this->upsertCorrelation($transition);
            }
        });
    }

    private function insertTransition(JobTransition $t): void
    {
        // INSERT IGNORE is MySQL's idempotent insert: duplicate PK is silently skipped.
        $this->db->statement(
            'INSERT IGNORE INTO job_transitions
                (job_uuid, sequence, transition, attempt, occurred_at, duration_ms, exception_fp, exception_msg)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $t->jobUuid,
                $t->sequence,
                $t->transition->value,
                $t->attempt,
                $this->ts($t->occurredAt),
                $t->durationMs,
                $t->exceptionFingerprint,
                $t->exceptionMessage,
            ],
        );
    }

    private function upsertState(JobTransition $t): void
    {
        $dispatchedAt = $t->transition->value === 'queued' ? $this->ts($t->occurredAt) : null;
        $finishedAt = $t->isTerminal() ? $this->ts($t->occurredAt) : null;

        // MySQL ON DUPLICATE KEY UPDATE cannot have a WHERE clause, so the sequence
        // guard uses IF(new >= old, new_val, old_val) to prevent regressions.
        // COALESCE semantics preserve the first non-null value for immutable columns
        // (dispatched_at, tenant_id) and for nullable columns we only fill in once.
        $this->db->statement(
            'INSERT INTO job_state
                (job_uuid, job_class, queue, tenant_id, status, attempts, dispatched_at, finished_at, duration_ms, exception_fp, last_sequence)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                status = IF(VALUES(last_sequence) >= last_sequence, VALUES(status), status),
                queue = IF(VALUES(last_sequence) >= last_sequence, VALUES(queue), queue),
                attempts = GREATEST(attempts, VALUES(attempts)),
                tenant_id = COALESCE(VALUES(tenant_id), tenant_id),
                dispatched_at = COALESCE(dispatched_at, VALUES(dispatched_at)),
                finished_at = COALESCE(VALUES(finished_at), finished_at),
                duration_ms = COALESCE(VALUES(duration_ms), duration_ms),
                exception_fp = COALESCE(VALUES(exception_fp), exception_fp),
                last_sequence = IF(VALUES(last_sequence) >= last_sequence, VALUES(last_sequence), last_sequence)',
            [
                $t->jobUuid,
                $t->jobClass,
                $t->queue,
                $t->tenantId,
                $t->transition->value,
                $t->attempt,
                $dispatchedAt,
                $finishedAt,
                $t->durationMs,
                $t->exceptionFingerprint,
                $t->sequence,
            ],
        );
    }

    private function upsertCorrelation(JobTransition $t): void
    {
        foreach ($t->correlationIds as $key => $value) {
            $this->db->statement(
                'INSERT IGNORE INTO job_correlation (job_uuid, `key`, `value`) VALUES (?, ?, ?)',
                [$t->jobUuid, (string) $key, (string) $value],
            );
        }
    }

    public function search(JobFilter $filter): array
    {
        $query = $this->db->table('job_state');
        $this->applyStateFilters($query, $filter);

        $rows = $query
            ->orderByDesc('dispatched_at')
            ->limit($filter->limit)
            ->offset($filter->offset)
            ->get();

        return array_map($this->toSummary(...), $rows->all());
    }

    public function count(JobFilter $filter): int
    {
        $query = $this->db->table('job_state');
        $this->applyStateFilters($query, $filter);

        return (int) $query->count();
    }

    /**
     * The shared WHERE predicates over job_state, ANDed together. Extracted so
     * search() and count() match exactly the same rows; only paging/ordering,
     * which count() must ignore, differ between the two callers.
     */
    private function applyStateFilters(Builder $query, JobFilter $filter): void
    {
        if ($filter->jobClass !== null) {
            $query->where('job_class', $filter->jobClass);
        }
        if ($filter->queue !== null) {
            $query->where('queue', $filter->queue);
        }
        if ($filter->tenantId !== null) {
            $query->where('tenant_id', $filter->tenantId);
        }
        if ($filter->status !== null) {
            $query->where('status', $filter->status->value);
        }
        if ($filter->attemptMin !== null) {
            $query->where('attempts', '>=', $filter->attemptMin);
        }
        if ($filter->attemptMax !== null) {
            $query->where('attempts', '<=', $filter->attemptMax);
        }
        if ($filter->since !== null) {
            $query->where('dispatched_at', '>=', $this->ts($filter->since));
        }
        if ($filter->until !== null) {
            $query->where('dispatched_at', '<=', $this->ts($filter->until));
        }
        if ($filter->hasCorrelation()) {
            $query->whereExists(function (Builder $sub) use ($filter) {
                $sub->selectRaw('1')
                    ->from('job_correlation')
                    ->whereColumn('job_correlation.job_uuid', 'job_state.job_uuid')
                    ->where('key', $filter->correlationKey)
                    ->where('value', $filter->correlationValue);
            });
        }
    }

    public function failureRate(JobFilter $filter): float
    {
        $base = $this->db->table('job_state');
        $this->applyScopeFilters($base, $filter);
        $this->applyWindow($base, $filter);

        $total = (int) (clone $base)->count();

        if ($total === 0) {
            return 0.0;
        }

        $failed = (int) (clone $base)->where('status', TransitionType::FAILED->value)->count();

        return round($failed / $total * 100, 2);
    }

    public function countStuck(JobFilter $filter, CarbonImmutable $stuckBefore): int
    {
        $query = $this->db->table('job_state');
        $this->applyScopeFilters($query, $filter);

        return (int) $query
            ->where('status', TransitionType::PROCESSING->value)
            ->whereNull('finished_at')
            ->where('dispatched_at', '<=', $this->ts($stuckBefore))
            ->count();
    }

    public function latencyPercentile(JobFilter $filter, float $percentile): ?float
    {
        $base = $this->db->table('job_state');
        $this->applyScopeFilters($base, $filter);
        $this->applyWindow($base, $filter);
        $base->whereNotNull('duration_ms');

        $ranked = (clone $base)->selectRaw(
            'duration_ms, ROW_NUMBER() OVER (ORDER BY duration_ms) AS rn, COUNT(*) OVER () AS cnt',
        );

        $row = $this->db->query()
            ->fromSub($ranked, 'x')
            ->selectRaw('MAX(CASE WHEN rn <= CEIL(? * cnt) THEN duration_ms END) AS p', [$percentile])
            ->first();

        return $row !== null && $row->p !== null ? (float) $row->p : null;
    }

    /**
     * Scope predicates only (class/queue/tenant/correlation) — no status, no
     * window, no attempts. The measurement methods layer their own status/window
     * on top so they can deliberately ignore the filter's own status (failure
     * rate) or window (stuck count).
     */
    private function applyScopeFilters(Builder $query, JobFilter $filter): void
    {
        if ($filter->jobClass !== null) {
            $query->where('job_class', $filter->jobClass);
        }
        if ($filter->queue !== null) {
            $query->where('queue', $filter->queue);
        }
        if ($filter->tenantId !== null) {
            $query->where('tenant_id', $filter->tenantId);
        }
        if ($filter->hasCorrelation()) {
            $query->whereExists(function (Builder $sub) use ($filter) {
                $sub->selectRaw('1')
                    ->from('job_correlation')
                    ->whereColumn('job_correlation.job_uuid', 'job_state.job_uuid')
                    ->where('key', $filter->correlationKey)
                    ->where('value', $filter->correlationValue);
            });
        }
    }

    private function applyWindow(Builder $query, JobFilter $filter): void
    {
        if ($filter->since !== null) {
            $query->where('dispatched_at', '>=', $this->ts($filter->since));
        }
        if ($filter->until !== null) {
            $query->where('dispatched_at', '<=', $this->ts($filter->until));
        }
    }

    public function history(string $jobUuid): array
    {
        $rows = $this->db->table('job_transitions')
            ->where('job_uuid', $jobUuid)
            ->orderBy('sequence')
            ->get();

        return array_map($this->toRecord(...), $rows->all());
    }

    public function groupFailures(JobFilter $filter): array
    {
        $query = $this->db->table('job_transitions as t')
            ->where('t.transition', TransitionType::FAILED->value)
            ->whereNotNull('t.exception_fp');

        if ($filter->since !== null) {
            $query->where('t.occurred_at', '>=', $this->ts($filter->since));
        }
        if ($filter->until !== null) {
            $query->where('t.occurred_at', '<=', $this->ts($filter->until));
        }
        if ($filter->attemptMin !== null) {
            $query->where('t.attempt', '>=', $filter->attemptMin);
        }
        if ($filter->attemptMax !== null) {
            $query->where('t.attempt', '<=', $filter->attemptMax);
        }

        // Class/queue/tenant live on job_state; join only when needed.
        if ($filter->jobClass !== null || $filter->queue !== null || $filter->tenantId !== null) {
            $query->join('job_state as s', 's.job_uuid', '=', 't.job_uuid');
            if ($filter->jobClass !== null) {
                $query->where('s.job_class', $filter->jobClass);
            }
            if ($filter->queue !== null) {
                $query->where('s.queue', $filter->queue);
            }
            if ($filter->tenantId !== null) {
                $query->where('s.tenant_id', $filter->tenantId);
            }
        }

        if ($filter->hasCorrelation()) {
            $query->whereExists(function (Builder $sub) use ($filter) {
                $sub->selectRaw('1')
                    ->from('job_correlation')
                    ->whereColumn('job_correlation.job_uuid', 't.job_uuid')
                    ->where('key', $filter->correlationKey)
                    ->where('value', $filter->correlationValue);
            });
        }

        $rows = $query
            ->groupBy('t.exception_fp')
            ->selectRaw(
                't.exception_fp as fingerprint,
                 count(*) as cnt,
                 min(t.occurred_at) as first_seen,
                 max(t.occurred_at) as last_seen,
                 max(t.exception_msg) as representative'
            )
            ->orderByRaw('count(*) desc')
            ->get();

        return array_map($this->toFailureGroup(...), $rows->all());
    }

    private function toSummary(object $row): JobSummary
    {
        return new JobSummary(
            jobUuid: (string) $row->job_uuid,
            jobClass: (string) $row->job_class,
            queue: (string) $row->queue,
            tenantId: $row->tenant_id !== null ? (string) $row->tenant_id : null,
            status: (string) $row->status,
            attempts: (int) $row->attempts,
            dispatchedAt: $this->parse($row->dispatched_at),
            finishedAt: $this->parse($row->finished_at),
            durationMs: $row->duration_ms !== null ? (int) $row->duration_ms : null,
            exceptionFingerprint: $row->exception_fp !== null ? (string) $row->exception_fp : null,
        );
    }

    private function toRecord(object $row): TransitionRecord
    {
        return new TransitionRecord(
            jobUuid: (string) $row->job_uuid,
            sequence: (int) $row->sequence,
            transition: TransitionType::from((string) $row->transition),
            attempt: (int) $row->attempt,
            occurredAt: $this->parse($row->occurred_at),
            durationMs: $row->duration_ms !== null ? (int) $row->duration_ms : null,
            exceptionFingerprint: $row->exception_fp !== null ? (string) $row->exception_fp : null,
            exceptionMessage: $row->exception_msg !== null ? (string) $row->exception_msg : null,
        );
    }

    private function toFailureGroup(object $row): FailureGroup
    {
        return new FailureGroup(
            fingerprint: (string) $row->fingerprint,
            representativeMessage: $row->representative !== null ? (string) $row->representative : null,
            count: (int) $row->cnt,
            firstSeen: $this->parse($row->first_seen),
            lastSeen: $this->parse($row->last_seen),
        );
    }

    private function parse(?string $value): ?CarbonImmutable
    {
        return $value !== null ? CarbonImmutable::parse($value) : null;
    }

    private function ts(CarbonImmutable $at): string
    {
        return $at->format('Y-m-d H:i:s');
    }
}
