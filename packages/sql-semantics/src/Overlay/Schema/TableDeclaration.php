<?php

declare(strict_types=1);

namespace SqlSemantics\Overlay\Schema;

use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\RelationKind;
use SqlSemantics\Overlay\Span;

/**
 * A table or view declaration provided by DDL or supplied to an analysis context.
 *
 * @visibility public
 * @example Looking up a declared column by name
 *     $table = new \SqlSemantics\Overlay\Schema\TableDeclaration(new \SqlSemantics\Overlay\QualifiedName(null, 'users'), \SqlSemantics\Overlay\RelationKind::BaseTable, [new \SqlSemantics\Overlay\Schema\ColumnDeclaration('id', \SqlSemantics\Overlay\TypeHint::fromDeclaredType('INT'))]);
 *     count($table->findColumns('ID')) // => 1
 */
final class TableDeclaration
{
    /**
     * @param list<ColumnDeclaration> $columns Declared columns in declaration order
     * @param list<string> $implicitColumns Implicit pseudo-column names (such as rowid or ctid)
     */
    public function __construct(
        public readonly QualifiedName $name,
        public readonly RelationKind $kind,
        public readonly array $columns,
        public readonly bool $complete = true,
        public readonly ?Span $span = null,
        public readonly array $implicitColumns = [],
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
