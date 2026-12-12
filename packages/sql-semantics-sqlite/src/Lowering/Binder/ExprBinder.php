<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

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
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

use function strtoupper;

/**
 * Binds SQLite expression CST nodes to column references, parameters, subqueries, and inferred types.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class ExprBinder
{
    /**
     * Binds an `expr` CST node and returns its inferred `[TypeHint, Nullability]`.
     *
     * @param array<string, Field> $extraAliases Output aliases visible in ORDER BY / GROUP BY / HAVING
     * @return array{TypeHint, Nullability}
     */
    public static function bindExpr(
        Node $expr,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        string $sql,
        array $extraAliases = [],
    ): array {
        $children = $expr->children;
        if ($children === []) {
            return [TypeHint::unknown(), Nullability::Unknown];
        }
        $first = $children[0];
        if ($first instanceof Node && $first->name === 'term') {
            return self::bindTerm($first);
        }
        if ($first instanceof Token && $first->name === 'VARIABLE') {
            $builder->addParameter($first->text, NameCodec::spanOf($first));

            return [TypeHint::unknown(), Nullability::Unknown];
        }
        if (count($children) === 1 && $first instanceof Token) {
            return self::bindUnqualifiedIdent($first, $scope, $builder, $extraAliases);
        }
        if ($first instanceof Token && $first->name === 'CAST') {
            return ExprClauseBinder::bindCast($expr, $scope, $builder, $sql, $extraAliases);
        }
        if ($first instanceof Token && $first->name === 'CASE') {
            return ExprClauseBinder::bindCase($expr, $scope, $builder, $sql, $extraAliases);
        }
        if ($first instanceof Token && $first->name === 'EXISTS') {
            $sub = NameCodec::childNode($expr, 'select');
            if ($sub !== null) {
                $subScopeId = $builder->openScope($scope->id, QueryScopeKind::Subquery, NameCodec::spanOf($sub));
                SelectBinder::bindSelect($sub, $scope->child($subScopeId), $builder, $sql);
            }

            return [new TypeHint(TypeCategory::Boolean), Nullability::NonNull];
        }

        return self::bindComplexExpr($expr, $scope, $builder, $sql, $extraAliases);
    }

    /**
     * Handles qualified identifiers, function calls, subqueries, and operators inside an `expr` node.
     *
     * @param array<string, Field> $extraAliases
     * @return array{TypeHint, Nullability}
     */
    public static function bindComplexExpr(
        Node $expr,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        string $sql,
        array $extraAliases,
    ): array {
        $children = $expr->children;
        $first = $children[0];
        if ($first instanceof Node && $first->name === 'nm' && NameCodec::hasToken($expr, 'DOT')) {
            return self::bindQualifiedColumn($expr, $scope, $builder);
        }
        if ($first instanceof Token && isset($children[1]) && $children[1] instanceof Token && $children[1]->name === 'LP') {
            return ExprClauseBinder::bindFunctionCall($expr, $first, $scope, $builder, $sql, $extraAliases);
        }
        if ($first instanceof Token && $first->name === 'LP') {
            $sub = NameCodec::childNode($expr, 'select');
            if ($sub !== null) {
                $subScopeId = $builder->openScope($scope->id, QueryScopeKind::Subquery, NameCodec::spanOf($sub));
                $shape = SelectBinder::bindSelect($sub, $scope->child($subScopeId), $builder, $sql);
                $field = $shape->fields[0] ?? null;

                return [$field !== null ? $field->type : TypeHint::unknown(), Nullability::Nullable];
            }
            $inner = NameCodec::childNode($expr, 'expr');
            if ($inner !== null && NameCodec::childNode($expr, 'nexprlist') === null) {
                return self::bindExpr($inner, $scope, $builder, $sql, $extraAliases);
            }
        }

        return self::bindOperatorExpr($expr, $scope, $builder, $sql, $extraAliases);
    }

    /**
     * Binds operator, IN, BETWEEN, and row-value expressions.
     *
     * @param array<string, Field> $extraAliases
     * @return array{TypeHint, Nullability}
     */
    public static function bindOperatorExpr(
        Node $expr,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        string $sql,
        array $extraAliases,
    ): array {
        $levels = NameCodec::unroll($expr, static fn (Node $level): ?Node => self::leftOperatorOperand($level));
        $result = self::bindOperatorLevel($levels[0], null, $scope, $builder, $sql, $extraAliases);
        foreach (array_slice($levels, 1) as $level) {
            $result = self::bindOperatorLevel($level, $result, $scope, $builder, $sql, $extraAliases);
        }

        return $result;
    }

    /**
     * Answers the left operand of an operator expression when it is an operator expression too.
     *
     * The grammar nests a chain of operators such as `a OR b OR c` one level deeper for each operator, through the
     * left operand, so a chain is bound along that nesting rather than by recursion.
     */
    public static function leftOperatorOperand(Node $expr): ?Node
    {
        $left = $expr->children[0] ?? null;
        if (!$left instanceof Node || $left->name !== 'expr') {
            return null;
        }
        $leftFirst = $left->children[0] ?? null;

        return $leftFirst instanceof Node && $leftFirst->name === 'expr' ? $left : null;
    }

    /**
     * Binds the operands of one operator expression and infers its result.
     *
     * @param array{TypeHint, Nullability}|null $left The result of the left operand when the chain has bound it
     * @param array<string, Field> $extraAliases
     * @return array{TypeHint, Nullability}
     */
    public static function bindOperatorLevel(
        Node $expr,
        ?array $left,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        string $sql,
        array $extraAliases,
    ): array {
        $operandTypes = [];
        $hasSubquery = false;
        foreach ($expr->children as $i => $child) {
            if (!$child instanceof Node) {
                continue;
            }
            if ($child->name === 'expr') {
                $operandTypes[] = $i === 0 && $left !== null ? $left : self::bindExpr($child, $scope, $builder, $sql, $extraAliases);
            } elseif ($child->name === 'exprlist' || $child->name === 'nexprlist' || $child->name === 'paren_exprlist') {
                self::bindExprList($child, $scope, $builder, $sql, $extraAliases);
            } elseif ($child->name === 'select') {
                $subScopeId = $builder->openScope($scope->id, QueryScopeKind::Subquery, NameCodec::spanOf($child));
                SelectBinder::bindSelect($child, $scope->child($subScopeId), $builder, $sql);
                $hasSubquery = true;
            }
        }
        $inOp = NameCodec::childNode($expr, 'in_op');
        $nm = NameCodec::childNode($expr, 'nm');
        $dbnm = NameCodec::childNode($expr, 'dbnm');
        if ($inOp !== null && $nm !== null && $dbnm !== null) {
            ExprClauseBinder::bindInTable($nm, $dbnm, $scope, $builder);
        }

        return self::inferOperatorResult($expr, $operandTypes, $hasSubquery);
    }

    /**
     * Infers `[TypeHint, Nullability]` for an operator expression from its operator tokens and operands.
     *
     * @param list<array{TypeHint, Nullability}> $operandTypes
     * @return array{TypeHint, Nullability}
     */
    public static function inferOperatorResult(Node $expr, array $operandTypes, bool $hasSubquery): array
    {
        if (NameCodec::hasToken($expr, 'ISNULL') || NameCodec::hasToken($expr, 'NOTNULL') || NameCodec::hasToken($expr, 'IS')) {
            return [new TypeHint(TypeCategory::Boolean), Nullability::NonNull];
        }
        $anyNullable = false;
        foreach ($operandTypes as [, $null]) {
            if ($null !== Nullability::NonNull) {
                $anyNullable = true;
            }
        }
        $nullability = $anyNullable ? Nullability::Nullable : Nullability::NonNull;
        if ($hasSubquery || NameCodec::childNode($expr, 'in_op') !== null || NameCodec::childNode($expr, 'between_op') !== null || NameCodec::childNode($expr, 'likeop') !== null) {
            return [new TypeHint(TypeCategory::Boolean), $nullability];
        }
        foreach ($expr->children as $child) {
            if (!$child instanceof Token) {
                continue;
            }
            if (in_array($child->name, ['AND', 'OR', 'NOT', 'EQ', 'NE', 'LT', 'GT', 'LE', 'GE'], true)) {
                return [new TypeHint(TypeCategory::Boolean), $nullability];
            }
            if ($child->name === 'CONCAT') {
                return [new TypeHint(TypeCategory::Text), $nullability];
            }
        }

        return [$operandTypes[0][0] ?? TypeHint::unknown(), $nullability];
    }

    /**
     * Binds a literal `term` node.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bindTerm(Node $term): array
    {
        $tokens = $term->tokens();
        if ($tokens === []) {
            return [TypeHint::unknown(), Nullability::Unknown];
        }
        $tok = $tokens[0];
        if ($tok->name === 'NULL') {
            return [new TypeHint(TypeCategory::Null), Nullability::Nullable];
        }
        if ($tok->name === 'INTEGER' || $tok->name === 'QNUMBER') {
            return [new TypeHint(TypeCategory::Integer), Nullability::NonNull];
        }
        if ($tok->name === 'FLOAT') {
            return [new TypeHint(TypeCategory::Float), Nullability::NonNull];
        }
        if ($tok->name === 'BLOB') {
            return [new TypeHint(TypeCategory::Blob), Nullability::NonNull];
        }

        return [new TypeHint(TypeCategory::Text), Nullability::NonNull];
    }

    /**
     * Binds an unqualified identifier expression (`col` or SQLite boolean literal `TRUE`/`FALSE`).
     *
     * SQLite reads a double-quoted identifier that names no visible column as a string literal:
     * `SELECT "nosuch" FROM users` returns the text `nosuch` for every row instead of failing.
     *
     * @param array<string, Field> $extraAliases
     * @return array{TypeHint, Nullability}
     */
    public static function bindUnqualifiedIdent(
        Token $token,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        array $extraAliases,
    ): array {
        $name = NameCodec::unquote($token->text);
        $span = NameCodec::spanOf($token);
        $resolved = $scope->resolveUnqualifiedColumn($name);
        if ($resolved['status'] === 'unique' && $resolved['field'] !== null && $resolved['relation'] !== null) {
            $field = $resolved['field'];
            $kind = $resolved['relation']->resolutionKindFor($name);
            $builder->addColumn(new ColumnReference(
                $span,
                null,
                $name,
                $kind,
                $field->sourceTable,
                $field->sourceColumn,
                $field->type,
                $field->nullability,
                $scope->id,
            ));

            return [$field->type, $field->nullability];
        }
        $aliasKey = NameCodec::normalize($name);
        if ($resolved['status'] !== 'ambiguous' && isset($extraAliases[$aliasKey])) {
            $aliasField = $extraAliases[$aliasKey];
            $builder->addColumn(new ColumnReference($span, null, $name, ColumnResolutionKind::OutputAlias, $aliasField->sourceTable, $aliasField->sourceColumn, $aliasField->type, $aliasField->nullability, $scope->id));

            return [$aliasField->type, $aliasField->nullability];
        }
        $upper = strtoupper($token->text);
        if (($resolved['status'] === 'missing' || $resolved['status'] === 'open') && ($upper === 'TRUE' || $upper === 'FALSE')) {
            return [new TypeHint(TypeCategory::Boolean), Nullability::NonNull];
        }
        if ($resolved['status'] === 'missing' && $token->text[0] === '"') {
            return [new TypeHint(TypeCategory::Text), Nullability::NonNull];
        }

        return self::recordUnqualifiedFailure($name, $span, $resolved['status'], $scope, $builder);
    }

    /**
     * Records an ambiguous, open, or missing unqualified column reference.
     *
     * @return array{TypeHint, Nullability}
     */
    public static function recordUnqualifiedFailure(
        string $name,
        Span $span,
        string $status,
        Scope $scope,
        StatementAnalysisBuilder $builder,
    ): array {
        if ($status === 'ambiguous') {
            $builder->addColumn(new ColumnReference($span, null, $name, ColumnResolutionKind::Ambiguous, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->id));
            $builder->addError(DiagnosticCode::AmbiguousColumn, "Column '{$name}' is ambiguous.", $span);

            return [TypeHint::unknown(), Nullability::Unknown];
        }
        if ($status === 'open') {
            $builder->addColumn(new ColumnReference($span, null, $name, ColumnResolutionKind::Undeclared, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->id));

            return [TypeHint::unknown(), Nullability::Unknown];
        }
        $builder->addColumn(new ColumnReference($span, null, $name, ColumnResolutionKind::Missing, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->id));
        $builder->addError(DiagnosticCode::UnknownColumn, "Column '{$name}' does not exist.", $span);

        return [TypeHint::unknown(), Nullability::Unknown];
    }

    /**
     * Binds a qualified column reference (`t.col` or `schema.t.col`).
     *
     * @return array{TypeHint, Nullability}
     */
    public static function bindQualifiedColumn(Node $expr, Scope $scope, StatementAnalysisBuilder $builder): array
    {
        $nms = NameCodec::childNodes($expr, 'nm');
        $span = NameCodec::spanOf($expr);
        if (count($nms) < 2) {
            return [TypeHint::unknown(), Nullability::Unknown];
        }
        $colName = NameCodec::extractName($nms[count($nms) - 1]);
        $qualifier = NameCodec::extractName($nms[count($nms) - 2]);
        $schema = count($nms) > 2 ? NameCodec::extractName($nms[0]) : null;
        $found = $scope->findQualifier($qualifier, $schema);
        if ($found === null) {
            $name = $schema !== null ? $schema . '.' . $qualifier : $qualifier;
            $builder->addColumn(new ColumnReference($span, $qualifier, $colName, ColumnResolutionKind::Missing, null, null, TypeHint::unknown(), Nullability::Unknown, $scope->id));
            $builder->addError(DiagnosticCode::UnknownTable, "Unknown qualifier '{$name}'.", $span);

            return [TypeHint::unknown(), Nullability::Unknown];
        }
        [$rel] = $found;
        $field = Scope::findFieldInRelation($rel, $colName);
        if ($field !== null) {
            $builder->addColumn(new ColumnReference($span, $qualifier, $colName, $rel->resolutionKindFor($colName), $field->sourceTable, $field->sourceColumn, $field->type, $field->nullability, $scope->id));

            return [$field->type, $field->nullability];
        }
        if (!$rel->shape->complete) {
            $builder->addColumn(new ColumnReference($span, $qualifier, $colName, ColumnResolutionKind::Undeclared, $rel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scope->id));

            return [TypeHint::unknown(), Nullability::Unknown];
        }
        $builder->addColumn(new ColumnReference($span, $qualifier, $colName, ColumnResolutionKind::Missing, $rel->tableDecl, null, TypeHint::unknown(), Nullability::Unknown, $scope->id));
        $builder->addError(DiagnosticCode::UnknownColumn, "Column '{$qualifier}.{$colName}' does not exist.", $span);

        return [TypeHint::unknown(), Nullability::Unknown];
    }

    /**
     * Binds all expressions inside an `exprlist`, `nexprlist`, or `paren_exprlist` node.
     *
     * @param array<string, Field> $extraAliases
     * @return list<array{TypeHint, Nullability}>
     */
    public static function bindExprList(Node $node, Scope $scope, StatementAnalysisBuilder $builder, string $sql, array $extraAliases = []): array
    {
        $results = [];
        $levels = NameCodec::unroll($node, static fn (Node $level): ?Node => NameCodec::childNode($level, 'nexprlist') ?? NameCodec::childNode($level, 'exprlist'));
        foreach ($levels as $level) {
            foreach (NameCodec::childNodes($level, 'expr') as $expr) {
                $results[] = self::bindExpr($expr, $scope, $builder, $sql, $extraAliases);
            }
        }

        return $results;
    }
}
