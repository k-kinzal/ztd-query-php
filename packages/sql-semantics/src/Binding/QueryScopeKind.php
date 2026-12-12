<?php

declare(strict_types=1);

namespace SqlSemantics\Binding;

/**
 * Syntactic kind of a lexical query scope inside an analyzed SQL statement.
 *
 * @visibility public
 * @example Reading the scope kind value
 *     \SqlSemantics\Binding\QueryScopeKind::DerivedTable->value // => 'derived_table'
 */
enum QueryScopeKind: string
{
    case Root = 'root';
    case CommonTable = 'common_table';
    case DerivedTable = 'derived_table';
    case Subquery = 'subquery';
    case SetOperationBranch = 'set_operation_branch';
    case ViewBody = 'view_body';
}
