<?php

declare(strict_types=1);

namespace Argus\Storage\Mysql;

use Argus\Contracts\SavedSearchStore;
use Argus\Query\FilterCodec;
use Argus\Query\JobFilter;
use Argus\SavedSearches\SavedSearch;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Str;

/**
 * MySQL-backed {@see SavedSearchStore}. Mirrors PostgresSavedSearchStore exactly;
 * only the timestamp format differs (no timezone offset — MySQL DATETIME has no tz).
 */
final class MysqlSavedSearchStore implements SavedSearchStore
{
    public function __construct(
        private ConnectionInterface $db,
        private FilterCodec $codec,
    ) {}

    public function create(string $name, JobFilter $filter): SavedSearch
    {
        $id = Str::uuid()->toString();
        $now = CarbonImmutable::now()->format('Y-m-d H:i:s');

        $this->db->table('saved_searches')->insert([
            'id' => $id,
            'name' => $name,
            'filter' => json_encode($this->codec->encode($filter)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->toDto($this->row($id));
    }

    /** @return list<SavedSearch> */
    public function all(): array
    {
        $rows = $this->db->table('saved_searches')
            ->orderByDesc('created_at')
            ->get();

        return array_map($this->toDto(...), $rows->all());
    }

    public function find(string $id): ?SavedSearch
    {
        $row = $this->db->table('saved_searches')->where('id', $id)->first();

        return $row !== null ? $this->toDto($row) : null;
    }

    public function update(string $id, string $name, JobFilter $filter): SavedSearch
    {
        $this->db->table('saved_searches')->where('id', $id)->update([
            'name' => $name,
            'filter' => json_encode($this->codec->encode($filter)),
            'updated_at' => CarbonImmutable::now()->format('Y-m-d H:i:s'),
        ]);

        return $this->toDto($this->row($id));
    }

    public function delete(string $id): void
    {
        $this->db->table('saved_searches')->where('id', $id)->delete();
    }

    private function row(string $id): object
    {
        return $this->db->table('saved_searches')->where('id', $id)->first();
    }

    private function toDto(object $row): SavedSearch
    {
        return new SavedSearch(
            id: (string) $row->id,
            name: (string) $row->name,
            filter: $this->codec->decode(json_decode((string) $row->filter, true)),
            createdAt: CarbonImmutable::parse($row->created_at),
            updatedAt: CarbonImmutable::parse($row->updated_at),
        );
    }
}
