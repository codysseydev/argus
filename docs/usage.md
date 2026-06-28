# Usage

## Installation

```bash
composer require codysseydev/argus
```

Argus registers itself via Laravel's package auto-discovery (`Argus\ArgusServiceProvider`).
No manual provider registration is needed.

### Publish and migrate (Postgres)

```bash
php artisan vendor:publish --tag=argus-config
php artisan vendor:publish --tag=argus-postgres-migrations
php artisan migrate
```

### Publish and migrate (MySQL)

```bash
php artisan vendor:publish --tag=argus-config
# Edit config/argus.php: set 'store' => 'mysql'
php artisan vendor:publish --tag=argus-mysql-migrations
php artisan migrate
```

Migrations are backend-specific: only the migrations for the configured store are loaded and
published.

---

## How job lifecycle recording works

`Argus\Ingestion\QueueEventSubscriber` listens to five Laravel queue events:

| Event | Transition recorded |
|---|---|
| `JobQueued` | `queued` |
| `JobProcessing` | `processing` |
| `JobProcessed` | `processed` |
| `JobFailed` | `failed` |
| `JobReleasedAfterException` | `released` |

The subscriber is registered in `ArgusServiceProvider::boot()` and subscribes to Laravel's
event dispatcher automatically. No manual wiring is required in the host app.

Each event handler does a single `LPUSH` onto a Redis list and returns. Nothing is written to
the database on the hot path. If capturing fails for any reason, the exception is logged and
the job continues normally; Argus never breaks job processing.

Classes listed in `config('argus.capture.except')` are skipped entirely.

---

## Storage backends

Two backends are implemented. Select one via `config('argus.store')` (or `ARGUS_STORE`).

### Postgres (default)

Requires PostgreSQL 16+. Transitions are stored in a range-partitioned table (`job_transitions`
partitioned by `occurred_at`). Current job state is maintained in `job_state`. Correlation
identifiers are stored in `job_correlation`.

Connection: `ARGUS_PG_CONNECTION` (default: `pgsql`).

### MySQL

Requires MySQL 8+ (range partitioning on `occurred_at`). The same schema shape as Postgres
using MySQL-compatible DDL.

Connection: `ARGUS_MYSQL_CONNECTION` (default: `mysql`).

### Database tables

| Table | Purpose |
|---|---|
| `job_state` | Current-state view: one row per job, updated on each transition |
| `job_transitions` | Append-only lifecycle log, partitioned by day |
| `job_correlation` | Correlation identifier key/value pairs per job |
| `saved_searches` | Persisted named filters |
| `alert_rules` | Threshold alert rule configuration and runtime state |
| `alert_firings` | Append-only breach history |

---

## The Redis buffer

Listeners write to a Redis list, not to the database. The `argus:ship` daemon drains that
list and writes to the store. This keeps the capture path to an O(1) `LPUSH` so queue
workers are never slowed by database latency.

The buffer uses a reliable-queue pattern: items are moved atomically from the main list to an
inflight list (`argus:transitions:inflight` by default) before processing. After a successful
store write the shipper calls `ack()`, which removes items from the inflight list. If the
store write fails, items are not acked and remain in the inflight list to be retried. Nothing
is dropped.

The buffer is behind `Argus\Contracts\TransitionBuffer`. Only `redis` is implemented.

---

## Artisan commands

### `argus:ship`

```
php artisan argus:ship [--max-cycles=0] [--sleep=1]
```

Drains the Redis buffer and writes batches to the configured store. Intended to run as a
long-lived daemon under Supervisor alongside your queue workers.

- `--max-cycles`: number of drain cycles before exiting. `0` runs indefinitely (default).
- `--sleep`: seconds to sleep when the buffer is empty or a store write fails (default `1`).
- Batch size is controlled by `config('argus.buffer.redis.batch_size')` (`ARGUS_SHIP_BATCH`,
  default `500`).

### `argus:partitions` (Postgres)

Pre-creates daily partitions ahead of today and drops partitions older than
`config('argus.retention_days')`. Registered on the scheduler automatically (see
`config('argus.schedule')`). Run manually if needed.

### `argus:mysql-partitions` (MySQL)

Same as `argus:partitions` but for the MySQL backend.

### `argus:evaluate-alerts`

Runs one evaluation pass over every enabled alert rule. Registered on the scheduler
automatically (see `config('argus.alerting')`). Does no direct sink delivery; any breaching
rule dispatches a queued `Argus\Alerting\DeliverAlertJob`.

---

## Querying recorded data

Inject `Argus\Query\JobQueryService`. Build filters with `Argus\Query\FilterBuilder`. All
criteria are optional and ANDed together. The service returns DTOs, never raw rows.

```php
use Argus\Query\FilterBuilder;
use Argus\Query\JobQueryService;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;

public function __construct(private JobQueryService $argus) {}

// Search current job state. Returns list<JobSummary>.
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

// Replay one job's full lifecycle, ascending by sequence. Returns list<TransitionRecord>.
$history = $this->argus->getHistory($jobUuid);

// Group failures by exception fingerprint. Returns list<FailureGroup>.
$groups = $this->argus->groupFailures(
    FilterBuilder::make()
        ->between(CarbonImmutable::parse('-24 hours'), CarbonImmutable::now())
        ->build()
);
```

### `FilterBuilder` methods

| Method | Description |
|---|---|
| `jobClass(string)` | Filter by fully-qualified job class name |
| `queue(string)` | Filter by queue name |
| `tenant(string)` | Filter by tenant ID |
| `status(TransitionType)` | Filter by current status |
| `attemptBetween(int, int)` | Attempt count range (inclusive) |
| `attemptMin(int)` | Minimum attempt count |
| `attemptMax(int)` | Maximum attempt count |
| `between(CarbonImmutable, CarbonImmutable)` | Time window (since, until) |
| `since(CarbonImmutable)` | Window start |
| `until(CarbonImmutable)` | Window end |
| `correlation(string, string)` | Correlation key + value pair |
| `limit(int)` | Max results (default `100`) |
| `offset(int)` | Pagination offset (default `0`) |

`TransitionType` values: `QUEUED`, `PROCESSING`, `PROCESSED`, `FAILED`, `RELEASED`.

### DTOs

**`Argus\Query\JobSummary`** - returned by `search()`

| Property | Type | Notes |
|---|---|---|
| `$jobUuid` | `string` | |
| `$jobClass` | `string` | |
| `$queue` | `string` | |
| `$tenantId` | `?string` | |
| `$status` | `string` | One of the `TransitionType` string values |
| `$attempts` | `int` | |
| `$dispatchedAt` | `?CarbonImmutable` | |
| `$finishedAt` | `?CarbonImmutable` | `null` when in-flight |
| `$durationMs` | `?int` | Execution time in milliseconds |
| `$exceptionFingerprint` | `?string` | |
| `isInFlight()` | `bool` | `true` when `$finishedAt` is `null` |

**`Argus\Query\TransitionRecord`** - returned by `getHistory()`

| Property | Type |
|---|---|
| `$jobUuid` | `string` |
| `$sequence` | `int` |
| `$transition` | `TransitionType` |
| `$attempt` | `int` |
| `$occurredAt` | `CarbonImmutable` |
| `$durationMs` | `?int` |
| `$exceptionFingerprint` | `?string` |
| `$exceptionMessage` | `?string` (scrubbed at ingestion) |

**`Argus\Query\FailureGroup`** - returned by `groupFailures()`

| Property | Type |
|---|---|
| `$fingerprint` | `string` |
| `$representativeMessage` | `?string` (scrubbed) |
| `$count` | `int` |
| `$firstSeen` | `CarbonImmutable` |
| `$lastSeen` | `CarbonImmutable` |

### Additional query methods on `JobQueryService`

| Method | Returns | Notes |
|---|---|---|
| `count(JobFilter)` | `int` | Total matching rows, ignoring limit/offset |
| `failureRate(JobFilter)` | `float` | Percentage (0-100) of matching jobs that failed |
| `countStuck(JobFilter, CarbonImmutable)` | `int` | Jobs still processing, dispatched before `$stuckBefore` |
| `latencyPercentile(JobFilter, float)` | `?float` | Execution duration at the given percentile (0-1), in ms |

---

## Saved searches

A saved search persists a named `JobFilter` for reuse. Inject
`Argus\SavedSearches\SavedSearchService`.

```php
use Argus\Query\FilterBuilder;
use Argus\SavedSearches\SavedSearchService;
use Argus\Support\TransitionType;

public function __construct(private SavedSearchService $searches) {}

$saved = $this->searches->create(
    'failed-emails',
    FilterBuilder::make()->queue('emails')->status(TransitionType::FAILED)->build(),
);

$all  = $this->searches->all();            // list<SavedSearch>
$one  = $this->searches->find($saved->id); // ?SavedSearch
$this->searches->update($saved->id, 'failed-emails', $newFilter);
$this->searches->delete($saved->id);

// Re-run it. Returns list<JobSummary> identical to running the filter inline.
$jobs = $this->searches->results($saved->id);
```

`SavedSearch` properties: `$id` (string UUID), `$name` (string), `$filter` (JobFilter),
`$createdAt`, `$updatedAt`.

The filter is serialized via `Argus\Query\FilterCodec` so a reconstructed filter is equal to
the original. Filters stored in saved searches should not carry frozen `since`/`until` values
when they will be used as alert rule targets; the evaluator stamps its own rolling window at
evaluation time.

---

## Alerting

Alert rules attach to saved searches. The evaluator measures a condition over the saved
search's filter within a rolling window and fires when the condition breaches the threshold.
Inject `Argus\Alerting\AlertService`.

### Creating a rule

```php
use Argus\Alerting\AlertComparison;
use Argus\Alerting\AlertConditionType;
use Argus\Alerting\AlertService;

public function __construct(private AlertService $alerts) {}

$rule = $this->alerts->attach(
    savedSearchId: $saved->id,
    name: 'too-many-failed-emails',
    threshold: 50,
    windowSeconds: 900,        // 15-minute rolling window
    cooldownSeconds: 1800,     // suppress re-alerts within 30 minutes
    sinks: ['slack'],          // keys from config('argus.alerting.sinks')
    enabled: true,
    conditionType: AlertConditionType::COUNT,       // default
    comparison: AlertComparison::GREATER_THAN,      // default
    stuckSeconds: null,                             // only for STUCK_COUNT
);
```

### Managing rules

```php
$this->alerts->all();                             // list<AlertRule>
$this->alerts->find($id);                         // ?AlertRule
$this->alerts->forSavedSearch($savedSearchId);    // list<AlertRule>
$this->alerts->update($id, $name, $threshold, $windowSeconds, $cooldownSeconds, $sinks, $enabled, $conditionType, $comparison, $stuckSeconds);
$this->alerts->delete($id);
```

### `AlertRule` properties

| Property | Type |
|---|---|
| `$id` | `string` UUID |
| `$savedSearchId` | `string` UUID |
| `$name` | `string` |
| `$threshold` | `int` |
| `$conditionType` | `AlertConditionType` |
| `$comparison` | `AlertComparison` |
| `$stuckSeconds` | `?int` (STUCK_COUNT only) |
| `$windowSeconds` | `int` |
| `$cooldownSeconds` | `int` |
| `$sinks` | `list<string>` |
| `$enabled` | `bool` |
| `$state` | `AlertState` (`ok` or `breaching`) |
| `$lastNotifiedAt` | `?CarbonImmutable` |
| `$lastResultCount` | `?int` |
| `$lastEvaluatedAt` | `?CarbonImmutable` |

### Condition types (`AlertConditionType`)

| Case | Value | Measures |
|---|---|---|
| `COUNT` | `'count'` | Number of jobs matching the filter in the window |
| `FAILURE_RATE` | `'failure_rate'` | Percentage (0-100) of matching jobs that failed |
| `STUCK_COUNT` | `'stuck_count'` | Jobs still processing, dispatched before `stuckSeconds` ago |
| `LATENCY_P95` | `'latency_p95'` | 95th-percentile execution duration (ms) of matching jobs |

### Comparison operators (`AlertComparison`)

| Case | Value | Fires when |
|---|---|---|
| `GREATER_THAN` | `'gt'` | observed value > threshold |
| `LESS_THAN` | `'lt'` | observed value < threshold |

### Alert state machine

The evaluator alerts only on the transition from OK to BREACHING. While a condition remains
continuously breaching the rule does not re-alert. After the condition recovers (drops to or
below threshold for `GREATER_THAN`, or rises to or above threshold for `LESS_THAN`), the
rule returns to OK. A subsequent breach is treated as a new incident.

`cooldownSeconds` additionally suppresses a fresh OK-to-BREACHING transition if it occurs
within `cooldownSeconds` of the last notification.

### Alert firing history

Every time a rule fires (the OK-to-BREACHING edge), a row is appended to `alert_firings`.
The history is never mutated.

```php
$this->alerts->listFirings($ruleId, limit: 100);  // list<AlertFiring>, most recent first
$this->alerts->recentFirings(limit: 100);          // across all rules, most recent first
```

`AlertFiring` properties: `$id` (int), `$alertRuleId` (string), `$conditionType` (string),
`$observedValue` (float), `$threshold` (int), `$windowSeconds` (int), `$firedAt` (CarbonImmutable).

### Built-in sinks

Two sinks ship in the package and are registered automatically when configured:

- **Slack** (`'slack'`): posts to an incoming webhook URL.
- **Webhook** (`'webhook'`): posts a JSON payload to any HTTP endpoint, with optional headers.

### Adding a custom sink

Implement `Argus\Contracts\AlertSink` and register it on the `AlertSinkRegistry` singleton
from your service provider:

```php
use Argus\Alerting\AlertNotification;
use Argus\Alerting\AlertSinkRegistry;
use Argus\Contracts\AlertSink;

final readonly class PagerDutySink implements AlertSink
{
    public function name(): string
    {
        return 'pagerduty'; // the key rules reference in their sinks list
    }

    public function send(AlertNotification $notification): void
    {
        // Throw on failure so the queued DeliverAlertJob retries.
    }
}

// In your AppServiceProvider::boot():
public function boot(AlertSinkRegistry $registry): void
{
    $registry->register(new PagerDutySink(/* ... */));
}
```

Delivery is always dispatched as a queued `Argus\Alerting\DeliverAlertJob`. The evaluator
never calls a sink directly, so a down or slow sink cannot block the evaluation loop.

---

## Correlation identifiers

Argus only captures correlation identifiers explicitly listed in
`config('argus.correlation.fields')`. Anything not on that list is never stored.

```php
// config/argus.php
'correlation' => [
    'fields' => ['request_id', 'trace_id'],
],
```

Jobs expose correlation values as public properties matching the field names, or by
implementing `Argus\Support\Contracts\ProvidesCorrelationIds`.

---

## Multi-tenancy

Set `config('argus.tenant.resolver')` to a class implementing
`Argus\Support\Contracts\TenantResolver`:

```php
interface TenantResolver
{
    public function resolve(object $job): ?string;
}
```

The resolved value is stored as `tenant_id` on each transition and is filterable via
`FilterBuilder::tenant()`. When no resolver is configured, `NullTenantResolver` returns
`null` for every job.

---

## What Argus never stores

Argus never writes raw job payloads. Only the correlation identifiers explicitly whitelisted
in `config('argus.correlation.fields')` are captured. Exception messages are the one
free-text field stored; they are scrubbed at ingestion before being written: emails, UUIDs,
long hex tokens, and long digit runs are replaced with `[email]`, `[uuid]`, `[hex]`, and
`[id]` respectively. Messages are also truncated to `config('argus.exception_message.max_length')`
characters before scrubbing.
