<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Lowering\Binder;

use function count;
use function end;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\QueryScopeKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\Platform\PostgreSql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\PostgreSql\Lowering\TypeMapper;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

/**
 * Binds PostgreSQL expression CST nodes (`a_expr`, `c_expr`, `columnref`, `func_expr`, subqueries, parameters).
 *
 * @visibility SqlSemantics\Platform\PostgreSql\Lowering
 */
final class ExprBinder
{
    /**
     * Binds an expression subtree and returns its inferred `[TypeHint, Nullability]`.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bind(Node $expr, Scope $scope, StatementAnalysisBuilder $builder, string $sql, ?RowShape $outputShape = null): array
    {
        if ($expr->name === 'columnref') {
            return self::bindColumnRef($expr, $scope, $builder, $outputShape);
        }
        if ($expr->name === 'AexprConst') {
            $type = TypeMapper::fromConstNode($expr);

            return [$type, $type->category === TypeCategory::Null ? Nullability::Nullable : Nullability::NonNull];
        }
        if ($expr->name === 'select_with_parens' || $expr->name === 'SelectStmt') {
            $bodySpan = NameCodec::spanOf(NameCodec::unwrapSelectBody($expr));
            $subScopeId = $builder->openScope(QueryScopeKind::Subquery, $scope->scopeId, $bodySpan);
            $shape = SelectBinder::bindSelect($expr, $scope->child()->withScopeId($subScopeId), $builder, $sql);
            $first = $shape->fields[0] ?? null;

            return [$first !== null ? $first->type : TypeHint::unknown(), Nullability::Nullable];
        }
        if ($expr->name === 'a_expr' && NameCodec::hasToken($expr, 'TYPECAST')) {
            return self::bindTypecast($expr, $scope, $builder, $sql, $outputShape);
        }
        if ($expr->name === 'func_expr' || $expr->name === 'func_expr_common_subexpr') {
            return self::bindFuncExpr($expr, $scope, $builder, $sql, $outputShape);
        }
        if ($expr->name === 'case_expr') {
            foreach ($expr->children as $child) {
                if ($child instanceof Node) {
                    self::bind($child, $scope, $builder, $sql, $outputShape);
                }
            }

            return [TypeHint::unknown(), Nullability::Nullable];
        }

        return self::bindComposite($expr, $scope, $builder, $sql, $outputShape);
    }

    /**
     * Collects parameter placeholders (`$1`, `:name`) in any subtree that is not expression-bound.
     */
    public static function bindParametersIn(Node $node, StatementAnalysisBuilder $builder): void
    {
        foreach ($node->tokens() as $token) {
            if ($token->name === 'PARAM') {
                $builder->addParameter($token->text, NameCodec::spanOf($token));
            }
        }
    }

    /**
     * Extracts the PostgreSQL default output column name for an unaliased SELECT expression.
     */
    public static function inferOutputName(Node $expr): string
    {
        $directCol = self::singleColumnRef($expr);
        if ($directCol !== null) {
            $parts = NameCodec::dottedParts($directCol);

            return $parts !== [] ? $parts[count($parts) - 1] : '?column?';
        }
        $funcName = self::topLevelFuncName($expr);
        if ($funcName !== null) {
            return $funcName;
        }
        if ($expr->name === 'a_expr' && NameCodec::hasToken($expr, 'TYPECAST')) {
            $lhs = NameCodec::childNode($expr, 'a_expr');
            if ($lhs !== null) {
                $inner = self::inferOutputName($lhs);
                if ($inner !== '?column?') {
                    return $inner;
                }
            }
            $typeNode = NameCodec::childNode($expr, 'Typename');
            if ($typeNode !== null) {
                $parts = NameCodec::dottedParts($typeNode);

                return $parts !== [] ? $parts[count($parts) - 1] : '?column?';
            }
        }

        return '?column?';
    }

    /**
     * Binds a composite expression node, traversing child nodes and recording any `$N` parameter tokens.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bindComposite(Node $expr, Scope $scope, StatementAnalysisBuilder $builder, string $sql, ?RowShape $outputShape): array
    {
        $last = [TypeHint::unknown(), Nullability::Unknown];
        $childExprCount = 0;
        foreach ($expr->children as $child) {
            if ($child instanceof Token) {
                if ($child->name === 'PARAM') {
                    $builder->addParameter($child->text, NameCodec::spanOf($child));
                }
                continue;
            }
            $last = self::bind($child, $scope, $builder, $sql, $outputShape);
            ++$childExprCount;
        }
        if ($childExprCount === 1) {
            return $last;
        }
        if ($expr->name === 'a_expr' && self::isBooleanOperator($expr)) {
            return [new TypeHint(TypeCategory::Boolean), Nullability::Unknown];
        }

        return [TypeHint::unknown(), Nullability::Unknown];
    }

    /**
     * Binds a PostgreSQL `expr::type` typecast expression.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bindTypecast(Node $expr, Scope $scope, StatementAnalysisBuilder $builder, string $sql, ?RowShape $outputShape): array
    {
        $innerNullability = Nullability::Unknown;
        foreach ($expr->children as $child) {
            if ($child instanceof Node && $child->name !== 'Typename') {
                [, $innerNullability] = self::bind($child, $scope, $builder, $sql, $outputShape);
            }
        }
        $typeNode = NameCodec::childNode($expr, 'Typename');
        $type = $typeNode !== null ? TypeMapper::fromDeclaredType(TypeMapper::typeText($typeNode)) : TypeHint::unknown();

        return [$type, $innerNullability];
    }

    /**
     * Binds a PostgreSQL `func_expr` or `func_expr_common_subexpr` node.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bindFuncExpr(Node $expr, Scope $scope, StatementAnalysisBuilder $builder, string $sql, ?RowShape $outputShape): array
    {
        $argTypes = [];
        $app = null;
        foreach ($expr->children as $child) {
            if (!$child instanceof Node || $child->name === 'func_name' || $child->name === 'Typename') {
                continue;
            }
            if ($child->name !== 'func_application') {
                self::bind($child, $scope, $builder, $sql, $outputShape);
                continue;
            }
            $app = $child;
            $argTypes = FunctionCallBinder::bindApplication($child, $scope, $builder, $sql, $outputShape);
        }
        $funcName = self::topLevelFuncName($expr);
        if ($funcName === 'count') {
            return [new TypeHint(TypeCategory::Integer, 'bigint'), Nullability::NonNull];
        }
        $catalogName = $app !== null ? FunctionCallBinder::catalogName($app) : null;
        $type = $catalogName !== null ? TypeMapper::fromFunctionCall($catalogName, $argTypes) : TypeHint::unknown();
        if ($type->category !== TypeCategory::Unknown) {
            return [$type, Nullability::Unknown];
        }
        if ($funcName === 'cast' || $funcName === 'treat') {
            $typeNode = NameCodec::childNode($expr, 'Typename');
            if ($typeNode !== null) {
                return [TypeMapper::fromDeclaredType(TypeMapper::typeText($typeNode)), Nullability::Unknown];
            }
        }

        return [TypeHint::unknown(), Nullability::Unknown];
    }

    /**
     * Binds a `columnref` CST node (qualified or unqualified) against `$scope` and optional SELECT output shape.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bindColumnRef(Node $colRef, Scope $scope, StatementAnalysisBuilder $builder, ?RowShape $outputShape): array
    {
        $tokens = $colRef->tokens();
        if ($tokens !== [] && end($tokens)->text === '*') {
            return [TypeHint::unknown(), Nullability::Unknown];
        }
        $parts = NameCodec::dottedParts($colRef);
        if ($parts === []) {
            return [TypeHint::unknown(), Nullability::Unknown];
        }
        $span = NameCodec::spanOf($colRef);
        $count = count($parts);
        if ($count === 3 && $scope->findQualifier($parts[1], $parts[0]) === null && $scope->findQualifier($parts[0]) !== null) {
            self::bindQualifiedColumn($parts[0], $parts[1], $span, $scope, $builder);

            return [TypeHint::unknown(), Nullability::Unknown];
        }
        if ($count >= 2) {
            return self::bindQualifiedColumn($parts[$count - 2], $parts[$count - 1], $span, $scope, $builder, $count === 3 ? $parts[0] : null);
        }

        return self::bindUnqualifiedColumn($parts[0], $span, $scope, $builder, $outputShape);
    }

    /**
     * Resolves a qualified `qualifier.column` reference (`schema.qualifier.column` when `$schema` is given) and records it in `$builder`.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bindQualifiedColumn(string $qualifier, string $colName, \SqlSemantics\Span $span, Scope $scope, StatementAnalysisBuilder $builder, ?string $schema = null): array
    {
        $found = $scope->findQualifier($qualifier, $schema);
        if ($found === null) {
            $builder->addColumn(new ColumnReference($span, $qualifier, $colName, ColumnResolutionKind::Missing, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));
            $builder->addError(DiagnosticCode::UnknownTable, 'Unknown table qualifier "' . ($schema !== null ? $schema . '.' . $qualifier : $qualifier) . '"', $span);

            return [TypeHint::unknown(), Nullability::Unknown];
        }
        $rel = $found[0];
        $field = Scope::findFieldInRelation($rel, $colName);
        if ($field !== null) {
            $builder->addColumn(new ColumnReference($span, $qualifier, $colName, $rel->resolutionKindFor($colName), $field->sourceTable, $field->sourceColumn, $field->type, $field->nullability, $scope->scopeId));

            return [$field->type, $field->nullability];
        }
        $kind = $rel->shape->complete ? ColumnResolutionKind::Missing : ColumnResolutionKind::Undeclared;
        $builder->addColumn(new ColumnReference($span, $qualifier, $colName, $kind, $rel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));
        if ($rel->shape->complete) {
            $builder->addError(DiagnosticCode::UnknownColumn, 'Unknown column "' . $qualifier . '.' . $colName . '"', $span);
        }

        return [TypeHint::unknown(), Nullability::Unknown];
    }

    /**
     * Resolves an unqualified column reference against visible FROM relations and optional SELECT output aliases.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bindUnqualifiedColumn(string $colName, \SqlSemantics\Span $span, Scope $scope, StatementAnalysisBuilder $builder, ?RowShape $outputShape): array
    {
        $res = $scope->resolveUnqualifiedColumn($colName);
        if ($res['status'] === 'unique' && $res['relation'] !== null && $res['field'] !== null) {
            $field = $res['field'];
            $builder->addColumn(new ColumnReference($span, null, $colName, $res['relation']->resolutionKindFor($colName), $field->sourceTable, $field->sourceColumn, $field->type, $field->nullability, $scope->scopeId));

            return [$field->type, $field->nullability];
        }
        if ($res['status'] === 'ambiguous') {
            $builder->addColumn(new ColumnReference($span, null, $colName, ColumnResolutionKind::Ambiguous, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));
            $builder->addError(DiagnosticCode::AmbiguousColumn, 'Column reference "' . $colName . '" is ambiguous', $span);

            return [TypeHint::unknown(), Nullability::Unknown];
        }
        if ($outputShape !== null) {
            $aliasMatches = $outputShape->matching($colName, false);
            if (count($aliasMatches) === 1) {
                $field = $aliasMatches[0];
                $builder->addColumn(new ColumnReference($span, null, $colName, ColumnResolutionKind::OutputAlias, $field->sourceTable, $field->sourceColumn, $field->type, $field->nullability, $scope->scopeId));

                return [$field->type, $field->nullability];
            }
        }
        $kind = $res['status'] === 'open' ? ColumnResolutionKind::Undeclared : ColumnResolutionKind::Missing;
        $builder->addColumn(new ColumnReference($span, null, $colName, $kind, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->scopeId));
        if ($kind === ColumnResolutionKind::Missing) {
            $builder->addError(DiagnosticCode::UnknownColumn, 'Column "' . $colName . '" does not exist', $span);
        }

        return [TypeHint::unknown(), Nullability::Unknown];
    }

    /**
     * Unwraps a trivial expression wrapper chain to a single `columnref` node, or null.
     */
    public static function singleColumnRef(Node $node): ?Node
    {
        if ($node->name === 'columnref') {
            return $node;
        }
        if ($node->name === 'a_expr' || $node->name === 'c_expr') {
            $nodeChildren = [];
            foreach ($node->children as $child) {
                if ($child instanceof Node) {
                    $nodeChildren[] = $child;
                } elseif ($child->text !== '(' && $child->text !== ')') {
                    return null;
                }
            }
            if (count($nodeChildren) === 1) {
                return self::singleColumnRef($nodeChildren[0]);
            }
        }

        return null;
    }

    /**
     * Extracts the lowercase function name if `$node` is a top-level function call expression.
     */
    public static function topLevelFuncName(Node $node): ?string
    {
        if ($node->name === 'func_expr' || $node->name === 'func_expr_common_subexpr') {
            $app = NameCodec::childNode($node, 'func_application');
            if ($app !== null) {
                $fn = NameCodec::childNode($app, 'func_name');
                if ($fn !== null) {
                    $parts = NameCodec::dottedParts($fn);

                    return $parts !== [] ? $parts[count($parts) - 1] : null;
                }
            }
            $tokens = $node->tokens();

            return $tokens !== [] ? NameCodec::unquote($tokens[0]->text) : null;
        }
        if (($node->name === 'a_expr' || $node->name === 'c_expr') && count($node->children) === 1 && $node->children[0] instanceof Node) {
            return self::topLevelFuncName($node->children[0]);
        }

        return null;
    }

    /**
     * Reports whether an `a_expr` node directly applies a boolean comparison or logical operator.
     */
    public static function isBooleanOperator(Node $expr): bool
    {
        foreach ($expr->children as $child) {
            if ($child instanceof Token && ($child->name === 'AND' || $child->name === 'OR' || $child->name === 'NOT' || $child->name === 'IS' || $child->name === 'IN_P' || $child->name === 'LIKE' || $child->name === 'ILIKE' || $child->name === 'BETWEEN' || $child->text === '=' || $child->text === '<' || $child->text === '>' || $child->name === 'NOT_EQUALS' || $child->name === 'LESS_EQUALS' || $child->name === 'GREATER_EQUALS')) {
                return true;
            }
        }

        return false;
    }
}
