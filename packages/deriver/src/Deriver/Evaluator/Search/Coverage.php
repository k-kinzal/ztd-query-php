<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Search;

/**
 * Specifies when equal values can stand in for other derivations.
 * @visibility public
 * @example Asking for distinct origins
 *     \Deriver\Deriver\Evaluator\Search\Coverage::Origins->value // => 'origins'
 */
enum Coverage: string
{
    case Witnesses = 'witnesses';
    case Origins = 'origins';
}
