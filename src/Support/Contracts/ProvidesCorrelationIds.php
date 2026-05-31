<?php

declare(strict_types=1);

namespace Argus\Support\Contracts;

interface ProvidesCorrelationIds
{
    /**
     * @return array<string, scalar>
     */
    public function correlationIds(): array;
}
