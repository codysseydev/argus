<?php

declare(strict_types=1);

namespace Argus\Query;

use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;

/**
 * One step in a job's lifecycle, returned by history() in sequence order. The
 * exception message here is already scrubbed at ingestion (see MessageScrubber).
 */
final readonly class TransitionRecord
{
    public function __construct(
        public string $jobUuid,
        public int $sequence,
        public TransitionType $transition,
        public int $attempt,
        public CarbonImmutable $occurredAt,
        public ?int $durationMs,
        public ?string $exceptionFingerprint,
        public ?string $exceptionMessage,
    ) {}
}
