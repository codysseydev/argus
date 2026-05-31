<?php

declare(strict_types=1);

namespace Argus\Storage\Postgres;

use Argus\Contracts\TransitionStore;
use Argus\Support\JobTransition;
use Illuminate\Database\ConnectionInterface;

final class PostgresTransitionStore implements TransitionStore
{
    public function __construct(
        private ConnectionInterface $db,
        private PartitionManager $partitions,
    ) {}

    public function record(iterable $transitions): void
    {
        $list = is_array($transitions) ? $transitions : iterator_to_array($transitions);
        if ($list === []) {
            return;
        }

        // Ensure a partition exists for every distinct day before inserting history.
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
        $this->db->statement(
            'INSERT INTO job_transitions
                (job_uuid, sequence, transition, attempt, occurred_at, duration_ms, exception_fp, exception_msg)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (job_uuid, sequence, occurred_at) DO NOTHING',
            [
                $t->jobUuid,
                $t->sequence,
                $t->transition->value,
                $t->attempt,
                $t->occurredAt->format('Y-m-d H:i:sP'),
                $t->durationMs,
                $t->exceptionFingerprint,
                $t->exceptionMessage,
            ],
        );
    }

    private function upsertState(JobTransition $t): void
    {
        $dispatchedAt = $t->transition->value === 'queued' ? $t->occurredAt->format('Y-m-d H:i:sP') : null;
        $finishedAt = $t->isTerminal() ? $t->occurredAt->format('Y-m-d H:i:sP') : null;

        $this->db->statement(
            'INSERT INTO job_state
                (job_uuid, job_class, queue, tenant_id, status, attempts, dispatched_at, finished_at, duration_ms, exception_fp, last_sequence)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (job_uuid) DO UPDATE SET
                status = EXCLUDED.status,
                queue = EXCLUDED.queue,
                attempts = GREATEST(job_state.attempts, EXCLUDED.attempts),
                tenant_id = COALESCE(EXCLUDED.tenant_id, job_state.tenant_id),
                dispatched_at = COALESCE(job_state.dispatched_at, EXCLUDED.dispatched_at),
                finished_at = COALESCE(EXCLUDED.finished_at, job_state.finished_at),
                duration_ms = COALESCE(EXCLUDED.duration_ms, job_state.duration_ms),
                exception_fp = COALESCE(EXCLUDED.exception_fp, job_state.exception_fp),
                last_sequence = EXCLUDED.last_sequence
             WHERE EXCLUDED.last_sequence >= job_state.last_sequence',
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
                'INSERT INTO job_correlation (job_uuid, key, value) VALUES (?, ?, ?)
                 ON CONFLICT (job_uuid, key) DO NOTHING',
                [$t->jobUuid, (string) $key, (string) $value],
            );
        }
    }
}
