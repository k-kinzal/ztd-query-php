<?php

declare(strict_types=1);

namespace SqlSemantics\Contract;

/**
 * The closed set of semantic roles every grammar production belongs to.
 *
 * No production is ever classified as opaque: every production of every
 * supported grammar release is explicitly assigned to one of these four roles.
 *
 * @visibility public
 * @example Listing the closed semantic production roles
 *     count(\SqlSemantics\Contract\ProductionRole::cases()) // => 4
 */
enum ProductionRole: string
{
    /**
     * Introduces or updates scopes, bindings, declarations, result shapes, or write targets.
     */
    case Bind = 'bind';

    /**
     * Transparent syntactic wrapper, list, precedence layer, or clause that forwards traversal to its children.
     */
    case PassThrough = 'pass_through';

    /**
     * References a schema object (index, table, view, trigger, routine) without returning rows.
     */
    case ObjectRef = 'object_ref';

    /**
     * Transaction, session, or administrative control statement whose embedded expressions are still walked.
     */
    case Control = 'control';
}
