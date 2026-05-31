<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Contracts\TransitionStore;
use Argus\Query\FilterBuilder;
use Argus\Query\JobQueryService;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class JobQueryServiceBindingTest extends IntegrationTestCase
{
    private const JOB = '00000000-0000-4000-8000-000000000099';

    #[Test]
    public function the_container_resolves_a_postgres_backed_query_service(): void
    {
        // Write through the store contract...
        $at = CarbonImmutable::parse('2026-05-15T10:00:00+00:00');
        $this->app->make(TransitionStore::class)->record([
            new JobTransition(self::JOB, 0, TransitionType::QUEUED, 'App\\Jobs\\Z', 'default', 'tenant-7', 0, $at, null, null, null, ['request_id' => 'r-7']),
            new JobTransition(self::JOB, 23, TransitionType::FAILED, 'App\\Jobs\\Z', 'default', 'tenant-7', 1, $at->addSeconds(2), 30, 'fp-x', 'boom', []),
        ]);

        // ...and read through the resolved service.
        $service = $this->app->make(JobQueryService::class);

        $results = $service->search(FilterBuilder::make()->tenant('tenant-7')->build());
        $this->assertCount(1, $results);
        $this->assertSame(self::JOB, $results[0]->jobUuid);
        $this->assertFalse($results[0]->isInFlight());

        $history = $service->getHistory(self::JOB);
        $this->assertCount(2, $history);

        $groups = $service->groupFailures(FilterBuilder::make()->build());
        $this->assertCount(1, $groups);
        $this->assertSame('fp-x', $groups[0]->fingerprint);
    }
}
