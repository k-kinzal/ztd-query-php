<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder\Ddl;

use function array_map;
use function sprintf;

use SqlParser\Parser\Node;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Schema\CatalogReducer;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\StatementKind;

/**
 * Binds `ALTER TABLE` (`alter_table_stmt` in MySQL 8.0 and later, `alter` in 5.6 and 5.7) into one schema effect.
 *
 * The effect describes every item that changes the columns, the primary key or the named keys and constraints of
 * the table. When the table is declared, the columns the items name are bound: a column the statement modifies,
 * changes, alters, drops or renames is a column of the table before the statement, and a column named by `AFTER` or
 * by a key the statement adds is a column of the table after it, so it may be one the statement adds or renames. A
 * column the table lacks is reported with `UnknownColumn`, and a column the table would have twice with
 * `DuplicateColumn`, as MySQL rejects both (errors 1054, 1091, 1072 and 1060).
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class AlterTableBinder
{
    /**
     * Creates an `ALTER TABLE` binder backed by the shared statement analysis builder.
     *
     * @param StatementAnalysisBuilder $builder          Accumulator for schema effects, references and diagnostics.
     * @param ExprBinder               $exprBinder       Expression binder for functional key parts.
     * @param DdlBinder                $ddlBinder        DDL binder recording table lookups.
     * @param bool                     $backslashEscapes Whether backslash escapes are active in string literals.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly ExprBinder $exprBinder,
        private readonly DdlBinder $ddlBinder,
        private readonly bool $backslashEscapes = true,
    ) {
    }

    /**
     * Binds an `ALTER TABLE` statement and records its schema effect.
     */
    public function bind(Node $node, Scope $scope): void
    {
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent === null) {
            $this->builder->statementKind = StatementKind::Ddl;

            return;
        }
        $this->builder->statementKind = StatementKind::AlterTable;
        $target = NameCodec::qualifiedTableName($tableIdent);
        $this->ddlBinder->recordTableLookup($tableIdent, $target, $scope);
        $changes = new AlterTableChanges();
        $collector = new AlterItemCollector($this->backslashEscapes);
        foreach (DdlBinder::findAllDescendants($node, ['alter_list_item']) as $item) {
            $collector->collect($item, $changes);
        }
        $effect = $changes->effect(NameCodec::spanOf($node), $target);
        $declaration = $scope->catalog->resolve($target)->declaration;
        if ($declaration !== null) {
            $this->bindColumns($changes, $effect, $declaration, $scope);
        }
        foreach ($changes->addedKeys as $key) {
            $references = DdlBinder::findDescendant($key, ['references']);
            $referenced = $references !== null ? NameCodec::firstChild($references, ['table_ident']) : null;
            if ($referenced !== null) {
                $this->ddlBinder->recordTableLookup($referenced, NameCodec::qualifiedTableName($referenced), $scope, true);
            }
        }
        $this->builder->addSchemaEffect($effect);
    }

    /**
     * Binds the columns the items name against the declared table before and after the statement.
     */
    public function bindColumns(AlterTableChanges $changes, SchemaEffect $effect, TableDeclaration $declaration, Scope $scope): void
    {
        $keyBinder = new KeyColumnBinder($this->builder, $this->exprBinder);
        $table = $declaration->name->name;
        $before = new VisibleRelation($table, VisibleRelation::shapeOf($declaration), null, false, $declaration);
        foreach ($changes->existingColumns as [$name, $dropped]) {
            $message = $dropped ? "Can't DROP '%s'; check that column/key exists." : "Unknown column '%s' in '" . $table . "'.";
            $keyBinder->bindNamedColumn($name, AlterItemCollector::nameOf($name), $before, $scope->scopeId, $message);
        }
        $columns = CatalogReducer::alterColumns($declaration->columns, $effect, true);
        $altered = new TableDeclaration($declaration->name, $declaration->kind, $columns, $declaration->complete, $declaration->span);
        $after = new VisibleRelation($table, VisibleRelation::shapeOf($altered), null, false, $declaration);
        foreach ($changes->placements as $name) {
            $keyBinder->bindNamedColumn($name, NameCodec::ident($name), $after, $scope->scopeId, "Unknown column '%s' in '" . $table . "'.");
        }
        $afterScope = $scope->withRelation($after);
        foreach ($changes->addedKeys as $key) {
            $keyBinder->bindKeyParts($key, $afterScope);
        }
        $duplicate = NameCodec::firstDuplicate(array_map(static fn ($column): string => $column->name, $columns));
        if ($duplicate !== null) {
            $this->builder->addError(DiagnosticCode::DuplicateColumn, sprintf("Duplicate column name '%s'.", $duplicate), $effect->span);
        }
    }
}
