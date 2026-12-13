<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call;

/**
 * Whether an evaluator handles, declines, or cannot support a call.
 * @visibility public
 * @example Reading a contract option
 *     \Deriver\Deriver\Evaluator\Call\DecisionKind::Handled->value // => 'handled'
 */
enum DecisionKind: string
{
    case Handled = 'handled';
    case Declined = 'declined';
    case Unsupported = 'unsupported';
}
