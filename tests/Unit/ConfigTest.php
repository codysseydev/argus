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
