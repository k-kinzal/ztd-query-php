<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Schema\Create;

use SqlSemantics\Nullability;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\ReferentialAction as DeclaredAction;
use SqlSemantics\Schema\TableDeclaration;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Key\ReferentialAction;
use ZtdQuery\Schema\Partition\TablePartitioning;
use ZtdQuery\Schema\TableDefinition;

/**
 * Turns a table SQL Semantics declares into the definition ZTD keeps for it.
 *
 * Defaults and generation expressions are kept as the declaration carries them, without the parentheses that may
 * enclose them. Keys without a name are named as MySQL names them: a unique key after its first column, with a
 * suffix `_2`, `_3`, ... when that name is taken, and a foreign key `<table>_ibfk_<n>`.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class DeclaredTable
{
    /**
     * Returns the definition of a declared table, or null when it declares no column.
     */
    public function definition(TableDeclaration $declaration, ?TablePartitioning $partitioning = null): ?TableDefinition
    {
        if ($declaration->columns === []) {
            return null;
        }
        $columns = [];
        $types = [];
        $typed = [];
        $notNull = [];
        $defaults = [];
        $generated = [];
        $identities = [];
        foreach ($declaration->columns as $column) {
            $columns[] = $column->name;
            $declared = $column->type->declaredType;
            if ($declared !== null && $declared !== '') {
                $types[$column->name] = $declared;
                $typed[$column->name] = (new MySqlColumnTypeMapper())->map($declared);
            }
            if ($column->nullability === Nullability::NonNull || in_array($column->name, $declaration->primaryKey, true)) {
                $notNull[] = $column->name;
            }
            if ($column->defaultExpression !== null) {
                $defaults[$column->name] = $column->defaultExpression;
            }
            if ($column->generated && $column->generatedExpression !== null) {
                $generated[$column->name] = $column->generatedExpression;
            }
            if ($column->autoIncrement) {
                $identities[$column->name] = IdentityGenerationStrategy::MaxValue;
            }
        }
        return new TableDefinition(
            $columns,
            $types,
            $declaration->primaryKey,
            $notNull,
            $this->uniqueConstraints($declaration),
            $typed,
            $defaults,
            $identities,
            $generated,
            $this->foreignKeys($declaration->name->name, $declaration->foreignKeys),
            $partitioning,
            checkConstraints: (new CheckConstraints())->of($declaration),
        );
    }

    /**
     * Returns the unique keys other than the primary key, by name.
     *
     * @return array<string, list<string>>
     */
    public function uniqueConstraints(TableDeclaration $declaration): array
    {
        $constraints = [];
        foreach ($declaration->uniqueConstraints as $constraint) {
            if ($constraint->columns !== [] && $constraint->columns !== $declaration->primaryKey) {
                $constraints[$constraint->name ?? self::freeName($constraint->columns[0], $constraints)] = $constraint->columns;
            }
        }
        return $constraints;
    }

    /**
     * Returns the name MySQL gives an unnamed key: its first column, with the first suffix `_2`, `_3`, ... that
     * makes it unique among the keys named so far.
     *
     * @param array<string, list<string>> $taken
     */
    public static function freeName(string $column, array $taken): string
    {
        $taken = array_change_key_case($taken);
        $name = $column;
        for ($suffix = 2; isset($taken[strtolower($name)]) || strcasecmp($name, 'PRIMARY') === 0; $suffix++) {
            $name = $column . '_' . $suffix;
        }
        return $name;
    }

    /**
     * Returns the foreign keys, by name.
     *
     * @param list<ForeignKeyConstraint> $constraints
     * @return array<string, ForeignKeyDefinition>
     */
    public function foreignKeys(string $table, array $constraints): array
    {
        $foreignKeys = [];
        $generated = 0;
        foreach ($constraints as $constraint) {
            if ($constraint->columns === []) {
                continue;
            }
            $foreignKeys[$constraint->name ?? sprintf('%s_ibfk_%d', $table, ++$generated)] = new ForeignKeyDefinition(
                $constraint->columns,
                $constraint->referencedTable->name,
                $constraint->referencedColumns,
                self::action($constraint->onDelete),
                self::action($constraint->onUpdate),
            );
        }
        return $foreignKeys;
    }

    /**
     * Maps a declared referential action to ZTD's.
     */
    public static function action(?DeclaredAction $action): ReferentialAction
    {
        return match ($action) {
            DeclaredAction::Cascade => ReferentialAction::Cascade,
            DeclaredAction::Restrict => ReferentialAction::Restrict,
            DeclaredAction::SetNull => ReferentialAction::SetNull,
            DeclaredAction::SetDefault => ReferentialAction::SetDefault,
            DeclaredAction::NoAction, null => ReferentialAction::NoAction,
        };
    }
}
