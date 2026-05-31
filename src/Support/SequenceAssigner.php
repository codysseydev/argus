<?php

declare(strict_types=1);

namespace Argus\Support;

final class SequenceAssigner
{
    private const ORDINALS = [
        'queued' => 0,
        'processing' => 1,
        'processed' => 2,
        'failed' => 3,
        'released' => 4,
    ];

    public function assign(TransitionType $transition, int $attempt): int
    {
        return $attempt * 10 + self::ORDINALS[$transition->value];
    }
}
