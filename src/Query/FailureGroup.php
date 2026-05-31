<?php

declare(strict_types=1);

namespace Argus\Query;

use Carbon\CarbonImmutable;

/**
 * Failures collapsed by exception fingerprint within a filter + time window,
 * returned by groupFailures(). The representative message is a scrubbed example
 * message for the group; the fingerprint is the stable root-cause key.
 */
final readonly class FailureGroup
{
    public function __construct(
        public string $fingerprint,
        public ?string $representativeMessage,
        public int $count,
        public CarbonImmutable $firstSeen,
        public CarbonImmutable $lastSeen,
    ) {}
}
