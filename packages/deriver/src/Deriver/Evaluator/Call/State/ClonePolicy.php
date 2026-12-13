<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call\State;

/**
 * Whether cloning preserves or reinitializes an evaluator state slot.
 * @visibility public
 * @example Reading a contract option
 *     \Deriver\Deriver\Evaluator\Call\State\ClonePolicy::Copy->value // => 'copy'
 */
enum ClonePolicy: string
{
    case Copy = 'copy';
    case Reset = 'reset';
}
