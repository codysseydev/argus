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

        $app['config']->set('argus.stores.mysql.connection', 'mysql_test');
        $app['config']->set('database.connections.mysql_test', [
            'driver' => 'mysql',
            'host' => env('DB_MYSQL_HOST', '127.0.0.1'),
            'port' => (int) env('DB_MYSQL_PORT', 3306),
            'database' => env('DB_MYSQL_DATABASE', 'testing'),
            'username' => env('DB_MYSQL_USERNAME', 'argus'),
            'password' => env('DB_MYSQL_PASSWORD', 'argus'),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_0900_ai_ci',
            'prefix' => '',
            'strict' => true,
        ]);
    }
}
