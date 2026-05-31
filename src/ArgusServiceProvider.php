<?php

declare(strict_types=1);

namespace Argus;

use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionQuery;
use Argus\Contracts\TransitionStore;
use Argus\Ingestion\QueueEventSubscriber;
use Argus\Ingestion\RedisListBuffer;
use Argus\Ingestion\ShipTransitionsCommand;
use Argus\Query\JobQueryService;
use Argus\Storage\Postgres\ManagePartitionsCommand;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\Contracts\TenantResolver;
use Argus\Support\CorrelationExtractor;
use Argus\Support\ExceptionFingerprinter;
use Argus\Support\MessageScrubber;
use Argus\Support\NullTenantResolver;
use Argus\Support\SequenceAssigner;
use Illuminate\Console\Scheduling\Schedule;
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

            return $class ? $app->make($class) : new NullTenantResolver;
        });

        $this->app->singleton(TransitionBuffer::class, fn (Application $app) => $this->makeBuffer($app));

        $this->app->singleton(TransitionStore::class, fn (Application $app) => $this->makeStore($app));

        // The read side is the same concrete backend instance as the write side.
        // Resolving via the interface keeps the seam: a future read-only backend
        // could be bound here independently without touching the query layer.
        $this->app->singleton(TransitionQuery::class, function (Application $app) {
            $store = $app->make(TransitionStore::class);

            if (! $store instanceof TransitionQuery) {
                throw new InvalidArgumentException(
                    'The configured argus store ['.config('argus.store').'] does not support reads.'
                );
            }

            return $store;
        });

        $this->app->singleton(JobQueryService::class);

        $this->app->singleton(QueueEventSubscriber::class, fn (Application $app) => new QueueEventSubscriber(
            buffer: $app->make(TransitionBuffer::class),
            sequence: $app->make(SequenceAssigner::class),
            fingerprinter: $app->make(ExceptionFingerprinter::class),
            correlation: $app->make(CorrelationExtractor::class),
            tenant: $app->make(TenantResolver::class),
            logger: $app->make(LoggerInterface::class),
            scrubber: $app->make(MessageScrubber::class),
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

        $this->scheduleMaintenance();
    }

    private function scheduleMaintenance(): void
    {
        if (! config('argus.schedule.enabled', true)) {
            return;
        }

        // Wire only when the scheduler is actually resolved, so this is inert in
        // request/worker contexts and the host app does not have to add the entry.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command(ManagePartitionsCommand::class)
                ->dailyAt((string) config('argus.schedule.partitions_at', '00:10'))
                ->name('argus-partitions')
                ->withoutOverlapping();
        });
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
