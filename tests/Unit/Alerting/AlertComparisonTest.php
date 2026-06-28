<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Alerting;

use Argus\Alerting\AlertComparison;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class AlertComparisonTest extends TestCase
{
    #[Test]
    public function greater_than_breaches_only_above_the_threshold(): void
    {
        $gt = AlertComparison::GREATER_THAN;

        $this->assertTrue($gt->breaches(11.0, 10.0));
        $this->assertFalse($gt->breaches(10.0, 10.0));
        $this->assertFalse($gt->breaches(9.0, 10.0));
    }

    #[Test]
    public function less_than_breaches_only_below_the_threshold(): void
    {
        $lt = AlertComparison::LESS_THAN;

        $this->assertTrue($lt->breaches(9.0, 10.0));
        $this->assertFalse($lt->breaches(10.0, 10.0));
        $this->assertFalse($lt->breaches(11.0, 10.0));
    }
}
