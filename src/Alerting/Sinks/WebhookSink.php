<?php

declare(strict_types=1);

namespace Argus\Alerting\Sinks;

use Argus\Alerting\AlertNotification;
use Argus\Contracts\AlertSink;
use Illuminate\Http\Client\Factory;

/**
 * Posts a fired alert as a generic, machine-readable JSON envelope to any HTTP
 * endpoint. This is the escape hatch for destinations Argus does not ship a bespoke
 * sink for: a customer points it at their own ingest, an automation runner, or a
 * proxy that fans out to PagerDuty/Opsgenie.
 *
 * The envelope shape ({@code event}, {@code rule}, {@code saved_search}, and the
 * breach figures) is intentionally stable and snake_cased so downstream consumers can
 * parse it without knowing Argus internals. Caller-supplied headers (auth tokens,
 * signing secrets) are forwarded verbatim. We call ->throw() so a non-2xx response
 * surfaces as an exception for the queued delivery job to retry.
 */
final readonly class WebhookSink implements AlertSink
{
    /** @param array<string, string> $headers */
    public function __construct(
        private Factory $http,
        private string $url,
        private array $headers = [],
    ) {}

    public function name(): string
    {
        return 'webhook';
    }

    public function send(AlertNotification $notification): void
    {
        $this->http->withHeaders($this->headers)->post($this->url, [
            'event' => 'argus.alert.triggered',
            'rule' => [
                'id' => $notification->ruleId,
                'name' => $notification->ruleName,
            ],
            'saved_search' => [
                'id' => $notification->savedSearchId,
                'name' => $notification->savedSearchName,
            ],
            'threshold' => $notification->threshold,
            'count' => $notification->count,
            'window_seconds' => $notification->windowSeconds,
            'observed_at' => $notification->observedAt->toIso8601String(),
        ])->throw();
    }
}
