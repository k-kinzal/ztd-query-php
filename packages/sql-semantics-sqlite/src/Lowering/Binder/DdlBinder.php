<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\IndexDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;

/**
 * Binds SQLite DDL statements (`CREATE TABLE`, `CREATE VIEW`, `ALTER TABLE`, `DROP`, `CREATE INDEX`, `CREATE TRIGGER`, `CREATE VIRTUAL TABLE`).
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class DdlBinder
{
    /**
     * Binds a `CREATE TABLE` command (column list or `AS SELECT`).
     */
    public static function bindCreateTable(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::CreateTable;
        $header = NameCodec::childNode($cmd, 'create_table');
        $args = NameCodec::childNode($cmd, 'create_table_args');
        if ($header === null || $args === null) {
            return;
        }
        $nm = NameCodec::childNode($header, 'nm');
        $dbnm = NameCodec::childNode($header, 'dbnm');
        if ($nm === null || $dbnm === null) {
            return;
        }
        $qname = NameCodec::fromNmAndDbnm($nm, $dbnm);
        $temp = NameCodec::childNode($header, 'temp');
        $isTemp = $temp !== null && $temp->children !== [];
        if ($qname->schema === null) {
            $qname = new QualifiedName($isTemp ? 'temp' : $scope->catalog->defaultSchema, $qname->name);
        }
        $ifNotExists = NameCodec::childNode($header, 'ifnotexists')?->children !== [];
        $cmdSpan = NameCodec::spanOf($cmd);
        $select = NameCodec::childNode($args, 'select');
        if ($select !== null) {
            $selectSpan = NameCodec::spanOf($select);
            $shape = SelectBinder::bindSelect($select, $scope, $builder, $sql);
            $decl = self::declarationFromShape($qname, $isTemp ? RelationKind::TemporaryTable : RelationKind::BaseTable, $shape, true, $cmdSpan, $selectSpan);
            $builder->addSchemaEffect(new SchemaEffect($cmdSpan, SchemaEffectKind::CreateTable, $qname, $decl, $ifNotExists));

            return;
        }
        $decl = TableDefinitionBinder::buildTableDeclaration($qname, $isTemp ? RelationKind::TemporaryTable : RelationKind::BaseTable, $args, $scope, $builder, $sql, $cmdSpan);
        $builder->addSchemaEffect(new SchemaEffect($cmdSpan, SchemaEffectKind::CreateTable, $qname, $decl, $ifNotExists));
    }

    /**
     * Binds a `CREATE VIEW` command and emits a `CreateView` schema effect.
     */
    public static function bindCreateView(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::CreateView;
        $nm = NameCodec::childNode($cmd, 'nm');
        $dbnm = NameCodec::childNode($cmd, 'dbnm');
        $select = NameCodec::childNode($cmd, 'select');
        if ($nm === null || $dbnm === null || $select === null) {
            return;
        }
        $qname = NameCodec::fromNmAndDbnm($nm, $dbnm);
        $isTemp = NameCodec::childNode($cmd, 'temp')?->children !== [];
        if ($qname->schema === null) {
            $qname = new QualifiedName($isTemp ? 'temp' : $scope->catalog->defaultSchema, $qname->name);
        }
        $ifNotExists = NameCodec::childNode($cmd, 'ifnotexists')?->children !== [];
        $selectSpan = NameCodec::spanOf($select);
        $viewScopeId = $builder->openScope($scope->id, QueryScopeKind::ViewBody, $selectSpan);
        $shape = SelectBinder::bindSelect($select, $scope->child($viewScopeId), $builder, $sql);
        $aliases = CteBinder::extractEidListNames(NameCodec::childNode($cmd, 'eidlist_opt'));
        $shape = CteBinder::applyColumnAliases($shape, $aliases, NameCodec::spanOf($nm), $builder, "VIEW '{$qname->toString()}'");
        $cmdSpan = NameCodec::spanOf($cmd);
        $decl = self::declarationFromShape($qname, RelationKind::View, $shape, false, $cmdSpan, $selectSpan);
        $builder->addSchemaEffect(new SchemaEffect($cmdSpan, SchemaEffectKind::CreateView, $qname, $decl, $ifNotExists));
    }

    /**
     * Binds an `ALTER TABLE` command (RENAME TABLE, ADD COLUMN, DROP COLUMN, RENAME COLUMN).
     */
    public static function bindAlterTable(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql = ''): void
    {
        $builder->statementKind = StatementKind::AlterTable;
        $full = NameCodec::childNode($cmd, 'fullname');
        if ($full === null) {
            $addFull = NameCodec::childNode($cmd, 'add_column_fullname');
            $full = $addFull !== null ? NameCodec::childNode($addFull, 'fullname') : null;
        }
        if ($full === null) {
            return;
        }
        $qname = NameCodec::fromFullname($full);
        $span = NameCodec::spanOf($cmd);
        self::recordObjectRef($qname, NameCodec::spanOf($full), $scope, $builder);
        if (NameCodec::hasToken($cmd, 'ADD')) {
            $colName = NameCodec::childNode($cmd, 'columnname');
            $cargList = NameCodec::childNode($cmd, 'carglist');
            $added = $colName !== null ? [TableDefinitionBinder::extractSingleColumn($colName, $cargList, [], $sql)] : [];
            $constraints = $added !== [] ? TableConstraintBinder::extractInlineConstraints($added[0]->name, $cargList, $sql) : ['unique' => [], 'foreignKeys' => [], 'checks' => [], 'earlierDeferral' => null];
            $builder->addSchemaEffect(new SchemaEffect(
                $span,
                SchemaEffectKind::AlterTable,
                $qname,
                addedColumns: $added,
                addedUniqueConstraints: $constraints['unique'],
                addedForeignKeys: $constraints['foreignKeys'],
                addedCheckConstraints: $constraints['checks'],
            ));

            return;
        }
        $nms = NameCodec::childNodes($cmd, 'nm');
        if (NameCodec::hasToken($cmd, 'DROP') && isset($nms[0])) {
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::AlterTable, $qname, droppedColumns: [NameCodec::extractName($nms[0])]));

            return;
        }
        if (count($nms) >= 2) {
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::AlterTable, $qname, renamedColumns: [NameCodec::extractName($nms[0]) => NameCodec::extractName($nms[1])]));

            return;
        }
        if (isset($nms[0])) {
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::AlterTable, $qname, renamedTo: new QualifiedName($qname->schema, NameCodec::requiredName($nms[0]))));
        }
    }

    /**
     * Binds `DROP TABLE`, `DROP VIEW`, `DROP INDEX`, or `DROP TRIGGER`.
     */
    public static function bindDrop(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $full = NameCodec::childNode($cmd, 'fullname');
        if ($full === null) {
            return;
        }
        $qname = NameCodec::fromFullname($full);
        $ifExists = NameCodec::childNode($cmd, 'ifexists')?->children !== [];
        $span = NameCodec::spanOf($cmd);
        if (NameCodec::hasToken($cmd, 'TABLE')) {
            $builder->statementKind = StatementKind::DropTable;
            self::recordObjectRef($qname, NameCodec::spanOf($full), $scope, $builder);
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::DropTable, $qname, conditional: $ifExists));

            return;
        }
        if (NameCodec::hasToken($cmd, 'VIEW')) {
            $builder->statementKind = StatementKind::DropView;
            self::recordObjectRef($qname, NameCodec::spanOf($full), $scope, $builder);
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::DropView, $qname, conditional: $ifExists));

            return;
        }
        if (NameCodec::hasToken($cmd, 'INDEX')) {
            $builder->statementKind = StatementKind::DropIndex;
            $builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::DropIndex, $qname, conditional: $ifExists));

            return;
        }
        $builder->statementKind = StatementKind::ObjectCommand;
    }

    /**
     * Binds a `CREATE INDEX` command and its indexed expressions / partial index predicate.
     */
    public static function bindCreateIndex(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::CreateIndex;
        $nms = NameCodec::childNodes($cmd, 'nm');
        $dbnm = NameCodec::childNode($cmd, 'dbnm');
        if (count($nms) < 2 || $dbnm === null) {
            return;
        }
        $idxName = NameCodec::fromNmAndDbnm($nms[0], $dbnm);
        $tableQName = new QualifiedName($idxName->schema, NameCodec::requiredName($nms[1]));
        $rel = FromBinder::resolveRelation($tableQName, null, NameCodec::spanOf($nms[1]), $scope, $builder, false);
        $idxScope = $scope->withRelation($rel);
        $sortList = NameCodec::childNode($cmd, 'sortlist');
        if ($sortList !== null) {
            ExprClauseBinder::bindSortList($sortList, $idxScope, $builder, $sql);
        }
        $whereExpr = null;
        $whereSpan = null;
        $where = NameCodec::childNode($cmd, 'where_opt');
        if ($where !== null) {
            $expr = NameCodec::childNode($where, 'expr');
            if ($expr !== null) {
                ExprBinder::bindExpr($expr, $idxScope, $builder, $sql);
                $whereSpan = NameCodec::spanOf($expr);
                $whereExpr = $whereSpan->slice($sql);
            }
        }
        $uniqueNode = NameCodec::childNode($cmd, 'uniqueflag');
        $unique = $uniqueNode !== null && NameCodec::hasToken($uniqueNode, 'UNIQUE');
        $idxCols = $sortList !== null ? TableConstraintBinder::extractSortListNames($sortList, $sql) : [];
        $cmdSpan = NameCodec::spanOf($cmd);
        $indexDecl = new IndexDeclaration($idxName, $tableQName, $idxCols, $unique, $whereExpr, $whereSpan, $cmdSpan);
        $ifNotExists = NameCodec::childNode($cmd, 'ifnotexists')?->children !== [];
        $builder->addSchemaEffect(new SchemaEffect($cmdSpan, SchemaEffectKind::CreateIndex, $idxName, conditional: $ifNotExists, index: $indexDecl));
    }

    /**
     * Binds a `CREATE TRIGGER` command including target table, `WHEN` expression, and trigger body statements.
     */
    public static function bindCreateTrigger(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder, string $sql): void
    {
        $builder->statementKind = StatementKind::Ddl;
        $decl = NameCodec::childNode($cmd, 'trigger_decl');
        $triggerScope = $scope;
        if ($decl !== null) {
            $full = NameCodec::childNode($decl, 'fullname');
            if ($full !== null) {
                $rel = FromBinder::resolveRelation(NameCodec::fromFullname($full), null, NameCodec::spanOf($full), $scope, $builder, false);
                $triggerScope = $triggerScope
                    ->withRelation(new VisibleRelation('NEW', $rel->shape, null, false, $rel->tableDecl))
                    ->withRelation(new VisibleRelation('OLD', $rel->shape, null, false, $rel->tableDecl));
            }
            $when = NameCodec::childNode($decl, 'when_clause');
            if ($when !== null) {
                $whenExpr = NameCodec::childNode($when, 'expr');
                if ($whenExpr !== null) {
                    ExprBinder::bindExpr($whenExpr, $triggerScope, $builder, $sql);
                }
            }
        }
        $cmdList = NameCodec::childNode($cmd, 'trigger_cmd_list');
        if ($cmdList !== null) {
            foreach ($cmdList->find('select') as $sub) {
                SelectBinder::bindSelect($sub, $triggerScope->child(), $builder, $sql);
            }
        }
    }

    /**
     * Binds a `CREATE VIRTUAL TABLE` command as an incomplete table declaration.
     */
    public static function bindCreateVtab(Node $cmd, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $builder->statementKind = StatementKind::CreateTable;
        $vtab = NameCodec::childNode($cmd, 'create_vtab');
        if ($vtab === null) {
            return;
        }
        $nms = NameCodec::childNodes($vtab, 'nm');
        $dbnm = NameCodec::childNode($vtab, 'dbnm');
        if ($nms === [] || $dbnm === null) {
            return;
        }
        $qname = NameCodec::fromNmAndDbnm($nms[0], $dbnm);
        if ($qname->schema === null) {
            $qname = new QualifiedName($scope->catalog->defaultSchema, $qname->name);
        }
        $ifNotExists = NameCodec::childNode($vtab, 'ifnotexists')?->children !== [];
        $cmdSpan = NameCodec::spanOf($cmd);
        $decl = new TableDeclaration($qname, RelationKind::VirtualTable, [], false, $cmdSpan);
        $builder->addSchemaEffect(new SchemaEffect($cmdSpan, SchemaEffectKind::CreateTable, $qname, $decl, $ifNotExists));
    }

    /**
     * Converts a query `RowShape` into a `TableDeclaration` (for `CREATE VIEW` and `CREATE TABLE AS SELECT`).
     */
    public static function declarationFromShape(
        QualifiedName $qname,
        RelationKind $kind,
        RowShape $shape,
        bool $withRowid,
        ?Span $span = null,
        ?Span $querySpan = null,
    ): TableDeclaration {
        $cols = [];
        foreach ($shape->fields as $i => $field) {
            $cols[] = new ColumnDeclaration(NameCodec::nonEmptyName($field->name ?? 'column' . ($i + 1)), $field->type, $field->nullability, span: $field->span);
        }
        $implicit = $withRowid ? TableDefinitionBinder::buildImplicitColumns($cols, false) : [];

        return new TableDeclaration($qname, $kind, $cols, $shape->complete, $span, $implicit, querySpan: $querySpan);
    }

    /**
     * Records a non-diagnostic object reference (for ALTER/DROP/REFERENCES) against the catalog.
     */
    public static function recordObjectRef(QualifiedName $qname, Span $span, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $lookup = SchemaTables::resolve($scope->catalog, $qname);
        if ($lookup->kind === TableResolutionKind::Declared && $lookup->declaration !== null) {
            $builder->addTable(new TableReference($span, $qname, null, TableResolutionKind::Declared, $lookup->declaration, null, false, $scope->id));

            return;
        }
        $kind = $scope->catalog->complete ? TableResolutionKind::Missing : TableResolutionKind::Undeclared;
        $builder->addTable(new TableReference($span, $qname, null, $kind, scopeId: $scope->id));
    }
}
