<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\Sqlite\Lowering\Binder;

use SqlParser\Lexer\Token;
use SqlParser\Parser\Node;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

/**
 * Binds CAST, CASE, function calls, window specs, sort lists, and `IN table` expressions.
 *
 * @visibility SqlSemantics\Platform\Sqlite\Lowering
 */
final class ExprClauseBinder
{
    /**
     * Binds a `CAST(expr AS type)` expression.
     *
     * @param array<string, Field> $extraAliases
     * @return array{TypeHint, Nullability}
     */
    public static function bindCast(Node $expr, Scope $scope, StatementAnalysisBuilder $builder, string $sql, array $extraAliases): array
    {
        $inner = NameCodec::childNode($expr, 'expr');
        $nullability = Nullability::Unknown;
        if ($inner !== null) {
            [, $nullability] = ExprBinder::bindExpr($inner, $scope, $builder, $sql, $extraAliases);
        }
        $rawType = TypeMapper::extractRawType(NameCodec::childNode($expr, 'typetoken'));

        return [TypeMapper::fromDeclaredType($rawType), $nullability];
    }

    /**
     * Binds a `CASE ... WHEN ... THEN ... ELSE ... END` expression.
     *
     * @param array<string, Field> $extraAliases
     * @return array{TypeHint, Nullability}
     */
    public static function bindCase(Node $expr, Scope $scope, StatementAnalysisBuilder $builder, string $sql, array $extraAliases): array
    {
        $operand = NameCodec::childNode($expr, 'case_operand');
        if ($operand !== null) {
            $opExpr = NameCodec::childNode($operand, 'expr');
            if ($opExpr !== null) {
                ExprBinder::bindExpr($opExpr, $scope, $builder, $sql, $extraAliases);
            }
        }
        $resultType = TypeHint::unknown();
        $whenList = NameCodec::childNode($expr, 'case_exprlist');
        if ($whenList !== null) {
            $resultType = self::bindCaseBranches($whenList, $scope, $builder, $sql, $extraAliases);
        }
        $elseNode = NameCodec::childNode($expr, 'case_else');
        $hasElse = false;
        if ($elseNode !== null) {
            $elseExpr = NameCodec::childNode($elseNode, 'expr');
            if ($elseExpr !== null) {
                $hasElse = true;
                [$elseType] = ExprBinder::bindExpr($elseExpr, $scope, $builder, $sql, $extraAliases);
                if ($resultType->category === TypeCategory::Unknown) {
                    $resultType = $elseType;
                }
            }
        }

        return [$resultType, $hasElse ? Nullability::Unknown : Nullability::Nullable];
    }

    /**
     * Walks a left-recursive `case_exprlist` node and binds all WHEN/THEN expressions.
     *
     * @param array<string, Field> $extraAliases
     */
    public static function bindCaseBranches(Node $node, Scope $scope, StatementAnalysisBuilder $builder, string $sql, array $extraAliases): TypeHint
    {
        $type = TypeHint::unknown();
        $prev = NameCodec::childNode($node, 'case_exprlist');
        if ($prev !== null) {
            $type = self::bindCaseBranches($prev, $scope, $builder, $sql, $extraAliases);
        }
        $exprs = NameCodec::childNodes($node, 'expr');
        if (isset($exprs[0])) {
            ExprBinder::bindExpr($exprs[0], $scope, $builder, $sql, $extraAliases);
        }
        if (isset($exprs[1])) {
            [$thenType] = ExprBinder::bindExpr($exprs[1], $scope, $builder, $sql, $extraAliases);
            if ($type->category === TypeCategory::Unknown) {
                $type = $thenType;
            }
        }

        return $type;
    }

    /**
     * Binds a function call expression including arguments, ORDER BY, FILTER, and OVER clauses.
     *
     * @param array<string, Field> $extraAliases
     * @return array{TypeHint, Nullability}
     */
    public static function bindFunctionCall(
        Node $expr,
        Token $fnToken,
        Scope $scope,
        StatementAnalysisBuilder $builder,
        string $sql,
        array $extraAliases,
    ): array {
        $argTypes = [];
        $exprList = NameCodec::childNode($expr, 'exprlist');
        if ($exprList !== null) {
            $argTypes = ExprBinder::bindExprList($exprList, $scope, $builder, $sql, $extraAliases);
        }
        $sortList = NameCodec::childNode($expr, 'sortlist');
        if ($sortList !== null) {
            self::bindSortList($sortList, $scope, $builder, $sql, $extraAliases);
        }
        $filterOver = NameCodec::childNode($expr, 'filter_over');
        if ($filterOver !== null) {
            self::bindFilterOver($filterOver, $scope, $builder, $sql, $extraAliases);
        }

        return TypeMapper::forFunction(NameCodec::unquote($fnToken->text), $argTypes);
    }

    /**
     * Binds all expressions inside a `sortlist` node.
     *
     * @param array<string, Field> $extraAliases
     */
    public static function bindSortList(Node $sortList, Scope $scope, StatementAnalysisBuilder $builder, string $sql, array $extraAliases = []): void
    {
        $prev = NameCodec::childNode($sortList, 'sortlist');
        if ($prev !== null) {
            self::bindSortList($prev, $scope, $builder, $sql, $extraAliases);
        }
        $expr = NameCodec::childNode($sortList, 'expr');
        if ($expr !== null) {
            ExprBinder::bindExpr($expr, $scope, $builder, $sql, $extraAliases);
        }
    }

    /**
     * Binds expressions inside `FILTER (WHERE ...)` and `OVER (...)` clauses.
     *
     * @param array<string, Field> $extraAliases
     */
    public static function bindFilterOver(Node $filterOver, Scope $scope, StatementAnalysisBuilder $builder, string $sql, array $extraAliases = []): void
    {
        $filter = NameCodec::childNode($filterOver, 'filter_clause');
        if ($filter !== null) {
            $expr = NameCodec::childNode($filter, 'expr');
            if ($expr !== null) {
                ExprBinder::bindExpr($expr, $scope, $builder, $sql, $extraAliases);
            }
        }
        $over = NameCodec::childNode($filterOver, 'over_clause');
        if ($over !== null) {
            $window = NameCodec::childNode($over, 'window');
            if ($window !== null) {
                self::bindWindow($window, $scope, $builder, $sql, $extraAliases);
            }
        }
    }

    /**
     * Binds expressions inside a `window` specification (`PARTITION BY`, `ORDER BY`, frame bounds).
     *
     * @param array<string, Field> $extraAliases
     */
    public static function bindWindow(Node $window, Scope $scope, StatementAnalysisBuilder $builder, string $sql, array $extraAliases = []): void
    {
        $partition = NameCodec::childNode($window, 'nexprlist');
        if ($partition !== null) {
            ExprBinder::bindExprList($partition, $scope, $builder, $sql, $extraAliases);
        }
        $sort = NameCodec::childNode($window, 'sortlist');
        if ($sort !== null) {
            self::bindSortList($sort, $scope, $builder, $sql, $extraAliases);
        }
        $frame = NameCodec::childNode($window, 'frame_opt');
        if ($frame !== null) {
            foreach ($frame->find('expr') as $boundExpr) {
                ExprBinder::bindExpr($boundExpr, $scope, $builder, $sql, $extraAliases);
            }
        }
    }

    /**
     * Resolves a table referenced directly in SQLite's `expr IN table_name` shorthand.
     */
    public static function bindInTable(Node $nm, Node $dbnm, Scope $scope, StatementAnalysisBuilder $builder): void
    {
        $qname = NameCodec::fromNmAndDbnm($nm, $dbnm);
        $span = NameCodec::coverSpan([$nm, $dbnm]);
        if ($qname->schema === null) {
            $cte = $scope->findCte($qname->name);
            if ($cte !== null) {
                $builder->addTable(new TableReference($span, $qname, null, TableResolutionKind::CommonTable, null, $cte, false, $scope->id));

                return;
            }
        }
        $lookup = SchemaTables::resolve($scope->catalog, $qname);
        if ($lookup->kind === TableResolutionKind::Declared && $lookup->declaration !== null) {
            $builder->addTable(new TableReference($span, $qname, null, TableResolutionKind::Declared, $lookup->declaration, null, false, $scope->id));

            return;
        }
        if ($lookup->kind === TableResolutionKind::Undeclared) {
            $builder->addTable(new TableReference($span, $qname, null, TableResolutionKind::Undeclared, scopeId: $scope->id));

            return;
        }
        $builder->addTable(new TableReference($span, $qname, null, TableResolutionKind::Missing, scopeId: $scope->id));
        $builder->addError(DiagnosticCode::UnknownTable, "Table '{$qname->toString()}' does not exist.", $span);
    }
}
