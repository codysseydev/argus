<?php

declare(strict_types=1);

namespace Argus\Tests;

use Illuminate\Database\ConnectionInterface;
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

    protected function db(): ConnectionInterface
    {
        return $this->app['db']->connection($this->connection);
    }
}
