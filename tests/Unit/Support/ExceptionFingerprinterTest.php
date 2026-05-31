<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\ExceptionFingerprinter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ExceptionFingerprinterTest extends TestCase
{
    private function throwFromHelper(string $message): \Throwable
    {
        try {
            // Same code path each call; only the message (variable detail) differs.
            throw new RuntimeException($message);
        } catch (\Throwable $e) {
            return $e;
        }
    }

    #[Test]
    public function the_same_root_cause_produces_a_stable_fingerprint_across_runs(): void
    {
        $fp = new ExceptionFingerprinter(5, '');

        $a = $fp->fingerprint($this->throwFromHelper('user 1 failed'));
        $b = $fp->fingerprint($this->throwFromHelper('user 99999 failed'));

        $this->assertSame($a, $b, 'Same code path + class must collapse despite different messages');
    }

    #[Test]
    public function a_different_exception_class_produces_a_different_fingerprint(): void
    {
        $fp = new ExceptionFingerprinter(5, '');

        $runtime = $fp->fingerprint(new RuntimeException('x'));
        $logic = $fp->fingerprint(new \LogicException('x'));

        $this->assertNotSame($runtime, $logic);
    }

    #[Test]
    public function it_returns_a_short_hex_string(): void
    {
        $fp = new ExceptionFingerprinter(5, '');

        $value = $fp->fingerprint(new RuntimeException('x'));

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $value);
    }
}
