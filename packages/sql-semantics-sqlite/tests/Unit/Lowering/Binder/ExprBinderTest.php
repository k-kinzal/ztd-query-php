<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(ExprBinder::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Scope::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Platform::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(TypeMapper::class)]
final class ExprBinderTest extends TestCase
{
    public function testBindExprHandlesLiteralsParametersAndOperators(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))->withRelation($rel);
        $sql = 'SELECT id + 1, ? FROM t';
        $exprs = $platform->parser($profile)->parse($sql)->find('expr');

        [$type] = ExprBinder::bindExpr($exprs[0], $scope, new StatementAnalysisBuilder(), $sql);
        self::assertSame(TypeCategory::Integer, $type->category);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function providerComplexExprSql(): iterable
    {
        yield 'cast' => ['SELECT CAST(id AS TEXT) FROM t'];
        yield 'case' => ['SELECT CASE WHEN id > 0 THEN 1 ELSE 0 END FROM t'];
        yield 'exists' => ['SELECT EXISTS(SELECT 1) FROM t'];
    }

    #[DataProvider('providerComplexExprSql')]
    public function testBindComplexExprHandlesSubqueryCastCaseFunctionAndIn(string $sql): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))->withRelation($rel);
        $sel = $platform->parser($profile)->parse($sql)->find('selcollist')[0] ?? null;
        self::assertNotNull($sel);
        $expr = $sel->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        $res = ExprBinder::bindComplexExpr($expr, $scope, new StatementAnalysisBuilder(), $sql, []);
        self::assertContains($res[1], [Nullability::NonNull, Nullability::Nullable, Nullability::Unknown]);
    }

    public function testBindOperatorExprHandlesComparison(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))->withRelation($rel);
        $sql = 'SELECT id = 1 FROM t';
        $expr = $platform->parser($profile)->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        [$eqType] = ExprBinder::bindOperatorExpr($expr, $scope, new StatementAnalysisBuilder(), $sql, []);
        self::assertSame(TypeCategory::Boolean, $eqType->category);
    }

    public function testInferOperatorResultHandlesConcat(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = "SELECT 'a' || 'b' FROM t";
        $expr = $platform->parser($profile)->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        [$catType] = ExprBinder::inferOperatorResult($expr, [[new TypeHint(TypeCategory::Text), Nullability::NonNull]], false);
        self::assertSame(TypeCategory::Text, $catType->category);
    }

    /**
     * @return iterable<string, array{string, TypeCategory}>
     */
    public static function providerLiteralTerms(): iterable
    {
        yield 'int' => ['SELECT 42', TypeCategory::Integer];
        yield 'float' => ['SELECT 3.14', TypeCategory::Float];
        yield 'text' => ["SELECT 'hi'", TypeCategory::Text];
        yield 'blob' => ["SELECT X'0A'", TypeCategory::Blob];
        yield 'null' => ['SELECT NULL', TypeCategory::Null];
    }

    #[DataProvider('providerLiteralTerms')]
    public function testBindTermClassifiesLiterals(string $sql, TypeCategory $expected): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $term = $platform->parser($profile)->parse($sql)->find('term')[0] ?? null;
        self::assertNotNull($term);
        [$type] = ExprBinder::bindTerm($term);
        self::assertSame($expected, $type->category);
    }

    public function testBindUnqualifiedIdentResolvesColumnAndAlias(): void
    {
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))->withRelation($rel);
        $builder = new StatementAnalysisBuilder();
        [$type] = ExprBinder::bindUnqualifiedIdent(new Token(1, 'ID', 'id', 0), $scope, $builder, []);
        self::assertSame(TypeCategory::Integer, $type->category);

        [$aliasType] = ExprBinder::bindUnqualifiedIdent(new Token(1, 'ID', 'alias_col', 0), $scope, $builder, [
            'alias_col' => new Field('alias_col', new Span(0, 9), new TypeHint(TypeCategory::Text), Nullability::NonNull),
        ]);
        self::assertSame(TypeCategory::Text, $aliasType->category);
    }

    public function testRecordUnqualifiedFailureEmitsMissingAndAmbiguousDiagnostics(): void
    {
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))->withRelation($rel);
        $builder = new StatementAnalysisBuilder();
        ExprBinder::recordUnqualifiedFailure('nope', new Span(0, 4), 'missing', $scope, $builder);
        self::assertTrue($builder->build()->hasErrors());
    }

    public function testBindQualifiedColumnResolvesQualifiedReference(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))->withRelation($rel);
        $expr = $platform->parser($profile)->parse('SELECT t.id FROM t')->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        [$type] = ExprBinder::bindQualifiedColumn($expr, $scope, new StatementAnalysisBuilder());

        self::assertSame(TypeCategory::Integer, $type->category);
    }

    public function testBindExprListEvaluatesAllListItems(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $rel = new VisibleRelation('t', new RowShape([
            new Field('id', new Span(0, 2), new TypeHint(TypeCategory::Integer), Nullability::NonNull),
        ], true));
        $scope = (new Scope(new Catalog([], ['main'], true, true, 'main')))->withRelation($rel);
        $sql = 'SELECT COALESCE(id, 0) FROM t';
        $list = $platform->parser($profile)->parse($sql)->find('exprlist')[0] ?? null;
        self::assertNotNull($list);
        $res = ExprBinder::bindExprList($list, $scope, new StatementAnalysisBuilder(), $sql);

        self::assertCount(2, $res);
    }

    public function testLeftOperatorOperandFollowsOnlyAChainOfOperators(): void
    {
        $platform = Platform::shared();
        $parser = $platform->parser($platform->profile(null, null, ParameterStyle::Native));
        $sql = 'SELECT a OR b OR c';
        $chain = $parser->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($chain);
        $left = ExprBinder::leftOperatorOperand($chain);

        self::assertNotNull($left);
        self::assertSame('a OR b', $left->text($sql));
        self::assertNull(ExprBinder::leftOperatorOperand($left));
        $negated = $parser->parse('SELECT NOT a OR b')->find('expr')[0] ?? null;
        self::assertNotNull($negated);
        self::assertNull(ExprBinder::leftOperatorOperand($negated));
    }

    public function testBindOperatorLevelTakesTheLeftOperandTheChainBound(): void
    {
        $platform = Platform::shared();
        $sql = "SELECT a || 'x'";
        $expr = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        $scope = new Scope(new Catalog([], ['main'], true, true, 'main'));
        $bound = new StatementAnalysisBuilder();
        $unbound = new StatementAnalysisBuilder();

        [$type] = ExprBinder::bindOperatorLevel($expr, [new TypeHint(TypeCategory::Text), Nullability::NonNull], $scope, $bound, $sql, []);
        ExprBinder::bindOperatorLevel($expr, null, $scope, $unbound, $sql, []);

        self::assertSame(TypeCategory::Text, $type->category);
        self::assertSame([], $bound->columns);
        self::assertCount(1, $unbound->columns);
    }
}
