<?php

declare(strict_types=1);

namespace Argus\Query;

use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Fluent, immutable builder for {@see JobFilter}. Chosen over a string DSL: the
 * audience is internal engineers who already write PHP, so a builder gives
 * type-safety and IDE discovery with no parser to maintain or secure. Every step
 * returns a NEW builder, so a partially-built builder can be branched safely.
 */
final readonly class FilterBuilder
{
    private function __construct(private JobFilter $filter) {}

    public static function make(): self
    {
        return new self(new JobFilter);
    }

    public function jobClass(string $jobClass): self
    {
        return $this->with(jobClass: $jobClass);
    }

    public function queue(string $queue): self
    {
        return $this->with(queue: $queue);
    }

    public function tenant(string $tenantId): self
    {
        return $this->with(tenantId: $tenantId);
    }

    public function status(TransitionType $status): self
    {
        return $this->with(status: $status);
    }

    public function attemptBetween(int $min, int $max): self
    {
        if ($min > $max) {
            throw new InvalidArgumentException("attempt min ({$min}) cannot exceed max ({$max}).");
        }

        return $this->with(attemptMin: $min, attemptMax: $max);
    }

    public function attemptMin(int $min): self
    {
        return $this->with(attemptMin: $min);
    }

    public function attemptMax(int $max): self
    {
        return $this->with(attemptMax: $max);
    }

    public function between(CarbonImmutable $since, CarbonImmutable $until): self
    {
        if ($since->greaterThan($until)) {
            throw new InvalidArgumentException('time window start must not be after its end.');
        }

        return $this->with(since: $since, until: $until);
    }

    public function since(CarbonImmutable $since): self
    {
        return $this->with(since: $since);
    }

    public function until(CarbonImmutable $until): self
    {
        return $this->with(until: $until);
    }

    public function correlation(string $key, string $value): self
    {
        if ($key === '' || $value === '') {
            throw new InvalidArgumentException('correlation requires a non-empty key and value.');
        }

        return $this->with(correlationKey: $key, correlationValue: $value);
    }

    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new InvalidArgumentException("limit must be >= 0, got {$limit}.");
        }

        return $this->with(limit: $limit);
    }

    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new InvalidArgumentException("offset must be >= 0, got {$offset}.");
        }

        return $this->with(offset: $offset);
    }

    public function build(): JobFilter
    {
        return $this->filter;
    }

    private function with(
        ?string $jobClass = null,
        ?string $queue = null,
        ?string $tenantId = null,
        ?TransitionType $status = null,
        ?int $attemptMin = null,
        ?int $attemptMax = null,
        ?CarbonImmutable $since = null,
        ?CarbonImmutable $until = null,
        ?string $correlationKey = null,
        ?string $correlationValue = null,
        ?int $limit = null,
        ?int $offset = null,
    ): self {
        $current = $this->filter;

        return new self(new JobFilter(
            jobClass: $jobClass ?? $current->jobClass,
            queue: $queue ?? $current->queue,
            tenantId: $tenantId ?? $current->tenantId,
            status: $status ?? $current->status,
            attemptMin: $attemptMin ?? $current->attemptMin,
            attemptMax: $attemptMax ?? $current->attemptMax,
            since: $since ?? $current->since,
            until: $until ?? $current->until,
            correlationKey: $correlationKey ?? $current->correlationKey,
            correlationValue: $correlationValue ?? $current->correlationValue,
            limit: $limit ?? $current->limit,
            offset: $offset ?? $current->offset,
        ));
    }
}
