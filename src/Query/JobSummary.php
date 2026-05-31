<?php

declare(strict_types=1);

namespace Argus\Query;

use Carbon\CarbonImmutable;

/**
 * Current-state view of one job, returned by search(). A clean DTO, never a raw
 * row. In-flight is derived from the absence of a finish time, so callers can
 * distinguish still-running jobs from completed ones without inspecting status.
 */
final readonly class JobSummary
{
    public function __construct(
        public string $jobUuid,
        public string $jobClass,
        public string $queue,
        public ?string $tenantId,
        public string $status,
        public int $attempts,
        public ?CarbonImmutable $dispatchedAt,
        public ?CarbonImmutable $finishedAt,
        public ?int $durationMs,
        public ?string $exceptionFingerprint,
    ) {}

    /**
     * A job is in-flight when it has no terminal transition yet (no finish time):
     * it is queued, processing, or waiting to be retried after a release.
     */
    public function isInFlight(): bool
    {
        return $this->finishedAt === null;
    }
}
