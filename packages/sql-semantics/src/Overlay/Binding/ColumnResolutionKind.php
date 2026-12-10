<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Binding;

/**
 * Resolution status of a column reference.
 *
 * @visibility public
 * @example Checking column resolution values
 *     \SqlSemantics\Overlay\Binding\ColumnResolutionKind::Declared->value // => 'declared'
 */
enum ColumnResolutionKind: string
{
    case Declared = 'declared';
    case CommonTable = 'common_table';
    case Derived = 'derived';
    case OutputAlias = 'output_alias';
    case Implicit = 'implicit';
    case Undeclared = 'undeclared';
    case Ambiguous = 'ambiguous';
    case Missing = 'missing';
}
