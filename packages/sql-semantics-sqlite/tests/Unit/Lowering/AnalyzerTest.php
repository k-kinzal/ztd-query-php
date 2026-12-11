<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Analyzer;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\StatementKind;

#[CoversClass(Analyzer::class)]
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
}
