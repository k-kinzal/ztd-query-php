<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Lexer\Token;
use SqlSemantics\Overlay\Binding\ColumnResolutionKind;
use SqlSemantics\Overlay\Binding\Field;
use SqlSemantics\Overlay\Diagnostic\DiagnosticCode;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\Span;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Overlay\TypeHint;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\OverlayBuilder;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(ExprBinder::class)]
final class ExprBinderTest extends TestCase
{
    public function testBindInfersLiteralType(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $expr = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT 42'), ['expr']);
        self::assertNotNull($expr);

        $builder = new OverlayBuilder();
        $binder = new ExprBinder($builder, new SelectBinder($builder));
        $result = $binder->bind($expr, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame(TypeCategory::Integer, $result['type']->category);
    }

    public function testBindColumnRefResolvesQualifiedReference(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $parser = $platform->parser($profile);
        $seed = $platform->analyzeTree($parser->parse('CREATE TABLE users (id INT PRIMARY KEY)'), $platform->context($profile, null, [], true));
        $decl = $seed->declarations[0];
        $scope = (new Scope($platform->context($profile, null, [$decl], true)->catalog))->withRelation(new VisibleRelation('users', VisibleRelation::shapeOf($decl), null, false, $decl));

        $colNode = DdlBinder::findDescendant($parser->parse('SELECT users.id FROM users'), ['simple_ident_q']);
        self::assertNotNull($colNode);

        $builder = new OverlayBuilder();
        $result = (new ExprBinder($builder, new SelectBinder($builder)))->bindColumnRef($colNode, $scope);

        self::assertSame(TypeCategory::Integer, $result['type']->category);
        self::assertSame(ColumnResolutionKind::Declared, $builder->build()->columnReferences[0]->resolution);
    }

    public function testBindUnqualifiedColumnResolvesAliasAndReportsUnknown(): void
    {
        $platform = Platform::shared();
        $scope = new Scope($platform->context(new LanguageProfile(GrammarRelease::MySql8044), null, [], true)->catalog);
        $builder = new OverlayBuilder();
        $binder = new ExprBinder($builder, new SelectBinder($builder));

        $aliasField = new Field('total', new Span(0, 5), new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull);
        $aliasResult = $binder->bindUnqualifiedColumn('total', new Span(0, 5), $scope, ['total' => $aliasField]);
        self::assertSame(TypeCategory::Integer, $aliasResult['type']->category);

        $binder->bindUnqualifiedColumn('missing', new Span(0, 7), $scope, []);
        self::assertSame(DiagnosticCode::UnknownColumn, $builder->build()->diagnostics[0]->code);
    }

    public function testBindQualifiedColumnReportsUnknownQualifier(): void
    {
        $platform = Platform::shared();
        $scope = new Scope($platform->context(new LanguageProfile(GrammarRelease::MySql8044), null, [], true)->catalog);
        $builder = new OverlayBuilder();
        (new ExprBinder($builder, new SelectBinder($builder)))->bindQualifiedColumn('ghost', 'id', new Span(0, 8), $scope);

        self::assertSame(DiagnosticCode::UnknownTable, $builder->build()->diagnostics[0]->code);
    }

    public function testBindSubqueryReturnsScalarColumnType(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $sub = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT (SELECT 1)'), ['subquery']);
        self::assertNotNull($sub);

        $builder = new OverlayBuilder();
        $result = (new ExprBinder($builder, new SelectBinder($builder)))->bindSubquery($sub, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertSame(TypeCategory::Integer, $result['type']->category);
    }

    public function testInferLiteralMapsStringAndInteger(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $lit = DdlBinder::findDescendant($platform->parser($profile)->parse("SELECT 'hi'"), ['literal']);
        self::assertNotNull($lit);

        $builder = new OverlayBuilder();
        $result = (new ExprBinder($builder, new SelectBinder($builder)))->inferLiteral($lit);

        self::assertSame(TypeCategory::Text, $result['type']->category);
    }

    public function testBindFunctionCallInfersReturnType(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $fn = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT COUNT(*)'), ['sum_expr']);
        self::assertNotNull($fn);

        $builder = new OverlayBuilder();
        $result = (new ExprBinder($builder, new SelectBinder($builder)))->bindFunctionCall($fn, new Scope($platform->context($profile, null, [], true)->catalog), []);

        self::assertSame(TypeCategory::Integer, $result['type']->category);
    }

    public function testBindParamNodeRecordsParameter(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT ?'), ['simple_expr']);
        self::assertNotNull($node);

        $builder = new OverlayBuilder();
        (new ExprBinder($builder, new SelectBinder($builder)))->bindParamNode($node);

        self::assertCount(1, $builder->build()->parameters);
    }

    public function testBindGenericWalksNestedExpressions(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT ? + 1'), ['expr']);
        self::assertNotNull($node);

        $builder = new OverlayBuilder();
        (new ExprBinder($builder, new SelectBinder($builder)))->bindGeneric($node, new Scope($platform->context($profile, null, [], true)->catalog), []);

        self::assertCount(1, $builder->build()->parameters);
    }

    public function testIsParamTokenRecognizesQuestionMark(): void
    {
        $builder = new OverlayBuilder();
        $binder = new ExprBinder($builder, new SelectBinder($builder));

        self::assertTrue($binder->isParamToken(new Token(1, 'PARAM_MARKER', '?', 0)));
        self::assertFalse($binder->isParamToken(new Token(2, 'IDENT', 'a', 0)));
    }

    public function testUnknownResultReturnsUnknownTypeHint(): void
    {
        $builder = new OverlayBuilder();
        $result = (new ExprBinder($builder, new SelectBinder($builder)))->unknownResult();

        self::assertSame(TypeCategory::Unknown, $result['type']->category);
    }

    public function testBindChildrenTraversesParameterTokens(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $node = DdlBinder::findDescendant($platform->parser($profile)->parse('SELECT ?'), ['simple_expr']);
        self::assertNotNull($node);

        $builder = new OverlayBuilder();
        (new ExprBinder($builder, new SelectBinder($builder)))->bindChildren($node->children, new Scope($platform->context($profile, null, [], true)->catalog));

        self::assertCount(1, $builder->build()->parameters);
    }
}
