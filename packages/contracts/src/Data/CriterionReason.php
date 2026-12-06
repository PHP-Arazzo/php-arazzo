<?php

declare(strict_types=1);

namespace Alama\Arazzo\Contracts\Data;

/**
 * Why a single success criterion reached its {@see CriterionOutcome}.
 *
 * `Evaluated` covers both a clean pass and a clean fail. Every other case means
 * the criterion could not be evaluated, so the outcome is `Error`.
 */
enum CriterionReason: string
{
    case Evaluated = 'evaluated';
    case SyntaxError = 'syntax_error';
    case ContextUnresolved = 'context_unresolved';
    case SelectorError = 'selector_error';
    case PluginError = 'plugin_error';
}
