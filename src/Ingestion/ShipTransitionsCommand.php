<?php

declare(strict_types=1);

namespace Argus\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Contracts\TransitionStore;
use Illuminate\Console\Command;
use Throwable;

final class ShipTransitionsCommand extends Command
{
    protected $signature = 'argus:ship
        {--max-cycles=0 : Number of drain cycles before exiting (0 = run forever)}
        {--sleep=1 : Seconds to sleep when the buffer is empty or storage fails}';

    protected $description = 'Drain buffered job transitions and write them to the configured store.';

    public function handle(TransitionBuffer $buffer, TransitionStore $store): int
    {
        $maxCycles = (int) $this->option('max-cycles');
        $sleep = (int) $this->option('sleep');
        $batchSize = (int) config('argus.buffer.redis.batch_size', 500);

        $cycle = 0;
        while ($maxCycles === 0 || $cycle < $maxCycles) {
            $cycle++;

            $batch = $buffer->drain($batchSize);
            if ($batch === []) {
                if ($maxCycles !== 0) {
                    continue;
                }
                sleep($sleep);

                continue;
            }

            try {
                $store->record($batch);
                $buffer->ack($batch);
            } catch (Throwable $e) {
                // Backpressure: do NOT ack. The batch stays in the buffer's inflight
                // list and is retried. Never dropped; workers are never stalled.
                $this->error('argus:ship store write failed: '.$e->getMessage());
                if ($maxCycles === 0) {
                    sleep($sleep);
                }
            }
        }

        return self::SUCCESS;
    }
}
