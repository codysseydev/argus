<?php

declare(strict_types=1);

namespace Argus\Query;

use Argus\Support\TransitionType;
use Carbon\CarbonImmutable;

/**
 * Backend-agnostic serialization for {@see JobFilter}.
 *
 * Saved searches persist a filter so it can be re-run later and produce the same
 * results. To survive a round trip through any store (a Postgres jsonb column, a
 * cache entry, a queue payload) the filter must reduce to plain JSON-safe scalars:
 * the {@see TransitionType} enum collapses to its backing ->value and the
 * CarbonImmutable boundaries collapse to ISO-8601 strings. Decoding reverses this
 * exactly, rebuilding the enum via TransitionType::from() and the timestamps via
 * CarbonImmutable::parse(), so decode(encode($filter)) reconstructs a filter equal
 * field-for-field to the original. That equality is the guarantee that makes a
 * persisted saved search re-run identically to the day it was created.
 *
 * Null is meaningful (an absent constraint) and is preserved as null through both
 * directions rather than being coerced to a default. The only fields with defaults
 * are limit (100) and offset (0), applied when absent from the encoded array so an
 * older or partial payload still decodes to a usable filter.
 */
final readonly class FilterCodec
{
    /**
     * Reduce a filter to a JSON-encodable associative array (scalars and null only).
     *
     * @return array<string, scalar|null>
     */
    public function encode(JobFilter $filter): array
    {
        return [
            'jobClass' => $filter->jobClass,
            'queue' => $filter->queue,
            'tenantId' => $filter->tenantId,
            'status' => $filter->status?->value,
            'attemptMin' => $filter->attemptMin,
            'attemptMax' => $filter->attemptMax,
            'since' => $filter->since?->toIso8601String(),
            'until' => $filter->until?->toIso8601String(),
            'correlationKey' => $filter->correlationKey,
            'correlationValue' => $filter->correlationValue,
            'limit' => $filter->limit,
            'offset' => $filter->offset,
        ];
    }

    /**
     * Reconstruct a filter from its encoded form, preserving nulls and applying
     * limit/offset defaults when those keys are absent.
     *
     * @param  array<string, mixed>  $data
     */
    public function decode(array $data): JobFilter
    {
        return new JobFilter(
            jobClass: $data['jobClass'] ?? null,
            queue: $data['queue'] ?? null,
            tenantId: $data['tenantId'] ?? null,
            status: isset($data['status']) ? TransitionType::from($data['status']) : null,
            attemptMin: $data['attemptMin'] ?? null,
            attemptMax: $data['attemptMax'] ?? null,
            since: isset($data['since']) ? CarbonImmutable::parse($data['since']) : null,
            until: isset($data['until']) ? CarbonImmutable::parse($data['until']) : null,
            correlationKey: $data['correlationKey'] ?? null,
            correlationValue: $data['correlationValue'] ?? null,
            limit: $data['limit'] ?? 100,
            offset: $data['offset'] ?? 0,
        );
    }
}
