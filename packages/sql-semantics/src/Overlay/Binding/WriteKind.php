<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

/**
 * The kind of DML mutation targeting a table.
 *
 * @visibility public
 * @example Checking write kind values
 *     \SqlSemantics\Overlay\Binding\WriteKind::Insert->value // => 'insert'
 */
enum WriteKind: string
{
    case Insert = 'insert';
    case Update = 'update';
    case Delete = 'delete';
    case Replace = 'replace';
    case Merge = 'merge';
}
