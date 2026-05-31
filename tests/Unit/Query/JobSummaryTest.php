<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Query;

use Argus\Query\JobSummary;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class JobSummaryTest extends TestCase
{
    private function summary(?CarbonImmutable $finishedAt): JobSummary
    {
        return new JobSummary(
            jobUuid: 'u-1',
            jobClass: 'App\\Jobs\\X',
            queue: 'default',
            tenantId: 'tenant-1',
            status: 'processing',
            attempts: 1,
            dispatchedAt: CarbonImmutable::parse('2026-05-31T10:00:00+00:00'),
            finishedAt: $finishedAt,
            durationMs: null,
            exceptionFingerprint: null,
        );
    }

    #[Test]
    public function a_job_with_no_finish_time_is_in_flight(): void
    {
        $this->assertTrue($this->summary(null)->isInFlight());
    }

    #[Test]
    public function a_finished_job_is_not_in_flight(): void
    {
        $this->assertFalse($this->summary(CarbonImmutable::parse('2026-05-31T10:00:05+00:00'))->isInFlight());
    }
}
