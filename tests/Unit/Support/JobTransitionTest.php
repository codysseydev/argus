<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobTransitionTest extends TestCase
{
    private function make(TransitionType $type): JobTransition
    {
        return new JobTransition(
            jobUuid: 'job-uuid-1',
            sequence: 23,
            transition: $type,
            jobClass: 'App\\Jobs\\SendInvoice',
            queue: 'billing',
            tenantId: 'tenant-9',
            attempt: 2,
            occurredAt: CarbonImmutable::parse('2026-05-31T10:00:00+00:00'),
            durationMs: 1200,
            exceptionFingerprint: 'abc123',
            exceptionMessage: 'boom',
            correlationIds: ['request_id' => 'r-1', 'trace_id' => 't-1'],
        );
    }

    #[Test]
    public function it_round_trips_through_to_array_and_from_array(): void
    {
        $original = $this->make(TransitionType::FAILED);

        $restored = JobTransition::fromArray($original->toArray());

        $this->assertEquals($original->toArray(), $restored->toArray());
    }

    #[Test]
    public function processed_and_failed_are_terminal(): void
    {
        $this->assertTrue($this->make(TransitionType::PROCESSED)->isTerminal());
        $this->assertTrue($this->make(TransitionType::FAILED)->isTerminal());
    }

    #[Test]
    public function queued_processing_and_released_are_not_terminal(): void
    {
        $this->assertFalse($this->make(TransitionType::QUEUED)->isTerminal());
        $this->assertFalse($this->make(TransitionType::PROCESSING)->isTerminal());
        $this->assertFalse($this->make(TransitionType::RELEASED)->isTerminal());
    }
}
