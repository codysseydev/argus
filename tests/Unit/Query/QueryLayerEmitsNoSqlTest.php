<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Query;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The seam that keeps the backend swappable: the Query layer compiles to a
 * backend-agnostic JobFilter and must never speak SQL itself. All SQL lives in
 * the store implementation (Argus\Storage\*). If this test fails, query-building
 * logic has leaked a backend dependency and OpenSearch is no longer a drop-in.
 */
final class QueryLayerEmitsNoSqlTest extends TestCase
{
    /** @return list<string> absolute paths of every PHP file in src/Query */
    private function queryLayerFiles(): array
    {
        $dir = dirname(__DIR__, 3).'/src/Query';
        $files = glob($dir.'/*.php');

        $this->assertNotEmpty($files, 'expected source files under src/Query');

        return $files;
    }

    #[Test]
    public function no_query_layer_file_contains_sql(): void
    {
        // Uppercase SQL statement/clause keywords (the codebase writes SQL uppercase),
        // matched on word boundaries so PHP identifiers like $limit/$offset don't trip.
        $sql = '/\b(SELECT|INSERT|UPDATE|DELETE|FROM|WHERE|JOIN|GROUP\s+BY|ORDER\s+BY|LIMIT|OFFSET|ON\s+CONFLICT)\b/';

        foreach ($this->queryLayerFiles() as $file) {
            $contents = (string) file_get_contents($file);
            $this->assertSame(
                0,
                preg_match($sql, $contents),
                basename($file).' contains SQL; all SQL must live in the store implementation.',
            );
        }
    }

    #[Test]
    public function no_query_layer_file_depends_on_the_database(): void
    {
        foreach ($this->queryLayerFiles() as $file) {
            $contents = (string) file_get_contents($file);

            $this->assertStringNotContainsString(
                'Illuminate\\Database',
                $contents,
                basename($file).' depends on Illuminate\\Database; the query layer must stay backend-agnostic.',
            );
            $this->assertStringNotContainsString(
                'ConnectionInterface',
                $contents,
                basename($file).' references a DB connection; the query layer must stay backend-agnostic.',
            );
        }
    }
}
