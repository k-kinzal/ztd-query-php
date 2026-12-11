<?php

declare(strict_types=1);

namespace SqlSemantics\Clause;

/**
 * Action taken by a WHEN branch in a MERGE statement.
 *
 * @visibility public
 * @example Reading a merge action kind value
 *     \SqlSemantics\Clause\MergeActionKind::Update->value // => 'update'
 */
enum MergeActionKind: string
{
    case Insert = 'insert';
    case Update = 'update';
    case Delete = 'delete';
    case DoNothing = 'do_nothing';
}
