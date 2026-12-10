<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Schema;

use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\Span;

/**
 * A declarative description of the catalog change a DDL statement performs.
 *
 * Analyzing a DDL statement never mutates an analysis context; callers may
 * explicitly apply effects to a {@see Catalog} to advance schema state.
 *
 * @visibility public
 * @example Describing a DROP TABLE effect
 *     (new \SqlSemantics\Overlay\Schema\SchemaEffect(new \SqlSemantics\Overlay\Span(0, 12), \SqlSemantics\Overlay\Schema\SchemaEffectKind::DropTable, new \SqlSemantics\Overlay\QualifiedName(null, 'users')))->target->name // => 'users'
 */
final class SchemaEffect
{
    /**
     * @param list<ColumnDeclaration> $addedColumns Columns added by ALTER TABLE
     * @param list<string> $droppedColumns Column names dropped by ALTER TABLE
     * @param array<string, string> $renamedColumns Old-to-new column renames in ALTER TABLE
     */
    public function __construct(
        public readonly Span $span,
        public readonly SchemaEffectKind $kind,
        public readonly QualifiedName $target,
        public readonly ?TableDeclaration $declaration = null,
        public readonly bool $conditional = false,
        public readonly ?QualifiedName $renamedTo = null,
        public readonly array $addedColumns = [],
        public readonly array $droppedColumns = [],
        public readonly array $renamedColumns = [],
    ) {
    }
}
