<?php

declare(strict_types=1);

namespace Argus\Tests;

use Illuminate\Database\ConnectionInterface;
use Throwable;

abstract class MysqlIntegrationTestCase extends TestCase
{
    protected string $connection = 'mysql_test';

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        // Override the active store so the service provider loads MySQL migrations.
        $app['config']->set('argus.store', 'mysql');
    }

    protected function setUp(): void
    {
        parent::setUp();

        try {
            $this->app['db']->connection($this->connection)->getPdo();
        } catch (Throwable $e) {
            $this->markTestSkipped('MySQL not available: '.$e->getMessage());
        }

        // Fresh schema each test. Not using RefreshDatabase: DDL/partition drops
        // must really commit, which a wrapping transaction would prevent.
        $this->artisan('migrate:fresh', ['--database' => $this->connection])->run();
    }

    protected function db(): ConnectionInterface
    {
        return $this->app['db']->connection($this->connection);
    }
}
