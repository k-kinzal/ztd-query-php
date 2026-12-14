<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CteBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\GeneratedStorage;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Span;

#[CoversClass(TableConstraintBinder::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(Platform::class)]
final class TableConstraintBinderTest extends TestCase
{
    public function testExtractDefaultReturnsLiteralAndExpressionText(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = "CREATE TABLE t (a TEXT DEFAULT 'ok', b INT DEFAULT (1 + 2))";
        $ccons = $platform->parser($profile)->parse($sql)->find('ccons');

        [$exprA, $spanA] = TableConstraintBinder::extractDefault($ccons[0], $sql);
        [$exprB, $spanB] = TableConstraintBinder::extractDefault($ccons[1], $sql);

        self::assertSame("'ok'", $exprA);
        self::assertNotNull($spanA);
        self::assertSame('1 + 2', $exprB);
        self::assertNotNull($spanB);
    }

    public function testExtractGeneratedReturnsExpressionAndStorageMode(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE t (a INT, b INT GENERATED ALWAYS AS (a * 2) STORED, c INT AS (a + 1) VIRTUAL)';
        $gens = $platform->parser($profile)->parse($sql)->find('generated');

        [$exprB, $spanB, $storageB] = TableConstraintBinder::extractGenerated($gens[0], $sql);
        [$exprC, $spanC, $storageC] = TableConstraintBinder::extractGenerated($gens[1], $sql);

        self::assertSame('a * 2', $exprB);
        self::assertNotNull($spanB);
        self::assertSame(GeneratedStorage::Stored, $storageB);
        self::assertSame('a + 1', $exprC);
        self::assertNotNull($spanC);
        self::assertSame(GeneratedStorage::Virtual, $storageC);
    }

    public function testExtractInlineConstraintsCapturesUniqueFkAndCheck(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE child (pid INT CONSTRAINT uq_pid UNIQUE CONSTRAINT fk_pid REFERENCES parent(id) ON DELETE CASCADE ON UPDATE SET NULL CONSTRAINT chk_pid CHECK (pid > 0))';
        $cargList = $platform->parser($profile)->parse($sql)->find('carglist')[0] ?? null;

        $res = TableConstraintBinder::extractInlineConstraints('pid', $cargList, $sql);

        self::assertCount(1, $res['unique']);
        self::assertSame('uq_pid', $res['unique'][0]->name);
        self::assertSame(['pid'], $res['unique'][0]->columns);
        self::assertCount(1, $res['foreignKeys']);
        self::assertSame('fk_pid', $res['foreignKeys'][0]->name);
        self::assertSame('parent', $res['foreignKeys'][0]->referencedTable->name);
        self::assertSame(['id'], $res['foreignKeys'][0]->referencedColumns);
        self::assertSame(ReferentialAction::Cascade, $res['foreignKeys'][0]->onDelete);
        self::assertSame(ReferentialAction::SetNull, $res['foreignKeys'][0]->onUpdate);
        self::assertCount(1, $res['checks']);
        self::assertSame('chk_pid', $res['checks'][0]->name);
        self::assertSame('pid > 0', $res['checks'][0]->expression);
    }

    /**
     * @return iterable<string, array{string, array{bool, bool}}>
     */
    public static function providerDeferSubclauses(): iterable
    {
        yield 'DEFERRABLE INITIALLY DEFERRED' => ['DEFERRABLE INITIALLY DEFERRED', [true, true]];
        yield 'DEFERRABLE INITIALLY IMMEDIATE' => ['DEFERRABLE INITIALLY IMMEDIATE', [true, false]];
        yield 'DEFERRABLE alone' => ['DEFERRABLE', [true, false]];
        yield 'NOT DEFERRABLE INITIALLY DEFERRED' => ['NOT DEFERRABLE INITIALLY DEFERRED', [false, true]];
        yield 'NOT DEFERRABLE' => ['NOT DEFERRABLE', [false, false]];
    }

    /**
     * @param array{bool, bool} $expected
     */
    #[DataProvider('providerDeferSubclauses')]
    public function testDeferralReadsDeferrabilityAndInitialTiming(string $subclause, array $expected): void
    {
        $platform = Platform::shared();
        $sql = "CREATE TABLE child (pid INT REFERENCES parent(id) $subclause)";
        $node = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('defer_subclause')[0];

        self::assertSame($expected, TableConstraintBinder::deferral($node));
    }

    public function testDeferredKeepsTheKeyAndSetsItsTiming(): void
    {
        $key = new ForeignKeyConstraint('fk', ['pid'], new QualifiedName(null, 'parent'), ['id'], ReferentialAction::Cascade, ReferentialAction::NoAction);

        $deferred = TableConstraintBinder::deferred($key, true, true);

        self::assertSame(['fk', ['pid'], 'parent', ['id'], ReferentialAction::Cascade, true, true], [$deferred->name, $deferred->columns, $deferred->referencedTable->name, $deferred->referencedColumns, $deferred->onDelete, $deferred->deferrable, $deferred->initiallyDeferred]);
    }

    public function testExtractInlineConstraintsAppliesADeferSubclauseToTheColumnsKeyOrHandsItOn(): void
    {
        $platform = Platform::shared();
        $parser = $platform->parser($platform->profile(null, null, ParameterStyle::Native));
        $pidSql = 'CREATE TABLE child (pid INT REFERENCES parent(id) DEFERRABLE INITIALLY DEFERRED)';
        $noteSql = 'CREATE TABLE child (note INT DEFERRABLE INITIALLY DEFERRED)';

        $pid = TableConstraintBinder::extractInlineConstraints('pid', $parser->parse($pidSql)->find('carglist')[0], $pidSql);
        $note = TableConstraintBinder::extractInlineConstraints('note', $parser->parse($noteSql)->find('carglist')[0], $noteSql);

        self::assertSame([true, true, null], [$pid['foreignKeys'][0]->deferrable, $pid['foreignKeys'][0]->initiallyDeferred, $pid['earlierDeferral']]);
        self::assertSame([[], [true, true]], [$note['foreignKeys'], $note['earlierDeferral']]);
    }

    public function testExtractTableConstraintsCapturesNamedTableConstraints(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE t (a INT, b INT, CONSTRAINT pk_t PRIMARY KEY (a, b), CONSTRAINT uq_b UNIQUE (b), CONSTRAINT fk_a FOREIGN KEY (a) REFERENCES p(id) ON DELETE RESTRICT, CONSTRAINT chk_ab CHECK (a < b))';
        $cons = $platform->parser($profile)->parse($sql)->find('conslist_opt')[0] ?? null;

        $res = TableConstraintBinder::extractTableConstraints($cons, $sql);

        self::assertSame(['a', 'b'], $res['primaryKey']);
        self::assertCount(1, $res['unique']);
        self::assertSame('uq_b', $res['unique'][0]->name);
        self::assertCount(1, $res['foreignKeys']);
        self::assertSame('fk_a', $res['foreignKeys'][0]->name);
        self::assertSame(ReferentialAction::Restrict, $res['foreignKeys'][0]->onDelete);
        self::assertCount(1, $res['checks']);
        self::assertSame('chk_ab', $res['checks'][0]->name);
        self::assertSame('a < b', $res['checks'][0]->expression);
    }

    public function testBuildForeignKeyParsesTargetAndActions(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE c (pid INT REFERENCES p(id) ON DELETE SET DEFAULT ON UPDATE NO ACTION)';
        $ccons = $platform->parser($profile)->parse($sql)->find('ccons')[0];

        $fk = TableConstraintBinder::buildForeignKey(['pid'], $ccons, null, new Span(0, 10));

        self::assertNotNull($fk);
        self::assertSame('p', $fk->referencedTable->name);
        self::assertSame(ReferentialAction::SetDefault, $fk->onDelete);
        self::assertSame(ReferentialAction::NoAction, $fk->onUpdate);
    }

    public function testExtractReferentialActionsReturnsNullPairWhenAbsent(): void
    {
        self::assertSame([null, null], TableConstraintBinder::extractReferentialActions(null));
    }

    public function testExtractSortListNamesReadsColumnIdentifiers(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE INDEX idx_ab ON t (a ASC, b DESC)';
        $sort = $platform->parser($profile)->parse($sql)->find('sortlist')[0];

        self::assertSame(['a', 'b'], TableConstraintBinder::extractSortListNames($sort, $sql));
        self::assertNotNull(NameCodec::childNode($sort, 'expr'));
    }

    public function testExtractEidNamesReadsColumnList(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE t (a INT, b INT, FOREIGN KEY (a, b) REFERENCES p(x, y))';
        $eid = $platform->parser($profile)->parse($sql)->find('eidlist')[0];

        self::assertSame(['a', 'b'], TableConstraintBinder::extractEidNames($eid));
        self::assertSame([], TableConstraintBinder::extractEidNames(null));
    }

    public function testBuildCheckExtractsPredicateExpression(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $sql = 'CREATE TABLE t (a INT, CHECK (a > 0))';
        $tcons = $platform->parser($profile)->parse($sql)->find('tcons')[0];

        $check = TableConstraintBinder::buildCheck($tcons, 'chk_a', new Span(23, 36), $sql);

        self::assertNotNull($check);
        self::assertSame('chk_a', $check->name);
        self::assertSame('a > 0', $check->expression);
    }

    public function testMapReferentialActionMapsCascade(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $refAct = $platform->parser($profile)->parse('CREATE TABLE c (pid INT REFERENCES p(id) ON DELETE CASCADE)')->find('refact')[0];

        self::assertSame(ReferentialAction::Cascade, TableConstraintBinder::mapReferentialAction($refAct));
    }
}
