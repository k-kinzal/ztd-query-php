<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Call\State;

/**
 * Whether unavailable code may change a reachable evaluator state slot.
 * @visibility public
 * @example Reading a contract option
 *     \Deriver\Deriver\Evaluator\Call\State\InvalidationPolicy::Havoc->value // => 'havoc'
 */
enum InvalidationPolicy: string
{
    case Havoc = 'havoc';
    case Preserve = 'preserve';
}
