# Argus

Queue observability for Laravel. Argus records the lifecycle of every queued job
(queued, processing, processed, failed, released) into a searchable store, behind
a swappable storage interface, without slowing job processing.

This is Phase 1: the ingestion foundation. There is no query UI or API yet.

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

Schedule partition maintenance in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('argus:partitions')->dailyAt('00:10');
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

The read side (`Argus\Contracts\TransitionQuery`) is declared but not implemented in Phase 1.

## What Argus never stores

Argus never writes raw job payloads. It captures only the correlation identifiers you
explicitly whitelist in `config('argus.correlation.fields')`. Anything not on that list is
never captured. Exception messages are stored (truncated), fingerprinted by root cause.
