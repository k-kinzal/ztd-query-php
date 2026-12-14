<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Analyzer;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\Sqlite\Lowering\BindingVerifier;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\ProductionLedger;
use SqlSemantics\Platform\Sqlite\Lowering\Productions;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\StatementKind;

#[CoversClass(Analyzer::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(Platform::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
final class AnalyzerTest extends TestCase
{
    public function testAnalyzeHandlesSelectAndControlStatements(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $prods = $platform->productions($profile);
        $catalog = new Catalog([], ['main'], true, false, 'main');

        $tree = $platform->parser($profile)->parse('EXPLAIN SELECT 1');
        $analysis = Analyzer::analyze($tree, 'EXPLAIN SELECT 1', $catalog, $prods);
        self::assertSame(StatementKind::Explain, $analysis->kind);
    }

    public function testFirstEcmdFindsStatementNode(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $tree = $platform->parser($profile)->parse('SELECT 1');
        self::assertNotNull(Analyzer::firstEcmd($tree));
    }

    public function testDispatchCmdHandlesSelectInsertUpdateDelete(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $cmd = $platform->parser($profile)->parse('SELECT 1')->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new StatementAnalysisBuilder();
        Analyzer::dispatchCmd($cmd, new Scope(new Catalog([], ['main'], true, false, 'main')), $builder, 'SELECT 1');
        self::assertSame(StatementKind::Select, $builder->statementKind);
    }

    public function testDispatchDdlOrControlHandlesPragmaAndTransaction(): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $cmd = $platform->parser($profile)->parse('PRAGMA foreign_keys = ON')->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new StatementAnalysisBuilder();
        Analyzer::dispatchDdlOrControl($cmd, new Scope(new Catalog([], ['main'], true, false, 'main')), $builder, 'PRAGMA foreign_keys = ON');
        self::assertSame(StatementKind::Session, $builder->statementKind);
    }

    /**
     * @return iterable<string, array{string, StatementKind}>
     */
    public static function providerControlCommands(): iterable
    {
        yield 'begin' => ['BEGIN', StatementKind::Transaction];
        yield 'vacuum' => ['VACUUM', StatementKind::Admin];
        yield 'analyze' => ['ANALYZE', StatementKind::Admin];
        yield 'attach' => ["ATTACH DATABASE 'a.db' AS aux", StatementKind::Session];
    }

    #[DataProvider('providerControlCommands')]
    public function testDispatchControlCmdClassifiesTransactionsAndUtility(string $sql, StatementKind $expected): void
    {
        $platform = Platform::shared();
        $profile = $platform->profile(null, null, ParameterStyle::Native);
        $cmd = $platform->parser($profile)->parse($sql)->find('cmd')[0] ?? null;
        self::assertNotNull($cmd);
        $builder = new StatementAnalysisBuilder();
        Analyzer::dispatchControlCmd($cmd, new Scope(new Catalog([], ['main'], true, false, 'main')), $builder, $sql);
        self::assertSame($expected, $builder->statementKind);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function providerAttachOperands(): array
    {
        return [
            'bare identifier' => ['ATTACH aux AS x', 0],
            'identifier in parentheses' => ['ATTACH ((aux)) AS x', 0],
            'expression naming a column' => ['ATTACH aux || id AS x', 2],
        ];
    }

    #[DataProvider('providerAttachOperands')]
    public function testBindAttachOperandBindsOnlyWhatIsNotABareIdentifier(string $sql, int $columns): void
    {
        $platform = Platform::shared();
        $expr = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        $builder = new StatementAnalysisBuilder();
        Analyzer::bindAttachOperand($expr, new Scope(new Catalog([], ['main'], true, true, 'main')), $builder, $sql);
        self::assertCount($columns, $builder->columns);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function providerIdentifierExpressions(): array
    {
        return [
            'identifier' => ['SELECT aux', true],
            'quoted identifier in parentheses' => ['SELECT ("aux")', true],
            'string' => ["SELECT 'aux'", false],
            'parameter' => ['SELECT ?', false],
            'concatenation' => ['SELECT a || b', false],
        ];
    }

    #[DataProvider('providerIdentifierExpressions')]
    public function testIsBareIdentifierLooksThroughParentheses(string $sql, bool $expected): void
    {
        $platform = Platform::shared();
        $expr = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql)->find('expr')[0] ?? null;
        self::assertNotNull($expr);
        self::assertSame($expected, Analyzer::isBareIdentifier($expr));
    }
}
