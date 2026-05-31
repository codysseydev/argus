<?php

declare(strict_types=1);

namespace Argus\Tests\Unit\Support;

use Argus\Support\MessageScrubber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MessageScrubberTest extends TestCase
{
    private function scrubber(): MessageScrubber
    {
        return new MessageScrubber;
    }

    #[Test]
    public function it_redacts_email_addresses(): void
    {
        $this->assertSame(
            'Mail to [email] bounced',
            $this->scrubber()->scrub('Mail to jane.doe+x@example.com bounced'),
        );
    }

    #[Test]
    public function it_redacts_uuids(): void
    {
        $this->assertSame(
            'Job [uuid] missing',
            $this->scrubber()->scrub('Job 11112222-3333-4444-8555-666677778888 missing'),
        );
    }

    #[Test]
    public function it_redacts_long_hex_tokens(): void
    {
        $this->assertSame(
            'Token [hex] rejected',
            $this->scrubber()->scrub('Token deadbeefcafebabe0123456789abcdef rejected'),
        );
    }

    #[Test]
    public function it_redacts_long_digit_runs_as_ids(): void
    {
        $this->assertSame(
            'User [id] not found',
            $this->scrubber()->scrub('User 1234567 not found'),
        );
    }

    #[Test]
    public function it_keeps_small_numbers_that_are_not_identifiers(): void
    {
        $this->assertSame(
            'Failed after 3 attempts',
            $this->scrubber()->scrub('Failed after 3 attempts'),
        );
    }

    #[Test]
    public function it_preserves_structural_message_text(): void
    {
        $this->assertSame(
            'SQLSTATE[23505]: duplicate key value violates unique constraint',
            $this->scrubber()->scrub('SQLSTATE[23505]: duplicate key value violates unique constraint'),
        );
    }

    #[Test]
    public function null_in_null_out(): void
    {
        $this->assertNull($this->scrubber()->scrub(null));
    }
}
