<?php

declare(strict_types=1);

namespace Argus\Ingestion;

use Argus\Contracts\TransitionBuffer;
use Argus\Support\JobTransition;
use Illuminate\Contracts\Redis\Connection;

final class RedisListBuffer implements TransitionBuffer
{
    public function __construct(
        private Connection $redis,
        private string $key,
    ) {}

    public function push(JobTransition $transition): void
    {
        $this->redis->command('LPUSH', [$this->key, $this->encode($transition)]);
    }

    public function drain(int $max): array
    {
        $out = [];

        for ($i = 0; $i < $max; $i++) {
            // Reliable-queue pattern: move from the main list to an inflight list
            // atomically. Items stay in inflight until ack(), so a crash mid-write
            // loses nothing. RPOPLPUSH preserves FIFO order relative to LPUSH.
            $raw = $this->redis->command('RPOPLPUSH', [$this->key, $this->inflightKey()]);
            if ($raw === null || $raw === false) {
                break;
            }
            $out[] = JobTransition::fromArray(json_decode((string) $raw, true));
        }

        return $out;
    }

    public function ack(array $transitions): void
    {
        foreach ($transitions as $transition) {
            $this->redis->command('LREM', [$this->inflightKey(), 1, $this->encode($transition)]);
        }
    }

    private function encode(JobTransition $transition): string
    {
        return json_encode($transition->toArray(), JSON_THROW_ON_ERROR);
    }

    private function inflightKey(): string
    {
        return $this->key.':inflight';
    }
}
