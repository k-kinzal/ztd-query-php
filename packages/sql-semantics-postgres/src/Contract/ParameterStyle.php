<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Contract;

/**
 * Selects which parameter placeholder syntax is recognized during analysis.
 *
 * @visibility public
 * @example Reading a parameter style value
 *     \SqlSemantics\Platform\PostgreSql\Contract\ParameterStyle::Native->value // => 'native'
 */
enum ParameterStyle: string
{
    case Native = 'native';
    case Named = 'named';
}
