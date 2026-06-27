<?php

declare(strict_types=1);

namespace Argus\Storage\Mysql;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

final class ManageMysqlPartitionsCommand extends Command
{
    protected $signature = 'argus:mysql-partitions';

    protected $description = 'Pre-create upcoming daily MySQL partitions and drop partitions older than retention.';

    public function handle(DatabaseManager $db): int
    {
        $connection = config('argus.stores.mysql.connection', 'mysql');
        $ahead = (int) config('argus.stores.mysql.precreate_partitions_ahead', 2);
        $retentionDays = (int) config('argus.retention_days', 30);

        $manager = new MysqlPartitionManager($db->connection($connection));
        $now = CarbonImmutable::now();

        $manager->precreate($now->startOfDay(), $ahead);
        $dropped = $manager->dropAged($now, $retentionDays);

        $this->info(sprintf('argus: ensured MySQL partitions through +%d days; dropped %d aged partitions.', $ahead, count($dropped)));

        return self::SUCCESS;
    }
}
