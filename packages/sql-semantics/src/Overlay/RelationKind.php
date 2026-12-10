<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay;

/**
 * The kind of relation a declaration or binding represents.
 *
 * @visibility public
 * @example Checking a relation kind value
 *     \SqlSemantics\Overlay\RelationKind::BaseTable->value // => 'base_table'
 */
enum RelationKind: string
{
    case BaseTable = 'base_table';
    case View = 'view';
    case MaterializedView = 'materialized_view';
    case TemporaryTable = 'temporary_table';
    case VirtualTable = 'virtual_table';
    case CommonTable = 'common_table';
    case DerivedTable = 'derived_table';
}
