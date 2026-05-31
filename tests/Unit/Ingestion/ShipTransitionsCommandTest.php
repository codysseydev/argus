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
