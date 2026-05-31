# Argus

Queue observability for Laravel. Argus records the lifecycle of every queued job
(queued, processing, processed, failed, released) into a searchable store, behind
a swappable storage interface, without slowing job processing, and exposes a query
service to search jobs, replay a job's history, and group failures by root cause.

Argus ships no HTTP routes, controllers, auth, or UI. The consuming application
owns its own RBAC/SSO/HTTP layer and calls the query service directly.

## Requirements

- PHP `^8.5`, Laravel `^13.0`
- PostgreSQL 16+ (default store), Redis (default buffer)

## Install

```bash
composer require acme/argus
php artisan vendor:publish --tag=argus-config
php artisan vendor:publish --tag=argus-postgres-migrations
php artisan migrate
```

Add the correlation whitelist and (optionally) a tenant resolver to `config/argus.php`.

## Running the pipeline

Argus captures transitions in your existing queue workers automatically (via queue
event listeners). Two processes complete the pipeline:

```bash
# 1. The shipper: drains the buffer and writes to the store. Run under supervisor.
php artisan argus:ship

# 2. Partition maintenance: schedule daily.
php artisan argus:partitions
```

Argus schedules `argus:partitions` for you (daily at the configured time), so you
do not need to add it to `routes/console.php`. Adjust or disable it via config:

```php
// config/argus.php
'schedule' => [
    'enabled' => true,        // set false to register the schedule yourself
    'partitions_at' => '00:10',
],
```

## Querying recorded data

Inject `Argus\Query\JobQueryService`. It depends only on the backend-agnostic
read contract, so swapping the storage backend never touches your query code.
Build filters with `Argus\Query\FilterBuilder`; every criterion is optional and
all supplied criteria are ANDed together.

```php
use Argus\Query\FilterBuilder;
use Argus\Query\JobQueryService;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;

public function __construct(private JobQueryService $argus) {}

// 1. Search current job state. Returns list<JobSummary> (empty if nothing matches).
$jobs = $this->argus->search(
    FilterBuilder::make()
        ->tenant('tenant-1')
        ->status(TransitionType::FAILED)
        ->queue('emails')
        ->attemptBetween(2, 5)
        ->between(CarbonImmutable::parse('-7 days'), CarbonImmutable::now())
        ->correlation('request_id', 'r-abc123')
        ->limit(50)
        ->offset(0)
        ->build()
);

foreach ($jobs as $job) {
    $job->jobUuid;
    $job->status;          // 'queued' | 'processing' | 'processed' | 'failed' | 'released'
    $job->isInFlight();    // true when the job has no terminal transition yet
}

// 2. Replay one job's full lifecycle, ascending by sequence. list<TransitionRecord>.
$history = $this->argus->getHistory($jobUuid);

// 3. Group failures by exception fingerprint within a window. list<FailureGroup>.
$groups = $this->argus->groupFailures(
    FilterBuilder::make()
        ->between(CarbonImmutable::parse('-24 hours'), CarbonImmutable::now())
        ->build()
);

foreach ($groups as $group) {
    $group->fingerprint;            // stable root-cause key
    $group->representativeMessage;  // a scrubbed example message
    $group->count;                  // failures collapsed into this group
    $group->firstSeen;
    $group->lastSeen;
}
```

Return shapes are DTOs (`JobSummary`, `TransitionRecord`, `FailureGroup`), never
raw rows, and never contain customer payload data.

### In-flight vs completed

A job with no terminal transition (no `processed`/`failed`) is in-flight:
`JobSummary::isInFlight()` returns `true`. Completed jobs return `false` and carry
a `finishedAt`. This distinguishes a still-running job from a finished one without
inspecting `status`.

### Retention

`retention_days` (default 30) controls how much history is kept. `argus:partitions`
drops whole daily partitions older than the window. Changing the config value
changes what is dropped on the next run, with no code change.

```php
// config/argus.php
'retention_days' => 30,
```

## The buffer choice

The capture path must never block or slow a worker, so listeners do not write to
storage directly. Instead each listener does an O(1) `LPUSH` of one transition onto
a Redis list and returns immediately. A dedicated `argus:ship` daemon drains that
list in batches and writes to the store.

We deliberately did NOT ship transitions via a Laravel queued job: that would enqueue
work onto the very queue system Argus observes (a feedback loop and added load). The
Redis-list buffer keeps capture off the queue entirely.

Backpressure is built in: the shipper moves drained items to an inflight list and only
removes them after a successful store write (`ack`). If the store is slow or down, items
are never acked, so they stay buffered and are retried. Nothing is dropped and workers
are never stalled (they only ever `push`).

The buffer is an interface (`Argus\Contracts\TransitionBuffer`). Swapping the Redis list
for a Redis-stream outbox later is a single binding change; listeners and the shipper are
unaffected.

## The storage-swap seam

Ingestion depends only on `Argus\Contracts\TransitionStore` (the write side). The concrete
store is resolved from `config('argus.store')`. Today `postgres` is implemented; a future
OpenSearch backend implements the same interface and is selected by changing one config
value, with zero changes to ingestion code. Backend-specific migrations live with their
backend (`database/migrations/postgres`) and are only loaded/published for that backend.

The read side (`Argus\Contracts\TransitionQuery`) is the same seam: the Postgres store
implements both the write and read contracts. The query layer (`Argus\Query`) compiles
to a backend-agnostic `JobFilter` and contains no SQL itself, so a future OpenSearch
backend implements three read methods and is selected by one config value.

## What Argus never stores

Argus never writes raw job payloads. It captures only the correlation identifiers you
explicitly whitelist in `config('argus.correlation.fields')`. Anything not on that list is
never captured, so non-whitelisted data cannot be stored, searched, or returned.

Exception messages are the one free-text field Argus persists, so they are scrubbed at
ingestion before storage: emails, UUIDs, long hex tokens, and long digit runs are
replaced with `[email]` / `[uuid]` / `[hex]` / `[id]`. The stored value is already
redacted, so nothing sensitive is written or returned, including in the history and
failure-grouping views. Messages are also truncated and fingerprinted by root cause.
This is best-effort defense-in-depth on top of the hard guarantees above.
