<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Binding\CteDefinition;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\WithClause;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\StatementKind;
use SqlSemantics\TypeHint;

/**
 * Binds PostgreSQL `WITH` / `WITH RECURSIVE` CTE clauses into lexical scopes.
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class CteBinder
{
    /**
     * Binds an optional `with_clause` or `opt_with_clause` node and returns the extended scope.
     */
    public static function bindWithClause(Node $withNode, Scope $scope, StatementAnalysisBuilder $builder, string $sql): Scope
    {
        $clause = $withNode->name === 'with_clause' ? $withNode : NameCodec::childNode($withNode, 'with_clause');
        if ($clause === null) {
            return $scope;
        }
        $recursive = NameCodec::hasToken($clause, 'RECURSIVE');
        $cteList = NameCodec::childNode($clause, 'cte_list');
        if ($cteList === null) {
            return $scope;
        }
        $cteNodes = self::collectCteNodes($cteList);
        $currentScope = $recursive ? self::preseedRecursiveCtes($cteNodes, $scope, $sql) : $scope;
        $ctes = [];
        foreach ($cteNodes as $cteNode) {
            $cte = self::bindOne($cteNode, $recursive, $currentScope, $builder, $sql);
            if ($cte !== null) {
                $builder->addCte($cte);
                $ctes[] = $cte;
                $currentScope = $currentScope->withCte($cte);
            }
        }
        if ($ctes !== []) {
            $builder->addWithClause(new WithClause(NameCodec::spanOf($clause), $recursive, $ctes, $scope->scopeId));
        }

        return $currentScope;
    }

    /**
     * Pre-seeds all CTEs of a `WITH RECURSIVE` clause on a scratch builder so forward references resolve cleanly.
     *
     * @param list<Node> $cteNodes
     */
    public static function preseedRecursiveCtes(array $cteNodes, Scope $scope, string $sql): Scope
    {
        $seeded = $scope;
        foreach ($cteNodes as $cteNode) {
            $nameNode = NameCodec::childNode($cteNode, 'name');
            if ($nameNode === null) {
                continue;
            }
            $cteName = NameCodec::extractName($nameNode);
            $aliases = self::extractColumnAliases($cteNode);
            $span = NameCodec::spanOf($cteNode);
            $fields = [];
            foreach ($aliases as $alias) {
                $fields[] = new Field($alias, $span, TypeHint::unknown(), Nullability::Unknown);
            }
            $seeded = $seeded->withCte(new CteDefinition($span, $span, $cteName, true, $aliases, new RowShape($fields, $fields !== []), StatementKind::Select, null));
        }
        $passes = count($cteNodes);
        for ($pass = 0; $pass < $passes; ++$pass) {
            $changed = false;
            foreach ($cteNodes as $cteNode) {
                $nameNode = NameCodec::childNode($cteNode, 'name');
                if ($nameNode === null) {
                    continue;
                }
                $cteName = NameCodec::extractName($nameNode);
                $prev = $seeded->findCte($cteName);
                if ($prev !== null && $prev->shape->complete && $prev->shape->fields !== []) {
                    continue;
                }
                $resolved = self::bindOne($cteNode, true, $seeded, new StatementAnalysisBuilder(), $sql);
                if ($resolved !== null && $resolved->shape->fields !== []) {
                    $seeded = $seeded->withCte($resolved);
                    $changed = true;
                }
            }
            if (!$changed) {
                break;
            }
        }

        return $seeded;
    }

    /**
     * Extracts explicit column aliases from a `common_table_expr`'s `opt_name_list`.
     *
     * @return list<string>
     */
    public static function extractColumnAliases(Node $cteNode): array
    {
        $columnAliases = [];
        $optList = NameCodec::childNode($cteNode, 'opt_name_list');
        if ($optList !== null) {
            foreach ($optList->find('name') as $aliasNode) {
                $columnAliases[] = NameCodec::extractName($aliasNode);
            }
        }

        return $columnAliases;
    }

    /**
     * Binds a single `common_table_expr` node into a `CteDefinition`.
     */
    public static function bindOne(Node $cteNode, bool $recursive, Scope $scope, StatementAnalysisBuilder $builder, string $sql): ?CteDefinition
    {
        $nameNode = NameCodec::childNode($cteNode, 'name');
        if ($nameNode === null) {
            return null;
        }
        $cteName = NameCodec::extractName($nameNode);
        $columnAliases = self::extractColumnAliases($cteNode);
        $prep = NameCodec::childNode($cteNode, 'PreparableStmt');
        [$bodyNode, $bodyKind] = self::extractCteBody($prep);
        $cteSpan = NameCodec::spanOf($cteNode);
        $bodySpan = $bodyNode !== null
            ? NameCodec::spanOf($bodyKind === StatementKind::Select ? NameCodec::unwrapSelectBody($bodyNode) : $bodyNode)
            : $cteSpan;
        $cteScopeId = $builder->openScope(QueryScopeKind::CommonTable, $scope->scopeId, $bodySpan, $cteName);
        $bodyScope = $scope->child()->withScopeId($cteScopeId);
        if ($recursive && $scope->findCte($cteName) === null) {
            $pFields = [];
            foreach ($columnAliases as $alias) {
                $pFields[] = new Field($alias, $cteSpan, TypeHint::unknown(), Nullability::Unknown);
            }
            $placeholder = new CteDefinition($cteSpan, $bodySpan, $cteName, true, $columnAliases, new RowShape($pFields, $pFields !== []), $bodyKind, $cteScopeId);
            $bodyScope = $bodyScope->withCte($placeholder);
        }
        $shape = self::bindCteBody($bodyNode, $bodyKind, $bodyScope, $builder, $sql);

        return new CteDefinition($cteSpan, $bodySpan, $cteName, $recursive, $columnAliases, self::applyAliases($shape, $columnAliases), $bodyKind, $cteScopeId);
    }

    /**
     * Extracts the inner body statement node and `StatementKind` from a `PreparableStmt` wrapper.
     *
     * @return array{?Node, StatementKind}
     */
    public static function extractCteBody(?Node $prep): array
    {
        if ($prep === null) {
            return [null, StatementKind::Select];
        }
        $map = [
            'SelectStmt' => StatementKind::Select,
            'InsertStmt' => StatementKind::Insert,
            'UpdateStmt' => StatementKind::Update,
            'DeleteStmt' => StatementKind::Delete,
            'MergeStmt' => StatementKind::Merge,
        ];
        foreach ($map as $nodeName => $kind) {
            $found = NameCodec::childNode($prep, $nodeName);
            if ($found !== null) {
                return [$found, $kind];
            }
        }

        return [null, StatementKind::Select];
    }

    /**
     * Binds a CTE body (`SELECT` or data-modifying `INSERT`/`UPDATE`/`DELETE`/`MERGE`) without overwriting the enclosing statement kind or result shape.
     */
    public static function bindCteBody(?Node $bodyNode, StatementKind $bodyKind, Scope $bodyScope, StatementAnalysisBuilder $builder, string $sql): RowShape
    {
        if ($bodyNode === null) {
            return new RowShape([], false);
        }
        if ($bodyKind === StatementKind::Select) {
            return SelectBinder::bindSelect($bodyNode, $bodyScope, $builder, $sql);
        }
        $savedKind = $builder->statementKind;
        $savedShape = $builder->resultShape;
        $builder->resultShape = null;
        if ($bodyKind === StatementKind::Insert) {
            DmlBinder::bindInsert($bodyNode, $bodyScope, $builder, $sql);
        } elseif ($bodyKind === StatementKind::Update) {
            DmlBinder::bindUpdate($bodyNode, $bodyScope, $builder, $sql);
        } elseif ($bodyKind === StatementKind::Delete) {
            DmlBinder::bindDelete($bodyNode, $bodyScope, $builder, $sql);
        } elseif ($bodyKind === StatementKind::Merge) {
            DmlBinder::bindMerge($bodyNode, $bodyScope, $builder, $sql);
        }
        $shape = $builder->resultShape ?? new RowShape([], true);
        $builder->statementKind = $savedKind;
        $builder->resultShape = $savedShape;

        return $shape;
    }

    /**
     * Flattens a left-recursive `cte_list` into its direct `common_table_expr` nodes without descending into nested `WITH` clauses.
     *
     * @return list<Node>
     */
    public static function collectCteNodes(Node $cteList): array
    {
        $result = [];
        foreach ($cteList->children as $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'cte_list') {
                foreach (self::collectCteNodes($child) as $nested) {
                    $result[] = $nested;
                }
            } elseif ($child->name === 'common_table_expr') {
                $result[] = $child;
            }
        }

        return $result;
    }

    /**
     * Applies explicit CTE column aliases to a derived `RowShape`.
     *
     * @param list<string> $aliases
     */
    public static function applyAliases(RowShape $shape, array $aliases): RowShape
    {
        if ($aliases === []) {
            return $shape;
        }
        $fields = [];
        $count = count($shape->fields);
        for ($i = 0; $i < $count; ++$i) {
            $orig = $shape->fields[$i];
            $name = $aliases[$i] ?? $orig->name;
            $fields[] = new Field($name, $orig->span, $orig->type, $orig->nullability, $orig->sourceTable, $orig->sourceColumn, $orig->fromStar, $orig->qualifier);
        }

        return new RowShape($fields, $shape->complete);
    }
}
