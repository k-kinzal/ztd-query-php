<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

/**
 * Source form supplying rows to an INSERT or REPLACE statement.
 *
 * @visibility public
 * @example Reading an insert source kind value
 *     \SqlSemantics\Clause\InsertSourceKind::Values->value // => 'values'
 */
enum InsertSourceKind: string
{
    case Values = 'values';
    case Query = 'query';
    case DefaultValues = 'default_values';
    case Assignments = 'assignments';
}
