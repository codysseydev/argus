<?php

declare(strict_types=1);

namespace Argus\Query;

use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;

/**
 * Backend-agnostic description of a job search. This is the ONLY thing a store
 * implementation receives; it contains no SQL and no storage types. A future
 * OpenSearch backend translates the same object, which is what keeps the store
 * swappable. Build instances with {@see FilterBuilder}.
 */
final readonly class JobFilter
{
    public function __construct(
        public ?string $jobClass = null,
        public ?string $queue = null,
        public ?string $tenantId = null,
        public ?TransitionType $status = null,
        public ?int $attemptMin = null,
        public ?int $attemptMax = null,
        public ?CarbonImmutable $since = null,
        public ?CarbonImmutable $until = null,
        public ?string $correlationKey = null,
        public ?string $correlationValue = null,
        public int $limit = 100,
        public int $offset = 0,
    ) {}

    public function hasCorrelation(): bool
    {
        return $this->correlationKey !== null && $this->correlationValue !== null;
    }

    /**
     * Clone this filter with its time window replaced and every other constraint
     * preserved. The alert evaluator owns the window (it is the rolling
     * lookback the rule counts over), while the saved search owns everything
     * else (tenant, queue, status, correlation). Stamping a fresh window onto
     * the stored filter at evaluation time keeps those two concerns separate:
     * the operator's saved criteria never carry a frozen since/until, and the
     * evaluator never has to know what those criteria are.
     */
    public function withWindow(CarbonImmutable $since, CarbonImmutable $until): self
    {
        return new self(
            jobClass: $this->jobClass,
            queue: $this->queue,
            tenantId: $this->tenantId,
            status: $this->status,
            attemptMin: $this->attemptMin,
            attemptMax: $this->attemptMax,
            since: $since,
            until: $until,
            correlationKey: $this->correlationKey,
            correlationValue: $this->correlationValue,
            limit: $this->limit,
            offset: $this->offset,
        );
    }
}
