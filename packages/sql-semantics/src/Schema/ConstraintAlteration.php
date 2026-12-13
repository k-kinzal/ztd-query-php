<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;

/**
 * Stateless helper that carries the constraints of declared tables through an ALTER TABLE effect.
 *
 * A renamed column is renamed in the constraints of its table, a check declared on a dropped column goes with it, and
 * a foreign key that references the altered table follows its new name and its renamed columns.
 *
 * @visibility namespace
 */
final class ConstraintAlteration
{
    /**
     * Returns the foreign keys of a table, following the altered table's new name and renamed columns.
     *
     * A foreign key names the referenced table without a schema when it is in the schema of the table declaring it.
     *
     * @param TableDeclaration $table           Table whose foreign keys are followed.
     * @param SchemaEffect     $effect          ALTER TABLE effect.
     * @param ?string          $defaultSchema   Implicit schema for unqualified names.
     * @param bool             $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<ForeignKeyConstraint> Foreign keys of the table.
     */
    public static function referencesAltered(
        TableDeclaration $table,
        SchemaEffect $effect,
        ?string $defaultSchema,
        bool $caseInsensitive,
    ): array {
        $result = [];
        foreach ($table->foreignKeys as $foreignKey) {
            $referenced = new QualifiedName($foreignKey->referencedTable->schema ?? $table->name->schema, $foreignKey->referencedTable->name);
            if (!CatalogReducer::sameTarget($referenced, $effect->target, $defaultSchema, $caseInsensitive)) {
                $result[] = $foreignKey;
                continue;
            }
            $result[] = new ForeignKeyConstraint(
                $foreignKey->name,
                $foreignKey->columns,
                $effect->renamedTo !== null ? new QualifiedName($foreignKey->referencedTable->schema, $effect->renamedTo->name) : $foreignKey->referencedTable,
                self::renamedColumns($foreignKey->referencedColumns, $effect->renamedColumns, $caseInsensitive),
                $foreignKey->onDelete,
                $foreignKey->onUpdate,
                $foreignKey->span,
                $foreignKey->deferrable,
                $foreignKey->initiallyDeferred,
            );
        }

        return $result;
    }

    /**
     * Returns a table declaration with other foreign keys.
     *
     * @param TableDeclaration           $table       Table declaration.
     * @param list<ForeignKeyConstraint> $foreignKeys Foreign keys it declares.
     * @return TableDeclaration The same table, or a copy holding the foreign keys.
     */
    public static function withForeignKeys(TableDeclaration $table, array $foreignKeys): TableDeclaration
    {
        if ($foreignKeys === $table->foreignKeys) {
            return $table;
        }

        return new TableDeclaration(
            $table->name,
            $table->kind,
            $table->columns,
            $table->complete,
            $table->span,
            $table->implicitColumns,
            $table->primaryKey,
            $table->uniqueConstraints,
            $foreignKeys,
            $table->checkConstraints,
            $table->querySpan,
        );
    }

    /**
     * Renames the columns of unique constraints.
     *
     * @param list<UniqueConstraint> $constraints     Unique constraints.
     * @param array<string, string>  $renames         Old-to-new column name map.
     * @param bool                   $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<UniqueConstraint> Updated constraints.
     */
    public static function alterUniqueConstraints(array $constraints, array $renames, bool $caseInsensitive): array
    {
        return array_map(
            static fn (UniqueConstraint $unique): UniqueConstraint => new UniqueConstraint($unique->name, self::renamedColumns($unique->columns, $renames, $caseInsensitive), $unique->span),
            $constraints,
        );
    }

    /**
     * Renames the referencing columns of foreign keys.
     *
     * @param list<ForeignKeyConstraint> $foreignKeys     Foreign keys.
     * @param array<string, string>      $renames         Old-to-new column name map.
     * @param bool                       $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<ForeignKeyConstraint> Updated foreign keys.
     */
    public static function alterForeignKeys(array $foreignKeys, array $renames, bool $caseInsensitive): array
    {
        return array_map(
            static fn (ForeignKeyConstraint $foreignKey): ForeignKeyConstraint => new ForeignKeyConstraint(
                $foreignKey->name,
                self::renamedColumns($foreignKey->columns, $renames, $caseInsensitive),
                $foreignKey->referencedTable,
                $foreignKey->referencedColumns,
                $foreignKey->onDelete,
                $foreignKey->onUpdate,
                $foreignKey->span,
                $foreignKey->deferrable,
                $foreignKey->initiallyDeferred,
            ),
            $foreignKeys,
        );
    }

    /**
     * Drops the checks declared on dropped columns, and follows renamed columns in the column of the rest.
     *
     * @param list<CheckConstraint> $checks          Check constraints.
     * @param SchemaEffect          $effect          ALTER TABLE effect.
     * @param bool                  $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<CheckConstraint> Remaining check constraints.
     */
    public static function alterCheckConstraints(array $checks, SchemaEffect $effect, bool $caseInsensitive): array
    {
        $result = [];
        foreach ($checks as $check) {
            if ($check->column === null) {
                $result[] = $check;
                continue;
            }
            if (CatalogReducer::isDropped($check->column, $effect->droppedColumns, $caseInsensitive)) {
                continue;
            }
            $column = CatalogReducer::renamedColumn($check->column, $effect->renamedColumns, $caseInsensitive) ?? $check->column;
            $result[] = new CheckConstraint($check->name, $check->expression, $check->expressionSpan, $check->span, $column, $check->enforced);
        }

        return $result;
    }

    /**
     * Renames the columns of a column list.
     *
     * @param list<string>          $columns         Column names.
     * @param array<string, string> $renames         Old-to-new column name map.
     * @param bool                  $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<string> Column names after the renames.
     */
    public static function renamedColumns(array $columns, array $renames, bool $caseInsensitive): array
    {
        return array_map(static fn (string $column): string => CatalogReducer::renamedColumn($column, $renames, $caseInsensitive) ?? $column, $columns);
    }

    /**
     * Returns the primary key after an ALTER TABLE effect.
     *
     * A dropped column leaves the key and a renamed one is renamed in it; a dropped key is gone, and an added key
     * replaces it.
     *
     * @param list<string> $primaryKey      Columns of the primary key before the statement.
     * @param SchemaEffect $effect          ALTER TABLE effect.
     * @param bool         $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<string> Columns of the primary key after the statement.
     */
    public static function alterPrimaryKey(array $primaryKey, SchemaEffect $effect, bool $caseInsensitive): array
    {
        if ($effect->addedPrimaryKey !== null) {
            return $effect->addedPrimaryKey;
        }
        if ($effect->droppedPrimaryKey) {
            return [];
        }
        $kept = array_values(array_filter($primaryKey, static fn (string $column): bool => !CatalogReducer::isDropped($column, $effect->droppedColumns, $caseInsensitive)));

        return self::renamedColumns($kept, $effect->renamedColumns, $caseInsensitive);
    }

    /**
     * Marks the columns of a primary key as key columns that cannot be null, and the other columns as not in the key.
     *
     * A column that leaves the key keeps its nullability, as a key column stays `NOT NULL` once its key is dropped.
     *
     * @param list<ColumnDeclaration> $columns         Columns of the table.
     * @param list<string>            $primaryKey      Columns of the primary key.
     * @param bool                    $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<ColumnDeclaration> The columns, each marked as the key says.
     */
    public static function markPrimaryKey(array $columns, array $primaryKey, bool $caseInsensitive): array
    {
        $result = [];
        foreach ($columns as $column) {
            $inKey = CatalogReducer::isDropped($column->name, $primaryKey, $caseInsensitive);
            $nullability = $inKey ? Nullability::NonNull : $column->nullability;
            $result[] = $inKey === $column->primaryKey && $nullability === $column->nullability ? $column : new ColumnDeclaration(
                $column->name,
                $column->type,
                $nullability,
                $column->hasDefault,
                $column->generated,
                $inKey,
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

        return $result;
    }

    /**
     * Removes the constraints whose name is one of the given names.
     *
     * @template T of UniqueConstraint|ForeignKeyConstraint|CheckConstraint
     * @param list<T>      $constraints     Constraints.
     * @param list<string> $names           Names of the dropped constraints.
     * @param bool         $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<T> Remaining constraints.
     */
    public static function withoutNamed(array $constraints, array $names, bool $caseInsensitive): array
    {
        if ($names === []) {
            return $constraints;
        }

        return array_values(array_filter($constraints, static fn (UniqueConstraint|ForeignKeyConstraint|CheckConstraint $constraint): bool => $constraint->name === null || !CatalogReducer::isDropped($constraint->name, $names, $caseInsensitive)));
    }

    /**
     * Removes dropped columns from unique constraints, and the constraints left without a column.
     *
     * @param list<UniqueConstraint> $constraints     Unique constraints.
     * @param list<string>           $dropped         Dropped column names.
     * @param bool                   $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<UniqueConstraint> Remaining constraints.
     */
    public static function withoutDroppedColumns(array $constraints, array $dropped, bool $caseInsensitive): array
    {
        if ($dropped === []) {
            return $constraints;
        }
        $result = [];
        foreach ($constraints as $unique) {
            $columns = array_values(array_filter($unique->columns, static fn (string $column): bool => !CatalogReducer::isDropped($column, $dropped, $caseInsensitive)));
            if ($columns !== []) {
                $result[] = $columns === $unique->columns ? $unique : new UniqueConstraint($unique->name, $columns, $unique->span);
            }
        }

        return $result;
    }
}
