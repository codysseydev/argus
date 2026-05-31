<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Ingestion\QueueEventSubscriber;
use Argus\Support\CorrelationExtractor;
use Argus\Support\ExceptionFingerprinter;
use Argus\Support\JobTransition;
use Argus\Support\MessageScrubber;
use Argus\Support\NullTenantResolver;
use Argus\Support\SequenceAssigner;
use Argus\Support\TransitionType;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobQueued;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

final class RecordingBuffer implements TransitionBuffer
{
    /** @var array<int, JobTransition> */
    public array $pushed = [];

    public function push(JobTransition $transition): void
    {
        $this->pushed[] = $transition;
    }

    public function drain(int $max): array
    {
        return [];
    }

    public function ack(array $transitions): void {}
}

final class ThrowingBuffer implements TransitionBuffer
{
    public function push(JobTransition $transition): void
    {
        throw new RuntimeException('storage down');
    }

    public function drain(int $max): array
    {
        return [];
    }

    public function ack(array $transitions): void {}
}

final class QueueEventSubscriberTest extends TestCase
{
    private function subscriber(TransitionBuffer $buffer): QueueEventSubscriber
    {
        return new QueueEventSubscriber(
            buffer: $buffer,
            sequence: new SequenceAssigner,
            fingerprinter: new ExceptionFingerprinter(5, ''),
            correlation: new CorrelationExtractor(['request_id']),
            tenant: new NullTenantResolver,
            logger: new NullLogger,
            scrubber: new MessageScrubber,
            except: [],
            messageMaxLength: 1000,
        );
    }

    private function queuedEvent(): JobQueued
    {
        $job = new class
        {
            public string $request_id = 'r-1';
        };

        // NOTE: JobQueued's constructor arg order is version-sensitive. Laravel 13.12
        // signature: (connectionName, queue, id, job, payload, delay). The asserted
        // behavior is unchanged.
        return new JobQueued(
            connectionName: 'redis',
            queue: 'default',
            id: 'id-1',
            job: $job,
            payload: json_encode(['uuid' => 'u-1', 'displayName' => $job::class]),
            delay: null,
        );
    }

    #[Test]
    public function it_builds_a_queued_transition_and_pushes_it(): void
    {
        $buffer = new RecordingBuffer;

        $this->subscriber($buffer)->handleQueued($this->queuedEvent());

        $this->assertCount(1, $buffer->pushed);
        $t = $buffer->pushed[0];
        $this->assertSame('u-1', $t->jobUuid);
        $this->assertSame(TransitionType::QUEUED, $t->transition);
        $this->assertSame(0, $t->sequence);
        $this->assertSame(['request_id' => 'r-1'], $t->correlationIds);
    }

    #[Test]
    public function it_scrubs_identifiers_from_failed_job_exception_messages(): void
    {
        $buffer = new RecordingBuffer;

        $job = new class
        {
            public function uuid(): string
            {
                return 'u-2';
            }

            public function resolveName(): string
            {
                return 'App\\Jobs\\Y';
            }

            public function getQueue(): string
            {
                return 'default';
            }

            public function attempts(): int
            {
                return 1;
            }

            /** @return array<string, mixed> */
            public function payload(): array
            {
                return [];
            }
        };

        $exception = new RuntimeException('User 1234567 with token a@b.com failed');
        $event = new JobFailed('redis', $job, $exception);

        $this->subscriber($buffer)->handleFailed($event);

        $this->assertCount(1, $buffer->pushed);
        $this->assertSame('User [id] with token [email] failed', $buffer->pushed[0]->exceptionMessage);
    }

    #[Test]
    public function a_buffer_failure_never_throws_into_the_worker(): void
    {
        $subscriber = $this->subscriber(new ThrowingBuffer);

        // Must not throw. If push() bubbled up, the queue worker would crash.
        $subscriber->handleQueued($this->queuedEvent());

        $this->assertTrue(true, 'capture failure was swallowed');
    }
}
