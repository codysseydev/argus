<?php

declare(strict_types=1);

namespace Argus\Support;

/**
 * Redacts identifier-shaped substrings from free-text exception messages before
 * they are stored. Exception messages are the one free-text field Argus persists,
 * so they are the only path through which raw payload data (emails, tokens, ids)
 * could leak. Scrubbing happens at ingestion: the stored value is already clean,
 * so nothing sensitive is ever written or returned.
 *
 * This is best-effort defense-in-depth on top of the hard guarantees (no payloads
 * stored; correlation captured by whitelist only). Heuristics favour keeping short
 * structural codes (e.g. SQLSTATE) while removing high-entropy identifiers.
 */
final class MessageScrubber
{
    public function __construct(
        // Digit runs of at least this length are treated as identifiers. Six keeps
        // short structural codes (HTTP/SQLSTATE) while removing db ids, timestamps, etc.
        private int $minDigitRun = 6,
    ) {}

    public function scrub(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        // Order matters: emails and UUIDs contain hex/digit runs, so collapse the
        // higher-level shapes first, then the generic hex and digit fallbacks.
        $patterns = [
            '/[\w.+-]+@[\w-]+\.[\w.-]+/' => '[email]',
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i' => '[uuid]',
            '/\b[0-9a-f]{16,}\b/i' => '[hex]',
            '/\d{'.$this->minDigitRun.',}/' => '[id]',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $message = preg_replace($pattern, $replacement, $message) ?? $message;
        }

        return $message;
    }
}
