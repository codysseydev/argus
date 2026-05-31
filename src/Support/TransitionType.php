<?php

declare(strict_types=1);

namespace Argus\Support;

enum TransitionType: string
{
    case QUEUED = 'queued';
    case PROCESSING = 'processing';
    case PROCESSED = 'processed';
    case FAILED = 'failed';
    case RELEASED = 'released';
}
