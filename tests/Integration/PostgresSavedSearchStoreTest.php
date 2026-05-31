<?php

declare(strict_types=1);

namespace Argus\Tests\Integration;

use Argus\Query\FilterBuilder;
use Argus\Query\FilterCodec;
use Argus\Storage\Postgres\PostgresSavedSearchStore;
use Argus\Support\TransitionType;
use Argus\Tests\IntegrationTestCase;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;

final class PostgresSavedSearchStoreTest extends IntegrationTestCase
{
    private function store(): PostgresSavedSearchStore
    {
        return new PostgresSavedSearchStore($this->db(), new FilterCodec);
    }

    #[Test]
    public function create_persists_a_named_filter_and_returns_it_with_an_id(): void
    {
        $filter = FilterBuilder::make()
            ->tenant('tenant-1')
            ->status(TransitionType::FAILED)
            ->between(CarbonImmutable::parse('2026-05-10T00:00:00+00:00'), CarbonImmutable::parse('2026-05-21T00:00:00+00:00'))
            ->build();

        $saved = $this->store()->create('failed tenant-1', $filter);

        $this->assertNotSame('', $saved->id);
        $this->assertSame('failed tenant-1', $saved->name);
        $this->assertSame('tenant-1', $saved->filter->tenantId);
        $this->assertSame(TransitionType::FAILED, $saved->filter->status);
    }

    #[Test]
    public function find_returns_the_saved_search_by_id(): void
    {
        $created = $this->store()->create('boom', FilterBuilder::make()->queue('emails')->build());

        $found = $this->store()->find($created->id);

        $this->assertNotNull($found);
        $this->assertSame($created->id, $found->id);
        $this->assertSame('emails', $found->filter->queue);
    }

    #[Test]
    public function find_returns_null_when_the_id_is_unknown(): void
    {
        $this->assertNull($this->store()->find('00000000-0000-4000-8000-0000000000ff'));
    }

    #[Test]
    public function all_lists_every_saved_search(): void
    {
        $store = $this->store();
        $store->create('one', FilterBuilder::make()->queue('emails')->build());
        $store->create('two', FilterBuilder::make()->queue('default')->build());

        $names = array_map(static fn ($s) => $s->name, $store->all());
        sort($names);

        $this->assertSame(['one', 'two'], $names);
    }

    #[Test]
    public function update_changes_the_name_and_filter(): void
    {
        $store = $this->store();
        $created = $store->create('old', FilterBuilder::make()->queue('emails')->build());

        $updated = $store->update(
            $created->id,
            'new',
            FilterBuilder::make()->tenant('tenant-9')->status(TransitionType::PROCESSED)->build(),
        );

        $this->assertSame($created->id, $updated->id);
        $this->assertSame('new', $updated->name);
        $this->assertNull($updated->filter->queue);
        $this->assertSame('tenant-9', $updated->filter->tenantId);
        $this->assertSame(TransitionType::PROCESSED, $updated->filter->status);
    }

    #[Test]
    public function delete_removes_the_saved_search(): void
    {
        $store = $this->store();
        $created = $store->create('gone', FilterBuilder::make()->queue('emails')->build());

        $store->delete($created->id);

        $this->assertNull($store->find($created->id));
    }

    #[Test]
    public function a_stored_filter_decodes_field_for_field_equal_to_the_original(): void
    {
        $since = CarbonImmutable::parse('2026-05-10T08:30:00+00:00');
        $until = CarbonImmutable::parse('2026-05-21T18:45:00+00:00');

        $original = FilterBuilder::make()
            ->jobClass('App\\Jobs\\X')
            ->queue('emails')
            ->tenant('tenant-1')
            ->status(TransitionType::FAILED)
            ->attemptBetween(1, 5)
            ->between($since, $until)
            ->correlation('request_id', 'r-A')
            ->limit(50)
            ->offset(10)
            ->build();

        $decoded = $this->store()->create('round-trip', $original)->filter;

        $this->assertSame($original->jobClass, $decoded->jobClass);
        $this->assertSame($original->queue, $decoded->queue);
        $this->assertSame($original->tenantId, $decoded->tenantId);
        $this->assertSame($original->status, $decoded->status);
        $this->assertSame($original->attemptMin, $decoded->attemptMin);
        $this->assertSame($original->attemptMax, $decoded->attemptMax);
        $this->assertTrue($decoded->since->equalTo($original->since));
        $this->assertTrue($decoded->until->equalTo($original->until));
        $this->assertSame($original->correlationKey, $decoded->correlationKey);
        $this->assertSame($original->correlationValue, $decoded->correlationValue);
        $this->assertSame($original->limit, $decoded->limit);
        $this->assertSame($original->offset, $decoded->offset);
    }
}
