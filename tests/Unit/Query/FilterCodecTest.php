<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Query;

use Argus\Query\FilterBuilder;
use Argus\Query\FilterCodec;
use Argus\Query\JobFilter;
use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class FilterCodecTest extends TestCase
{
    private function codec(): FilterCodec
    {
        return new FilterCodec;
    }

    #[Test]
    public function a_fully_populated_filter_round_trips_field_for_field(): void
    {
        $filter = FilterBuilder::make()
            ->jobClass('App\\Jobs\\SendEmail')
            ->queue('emails')
            ->tenant('tenant-1')
            ->status(TransitionType::FAILED)
            ->attemptBetween(2, 5)
            ->between(
                CarbonImmutable::parse('2026-05-10T08:30:00+00:00'),
                CarbonImmutable::parse('2026-05-20T18:45:00+00:00'),
            )
            ->correlation('request_id', 'r-abc123')
            ->limit(50)
            ->offset(10)
            ->build();

        $decoded = $this->codec()->decode($this->codec()->encode($filter));

        $this->assertSame($filter->jobClass, $decoded->jobClass);
        $this->assertSame($filter->queue, $decoded->queue);
        $this->assertSame($filter->tenantId, $decoded->tenantId);
        $this->assertSame($filter->status, $decoded->status);
        $this->assertSame($filter->attemptMin, $decoded->attemptMin);
        $this->assertSame($filter->attemptMax, $decoded->attemptMax);
        $this->assertTrue($filter->since->equalTo($decoded->since));
        $this->assertTrue($filter->until->equalTo($decoded->until));
        $this->assertSame($filter->correlationKey, $decoded->correlationKey);
        $this->assertSame($filter->correlationValue, $decoded->correlationValue);
        $this->assertSame($filter->limit, $decoded->limit);
        $this->assertSame($filter->offset, $decoded->offset);
    }

    #[Test]
    public function an_empty_filter_round_trips_with_all_nulls_preserved(): void
    {
        $filter = new JobFilter;

        $decoded = $this->codec()->decode($this->codec()->encode($filter));

        $this->assertNull($decoded->jobClass);
        $this->assertNull($decoded->status);
        $this->assertNull($decoded->since);
        $this->assertNull($decoded->until);
        $this->assertNull($decoded->correlationKey);
        $this->assertSame(100, $decoded->limit);
        $this->assertSame(0, $decoded->offset);
    }

    #[Test]
    public function the_encoded_form_is_json_safe(): void
    {
        $filter = FilterBuilder::make()
            ->status(TransitionType::PROCESSING)
            ->since(CarbonImmutable::parse('2026-05-10T08:30:00+00:00'))
            ->build();

        $json = json_encode($this->codec()->encode($filter));
        $this->assertIsString($json);

        $decoded = $this->codec()->decode(json_decode($json, true));
        $this->assertSame(TransitionType::PROCESSING, $decoded->status);
        $this->assertTrue($decoded->since->equalTo(CarbonImmutable::parse('2026-05-10T08:30:00+00:00')));
    }
}
