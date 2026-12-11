<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Span;

/**
 * A table or view declaration provided by DDL or supplied to an analysis context.
 *
 * @visibility public
 * @example Looking up a declared column by name
 *     $table = new \SqlSemantics\Schema\TableDeclaration(new \SqlSemantics\QualifiedName(null, 'users'), \SqlSemantics\RelationKind::BaseTable, [new \SqlSemantics\Schema\ColumnDeclaration('id', \SqlSemantics\TypeHint::fromDeclaredType('INT'))]);
 *     count($table->findColumns('ID')) // => 1
 */
final class TableDeclaration
{
    /**
     * @param list<ColumnDeclaration>    $columns           Declared columns in declaration order
     * @param list<string>               $implicitColumns   Implicit pseudo-column names (such as rowid or ctid)
     * @param list<string>               $primaryKey        Ordered primary key column names (inline or composite)
     * @param list<UniqueConstraint>     $uniqueConstraints Inline and table-level UNIQUE constraints
     * @param list<ForeignKeyConstraint> $foreignKeys       Inline and table-level FOREIGN KEY constraints
     * @param list<CheckConstraint>      $checkConstraints  Inline and table-level CHECK constraints
     * @param ?Span                      $querySpan         Defining SELECT/VALUES query span for views or CREATE TABLE AS
     */
    public function __construct(
        public readonly QualifiedName $name,
        public readonly RelationKind $kind,
        public readonly array $columns,
        public readonly bool $complete = true,
        public readonly ?Span $span = null,
        public readonly array $implicitColumns = [],
        public readonly array $primaryKey = [],
        public readonly array $uniqueConstraints = [],
        public readonly array $foreignKeys = [],
        public readonly array $checkConstraints = [],
        public readonly ?Span $querySpan = null,
    ) {
    }

    /**
     * Finds declared columns matching the given name.
     *
     * @return list<ColumnDeclaration>
     */
    public function findColumns(string $name, bool $caseInsensitive = true): array
    {
        $matches = [];
        foreach ($this->columns as $column) {
            if (QualifiedName::equalPart($column->name, $name, $caseInsensitive)) {
                $matches[] = $column;
            }
        }

        return $matches;
    }

    /**
     * Reports whether the name matches an implicit pseudo-column of this table.
     */
    public function hasImplicitColumn(string $name, bool $caseInsensitive = true): bool
    {
        foreach ($this->implicitColumns as $implicit) {
            if (QualifiedName::equalPart($implicit, $name, $caseInsensitive)) {
                return true;
            }
        }

        return false;
    }
}
