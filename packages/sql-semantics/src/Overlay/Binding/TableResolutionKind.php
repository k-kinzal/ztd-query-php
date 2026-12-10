<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

/**
 * Resolution status of a table reference.
 *
 * @visibility public
 * @example Checking table resolution values
 *     \SqlSemantics\Overlay\Binding\TableResolutionKind::Declared->value // => 'declared'
 */
enum TableResolutionKind: string
{
    case Declared = 'declared';
    case CommonTable = 'common_table';
    case Derived = 'derived';
    case Undeclared = 'undeclared';
    case Ambiguous = 'ambiguous';
    case Missing = 'missing';
}
