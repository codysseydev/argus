# Queue Observability — Phase 1 Design (Foundation)

**Package:** `acme/queue-observability`
**PSR-4 root:** `QueueObservability\` → `src/`
**Targets:** PHP `^8.5`, `illuminate/*: ^13.0`
**Date:** 2026-05-31
**Phase:** 1 of 5 — ingestion pipeline writing to PostgreSQL behind a swappable storage interface. Nothing is user-queryable yet.

---

## 1. Goal & non-negotiable constraints

Record the lifecycle of queued jobs into a searchable store. Phase 1 delivers a working ingestion pipeline only.

1. **Swappable storage via config, zero ingestion changes.** Ingestion depends only on the `Contracts\TransitionStore` write interface. The concrete store is resolved from config.
2. **Ingestion never blocks or slows job processing.** Capturing a transition is an O(1) push to a buffer; the listener never waits on a storage write.
3. **Never write raw job payloads.** Only a configurable whitelist of correlation identifiers is captured. Output keys are always a subset of the whitelist.
4. **One Composer package, sub-namespaced:** `Ingestion`, `Storage`, `Query`, `Support` (plus `Contracts` for the swappable interfaces). Not split into multiple packages.

**Scale target (do not over-engineer past this):** ~100K jobs/day, ~500K transitions/day, 30-day retention, PostgreSQL. A future OpenSearch backend at millions/day is *designed for* via the interface but **not implemented** in Phase 1.

**Out of scope for Phase 1:** query UI/API, OpenSearch backend, any read-side implementation.

---

## 2. File & namespace layout

```
queue-observability/
├── composer.json                # acme/queue-observability; php ^8.5; illuminate/* ^13.0
├── README.md                    # storage-swap seam + buffer-choice writeup + spin workflow
├── docker-compose.yml           # spin-managed: `php` + `postgres` services
├── phpunit.xml.dist
├── config/
│   └── queue-observability.php
├── database/migrations/
│   └── postgres/                # BACKEND-SCOPED. Loaded/published only for the postgres store.
│       ├── 0001_create_job_state_table.php
│       ├── 0002_create_job_transitions_table.php   # RANGE-partitioned parent on occurred_at
│       └── 0003_create_job_correlation_table.php
├── src/
│   ├── QueueObservabilityServiceProvider.php
│   ├── Contracts/
│   │   ├── TransitionStore.php          # WRITE side — complete in Phase 1
│   │   ├── TransitionQuery.php          # READ side — Phase 2 placeholder (declared, not implemented)
│   │   └── TransitionBuffer.php         # buffer seam (Redis-list now → stream-outbox later)
│   ├── Support/
│   │   ├── JobTransition.php            # immutable DTO
│   │   ├── TransitionType.php           # enum: QUEUED|PROCESSING|PROCESSED|FAILED|RELEASED
│   │   ├── SequenceAssigner.php         # deterministic per-job sequence
│   │   ├── ExceptionFingerprinter.php
│   │   ├── CorrelationExtractor.php
│   │   └── Contracts/
│   │       ├── ProvidesCorrelationIds.php   # opt-in job interface
│   │       └── TenantResolver.php           # opt-in tenant resolution
│   ├── Ingestion/
│   │   ├── QueueEventSubscriber.php     # the 5 listeners; each builds a JobTransition
│   │   ├── RedisListBuffer.php          # default TransitionBuffer implementation
│   │   └── ShipTransitionsCommand.php   # `queue-observability:ship` daemon drainer
│   ├── Storage/
│   │   └── Postgres/
│   │       ├── PostgresTransitionStore.php   # implements TransitionStore
│   │       ├── PartitionManager.php          # create-ahead + drop-aged
│   │       └── ManagePartitionsCommand.php   # `queue-observability:partitions`
│   └── Query/
│       └── .gitkeep                     # Phase 2 read models land here
└── tests/
    ├── TestCase.php                     # Orchestra Testbench base
    ├── Unit/                            # JobTransition, Fingerprinter, CorrelationExtractor, SequenceAssigner
    └── Integration/                     # PostgresTransitionStore, ListenerDoesNotBlock
```

Deliberate choices:
- **Two store contracts, not one.** `TransitionStore` (write) and `TransitionQuery` (read placeholder) are separate so **Ingestion depends only on the write contract** and never sees query methods (interface segregation; honors constraint 1 + 2).
- **`Support/Contracts`** holds the two opt-in *job-side* interfaces (`ProvidesCorrelationIds`, `TenantResolver`), distinct from the *storage/buffer* interfaces in the top-level `Contracts`.

---

## 3. Core contracts

### 3.1 `Contracts\TransitionStore` (write side — complete)

```php
namespace QueueObservability\Contracts;

use QueueObservability\Support\JobTransition;

interface TransitionStore
{
    /**
     * Idempotently record a batch of transitions.
     *
     * Idempotency key: (job_uuid, sequence) for a given occurred_at.
     * Re-recording transitions whose field values are identical (the normal
     * buffer-replay case) MUST NOT duplicate rows and MUST NOT regress job_state.
     * Implementations apply each batch atomically.
     *
     * @param iterable<JobTransition> $transitions
     */
    public function record(iterable $transitions): void;
}
```

### 3.2 `Contracts\TransitionQuery` (read side — Phase 2 placeholder)

Declared to lock the seam; **no implementation pressure in Phase 1.**

```php
namespace QueueObservability\Contracts;

interface TransitionQuery
{
    // Phase 2 fleshes these out, e.g.:
    // public function currentState(string $jobUuid): ?object;
    // public function history(string $jobUuid): iterable;
    // public function search(object $filter): iterable;
}
```

### 3.3 `Contracts\TransitionBuffer` (listener-side seam)

Lets us swap the Redis list for a Redis-stream outbox later **without touching `QueueEventSubscriber`**.

```php
namespace QueueObservability\Contracts;

use QueueObservability\Support\JobTransition;

interface TransitionBuffer
{
    /** Enqueue one transition. MUST be O(1)-cheap and MUST NOT block the worker. */
    public function push(JobTransition $transition): void;

    /**
     * Drain up to $max transitions for shipping. Reliably held (not lost) until ack().
     * @return array<int, JobTransition>
     */
    public function drain(int $max): array;

    /** Acknowledge a successfully-stored batch (removes it from the backlog). */
    public function ack(array $transitions): void;
}
```

The `drain` / `ack` split is the backpressure mechanism: the shipper drains, writes to the store, and only `ack`s on success. On store failure the batch stays in the backlog and is retried. Nothing is dropped; the worker (which only ever calls `push`) never waits.

---

## 4. `Support\JobTransition` DTO

Immutable (`final readonly class`), constructor property promotion. Fields:

| Field | Type | Notes |
|---|---|---|
| `jobUuid` | `string` | Laravel job UUID; correlation key across the lifecycle |
| `sequence` | `int` | ordering within a job's lifecycle (deterministic — see §6) |
| `transition` | `TransitionType` | enum |
| `jobClass` | `string` | resolved job class name |
| `queue` | `string` | |
| `tenantId` | `?string` | nullable |
| `attempt` | `int` | |
| `occurredAt` | `CarbonImmutable` | captured at event time; travels with the DTO |
| `durationMs` | `?int` | set on PROCESSED/FAILED/RELEASED where measurable |
| `exceptionFingerprint` | `?string` | §7 |
| `exceptionMessage` | `?string` | truncated to config length; not the payload |
| `correlationIds` | `array<string,string>` | whitelisted IDs only (§8) |

Methods:
- `toArray(): array` / `static fromArray(array): self` — round-trip; `occurredAt` serialized as ISO-8601, `transition` as its enum value. Used for buffer (de)serialization.
- `isTerminal(): bool` — `true` for `PROCESSED` and `FAILED`; `false` for `QUEUED`, `PROCESSING`, `RELEASED` (released returns the job to the queue).

`TransitionType` enum (backed string): `QUEUED='queued'`, `PROCESSING='processing'`, `PROCESSED='processed'`, `FAILED='failed'`, `RELEASED='released'`.

---

## 5. Ingestion pipeline

### 5.1 Listeners — `Ingestion\QueueEventSubscriber`

Subscribes to the five Laravel queue events and builds one `JobTransition` each:

| Event | TransitionType | Notes |
|---|---|---|
| `JobQueued` | QUEUED | uuid + class + queue from payload; attempt 0 |
| `JobProcessing` | PROCESSING | start time stamped for duration of the next terminal event |
| `JobProcessed` | PROCESSED | `durationMs` = now − processing-start |
| `JobFailed` | FAILED | fingerprint + message from the exception |
| `JobReleasedAfterException` | RELEASED | fingerprint + message; non-terminal |

Each handler:
1. Builds the `JobTransition` (uuid, class, queue, attempt, `occurredAt = CarbonImmutable::now()`, duration, fingerprint/message, `correlationIds` via `CorrelationExtractor`, `tenantId` via `TenantResolver`).
2. Calls `buffer->push($transition)`.
3. **Wraps the whole thing in try/catch.** Any failure (buffer down, Redis outage, extraction error) is logged via injected `LoggerInterface` and swallowed. A capture failure can never throw into the worker path. Verified by test.

Jobs listed in `capture.except` (the shipper, the partition command) are skipped so the observer never observes itself.

### 5.2 Buffer — `Ingestion\RedisListBuffer` (the documented choice)

**Decision: Redis list + dedicated daemon shipper.** Rejected alternatives:
- *Queued shipper job* — would enqueue onto the very queue system we observe (feedback loop, added load, risk of recursive self-observation).
- *In-memory + shutdown flush* — loses transitions on SIGKILL/OOM; violates "never drop".

Implementation:
- `push()` → `LPUSH queue-observability:transitions <json>`. O(1), non-blocking, survives worker restarts.
- `drain($max)` → reliable-queue pattern: `RPOPLPUSH` (or `LMOVE`) each item from the main list into an in-flight list `…:inflight`, decode to `JobTransition[]`. A crash mid-write leaves items in the in-flight list for recovery, not lost.
- `ack($batch)` → remove the acked items from the in-flight list. On store failure we do **not** ack, so the batch is retried on the next drain.

**Seam to a Redis-stream outbox later:** swapping `RedisListBuffer` for a `RedisStreamBuffer` is a single binding change in the service provider; `QueueEventSubscriber` and the shipper depend only on `TransitionBuffer`.

### 5.3 Shipper — `Ingestion\ShipTransitionsCommand` (`queue-observability:ship`)

Long-running daemon (run under supervisor / its own process — independent of Horizon so it survives queue outages):
```
loop:
  batch = buffer->drain(batch_size)
  if batch empty: sleep(short); continue
  try:
    store->record(batch)
    buffer->ack(batch)            # only on success
  catch StorageException:
    log; backoff sleep            # batch stays in backlog → retried; never dropped, never stalls workers
```
Backpressure is implicit: if the store is slow/unavailable, un-acked items accumulate in Redis (bounded by Redis memory). Workers are unaffected because they only `push`.

---

## 6. Deterministic sequence — `Support\SequenceAssigner`

`sequence = attempt * 10 + ordinal`, where ordinal is `queued=0, processing=1, processed=2, failed=3, released=4`.

Examples: attempt-1 processing = `11`, attempt-1 failed = `13`, attempt-2 processing = `21`.

Redelivery of the same lifecycle event reproduces the same sequence → idempotent. Assumes ≤10 distinct transition kinds per attempt (holds: there are 5). `attempt` is read consistently per event (`JobQueued` = 0; processing/terminal events use the job's attempt count).

---

## 7. Exception fingerprinting — `Support\ExceptionFingerprinter`

`fingerprint(Throwable $e): string` produces a stable hash so the same root cause yields the same fingerprint across runs and processes.

Normalization:
1. Exception class FQN.
2. Top **N** stack frames (N configurable, default 5). Each frame reduced to `relativeFile::function` — **line numbers stripped** (variable detail per spec).
3. File paths made relative (strip base/vendor dir) so absolute/temp paths don't vary.
4. Strip variable detail from frame strings: hex addresses, numeric IDs.
5. The exception **message is excluded** from the fingerprint (it carries variable data). It is stored separately as `exception_message`, truncated to `exception_message.max_length`.
6. `sha1(normalized)`, take first 16 hex chars.

Same class + same code path → identical fingerprint; different cause → different fingerprint. Verified by test.

---

## 8. Correlation extraction — `Support\CorrelationExtractor`

**Hard guarantee: output keys are always a subset of the configured whitelist.** No payload is ever read.

Sources (each result intersected with `correlation.fields`):
1. Opt-in `ProvidesCorrelationIds::correlationIds(): array<string,scalar>` on the job — even if it returns extra keys, only whitelisted survive.
2. Whitelisted public properties on the job, read via reflection.

Tenant: `TenantResolver::resolve($job): ?string`, configurable (`tenant.resolver`), default null resolver. Kept separate from `correlationIds` because the DTO has a dedicated `tenantId` field.

---

## 9. PostgreSQL storage

### 9.1 `job_state` — fast current-state lookup (one row per job, UPSERTed)

Columns: `job_uuid` (PK), `job_class`, `queue`, `tenant_id` (nullable), `status`, `attempts`, `dispatched_at`, `finished_at`, `duration_ms`, `exception_fp`, plus `last_sequence` (convergence guard).

Upsert: `INSERT … ON CONFLICT (job_uuid) DO UPDATE SET … WHERE excluded.last_sequence >= job_state.last_sequence`. The `last_sequence` guard makes the row **convergent**: out-of-order or replayed transitions never regress current state.

### 9.2 `job_transitions` — append-only history, RANGE-partitioned daily on `occurred_at`

Columns: `job_uuid`, `sequence`, `transition`, `attempt`, `occurred_at`, `duration_ms`, `exception_fp`, `exception_msg`.

**Partition-key/idempotency consequence (flagged):** Postgres requires a unique constraint on a partitioned table to include the partition key. So the unique key is `(job_uuid, sequence, occurred_at)`, with `INSERT … ON CONFLICT (job_uuid, sequence, occurred_at) DO NOTHING`. Because `occurred_at` is captured once at event time and travels with the DTO through the buffer, **replaying the same buffered transition is fully idempotent** (the case the idempotency test exercises). DB-level uniqueness is therefore `(job_uuid, sequence, occurred_at)` — a necessary consequence of partitioning, not a looser guarantee for the replay case.

### 9.3 `job_correlation` — child table (NOT a JSON/array column)

Columns: `job_uuid`, `key`, `value`. PK `(job_uuid, key)`. Index on `(key, value)`. Upsert `ON CONFLICT (job_uuid, key) DO NOTHING` → idempotent.

### 9.4 `Storage\Postgres\PostgresTransitionStore::record()`

Per batch, in a single DB transaction:
1. Ensure the day-partition for each transition's `occurred_at` exists (`PartitionManager`, see §9.5).
2. UPSERT `job_state` (convergent, §9.1).
3. INSERT `job_transitions` `ON CONFLICT DO NOTHING` (§9.2).
4. UPSERT `job_correlation` rows `ON CONFLICT DO NOTHING` (§9.3).

All writes via `Model::query()` / the query builder on the configured connection (`stores.postgres.connection`).

### 9.5 Partitions & retention — `PartitionManager` + `ManagePartitionsCommand`

- **Create strategy:** `CREATE TABLE IF NOT EXISTS job_transitions_YYYYMMDD PARTITION OF job_transitions FOR VALUES FROM ('day') TO ('day+1')`. The store pre-creates the needed partition lazily on write; `ManagePartitionsCommand` (`queue-observability:partitions`, scheduled daily by the host) pre-creates `precreate_partitions_ahead` days ahead.
- **Retention:** drop partitions whose day < `now - retention_days` (`DROP TABLE job_transitions_YYYYMMDD`). Partition-drop is instant vs. row-by-row `DELETE`. Verified by test.

---

## 10. Configuration — `config/queue-observability.php`

```php
return [
    'store' => env('QUEUE_OBSERVABILITY_STORE', 'postgres'),

    'stores' => [
        'postgres' => [
            'connection' => env('QUEUE_OBSERVABILITY_PG_CONNECTION', 'pgsql'),
            'precreate_partitions_ahead' => 2,
        ],
    ],

    'retention_days' => 30,

    'buffer' => [
        'driver' => env('QUEUE_OBSERVABILITY_BUFFER', 'redis'),
        'redis' => [
            'connection' => env('QUEUE_OBSERVABILITY_REDIS_CONNECTION', 'default'),
            'key'        => 'queue-observability:transitions',
            'batch_size' => 500,
        ],
    ],

    'correlation' => [
        'fields' => [
            // whitelist only, e.g. 'request_id', 'trace_id', 'tenant_id'
        ],
    ],

    'tenant' => [
        'resolver' => null, // class-string<TenantResolver>|null
    ],

    'fingerprint' => [
        'frames' => 5,
    ],

    'exception_message' => [
        'max_length' => 1000,
    ],

    'capture' => [
        'except' => [
            // job/command classes never captured (the observer never observes itself)
        ],
    ],
];
```

---

## 11. Service provider — `QueueObservabilityServiceProvider`

- `mergeConfigFrom` + publish config (tag `queue-observability-config`).
- **Backend-scoped migrations:** publish `database/migrations/postgres` under tag `queue-observability-postgres-migrations`, and `loadMigrationsFrom(postgres path)` **only when `store === 'postgres'`** — so other backends never auto-run Postgres migrations.
- Bind `TransitionStore` → concrete from `config('queue-observability.store')` (factory/match). Bind `TransitionQuery` similarly (Phase 2). Bind `TransitionBuffer` → concrete from `config('queue-observability.buffer.driver')`. This is the storage-swap seam: a config value changes the backend with zero ingestion changes.
- Register `QueueEventSubscriber` on the queue events.
- Register commands: `ShipTransitionsCommand`, `ManagePartitionsCommand`.
- Document (not force) scheduling `queue-observability:partitions` daily.

---

## 12. Environment — spin / Docker

All artisan/composer/pint/phpunit commands run **inside the `php` service via `spin run php …`** — never on the host.

- **`docker-compose.yml`** (spin-managed):
  - `php` — `serversideup/php:8.5-cli` (ships `pdo_pgsql`), package source mounted at `/var/www/html`. Target of `spin run php …`. *(If the exact `8.5-cli` tag is unpublished, it's a one-line tag bump — noted inline + in README.)*
  - `postgres` — `postgres:16-alpine`, hostname `postgres`, exposed for integration tests.
- Commands:
  - `spin run php composer install`
  - `spin run php ./vendor/bin/phpunit` (or `composer test`)
  - `spin run php ./vendor/bin/pint --dirty`
- `phpunit.xml.dist` integration env defaults to the compose service: `DB_PG_HOST=postgres`, `DB_PG_DATABASE=testing`, `DB_PG_USERNAME=…`, `DB_PG_PASSWORD=…`.

---

## 13. Tests

**Unit (no DB):**
- `JobTransition` — `toArray`/`fromArray` round-trip; `isTerminal()` truth table.
- `ExceptionFingerprinter` — stable across runs; same-cause exceptions collapse to one fingerprint; different cause differs.
- `CorrelationExtractor` — non-whitelisted fields dropped; output keys ⊆ whitelist even when the job returns extras.
- `SequenceAssigner` — deterministic; redelivery reproduces the same sequence.

**Integration (real Postgres, skip when the `postgres` service is unreachable):**
- A job's five transitions → exactly one `job_state` row in the correct final state + five `job_transitions` rows + correct `job_correlation` rows.
- Re-delivering the same transitions changes nothing (idempotency).
- Partition-drop removes aged data.

**Non-blocking guarantee:**
- Bind a `TransitionBuffer`/store that throws; fire a transition through `QueueEventSubscriber`; assert no exception propagates and the worker path continues.

---

## 14. Deliverables

Installable package, backend-scoped migrations, config, passing tests, and a README section explaining (a) the storage-swap seam and (b) the buffer choice. **Not** built: query UI/API, OpenSearch backend (later phases).
