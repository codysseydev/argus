<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('argus.stores.mysql.connection');
    }

    public function up(): void
    {
        // MySQL RANGE COLUMNS partitioning on occurred_at for time-bounded retention.
        // The partition key must be included in every unique constraint, so the PK
        // is (job_uuid, sequence, occurred_at) — identical semantics to the Postgres table.
        //
        // Two sentinel partitions:
        //   p_init: absorbs any pre-epoch rows (before year 2000)
        //   p_future: MAXVALUE catch-all — new daily partitions are carved out of it via
        //             REORGANIZE PARTITION, which allows creation in any calendar order.
        DB::connection($this->getConnection())->statement(<<<'SQL'
            CREATE TABLE job_transitions (
                job_uuid CHAR(36) NOT NULL,
                sequence BIGINT NOT NULL,
                transition VARCHAR(20) NOT NULL,
                attempt INT NOT NULL,
                occurred_at DATETIME(0) NOT NULL,
                duration_ms INT NULL,
                exception_fp VARCHAR(32) NULL,
                exception_msg TEXT NULL,
                PRIMARY KEY (job_uuid, sequence, occurred_at)
            )
            PARTITION BY RANGE COLUMNS(occurred_at) (
                PARTITION p_init VALUES LESS THAN ('2000-01-01 00:00:00'),
                PARTITION p_future VALUES LESS THAN MAXVALUE
            )
        SQL);
    }

    public function down(): void
    {
        DB::connection($this->getConnection())->statement('DROP TABLE IF EXISTS job_transitions');
    }
};
