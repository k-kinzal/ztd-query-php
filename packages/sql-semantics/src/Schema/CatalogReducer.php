<?php

declare(strict_types=1);

namespace SqlSemantics\Schema;

use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\QualifiedName;

/**
 * Stateless helper that resolves catalog matches and folds DDL schema effects onto table lists.
 *
 * @visibility namespace
 */
final class CatalogReducer
{
    /**
     * Finds declarations matching a schema and relation name.
     *
     * @param list<TableDeclaration> $tables          Declared tables.
     * @param string                 $schema          Schema name to match.
     * @param string                 $name            Table name to match.
     * @param ?string                $defaultSchema   Implicit schema for unqualified declarations.
     * @param bool                   $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<TableDeclaration> Matching declarations.
     */
    public static function matchInSchema(
        array $tables,
        string $schema,
        string $name,
        ?string $defaultSchema,
        bool $caseInsensitive,
    ): array {
        $matches = [];
        foreach ($tables as $table) {
            $tableSchema = $table->name->schema ?? $defaultSchema;
            if ($tableSchema === null) {
                continue;
            }
            if (QualifiedName::equalPart($tableSchema, $schema, $caseInsensitive)
                && QualifiedName::equalPart($table->name->name, $name, $caseInsensitive)
            ) {
                $matches[] = $table;
            }
        }

        return $matches;
    }

    /**
     * Converts a list of matching declarations into a catalog lookup result.
     *
     * @param list<TableDeclaration> $matches  Matched declarations.
     * @param bool                   $complete Whether the catalog is complete.
     * @return CatalogLookup Structured lookup outcome.
     */
    public static function outcome(array $matches, bool $complete): CatalogLookup
    {
        if (count($matches) === 1) {
            return new CatalogLookup(TableResolutionKind::Declared, $matches[0], $matches);
        }
        if (count($matches) > 1) {
            return new CatalogLookup(TableResolutionKind::Ambiguous, null, $matches);
        }

        return new CatalogLookup($complete ? TableResolutionKind::Missing : TableResolutionKind::Undeclared, null, []);
    }

    /**
     * Applies a single DDL schema effect to a list of table declarations.
     *
     * @param list<TableDeclaration> $tables          Current declared tables.
     * @param SchemaEffect           $effect          DDL effect to apply.
     * @param ?string                $defaultSchema   Implicit schema for unqualified names.
     * @param bool                   $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<TableDeclaration> Updated list of table declarations.
     */
    public static function applyOne(
        array $tables,
        SchemaEffect $effect,
        ?string $defaultSchema,
        bool $caseInsensitive,
    ): array {
        return match ($effect->kind) {
            SchemaEffectKind::CreateTable, SchemaEffectKind::CreateView => self::applyCreate($tables, $effect, $defaultSchema, $caseInsensitive),
            SchemaEffectKind::DropTable, SchemaEffectKind::DropView => self::applyDrop($tables, $effect->target, $defaultSchema, $caseInsensitive),
            SchemaEffectKind::AlterTable => self::applyAlter($tables, $effect, $defaultSchema, $caseInsensitive),
            SchemaEffectKind::CreateIndex, SchemaEffectKind::DropIndex => $tables,
        };
    }

    /**
     * Adds or replaces a table or view declaration.
     *
     * @param list<TableDeclaration> $tables          Current declared tables.
     * @param SchemaEffect           $effect          CREATE TABLE or CREATE VIEW effect.
     * @param ?string                $defaultSchema   Implicit schema for unqualified names.
     * @param bool                   $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<TableDeclaration> Updated declarations.
     */
    public static function applyCreate(
        array $tables,
        SchemaEffect $effect,
        ?string $defaultSchema,
        bool $caseInsensitive,
    ): array {
        if ($effect->declaration === null) {
            return $tables;
        }
        $filtered = self::applyDrop($tables, $effect->declaration->name, $defaultSchema, $caseInsensitive);
        $filtered[] = $effect->declaration;

        return $filtered;
    }

    /**
     * Removes any declaration matching the dropped target name.
     *
     * @param list<TableDeclaration> $tables          Current declared tables.
     * @param QualifiedName          $target          Target table or view name.
     * @param ?string                $defaultSchema   Implicit schema for unqualified names.
     * @param bool                   $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<TableDeclaration> Filtered declarations.
     */
    public static function applyDrop(
        array $tables,
        QualifiedName $target,
        ?string $defaultSchema,
        bool $caseInsensitive,
    ): array {
        $result = [];
        foreach ($tables as $table) {
            if (!self::sameTarget($table->name, $target, $defaultSchema, $caseInsensitive)) {
                $result[] = $table;
            }
        }

        return $result;
    }

    /**
     * Applies column additions, drops, renames, redefinitions, default changes, and placements, and table renames to a matching table.
     *
     * The table's constraints follow: a renamed column is renamed in them, a dropped column leaves the primary key and
     * unique constraints, which go when no column is left, a check declared on a dropped column goes with it, the
     * constraints the effect drops by name go, and those it adds are added. The primary key is dropped or replaced as
     * the effect says, and the columns of the resulting key are marked as key columns that cannot be null. A foreign
     * key of any table that references the altered table follows its new name and its renamed columns.
     *
     * @param list<TableDeclaration> $tables          Current declared tables.
     * @param SchemaEffect           $effect          ALTER TABLE effect.
     * @param ?string                $defaultSchema   Implicit schema for unqualified names.
     * @param bool                   $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<TableDeclaration> Updated declarations.
     */
    public static function applyAlter(
        array $tables,
        SchemaEffect $effect,
        ?string $defaultSchema,
        bool $caseInsensitive,
    ): array {
        $result = [];
        foreach ($tables as $table) {
            $foreignKeys = ConstraintAlteration::referencesAltered($table, $effect, $defaultSchema, $caseInsensitive);
            if (!self::sameTarget($table->name, $effect->target, $defaultSchema, $caseInsensitive)) {
                $result[] = ConstraintAlteration::withForeignKeys($table, $foreignKeys);
                continue;
            }
            $renames = $effect->renamedColumns;
            $dropped = $effect->droppedConstraints;
            $primaryKey = ConstraintAlteration::alterPrimaryKey($table->primaryKey, $effect, $caseInsensitive);
            $columns = self::alterColumns($table->columns, $effect, $caseInsensitive);
            $uniques = ConstraintAlteration::withoutDroppedColumns(ConstraintAlteration::alterUniqueConstraints($table->uniqueConstraints, $renames, $caseInsensitive), $effect->droppedColumns, $caseInsensitive);
            $result[] = new TableDeclaration(
                $effect->renamedTo ?? $table->name,
                $table->kind,
                $primaryKey !== $table->primaryKey || $effect->redefinedColumns !== [] ? ConstraintAlteration::markPrimaryKey($columns, $primaryKey, $caseInsensitive) : $columns,
                $table->complete,
                $table->span,
                $table->implicitColumns,
                $primaryKey,
                [...ConstraintAlteration::withoutNamed($uniques, $dropped, $caseInsensitive), ...$effect->addedUniqueConstraints],
                [...ConstraintAlteration::withoutNamed(ConstraintAlteration::alterForeignKeys($foreignKeys, $renames, $caseInsensitive), $dropped, $caseInsensitive), ...$effect->addedForeignKeys],
                [...ConstraintAlteration::withoutNamed(ConstraintAlteration::alterCheckConstraints($table->checkConstraints, $effect, $caseInsensitive), $dropped, $caseInsensitive), ...$effect->addedCheckConstraints],
                $table->querySpan,
            );
        }

        return $result;
    }

    /**
     * Computes the updated column list after applying an ALTER TABLE effect.
     *
     * A redefined column takes its new declaration, a renamed one its new name, and a changed default applies to the
     * column it names before the statement. Added columns follow the existing ones, and the placements then move each
     * column they name in turn.
     *
     * @param list<ColumnDeclaration> $columns         Existing columns.
     * @param SchemaEffect            $effect          ALTER TABLE effect.
     * @param bool                    $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<ColumnDeclaration> Updated column declarations.
     */
    public static function alterColumns(array $columns, SchemaEffect $effect, bool $caseInsensitive): array
    {
        $updated = [];
        foreach ($columns as $column) {
            if (self::isDropped($column->name, $effect->droppedColumns, $caseInsensitive)) {
                continue;
            }
            $original = $column->name;
            $renamed = self::renamedColumn($column->name, $effect->renamedColumns, $caseInsensitive);
            $column = self::redefinedColumn($column->name, $effect->redefinedColumns, $caseInsensitive) ?? ($renamed !== null
                ? new ColumnDeclaration(
                    $renamed,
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
                )
                : $column);
            foreach ($effect->defaultChanges as $change) {
                $column = QualifiedName::equalPart($original, $change->column, $caseInsensitive) ? $change->applyTo($column) : $column;
            }
            $updated[] = $column;
        }
        foreach ($effect->addedColumns as $added) {
            $updated[] = $added;
        }

        return $effect->columnPositions === [] ? $updated : self::placeColumns($updated, $effect->columnPositions, $caseInsensitive);
    }

    /**
     * Moves each named column to the first position, or after the column it names, in turn.
     *
     * A placement that names a column the list lacks leaves the list as it is.
     *
     * @param list<ColumnDeclaration> $columns         Columns in their order.
     * @param array<array-key, ?string> $positions      Column name => the column it follows, or null for the first position; a numeric name is an integer key.
     * @param bool                    $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return list<ColumnDeclaration> Columns in their new order.
     */
    public static function placeColumns(array $columns, array $positions, bool $caseInsensitive): array
    {
        foreach ($positions as $name => $after) {
            $from = self::columnIndex($columns, (string) $name, $caseInsensitive);
            if ($from === null) {
                continue;
            }
            $moved = $columns[$from];
            $rest = $columns;
            array_splice($rest, $from, 1);
            $to = $after === null ? 0 : self::columnIndex($rest, $after, $caseInsensitive);
            if ($to === null) {
                continue;
            }
            array_splice($rest, $after === null ? 0 : $to + 1, 0, [$moved]);
            $columns = $rest;
        }

        return $columns;
    }

    /**
     * Answers the position of the named column in a column list, or null when the list lacks it.
     *
     * @param list<ColumnDeclaration> $columns         Columns.
     * @param string                  $name            Column name.
     * @param bool                    $caseInsensitive Whether identifier comparison ignores ASCII case.
     */
    public static function columnIndex(array $columns, string $name, bool $caseInsensitive): ?int
    {
        foreach ($columns as $index => $column) {
            if (QualifiedName::equalPart($column->name, $name, $caseInsensitive)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * Returns the new declaration of a redefined column, or null when the column is not redefined.
     *
     * @param string                           $name            Column name before the statement.
     * @param array<array-key, ColumnDeclaration> $redefinitions Column name before the statement => its new declaration; a numeric name is an integer key.
     * @param bool                             $caseInsensitive Whether identifier comparison ignores ASCII case.
     */
    public static function redefinedColumn(string $name, array $redefinitions, bool $caseInsensitive): ?ColumnDeclaration
    {
        foreach ($redefinitions as $from => $declaration) {
            if (QualifiedName::equalPart($name, (string) $from, $caseInsensitive)) {
                return $declaration;
            }
        }

        return null;
    }

    /**
     * Checks whether a column name appears in the dropped-columns list.
     *
     * @param string       $name            Column name to check.
     * @param list<string> $dropped         Dropped column names.
     * @param bool         $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return bool True when the column is dropped.
     */
    public static function isDropped(string $name, array $dropped, bool $caseInsensitive): bool
    {
        foreach ($dropped as $item) {
            if (QualifiedName::equalPart($name, $item, $caseInsensitive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the renamed column name if the column is renamed, or null otherwise.
     *
     * @param string                $name            Original column name.
     * @param array<string, string> $renames         Old-to-new column name map.
     * @param bool                  $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return ?string New column name or null.
     */
    public static function renamedColumn(string $name, array $renames, bool $caseInsensitive): ?string
    {
        foreach ($renames as $from => $to) {
            if (QualifiedName::equalPart($name, $from, $caseInsensitive)) {
                return $to;
            }
        }

        return null;
    }

    /**
     * Determines whether two relation names refer to the same catalog target.
     *
     * @param QualifiedName $left            First qualified name.
     * @param QualifiedName $right           Second qualified name.
     * @param ?string       $defaultSchema   Implicit schema for unqualified names.
     * @param bool          $caseInsensitive Whether identifier comparison ignores ASCII case.
     * @return bool True when both target the same relation.
     */
    public static function sameTarget(
        QualifiedName $left,
        QualifiedName $right,
        ?string $defaultSchema,
        bool $caseInsensitive,
    ): bool {
        if (!QualifiedName::equalPart($left->name, $right->name, $caseInsensitive)) {
            return false;
        }
        $leftSchema = $left->schema ?? $defaultSchema;
        $rightSchema = $right->schema ?? $defaultSchema;
        if ($leftSchema === null || $rightSchema === null) {
            return $leftSchema === $rightSchema;
        }

        return QualifiedName::equalPart($leftSchema, $rightSchema, $caseInsensitive);
    }
}
