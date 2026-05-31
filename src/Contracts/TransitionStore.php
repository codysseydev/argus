<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Support\JobTransition;

interface TransitionStore
{
    /**
     * Idempotently record a batch of transitions.
     *
     * Idempotency key: (job_uuid, sequence) for a given occurred_at. Re-recording
     * transitions whose field values are identical (the normal buffer-replay case)
     * must not duplicate rows and must not regress job_state. Implementations apply
     * each batch atomically.
     *
     * @param  iterable<JobTransition>  $transitions
     */
    public function record(iterable $transitions): void;
}
