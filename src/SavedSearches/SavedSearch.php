<?php

declare(strict_types=1);

namespace Argus\SavedSearches;

use Argus\Query\JobFilter;
use Carbon\CarbonImmutable;

/**
 * A named, persisted {@see JobFilter}. Operators build a filter once (e.g.
 * "failed jobs for tenant X in the last hour") and reuse it from the dashboard
 * or as the target of an alert rule. The stored object is just the filter plus
 * identity and timestamps; the filter itself stays backend-agnostic, so a saved
 * search means the same thing regardless of the underlying store.
 */
final readonly class SavedSearch
{
    public function __construct(
        public string $id,
        public string $name,
        public JobFilter $filter,
        public CarbonImmutable $createdAt,
        public CarbonImmutable $updatedAt,
    ) {}
}
