<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\Field;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\Scope;
use SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(CteBinder::class)]
final class CteBinderTest extends TestCase
{
    public function testBindWithClauseRegistersCteInScope(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $withNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (x, y) AS (SELECT 1, 2) SELECT x, y FROM c'), ['with_clause']);
        self::assertNotNull($withNode);

        $builder = new StatementAnalysisBuilder();
        $scope = (new SelectBinder($builder))->cteBinder()->bindWithClause($withNode, new Scope($platform->context($profile, null, [], true)->catalog));

        $cte = $scope->findCte('c');
        self::assertNotNull($cte);
        self::assertSame('x', $cte->shape->fields[0]->name);
        self::assertSame('y', $cte->shape->fields[1]->name);
    }

    public function testBindOneCteReportsColumnCountMismatch(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $cteNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (only_one) AS (SELECT 1, 2) SELECT * FROM c'), ['common_table_expr']);
        self::assertNotNull($cteNode);

        $builder = new StatementAnalysisBuilder();
        (new SelectBinder($builder))->cteBinder()->bindOneCte($cteNode, new Scope($platform->context($profile, null, [], true)->catalog), false);

        self::assertSame(DiagnosticCode::ColumnCountMismatch, $builder->build()->diagnostics[0]->code);
    }

    public function testExtractDerivedColumnsReadsColumnAliasList(): void
    {
        $platform = Platform::shared();
        $profile = new LanguageProfile(GrammarRelease::MySql8044);
        $cteNode = DdlBinder::findDescendant($platform->parser($profile)->parse('WITH c (x, y) AS (SELECT 1, 2) SELECT x, y FROM c'), ['common_table_expr']);
        self::assertNotNull($cteNode);

        $cols = (new SelectBinder(new StatementAnalysisBuilder()))->cteBinder()->extractDerivedColumns($cteNode);

        self::assertSame(['x', 'y'], $cols);
    }

    public function testApplyColumnAliasesRenamesFields(): void
    {
        $renamed = (new SelectBinder(new StatementAnalysisBuilder()))->cteBinder()->applyColumnAliases(
            new RowShape([new Field('a', new Span(0, 1), TypeHint::unknown(), Nullability::Unknown)], true),
            ['renamed'],
        );

        self::assertSame('renamed', $renamed->fields[0]->name);
    }

    public function testCheckDuplicateColumnsReportsTheFirstRepeatedName(): void
    {
        $builder = new StatementAnalysisBuilder();
        $binder = (new SelectBinder($builder))->cteBinder();
        $field = static fn (string $name): Field => new Field($name, new Span(0, 1), TypeHint::unknown(), Nullability::Unknown);

        $binder->checkDuplicateColumns(new RowShape([$field('a'), $field('b'), $field('A'), $field('b')], true), new Span(0, 5));
        $binder->checkDuplicateColumns(new RowShape([$field('a'), $field('b')], true), new Span(0, 5));

        self::assertSame(["Duplicate column name 'A'."], array_map(static fn ($diagnostic): string => $diagnostic->message, $builder->diagnostics));
        self::assertSame(DiagnosticCode::DuplicateColumn, $builder->diagnostics[0]->code);
    }
}
