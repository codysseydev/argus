<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\TransitionType;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class TransitionTypeTest extends TestCase
{
    #[Test]
    public function it_exposes_the_five_lifecycle_states(): void
    {
        $this->assertSame('queued', TransitionType::QUEUED->value);
        $this->assertSame('processing', TransitionType::PROCESSING->value);
        $this->assertSame('processed', TransitionType::PROCESSED->value);
        $this->assertSame('failed', TransitionType::FAILED->value);
        $this->assertSame('released', TransitionType::RELEASED->value);
    }

    #[Test]
    public function it_round_trips_from_value(): void
    {
        $this->assertSame(TransitionType::FAILED, TransitionType::from('failed'));
    }
}
