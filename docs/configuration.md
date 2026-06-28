# Configuration

Publish the config file:

```bash
php artisan vendor:publish --tag=argus-config
```

The file is written to `config/argus.php`.

---

## `store`

**Type:** `string` | **Default:** `'postgres'` | **Env:** `ARGUS_STORE`

Which storage backend to use. Valid values are `'postgres'` and `'mysql'`. Controls which
`TransitionStore`, `TransitionQuery`, `SavedSearchStore`, `AlertRuleStore`, and
`AlertFiringStore` implementations are bound, and which set of migrations is loaded and
published.

---

## `stores.postgres`

### `stores.postgres.connection`

**Type:** `string` | **Default:** `'pgsql'` | **Env:** `ARGUS_PG_CONNECTION`

The Laravel database connection name to use for all Postgres reads and writes.

### `stores.postgres.precreate_partitions_ahead`

**Type:** `int` | **Default:** `2`

How many daily partitions ahead of today to pre-create when `argus:partitions` runs.

---

## `stores.mysql`

### `stores.mysql.connection`

**Type:** `string` | **Default:** `'mysql'` | **Env:** `ARGUS_MYSQL_CONNECTION`

The Laravel database connection name to use for all MySQL reads and writes.

### `stores.mysql.precreate_partitions_ahead`

**Type:** `int` | **Default:** `2`

How many daily partitions ahead of today to pre-create when `argus:mysql-partitions` runs.

---

## `retention_days`

**Type:** `int` | **Default:** `30` | **Env:** `ARGUS_RETENTION_DAYS`

Days of transition history retained. `argus:partitions` (or `argus:mysql-partitions`) drops
whole daily partitions older than this threshold. Changing this value changes what the next
maintenance run drops; no code change is needed.

---

## `schedule`

Controls whether the package self-registers partition maintenance on Laravel's scheduler.

### `schedule.enabled`

**Type:** `bool` | **Default:** `true` | **Env:** `ARGUS_SCHEDULE`

When `true`, the service provider registers the appropriate partition command on the
scheduler so the host app does not have to. Set to `false` to wire the schedule yourself
in `routes/console.php`.

### `schedule.partitions_at`

**Type:** `string` | **Default:** `'00:10'` | **Env:** `ARGUS_PARTITIONS_AT`

Daily time (HH:MM, 24-hour) at which partition maintenance runs. Passed to
`Schedule::command()->dailyAt()`.

---

## `alerting`

### `alerting.enabled`

**Type:** `bool` | **Default:** `true` | **Env:** `ARGUS_ALERTING`

When `true`, the service provider registers `argus:evaluate-alerts` on Laravel's scheduler
at the cadence below. Set to `false` to register it yourself.

### `alerting.cadence`

**Type:** `string` | **Default:** `'*/5 * * * *'` | **Env:** `ARGUS_ALERT_CADENCE`

Cron expression controlling how often alert rules are evaluated. Default is every 5 minutes.

### `alerting.sinks.slack.webhook_url`

**Type:** `string|null` | **Default:** `null` | **Env:** `ARGUS_SLACK_WEBHOOK_URL`

Incoming webhook URL for the built-in Slack sink. The sink is only registered when this is a
non-empty string. Rules reference this sink via the key `'slack'`.

### `alerting.sinks.webhook.url`

**Type:** `string|null` | **Default:** `null` | **Env:** `ARGUS_ALERT_WEBHOOK_URL`

Endpoint URL for the built-in generic webhook sink. Only registered when non-empty. Rules
reference it via the key `'webhook'`.

### `alerting.sinks.webhook.headers`

**Type:** `array` | **Default:** `[]`

Additional HTTP headers sent with each webhook delivery. Useful for authorization tokens.

---

## `buffer`

### `buffer.driver`

**Type:** `string` | **Default:** `'redis'` | **Env:** `ARGUS_BUFFER`

Buffer implementation to use. Only `'redis'` is currently implemented.

### `buffer.redis.connection`

**Type:** `string` | **Default:** `'default'` | **Env:** `ARGUS_REDIS_CONNECTION`

The Laravel Redis connection name used by the buffer.

### `buffer.redis.key`

**Type:** `string` | **Default:** `'argus:transitions'`

Redis key for the main buffer list. The inflight list uses `<key>:inflight`.

### `buffer.redis.batch_size`

**Type:** `int` | **Default:** `500` | **Env:** `ARGUS_SHIP_BATCH`

Maximum number of transitions the shipper drains per cycle.

---

## `correlation`

### `correlation.fields`

**Type:** `list<string>` | **Default:** `[]`

Allowlist of correlation identifier keys captured off jobs. Only keys listed here are ever
stored; anything absent from this list is never captured. Example: `['request_id', 'trace_id',
'tenant_id']`. Jobs must expose these keys as public properties or via
`Argus\Support\Contracts\ProvidesCorrelationIds`.

---

## `tenant`

### `tenant.resolver`

**Type:** `class-string<Argus\Support\Contracts\TenantResolver>|null` | **Default:** `null`

Optional class that resolves a tenant ID from a job instance. When `null`, the built-in
`NullTenantResolver` is used (always returns `null`). Implement
`Argus\Support\Contracts\TenantResolver` and set this to your class name to populate
`tenant_id` on captured transitions.

---

## `fingerprint`

### `fingerprint.frames`

**Type:** `int` | **Default:** `5` | **Env:** `ARGUS_FINGERPRINT_FRAMES`

Number of stack frames used when computing an exception fingerprint. More frames produce
finer-grained grouping; fewer frames collapse more variants into the same group.

---

## `exception_message`

### `exception_message.max_length`

**Type:** `int` | **Default:** `1000` | **Env:** `ARGUS_EXCEPTION_MESSAGE_MAX`

Maximum length of the exception message stored per transition. Longer messages are truncated
before scrubbing.

---

## `capture`

### `capture.except`

**Type:** `list<class-string>` | **Default:** Argus's own internal commands and jobs

Job or command class names that are never observed. The default list contains Argus's own
shipper, partition commands, alert evaluator, and delivery job so the package does not
observe itself. Add any other classes you want excluded.

---

## Environment variable summary

| Env var | Config key | Default |
|---|---|---|
| `ARGUS_STORE` | `store` | `postgres` |
| `ARGUS_PG_CONNECTION` | `stores.postgres.connection` | `pgsql` |
| `ARGUS_MYSQL_CONNECTION` | `stores.mysql.connection` | `mysql` |
| `ARGUS_RETENTION_DAYS` | `retention_days` | `30` |
| `ARGUS_SCHEDULE` | `schedule.enabled` | `true` |
| `ARGUS_PARTITIONS_AT` | `schedule.partitions_at` | `00:10` |
| `ARGUS_ALERTING` | `alerting.enabled` | `true` |
| `ARGUS_ALERT_CADENCE` | `alerting.cadence` | `*/5 * * * *` |
| `ARGUS_SLACK_WEBHOOK_URL` | `alerting.sinks.slack.webhook_url` | `null` |
| `ARGUS_ALERT_WEBHOOK_URL` | `alerting.sinks.webhook.url` | `null` |
| `ARGUS_BUFFER` | `buffer.driver` | `redis` |
| `ARGUS_REDIS_CONNECTION` | `buffer.redis.connection` | `default` |
| `ARGUS_SHIP_BATCH` | `buffer.redis.batch_size` | `500` |
| `ARGUS_FINGERPRINT_FRAMES` | `fingerprint.frames` | `5` |
| `ARGUS_EXCEPTION_MESSAGE_MAX` | `exception_message.max_length` | `1000` |
