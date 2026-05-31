<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Query\JobFilter;
use Argus\SavedSearches\SavedSearch;

/**
 * Persistence seam for {@see SavedSearch} records. This is the same swappable
 * storage boundary as {@see TransitionStore}: the contract lives here so callers
 * depend only on the interface, while the concrete Postgres implementation lives
 * under Storage/Postgres and is selected by config. Swapping the backing store
 * (a different database, a future OpenSearch index) means implementing these five
 * methods and rebinding the contract, nothing above this seam changes.
 *
 * A saved search persists a backend-agnostic {@see JobFilter}, so the same named
 * search re-runs identically regardless of which store fulfils it.
 */
interface SavedSearchStore
{
    public function create(string $name, JobFilter $filter): SavedSearch;

    /** @return list<SavedSearch> */
    public function all(): array;

    public function find(string $id): ?SavedSearch;

    public function update(string $id, string $name, JobFilter $filter): SavedSearch;

    public function delete(string $id): void;
}
