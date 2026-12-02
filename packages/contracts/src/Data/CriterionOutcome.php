<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Data;

/**
 * Whether a single success criterion passed, failed, or could not be evaluated.
 */
enum CriterionOutcome: string
{
    case Passed = 'passed';
    case Failed = 'failed';
    case Error = 'error';
}
