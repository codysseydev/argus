# Argus Phase 1 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Build the `acme/argus` Laravel package: a queue-observability ingestion pipeline that records the lifecycle of queued jobs into PostgreSQL behind a swappable storage interface, never blocking the worker.

**Architecture:** Laravel queue-event listeners build immutable `JobTransition` DTOs and push them to a Redis-list buffer (O(1), non-blocking). A dedicated `argus:ship` daemon drains the buffer in batches and writes to a `TransitionStore` (Postgres implementation: convergent `job_state` upsert + append-only partitioned `job_transitions` + `job_correlation` child table). Storage and buffer are resolved from config so backends swap with zero ingestion changes.

**Tech Stack:** PHP `^8.5`, `illuminate/* ^13.0`, PostgreSQL 16 (RANGE partitioning), Redis, Orchestra Testbench, PHPUnit, Laravel Pint. All commands run inside the spin `php` service via `spin run php ...`.

**Spec:** `docs/superpowers/specs/2026-05-31-argus-phase1-design.md`

---

## Conventions for the implementing engineer

- **Never run `php`/`composer`/`phpunit`/`pint` on the host.** Always `spin run php <cmd>`. Start services first with `spin up -d` (brings up `php`, `postgres`, `redis`).
- Every PHP file starts with `declare(strict_types=1);`.
- Production classes are `final`; immutable value objects are `final readonly`.
- No em dashes in any prose/comments/docs (project style rule).
- TDD: write the failing test, run it red, implement, run it green, commit.
- Unit tests need no services. Integration tests (`tests/Integration/`) auto-skip when Postgres/Redis are unreachable.

### Known version unknowns (resolve at first `composer install`)
- `orchestra/testbench` and `phpunit/phpunit` majors for Laravel 13 are assumed `^11.0` and `^12.0`. If `composer install` fails to resolve, run `spin run php composer require --dev "orchestra/testbench:*"` to discover the correct constraint and pin it.
- `serversideup/php:8.5-cli` image tag is assumed. If it is not published, bump to the nearest published 8.x-cli tag in `docker-compose.yml` (one line).
- `Illuminate\Queue\Events\JobQueued` constructor argument order is version-sensitive. Task 13's non-blocking test constructs one directly; if the constructor signature differs when you first run the test, adjust the positional args (the test's intent is unchanged).

---

## File structure

| File | Responsibility |
|---|---|
| `composer.json` | Package metadata, deps, PSR-4, package discovery |
| `docker-compose.yml` | spin services: `php`, `postgres`, `redis` |
| `phpunit.xml.dist` | Unit + Integration testsuites, env defaults |
| `config/argus.php` | store, buffer, correlation whitelist, retention, fingerprint, capture-except |
| `database/migrations/postgres/0001_create_job_state_table.php` | current-state table |
| `database/migrations/postgres/0002_create_job_transitions_table.php` | partitioned history parent (raw SQL) |
| `database/migrations/postgres/0003_create_job_correlation_table.php` | correlation child table |
| `src/ArgusServiceProvider.php` | bindings (store/buffer swap), config + migration publish, event subscribe, commands |
| `src/Contracts/TransitionStore.php` | write contract (ingestion depends only on this) |
| `src/Contracts/TransitionQuery.php` | read contract (Phase 2 placeholder) |
| `src/Contracts/TransitionBuffer.php` | buffer seam (push/drain/ack) |
| `src/Support/TransitionType.php` | lifecycle enum |
| `src/Support/JobTransition.php` | immutable DTO + toArray/fromArray/isTerminal |
| `src/Support/SequenceAssigner.php` | deterministic per-job sequence |
| `src/Support/ExceptionFingerprinter.php` | stable exception fingerprint |
| `src/Support/CorrelationExtractor.php` | whitelisted-only correlation extraction |
| `src/Support/Contracts/ProvidesCorrelationIds.php` | opt-in job interface |
| `src/Support/Contracts/TenantResolver.php` | opt-in tenant resolution |
| `src/Support/NullTenantResolver.php` | default no-op resolver |
| `src/Ingestion/QueueEventSubscriber.php` | 5 listeners build + push transitions, swallow errors |
| `src/Ingestion/RedisListBuffer.php` | default TransitionBuffer (Redis list + inflight) |
| `src/Ingestion/ShipTransitionsCommand.php` | `argus:ship` daemon drainer |
| `src/Storage/Postgres/PostgresTransitionStore.php` | Postgres TransitionStore |
| `src/Storage/Postgres/PartitionManager.php` | create-ahead + drop-aged partitions |
| `src/Storage/Postgres/ManagePartitionsCommand.php` | `argus:partitions` |
| `tests/TestCase.php` | Testbench base, pgsql_test connection |
| `tests/IntegrationTestCase.php` | skips when Postgres unreachable, fresh-migrates |
| `tests/Unit/*`, `tests/Integration/*` | tests |

---

## Task 1: Package scaffold and green test harness

**Files:**
- Create: `composer.json`, `docker-compose.yml`, `phpunit.xml.dist`, `.gitignore` (exists), `pint.json`
- Create: `tests/TestCase.php`, `tests/Unit/SmokeTest.php`
- Create: `src/ArgusServiceProvider.php` (minimal), `config/argus.php` (minimal placeholder, fully populated in Task 8)

- [ ] **Step 1: Write `composer.json`**

```json
{
    "name": "acme/argus",
    "description": "Queue observability: records the lifecycle of queued jobs into a searchable store.",
    "type": "library",
    "license": "MIT",
    "require": {
        "php": "^8.5",
        "illuminate/console": "^13.0",
        "illuminate/contracts": "^13.0",
        "illuminate/database": "^13.0",
        "illuminate/queue": "^13.0",
        "illuminate/redis": "^13.0",
        "illuminate/support": "^13.0"
    },
    "require-dev": {
        "laravel/pint": "^1.0",
        "orchestra/testbench": "^11.0",
        "phpunit/phpunit": "^12.0"
    },
    "autoload": {
        "psr-4": {
            "Argus\\": "src/"
        }
    },
    "autoload-dev": {
        "psr-4": {
            "Argus\\Tests\\": "tests/"
        }
    },
    "extra": {
        "laravel": {
            "providers": [
                "Argus\\ArgusServiceProvider"
            ]
        }
    },
    "scripts": {
        "test": "phpunit"
    },
    "minimum-stability": "stable",
    "prefer-stable": true,
    "config": {
        "sort-packages": true
    }
}
```

- [ ] **Step 2: Write `docker-compose.yml` (spin services)**

```yaml
services:
  php:
    image: serversideup/php:8.5-cli
    volumes:
      - .:/var/www/html
    working_dir: /var/www/html
    environment:
      DB_PG_HOST: postgres
      DB_PG_PORT: 5432
      DB_PG_DATABASE: testing
      DB_PG_USERNAME: argus
      DB_PG_PASSWORD: argus
      REDIS_HOST: redis
      REDIS_PORT: 6379
    depends_on:
      - postgres
      - redis

  postgres:
    image: postgres:16-alpine
    environment:
      POSTGRES_DB: testing
      POSTGRES_USER: argus
      POSTGRES_PASSWORD: argus
    ports:
      - "5432:5432"

  redis:
    image: redis:7-alpine
    ports:
      - "6379:6379"
```

- [ ] **Step 3: Write `pint.json`**

```json
{
    "preset": "laravel"
}
```

- [ ] **Step 4: Write `phpunit.xml.dist`**

```xml
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="vendor/phpunit/phpunit/phpunit.xsd"
         bootstrap="vendor/autoload.php"
         colors="true"
         failOnWarning="true">
    <testsuites>
        <testsuite name="Unit">
            <directory>tests/Unit</directory>
        </testsuite>
        <testsuite name="Integration">
            <directory>tests/Integration</directory>
        </testsuite>
    </testsuites>
    <source>
        <include>
            <directory>src</directory>
        </include>
    </source>
    <php>
        <env name="DB_PG_HOST" value="postgres"/>
        <env name="DB_PG_PORT" value="5432"/>
        <env name="DB_PG_DATABASE" value="testing"/>
        <env name="DB_PG_USERNAME" value="argus"/>
        <env name="DB_PG_PASSWORD" value="argus"/>
        <env name="REDIS_HOST" value="redis"/>
        <env name="REDIS_PORT" value="6379"/>
    </php>
</phpunit>
```

- [ ] **Step 5: Write minimal `config/argus.php` (placeholder, expanded in Task 8)**

```php
<?php

declare(strict_types=1);

return [
    'store' => env('ARGUS_STORE', 'postgres'),
];
```

- [ ] **Step 6: Write minimal `src/ArgusServiceProvider.php`**

```php
<?php

declare(strict_types=1);

namespace Argus;

use Illuminate\Support\ServiceProvider;

final class ArgusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/argus.php', 'argus');
    }

    public function boot(): void
    {
        //
    }
}
```

- [ ] **Step 7: Write `tests/TestCase.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests;

use Argus\ArgusServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [ArgusServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('argus.store', 'postgres');
        $app['config']->set('argus.stores.postgres.connection', 'pgsql_test');
        $app['config']->set('database.connections.pgsql_test', [
            'driver' => 'pgsql',
            'host' => env('DB_PG_HOST', '127.0.0.1'),
            'port' => (int) env('DB_PG_PORT', 5432),
            'database' => env('DB_PG_DATABASE', 'testing'),
            'username' => env('DB_PG_USERNAME', 'argus'),
            'password' => env('DB_PG_PASSWORD', 'argus'),
            'charset' => 'utf8',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
    }
}
```

- [ ] **Step 8: Write `tests/Unit/SmokeTest.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit;

use Argus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class SmokeTest extends TestCase
{
    #[Test]
    public function the_package_boots(): void
    {
        $this->assertSame('postgres', config('argus.store'));
    }
}
```

- [ ] **Step 9: Bring services up and install**

Run:
```bash
spin up -d
spin run php composer install
```
Expected: dependencies resolve and install. If resolution fails on testbench/phpunit, see "Known version unknowns" above and re-pin.

- [ ] **Step 10: Run the smoke test**

Run: `spin run php ./vendor/bin/phpunit --testsuite Unit`
Expected: PASS (1 test).

- [ ] **Step 11: Commit**

```bash
git add -A
git commit -m "feat: scaffold argus package with spin/docker test harness"
```

---

## Task 2: TransitionType enum

**Files:**
- Create: `src/Support/TransitionType.php`
- Test: `tests/Unit/Support/TransitionTypeTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\TransitionType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TransitionTypeTest extends TestCase
{
    #[Test]
    public function it_exposes_the_five_lifecycle_states(): void
    {
        $this->assertSame('queued', TransitionType::QUEUED->value);
        $this->assertSame('processing', TransitionType::PROCESSING->value);
        $this->assertSame('processed', TransitionType::PROCESSED->value);
        $this->assertSame('failed', TransitionType::FAILED->value);
        $this->assertSame('released', TransitionType::RELEASED->value);
    }

    #[Test]
    public function it_round_trips_from_value(): void
    {
        $this->assertSame(TransitionType::FAILED, TransitionType::from('failed'));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter TransitionTypeTest`
Expected: FAIL ("Class ... TransitionType not found").

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace Argus\Support;

enum TransitionType: string
{
    case QUEUED = 'queued';
    case PROCESSING = 'processing';
    case PROCESSED = 'processed';
    case FAILED = 'failed';
    case RELEASED = 'released';
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter TransitionTypeTest`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add TransitionType lifecycle enum"
```

---

## Task 3: JobTransition DTO

**Files:**
- Create: `src/Support/JobTransition.php`
- Test: `tests/Unit/Support/JobTransitionTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobTransitionTest extends TestCase
{
    private function make(TransitionType $type): JobTransition
    {
        return new JobTransition(
            jobUuid: 'job-uuid-1',
            sequence: 23,
            transition: $type,
            jobClass: 'App\\Jobs\\SendInvoice',
            queue: 'billing',
            tenantId: 'tenant-9',
            attempt: 2,
            occurredAt: CarbonImmutable::parse('2026-05-31T10:00:00+00:00'),
            durationMs: 1200,
            exceptionFingerprint: 'abc123',
            exceptionMessage: 'boom',
            correlationIds: ['request_id' => 'r-1', 'trace_id' => 't-1'],
        );
    }

    #[Test]
    public function it_round_trips_through_to_array_and_from_array(): void
    {
        $original = $this->make(TransitionType::FAILED);

        $restored = JobTransition::fromArray($original->toArray());

        $this->assertEquals($original->toArray(), $restored->toArray());
    }

    #[Test]
    public function processed_and_failed_are_terminal(): void
    {
        $this->assertTrue($this->make(TransitionType::PROCESSED)->isTerminal());
        $this->assertTrue($this->make(TransitionType::FAILED)->isTerminal());
    }

    #[Test]
    public function queued_processing_and_released_are_not_terminal(): void
    {
        $this->assertFalse($this->make(TransitionType::QUEUED)->isTerminal());
        $this->assertFalse($this->make(TransitionType::PROCESSING)->isTerminal());
        $this->assertFalse($this->make(TransitionType::RELEASED)->isTerminal());
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter JobTransitionTest`
Expected: FAIL ("Class ... JobTransition not found").

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace Argus\Support;

use Carbon\CarbonImmutable;

final readonly class JobTransition
{
    /**
     * @param  array<string, string>  $correlationIds
     */
    public function __construct(
        public string $jobUuid,
        public int $sequence,
        public TransitionType $transition,
        public string $jobClass,
        public string $queue,
        public ?string $tenantId,
        public int $attempt,
        public CarbonImmutable $occurredAt,
        public ?int $durationMs,
        public ?string $exceptionFingerprint,
        public ?string $exceptionMessage,
        public array $correlationIds,
    ) {}

    public function isTerminal(): bool
    {
        return in_array($this->transition, [TransitionType::PROCESSED, TransitionType::FAILED], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'job_uuid' => $this->jobUuid,
            'sequence' => $this->sequence,
            'transition' => $this->transition->value,
            'job_class' => $this->jobClass,
            'queue' => $this->queue,
            'tenant_id' => $this->tenantId,
            'attempt' => $this->attempt,
            'occurred_at' => $this->occurredAt->toIso8601String(),
            'duration_ms' => $this->durationMs,
            'exception_fingerprint' => $this->exceptionFingerprint,
            'exception_message' => $this->exceptionMessage,
            'correlation_ids' => $this->correlationIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            jobUuid: (string) $data['job_uuid'],
            sequence: (int) $data['sequence'],
            transition: TransitionType::from((string) $data['transition']),
            jobClass: (string) $data['job_class'],
            queue: (string) $data['queue'],
            tenantId: $data['tenant_id'] ?? null,
            attempt: (int) $data['attempt'],
            occurredAt: CarbonImmutable::parse((string) $data['occurred_at']),
            durationMs: isset($data['duration_ms']) ? (int) $data['duration_ms'] : null,
            exceptionFingerprint: $data['exception_fingerprint'] ?? null,
            exceptionMessage: $data['exception_message'] ?? null,
            correlationIds: $data['correlation_ids'] ?? [],
        );
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter JobTransitionTest`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add immutable JobTransition DTO"
```

---

## Task 4: SequenceAssigner

**Files:**
- Create: `src/Support/SequenceAssigner.php`
- Test: `tests/Unit/Support/SequenceAssignerTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\SequenceAssigner;
use Argus\Support\TransitionType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SequenceAssignerTest extends TestCase
{
    #[Test]
    public function it_assigns_deterministic_sequences_per_attempt_and_kind(): void
    {
        $assigner = new SequenceAssigner();

        $this->assertSame(0, $assigner->assign(TransitionType::QUEUED, 0));
        $this->assertSame(11, $assigner->assign(TransitionType::PROCESSING, 1));
        $this->assertSame(13, $assigner->assign(TransitionType::FAILED, 1));
        $this->assertSame(14, $assigner->assign(TransitionType::RELEASED, 1));
        $this->assertSame(21, $assigner->assign(TransitionType::PROCESSING, 2));
    }

    #[Test]
    public function redelivery_of_the_same_event_reproduces_the_same_sequence(): void
    {
        $assigner = new SequenceAssigner();

        $first = $assigner->assign(TransitionType::FAILED, 2);
        $second = $assigner->assign(TransitionType::FAILED, 2);

        $this->assertSame($first, $second);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter SequenceAssignerTest`
Expected: FAIL ("Class ... SequenceAssigner not found").

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace Argus\Support;

final class SequenceAssigner
{
    private const ORDINALS = [
        'queued' => 0,
        'processing' => 1,
        'processed' => 2,
        'failed' => 3,
        'released' => 4,
    ];

    public function assign(TransitionType $transition, int $attempt): int
    {
        return $attempt * 10 + self::ORDINALS[$transition->value];
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter SequenceAssignerTest`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add deterministic SequenceAssigner"
```

---

## Task 5: ExceptionFingerprinter

**Files:**
- Create: `src/Support/ExceptionFingerprinter.php`
- Test: `tests/Unit/Support/ExceptionFingerprinterTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\ExceptionFingerprinter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExceptionFingerprinterTest extends TestCase
{
    private function throwFromHelper(string $message): \Throwable
    {
        try {
            // Same code path each call; only the message (variable detail) differs.
            throw new RuntimeException($message);
        } catch (\Throwable $e) {
            return $e;
        }
    }

    #[Test]
    public function the_same_root_cause_produces_a_stable_fingerprint_across_runs(): void
    {
        $fp = new ExceptionFingerprinter(5, '');

        $a = $fp->fingerprint($this->throwFromHelper('user 1 failed'));
        $b = $fp->fingerprint($this->throwFromHelper('user 99999 failed'));

        $this->assertSame($a, $b, 'Same code path + class must collapse despite different messages');
    }

    #[Test]
    public function a_different_exception_class_produces_a_different_fingerprint(): void
    {
        $fp = new ExceptionFingerprinter(5, '');

        $runtime = $fp->fingerprint(new RuntimeException('x'));
        $logic = $fp->fingerprint(new \LogicException('x'));

        $this->assertNotSame($runtime, $logic);
    }

    #[Test]
    public function it_returns_a_short_hex_string(): void
    {
        $fp = new ExceptionFingerprinter(5, '');

        $value = $fp->fingerprint(new RuntimeException('x'));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $value);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter ExceptionFingerprinterTest`
Expected: FAIL ("Class ... ExceptionFingerprinter not found").

- [ ] **Step 3: Implement**

```php
<?php

declare(strict_types=1);

namespace Argus\Support;

use Throwable;

final class ExceptionFingerprinter
{
    public function __construct(
        private int $frames = 5,
        private string $basePath = '',
    ) {}

    public function fingerprint(Throwable $e): string
    {
        $parts = [$e::class];

        foreach (array_slice($e->getTrace(), 0, $this->frames) as $frame) {
            $file = (string) ($frame['file'] ?? '');
            if ($this->basePath !== '' && str_starts_with($file, $this->basePath)) {
                $file = substr($file, strlen($this->basePath));
            }
            $function = ($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '');
            $parts[] = $this->normalize($file.'::'.$function);
        }

        return substr(sha1(implode('|', $parts)), 0, 16);
    }

    private function normalize(string $value): string
    {
        // Strip variable detail: hex addresses and numeric IDs (and implicitly line numbers,
        // which are never part of this string). Message is intentionally never included.
        $value = preg_replace('/0x[0-9a-f]+/i', '', $value) ?? $value;

        return preg_replace('/\d+/', '', $value) ?? $value;
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter ExceptionFingerprinterTest`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add stable ExceptionFingerprinter"
```

---

## Task 6: Correlation extraction (job-side contracts + extractor)

**Files:**
- Create: `src/Support/Contracts/ProvidesCorrelationIds.php`
- Create: `src/Support/Contracts/TenantResolver.php`
- Create: `src/Support/NullTenantResolver.php`
- Create: `src/Support/CorrelationExtractor.php`
- Test: `tests/Unit/Support/CorrelationExtractorTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\Contracts\ProvidesCorrelationIds;
use Argus\Support\CorrelationExtractor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CorrelationExtractorTest extends TestCase
{
    #[Test]
    public function it_keeps_only_whitelisted_keys_from_the_correlation_method(): void
    {
        $extractor = new CorrelationExtractor(['request_id', 'trace_id']);

        $job = new class implements ProvidesCorrelationIds
        {
            public function correlationIds(): array
            {
                return [
                    'request_id' => 'r-1',
                    'trace_id' => 't-1',
                    'secret_token' => 'LEAK',   // not whitelisted
                    'card_number' => '4111111', // not whitelisted
                ];
            }
        };

        $result = $extractor->extract($job);

        $this->assertSame(['request_id' => 'r-1', 'trace_id' => 't-1'], $result);
        $this->assertArrayNotHasKey('secret_token', $result);
        $this->assertArrayNotHasKey('card_number', $result);
    }

    #[Test]
    public function it_reads_whitelisted_public_properties(): void
    {
        $extractor = new CorrelationExtractor(['tenant_id']);

        $job = new class
        {
            public string $tenant_id = 'tenant-7';
            public string $password = 'LEAK';
        };

        $this->assertSame(['tenant_id' => 'tenant-7'], $extractor->extract($job));
    }

    #[Test]
    public function an_empty_whitelist_captures_nothing(): void
    {
        $extractor = new CorrelationExtractor([]);

        $job = new class
        {
            public string $request_id = 'r-1';
        };

        $this->assertSame([], $extractor->extract($job));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter CorrelationExtractorTest`
Expected: FAIL ("Interface/Class not found").

- [ ] **Step 3: Implement `src/Support/Contracts/ProvidesCorrelationIds.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Support\Contracts;

interface ProvidesCorrelationIds
{
    /**
     * @return array<string, scalar>
     */
    public function correlationIds(): array;
}
```

- [ ] **Step 4: Implement `src/Support/Contracts/TenantResolver.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Support\Contracts;

interface TenantResolver
{
    public function resolve(object $job): ?string;
}
```

- [ ] **Step 5: Implement `src/Support/NullTenantResolver.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Support;

use Argus\Support\Contracts\TenantResolver;

final class NullTenantResolver implements TenantResolver
{
    public function resolve(object $job): ?string
    {
        return null;
    }
}
```

- [ ] **Step 6: Implement `src/Support/CorrelationExtractor.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Support;

use Argus\Support\Contracts\ProvidesCorrelationIds;
use ReflectionObject;

final class CorrelationExtractor
{
    /**
     * @param  list<string>  $whitelist
     */
    public function __construct(private array $whitelist) {}

    /**
     * Returns whitelisted correlation IDs only. Output keys are always a
     * subset of the configured whitelist; nothing else can ever be captured.
     *
     * @return array<string, string>
     */
    public function extract(object $job): array
    {
        if ($this->whitelist === []) {
            return [];
        }

        $candidates = [];

        if ($job instanceof ProvidesCorrelationIds) {
            $candidates = $job->correlationIds();
        }

        $reflection = new ReflectionObject($job);
        foreach ($this->whitelist as $key) {
            if (array_key_exists($key, $candidates)) {
                continue;
            }
            if ($reflection->hasProperty($key)) {
                $property = $reflection->getProperty($key);
                if ($property->isPublic() && $property->isInitialized($job)) {
                    $candidates[$key] = $property->getValue($job);
                }
            }
        }

        $out = [];
        foreach ($this->whitelist as $key) {
            if (array_key_exists($key, $candidates) && is_scalar($candidates[$key])) {
                $out[$key] = (string) $candidates[$key];
            }
        }

        return $out;
    }
}
```

- [ ] **Step 7: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter CorrelationExtractorTest`
Expected: PASS (3 tests).

- [ ] **Step 8: Commit**

```bash
git add -A
git commit -m "feat: add whitelist-only CorrelationExtractor and tenant resolver contracts"
```

---

## Task 7: Storage and buffer contracts

**Files:**
- Create: `src/Contracts/TransitionStore.php`
- Create: `src/Contracts/TransitionQuery.php`
- Create: `src/Contracts/TransitionBuffer.php`
- Test: `tests/Unit/Contracts/ContractsExistTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Contracts;

use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionQuery;
use Argus\Contracts\TransitionStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ContractsExistTest extends TestCase
{
    #[Test]
    public function the_store_contract_declares_a_record_method(): void
    {
        $this->assertTrue(interface_exists(TransitionStore::class));
        $this->assertTrue(method_exists(TransitionStore::class, 'record'));
    }

    #[Test]
    public function the_buffer_contract_declares_push_drain_and_ack(): void
    {
        $this->assertTrue(interface_exists(TransitionBuffer::class));
        $this->assertTrue(method_exists(TransitionBuffer::class, 'push'));
        $this->assertTrue(method_exists(TransitionBuffer::class, 'drain'));
        $this->assertTrue(method_exists(TransitionBuffer::class, 'ack'));
    }

    #[Test]
    public function the_query_contract_is_declared_as_a_phase_two_placeholder(): void
    {
        $this->assertTrue(interface_exists(TransitionQuery::class));
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter ContractsExistTest`
Expected: FAIL ("Interface not found").

- [ ] **Step 3: Implement `src/Contracts/TransitionStore.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Support\JobTransition;

interface TransitionStore
{
    /**
     * Idempotently record a batch of transitions.
     *
     * Idempotency key: (job_uuid, sequence) for a given occurred_at. Re-recording
     * transitions whose field values are identical (the normal buffer-replay case)
     * must not duplicate rows and must not regress job_state. Implementations apply
     * each batch atomically.
     *
     * @param  iterable<JobTransition>  $transitions
     */
    public function record(iterable $transitions): void;
}
```

- [ ] **Step 4: Implement `src/Contracts/TransitionQuery.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Contracts;

/**
 * Read side. Phase 2 fleshes these out; declared now to lock the seam so the
 * storage backend can implement reads without changing the write contract.
 *
 * Planned methods (Phase 2):
 *   public function currentState(string $jobUuid): ?object;
 *   public function history(string $jobUuid): iterable;
 *   public function search(object $filter): iterable;
 */
interface TransitionQuery
{
}
```

- [ ] **Step 5: Implement `src/Contracts/TransitionBuffer.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Contracts;

use Argus\Support\JobTransition;

interface TransitionBuffer
{
    /**
     * Enqueue one transition. Must be O(1)-cheap and must not block the worker.
     */
    public function push(JobTransition $transition): void;

    /**
     * Drain up to $max transitions for shipping. Reliably held (not lost) until ack().
     *
     * @return array<int, JobTransition>
     */
    public function drain(int $max): array;

    /**
     * Acknowledge a successfully-stored batch (removes it from the backlog).
     *
     * @param  array<int, JobTransition>  $transitions
     */
    public function ack(array $transitions): void;
}
```

- [ ] **Step 6: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter ContractsExistTest`
Expected: PASS (3 tests).

- [ ] **Step 7: Commit**

```bash
git add -A
git commit -m "feat: add TransitionStore, TransitionQuery, TransitionBuffer contracts"
```

---

## Task 8: Full config file

**Files:**
- Modify: `config/argus.php` (replace the Task 1 placeholder)
- Test: `tests/Unit/ConfigTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit;

use Argus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class ConfigTest extends TestCase
{
    #[Test]
    public function it_exposes_store_buffer_correlation_and_retention_defaults(): void
    {
        $this->assertSame('postgres', config('argus.store'));
        $this->assertSame(30, config('argus.retention_days'));
        $this->assertSame('redis', config('argus.buffer.driver'));
        $this->assertSame('argus:transitions', config('argus.buffer.redis.key'));
        $this->assertIsArray(config('argus.correlation.fields'));
        $this->assertSame(5, config('argus.fingerprint.frames'));
    }
}
```

Note: `tests/TestCase.php::defineEnvironment` overrides `argus.store` to `postgres` and sets `argus.stores.postgres.connection` to `pgsql_test`; the other keys come from the file defaults.

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter ConfigTest`
Expected: FAIL (retention_days / buffer keys are null).

- [ ] **Step 3: Implement (replace file contents)**

```php
<?php

declare(strict_types=1);

return [
    // Active storage backend. Swapping this resolves a different TransitionStore
    // with zero changes to ingestion code.
    'store' => env('ARGUS_STORE', 'postgres'),

    'stores' => [
        'postgres' => [
            'connection' => env('ARGUS_PG_CONNECTION', 'pgsql'),
            'precreate_partitions_ahead' => 2,
        ],
    ],

    // Days of history kept. Retention drops whole daily partitions older than this.
    'retention_days' => (int) env('ARGUS_RETENTION_DAYS', 30),

    'buffer' => [
        'driver' => env('ARGUS_BUFFER', 'redis'),
        'redis' => [
            'connection' => env('ARGUS_REDIS_CONNECTION', 'default'),
            'key' => 'argus:transitions',
            'batch_size' => (int) env('ARGUS_SHIP_BATCH', 500),
        ],
    ],

    // Whitelist of correlation identifiers to capture off jobs. ONLY these keys
    // are ever stored. Anything not listed here is never captured.
    'correlation' => [
        'fields' => [
            // 'request_id', 'trace_id', 'tenant_id',
        ],
    ],

    'tenant' => [
        // class-string<Argus\Support\Contracts\TenantResolver>|null
        'resolver' => null,
    ],

    'fingerprint' => [
        'frames' => (int) env('ARGUS_FINGERPRINT_FRAMES', 5),
    ],

    'exception_message' => [
        'max_length' => (int) env('ARGUS_EXCEPTION_MESSAGE_MAX', 1000),
    ],

    // Job/command classes never captured (so the observer never observes itself).
    'capture' => [
        'except' => [
            \Argus\Ingestion\ShipTransitionsCommand::class,
            \Argus\Storage\Postgres\ManagePartitionsCommand::class,
        ],
    ],
];
```

Note: the two `capture.except` class references are created in Tasks 14 and 15. They are valid here because PHP resolves the class strings lazily; config is only read at runtime after autoload. If you run this test before Tasks 14/15 exist, the array values are plain strings and do not trigger autoload, so the test still passes.

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter ConfigTest`
Expected: PASS (1 test).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add full argus config (store, buffer, correlation, retention)"
```

---

## Task 9: PostgreSQL migrations

**Files:**
- Create: `database/migrations/postgres/0001_create_job_state_table.php`
- Create: `database/migrations/postgres/0002_create_job_transitions_table.php`
- Create: `database/migrations/postgres/0003_create_job_correlation_table.php`

This task has no standalone unit test; the migrations are exercised by the integration tests in Tasks 10 and 11. We still verify they run.

- [ ] **Step 1: Implement `0001_create_job_state_table.php`**

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('argus.stores.postgres.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('job_state', function (Blueprint $table) {
            $table->uuid('job_uuid')->primary();
            $table->string('job_class');
            $table->string('queue');
            $table->string('tenant_id')->nullable();
            $table->string('status');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestampTz('dispatched_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('exception_fp', 32)->nullable();
            $table->bigInteger('last_sequence')->default(-1);

            $table->index('status');
            $table->index('queue');
            $table->index('tenant_id');
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('job_state');
    }
};
```

- [ ] **Step 2: Implement `0002_create_job_transitions_table.php` (raw SQL, partitioned parent)**

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('argus.stores.postgres.connection');
    }

    public function up(): void
    {
        // Laravel's schema builder cannot declare PARTITION BY, so this is raw SQL.
        // The PRIMARY KEY must include the partition key (occurred_at) per Postgres.
        DB::connection($this->getConnection())->statement(<<<'SQL'
            CREATE TABLE job_transitions (
                job_uuid uuid NOT NULL,
                sequence bigint NOT NULL,
                transition varchar(20) NOT NULL,
                attempt integer NOT NULL,
                occurred_at timestamptz NOT NULL,
                duration_ms integer NULL,
                exception_fp varchar(32) NULL,
                exception_msg text NULL,
                PRIMARY KEY (job_uuid, sequence, occurred_at)
            ) PARTITION BY RANGE (occurred_at)
        SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->statement('DROP TABLE IF EXISTS job_transitions CASCADE');
    }
};
```

- [ ] **Step 3: Implement `0003_create_job_correlation_table.php`**

```php
<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('argus.stores.postgres.connection');
    }

    public function up(): void
    {
        Schema::connection($this->getConnection())->create('job_correlation', function (Blueprint $table) {
            $table->uuid('job_uuid');
            $table->string('key');
            $table->string('value');

            $table->primary(['job_uuid', 'key']);
            $table->index(['key', 'value']);
        });
    }

    public function down(): void
    {
        Schema::connection($this->getConnection())->dropIfExists('job_correlation');
    }
};
```

- [ ] **Step 4: Register the migration path in the service provider (so `migrate` picks it up only for postgres)**

Modify `src/ArgusServiceProvider.php` `boot()`:

```php
    public function boot(): void
    {
        if (config('argus.store') === 'postgres') {
            $this->loadMigrationsFrom(__DIR__.'/../database/migrations/postgres');
        }
    }
```

- [ ] **Step 5: Verify migrations run against Postgres**

Run:
```bash
spin run php ./vendor/bin/phpunit --filter SmokeTest
```
This still passes (no DB). DB execution is verified in Task 10. Commit now.

- [ ] **Step 6: Commit**

```bash
git add -A
git commit -m "feat: add postgres migrations (job_state, partitioned job_transitions, job_correlation)"
```

---

## Task 10: PartitionManager (integration)

**Files:**
- Create: `src/Storage/Postgres/PartitionManager.php`
- Create: `tests/IntegrationTestCase.php`
- Test: `tests/Integration/PartitionManagerTest.php`

- [ ] **Step 1: Write `tests/IntegrationTestCase.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests;

use Throwable;

abstract class IntegrationTestCase extends TestCase
{
    protected string $connection = 'pgsql_test';

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->app['db']->connection($this->connection)->getPdo();
        } catch (Throwable $e) {
            $this->markTestSkipped('Postgres not available: '.$e->getMessage());
        }

        // Fresh schema each test. Not using RefreshDatabase: DDL/partition drops
        // must really commit, which a wrapping transaction would prevent.
        $this->artisan('migrate:fresh', ['--database' => $this->connection])->run();
    }

    protected function db(): \Illuminate\Database\ConnectionInterface
    {
        return $this->app['db']->connection($this->connection);
    }
}
```

- [ ] **Step 2: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Postgres\PartitionManager;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class PartitionManagerTest extends IntegrationTestCase
{
    private function partitionNames(): array
    {
        $rows = $this->db()->select(
            "SELECT inhrelid::regclass::text AS name
             FROM pg_inherits WHERE inhparent = 'job_transitions'::regclass"
        );

        return array_map(static fn ($r) => $r->name, $rows);
    }

    #[Test]
    public function it_creates_a_daily_partition_idempotently(): void
    {
        $manager = new PartitionManager($this->db());
        $day = CarbonImmutable::parse('2026-05-31T12:00:00+00:00');

        $manager->ensurePartition($day);
        $manager->ensurePartition($day); // second call must not error

        $this->assertContains('job_transitions_20260531', $this->partitionNames());
    }

    #[Test]
    public function precreate_makes_today_plus_ahead_days(): void
    {
        $manager = new PartitionManager($this->db());

        $manager->precreate(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'), 2);

        $names = $this->partitionNames();
        $this->assertContains('job_transitions_20260531', $names);
        $this->assertContains('job_transitions_20260601', $names);
        $this->assertContains('job_transitions_20260602', $names);
    }

    #[Test]
    public function it_drops_partitions_older_than_retention(): void
    {
        $manager = new PartitionManager($this->db());
        $manager->ensurePartition(CarbonImmutable::parse('2026-04-01T00:00:00+00:00')); // old
        $manager->ensurePartition(CarbonImmutable::parse('2026-05-31T00:00:00+00:00')); // recent

        $dropped = $manager->dropAged(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'), 30);

        $this->assertContains('job_transitions_20260401', $dropped);
        $names = $this->partitionNames();
        $this->assertNotContains('job_transitions_20260401', $names);
        $this->assertContains('job_transitions_20260531', $names);
    }
}
```

- [ ] **Step 3: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter PartitionManagerTest`
Expected: FAIL ("Class ... PartitionManager not found"). If it reports SKIPPED, ensure `spin up -d` ran and Postgres is reachable.

- [ ] **Step 4: Implement `src/Storage/Postgres/PartitionManager.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Storage\Postgres;

use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;

final class PartitionManager
{
    public function __construct(private ConnectionInterface $db) {}

    public function ensurePartition(CarbonImmutable $day): void
    {
        $start = $day->startOfDay();
        $end = $start->addDay();
        $name = $this->partitionName($start);

        $this->db->statement(sprintf(
            "CREATE TABLE IF NOT EXISTS %s PARTITION OF job_transitions FOR VALUES FROM ('%s') TO ('%s')",
            $name,
            $start->format('Y-m-d H:i:sP'),
            $end->format('Y-m-d H:i:sP'),
        ));
    }

    public function precreate(CarbonImmutable $from, int $daysAhead): void
    {
        for ($i = 0; $i <= $daysAhead; $i++) {
            $this->ensurePartition($from->addDays($i));
        }
    }

    /**
     * Drop partitions whose day is older than ($now - $retentionDays).
     *
     * @return list<string> dropped partition names
     */
    public function dropAged(CarbonImmutable $now, int $retentionDays): array
    {
        $cutoff = $now->subDays($retentionDays)->startOfDay();
        $dropped = [];

        $rows = $this->db->select(
            "SELECT inhrelid::regclass::text AS name
             FROM pg_inherits WHERE inhparent = 'job_transitions'::regclass"
        );

        foreach ($rows as $row) {
            if (preg_match('/job_transitions_(\d{8})$/', (string) $row->name, $m) !== 1) {
                continue;
            }
            $day = CarbonImmutable::createFromFormat('!Ymd', $m[1]);
            if ($day->lessThan($cutoff)) {
                $this->db->statement('DROP TABLE IF EXISTS '.$row->name);
                $dropped[] = $row->name;
            }
        }

        return $dropped;
    }

    private function partitionName(CarbonImmutable $start): string
    {
        return 'job_transitions_'.$start->format('Ymd');
    }
}
```

- [ ] **Step 5: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter PartitionManagerTest`
Expected: PASS (3 tests).

- [ ] **Step 6: Commit**

```bash
git add -A
git commit -m "feat: add PartitionManager with create-ahead and drop-aged retention"
```

---

## Task 11: PostgresTransitionStore (integration)

**Files:**
- Create: `src/Storage/Postgres/PostgresTransitionStore.php`
- Test: `tests/Integration/PostgresTransitionStoreTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class PostgresTransitionStoreTest extends IntegrationTestCase
{
    private function store(): PostgresTransitionStore
    {
        return new PostgresTransitionStore($this->db(), new PartitionManager($this->db()));
    }

    /**
     * A representative 5-transition lifecycle for one job:
     *   queued -> processing(a1) -> released(a1) -> processing(a2) -> failed(a2)
     *
     * @return list<JobTransition>
     */
    private function lifecycle(): array
    {
        $at = CarbonImmutable::parse('2026-05-31T10:00:00+00:00');
        $corr = ['request_id' => 'r-1'];

        return [
            new JobTransition('u-1', 0, TransitionType::QUEUED, 'App\\Jobs\\X', 'default', 'tenant-1', 0, $at, null, null, null, $corr),
            new JobTransition('u-1', 11, TransitionType::PROCESSING, 'App\\Jobs\\X', 'default', 'tenant-1', 1, $at->addSeconds(1), null, null, null, []),
            new JobTransition('u-1', 14, TransitionType::RELEASED, 'App\\Jobs\\X', 'default', 'tenant-1', 1, $at->addSeconds(2), 1000, 'fp-boom', 'boom', []),
            new JobTransition('u-1', 21, TransitionType::PROCESSING, 'App\\Jobs\\X', 'default', 'tenant-1', 2, $at->addSeconds(3), null, null, null, []),
            new JobTransition('u-1', 23, TransitionType::FAILED, 'App\\Jobs\\X', 'default', 'tenant-1', 2, $at->addSeconds(4), 1500, 'fp-boom', 'boom again', []),
        ];
    }

    #[Test]
    public function five_transitions_produce_one_state_row_and_five_history_rows(): void
    {
        $this->store()->record($this->lifecycle());

        $this->assertSame(5, (int) $this->db()->table('job_transitions')->count());

        $state = $this->db()->table('job_state')->where('job_uuid', 'u-1')->first();
        $this->assertNotNull($state);
        $this->assertSame('failed', $state->status);
        $this->assertSame(2, (int) $state->attempts);
        $this->assertSame(23, (int) $state->last_sequence);
        $this->assertNotNull($state->dispatched_at);
        $this->assertNotNull($state->finished_at);

        // correlation written once for the job
        $this->assertSame(1, (int) $this->db()->table('job_correlation')->where('job_uuid', 'u-1')->count());
    }

    #[Test]
    public function re_recording_the_same_transitions_changes_nothing(): void
    {
        $store = $this->store();
        $store->record($this->lifecycle());
        $store->record($this->lifecycle()); // replay

        $this->assertSame(5, (int) $this->db()->table('job_transitions')->count());
        $this->assertSame(1, (int) $this->db()->table('job_state')->count());

        $state = $this->db()->table('job_state')->where('job_uuid', 'u-1')->first();
        $this->assertSame('failed', $state->status);
        $this->assertSame(23, (int) $state->last_sequence);
    }

    #[Test]
    public function an_out_of_order_older_transition_does_not_regress_state(): void
    {
        $store = $this->store();
        $store->record($this->lifecycle()); // final state failed @ seq 23

        // Replay an earlier processing transition after the terminal one.
        $at = CarbonImmutable::parse('2026-05-31T10:00:01+00:00');
        $store->record([
            new JobTransition('u-1', 11, TransitionType::PROCESSING, 'App\\Jobs\\X', 'default', 'tenant-1', 1, $at, null, null, null, []),
        ]);

        $state = $this->db()->table('job_state')->where('job_uuid', 'u-1')->first();
        $this->assertSame('failed', $state->status, 'older sequence must not overwrite the terminal state');
        $this->assertSame(23, (int) $state->last_sequence);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter PostgresTransitionStoreTest`
Expected: FAIL ("Class ... PostgresTransitionStore not found").

- [ ] **Step 3: Implement `src/Storage/Postgres/PostgresTransitionStore.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Storage\Postgres;

use Argus\Contracts\TransitionStore;
use Argus\Support\JobTransition;
use Illuminate\Database\ConnectionInterface;

final class PostgresTransitionStore implements TransitionStore
{
    public function __construct(
        private ConnectionInterface $db,
        private PartitionManager $partitions,
    ) {}

    public function record(iterable $transitions): void
    {
        $list = is_array($transitions) ? $transitions : iterator_to_array($transitions);
        if ($list === []) {
            return;
        }

        // Ensure a partition exists for every distinct day before inserting history.
        $days = [];
        foreach ($list as $transition) {
            $days[$transition->occurredAt->format('Ymd')] = $transition->occurredAt;
        }
        foreach ($days as $day) {
            $this->partitions->ensurePartition($day);
        }

        $this->db->transaction(function () use ($list) {
            foreach ($list as $transition) {
                $this->insertTransition($transition);
                $this->upsertState($transition);
                $this->upsertCorrelation($transition);
            }
        });
    }

    private function insertTransition(JobTransition $t): void
    {
        $this->db->statement(
            'INSERT INTO job_transitions
                (job_uuid, sequence, transition, attempt, occurred_at, duration_ms, exception_fp, exception_msg)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (job_uuid, sequence, occurred_at) DO NOTHING',
            [
                $t->jobUuid,
                $t->sequence,
                $t->transition->value,
                $t->attempt,
                $t->occurredAt->format('Y-m-d H:i:sP'),
                $t->durationMs,
                $t->exceptionFingerprint,
                $t->exceptionMessage,
            ],
        );
    }

    private function upsertState(JobTransition $t): void
    {
        $dispatchedAt = $t->transition->value === 'queued' ? $t->occurredAt->format('Y-m-d H:i:sP') : null;
        $finishedAt = $t->isTerminal() ? $t->occurredAt->format('Y-m-d H:i:sP') : null;

        $this->db->statement(
            'INSERT INTO job_state
                (job_uuid, job_class, queue, tenant_id, status, attempts, dispatched_at, finished_at, duration_ms, exception_fp, last_sequence)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT (job_uuid) DO UPDATE SET
                status = EXCLUDED.status,
                queue = EXCLUDED.queue,
                attempts = GREATEST(job_state.attempts, EXCLUDED.attempts),
                tenant_id = COALESCE(EXCLUDED.tenant_id, job_state.tenant_id),
                dispatched_at = COALESCE(job_state.dispatched_at, EXCLUDED.dispatched_at),
                finished_at = COALESCE(EXCLUDED.finished_at, job_state.finished_at),
                duration_ms = COALESCE(EXCLUDED.duration_ms, job_state.duration_ms),
                exception_fp = COALESCE(EXCLUDED.exception_fp, job_state.exception_fp),
                last_sequence = EXCLUDED.last_sequence
             WHERE EXCLUDED.last_sequence >= job_state.last_sequence',
            [
                $t->jobUuid,
                $t->jobClass,
                $t->queue,
                $t->tenantId,
                $t->transition->value,
                $t->attempt,
                $dispatchedAt,
                $finishedAt,
                $t->durationMs,
                $t->exceptionFingerprint,
                $t->sequence,
            ],
        );
    }

    private function upsertCorrelation(JobTransition $t): void
    {
        foreach ($t->correlationIds as $key => $value) {
            $this->db->statement(
                'INSERT INTO job_correlation (job_uuid, key, value) VALUES (?, ?, ?)
                 ON CONFLICT (job_uuid, key) DO NOTHING',
                [$t->jobUuid, (string) $key, (string) $value],
            );
        }
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter PostgresTransitionStoreTest`
Expected: PASS (3 tests).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add PostgresTransitionStore with convergent state and idempotent history"
```

---

## Task 12: RedisListBuffer (integration)

**Files:**
- Create: `src/Ingestion/RedisListBuffer.php`
- Create: `tests/RedisTestCase.php`
- Test: `tests/Integration/RedisListBufferTest.php`

- [ ] **Step 1: Write `tests/RedisTestCase.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests;

use Throwable;

abstract class RedisTestCase extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.redis.default', [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'port' => (int) env('REDIS_PORT', 6379),
            'database' => 0,
        ]);
        $app['config']->set('database.redis.client', 'phpredis');
    }

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->app['redis']->connection()->command('PING', []);
        } catch (Throwable $e) {
            $this->markTestSkipped('Redis not available: '.$e->getMessage());
        }

        $this->app['redis']->connection()->command('FLUSHDB', []);
    }
}
```

Note: if the `phpredis` extension is not present in the `php` service image, set the client to `predis` and add `"predis/predis": "^2.0"` to `require-dev`, then `spin run php composer update predis/predis`.

- [ ] **Step 2: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Ingestion\RedisListBuffer;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\RedisTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class RedisListBufferTest extends RedisTestCase
{
    private function buffer(): RedisListBuffer
    {
        return new RedisListBuffer($this->app['redis']->connection(), 'argus:test:transitions');
    }

    private function transition(int $sequence): JobTransition
    {
        return new JobTransition(
            'u-'.$sequence, $sequence, TransitionType::QUEUED, 'App\\Jobs\\X', 'default',
            null, 0, CarbonImmutable::parse('2026-05-31T10:00:00+00:00'), null, null, null, [],
        );
    }

    #[Test]
    public function it_pushes_and_drains_in_fifo_order_up_to_the_max(): void
    {
        $buffer = $this->buffer();
        $buffer->push($this->transition(1));
        $buffer->push($this->transition(2));
        $buffer->push($this->transition(3));

        $drained = $buffer->drain(2);

        $this->assertCount(2, $drained);
        $this->assertSame(1, $drained[0]->sequence);
        $this->assertSame(2, $drained[1]->sequence);
    }

    #[Test]
    public function unacked_items_remain_recoverable_in_the_inflight_list(): void
    {
        $buffer = $this->buffer();
        $buffer->push($this->transition(1));

        $drained = $buffer->drain(1);

        // Not acked yet: still tracked in inflight, so nothing is lost on a crash.
        $inflight = (int) $this->app['redis']->connection()->command('LLEN', ['argus:test:transitions:inflight']);
        $this->assertSame(1, $inflight);

        $buffer->ack($drained);

        $inflight = (int) $this->app['redis']->connection()->command('LLEN', ['argus:test:transitions:inflight']);
        $this->assertSame(0, $inflight);
    }

    #[Test]
    public function draining_an_empty_buffer_returns_an_empty_array(): void
    {
        $this->assertSame([], $this->buffer()->drain(10));
    }
}
```

- [ ] **Step 3: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter RedisListBufferTest`
Expected: FAIL ("Class ... RedisListBuffer not found").

- [ ] **Step 4: Implement `src/Ingestion/RedisListBuffer.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Support\JobTransition;
use Illuminate\Contracts\Redis\Connection;

final class RedisListBuffer implements TransitionBuffer
{
    public function __construct(
        private Connection $redis,
        private string $key,
    ) {}

    public function push(JobTransition $transition): void
    {
        $this->redis->command('LPUSH', [$this->key, $this->encode($transition)]);
    }

    public function drain(int $max): array
    {
        $out = [];

        for ($i = 0; $i < $max; $i++) {
            // Reliable-queue pattern: move from the main list to an inflight list
            // atomically. Items stay in inflight until ack(), so a crash mid-write
            // loses nothing. RPOPLPUSH preserves FIFO order relative to LPUSH.
            $raw = $this->redis->command('RPOPLPUSH', [$this->key, $this->inflightKey()]);
            if ($raw === null || $raw === false) {
                break;
            }
            $out[] = JobTransition::fromArray(json_decode((string) $raw, true));
        }

        return $out;
    }

    public function ack(array $transitions): void
    {
        foreach ($transitions as $transition) {
            $this->redis->command('LREM', [$this->inflightKey(), 1, $this->encode($transition)]);
        }
    }

    private function encode(JobTransition $transition): string
    {
        return json_encode($transition->toArray(), JSON_THROW_ON_ERROR);
    }

    private function inflightKey(): string
    {
        return $this->key.':inflight';
    }
}
```

- [ ] **Step 5: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter RedisListBufferTest`
Expected: PASS (3 tests).

- [ ] **Step 6: Commit**

```bash
git add -A
git commit -m "feat: add RedisListBuffer with reliable inflight drain/ack"
```

---

## Task 13: QueueEventSubscriber (build + push, non-blocking)

**Files:**
- Create: `src/Ingestion/QueueEventSubscriber.php`
- Test: `tests/Unit/Ingestion/QueueEventSubscriberTest.php`

The subscriber needs a recording test-double buffer and a throwing buffer. We test (a) it builds correct transitions and pushes them, and (b) a buffer failure never throws into the worker path.

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Ingestion\QueueEventSubscriber;
use Argus\Support\CorrelationExtractor;
use Argus\Support\ExceptionFingerprinter;
use Argus\Support\JobTransition;
use Argus\Support\NullTenantResolver;
use Argus\Support\SequenceAssigner;
use Argus\Support\TransitionType;
use Illuminate\Queue\Events\JobQueued;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class RecordingBuffer implements TransitionBuffer
{
    /** @var array<int, JobTransition> */
    public array $pushed = [];

    public function push(JobTransition $transition): void
    {
        $this->pushed[] = $transition;
    }

    public function drain(int $max): array
    {
        return [];
    }

    public function ack(array $transitions): void {}
}

final class ThrowingBuffer implements TransitionBuffer
{
    public function push(JobTransition $transition): void
    {
        throw new RuntimeException('storage down');
    }

    public function drain(int $max): array
    {
        return [];
    }

    public function ack(array $transitions): void {}
}

final class QueueEventSubscriberTest extends TestCase
{
    private function subscriber(TransitionBuffer $buffer): QueueEventSubscriber
    {
        return new QueueEventSubscriber(
            buffer: $buffer,
            sequence: new SequenceAssigner(),
            fingerprinter: new ExceptionFingerprinter(5, ''),
            correlation: new CorrelationExtractor(['request_id']),
            tenant: new NullTenantResolver(),
            logger: new NullLogger(),
            except: [],
            messageMaxLength: 1000,
        );
    }

    private function queuedEvent(): JobQueued
    {
        $job = new class
        {
            public string $request_id = 'r-1';
        };

        // NOTE: JobQueued's constructor arg order is version-sensitive. If this
        // line errors on first run, adjust the positional args to match the
        // installed Laravel version; the asserted behavior is unchanged.
        return new JobQueued(
            'redis',
            'id-1',
            $job,
            json_encode(['uuid' => 'u-1', 'displayName' => $job::class]),
            null,
        );
    }

    #[Test]
    public function it_builds_a_queued_transition_and_pushes_it(): void
    {
        $buffer = new RecordingBuffer();

        $this->subscriber($buffer)->handleQueued($this->queuedEvent());

        $this->assertCount(1, $buffer->pushed);
        $t = $buffer->pushed[0];
        $this->assertSame('u-1', $t->jobUuid);
        $this->assertSame(TransitionType::QUEUED, $t->transition);
        $this->assertSame(0, $t->sequence);
        $this->assertSame(['request_id' => 'r-1'], $t->correlationIds);
    }

    #[Test]
    public function a_buffer_failure_never_throws_into_the_worker(): void
    {
        $subscriber = $this->subscriber(new ThrowingBuffer());

        // Must not throw. If push() bubbled up, the queue worker would crash.
        $subscriber->handleQueued($this->queuedEvent());

        $this->assertTrue(true, 'capture failure was swallowed');
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter QueueEventSubscriberTest`
Expected: FAIL ("Class ... QueueEventSubscriber not found"). If the `JobQueued` constructor line errors, adjust its positional args per the note, then continue.

- [ ] **Step 3: Implement `src/Ingestion/QueueEventSubscriber.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Support\CorrelationExtractor;
use Argus\Support\Contracts\TenantResolver;
use Argus\Support\ExceptionFingerprinter;
use Argus\Support\JobTransition;
use Argus\Support\SequenceAssigner;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;

final class QueueEventSubscriber
{
    /** @var array<string, float> microtime starts keyed by job uuid */
    private array $startedAt = [];

    /**
     * @param  list<class-string>  $except
     */
    public function __construct(
        private TransitionBuffer $buffer,
        private SequenceAssigner $sequence,
        private ExceptionFingerprinter $fingerprinter,
        private CorrelationExtractor $correlation,
        private TenantResolver $tenant,
        private LoggerInterface $logger,
        private array $except,
        private int $messageMaxLength,
    ) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(JobQueued::class, [$this, 'handleQueued']);
        $events->listen(JobProcessing::class, [$this, 'handleProcessing']);
        $events->listen(JobProcessed::class, [$this, 'handleProcessed']);
        $events->listen(JobFailed::class, [$this, 'handleFailed']);
        $events->listen(JobReleasedAfterException::class, [$this, 'handleReleased']);
    }

    public function handleQueued(JobQueued $event): void
    {
        $this->guard(function () use ($event) {
            $payload = is_string($event->payload) ? (array) json_decode($event->payload, true) : (array) $event->payload;
            $uuid = $payload['uuid'] ?? null;
            if ($uuid === null) {
                return;
            }
            $job = is_object($event->job) ? $event->job : null;
            $class = $payload['displayName'] ?? ($job ? $job::class : (string) $event->job);
            if ($this->excluded($class)) {
                return;
            }

            $this->emit(TransitionType::QUEUED, (string) $uuid, $class, $event->queue ?? 'default', 0, null, null, $job);
        });
    }

    public function handleProcessing(JobProcessing $event): void
    {
        $this->guard(function () use ($event) {
            $uuid = $event->job->uuid();
            if ($uuid === null || $this->excluded($event->job->resolveName())) {
                return;
            }
            $this->startedAt[$uuid] = microtime(true);

            $this->emit(
                TransitionType::PROCESSING,
                $uuid,
                $event->job->resolveName(),
                $event->job->getQueue() ?? 'default',
                $event->job->attempts(),
                null,
                null,
                $this->resolveCommand($event->job),
            );
        });
    }

    public function handleProcessed(JobProcessed $event): void
    {
        $this->guard(fn () => $this->emitTerminal($event->job, TransitionType::PROCESSED, null));
    }

    public function handleFailed(JobFailed $event): void
    {
        $this->guard(fn () => $this->emitTerminal($event->job, TransitionType::FAILED, $event->exception));
    }

    public function handleReleased(JobReleasedAfterException $event): void
    {
        $this->guard(function () use ($event) {
            // Not all Laravel versions expose the exception on this event.
            $exception = property_exists($event, 'exception') ? $event->exception : null;
            $this->emitTerminal($event->job, TransitionType::RELEASED, $exception);
        });
    }

    private function emitTerminal(object $job, TransitionType $type, ?Throwable $exception): void
    {
        $uuid = $job->uuid();
        if ($uuid === null || $this->excluded($job->resolveName())) {
            return;
        }

        $duration = null;
        if (isset($this->startedAt[$uuid])) {
            $duration = (int) round((microtime(true) - $this->startedAt[$uuid]) * 1000);
            unset($this->startedAt[$uuid]);
        }

        $this->emit(
            $type,
            $uuid,
            $job->resolveName(),
            $job->getQueue() ?? 'default',
            $job->attempts(),
            $duration,
            $exception,
            $this->resolveCommand($job),
        );
    }

    private function emit(
        TransitionType $type,
        string $uuid,
        string $class,
        string $queue,
        int $attempt,
        ?int $durationMs,
        ?Throwable $exception,
        ?object $jobInstance,
    ): void {
        $transition = new JobTransition(
            jobUuid: $uuid,
            sequence: $this->sequence->assign($type, $attempt),
            transition: $type,
            jobClass: $class,
            queue: $queue,
            tenantId: $jobInstance ? $this->tenant->resolve($jobInstance) : null,
            attempt: $attempt,
            occurredAt: CarbonImmutable::now(),
            durationMs: $durationMs,
            exceptionFingerprint: $exception ? $this->fingerprinter->fingerprint($exception) : null,
            exceptionMessage: $exception ? Str::limit($exception->getMessage(), $this->messageMaxLength, '') : null,
            correlationIds: $jobInstance ? $this->correlation->extract($jobInstance) : [],
        );

        $this->buffer->push($transition);
    }

    private function resolveCommand(object $job): ?object
    {
        try {
            $payload = $job->payload();
            $command = $payload['data']['command'] ?? null;

            return is_string($command) ? unserialize($command) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function excluded(string $class): bool
    {
        return in_array($class, $this->except, true);
    }

    private function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            // Capturing observability data must NEVER break job processing.
            $this->logger->warning('argus: failed to capture job transition', ['exception' => $e]);
        }
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter QueueEventSubscriberTest`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add QueueEventSubscriber with non-blocking capture"
```

---

## Task 14: ShipTransitionsCommand (the drainer daemon)

**Files:**
- Create: `src/Ingestion/ShipTransitionsCommand.php`
- Test: `tests/Unit/Ingestion/ShipTransitionsCommandTest.php`

We unit-test the drain-write-ack loop body with in-memory fakes so it needs no services. The loop runs a bounded number of cycles via a `--max-cycles` option (1 in tests; default 0 = run forever).

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionStore;
use Argus\Ingestion\ShipTransitionsCommand;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\TestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class ArrayBuffer implements TransitionBuffer
{
    /** @var array<int, JobTransition> */
    public array $items = [];

    /** @var array<int, JobTransition> */
    public array $acked = [];

    public function push(JobTransition $transition): void
    {
        $this->items[] = $transition;
    }

    public function drain(int $max): array
    {
        $out = array_splice($this->items, 0, $max);

        // emulate inflight: keep a copy so unacked items can be inspected
        $this->lastDrained = $out;

        return $out;
    }

    public function ack(array $transitions): void
    {
        foreach ($transitions as $t) {
            $this->acked[] = $t;
        }
    }

    /** @var array<int, JobTransition> */
    public array $lastDrained = [];
}

final class CountingStore implements TransitionStore
{
    public int $batches = 0;

    public function record(iterable $transitions): void
    {
        $this->batches++;
    }
}

final class FailingStore implements TransitionStore
{
    public function record(iterable $transitions): void
    {
        throw new RuntimeException('postgres down');
    }
}

final class ShipTransitionsCommandTest extends TestCase
{
    private function transition(): JobTransition
    {
        return new JobTransition(
            'u-1', 0, TransitionType::QUEUED, 'App\\Jobs\\X', 'default',
            null, 0, CarbonImmutable::parse('2026-05-31T10:00:00+00:00'), null, null, null, [],
        );
    }

    #[Test]
    public function it_drains_writes_and_acks_one_batch(): void
    {
        $buffer = new ArrayBuffer();
        $buffer->push($this->transition());
        $store = new CountingStore();

        $this->app->instance(TransitionBuffer::class, $buffer);
        $this->app->instance(TransitionStore::class, $store);

        $this->artisan(ShipTransitionsCommand::class, ['--max-cycles' => 1])
            ->assertExitCode(0);

        $this->assertSame(1, $store->batches);
        $this->assertCount(1, $buffer->acked);
    }

    #[Test]
    public function a_store_failure_does_not_ack_so_the_backlog_is_retained(): void
    {
        $buffer = new ArrayBuffer();
        $buffer->push($this->transition());

        $this->app->instance(TransitionBuffer::class, $buffer);
        $this->app->instance(TransitionStore::class, new FailingStore());

        $this->artisan(ShipTransitionsCommand::class, ['--max-cycles' => 1])
            ->assertExitCode(0);

        // Nothing acked: the drained batch remains the responsibility of the
        // buffer's inflight list and will be retried. Never dropped.
        $this->assertCount(0, $buffer->acked);
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter ShipTransitionsCommandTest`
Expected: FAIL ("Class ... ShipTransitionsCommand not found").

- [ ] **Step 3: Implement `src/Ingestion/ShipTransitionsCommand.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionStore;
use Illuminate\Console\Command;
use Throwable;

final class ShipTransitionsCommand extends Command
{
    protected $signature = 'argus:ship
        {--max-cycles=0 : Number of drain cycles before exiting (0 = run forever)}
        {--sleep=1 : Seconds to sleep when the buffer is empty or storage fails}';

    protected $description = 'Drain buffered job transitions and write them to the configured store.';

    public function handle(TransitionBuffer $buffer, TransitionStore $store): int
    {
        $maxCycles = (int) $this->option('max-cycles');
        $sleep = (int) $this->option('sleep');
        $batchSize = (int) config('argus.buffer.redis.batch_size', 500);

        $cycle = 0;
        while ($maxCycles === 0 || $cycle < $maxCycles) {
            $cycle++;

            $batch = $buffer->drain($batchSize);
            if ($batch === []) {
                if ($maxCycles !== 0) {
                    continue;
                }
                sleep($sleep);

                continue;
            }

            try {
                $store->record($batch);
                $buffer->ack($batch);
            } catch (Throwable $e) {
                // Backpressure: do NOT ack. The batch stays in the buffer's inflight
                // list and is retried. Never dropped; workers are never stalled.
                $this->error('argus:ship store write failed: '.$e->getMessage());
                if ($maxCycles === 0) {
                    sleep($sleep);
                }
            }
        }

        return self::SUCCESS;
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter ShipTransitionsCommandTest`
Expected: PASS (2 tests).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add argus:ship drainer with backpressure"
```

---

## Task 15: ManagePartitionsCommand

**Files:**
- Create: `src/Storage/Postgres/ManagePartitionsCommand.php`
- Test: `tests/Integration/ManagePartitionsCommandTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Postgres\ManagePartitionsCommand;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class ManagePartitionsCommandTest extends IntegrationTestCase
{
    private function partitionNames(): array
    {
        $rows = $this->db()->select(
            "SELECT inhrelid::regclass::text AS name
             FROM pg_inherits WHERE inhparent = 'job_transitions'::regclass"
        );

        return array_map(static fn ($r) => $r->name, $rows);
    }

    #[Test]
    public function it_precreates_upcoming_and_drops_aged_partitions(): void
    {
        // Seed an old partition that should be dropped.
        (new PartitionManager($this->db()))->ensurePartition(CarbonImmutable::parse('2026-01-01T00:00:00+00:00'));

        // Freeze "now" so the test is deterministic.
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-05-31T00:00:00+00:00'));

        $this->artisan(ManagePartitionsCommand::class)->assertExitCode(0);

        CarbonImmutable::setTestNow();

        $names = $this->partitionNames();
        $this->assertContains('job_transitions_20260531', $names);   // today, precreated
        $this->assertContains('job_transitions_20260602', $names);   // ahead=2
        $this->assertNotContains('job_transitions_20260101', $names); // aged out (> 30 days)
    }
}
```

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter ManagePartitionsCommandTest`
Expected: FAIL ("Class ... ManagePartitionsCommand not found").

- [ ] **Step 3: Implement `src/Storage/Postgres/ManagePartitionsCommand.php`**

```php
<?php

declare(strict_types=1);

namespace Argus\Storage\Postgres;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

final class ManagePartitionsCommand extends Command
{
    protected $signature = 'argus:partitions';

    protected $description = 'Pre-create upcoming daily partitions and drop partitions older than retention.';

    public function handle(DatabaseManager $db): int
    {
        $connection = config('argus.stores.postgres.connection', 'pgsql');
        $ahead = (int) config('argus.stores.postgres.precreate_partitions_ahead', 2);
        $retentionDays = (int) config('argus.retention_days', 30);

        $manager = new PartitionManager($db->connection($connection));
        $now = CarbonImmutable::now();

        $manager->precreate($now->startOfDay(), $ahead);
        $dropped = $manager->dropAged($now, $retentionDays);

        $this->info(sprintf('argus: ensured partitions through +%d days; dropped %d aged partitions.', $ahead, count($dropped)));

        return self::SUCCESS;
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter ManagePartitionsCommandTest`
Expected: PASS (1 test).

- [ ] **Step 5: Commit**

```bash
git add -A
git commit -m "feat: add argus:partitions create-ahead and retention command"
```

---

## Task 16: Service provider wiring (the storage-swap seam)

**Files:**
- Modify: `src/ArgusServiceProvider.php` (full version)
- Test: `tests/Unit/ServiceProviderTest.php`

- [ ] **Step 1: Write the failing test**

```php
<?php

declare(strict_types=1);

namespace Argus\Tests\Unit;

use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionStore;
use Argus\Ingestion\QueueEventSubscriber;
use Argus\Ingestion\RedisListBuffer;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\Contracts\TenantResolver;
use Argus\Support\NullTenantResolver;
use Argus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class ServiceProviderTest extends TestCase
{
    #[Test]
    public function it_resolves_the_postgres_store_from_config(): void
    {
        $this->assertInstanceOf(PostgresTransitionStore::class, $this->app->make(TransitionStore::class));
    }

    #[Test]
    public function it_resolves_the_redis_buffer_from_config(): void
    {
        $this->assertInstanceOf(RedisListBuffer::class, $this->app->make(TransitionBuffer::class));
    }

    #[Test]
    public function it_defaults_to_the_null_tenant_resolver(): void
    {
        $this->assertInstanceOf(NullTenantResolver::class, $this->app->make(TenantResolver::class));
    }

    #[Test]
    public function the_subscriber_is_resolvable(): void
    {
        $this->assertInstanceOf(QueueEventSubscriber::class, $this->app->make(QueueEventSubscriber::class));
    }

    #[Test]
    public function an_unknown_store_driver_throws_a_clear_error(): void
    {
        config()->set('argus.store', 'mongodb');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown argus store [mongodb]');

        $this->app->make(TransitionStore::class);
    }
}
```

Note: this test resolves `RedisListBuffer`, which constructs a Redis connection object but does not issue any Redis command, so it passes without a running Redis.

- [ ] **Step 2: Run to verify it fails**

Run: `spin run php ./vendor/bin/phpunit --filter ServiceProviderTest`
Expected: FAIL (bindings not registered; resolving the interface errors).

- [ ] **Step 3: Implement the full `src/ArgusServiceProvider.php`**

```php
<?php

declare(strict_types=1);

namespace Argus;

use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionStore;
use Argus\Ingestion\QueueEventSubscriber;
use Argus\Ingestion\RedisListBuffer;
use Argus\Ingestion\ShipTransitionsCommand;
use Argus\Storage\Postgres\ManagePartitionsCommand;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\Contracts\TenantResolver;
use Argus\Support\CorrelationExtractor;
use Argus\Support\ExceptionFingerprinter;
use Argus\Support\NullTenantResolver;
use Argus\Support\SequenceAssigner;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;

final class ArgusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/argus.php', 'argus');

        $this->app->singleton(SequenceAssigner::class);

        $this->app->singleton(ExceptionFingerprinter::class, fn (Application $app) => new ExceptionFingerprinter(
            (int) config('argus.fingerprint.frames', 5),
            $app->basePath(),
        ));

        $this->app->singleton(CorrelationExtractor::class, fn () => new CorrelationExtractor(
            array_values((array) config('argus.correlation.fields', [])),
        ));

        $this->app->singleton(TenantResolver::class, function (Application $app) {
            $class = config('argus.tenant.resolver');

            return $class ? $app->make($class) : new NullTenantResolver();
        });

        $this->app->singleton(TransitionBuffer::class, fn (Application $app) => $this->makeBuffer($app));

        $this->app->singleton(TransitionStore::class, fn (Application $app) => $this->makeStore($app));

        $this->app->singleton(QueueEventSubscriber::class, fn (Application $app) => new QueueEventSubscriber(
            buffer: $app->make(TransitionBuffer::class),
            sequence: $app->make(SequenceAssigner::class),
            fingerprinter: $app->make(ExceptionFingerprinter::class),
            correlation: $app->make(CorrelationExtractor::class),
            tenant: $app->make(TenantResolver::class),
            logger: $app->make(LoggerInterface::class),
            except: array_values((array) config('argus.capture.except', [])),
            messageMaxLength: (int) config('argus.exception_message.max_length', 1000),
        ));
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/argus.php' => $this->app->configPath('argus.php'),
        ], 'argus-config');

        if (config('argus.store') === 'postgres') {
            $migrations = __DIR__.'/../database/migrations/postgres';
            $this->loadMigrationsFrom($migrations);
            $this->publishes([
                $migrations => $this->app->databasePath('migrations'),
            ], 'argus-postgres-migrations');
        }

        $this->app->make(QueueEventSubscriber::class)->subscribe($this->app->make(Dispatcher::class));

        if ($this->app->runningInConsole()) {
            $this->commands([
                ShipTransitionsCommand::class,
                ManagePartitionsCommand::class,
            ]);
        }
    }

    private function makeBuffer(Application $app): TransitionBuffer
    {
        $driver = config('argus.buffer.driver', 'redis');

        return match ($driver) {
            'redis' => new RedisListBuffer(
                $app->make('redis')->connection(config('argus.buffer.redis.connection', 'default')),
                (string) config('argus.buffer.redis.key', 'argus:transitions'),
            ),
            default => throw new InvalidArgumentException("Unknown argus buffer driver [{$driver}]"),
        };
    }

    private function makeStore(Application $app): TransitionStore
    {
        $store = config('argus.store', 'postgres');

        return match ($store) {
            'postgres' => $this->makePostgresStore($app),
            default => throw new InvalidArgumentException("Unknown argus store [{$store}]"),
        };
    }

    private function makePostgresStore(Application $app): PostgresTransitionStore
    {
        $connection = $app->make('db')->connection(config('argus.stores.postgres.connection', 'pgsql'));

        return new PostgresTransitionStore($connection, new PartitionManager($connection));
    }
}
```

- [ ] **Step 4: Run to verify it passes**

Run: `spin run php ./vendor/bin/phpunit --filter ServiceProviderTest`
Expected: PASS (5 tests).

- [ ] **Step 5: Run the full unit suite**

Run: `spin run php ./vendor/bin/phpunit --testsuite Unit`
Expected: PASS (all unit tests).

- [ ] **Step 6: Run the full integration suite**

Run: `spin run php ./vendor/bin/phpunit --testsuite Integration`
Expected: PASS (Postgres + Redis tests) or SKIPPED if services are down. Ensure `spin up -d` first so they run.

- [ ] **Step 7: Format**

Run: `spin run php ./vendor/bin/pint`
Expected: files formatted, no errors.

- [ ] **Step 8: Commit**

```bash
git add -A
git commit -m "feat: wire ArgusServiceProvider bindings (storage/buffer swap seam)"
```

---

## Task 17: README

**Files:**
- Create/Modify: `README.md`

- [ ] **Step 1: Write `README.md`**

```markdown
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
```

- [ ] **Step 2: Verify it renders (no broken fences) and commit**

Run: `git add -A && git commit -m "docs: add README with buffer and storage-swap explanations"`

---

## Self-review notes (addressed)

- **Spec coverage:** scaffold (T1), config exposing store/whitelist/retention (T8), JobTransition + toArray/fromArray/isTerminal (T3), TransitionStore + TransitionQuery placeholder + TransitionBuffer (T7), Postgres two-table + correlation child + partitioning + retention (T9/T10/T11/T15), listeners for the five events + deterministic sequence + buffer + shipper backpressure (T4/T12/T13/T14), fingerprinting (T5), correlation whitelist (T6), required unit + integration + non-blocking tests (T3/T5/T6/T11/T13), README seam + buffer writeup (T17). Backend-scoped migration loading is gated in T16.
- **Type consistency:** `TransitionBuffer` uses `push`/`drain`/`ack` consistently across T7/T12/T13/T14/T16. `PartitionManager` exposes `ensurePartition`/`precreate`/`dropAged` consistently across T10/T11/T15. `TransitionStore::record(iterable)` consistent across T7/T11/T14/T16.
- **Known unknowns** (testbench/phpunit versions, php image tag, JobQueued constructor) are flagged at the top and at point of use, to be confirmed on first run rather than guessed silently.
```
