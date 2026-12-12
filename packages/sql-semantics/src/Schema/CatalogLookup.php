<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\Binding\TableResolutionKind;

/**
 * Outcome of looking up a table name in a {@see Catalog}.
 *
 * @visibility public
 * @example Constructing an undeclared lookup outcome
 *     (new \SqlSemantics\Schema\CatalogLookup(\SqlSemantics\Binding\TableResolutionKind::Undeclared, null, []))->kind->value // => 'undeclared'
 */
final class CatalogLookup
{
    /**
     * @param list<TableDeclaration> $candidates All matching declarations when ambiguous
     */
    public function __construct(
        public readonly TableResolutionKind $kind,
        public readonly ?TableDeclaration $declaration,
        public readonly array $candidates = [],
    ) {
    }
}
