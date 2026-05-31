<?php

declare(strict_types=1);

namespace Argus\Support;

use Argus\Support\Contracts\ProvidesCorrelationIds;
use ReflectionObject;

final class CorrelationExtractor
{
    /**
     * @param  list<string>  $whitelist
     */
    public function __construct(private array $whitelist) {}

    /**
     * Returns whitelisted correlation IDs only. Output keys are always a
     * subset of the configured whitelist; nothing else can ever be captured.
     *
     * @return array<string, string>
     */
    public function extract(object $job): array
    {
        if ($this->whitelist === []) {
            return [];
        }

        $candidates = [];

        if ($job instanceof ProvidesCorrelationIds) {
            $candidates = $job->correlationIds();
        }

        $reflection = new ReflectionObject($job);
        foreach ($this->whitelist as $key) {
            if (array_key_exists($key, $candidates)) {
                continue;
            }
            if ($reflection->hasProperty($key)) {
                $property = $reflection->getProperty($key);
                if ($property->isPublic() && $property->isInitialized($job)) {
                    $candidates[$key] = $property->getValue($job);
                }
            }
        }

        $out = [];
        foreach ($this->whitelist as $key) {
            if (array_key_exists($key, $candidates) && is_scalar($candidates[$key])) {
                $out[$key] = (string) $candidates[$key];
            }
        }

        return $out;
    }
}
