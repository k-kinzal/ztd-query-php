<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Platform\MySql\Contract\AnalysisContext;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Analyzer;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\KeyColumnBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\ExprClauseBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\LegacySelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectItemBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Lowering\BindingVerifier;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\ProductionLedger;
use SqlSemantics\Platform\MySql\Lowering\Productions;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Platform\MySql\Statement;

#[CoversClass(KeyColumnBinder::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Platform::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Semantics::class)]
#[UsesClass(Statement::class)]
final class KeyColumnBinderTest extends TestCase
{
    public function testBindKeyPartsBindsColumnsAndFunctionalKeyParts(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql847);
        $sql = 'CREATE TABLE t (id INT, label TEXT, INDEX k (id, label(4), (id + nosuch)))';
        $constraint = DdlBinder::findDescendant($platform->parser($profile)->parse($sql), ['table_constraint_def']);
        self::assertNotNull($constraint);
        $decl = (new Semantics('8.4.7'))->analyze('CREATE TABLE t (id INT, label TEXT)')->declarations()[0];
        $scope = (new Scope($platform->context($profile, null, [], true)->catalog))->withRelation(new VisibleRelation('t', VisibleRelation::shapeOf($decl), null, false, $decl));
        $builder = new StatementAnalysisBuilder();

        (new KeyColumnBinder($builder, (new SelectBinder($builder))->exprBinder()))->bindKeyParts($constraint, $scope);

        self::assertSame(
            [['id', ColumnResolutionKind::Declared], ['label', ColumnResolutionKind::Declared], ['id', ColumnResolutionKind::Declared], ['nosuch', ColumnResolutionKind::Missing]],
            array_map(static fn (ColumnReference $ref): array => [$ref->name, $ref->resolution], $builder->columns),
        );
        self::assertSame(["Unknown column 'nosuch'."], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
    }

    public function testBindKeyColumnReportsAColumnOnlyACompleteTableLacks(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $ident = DdlBinder::findDescendant($platform->parser($profile)->parse('CREATE TABLE t (id INT, KEY (nosuch))'), ['key_part']);
        self::assertNotNull($ident);
        $ident = DdlBinder::findDescendant($ident, ['ident']);
        self::assertNotNull($ident);
        $builder = new StatementAnalysisBuilder();
        $binder = new KeyColumnBinder($builder, (new SelectBinder($builder))->exprBinder());

        $binder->bindKeyColumn($ident, new VisibleRelation('t', new RowShape([], true)), null);
        $binder->bindKeyColumn($ident, new VisibleRelation('t', new RowShape([], false)), null);

        self::assertSame([ColumnResolutionKind::Missing, ColumnResolutionKind::Undeclared], array_map(static fn (ColumnReference $ref): ColumnResolutionKind => $ref->resolution, $builder->columns));
        self::assertSame(["Key column 'nosuch' doesn't exist in table."], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
    }

    public function testBindNamedColumnReportsAMissingColumnWithTheGivenMessage(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $ident = DdlBinder::findDescendant($platform->parser($profile)->parse('ALTER TABLE t DROP COLUMN nosuch'), ['alter_list_item']);
        self::assertNotNull($ident);
        $ident = DdlBinder::findDescendant($ident, ['ident']);
        self::assertNotNull($ident);
        $builder = new StatementAnalysisBuilder();

        (new KeyColumnBinder($builder, (new SelectBinder($builder))->exprBinder()))->bindNamedColumn($ident, 'nosuch', new VisibleRelation('t', new RowShape([], true)), 3, "Can't DROP '%s'.");

        self::assertSame([['nosuch', ColumnResolutionKind::Missing, 3]], array_map(static fn (ColumnReference $ref): array => [$ref->name, $ref->resolution, $ref->scopeId], $builder->columns));
        self::assertSame(["Can't DROP 'nosuch'."], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
    }
}
