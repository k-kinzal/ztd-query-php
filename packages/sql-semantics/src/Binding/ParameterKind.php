<?php

declare(strict_types=1);

namespace SqlSemantics\Binding;

/**
 * Syntactic form of a bound query parameter marker.
 *
 * @visibility public
 * @example Checking parameter kind values
 *     \SqlSemantics\Binding\ParameterKind::Named->value // => 'named'
 */
enum ParameterKind: string
{
    case Positional = 'positional';
    case Numbered = 'numbered';
    case Named = 'named';
}
