<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder\Ddl;

use function array_push;

use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\CheckConstraint;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ColumnDefaultChange;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\UniqueConstraint;
use SqlSemantics\Span;

/**
 * Accumulates the changes the items of one `ALTER TABLE` make, and the names they refer to.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class AlterTableChanges
{
    /**
     * Columns the statement adds.
     *
     * @var list<ColumnDeclaration>
     */
    public array $addedColumns = [];

    /**
     * Columns the statement drops.
     *
     * @var list<string>
     */
    public array $droppedColumns = [];

    /**
     * Column renames, the name before the statement => the new name.
     *
     * @var array<string, string>
     */
    public array $renamedColumns = [];

    /**
     * New name of the table, or null when the statement keeps it.
     */
    public ?QualifiedName $renamedTo = null;

    /**
     * Columns `MODIFY` and `CHANGE` redefine, the name before the statement => the new declaration.
     *
     * @var array<string, ColumnDeclaration>
     */
    public array $redefinedColumns = [];

    /**
     * Defaults the statement sets or drops.
     *
     * @var list<ColumnDefaultChange>
     */
    public array $defaultChanges = [];

    /**
     * Columns of the primary key the statement adds, or null when it adds none.
     *
     * @var ?list<string>
     */
    public ?array $addedPrimaryKey = null;

    /**
     * Whether the statement drops the primary key.
     */
    public bool $droppedPrimaryKey = false;

    /**
     * Names of the keys and constraints the statement drops.
     *
     * @var list<string>
     */
    public array $droppedConstraints = [];

    /**
     * Placements, the column name after the statement => the column it follows, or null for the first position.
     *
     * @var array<string, ?string>
     */
    public array $columnPositions = [];

    /**
     * Unique constraints the statement adds.
     *
     * @var list<UniqueConstraint>
     */
    public array $addedUniqueConstraints = [];

    /**
     * Foreign keys the statement adds.
     *
     * @var list<ForeignKeyConstraint>
     */
    public array $addedForeignKeys = [];

    /**
     * Check constraints the statement adds.
     *
     * @var list<CheckConstraint>
     */
    public array $addedCheckConstraints = [];

    /**
     * Columns of the table before the statement that the items name, each with whether the item drops it.
     *
     * @var list<array{Node, bool}>
     */
    public array $existingColumns = [];

    /**
     * Columns named by `AFTER`, which name columns of the table after the statement.
     *
     * @var list<Node>
     */
    public array $placements = [];

    /**
     * Keys and constraints the statement adds, whose columns name columns of the table after the statement.
     *
     * @var list<Node>
     */
    public array $addedKeys = [];

    /**
     * Records the constraints a column definition declares inline (`PRIMARY KEY`, `UNIQUE`, `REFERENCES`, `CHECK`).
     */
    public function addColumnConstraints(Node $definition, ColumnDeclaration $column): void
    {
        $meta = TableConstraintBinder::extractColumnConstraints($definition, $column->name);
        if ($meta['isPrimaryKey']) {
            $this->addedPrimaryKey = [...$this->addedPrimaryKey ?? [], $column->name];
        }
        if ($meta['isUnique'] || TypeMapper::isSerialType($column->type->declaredType)) {
            $this->addedUniqueConstraints[] = new UniqueConstraint(null, [$column->name], $column->span);
        }
        if ($meta['inlineForeignKey'] !== null) {
            $this->addedForeignKeys[] = $meta['inlineForeignKey'];
        }
        array_push($this->addedCheckConstraints, ...$meta['inlineChecks']);
    }

    /**
     * Records a key or constraint the statement adds (`table_constraint_def` in MySQL 8.0 and later, `key_def` in 5.6 and 5.7).
     */
    public function addKey(Node $constraint): void
    {
        $primaryKey = [];
        TableConstraintBinder::classifyTableConstraint($constraint, $primaryKey, $this->addedUniqueConstraints, $this->addedForeignKeys, $this->addedCheckConstraints);
        if ($primaryKey !== []) {
            $this->addedPrimaryKey = [...$this->addedPrimaryKey ?? [], ...$primaryKey];
        }
        $this->addedKeys[] = $constraint;
    }

    /**
     * Builds the `ALTER TABLE` schema effect of the accumulated changes.
     */
    public function effect(Span $span, QualifiedName $target): SchemaEffect
    {
        return new SchemaEffect(
            $span,
            SchemaEffectKind::AlterTable,
            $target,
            null,
            false,
            $this->renamedTo,
            $this->addedColumns,
            $this->droppedColumns,
            $this->renamedColumns,
            null,
            $this->addedUniqueConstraints,
            $this->addedForeignKeys,
            $this->addedCheckConstraints,
            $this->redefinedColumns,
            $this->defaultChanges,
            $this->addedPrimaryKey,
            $this->droppedPrimaryKey,
            $this->droppedConstraints,
            $this->columnPositions,
        );
    }
}
