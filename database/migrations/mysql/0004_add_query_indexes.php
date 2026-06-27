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
        $db = DB::connection($this->getConnection());

        // The common search is tenant + status within a time window ordered by recency.
        $db->statement(
            'CREATE INDEX job_state_tenant_status_dispatched_idx
             ON job_state (tenant_id, status, dispatched_at DESC)'
        );

        // Time-window searches without a tenant still need to prune by dispatched_at.
        $db->statement(
            'CREATE INDEX job_state_dispatched_idx
             ON job_state (dispatched_at DESC)'
        );

        // Failure grouping scans only failed transitions in a window.
        // MySQL does not support partial indexes, so this covers all transitions
        // and lets the WHERE transition='failed' predicate apply during the scan.
        $db->statement(
            'CREATE INDEX job_transitions_failed_idx
             ON job_transitions (occurred_at, exception_fp, transition)'
        );
    }

    public function down(): void
    {
        $db = DB::connection($this->getConnection());

        $db->statement('DROP INDEX job_state_tenant_status_dispatched_idx ON job_state');
        $db->statement('DROP INDEX job_state_dispatched_idx ON job_state');
        $db->statement('DROP INDEX job_transitions_failed_idx ON job_transitions');
    }
};
