<?php

declare(strict_types=1);

namespace Argus\Tests\Unit;

use Argus\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

final class SmokeTest extends TestCase
{
    #[Test]
    public function the_package_boots(): void
    {
        $this->assertSame('postgres', config('argus.store'));
    }
}
