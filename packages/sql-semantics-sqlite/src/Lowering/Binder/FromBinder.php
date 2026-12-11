<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Binding\ColumnReference;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Binding\TableReference;
use SqlSemantics\Overlay\Binding\TableResolutionKind;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\QualifiedName;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\OverlayBuilder;

use function str_contains;
use function strtoupper;

/**
 * Binds SQLite FROM and JOIN clauses (`seltablist`, `joinop`, `on_using`) into visible scope relations.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class FromBinder
{
    /**
     * Binds a `from` node into the query scope.
     */
    public static function bindFrom(Node $from, Scope $scope, OverlayBuilder $builder, string $sql): Scope
    {
        $list = NameCodec::childNode($from, 'seltablist');
        if ($list === null) {
            return $scope;
        }

        return self::bindSelTabList($list, $scope, $builder, $sql);
    }

    /**
     * Binds a left-recursive `seltablist` chain and returns the resulting scope.
     */
    public static function bindSelTabList(Node $node, Scope $scope, OverlayBuilder $builder, string $sql): Scope
    {
        $joinKind = 'INNER';
        $prefix = NameCodec::childNode($node, 'stl_prefix');
        if ($prefix !== null) {
            $prevList = NameCodec::childNode($prefix, 'seltablist');
            if ($prevList !== null) {
                $scope = self::bindSelTabList($prevList, $scope, $builder, $sql);
            }
            $joinOp = NameCodec::childNode($prefix, 'joinop');
            if ($joinOp !== null) {
                $joinKind = self::classifyJoin($joinOp);
            }
        }
        if ($joinKind === 'RIGHT' || $joinKind === 'FULL') {
            $scope = $scope->withAllRelationsNullable();
        }
        $rightNullable = $joinKind === 'LEFT' || $joinKind === 'FULL';
        $scope = self::bindTabItem($node, $scope, $builder, $sql, $rightNullable);
        $onUsing = NameCodec::childNode($node, 'on_using');
        if ($onUsing !== null) {
            self::bindOnUsing($onUsing, $scope, $builder, $sql);
        }

        return $scope;
    }

    /**
     * Classifies a SQLite `joinop` node into `INNER`, `LEFT`, `RIGHT`, or `FULL`.
     */
    public static function classifyJoin(Node $joinOp): string
    {
        $text = '';
        foreach ($joinOp->tokens() as $token) {
            $text .= ' ' . strtoupper($token->text);
        }
        if (str_contains($text, 'FULL')) {
            return 'FULL';
        }
        if (str_contains($text, 'RIGHT')) {
            return 'RIGHT';
        }
        if (str_contains($text, 'LEFT')) {
            return 'LEFT';
        }

        return 'INNER';
    }

    /**
     * Binds one item of a `seltablist` (table, table-valued function, subquery, or parenthesized join).
     */
    public static function bindTabItem(
        Node $node,
        Scope $scope,
        OverlayBuilder $builder,
        string $sql,
        bool $nullable,
    ): Scope {
        $nestedList = NameCodec::childNode($node, 'seltablist');
        if ($nestedList !== null) {
            $subScope = self::bindSelTabList($nestedList, $scope->child(), $builder, $sql);
            foreach ($subScope->relations as $rel) {
                $scope = $scope->withRelation($nullable ? $rel->asNullable() : $rel);
            }

            return $scope;
        }
        $alias = NameCodec::extractAlias(NameCodec::childNode($node, 'as'));
        $subSelect = NameCodec::childNode($node, 'select');
        if ($subSelect !== null) {
            $shape = SelectBinder::bindSelect($subSelect, $scope->child(), $builder, $sql);
            $effectiveAlias = $alias ?? '';
            if ($effectiveAlias !== '' && $scope->hasLocalAlias($effectiveAlias)) {
                $builder->addError(DiagnosticCode::DuplicateAlias, "Duplicate table alias '{$effectiveAlias}'.", NameCodec::spanOf($subSelect));
            }

            return $scope->withRelation(new VisibleRelation($effectiveAlias, $shape, null, $nullable));
        }
        $exprList = NameCodec::childNode($node, 'exprlist');
        if ($exprList !== null) {
            ExprBinder::bindExprList($exprList, $scope, $builder, $sql);
            $nm = NameCodec::childNode($node, 'nm');
            $effectiveAlias = $alias ?? ($nm !== null ? NameCodec::extractName($nm) : '');

            return $scope->withRelation(new VisibleRelation($effectiveAlias, new RowShape([], false), null, $nullable));
        }

        return self::bindNamedTable($node, $alias, $scope, $builder, $nullable);
    }

    /**
     * Resolves a named table or CTE inside a `seltablist` node and adds it to the scope.
     */
    public static function bindNamedTable(
        Node $node,
        ?string $alias,
        Scope $scope,
        OverlayBuilder $builder,
        bool $nullable,
    ): Scope {
        $nm = NameCodec::childNode($node, 'nm');
        $dbnm = NameCodec::childNode($node, 'dbnm');
        if ($nm === null || $dbnm === null) {
            return $scope;
        }
        $qname = NameCodec::fromNmAndDbnm($nm, $dbnm);
        $span = NameCodec::coverSpan([$nm, $dbnm]);
        $effectiveAlias = $alias ?? $qname->name;
        if ($scope->hasLocalAlias($effectiveAlias)) {
            $builder->addError(DiagnosticCode::DuplicateAlias, "Duplicate table alias '{$effectiveAlias}'.", $span);
        }
        $relation = self::resolveRelation($qname, $alias, $span, $scope, $builder, $nullable);

        return $scope->withRelation($relation);
    }

    /**
     * Resolves a qualified table name against CTEs first and then the schema catalog.
     */
    public static function resolveRelation(
        QualifiedName $qname,
        ?string $alias,
        Span $span,
        Scope $scope,
        OverlayBuilder $builder,
        bool $nullable,
        bool $writeTarget = false,
    ): VisibleRelation {
        $effectiveAlias = $alias ?? $qname->name;
        if ($qname->schema === null) {
            $cte = $scope->findCte($qname->name);
            if ($cte !== null) {
                $ref = new TableReference($span, $qname, $alias, TableResolutionKind::CommonTable, null, $cte, $writeTarget);
                $builder->addTable($ref);

                return new VisibleRelation($effectiveAlias, $cte->shape, $ref, $nullable);
            }
        }
        $lookup = $scope->catalog->resolve($qname);
        if ($lookup->kind === TableResolutionKind::Declared && $lookup->declaration !== null) {
            $ref = new TableReference($span, $qname, $alias, TableResolutionKind::Declared, $lookup->declaration, null, $writeTarget);
            $builder->addTable($ref);

            return new VisibleRelation($effectiveAlias, VisibleRelation::shapeOf($lookup->declaration), $ref, $nullable, $lookup->declaration);
        }
        if ($lookup->kind === TableResolutionKind::Ambiguous) {
            $ref = new TableReference($span, $qname, $alias, TableResolutionKind::Ambiguous, writeTarget: $writeTarget);
            $builder->addTable($ref);
            $builder->addError(DiagnosticCode::AmbiguousTable, "Table '{$qname->toString()}' is ambiguous.", $span);

            return new VisibleRelation($effectiveAlias, new RowShape([], false), $ref, $nullable);
        }
        if ($lookup->kind === TableResolutionKind::Undeclared) {
            $ref = new TableReference($span, $qname, $alias, TableResolutionKind::Undeclared, writeTarget: $writeTarget);
            $builder->addTable($ref);

            return new VisibleRelation($effectiveAlias, new RowShape([], false), $ref, $nullable);
        }
        $ref = new TableReference($span, $qname, $alias, TableResolutionKind::Missing, writeTarget: $writeTarget);
        $builder->addTable($ref);
        $builder->addError(DiagnosticCode::UnknownTable, "Table '{$qname->toString()}' does not exist.", $span);

        return new VisibleRelation($effectiveAlias, new RowShape([], false), $ref, $nullable);
    }

    /**
     * Binds an `ON expr` or `USING (idlist)` join condition.
     */
    public static function bindOnUsing(Node $onUsing, Scope $scope, OverlayBuilder $builder, string $sql): void
    {
        $expr = NameCodec::childNode($onUsing, 'expr');
        if ($expr !== null) {
            ExprBinder::bindExpr($expr, $scope, $builder, $sql);

            return;
        }
        $idList = NameCodec::childNode($onUsing, 'idlist');
        if ($idList !== null) {
            foreach (self::collectIdList($idList) as $nm) {
                $colName = NameCodec::extractName($nm);
                $span = NameCodec::spanOf($nm);
                $matched = self::findUsingField($colName, $scope);
                $builder->addColumn(new ColumnReference(
                    $span,
                    null,
                    $colName,
                    $matched !== null ? ColumnResolutionKind::Declared : ($scope->catalog->complete ? ColumnResolutionKind::Missing : ColumnResolutionKind::Undeclared),
                    $matched?->sourceTable,
                    $matched?->sourceColumn,
                    $matched !== null ? $matched->type : TypeHint::unknown(),
                    $matched !== null ? $matched->nullability : Nullability::Unknown,
                ));
                if ($matched === null && $scope->catalog->complete && self::allRelationsComplete($scope)) {
                    $builder->addError(DiagnosticCode::UnknownColumn, "USING column '{$colName}' does not exist.", $span);
                }
            }
        }
    }

    /**
     * Collects all `nm` nodes in left-to-right order from a left-recursive `idlist` or `eidlist`.
     *
     * @return list<Node>
     */
    public static function collectIdList(Node $list): array
    {
        $items = [];
        foreach ($list->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'idlist' || $child->name === 'eidlist') {
                foreach (self::collectIdList($child) as $nested) {
                    $items[] = $nested;
                }
            } elseif ($child->name === 'nm') {
                $items[] = $child;
            }
        }

        return $items;
    }

    /**
     * Finds a matching field in the scope for a `USING (col)` join column.
     */
    public static function findUsingField(string $colName, Scope $scope): ?\SqlSemantics\Overlay\Binding\Field
    {
        foreach ($scope->relations as $rel) {
            $field = Scope::findFieldInRelation($rel, $colName);
            if ($field !== null) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Reports whether every relation currently visible in scope has a complete row shape.
     */
    public static function allRelationsComplete(Scope $scope): bool
    {
        foreach ($scope->relations as $rel) {
            if (!$rel->shape->complete) {
                return false;
            }
        }

        return true;
    }
}
