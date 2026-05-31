<?php

declare(strict_types=1);

namespace Argus\Alerting\Sinks;

use Argus\Alerting\AlertNotification;
use Argus\Contracts\AlertSink;
use Illuminate\Http\Client\Factory;

/**
 * Posts a fired alert to a Slack Incoming Webhook.
 *
 * The message carries both a top-level "text" summary (so the alert is readable in
 * notifications and on clients that ignore Block Kit) and a richer "blocks" section
 * with mrkdwn fields for the rule, saved search, the count versus its threshold, the
 * window, and when it was observed. We call ->throw() on the response so any non-2xx
 * from Slack bubbles up as an exception, letting the queued delivery job retry rather
 * than silently dropping the alert. No live-call behaviour beyond the single POST
 * lives here, which keeps the sink trivially fakeable in tests.
 */
final readonly class SlackSink implements AlertSink
{
    public function __construct(
        private Factory $http,
        private string $webhookUrl,
    ) {}

    public function name(): string
    {
        return 'slack';
    }

    public function send(AlertNotification $notification): void
    {
        $summary = sprintf(
            'Argus alert: %s — %d matches over %ds (threshold %d) in saved search "%s".',
            $notification->ruleName,
            $notification->count,
            $notification->windowSeconds,
            $notification->threshold,
            $notification->savedSearchName,
        );

        $this->http->post($this->webhookUrl, [
            'text' => $summary,
            'blocks' => [
                [
                    'type' => 'section',
                    'fields' => [
                        ['type' => 'mrkdwn', 'text' => "*Rule:*\n{$notification->ruleName}"],
                        ['type' => 'mrkdwn', 'text' => "*Saved search:*\n{$notification->savedSearchName}"],
                        ['type' => 'mrkdwn', 'text' => "*Count vs threshold:*\n{$notification->count} / {$notification->threshold}"],
                        ['type' => 'mrkdwn', 'text' => "*Window:*\n{$notification->windowSeconds}s"],
                        ['type' => 'mrkdwn', 'text' => "*Observed at:*\n{$notification->observedAt->toIso8601String()}"],
                    ],
                ],
            ],
        ])->throw();
    }
}
