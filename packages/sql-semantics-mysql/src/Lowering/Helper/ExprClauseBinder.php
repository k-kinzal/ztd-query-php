<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Helper;

use SqlParser\Parser\Node;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Platform\MySql\Lowering\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\Scope;

/**
 * Binds SELECT/DML expression clauses (WHERE, GROUP BY, HAVING, WINDOW, QUALIFY, ORDER BY, LIMIT).
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class ExprClauseBinder
{
    /**
     * Creates a clause binder backed by the shared expression binder.
     *
     * @param ExprBinder $exprBinder Expression binder used for clause predicates and expressions.
     */
    public function __construct(private readonly ExprBinder $exprBinder)
    {
    }

    /**
     * Binds all standard trailing clauses on a `query_specification`, `select_part2`, `query_expression`, or DML node.
     *
     * @param array<string, Field> $selectAliases
     */
    public function bindClauses(Node $node, Scope $scope, array $selectAliases = []): void
    {
        $where = NameCodec::firstChild($node, ['opt_where_clause', 'where_clause']);
        if ($where !== null) {
            $this->exprBinder->bind($where, $scope);
        }
        foreach (['opt_group_clause', 'group_clause', 'opt_having_clause', 'having_clause', 'opt_qualify_clause', 'qualify_clause', 'opt_order_clause', 'order_clause'] as $clauseName) {
            $clause = NameCodec::firstChild($node, [$clauseName]);
            if ($clause !== null) {
                $this->exprBinder->bind($clause, $scope, $selectAliases);
            }
        }
        $window = NameCodec::firstChild($node, ['opt_window_clause', 'window_clause']);
        if ($window !== null) {
            $this->bindWindowClause($window, $scope, $selectAliases);
        }
        foreach (['opt_limit_clause', 'limit_clause', 'opt_simple_limit'] as $limitName) {
            $limit = NameCodec::firstChild($node, [$limitName]);
            if ($limit !== null) {
                $this->exprBinder->bind($limit, $scope);
            }
        }
    }

    /**
     * Binds expressions inside named window definitions without treating the window name as a column reference.
     *
     * @param array<string, Field> $selectAliases
     */
    public function bindWindowClause(Node $windowClause, Scope $scope, array $selectAliases): void
    {
        $list = NameCodec::firstChild($windowClause, ['window_clause', 'window_definition_list']);
        if ($list === null) {
            return;
        }
        if ($list->name === 'window_clause') {
            $list = NameCodec::firstChild($list, ['window_definition_list']);
            if ($list === null) {
                return;
            }
        }
        foreach (NameCodec::flattenList($list, ['window_definition']) as $def) {
            $spec = NameCodec::firstChild($def, ['window_spec']);
            if ($spec !== null) {
                $this->exprBinder->bind($spec, $scope, $selectAliases);
            }
        }
    }
}
