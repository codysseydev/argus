<?php

declare(strict_types=1);

namespace Argus\Storage\Postgres;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

final class ManagePartitionsCommand extends Command
{
    protected $signature = 'argus:partitions';

    protected $description = 'Pre-create upcoming daily partitions and drop partitions older than retention.';

    public function handle(DatabaseManager $db): int
    {
        $connection = config('argus.stores.postgres.connection', 'pgsql');
        $ahead = (int) config('argus.stores.postgres.precreate_partitions_ahead', 2);
        $retentionDays = (int) config('argus.retention_days', 30);

        $manager = new PartitionManager($db->connection($connection));
        $now = CarbonImmutable::now();

        $manager->precreate($now->startOfDay(), $ahead);
        $dropped = $manager->dropAged($now, $retentionDays);

        $this->info(sprintf('argus: ensured partitions through +%d days; dropped %d aged partitions.', $ahead, count($dropped)));

        return self::SUCCESS;
    }
}
