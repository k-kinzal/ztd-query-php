<?php

declare(strict_types=1);

namespace Deriver\Deriver\Evaluator\Search;

/**
 * Cut leaves one dependency open or ends one group of alternatives.
 * Stop prevents further expansion across the entire query.
 * @visibility public
 * @example Ending one group
 *     \Deriver\Deriver\Evaluator\Search\Decision::Cut->value // => 'cut'
 */
enum Decision: string
{
    case Continue = 'continue';
    case Cut = 'cut';
    case Stop = 'stop';
}
