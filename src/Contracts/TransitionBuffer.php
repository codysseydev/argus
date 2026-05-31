<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Support\JobTransition;

interface TransitionBuffer
{
    /**
     * Enqueue one transition. Must be O(1)-cheap and must not block the worker.
     */
    public function push(JobTransition $transition): void;

    /**
     * Drain up to $max transitions for shipping. Reliably held (not lost) until ack().
     *
     * @return array<int, JobTransition>
     */
    public function drain(int $max): array;

    /**
     * Acknowledge a successfully-stored batch (removes it from the backlog).
     *
     * @param  array<int, JobTransition>  $transitions
     */
    public function ack(array $transitions): void;
}
