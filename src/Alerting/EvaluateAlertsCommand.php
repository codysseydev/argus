<?php

declare(strict_types=1);

namespace Argus\Alerting;

use Argus\ArgusServiceProvider;
use Illuminate\Console\Command;

/**
 * Runs every enabled saved-search alert once. Wired onto Laravel's scheduler by
 * {@see ArgusServiceProvider} at a configurable cadence, so the host app
 * does not have to add the entry. The command itself does no work beyond
 * delegating to {@see AlertEvaluator}: counting is cheap and sink delivery is
 * dispatched to the queue, so a single invocation returns quickly and never
 * blocks on a slow or down sink.
 */
final class EvaluateAlertsCommand extends Command
{
    protected $signature = 'argus:evaluate-alerts';

    protected $description = 'Evaluate Argus saved-search threshold alerts and dispatch any that breach.';

    public function handle(AlertEvaluator $evaluator): int
    {
        $evaluator->run();

        return self::SUCCESS;
    }
}
