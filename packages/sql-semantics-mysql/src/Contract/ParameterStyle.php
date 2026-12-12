<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Contract;

/**
 * Selects which parameter marker syntax the MySQL lexer reads.
 *
 * @visibility public
 * @example Inspecting the native parameter style
 *     \SqlSemantics\Platform\MySql\Contract\ParameterStyle::Native->value // => 'native'
 */
enum ParameterStyle: string
{
    case Native = 'native';
    case Named = 'named';
}
