<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Lowering\Binder;

use function count;
use function in_array;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

use function str_contains;
use function strtolower;
use function strtoupper;
use function trim;

/**
 * Walks MySQL expression CST subtrees to bind column references, parameters, subqueries, and infer coarse types.
 *
 * @visibility SqlSemantics\Platform\MySql\Lowering
 */
final class ExprBinder
{
    /**
     * Creates an expression binder backed by the shared statement analysis builder and query binder.
     *
     * @param StatementAnalysisBuilder $builder      Accumulator for column references, parameters, and diagnostics.
     * @param SelectBinder   $selectBinder Query binder for scalar and predicate subqueries.
     */
    public function __construct(
        private readonly StatementAnalysisBuilder $builder,
        private readonly SelectBinder $selectBinder,
    ) {
    }

    /**
     * Binds an expression node and returns coarse type, nullability, and direct column lineage if any.
     *
     * @param array<string, Field> $selectAliases Optional map of lowercase SELECT aliases visible in GROUP BY / HAVING / ORDER BY
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function bind(Node $node, Scope $scope, array $selectAliases = []): array
    {
        if ($node->name === 'simple_expr' && ($node->children[0] ?? null) instanceof Token && strtoupper($node->children[0]->text) === 'VALUES') {
            return $this->bindGeneric($node, $scope->withoutRowAlias(), $selectAliases);
        }

        return match ($node->name) {
            'simple_ident', 'simple_ident_q', 'simple_ident_nospvar' => $this->bindColumnRef($node, $scope, $selectAliases),
            'subquery', 'table_subquery', 'query_expression', 'query_expression_parens', 'select_init' => $this->bindSubquery($node, $scope),
            'literal_or_null', 'literal', 'NUM_literal', 'text_literal', 'temporal_literal', 'null_literal', 'bool_literal' => $this->inferLiteral($node),
            'function_call_keyword', 'function_call_nonkeyword', 'function_call_generic', 'function_call_conflict', 'sum_expr', 'window_func_call' => $this->bindFunctionCall($node, $scope, $selectAliases),
            'param_marker' => $this->bindParamNode($node),
            default => $this->bindGeneric($node, $scope, $selectAliases),
        };
    }

    /**
     * Binds a column reference (`col`, `t.col`, `db.t.col`).
     *
     * @param array<string, Field> $selectAliases
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function bindColumnRef(Node $node, Scope $scope, array $selectAliases = []): array
    {
        $parts = NameCodec::identParts($node);
        $span = NameCodec::spanOf($node);
        if (count($parts) === 0) {
            return $this->unknownResult();
        }
        if (count($parts) === 1) {
            return $this->bindUnqualifiedColumn($parts[0], $span, $scope, $selectAliases);
        }
        $column = $parts[count($parts) - 1];
        $qualifier = $parts[count($parts) - 2];
        $schema = count($parts) > 2 && $parts[0] !== '' ? $parts[0] : null;

        return $this->bindQualifiedColumn($qualifier, $column, $span, $scope, $schema);
    }

    /**
     * Resolves an unqualified column reference against visible FROM relations, outer scopes, or SELECT aliases.
     *
     * @param array<string, Field> $selectAliases
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function bindUnqualifiedColumn(string $column, \SqlSemantics\Span $span, Scope $scope, array $selectAliases): array
    {
        $res = $scope->resolveUnqualifiedColumn($column);
        if ($res['status'] === 'unique' && $res['relation'] !== null && $res['field'] !== null) {
            $rel = $res['relation'];
            $field = $res['field'];
            $this->builder->addColumn(new ColumnReference(
                $span,
                null,
                $column,
                $rel->resolutionKindFor($column),
                $rel->tableDecl,
                $field->sourceColumn,
                $field->type,
                $field->nullability,
                $scope->scopeId,
            ));

            return ['type' => $field->type, 'nullability' => $field->nullability, 'sourceTable' => $field->sourceTable, 'sourceColumn' => $field->sourceColumn];
        }
        if ($res['status'] === 'ambiguous') {
            $this->builder->addColumn(new ColumnReference($span, null, $column, ColumnResolutionKind::Ambiguous, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));
            $this->builder->addError(DiagnosticCode::AmbiguousColumn, sprintf("Column '%s' is ambiguous.", $column), $span);

            return $this->unknownResult();
        }
        $aliasField = $selectAliases[strtolower($column)] ?? null;
        if ($aliasField !== null) {
            $this->builder->addColumn(new ColumnReference($span, null, $column, ColumnResolutionKind::OutputAlias, $aliasField->sourceTable, $aliasField->sourceColumn, $aliasField->type, $aliasField->nullability, $scope->scopeId));

            return ['type' => $aliasField->type, 'nullability' => $aliasField->nullability, 'sourceTable' => $aliasField->sourceTable, 'sourceColumn' => $aliasField->sourceColumn];
        }
        if ($res['status'] === 'open' || !$scope->catalog->complete) {
            $this->builder->addColumn(new ColumnReference($span, null, $column, ColumnResolutionKind::Undeclared, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));

            return $this->unknownResult();
        }
        $this->builder->addColumn(new ColumnReference($span, null, $column, ColumnResolutionKind::Missing, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));
        $this->builder->addError(DiagnosticCode::UnknownColumn, sprintf("Unknown column '%s'.", $column), $span);

        return $this->unknownResult();
    }

    /**
     * Resolves a qualified column reference (`qualifier.column`, or `db.qualifier.column` when `$schema` names the database).
     *
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function bindQualifiedColumn(string $qualifier, string $column, \SqlSemantics\Span $span, Scope $scope, ?string $schema = null): array
    {
        $found = $scope->findQualifier($qualifier, $schema);
        if ($found === null) {
            $this->builder->addColumn(new ColumnReference($span, $qualifier, $column, ColumnResolutionKind::Missing, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));
            $this->builder->addError(DiagnosticCode::UnknownTable, sprintf("Unknown table qualifier '%s'.", $schema !== null ? $schema . '.' . $qualifier : $qualifier), $span);

            return $this->unknownResult();
        }
        $rel = $found[0];
        $field = Scope::findFieldInRelation($rel, $column);
        if ($field !== null) {
            $this->builder->addColumn(new ColumnReference(
                $span,
                $qualifier,
                $column,
                $rel->resolutionKindFor($column),
                $rel->tableDecl,
                $field->sourceColumn,
                $field->type,
                $field->nullability,
                $scope->scopeId,
            ));

            return ['type' => $field->type, 'nullability' => $field->nullability, 'sourceTable' => $field->sourceTable, 'sourceColumn' => $field->sourceColumn];
        }
        if (!$rel->shape->complete) {
            $this->builder->addColumn(new ColumnReference($span, $qualifier, $column, ColumnResolutionKind::Undeclared, $rel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));

            return $this->unknownResult();
        }
        $this->builder->addColumn(new ColumnReference($span, $qualifier, $column, ColumnResolutionKind::Missing, $rel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));
        $this->builder->addError(DiagnosticCode::UnknownColumn, sprintf("Unknown column '%s.%s'.", $qualifier, $column), $span);

        return $this->unknownResult();
    }

    /**
     * Binds a scalar or predicate subquery in a child scope.
     *
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function bindSubquery(Node $node, Scope $scope): array
    {
        $bodyNode = NameCodec::unwrapQueryBody($node);
        $subScopeId = $this->builder->openScope(QueryScopeKind::Subquery, NameCodec::spanOf($bodyNode), $scope->scopeId);
        $shape = $this->selectBinder->bindQuery($node, $scope->child($subScopeId));
        if ($shape !== null && count($shape->fields) === 1) {
            return [
                'type' => $shape->fields[0]->type,
                'nullability' => Nullability::Nullable,
                'sourceTable' => null,
                'sourceColumn' => null,
            ];
        }

        return $this->unknownResult();
    }

    /**
     * Infers type and nullability for a MySQL literal node.
     *
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function inferLiteral(Node $node): array
    {
        $raw = trim($node->toString(), " \n\r\t\v\x00");
        $upper = strtoupper($raw);
        if ($upper === 'NULL') {
            return ['type' => TypeHint::unknown(), 'nullability' => Nullability::Nullable, 'sourceTable' => null, 'sourceColumn' => null];
        }
        if ($upper === 'TRUE' || $upper === 'FALSE') {
            return ['type' => new TypeHint(TypeCategory::Boolean), 'nullability' => Nullability::NonNull, 'sourceTable' => null, 'sourceColumn' => null];
        }
        if ($node->name === 'text_literal' || ($raw !== '' && ($raw[0] === '\'' || $raw[0] === '"'))) {
            return ['type' => new TypeHint(TypeCategory::Text), 'nullability' => Nullability::NonNull, 'sourceTable' => null, 'sourceColumn' => null];
        }
        if ($node->name === 'NUM_literal' || $node->name === 'literal' || $node->name === 'literal_or_null') {
            $firstChild = NameCodec::firstChild($node, ['literal', 'NUM_literal', 'text_literal', 'temporal_literal', 'null_literal', 'bool_literal']);
            if ($firstChild !== null) {
                return $this->inferLiteral($firstChild);
            }
            if (str_contains($raw, '.') || str_contains($upper, 'E')) {
                return ['type' => new TypeHint(TypeCategory::Numeric), 'nullability' => Nullability::NonNull, 'sourceTable' => null, 'sourceColumn' => null];
            }
            if (preg_match('/\A[+-]?\d+\z/', $raw) === 1) {
                return ['type' => new TypeHint(TypeCategory::Integer), 'nullability' => Nullability::NonNull, 'sourceTable' => null, 'sourceColumn' => null];
            }
        }

        return ['type' => TypeHint::unknown(), 'nullability' => Nullability::NonNull, 'sourceTable' => null, 'sourceColumn' => null];
    }

    /**
     * Binds a MySQL function, aggregate, or window function call and infers its return type.
     *
     * @param array<string, Field> $selectAliases
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function bindFunctionCall(Node $node, Scope $scope, array $selectAliases): array
    {
        $tokens = NameCodec::tokens($node);
        $funcName = $tokens !== [] ? strtoupper($tokens[0]->text) : '';
        foreach ($node->children as $child) {
            if ($child instanceof Node && $child->name !== 'ident' && $child->name !== 'IDENT_sys') {
                $this->bind($child, $scope, $selectAliases);
            } elseif ($child instanceof Token && $this->isParamToken($child)) {
                $this->builder->addParameter($child->text, NameCodec::spanOf($child));
            }
        }
        if ($funcName === 'CAST' || $funcName === 'CONVERT') {
            $castType = NameCodec::firstChild($node, ['cast_type']);
            if ($castType !== null) {
                return ['type' => TypeMapper::fromDeclaredType($castType->toString()), 'nullability' => Nullability::Unknown, 'sourceTable' => null, 'sourceColumn' => null];
            }
        }
        $type = TypeMapper::fromFunctionName($funcName);
        $nullability = $funcName === 'COUNT' ? Nullability::NonNull : Nullability::Unknown;

        return ['type' => $type, 'nullability' => $nullability, 'sourceTable' => null, 'sourceColumn' => null];
    }

    /**
     * Records a `param_marker` CST node as a parameter reference.
     *
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function bindParamNode(Node $node): array
    {
        $this->builder->addParameter(trim($node->toString(), " \n\r\t\v\x00"), NameCodec::spanOf($node));

        return $this->unknownResult();
    }

    /**
     * Recursively binds child CST nodes of any wrapper or operator expression node.
     *
     * @param array<string, Field> $selectAliases
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function bindGeneric(Node $node, Scope $scope, array $selectAliases): array
    {
        if (count($node->children) === 1 && $node->children[0] instanceof Node) {
            return $this->bind($node->children[0], $scope, $selectAliases);
        }
        $last = $this->unknownResult();
        $hasComparison = false;
        foreach ($node->children as $child) {
            if ($child instanceof Node) {
                if ($child->name === 'comp_op') {
                    $hasComparison = true;
                    continue;
                }
                if ($child->name === 'simple_ident' && in_array($node->name, ['window_spec', 'opt_window_name'], true)) {
                    continue;
                }
                $last = $this->bind($child, $scope, $selectAliases);
            } elseif ($this->isParamToken($child)) {
                $this->builder->addParameter($child->text, NameCodec::spanOf($child));
            } elseif (in_array(strtoupper($child->text), ['AND', 'OR', 'XOR', 'NOT', 'IS', 'LIKE', 'IN', 'BETWEEN', 'EXISTS', '=', '<>', '!=', '<', '>', '<=', '>=', '<=>'], true)) {
                $hasComparison = true;
            }
        }
        if ($hasComparison) {
            return ['type' => new TypeHint(TypeCategory::Boolean), 'nullability' => Nullability::Unknown, 'sourceTable' => null, 'sourceColumn' => null];
        }
        if (count($node->children) === 3 && $node->children[0] instanceof Token && $node->children[0]->text === '(' && $node->children[1] instanceof Node) {
            return $last;
        }

        return ['type' => $last['type'], 'nullability' => Nullability::Unknown, 'sourceTable' => null, 'sourceColumn' => null];
    }

    /**
     * Reports whether a token is a MySQL positional (`?`) or named (`:name`) parameter marker.
     */
    public function isParamToken(Token $token): bool
    {
        if ($token->text === '?') {
            return true;
        }

        return $token->text !== '' && $token->text[0] === ':' && strlen($token->text) > 1 && $token->text !== ':=';
    }

    /**
     * Answers an untyped expression binding result.
     *
     * @return array{type: TypeHint, nullability: Nullability, sourceTable: ?\SqlSemantics\Schema\TableDeclaration, sourceColumn: ?\SqlSemantics\Schema\ColumnDeclaration}
     */
    public function unknownResult(): array
    {
        return ['type' => TypeHint::unknown(), 'nullability' => Nullability::Unknown, 'sourceTable' => null, 'sourceColumn' => null];
    }

    /**
     * Binds all expressions inside an arbitrary list of child CST nodes.
     *
     * @param list<Node|Token> $children
     * @param array<string, Field> $selectAliases
     */
    public function bindChildren(array $children, Scope $scope, array $selectAliases = []): void
    {
        foreach ($children as $child) {
            if ($child instanceof Node) {
                $this->bind($child, $scope, $selectAliases);
            } elseif ($this->isParamToken($child)) {
                $this->builder->addParameter($child->text, NameCodec::spanOf($child));
            }
        }
    }
}
