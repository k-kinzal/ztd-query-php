<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder\Ddl;

use function count;
use function in_array;

use SqlParser\Parser\Node;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ColumnDefaultChange;

use function strtoupper;

/**
 * Reads the `alter_list_item` nodes of `ALTER TABLE` (MySQL 5.6 to 9.x) into `AlterTableChanges`.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class AlterItemCollector
{
    /**
     * Creates a collector reading column definitions with the session's string escaping.
     *
     * @param bool $backslashEscapes Whether backslash escapes are active in string literals.
     */
    public function __construct(private readonly bool $backslashEscapes = true)
    {
    }

    /**
     * Reads one `alter_list_item`; items that change neither columns nor named keys (indexes, options) are skipped.
     */
    public function collect(Node $item, AlterTableChanges $changes): void
    {
        $tokens = NameCodec::tokens($item);
        match ($tokens !== [] ? strtoupper($tokens[0]->text) : '') {
            'ADD' => $this->collectAdd($item, $changes),
            'DROP' => self::collectDrop($item, $tokens[1]->text ?? '', $changes),
            'MODIFY', 'CHANGE' => $this->collectRedefinition($item, $changes),
            'ALTER' => self::collectAlterColumn($item, $changes),
            'RENAME' => self::collectRename($item, $changes),
            default => null,
        };
    }

    /**
     * Reads `ADD [COLUMN] col ...`, `ADD [COLUMN] (col ..., ...)`, and `ADD` of a key or constraint.
     */
    public function collectAdd(Node $item, AlterTableChanges $changes): void
    {
        $constraint = NameCodec::firstChild($item, ['table_constraint_def', 'key_def']);
        if ($constraint !== null) {
            $changes->addKey($constraint);

            return;
        }
        $definitions = NameCodec::firstChild($item, ['table_element_list', 'create_field_list']) !== null
            ? DdlBinder::findAllDescendants($item, ['column_def'])
            : [NameCodec::firstChild($item, ['column_def']) ?? $item];
        foreach ($definitions as $definition) {
            $column = TableDefinitionBinder::extractOneColumn($definition, $this->backslashEscapes);
            if ($column !== null) {
                $changes->addedColumns[] = $column;
                $changes->addColumnConstraints($definition, $column);
                self::place($item, $column->name, $changes);
            }
        }
    }

    /**
     * Reads `MODIFY [COLUMN] col definition` and `CHANGE [COLUMN] old new definition`.
     */
    public function collectRedefinition(Node $item, AlterTableChanges $changes): void
    {
        $names = NameCodec::directChildren($item, ['ident', 'field_ident']);
        $column = TableDefinitionBinder::extractOneColumn($item, $this->backslashEscapes);
        if ($names === [] || $column === null) {
            return;
        }
        $old = self::nameOf($names[0]);
        $spec = NameCodec::firstChild($item, ['field_spec']);
        $new = count($names) >= 2 ? self::nameOf($names[1]) : ($spec !== null ? $column->name : $old);
        $column = self::renamed($column, $new);
        if (NameCodec::hasKeyword($item, 'CHANGE') && $new !== $old) {
            $changes->renamedColumns[$old] = $new;
        }
        $changes->redefinedColumns[$old] = $column;
        $changes->existingColumns[] = [$names[0], false];
        $changes->addColumnConstraints($item, $column);
        self::place($item, $new, $changes);
    }

    /**
     * Reads `DROP [COLUMN] col`, `DROP PRIMARY KEY`, and `DROP` of a named key or constraint.
     */
    public static function collectDrop(Node $item, string $second, AlterTableChanges $changes): void
    {
        $names = NameCodec::directChildren($item, ['ident', 'field_ident']);
        $second = strtoupper($second);
        if ($second === 'PRIMARY') {
            $changes->droppedPrimaryKey = true;
        } elseif ($names !== [] && NameCodec::firstChild($item, ['opt_column']) !== null) {
            $changes->droppedColumns[] = self::nameOf($names[0]);
            $changes->existingColumns[] = [$names[0], true];
        } elseif ($names !== [] && (in_array($second, ['FOREIGN', 'CHECK', 'CONSTRAINT'], true) || NameCodec::firstChild($item, ['key_or_index']) !== null)) {
            $changes->droppedConstraints[] = self::nameOf($names[0]);
        }
    }

    /**
     * Reads `ALTER [COLUMN] col SET DEFAULT ...`, `DROP DEFAULT`, and `SET VISIBLE | INVISIBLE`.
     */
    public static function collectAlterColumn(Node $item, AlterTableChanges $changes): void
    {
        $name = NameCodec::firstChild($item, ['ident', 'field_ident']);
        if ($name === null || NameCodec::firstChild($item, ['opt_column']) === null) {
            return;
        }
        $changes->existingColumns[] = [$name, false];
        if (NameCodec::hasKeyword($item, 'DEFAULT')) {
            [$expression, $span] = TableConstraintBinder::extractDefaultExpression($item);
            $changes->defaultChanges[] = new ColumnDefaultChange(self::nameOf($name), $expression, $span);
        }
    }

    /**
     * Reads `RENAME COLUMN old TO new` and `RENAME [TO | AS] table`.
     */
    public static function collectRename(Node $item, AlterTableChanges $changes): void
    {
        $table = NameCodec::firstChild($item, ['table_ident']);
        $names = NameCodec::directChildren($item, ['ident', 'field_ident']);
        if ($table !== null) {
            $changes->renamedTo = NameCodec::qualifiedTableName($table);
        } elseif (count($names) >= 2 && NameCodec::firstChild($item, ['key_or_index']) === null) {
            $changes->renamedColumns[self::nameOf($names[0])] = self::nameOf($names[1]);
            $changes->existingColumns[] = [$names[0], false];
        }
    }

    /**
     * Records the `FIRST` or `AFTER col` placement of an item for the column it places.
     */
    public static function place(Node $item, string $column, AlterTableChanges $changes): void
    {
        $place = NameCodec::firstChild($item, ['opt_place']);
        if ($place === null || $place->children === []) {
            return;
        }
        $after = NameCodec::firstChild($place, ['ident']);
        $changes->columnPositions[$column] = $after !== null ? NameCodec::ident($after) : null;
        if ($after !== null) {
            $changes->placements[] = $after;
        }
    }

    /**
     * Answers the column or constraint name of an `ident` or `field_ident` node (the last part of `t.col`).
     */
    public static function nameOf(Node $name): string
    {
        $parts = NameCodec::identParts($name);

        return $parts !== [] ? $parts[count($parts) - 1] : NameCodec::ident($name);
    }

    /**
     * Returns a column declaration under another name.
     */
    public static function renamed(ColumnDeclaration $column, string $name): ColumnDeclaration
    {
        if ($column->name === $name) {
            return $column;
        }

        return new ColumnDeclaration(
            $name,
            $column->type,
            $column->nullability,
            $column->hasDefault,
            $column->generated,
            $column->primaryKey,
            $column->span,
            $column->defaultExpression,
            $column->defaultSpan,
            $column->autoIncrement,
            $column->generatedExpression,
            $column->generatedSpan,
            $column->generatedStorage,
            $column->unique,
        );
    }
}
