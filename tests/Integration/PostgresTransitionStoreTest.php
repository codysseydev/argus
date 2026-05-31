<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Storage\Postgres\PartitionManager;
use Argus\Storage\Postgres\PostgresTransitionStore;
use Argus\Support\JobTransition;
use Argus\Support\TransitionType;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class PostgresTransitionStoreTest extends IntegrationTestCase
{
    // The job_uuid column is a real Postgres uuid; use a valid UUID for fixtures.
    private const JOB_UUID = '00000000-0000-4000-8000-000000000001';

    private function store(): PostgresTransitionStore
    {
        return new PostgresTransitionStore($this->db(), new PartitionManager($this->db()));
    }

    /**
     * A representative 5-transition lifecycle for one job:
     *   queued -> processing(a1) -> released(a1) -> processing(a2) -> failed(a2)
     *
     * @return list<JobTransition>
     */
    private function lifecycle(): array
    {
        $at = CarbonImmutable::parse('2026-05-31T10:00:00+00:00');
        $corr = ['request_id' => 'r-1'];

        return [
            new JobTransition(self::JOB_UUID, 0, TransitionType::QUEUED, 'App\\Jobs\\X', 'default', 'tenant-1', 0, $at, null, null, null, $corr),
            new JobTransition(self::JOB_UUID, 11, TransitionType::PROCESSING, 'App\\Jobs\\X', 'default', 'tenant-1', 1, $at->addSeconds(1), null, null, null, []),
            new JobTransition(self::JOB_UUID, 14, TransitionType::RELEASED, 'App\\Jobs\\X', 'default', 'tenant-1', 1, $at->addSeconds(2), 1000, 'fp-boom', 'boom', []),
            new JobTransition(self::JOB_UUID, 21, TransitionType::PROCESSING, 'App\\Jobs\\X', 'default', 'tenant-1', 2, $at->addSeconds(3), null, null, null, []),
            new JobTransition(self::JOB_UUID, 23, TransitionType::FAILED, 'App\\Jobs\\X', 'default', 'tenant-1', 2, $at->addSeconds(4), 1500, 'fp-boom', 'boom again', []),
        ];
    }

    #[Test]
    public function five_transitions_produce_one_state_row_and_five_history_rows(): void
    {
        $this->store()->record($this->lifecycle());

        $this->assertSame(5, (int) $this->db()->table('job_transitions')->count());

        $state = $this->db()->table('job_state')->where('job_uuid', self::JOB_UUID)->first();
        $this->assertNotNull($state);
        $this->assertSame('failed', $state->status);
        $this->assertSame(2, (int) $state->attempts);
        $this->assertSame(23, (int) $state->last_sequence);
        $this->assertNotNull($state->dispatched_at);
        $this->assertNotNull($state->finished_at);

        // correlation written once for the job
        $this->assertSame(1, (int) $this->db()->table('job_correlation')->where('job_uuid', self::JOB_UUID)->count());
    }

    #[Test]
    public function re_recording_the_same_transitions_changes_nothing(): void
    {
        $store = $this->store();
        $store->record($this->lifecycle());
        $store->record($this->lifecycle()); // replay

        $this->assertSame(5, (int) $this->db()->table('job_transitions')->count());
        $this->assertSame(1, (int) $this->db()->table('job_state')->count());

        $state = $this->db()->table('job_state')->where('job_uuid', self::JOB_UUID)->first();
        $this->assertSame('failed', $state->status);
        $this->assertSame(23, (int) $state->last_sequence);
    }

    #[Test]
    public function an_out_of_order_older_transition_does_not_regress_state(): void
    {
        $store = $this->store();
        $store->record($this->lifecycle()); // final state failed @ seq 23

        // Replay an earlier processing transition after the terminal one.
        $at = CarbonImmutable::parse('2026-05-31T10:00:01+00:00');
        $store->record([
            new JobTransition(self::JOB_UUID, 11, TransitionType::PROCESSING, 'App\\Jobs\\X', 'default', 'tenant-1', 1, $at, null, null, null, []),
        ]);

        $state = $this->db()->table('job_state')->where('job_uuid', self::JOB_UUID)->first();
        $this->assertSame('failed', $state->status, 'older sequence must not overwrite the terminal state');
        $this->assertSame(23, (int) $state->last_sequence);
    }
}
