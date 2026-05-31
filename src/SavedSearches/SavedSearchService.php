<?php

declare(strict_types=1);

namespace Argus\SavedSearches;

use Argus\Contracts\SavedSearchStore;
use Argus\Query\JobFilter;
use Argus\Query\JobQueryService;
use Argus\Query\JobSummary;
use InvalidArgumentException;

/**
 * The public surface the enterprise app injects to manage and run saved searches.
 * Like {@see JobQueryService}, it ships no HTTP, auth, or UI: the app owns those
 * and calls this service. CRUD delegates straight to the {@see SavedSearchStore}
 * so persistence stays behind the swappable storage seam.
 *
 * {@see results()} is the reason a saved search exists: it loads a stored filter
 * and re-runs it through the same {@see JobQueryService} an inline filter would
 * use, so a saved search returns exactly what the operator saw when they built it.
 */
final readonly class SavedSearchService
{
    public function __construct(
        private SavedSearchStore $store,
        private JobQueryService $query,
    ) {}

    public function create(string $name, JobFilter $filter): SavedSearch
    {
        return $this->store->create($name, $filter);
    }

    /** @return list<SavedSearch> */
    public function all(): array
    {
        return $this->store->all();
    }

    public function find(string $id): ?SavedSearch
    {
        return $this->store->find($id);
    }

    public function update(string $id, string $name, JobFilter $filter): SavedSearch
    {
        return $this->store->update($id, $name, $filter);
    }

    public function delete(string $id): void
    {
        $this->store->delete($id);
    }

    /**
     * Re-run a stored search and return its current results. Throws when the id is
     * unknown so a stale reference surfaces loudly rather than silently returning
     * an empty result set that looks like "no matches".
     *
     * @return list<JobSummary>
     */
    public function results(string $id): array
    {
        $saved = $this->store->find($id);

        if ($saved === null) {
            throw new InvalidArgumentException("Unknown argus saved search [{$id}]");
        }

        return $this->query->search($saved->filter);
    }
}
