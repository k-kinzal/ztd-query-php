<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

/**
 * An index declaration introduced by a CREATE INDEX statement.
 *
 * @visibility public
 * @example Inspecting a unique index declaration
 *     (new \SqlSemantics\Schema\IndexDeclaration(new \SqlSemantics\QualifiedName(null, 'idx_users_email'), new \SqlSemantics\QualifiedName(null, 'users'), ['email'], true))->unique // => true
 */
final class IndexDeclaration
{
    /**
     * @param QualifiedName $name            Index name.
     * @param QualifiedName $table           Indexed table name.
     * @param list<string>  $columns         Indexed column names or key expressions in key order.
     * @param bool          $unique          Whether the index enforces uniqueness.
     * @param ?string       $whereExpression Optional partial-index WHERE predicate SQL text.
     * @param ?Span         $whereSpan       Optional source span of the partial-index WHERE predicate.
     * @param ?Span         $span            Optional source span of the CREATE INDEX statement.
     */
    public function __construct(
        public readonly QualifiedName $name,
        public readonly QualifiedName $table,
        public readonly array $columns,
        public readonly bool $unique = false,
        public readonly ?string $whereExpression = null,
        public readonly ?Span $whereSpan = null,
        public readonly ?Span $span = null,
    ) {
    }
}
