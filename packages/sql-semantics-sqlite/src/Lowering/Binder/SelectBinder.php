<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use function array_filter;
use function array_slice;
use function array_values;
use function count;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

use function trim;

/**
 * Binds SQLite SELECT, compound queries, VALUES, and query clauses to row shapes and references.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class SelectBinder
{
    /**
     * Binds a `select` CST node and returns its output `RowShape`.
     */
    public static function bindSelect(Node $select, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $wqList = NameCodec::childNode($select, 'wqlist');
        if ($wqList !== null) {
            $recursive = NameCodec::hasToken($select, 'RECURSIVE');
            $before = count($builder->ctes);
            $clauseScopeId = $scope->id;
            $scope = CteBinder::bindWqList($wqList, $recursive, $scope, $builder, $sql);
            $added = CteBinder::ownCtes(array_slice($builder->ctes, $before), $clauseScopeId);
            if ($added !== []) {
                $withToken = DmlClauseBinder::firstToken($select, 'WITH');
                $withSpan = $withToken !== null ? NameCodec::coverSpan([$withToken, $wqList]) : NameCodec::spanOf($wqList);
                $builder->addWithClause(new WithClause($withSpan, $recursive, $added, $scope->id));
            }
        }
        $body = NameCodec::childNode($select, 'selectnowith');
        if ($body === null) {
            return new RowShape([], false);
        }

        return self::bindSelectNoWith($body, $scope, $builder, $sql);
    }

    /**
     * Binds a compound `selectnowith` node (`UNION`, `INTERSECT`, `EXCEPT`).
     */
    public static function bindSelectNoWith(Node $node, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $levels = NameCodec::unroll($node, static fn (Node $level): ?Node => NameCodec::childNode($level, 'selectnowith'));
        $one = NameCodec::childNode($levels[0], 'oneselect');
        $shape = $one !== null ? self::bindOneSelect($one, $scope, $builder, $sql) : new RowShape([], false);
        foreach (array_slice($levels, 1) as $level) {
            $shape = self::bindCompoundTerm($level, $shape, $scope, $builder, $sql);
        }

        return $shape;
    }

    /**
     * Binds the select a level of a compound `selectnowith` adds, and merges it with the shape of the ones before.
     */
    public static function bindCompoundTerm(Node $node, RowShape $left, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $one = NameCodec::childNode($node, 'oneselect');
        $right = $one !== null ? self::bindOneSelect($one, $scope, $builder, $sql, true) : new RowShape([], false);
        if ($left->complete && $right->complete && $left->count() !== $right->count()) {
            $builder->addError(
                DiagnosticCode::ColumnCountMismatch,
                'Compound SELECT branches have different column counts (' . $left->count() . ' vs ' . $right->count() . ').',
                NameCodec::spanOf($node),
            );
        }
        $merged = self::mergeCompoundShapes($left, $right);
        $orderBy = $one !== null ? NameCodec::childNode($one, 'orderby_opt') : null;
        $sortList = $orderBy !== null ? NameCodec::childNode($orderBy, 'sortlist') : null;
        if ($sortList !== null) {
            CompoundOrderBinder::bind($sortList, self::compoundBranches($node), $scope, $merged->count(), $builder, $sql);
        }

        return $merged;
    }

    /**
     * Answers the `oneselect` branches of a `selectnowith` node, left to right.
     *
     * @return list<Node>
     */
    public static function compoundBranches(Node $node): array
    {
        $branches = [];
        foreach (NameCodec::unroll($node, static fn (Node $level): ?Node => NameCodec::childNode($level, 'selectnowith')) as $level) {
            $one = NameCodec::childNode($level, 'oneselect');
            if ($one !== null) {
                $branches[] = $one;
            }
        }

        return $branches;
    }

    /**
     * Merges the left and right row shapes of a compound SELECT, preserving left-branch column names.
     */
    public static function mergeCompoundShapes(RowShape $left, RowShape $right): RowShape
    {
        $fields = [];
        foreach ($left->fields as $i => $lField) {
            $rField = $right->fields[$i] ?? null;
            $nullability = $rField !== null && $lField->nullability === Nullability::NonNull && $rField->nullability === Nullability::NonNull
                ? Nullability::NonNull
                : Nullability::Nullable;
            $type = $lField->type->category === $rField?->type->category ? $lField->type : TypeHint::unknown();
            $fields[] = new Field($lField->name, $lField->span, $type, $nullability, $lField->sourceTable, $lField->sourceColumn);
        }

        return new RowShape($fields, $left->complete && $right->complete);
    }

    /**
     * Binds a single `oneselect` node (`SELECT ...` or `VALUES ...`).
     *
     * @param bool $compoundTail Whether the node is the last branch of a compound SELECT, whose ORDER BY orders the whole compound
     */
    public static function bindOneSelect(Node $node, Scope $scope, StatementAnalysisBuilder $builder, string $sql, bool $compoundTail = false): RowShape
    {
        $values = NameCodec::childNode($node, 'values');
        if ($values !== null) {
            return self::bindValues($values, $scope, $builder, $sql);
        }
        $mvalues = NameCodec::childNode($node, 'mvalues');
        if ($mvalues !== null) {
            return self::bindMultiValues($mvalues, $scope, $builder, $sql);
        }
        $from = NameCodec::childNode($node, 'from');
        if ($from !== null) {
            $scope = FromBinder::bindFrom($from, $scope, $builder, $sql);
        }
        $selCols = NameCodec::childNode($node, 'selcollist');
        $shape = $selCols !== null ? self::bindSelectList($selCols, $scope, $builder, $sql) : new RowShape([], false);
        self::bindPostSelectClauses($node, $scope, $shape, $builder, $sql, $compoundTail);

        return $shape;
    }

    /**
     * Binds WHERE, GROUP BY, HAVING, WINDOW, ORDER BY, and LIMIT clauses of a SELECT.
     *
     * @param bool $compoundTail Whether ORDER BY belongs to an enclosing compound SELECT and is bound there
     */
    public static function bindPostSelectClauses(
        Node $oneSelect,
        Scope $scope,
        RowShape $shape,
        StatementAnalysisBuilder $builder,
        string $sql,
        bool $compoundTail = false,
    ): void {
        $aliasMap = [];
        foreach ($shape->fields as $field) {
            if ($field->name !== null) {
                $aliasMap[NameCodec::normalize($field->name)] = $field;
            }
        }
        $whereExpr = NameCodec::childNode(NameCodec::childNode($oneSelect, 'where_opt') ?? $oneSelect, 'expr');
        if (NameCodec::childNode($oneSelect, 'where_opt') !== null && $whereExpr !== null) {
            ExprBinder::bindExpr($whereExpr, $scope, $builder, $sql);
        }
        $groupBy = NameCodec::childNode($oneSelect, 'groupby_opt');
        if ($groupBy !== null && ($list = NameCodec::childNode($groupBy, 'nexprlist')) !== null) {
            ExprBinder::bindExprList($list, $scope, $builder, $sql, $aliasMap);
        }
        $having = NameCodec::childNode($oneSelect, 'having_opt');
        if ($having !== null && ($expr = NameCodec::childNode($having, 'expr')) !== null) {
            ExprBinder::bindExpr($expr, $scope, $builder, $sql, $aliasMap);
        }
        self::bindWindowOrderLimit($oneSelect, $scope, $aliasMap, $builder, $sql, $compoundTail);
    }

    /**
     * Binds WINDOW, ORDER BY, and LIMIT clauses of a SELECT.
     *
     * @param array<string, Field> $aliasMap
     * @param bool $compoundTail Whether ORDER BY belongs to an enclosing compound SELECT and is bound there
     */
    public static function bindWindowOrderLimit(
        Node $oneSelect,
        Scope $scope,
        array $aliasMap,
        StatementAnalysisBuilder $builder,
        string $sql,
        bool $compoundTail = false,
    ): void {
        $winClause = NameCodec::childNode($oneSelect, 'window_clause');
        if ($winClause !== null) {
            foreach ($winClause->find('window') as $win) {
                ExprClauseBinder::bindWindow($win, $scope, $builder, $sql, $aliasMap);
            }
        }
        $orderBy = NameCodec::childNode($oneSelect, 'orderby_opt');
        if (!$compoundTail && $orderBy !== null && ($sort = NameCodec::childNode($orderBy, 'sortlist')) !== null) {
            ExprClauseBinder::bindSortList($sort, $scope, $builder, $sql, $aliasMap);
        }
        $limit = NameCodec::childNode($oneSelect, 'limit_opt');
        if ($limit !== null) {
            foreach (NameCodec::childNodes($limit, 'expr') as $limExpr) {
                ExprBinder::bindExpr($limExpr, $scope, $builder, $sql);
            }
        }
    }

    /**
     * Binds a `selcollist` node into an ordered `RowShape` (expanding `*` and `t.*` when known).
     */
    public static function bindSelectList(Node $selColList, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $items = self::flattenSelectList($selColList);
        $fields = [];
        $complete = true;
        foreach ($items as $item) {
            if (NameCodec::hasToken($item, 'STAR')) {
                $qualifier = NameCodec::childNode($item, 'nm');
                if ($qualifier !== null) {
                    self::expandQualifiedStar($qualifier, $scope, $builder, $fields, $complete, self::itemSpan($item));
                } else {
                    self::expandUnqualifiedStar($item, $scope, $builder, $fields, $complete);
                }
                continue;
            }
            $expr = NameCodec::childNode($item, 'expr');
            if ($expr === null) {
                continue;
            }
            [$type, $nullability] = ExprBinder::bindExpr($expr, $scope, $builder, $sql);
            $alias = NameCodec::extractAlias(NameCodec::childNode($item, 'as'));
            $colName = $alias ?? self::defaultColumnName($expr, $sql);
            $lastCol = self::lastBoundColumnAt($builder, $expr);
            $fields[] = new Field($colName, self::itemSpan($item), $type, $nullability, $lastCol?->table, $lastCol?->column);
        }

        return new RowShape($fields, $complete);
    }

    /**
     * Expands an unqualified `*` select item across all visible FROM relations.
     *
     * @param list<Field> $fields
     */
    public static function expandUnqualifiedStar(Node $item, Scope $scope, StatementAnalysisBuilder $builder, array &$fields, bool &$complete): void
    {
        if ($scope->relations === []) {
            $complete = false;
            $builder->addError(DiagnosticCode::UnknownTable, 'SELECT * requires a FROM clause.', self::itemSpan($item));

            return;
        }
        foreach ($scope->relations as $rel) {
            if (!$rel->shape->complete) {
                $complete = false;
            }
            foreach ($rel->shape->fields as $f) {
                if ($f->name !== null && $rel->isHiddenColumn($f->name)) {
                    continue;
                }
                $widened = $rel->nullable ? Scope::widenNullability($f) : $f;
                $fields[] = new Field($widened->name, self::itemSpan($item), $widened->type, $widened->nullability, $widened->sourceTable, $widened->sourceColumn, true, $rel->alias);
            }
        }
    }

    /**
     * Expands a qualified `t.*` select item against the matching FROM relation.
     *
     * The fields span the whole `t.*` item when its span is given, and the qualifier otherwise.
     *
     * @param list<Field> $fields
     */
    public static function expandQualifiedStar(Node $qualifierNode, Scope $scope, StatementAnalysisBuilder $builder, array &$fields, bool &$complete, ?Span $itemSpan = null): void
    {
        $qualifier = NameCodec::extractName($qualifierNode);
        $found = $scope->findQualifier($qualifier);
        if ($found === null) {
            $complete = false;
            $builder->addError(DiagnosticCode::UnknownTable, "Unknown qualifier '{$qualifier}' in '{$qualifier}.*'.", NameCodec::spanOf($qualifierNode));

            return;
        }
        [$rel] = $found;
        if (!$rel->shape->complete) {
            $complete = false;
        }
        foreach ($rel->shape->fields as $f) {
            $widened = $rel->nullable ? Scope::widenNullability($f) : $f;
            $fields[] = new Field($widened->name, $itemSpan ?? NameCodec::spanOf($qualifierNode), $widened->type, $widened->nullability, $widened->sourceTable, $widened->sourceColumn, true, $qualifier);
        }
    }

    /**
     * Returns the span of a select item's own text.
     *
     * The grammar is left-recursive: an item node holds the items before it under `sclp`, so its own span would cover
     * them too. The span covers the children after `sclp` only.
     */
    public static function itemSpan(Node $item): Span
    {
        $own = array_values(array_filter(
            $item->children,
            static fn (Node|Token $child): bool => !($child instanceof Node && $child->name === 'sclp') && ($child instanceof Token || $child->span() !== null),
        ));

        return $own === [] ? NameCodec::spanOf($item) : NameCodec::coverSpan($own);
    }

    /**
     * Flattens a left-recursive `selcollist` tree into an ordered list of item nodes.
     *
     * @return list<Node>
     */
    public static function flattenSelectList(Node $node): array
    {
        return NameCodec::unroll($node, static function (Node $level): ?Node {
            $sclp = NameCodec::childNode($level, 'sclp');

            return $sclp !== null ? NameCodec::childNode($sclp, 'selcollist') : null;
        });
    }

    /**
     * Computes SQLite's default unaliased result column name for a SELECT expression.
     */
    public static function defaultColumnName(Node $expr, string $sql): string
    {
        if (count($expr->children) === 1 && $expr->children[0] instanceof Token) {
            return NameCodec::unquote($expr->children[0]->text);
        }
        if (NameCodec::hasToken($expr, 'DOT')) {
            $nms = NameCodec::childNodes($expr, 'nm');
            if ($nms !== []) {
                return NameCodec::extractName($nms[count($nms) - 1]);
            }
        }

        return trim($expr->text($sql), " \n\r\t\v\x00");
    }

    /**
     * Returns the just-recorded `ColumnReference` if `$expr` is a direct column reference.
     */
    public static function lastBoundColumnAt(StatementAnalysisBuilder $builder, Node $expr): ?ColumnReference
    {
        if ($builder->columns === []) {
            return null;
        }
        $last = $builder->columns[count($builder->columns) - 1];
        $span = NameCodec::spanOf($expr);
        if ($last->span->start === $span->start && $last->span->end === $span->end) {
            return $last;
        }

        return null;
    }

    /**
     * Binds a single-row `VALUES (...)` node.
     */
    public static function bindValues(Node $values, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $list = NameCodec::childNode($values, 'nexprlist');
        if ($list === null) {
            return new RowShape([], true);
        }
        $types = ExprBinder::bindExprList($list, $scope, $builder, $sql);
        $span = NameCodec::spanOf($values);
        $fields = [];
        foreach ($types as $i => [$type, $null]) {
            $fields[] = new Field('column' . ($i + 1), $span, $type, $null);
        }

        return new RowShape($fields, true);
    }

    /**
     * Binds a multi-row `VALUES (...), (...)` node and validates uniform row arity.
     *
     */
    public static function bindMultiValues(Node $mvalues, Scope $scope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        $levels = NameCodec::unroll($mvalues, static fn (Node $level): ?Node => NameCodec::childNode($level, 'mvalues'));
        $first = NameCodec::childNode($levels[0], 'values');
        $shape = $first !== null ? self::bindValues($first, $scope, $builder, $sql) : new RowShape([], true);
        foreach ($levels as $level) {
            $list = NameCodec::childNode($level, 'nexprlist');
            if ($list === null) {
                continue;
            }
            $rowTypes = ExprBinder::bindExprList($list, $scope, $builder, $sql);
            if ($shape->complete && count($rowTypes) !== $shape->count()) {
                $builder->addError(
                    DiagnosticCode::ColumnCountMismatch,
                    'VALUES row has ' . count($rowTypes) . ' expressions, expected ' . $shape->count() . '.',
                    NameCodec::spanOf($list),
                );
            }
        }

        return $shape;
    }
}
