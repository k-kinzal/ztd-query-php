<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function count;
use function in_array;
use function sprintf;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\KeyColumnBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\StatementKind;

/**
 * Binds MySQL DDL statements (`CREATE TABLE`, `CREATE VIEW`, `ALTER TABLE`, `DROP`, `CREATE INDEX`, `RENAME`, `TRUNCATE`).
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class DdlBinder
{
    /**
     * Creates a DDL binder backed by the shared statement analysis builder and query binder.
     *
     * @param StatementAnalysisBuilder $builder          Accumulator for schema effects and table references.
     * @param SelectBinder             $selectBinder     Query binder for CREATE VIEW and CREATE TABLE AS SELECT.
     * @param bool                     $backslashEscapes Whether backslash escapes are active in string literals.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly SelectBinder $selectBinder,
        private readonly bool $backslashEscapes = true,
    ) {
    }

    /**
     * Binds a `create_table_stmt` (MySQL 8.0+) or legacy `create` statement (`CREATE TABLE` / `CREATE VIEW` / `CREATE INDEX`).
     */
    public function bindCreate(Node $node, Scope $scope): void
    {
        $viewTail = self::findDescendant($node, ['view_tail']);
        if ($viewTail !== null) {
            $this->bindCreateView($viewTail, $node, $scope);

            return;
        }
        if ($node->name === 'create_table_stmt' || NameCodec::hasKeyword($node, 'TABLE')) {
            $this->bindCreateTable($node, $scope);

            return;
        }
        if ($node->name === 'create_index_stmt' || NameCodec::hasKeyword($node, 'INDEX')) {
            $this->bindCreateIndex($node, $scope);

            return;
        }
        $this->builder->statementKind = StatementKind::Ddl;
    }

    /**
     * Binds a `CREATE [TEMPORARY] TABLE` statement (column list, `AS SELECT`, or `LIKE other_table`).
     */
    public function bindCreateTable(Node $node, Scope $scope): void
    {
        $this->builder->statementKind = StatementKind::CreateTable;
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent === null) {
            return;
        }
        $qname = NameCodec::qualifiedTableName($tableIdent);
        $span = NameCodec::spanOf($node);
        $kind = NameCodec::hasKeyword($node, 'TEMPORARY') ? RelationKind::TemporaryTable : RelationKind::BaseTable;
        $conditional = NameCodec::hasKeyword($node, 'EXISTS');
        $queryNode = self::findDescendant($node, ['query_expression', 'select_init']);
        $querySpan = $queryNode !== null ? NameCodec::spanOf($queryNode) : null;
        $decl = TableDefinitionBinder::buildTableDeclaration($node, $qname, $kind, $span, true, $querySpan, $this->backslashEscapes);
        $this->checkDuplicateDeclaredColumns($decl, $span);
        $this->bindTableExpressions($node, $decl, $scope);
        if ($queryNode !== null) {
            $shape = $this->selectBinder->bindQuery($queryNode, $scope);
            if ($decl->columns === [] && $shape !== null) {
                $decl = TableDefinitionBinder::fromRowShape($qname, $kind, $shape, [], $span, $querySpan);
                $this->checkDuplicateDeclaredColumns($decl, $span);
                $this->builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::CreateTable, $qname, $decl, $conditional));

                return;
            }
        }
        if ($decl->columns === [] && NameCodec::hasKeyword($node, 'LIKE')) {
            $allTableIdents = self::findAllDescendants($node, ['table_ident']);
            if (count($allTableIdents) >= 2) {
                $likeName = NameCodec::qualifiedTableName($allTableIdents[1]);
                $likeLookup = $scope->catalog->resolve($likeName);
                $this->builder->addTable(new TableReference(NameCodec::spanOf($allTableIdents[1]), $likeName, null, $likeLookup->kind, $likeLookup->declaration, null, false, $scope->scopeId));
                if ($likeLookup->declaration !== null) {
                    $like = $likeLookup->declaration;
                    $decl = new TableDeclaration($qname, $kind, $like->columns, $like->complete, $span, $like->implicitColumns, $like->primaryKey, $like->uniqueConstraints, $like->foreignKeys, $like->checkConstraints);
                }
            }
        }
        if ($decl->columns === [] && $queryNode !== null) {
            $decl = new TableDeclaration($qname, $kind, [], false, $span, [], [], [], [], [], $querySpan);
        }
        $this->builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::CreateTable, $qname, $decl, $conditional));
    }

    /**
     * Reports a column a created table or view would declare twice; MySQL rejects it with error 1060 ("Duplicate column name").
     */
    public function checkDuplicateDeclaredColumns(TableDeclaration $decl, Span $span): void
    {
        $names = [];
        foreach ($decl->columns as $column) {
            $names[] = $column->name;
        }
        $duplicate = NameCodec::firstDuplicate($names);
        if ($duplicate !== null) {
            $this->builder->addError(DiagnosticCode::DuplicateColumn, sprintf("Duplicate column name '%s'.", $duplicate), $span);
        }
    }

    /**
     * Binds what a `CREATE TABLE` body refers to.
     *
     * Generated-column expressions and the `CHECK` constraints MySQL 8.0.16 and later enforce name columns of the
     * table being created and are bound against it; MySQL 5.6 and 5.7 parse `CHECK` and ignore it, and their
     * grammars place it outside `column_attribute` and `table_constraint_def`, so it is left unbound there. The
     * table named by each `REFERENCES` is recorded without a diagnostic: whether a missing one is an error depends
     * on the session's `foreign_key_checks`. The columns of each key and foreign key name columns of the table; they
     * are left unchecked when a query (`CREATE TABLE ... AS SELECT`) supplies more columns.
     */
    public function bindTableExpressions(Node $node, TableDeclaration $decl, Scope $scope): void
    {
        if ($decl->columns === []) {
            return;
        }
        $selfScope = $scope->withRelation(new VisibleRelation($decl->name->name, VisibleRelation::shapeOf($decl), null, false, $decl));
        $exprBinder = $this->selectBinder->exprBinder();
        foreach (self::findAllDescendants($node, ['column_attribute', 'table_constraint_def']) as $owner) {
            $check = NameCodec::firstChild($owner, ['check_constraint']);
            $expr = $check !== null ? NameCodec::firstChild($check, ['expr']) : null;
            if ($expr !== null) {
                $exprBinder->bind($expr, $selfScope);
            }
        }
        foreach (self::findAllDescendants($node, ['field_def']) as $fieldDef) {
            $expr = NameCodec::firstChild(NameCodec::firstChild($fieldDef, ['generated_column_func']) ?? $fieldDef, ['expr']);
            if ($expr !== null) {
                $exprBinder->bind($expr, $selfScope);
            }
        }
        if (self::findDescendant($node, ['query_expression', 'select_init']) === null) {
            $keyBinder = new KeyColumnBinder($this->builder, $exprBinder);
            foreach (self::findAllDescendants($node, ['table_constraint_def', 'key_def']) as $constraint) {
                $keyBinder->bindKeyParts($constraint, $selfScope);
            }
        }
        $catalog = $scope->catalog->resolve($decl->name)->declaration === null ? $scope->catalog->with($decl) : $scope->catalog;
        $catalogScope = new Scope($catalog, $scope->ctes, [], null, $scope->scopeId, $scope->derivedIgnoresDatabase);
        foreach (self::findAllDescendants($node, ['references']) as $references) {
            $tableIdent = NameCodec::firstChild($references, ['table_ident']);
            if ($tableIdent !== null) {
                $this->recordTableLookup($tableIdent, NameCodec::qualifiedTableName($tableIdent), $catalogScope, true);
            }
        }
    }

    /**
     * Binds a `CREATE [OR REPLACE] VIEW` statement from its `view_tail` node.
     */
    public function bindCreateView(Node $viewTail, Node $stmtNode, Scope $scope): void
    {
        $this->builder->statementKind = StatementKind::CreateView;
        $tableIdent = NameCodec::firstChild($viewTail, ['table_ident']);
        if ($tableIdent === null) {
            return;
        }
        $qname = NameCodec::qualifiedTableName($tableIdent);
        $span = NameCodec::spanOf($stmtNode);
        $colAliases = $this->selectBinder->cteBinder()->extractDerivedColumns($viewTail);
        $queryBlock = NameCodec::firstChild($viewTail, ['view_query_block', 'view_select', 'select_init', 'query_expression']);
        $querySpan = $queryBlock !== null ? NameCodec::spanOf($queryBlock) : null;
        $shape = $queryBlock !== null ? $this->selectBinder->bindQuery($queryBlock, $scope) : null;
        $decl = $shape !== null
            ? TableDefinitionBinder::fromRowShape($qname, RelationKind::View, $shape, $colAliases, $span, $querySpan)
            : new TableDeclaration($qname, RelationKind::View, [], false, $span, [], [], [], [], [], $querySpan);
        $this->checkDuplicateDeclaredColumns($decl, $span);
        $this->builder->addSchemaEffect(new SchemaEffect($span, SchemaEffectKind::CreateView, $qname, $decl, NameCodec::hasKeyword($stmtNode, 'REPLACE')));
    }

    /**
     * Binds a `CREATE [UNIQUE|FULLTEXT|SPATIAL] INDEX` statement.
     */
    public function bindCreateIndex(Node $node, Scope $scope): void
    {
        $this->builder->statementKind = StatementKind::CreateIndex;
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent === null) {
            return;
        }
        $qname = NameCodec::qualifiedTableName($tableIdent);
        $this->recordTableLookup($tableIdent, $qname, $scope);
        $index = TableConstraintBinder::extractIndexDeclaration($node, $qname);
        $this->builder->addSchemaEffect(new SchemaEffect(
            NameCodec::spanOf($node),
            SchemaEffectKind::CreateIndex,
            $qname,
            null,
            false,
            null,
            [],
            [],
            [],
            $index,
        ));
    }

    /**
     * Binds an `ALTER TABLE` statement (MySQL 8.0+ `alter_table_stmt` and 5.6/5.7 `alter`).
     */
    public function bindAlterTable(Node $node, Scope $scope): void
    {
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent === null) {
            $this->builder->statementKind = StatementKind::Ddl;

            return;
        }
        $this->builder->statementKind = StatementKind::AlterTable;
        $qname = NameCodec::qualifiedTableName($tableIdent);
        $this->recordTableLookup($tableIdent, $qname, $scope);
        $added = [];
        $dropped = [];
        $renamed = [];
        $renamedTo = null;
        foreach (self::findAllDescendants($node, ['alter_list_item']) as $item) {
            $this->collectAlterItem($item, $added, $dropped, $renamed, $renamedTo);
        }
        $this->builder->addSchemaEffect(new SchemaEffect(
            NameCodec::spanOf($node),
            SchemaEffectKind::AlterTable,
            $qname,
            null,
            false,
            $renamedTo,
            $added,
            $dropped,
            $renamed,
        ));
    }

    /**
     * Extracts column additions, drops, renames, or table renames from one `alter_list_item`.
     *
     * @param list<\SqlSemantics\Schema\ColumnDeclaration> $added
     * @param list<string> $dropped
     * @param array<string, string> $renamed
     */
    public function collectAlterItem(Node $item, array &$added, array &$dropped, array &$renamed, ?\SqlSemantics\QualifiedName &$renamedTo): void
    {
        $tokens = NameCodec::tokens($item);
        $head = $tokens !== [] ? strtoupper($tokens[0]->text) : '';
        if ($head === 'ADD') {
            $col = TableDefinitionBinder::extractOneColumn($item, $this->backslashEscapes);
            if ($col !== null) {
                $added[] = $col;
            }
        } elseif ($head === 'DROP') {
            $ident = NameCodec::firstChild($item, ['ident']);
            if ($ident !== null && !NameCodec::hasKeyword($item, 'INDEX') && !NameCodec::hasKeyword($item, 'KEY') && !NameCodec::hasKeyword($item, 'CONSTRAINT')) {
                $dropped[] = NameCodec::ident($ident);
            }
        } elseif ($head === 'RENAME' && NameCodec::hasKeyword($item, 'COLUMN')) {
            $idents = NameCodec::directChildren($item, ['ident']);
            if (count($idents) >= 2) {
                $renamed[NameCodec::ident($idents[0])] = NameCodec::ident($idents[1]);
            }
        } elseif ($head === 'RENAME') {
            $target = NameCodec::firstChild($item, ['table_ident']);
            if ($target !== null) {
                $renamedTo = NameCodec::qualifiedTableName($target);
            }
        }
    }

    /**
     * Binds `DROP TABLE`, `DROP VIEW`, `DROP INDEX`, and legacy `drop` statements.
     */
    public function bindDrop(Node $node, Scope $scope): void
    {
        $conditional = NameCodec::hasKeyword($node, 'EXISTS');
        if ($node->name === 'drop_index_stmt' || NameCodec::hasKeyword($node, 'INDEX')) {
            $this->builder->statementKind = StatementKind::DropIndex;
            $tableIdent = NameCodec::firstChild($node, ['table_ident']);
            if ($tableIdent !== null) {
                $qname = NameCodec::qualifiedTableName($tableIdent);
                $this->recordTableLookup($tableIdent, $qname, $scope);
                $this->builder->addSchemaEffect(new SchemaEffect(NameCodec::spanOf($node), SchemaEffectKind::DropIndex, $qname, null, $conditional));
            }

            return;
        }
        $isView = $node->name === 'drop_view_stmt' || NameCodec::hasKeyword($node, 'VIEW');
        $isTable = $node->name === 'drop_table_stmt' || NameCodec::hasKeyword($node, 'TABLE');
        if (!$isView && !$isTable) {
            $this->builder->statementKind = StatementKind::Ddl;

            return;
        }
        $this->builder->statementKind = $isView ? StatementKind::DropView : StatementKind::DropTable;
        $effectKind = $isView ? SchemaEffectKind::DropView : SchemaEffectKind::DropTable;
        foreach (self::findAllDescendants($node, ['table_ident']) as $tableIdent) {
            $qname = NameCodec::qualifiedTableName($tableIdent);
            $this->recordTableLookup($tableIdent, $qname, $scope, $conditional);
            $this->builder->addSchemaEffect(new SchemaEffect(NameCodec::spanOf($node), $effectKind, $qname, null, $conditional));
        }
    }

    /**
     * Binds `RENAME TABLE a TO b` and `TRUNCATE TABLE t`.
     */
    public function bindRenameOrTruncate(Node $node, Scope $scope): void
    {
        $this->builder->statementKind = StatementKind::Ddl;
        if ($node->name === 'rename') {
            $pairs = self::findAllDescendants($node, ['table_ident']);
            for ($i = 0; $i + 1 < count($pairs); $i += 2) {
                $from = NameCodec::qualifiedTableName($pairs[$i]);
                $to = NameCodec::qualifiedTableName($pairs[$i + 1]);
                $this->recordTableLookup($pairs[$i], $from, $scope);
                $this->builder->addSchemaEffect(new SchemaEffect(NameCodec::spanOf($node), SchemaEffectKind::AlterTable, $from, null, false, $to));
            }

            return;
        }
        $tableIdent = NameCodec::firstChild($node, ['table_ident']);
        if ($tableIdent !== null) {
            $this->recordTableLookup($tableIdent, NameCodec::qualifiedTableName($tableIdent), $scope);
        }
    }

    /**
     * Resolves a DDL-referenced table against the catalog and records its `TableReference`.
     */
    public function recordTableLookup(Node $tableIdent, \SqlSemantics\QualifiedName $qname, Scope $scope, bool $conditional = false): void
    {
        $lookup = $scope->catalog->resolve($qname);
        $span = NameCodec::spanOf($tableIdent);
        $this->builder->addTable(new TableReference($span, $qname, null, $lookup->kind, $lookup->declaration, null, false, $scope->scopeId));
        if (!$conditional && $lookup->kind === TableResolutionKind::Missing) {
            $this->builder->addError(DiagnosticCode::UnknownTable, sprintf("Table '%s' doesn't exist.", $qname->toString()), $span);
        }
    }

    /**
     * Finds the first descendant node matching any of the given nonterminal names.
     *
     * @param list<string> $names
     */
    public static function findDescendant(Node $node, array $names): ?Node
    {
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if (in_array($child->name, $names, true)) {
                return $child;
            }
            $nested = self::findDescendant($child, $names);
            if ($nested !== null) {
                return $nested;
            }
        }

        return null;
    }

    /**
     * Finds all descendant nodes matching any of the given nonterminal names in document order.
     *
     * @param list<string> $names
     * @return list<Node>
     */
    public static function findAllDescendants(Node $node, array $names): array
    {
        $found = [];
        foreach ($node->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if (in_array($child->name, $names, true)) {
                $found[] = $child;
            } else {
                array_push($found, ...self::findAllDescendants($child, $names));
            }
        }

        return $found;
    }
}
