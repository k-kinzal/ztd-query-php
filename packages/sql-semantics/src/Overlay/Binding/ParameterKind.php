<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

/**
 * Syntactic form of a bound query parameter marker.
 *
 * @visibility public
 * @example Checking parameter kind values
 *     \SqlSemantics\Overlay\Binding\ParameterKind::Named->value // => 'named'
 */
enum ParameterKind: string
{
    case Positional = 'positional';
    case Numbered = 'numbered';
    case Named = 'named';
}
