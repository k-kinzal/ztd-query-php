<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Helper;

use function count;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Binding\CteDefinition;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Binding\RowShape;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\OverlayBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\Scope;
use SqlSemantics\Platform\PostgreSql\Lowering\SelectBinder;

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
    public static function bindWithClause(Node $withNode, Scope $scope, OverlayBuilder $builder, string $sql): Scope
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
        $currentScope = $scope;
        foreach ($cteList->find('common_table_expr') as $cteNode) {
            $cte = self::bindOne($cteNode, $recursive, $currentScope, $builder, $sql);
            if ($cte !== null) {
                $builder->addCte($cte);
                $currentScope = $currentScope->withCte($cte);
            }
        }

        return $currentScope;
    }

    /**
     * Binds a single `common_table_expr` node into a `CteDefinition`.
     */
    public static function bindOne(Node $cteNode, bool $recursive, Scope $scope, OverlayBuilder $builder, string $sql): ?CteDefinition
    {
        $nameNode = NameCodec::childNode($cteNode, 'name');
        if ($nameNode === null) {
            return null;
        }
        $cteName = NameCodec::extractName($nameNode);
        $columnAliases = [];
        $optList = NameCodec::childNode($cteNode, 'opt_name_list');
        if ($optList !== null) {
            foreach ($optList->find('name') as $aliasNode) {
                $columnAliases[] = NameCodec::extractName($aliasNode);
            }
        }
        $prep = NameCodec::childNode($cteNode, 'PreparableStmt');
        $bodyNode = $prep !== null ? NameCodec::childNode($prep, 'SelectStmt') : null;
        $cteSpan = NameCodec::spanOf($cteNode);
        $bodySpan = $bodyNode !== null ? NameCodec::spanOf($bodyNode) : $cteSpan;
        $bodyScope = $scope->child();
        if ($recursive) {
            $pFields = [];
            foreach ($columnAliases as $alias) {
                $pFields[] = new Field($alias, $cteSpan, TypeHint::unknown(), Nullability::Unknown);
            }
            $placeholder = new CteDefinition($cteSpan, $bodySpan, $cteName, true, $columnAliases, new RowShape($pFields, $pFields !== []));
            $bodyScope = $bodyScope->withCte($placeholder);
        }
        $shape = $bodyNode !== null
            ? SelectBinder::bindSelect($bodyNode, $bodyScope, $builder, $sql)
            : new RowShape([], false);

        return new CteDefinition($cteSpan, $bodySpan, $cteName, $recursive, $columnAliases, self::applyAliases($shape, $columnAliases));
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
