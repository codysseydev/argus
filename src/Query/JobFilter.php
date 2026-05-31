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
}
