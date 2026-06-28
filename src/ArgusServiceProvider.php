<?php

declare(strict_types=1);

namespace Argus;

use Argus\Alerting\AlertEvaluator;
use Argus\Alerting\AlertService;
use Argus\Alerting\AlertSinkRegistry;
use Argus\Alerting\EvaluateAlertsCommand;
use Argus\Alerting\Sinks\SlackSink;
use Argus\Alerting\Sinks\WebhookSink;
use Argus\Contracts\AlertFiringStore;
use Argus\Contracts\AlertRuleStore;
use Argus\Contracts\AlertSink;
use Argus\Contracts\SavedSearchStore;
use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionQuery;
use Argus\Contracts\TransitionStore;
use Argus\Ingestion\QueueEventSubscriber;
use Argus\Ingestion\RedisListBuffer;
use Argus\Ingestion\ShipTransitionsCommand;
use Argus\Query\FilterCodec;
use Argus\Query\JobQueryService;
use Argus\SavedSearches\SavedSearchService;
use Argus\Storage\Mysql\ManageMysqlPartitionsCommand;
use Argus\Storage\Mysql\MysqlAlertFiringStore;
use Argus\Storage\Mysql\MysqlAlertRuleStore;
use Argus\Storage\Mysql\MysqlPartitionManager;
use Argus\Storage\Mysql\MysqlSavedSearchStore;
use Argus\Storage\Mysql\MysqlTransitionStore;
use Argus\Storage\Postgres\ManagePartitionsCommand;
use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresAlertFiringStore;
use Argus\Storage\Postgres\PostgresAlertRuleStore;
use Argus\Storage\Postgres\PostgresSavedSearchStore;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\Contracts\TenantResolver;
use Argus\Support\CorrelationExtractor;
use Argus\Support\ExceptionFingerprinter;
use Argus\Support\MessageScrubber;
use Argus\Support\NullTenantResolver;
use Argus\Support\SequenceAssigner;
use Carbon\FactoryImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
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

        $this->registerMonitoring();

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

        if (config('argus.store') === 'mysql') {
            $migrations = __DIR__.'/../database/migrations/mysql';
            $this->loadMigrationsFrom($migrations);
            $this->publishes([
                $migrations => $this->app->databasePath('migrations'),
            ], 'argus-mysql-migrations');
        }

        $this->app->make(QueueEventSubscriber::class)->subscribe($this->app->make(Dispatcher::class));

        if ($this->app->runningInConsole()) {
            $this->commands([
                ShipTransitionsCommand::class,
                ManagePartitionsCommand::class,
                ManageMysqlPartitionsCommand::class,
                EvaluateAlertsCommand::class,
            ]);
        }

        $this->scheduleMaintenance();
        $this->scheduleAlerts();
    }

    private function scheduleMaintenance(): void
    {
        if (! config('argus.schedule.enabled', true)) {
            return;
        }

        // Wire only when the scheduler is actually resolved, so this is inert in
        // request/worker contexts and the host app does not have to add the entry.
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $command = config('argus.store') === 'mysql'
                ? ManageMysqlPartitionsCommand::class
                : ManagePartitionsCommand::class;

            $schedule->command($command)
                ->dailyAt((string) config('argus.schedule.partitions_at', '00:10'))
                ->name('argus-partitions')
                ->withoutOverlapping();
        });
    }

    /**
     * Saved searches + threshold alerting. Storage goes through the same swappable
     * seam as transitions: an interface here, a config-selected concrete store, so
     * a future OpenSearch backend implements the same interfaces with no service
     * changes. Sinks are pluggable behind {@see AlertSinkRegistry}; the host app
     * registers custom sinks (PagerDuty, email) on that singleton.
     */
    private function registerMonitoring(): void
    {
        $this->app->singleton(FilterCodec::class);

        // PSR clock so the alert cool-down logic is deterministically testable.
        $this->app->bind(ClockInterface::class, fn () => new FactoryImmutable);

        $this->app->singleton(SavedSearchStore::class, fn (Application $app) => $this->makeSavedSearchStore($app));
        $this->app->singleton(AlertRuleStore::class, fn (Application $app) => $this->makeAlertRuleStore($app));
        $this->app->singleton(AlertFiringStore::class, fn (Application $app) => $this->makeAlertFiringStore($app));

        $this->app->singleton(SavedSearchService::class);
        $this->app->singleton(AlertService::class);
        $this->app->singleton(AlertEvaluator::class);

        $this->app->singleton(AlertSinkRegistry::class, fn (Application $app) => $this->makeSinkRegistry($app));
    }

    private function makeSavedSearchStore(Application $app): SavedSearchStore
    {
        $store = config('argus.store', 'postgres');

        return match ($store) {
            'postgres' => new PostgresSavedSearchStore(
                $app->make('db')->connection(config('argus.stores.postgres.connection', 'pgsql')),
                $app->make(FilterCodec::class),
            ),
            'mysql' => new MysqlSavedSearchStore(
                $app->make('db')->connection(config('argus.stores.mysql.connection', 'mysql')),
                $app->make(FilterCodec::class),
            ),
            default => throw new InvalidArgumentException("Unknown argus store [{$store}]"),
        };
    }

    private function makeAlertRuleStore(Application $app): AlertRuleStore
    {
        $store = config('argus.store', 'postgres');

        return match ($store) {
            'postgres' => new PostgresAlertRuleStore(
                $app->make('db')->connection(config('argus.stores.postgres.connection', 'pgsql')),
            ),
            'mysql' => new MysqlAlertRuleStore(
                $app->make('db')->connection(config('argus.stores.mysql.connection', 'mysql')),
            ),
            default => throw new InvalidArgumentException("Unknown argus store [{$store}]"),
        };
    }

    private function makeAlertFiringStore(Application $app): AlertFiringStore
    {
        $store = config('argus.store', 'postgres');

        return match ($store) {
            'postgres' => new PostgresAlertFiringStore(
                $app->make('db')->connection(config('argus.stores.postgres.connection', 'pgsql')),
            ),
            'mysql' => new MysqlAlertFiringStore(
                $app->make('db')->connection(config('argus.stores.mysql.connection', 'mysql')),
            ),
            default => throw new InvalidArgumentException("Unknown argus store [{$store}]"),
        };
    }

    /**
     * Slack and webhook ship in the box; each is registered only when configured.
     * Any additional sink is a matter of implementing {@see AlertSink}
     * and calling register() on this singleton from the host app's provider.
     */
    private function makeSinkRegistry(Application $app): AlertSinkRegistry
    {
        $registry = new AlertSinkRegistry;
        $http = $app->make(HttpFactory::class);

        $slackUrl = config('argus.alerting.sinks.slack.webhook_url');
        if (is_string($slackUrl) && $slackUrl !== '') {
            $registry->register(new SlackSink($http, $slackUrl));
        }

        $webhookUrl = config('argus.alerting.sinks.webhook.url');
        if (is_string($webhookUrl) && $webhookUrl !== '') {
            $registry->register(new WebhookSink(
                $http,
                $webhookUrl,
                (array) config('argus.alerting.sinks.webhook.headers', []),
            ));
        }

        return $registry;
    }

    private function scheduleAlerts(): void
    {
        if (! config('argus.alerting.enabled', true)) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->command(EvaluateAlertsCommand::class)
                ->cron((string) config('argus.alerting.cadence', '*/5 * * * *'))
                ->name('argus-evaluate-alerts')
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
            'mysql' => $this->makeMysqlStore($app),
            default => throw new InvalidArgumentException("Unknown argus store [{$store}]"),
        };
    }

    private function makePostgresStore(Application $app): PostgresTransitionStore
    {
        $connection = $app->make('db')->connection(config('argus.stores.postgres.connection', 'pgsql'));

        return new PostgresTransitionStore($connection, new PartitionManager($connection));
    }

    private function makeMysqlStore(Application $app): MysqlTransitionStore
    {
        $connection = $app->make('db')->connection(config('argus.stores.mysql.connection', 'mysql'));

        return new MysqlTransitionStore($connection, new MysqlPartitionManager($connection));
    }
}
