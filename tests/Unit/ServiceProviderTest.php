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
