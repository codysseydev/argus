<?php

declare(strict_types=1);

namespace Argus\Alerting;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Delivers one fired {@see AlertNotification} to one named sink, on the queue.
 *
 * Delivery is deliberately asynchronous and retried. The evaluator only ever
 * dispatches this job; it never calls a sink itself. That keeps a down or slow
 * sink (a Slack outage, a webhook timing out) from blocking the evaluation
 * pass and from stalling the other rules behind it. Because {@see AlertSink::send()}
 * throws on a delivery failure, a failed attempt surfaces as a job exception and
 * Laravel retries it on the {@see backoff()} schedule, so a transient outage
 * does not lose the alert.
 *
 * This job is registered in argus.capture.except so Argus does not observe its
 * own alert deliveries: capturing them would feed the very transitions an alert
 * rule might be counting, creating a feedback loop.
 *
 * Unlike the rest of this slice it is a plain `final class`, not `final readonly`:
 * the queue traits ({@see InteractsWithQueue}) mutate the job instance (job id,
 * attempt bookkeeping), so a readonly class would fatal at dispatch time.
 */
final class DeliverAlertJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    public function __construct(
        public AlertNotification $notification,
        public string $sinkName,
    ) {}

    /**
     * Escalating backoff between retries, in seconds. A sink outage usually
     * outlasts a few seconds, so we wait progressively longer rather than
     * hammering a dead endpoint.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 30, 60, 120];
    }

    public function handle(AlertSinkRegistry $registry): void
    {
        $registry->get($this->sinkName)->send($this->notification);
    }
}
