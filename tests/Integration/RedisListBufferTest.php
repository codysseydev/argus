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
