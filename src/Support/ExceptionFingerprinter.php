<?php

declare(strict_types=1);

namespace Argus\Support;

use Throwable;

final class ExceptionFingerprinter
{
    public function __construct(
        private int $frames = 5,
        private string $basePath = '',
    ) {}

    public function fingerprint(Throwable $e): string
    {
        $parts = [$e::class];

        foreach (array_slice($e->getTrace(), 0, $this->frames) as $frame) {
            $file = (string) ($frame['file'] ?? '');
            if ($this->basePath !== '' && str_starts_with($file, $this->basePath)) {
                $file = substr($file, strlen($this->basePath));
            }
            $function = ($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '');
            $parts[] = $this->normalize($file.'::'.$function);
        }

        return substr(sha1(implode('|', $parts)), 0, 16);
    }

    private function normalize(string $value): string
    {
        // Strip variable detail: hex addresses and numeric IDs (and implicitly line numbers,
        // which are never part of this string). Message is intentionally never included.
        $value = preg_replace('/0x[0-9a-f]+/i', '', $value) ?? $value;

        return preg_replace('/\d+/', '', $value) ?? $value;
    }
}
