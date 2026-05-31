<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\Contracts\ProvidesCorrelationIds;
use Argus\Support\CorrelationExtractor;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CorrelationExtractorTest extends TestCase
{
    #[Test]
    public function it_keeps_only_whitelisted_keys_from_the_correlation_method(): void
    {
        $extractor = new CorrelationExtractor(['request_id', 'trace_id']);

        $job = new class implements ProvidesCorrelationIds
        {
            public function correlationIds(): array
            {
                return [
                    'request_id' => 'r-1',
                    'trace_id' => 't-1',
                    'secret_token' => 'LEAK',   // not whitelisted
                    'card_number' => '4111111', // not whitelisted
                ];
            }
        };

        $result = $extractor->extract($job);

        $this->assertSame(['request_id' => 'r-1', 'trace_id' => 't-1'], $result);
        $this->assertArrayNotHasKey('secret_token', $result);
        $this->assertArrayNotHasKey('card_number', $result);
    }

    #[Test]
    public function it_reads_whitelisted_public_properties(): void
    {
        $extractor = new CorrelationExtractor(['tenant_id']);

        $job = new class
        {
            public string $tenant_id = 'tenant-7';

            public string $password = 'LEAK';
        };

        $this->assertSame(['tenant_id' => 'tenant-7'], $extractor->extract($job));
    }

    #[Test]
    public function an_empty_whitelist_captures_nothing(): void
    {
        $extractor = new CorrelationExtractor([]);

        $job = new class
        {
            public string $request_id = 'r-1';
        };

        $this->assertSame([], $extractor->extract($job));
    }
}
