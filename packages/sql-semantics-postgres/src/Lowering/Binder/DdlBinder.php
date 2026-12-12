<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;

/**
 * Binds PostgreSQL DDL statements (`CREATE TABLE`, `CREATE VIEW`, `ALTER TABLE`, `RENAME`, `DROP`, `CREATE INDEX`).
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class DdlBinder
{
    /**
     * Binds a PostgreSQL `CreateStmt` (`CREATE [TEMP] TABLE ...`).
     */
    public static function bindCreateTable(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql = ''): void
    {
        $builder->statementKind = StatementKind::CreateTable;
        $qnameNode = NameCodec::childNode($stmt, 'qualified_name');
        if ($qnameNode === null) {
            return;
        }
        $qname = NameCodec::qualifiedName($qnameNode);
        $span = NameCodec::spanOf($stmt);
        $optTemp = NameCodec::childNode($stmt, 'OptTemp');
        $isTemp = $optTemp !== null && (NameCodec::containsToken($optTemp, 'TEMP') || NameCodec::containsToken($optTemp, 'TEMPORARY'));
        $conditional = NameCodec::hasToken($stmt, 'IF_P');
        $def = TableDefinitionBinder::extractDefinition($stmt, $sql);
        $kind = $isTemp ? RelationKind::TemporaryTable : RelationKind::BaseTable;
        $sources = self::columnSources($stmt);
        foreach ($sources as $source) {
            $sourceName = NameCodec::qualifiedName($source);
            $sourceSpan = NameCodec::spanOf($source);
            self::recordObjectRef($sourceName, $sourceSpan, $scope, $builder);
            if ($scope->catalog->resolve($sourceName)->kind === TableResolutionKind::Missing) {
                $builder->addError(DiagnosticCode::UnknownTable, 'Relation "' . $sourceName->toString() . '" does not exist', $sourceSpan);
            }
        }
        $decl = new TableDeclaration(
            $qname,
            $kind,
            $def['columns'],
            $sources === [],
            $span,
            TypeMapper::SYSTEM_COLUMNS,
            $def['primaryKey'],
            $def['uniques'],
            $def['foreignKeys'],
            $def['checks'],
        );
        self::checkDuplicateColumns($decl->columns, $span, $builder);
        if ($sources === []) {
            self::checkKeyColumns($decl, $span, $builder);
        }
        TableDefinitionBinder::bindTableExpressions($stmt, $decl, $scope, $builder, $sql);
        $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::CreateTable, $qname, $decl, $conditional));
    }

    /**
     * Lists the tables a `CreateStmt` takes columns from: the sources of `LIKE`,
     * the parent of `PARTITION OF` and the parents of `INHERITS`.
     *
     * @return list<Node> Their `qualified_name` nodes, in text order
     */
    public static function columnSources(Node $stmt): array
    {
        $sources = [];
        foreach ($stmt->find('TableLikeClause') as $like) {
            $name = NameCodec::childNode($like, 'qualified_name');
            if ($name !== null) {
                $sources[] = $name;
            }
        }
        $names = NameCodec::childNodes($stmt, 'qualified_name');
        if (isset($names[1])) {
            $sources[] = $names[1];
        }
        $inherit = NameCodec::childNode($stmt, 'OptInherit');
        if ($inherit !== null) {
            array_push($sources, ...$inherit->find('qualified_name'));
        }
        usort($sources, static fn (Node $left, Node $right): int => NameCodec::spanOf($left)->start <=> NameCodec::spanOf($right)->start);

        return $sources;
    }

    /**
     * Binds a PostgreSQL `CreateAsStmt` (`CREATE TABLE ... AS SELECT ...`).
     */
    public static function bindCreateTableAs(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::CreateTable;
        $target = NameCodec::childNode($stmt, 'create_as_target');
        $qnameNode = $target !== null ? NameCodec::childNode($target, 'qualified_name') : null;
        if ($target === null || $qnameNode === null) {
            return;
        }
        $qname = NameCodec::qualifiedName($qnameNode);
        $span = NameCodec::spanOf($stmt);
        $select = NameCodec::childNode($stmt, 'SelectStmt');
        $querySpan = $select !== null ? NameCodec::spanOf($select) : null;
        $bodyScope = $select !== null ? $scope->withScopeId($builder->openScope(QueryScopeKind::ViewBody, $scope->scopeId, $querySpan ?? $span)) : $scope;
        $shape = $select !== null ? SelectBinder::bindSelect($select, $bodyScope, $builder, $sql) : new RowShape([], false);
        $columns = self::columnsFromShape($shape, $target);
        self::checkDuplicateColumns($columns, $span, $builder);
        $optTemp = NameCodec::childNode($stmt, 'OptTemp');
        $isTemp = $optTemp !== null && (NameCodec::containsToken($optTemp, 'TEMP') || NameCodec::containsToken($optTemp, 'TEMPORARY'));
        $kind = $isTemp ? RelationKind::TemporaryTable : RelationKind::BaseTable;
        $decl = new TableDeclaration($qname, $kind, $columns, $shape->complete, $span, TypeMapper::SYSTEM_COLUMNS, [], [], [], [], $querySpan);
        $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::CreateTable, $qname, $decl, NameCodec::hasToken($stmt, 'IF_P')));
    }

    /**
     * Binds a PostgreSQL `ViewStmt` (`CREATE VIEW`) or `CreateMatViewStmt` (`CREATE MATERIALIZED VIEW`).
     */
    public static function bindCreateView(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql, bool $materialized): void
    {
        $builder->statementKind = StatementKind::CreateView;
        $qnameNode = NameCodec::childNode($stmt, 'qualified_name') ?? ($stmt->find('qualified_name')[0] ?? null);
        if ($qnameNode === null) {
            return;
        }
        $qname = NameCodec::qualifiedName($qnameNode);
        $span = NameCodec::spanOf($stmt);
        $select = NameCodec::childNode($stmt, 'SelectStmt');
        $querySpan = $select !== null ? NameCodec::spanOf($select) : null;
        $bodyScope = $select !== null ? $scope->withScopeId($builder->openScope(QueryScopeKind::ViewBody, $scope->scopeId, $querySpan ?? $span)) : $scope;
        $shape = $select !== null ? SelectBinder::bindSelect($select, $bodyScope, $builder, $sql) : new RowShape([], false);
        $columns = self::columnsFromShape($shape, NameCodec::childNode($stmt, 'create_mv_target') ?? $stmt);
        self::checkDuplicateColumns($columns, $span, $builder);
        $kind = $materialized ? RelationKind::MaterializedView : RelationKind::View;
        $implicit = $materialized ? TypeMapper::SYSTEM_COLUMNS : [];
        $decl = new TableDeclaration($qname, $kind, $columns, $shape->complete, $span, $implicit, [], [], [], [], $querySpan);
        $conditional = NameCodec::hasToken($stmt, 'IF_P') || NameCodec::hasToken($stmt, 'REPLACE');
        $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::CreateView, $qname, $decl, $conditional));
    }

    /**
     * Binds a PostgreSQL `AlterTableStmt` (`ALTER TABLE ... ADD COLUMN / DROP COLUMN`).
     */
    public static function bindAlterTable(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $builder->statementKind = StatementKind::AlterTable;
        $relExpr = NameCodec::childNode($stmt, 'relation_expr');
        if ($relExpr === null) {
            return;
        }
        $qname = NameCodec::qualifiedName($relExpr);
        $span = NameCodec::spanOf($stmt);
        self::recordObjectRef($qname, NameCodec::spanOf($relExpr), $scope, $builder);
        $added = [];
        $dropped = [];
        foreach ($stmt->find('alter_table_cmd') as $cmd) {
            if (NameCodec::hasToken($cmd, 'ADD_P')) {
                $colDef = NameCodec::childNode($cmd, 'columnDef');
                if ($colDef !== null) {
                    $col = TableDefinitionBinder::extractColumnDef($colDef);
                    if ($col !== null) {
                        $added[] = $col;
                    }
                }
            } elseif (NameCodec::hasToken($cmd, 'DROP')) {
                $colId = NameCodec::childNode($cmd, 'ColId');
                if ($colId !== null) {
                    $dropped[] = NameCodec::extractName($colId);
                }
            }
        }
        $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::AlterTable, $qname, null, NameCodec::hasToken($stmt, 'IF_P'), null, $added, $dropped));
    }

    /**
     * Binds a PostgreSQL `RenameStmt` (`ALTER TABLE ... RENAME TO ...`, `RENAME COLUMN ... TO ...`, or `RENAME CONSTRAINT ...`).
     */
    public static function bindRename(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $builder->statementKind = StatementKind::AlterTable;
        $relExpr = NameCodec::childNode($stmt, 'relation_expr');
        if ($relExpr === null) {
            $builder->statementKind = StatementKind::Ddl;

            return;
        }
        $qname = NameCodec::qualifiedName($relExpr);
        $span = NameCodec::spanOf($stmt);
        self::recordObjectRef($qname, NameCodec::spanOf($relExpr), $scope, $builder);
        $names = NameCodec::childNodes($stmt, 'name');
        $conditional = NameCodec::hasToken($stmt, 'IF_P');
        if (NameCodec::hasToken($stmt, 'CONSTRAINT') || NameCodec::hasToken($stmt, 'TRIGGER') || NameCodec::hasToken($stmt, 'RULE')) {
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::AlterTable, $qname, null, $conditional));

            return;
        }
        if (NameCodec::childNode($stmt, 'opt_column') !== null && count($names) >= 2) {
            $oldCol = NameCodec::extractName($names[0]);
            $newCol = NameCodec::extractName($names[1]);
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::AlterTable, $qname, null, $conditional, null, [], [], [$oldCol => $newCol]));

            return;
        }
        if (count($names) === 1) {
            $renamedTo = new QualifiedName($qname->schema, NameCodec::extractName($names[0]));
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::AlterTable, $qname, null, $conditional, $renamedTo));
        }
    }

    /**
     * Binds a PostgreSQL `DropStmt` (`DROP TABLE / VIEW / MATERIALIZED VIEW / INDEX`, or generic DDL for other objects).
     */
    public static function bindDrop(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $objType = NameCodec::childNode($stmt, 'object_type_any_name');
        $isTable = $objType !== null && NameCodec::containsToken($objType, 'TABLE');
        $isView = $objType !== null && NameCodec::containsToken($objType, 'VIEW');
        $isIndex = $objType !== null && NameCodec::containsToken($objType, 'INDEX');
        if (!$isTable && !$isView && !$isIndex) {
            $builder->statementKind = StatementKind::Ddl;

            return;
        }
        $builder->statementKind = $isView ? StatementKind::DropView : ($isIndex ? StatementKind::DropIndex : StatementKind::DropTable);
        $effectKind = $isView ? SchemaEffectKind::DropView : ($isIndex ? SchemaEffectKind::DropIndex : SchemaEffectKind::DropTable);
        $conditional = NameCodec::hasToken($stmt, 'IF_P');
        $list = NameCodec::childNode($stmt, 'any_name_list');
        if ($list === null) {
            return;
        }
        foreach ($list->find('any_name') as $nameNode) {
            $qname = NameCodec::qualifiedName($nameNode);
            $span = NameCodec::spanOf($nameNode);
            if (!$isIndex) {
                self::recordObjectRef($qname, $span, $scope, $builder);
            }
            $builder->addSchemaEffect(new SchemaEffect($span, $effectKind, $qname, null, $conditional));
        }
    }

    /**
     * Binds a PostgreSQL `IndexStmt` (`CREATE [UNIQUE] INDEX ... ON table (...)`).
     */
    public static function bindCreateIndex(Node $stmt, Scope $scope, StatementAnalysisBuilder $builder, string $sql = ''): void
    {
        $builder->statementKind = StatementKind::CreateIndex;
        $relExpr = NameCodec::childNode($stmt, 'relation_expr');
        if ($relExpr === null) {
            return;
        }
        $qname = NameCodec::qualifiedName($relExpr);
        $span = NameCodec::spanOf($stmt);
        self::recordObjectRef($qname, NameCodec::spanOf($relExpr), $scope, $builder);
        $index = TableConstraintBinder::extractIndex($stmt, $qname, $sql);
        $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::CreateIndex, $qname, null, NameCodec::hasToken($stmt, 'IF_P'), null, [], [], [], $index));
    }

    /**
     * Reports a column that a created table, view, or materialized view would declare twice; PostgreSQL rejects it
     * ("column ... specified more than once").
     *
     * @param list<ColumnDeclaration> $columns
     */
    public static function checkDuplicateColumns(array $columns, Span $span, StatementAnalysisBuilder $builder): void
    {
        $names = [];
        foreach ($columns as $column) {
            $names[] = $column->name;
        }
        $duplicate = NameCodec::firstDuplicate($names);
        if ($duplicate !== null) {
            $builder->addError(DiagnosticCode::DuplicateColumn, 'Column "' . $duplicate . '" specified more than once', $span);
        }
    }

    /**
     * Reports a column a primary key, a unique constraint or a foreign key names that the table does not
     * declare, as PostgreSQL refuses it ("column ... named in key does not exist"). Only a table that
     * takes no columns from another table is checked.
     */
    public static function checkKeyColumns(TableDeclaration $declaration, Span $span, StatementAnalysisBuilder $builder): void
    {
        $declared = [];
        foreach ($declaration->columns as $column) {
            $declared[$column->name] = true;
        }
        $named = $declaration->primaryKey;
        foreach ($declaration->uniqueConstraints as $unique) {
            array_push($named, ...$unique->columns);
        }
        foreach ($declaration->foreignKeys as $foreignKey) {
            array_push($named, ...$foreignKey->columns);
        }
        foreach ($named as $column) {
            if (!isset($declared[$column])) {
                $builder->addError(DiagnosticCode::UnknownColumn, 'Column "' . $column . '" named in key does not exist', $span);

                return;
            }
        }
    }

    /**
     * Records a non-write table/view object reference against the schema catalog.
     */
    public static function recordObjectRef(QualifiedName $qname, Span $span, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $lookup = $scope->catalog->resolve($qname);
        $builder->addTable(new TableReference($span, $qname, null, $lookup->kind, $lookup->declaration, null, false));
    }

    /**
     * Converts a query `RowShape` into `ColumnDeclaration`s, applying any explicit `opt_column_list` aliases on `$owner`.
     *
     * @return list<ColumnDeclaration>
     */
    public static function columnsFromShape(RowShape $shape, Node $owner): array
    {
        $colAliases = [];
        $opt = NameCodec::childNode($owner, 'opt_column_list');
        if ($opt !== null) {
            foreach ($opt->find('ColId') as $id) {
                $colAliases[] = NameCodec::extractName($id);
            }
        }
        $columns = [];
        $count = count($shape->fields);
        for ($i = 0; $i < $count; ++$i) {
            $f = $shape->fields[$i];
            $name = $colAliases[$i] ?? ($f->name ?? ('column' . ($i + 1)));
            $columns[] = new ColumnDeclaration($name, $f->type, $f->nullability, false, false, false, $f->span);
        }

        return $columns;
    }
}
