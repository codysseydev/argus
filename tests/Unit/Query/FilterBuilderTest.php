<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Query;

use Argus\Query\FilterBuilder;
use Argus\Query\JobFilter;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FilterBuilderTest extends TestCase
{
    #[Test]
    public function an_empty_builder_produces_an_all_null_filter_with_default_paging(): void
    {
        $filter = FilterBuilder::make()->build();

        $this->assertInstanceOf(JobFilter::class, $filter);
        $this->assertNull($filter->jobClass);
        $this->assertNull($filter->queue);
        $this->assertNull($filter->tenantId);
        $this->assertNull($filter->status);
        $this->assertNull($filter->attemptMin);
        $this->assertNull($filter->attemptMax);
        $this->assertNull($filter->since);
        $this->assertNull($filter->until);
        $this->assertNull($filter->correlationKey);
        $this->assertNull($filter->correlationValue);
        $this->assertSame(100, $filter->limit);
        $this->assertSame(0, $filter->offset);
    }

    #[Test]
    public function it_builds_a_fully_specified_filter(): void
    {
        $since = CarbonImmutable::parse('2026-05-01T00:00:00+00:00');
        $until = CarbonImmutable::parse('2026-05-31T00:00:00+00:00');

        $filter = FilterBuilder::make()
            ->jobClass('App\\Jobs\\SendEmail')
            ->queue('emails')
            ->tenant('tenant-1')
            ->status(TransitionType::FAILED)
            ->attemptBetween(2, 5)
            ->between($since, $until)
            ->correlation('request_id', 'r-123')
            ->limit(50)
            ->offset(100)
            ->build();

        $this->assertSame('App\\Jobs\\SendEmail', $filter->jobClass);
        $this->assertSame('emails', $filter->queue);
        $this->assertSame('tenant-1', $filter->tenantId);
        $this->assertSame(TransitionType::FAILED, $filter->status);
        $this->assertSame(2, $filter->attemptMin);
        $this->assertSame(5, $filter->attemptMax);
        $this->assertTrue($since->equalTo($filter->since));
        $this->assertTrue($until->equalTo($filter->until));
        $this->assertSame('request_id', $filter->correlationKey);
        $this->assertSame('r-123', $filter->correlationValue);
        $this->assertSame(50, $filter->limit);
        $this->assertSame(100, $filter->offset);
    }

    #[Test]
    public function the_filter_is_immutable_each_step_returns_a_new_builder(): void
    {
        $base = FilterBuilder::make()->tenant('tenant-1');
        $a = $base->status(TransitionType::FAILED)->build();
        $b = $base->status(TransitionType::PROCESSED)->build();

        $this->assertSame(TransitionType::FAILED, $a->status);
        $this->assertSame(TransitionType::PROCESSED, $b->status);
        $this->assertSame('tenant-1', $a->tenantId);
        $this->assertSame('tenant-1', $b->tenantId);
    }

    #[Test]
    public function correlation_requires_both_key_and_value(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FilterBuilder::make()->correlation('request_id', '');
    }

    #[Test]
    public function a_negative_limit_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        FilterBuilder::make()->limit(-1);
    }
}
