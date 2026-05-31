<?php

declare(strict_types=1);

namespace Argus\Support\Contracts;

interface TenantResolver
{
    public function resolve(object $job): ?string;
}
