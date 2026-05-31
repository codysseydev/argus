<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\SequenceAssigner;
use Argus\Support\TransitionType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SequenceAssignerTest extends TestCase
{
    #[Test]
    public function it_assigns_deterministic_sequences_per_attempt_and_kind(): void
    {
        $assigner = new SequenceAssigner();

        $this->assertSame(0, $assigner->assign(TransitionType::QUEUED, 0));
        $this->assertSame(11, $assigner->assign(TransitionType::PROCESSING, 1));
        $this->assertSame(13, $assigner->assign(TransitionType::FAILED, 1));
        $this->assertSame(14, $assigner->assign(TransitionType::RELEASED, 1));
        $this->assertSame(21, $assigner->assign(TransitionType::PROCESSING, 2));
    }

    #[Test]
    public function redelivery_of_the_same_event_reproduces_the_same_sequence(): void
    {
        $assigner = new SequenceAssigner();

        $first = $assigner->assign(TransitionType::FAILED, 2);
        $second = $assigner->assign(TransitionType::FAILED, 2);

        $this->assertSame($first, $second);
    }
}
