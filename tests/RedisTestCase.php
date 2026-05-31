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
