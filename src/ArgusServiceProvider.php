<?php

declare(strict_types=1);

namespace Argus;

use Illuminate\Support\ServiceProvider;

final class ArgusServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/argus.php', 'argus');
    }

    public function boot(): void
    {
        //
    }
}
