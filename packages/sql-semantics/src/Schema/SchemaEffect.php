<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

/**
 * A declarative description of the catalog change a DDL statement performs.
 *
 * Analyzing a DDL statement never mutates an analysis context; callers may
 * explicitly apply effects to a {@see Catalog} to advance schema state.
 *
 * @visibility public
 * @example Describing a DROP TABLE effect
 *     (new \SqlSemantics\Schema\SchemaEffect(new \SqlSemantics\Span(0, 12), \SqlSemantics\Schema\SchemaEffectKind::DropTable, new \SqlSemantics\QualifiedName(null, 'users')))->target->name // => 'users'
 */
final class SchemaEffect
{
    /**
     * @param list<ColumnDeclaration> $addedColumns Columns added by ALTER TABLE
     * @param list<string> $droppedColumns Column names dropped by ALTER TABLE
     * @param array<string, string> $renamedColumns Old-to-new column renames in ALTER TABLE
     * @param ?IndexDeclaration $index Index declaration introduced by CREATE INDEX
     * @param list<UniqueConstraint> $addedUniqueConstraints Unique constraints added by ALTER TABLE
     * @param list<ForeignKeyConstraint> $addedForeignKeys Foreign keys added by ALTER TABLE
     * @param list<CheckConstraint> $addedCheckConstraints Check constraints added by ALTER TABLE
     * @param array<string, ColumnDeclaration> $redefinedColumns Columns ALTER TABLE redefines (MySQL MODIFY and CHANGE): the name before the statement => the new declaration, which carries the new name of a renamed column
     * @param list<ColumnDefaultChange> $defaultChanges Defaults ALTER TABLE sets or drops (MySQL ALTER COLUMN ... SET DEFAULT / DROP DEFAULT)
     * @param ?list<string> $addedPrimaryKey Columns of the primary key ALTER TABLE adds, or null when it adds none
     * @param bool $droppedPrimaryKey Whether ALTER TABLE drops the primary key
     * @param list<string> $droppedConstraints Names of the unique constraints, indexes, foreign keys and checks ALTER TABLE drops
     * @param array<string, ?string> $columnPositions Columns ALTER TABLE places (MySQL FIRST and AFTER), in order: the name after the statement => the column it follows, or null for the first position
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
        public readonly ?IndexDeclaration $index = null,
        public readonly array $addedUniqueConstraints = [],
        public readonly array $addedForeignKeys = [],
        public readonly array $addedCheckConstraints = [],
        public readonly array $redefinedColumns = [],
        public readonly array $defaultChanges = [],
        public readonly ?array $addedPrimaryKey = null,
        public readonly bool $droppedPrimaryKey = false,
        public readonly array $droppedConstraints = [],
        public readonly array $columnPositions = [],
    ) {
    }
}
