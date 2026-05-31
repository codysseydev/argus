<?php

declare(strict_types=1);

namespace Argus\Alerting;

/**
 * The two stable states of an alert rule. The state is what lets the evaluator
 * fire only on the OK->BREACHING edge instead of on every breaching evaluation:
 * we remember whether we were already breaching last time.
 */
enum AlertState: string
{
    case OK = 'ok';
    case BREACHING = 'breaching';
}
