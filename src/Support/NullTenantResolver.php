<?php

declare(strict_types=1);

namespace Argus\Support;

use Argus\Support\Contracts\TenantResolver;

final class NullTenantResolver implements TenantResolver
{
    public function resolve(object $job): ?string
    {
        return null;
    }
}
