<?php

declare(strict_types=1);

namespace Argus\Support;

use Carbon\CarbonImmutable;

final readonly class JobTransition
{
    /**
     * @param  array<string, string>  $correlationIds
     */
    public function __construct(
        public string $jobUuid,
        public int $sequence,
        public TransitionType $transition,
        public string $jobClass,
        public string $queue,
        public ?string $tenantId,
        public int $attempt,
        public CarbonImmutable $occurredAt,
        public ?int $durationMs,
        public ?string $exceptionFingerprint,
        public ?string $exceptionMessage,
        public array $correlationIds,
    ) {}

    public function isTerminal(): bool
    {
        return in_array($this->transition, [TransitionType::PROCESSED, TransitionType::FAILED], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'job_uuid' => $this->jobUuid,
            'sequence' => $this->sequence,
            'transition' => $this->transition->value,
            'job_class' => $this->jobClass,
            'queue' => $this->queue,
            'tenant_id' => $this->tenantId,
            'attempt' => $this->attempt,
            'occurred_at' => $this->occurredAt->toIso8601String(),
            'duration_ms' => $this->durationMs,
            'exception_fingerprint' => $this->exceptionFingerprint,
            'exception_message' => $this->exceptionMessage,
            'correlation_ids' => $this->correlationIds,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            jobUuid: (string) $data['job_uuid'],
            sequence: (int) $data['sequence'],
            transition: TransitionType::from((string) $data['transition']),
            jobClass: (string) $data['job_class'],
            queue: (string) $data['queue'],
            tenantId: $data['tenant_id'] ?? null,
            attempt: (int) $data['attempt'],
            occurredAt: CarbonImmutable::parse((string) $data['occurred_at']),
            durationMs: isset($data['duration_ms']) ? (int) $data['duration_ms'] : null,
            exceptionFingerprint: $data['exception_fingerprint'] ?? null,
            exceptionMessage: $data['exception_message'] ?? null,
            correlationIds: $data['correlation_ids'] ?? [],
        );
    }
}
