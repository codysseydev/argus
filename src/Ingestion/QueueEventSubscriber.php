<?php

declare(strict_types=1);

namespace Argus\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Support\Contracts\TenantResolver;
use Argus\Support\CorrelationExtractor;
use Argus\Support\ExceptionFingerprinter;
use Argus\Support\JobTransition;
use Argus\Support\MessageScrubber;
use Argus\Support\SequenceAssigner;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\JobReleasedAfterException;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;
use Throwable;

final class QueueEventSubscriber
{
    /** @var array<string, float> microtime starts keyed by job uuid */
    private array $startedAt = [];

    /**
     * @param  list<class-string>  $except
     */
    public function __construct(
        private TransitionBuffer $buffer,
        private SequenceAssigner $sequence,
        private ExceptionFingerprinter $fingerprinter,
        private CorrelationExtractor $correlation,
        private TenantResolver $tenant,
        private LoggerInterface $logger,
        private MessageScrubber $scrubber,
        private array $except,
        private int $messageMaxLength,
    ) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(JobQueued::class, [$this, 'handleQueued']);
        $events->listen(JobProcessing::class, [$this, 'handleProcessing']);
        $events->listen(JobProcessed::class, [$this, 'handleProcessed']);
        $events->listen(JobFailed::class, [$this, 'handleFailed']);
        $events->listen(JobReleasedAfterException::class, [$this, 'handleReleased']);
    }

    public function handleQueued(JobQueued $event): void
    {
        $this->guard(function () use ($event) {
            $payload = is_string($event->payload) ? (array) json_decode($event->payload, true) : (array) $event->payload;
            $uuid = $payload['uuid'] ?? null;
            if ($uuid === null) {
                return;
            }
            $job = is_object($event->job) ? $event->job : null;
            $class = $payload['displayName'] ?? ($job ? $job::class : (string) $event->job);
            if ($this->excluded($class)) {
                return;
            }

            $this->emit(TransitionType::QUEUED, (string) $uuid, $class, $event->queue ?? 'default', 0, null, null, $job);
        });
    }

    public function handleProcessing(JobProcessing $event): void
    {
        $this->guard(function () use ($event) {
            $uuid = $event->job->uuid();
            if ($uuid === null || $this->excluded($event->job->resolveName())) {
                return;
            }
            $this->startedAt[$uuid] = microtime(true);

            $this->emit(
                TransitionType::PROCESSING,
                $uuid,
                $event->job->resolveName(),
                $event->job->getQueue() ?? 'default',
                $event->job->attempts(),
                null,
                null,
                $this->resolveCommand($event->job),
            );
        });
    }

    public function handleProcessed(JobProcessed $event): void
    {
        $this->guard(fn () => $this->emitTerminal($event->job, TransitionType::PROCESSED, null));
    }

    public function handleFailed(JobFailed $event): void
    {
        $this->guard(fn () => $this->emitTerminal($event->job, TransitionType::FAILED, $event->exception));
    }

    public function handleReleased(JobReleasedAfterException $event): void
    {
        $this->guard(function () use ($event) {
            // Not all Laravel versions expose the exception on this event.
            $exception = property_exists($event, 'exception') ? $event->exception : null;
            $this->emitTerminal($event->job, TransitionType::RELEASED, $exception);
        });
    }

    private function emitTerminal(object $job, TransitionType $type, ?Throwable $exception): void
    {
        $uuid = $job->uuid();
        if ($uuid === null || $this->excluded($job->resolveName())) {
            return;
        }

        $duration = null;
        if (isset($this->startedAt[$uuid])) {
            $duration = (int) round((microtime(true) - $this->startedAt[$uuid]) * 1000);
            unset($this->startedAt[$uuid]);
        }

        $this->emit(
            $type,
            $uuid,
            $job->resolveName(),
            $job->getQueue() ?? 'default',
            $job->attempts(),
            $duration,
            $exception,
            $this->resolveCommand($job),
        );
    }

    private function emit(
        TransitionType $type,
        string $uuid,
        string $class,
        string $queue,
        int $attempt,
        ?int $durationMs,
        ?Throwable $exception,
        ?object $jobInstance,
    ): void {
        $transition = new JobTransition(
            jobUuid: $uuid,
            sequence: $this->sequence->assign($type, $attempt),
            transition: $type,
            jobClass: $class,
            queue: $queue,
            tenantId: $jobInstance ? $this->tenant->resolve($jobInstance) : null,
            attempt: $attempt,
            occurredAt: CarbonImmutable::now(),
            durationMs: $durationMs,
            exceptionFingerprint: $exception ? $this->fingerprinter->fingerprint($exception) : null,
            exceptionMessage: $exception ? $this->scrubber->scrub(Str::limit($exception->getMessage(), $this->messageMaxLength, '')) : null,
            correlationIds: $jobInstance ? $this->correlation->extract($jobInstance) : [],
        );

        $this->buffer->push($transition);
    }

    private function resolveCommand(object $job): ?object
    {
        try {
            $payload = $job->payload();
            $command = $payload['data']['command'] ?? null;

            return is_string($command) ? unserialize($command) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function excluded(string $class): bool
    {
        return in_array($class, $this->except, true);
    }

    private function guard(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            // Capturing observability data must NEVER break job processing.
            $this->logger->warning('argus: failed to capture job transition', ['exception' => $e]);
        }
    }
}
