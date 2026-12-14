<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder\Dml;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\RowShape;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Diagnostic\Diagnostic;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Platform\MySql\Contract\ParameterStyle;
use SqlSemantics\Platform\MySql\Contract\SearchPath;
use SqlSemantics\Platform\MySql\Lowering\Binder\Dml\DeleteTargets;
use SqlSemantics\Platform\MySql\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Platform\MySql\Statement;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(DeleteTargets::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Contract\AnalysisContext::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Contract\GrammarRelease::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Contract\LanguageProfile::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Contract\LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Analyzer::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\CteBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\KeyColumnBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\DmlBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\DmlClauseBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\ExprBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\ExprClauseBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\FromBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\LegacySelectBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\Scope::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\SelectBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\SelectItemBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\BindingVerifier::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\NameCodec::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\ProductionLedger::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\Productions::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\StatementAnalysisBuilder::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Lowering\TypeMapper::class)]
#[UsesClass(\SqlSemantics\Platform\MySql\Platform::class)]
#[UsesClass(Semantics::class)]
#[UsesClass(Statement::class)]
final class DeleteTargetsTest extends TestCase
{
    /**
     * @param list<string> $written
     */
    #[TestWith(['DELETE other FROM other', ['other']])]
    #[TestWith(['DELETE o FROM other AS o', ['other']])]
    #[TestWith(['DELETE o.* FROM other AS o', ['other']])]
    #[TestWith(['DELETE FROM o USING other AS o', ['other']])]
    #[TestWith(['DELETE test.other FROM other', ['other']])]
    #[TestWith(['DELETE other FROM test.other', ['other']])]
    #[TestWith(['DELETE db2.t FROM db2.t', ['db2.t']])]
    #[TestWith(['DELETE y FROM other AS o JOIN (t2 AS y) ON TRUE', ['t2']])]
    #[TestWith(['DELETE o, other FROM other AS o JOIN other ON TRUE', ['other', 'other']])]
    #[TestWith(['WITH c AS (SELECT 1 AS id) DELETE c FROM other AS c', ['other']])]
    public function testMatchesTargetsAsMySqlDoes(string $sql, array $written): void
    {
        $semantics = new Semantics('8.0.44', null, ParameterStyle::Native, new SearchPath('test'));
        $tables = array_map(static fn (string $ddl): Statement => $semantics->analyze($ddl), ['CREATE TABLE other (id INT)', 'CREATE TABLE t (id INT)', 'CREATE TABLE t2 (id INT)', 'CREATE TABLE db2.t (id INT)', 'CREATE TABLE db2.other (id INT)']);
        $statement = $semantics->inspect($sql, $tables);

        self::assertSame([], $statement->diagnostics());
        self::assertSame($written, array_map(static fn ($write): ?string => $write->table->declaration?->name->toString(), $statement->writeTargets()));
    }

    #[TestWith(['DELETE x FROM other', "Unknown table 'x' in MULTI DELETE.", 7, 8])]
    #[TestWith(['DELETE x.* FROM other', "Unknown table 'x' in MULTI DELETE.", 7, 10])]
    #[TestWith(['DELETE FROM x USING other', "Unknown table 'x' in MULTI DELETE.", 12, 13])]
    #[TestWith(['DELETE other FROM other AS o', "Unknown table 'other' in MULTI DELETE.", 7, 12])]
    #[TestWith(['DELETE test.other FROM other AS o', "Unknown table 'other' in MULTI DELETE.", 7, 17])]
    #[TestWith(['DELETE test.o FROM other AS o', "Unknown table 'o' in MULTI DELETE.", 7, 13])]
    #[TestWith(['DELETE db2.t FROM t', "Unknown table 't' in MULTI DELETE.", 7, 12])]
    #[TestWith(['DELETE t FROM db2.t', "Unknown table 't' in MULTI DELETE.", 7, 8])]
    #[TestWith(['DELETE OTHER FROM other', "Unknown table 'OTHER' in MULTI DELETE.", 7, 12])]
    #[TestWith(['DELETE O FROM other AS o', "Unknown table 'O' in MULTI DELETE.", 7, 8])]
    #[TestWith(['DELETE t FROM other WHERE id IN (SELECT id FROM t)', "Unknown table 't' in MULTI DELETE.", 7, 8])]
    #[TestWith(['WITH c AS (SELECT 1 AS id) DELETE c FROM other', "Unknown table 'c' in MULTI DELETE.", 34, 35])]
    #[TestWith(['WITH c AS (SELECT 1 AS id) DELETE test.c FROM c', "Unknown table 'c' in MULTI DELETE.", 34, 40])]
    #[TestWith(['DELETE test.d FROM (SELECT 1 AS id) AS d', "Unknown table 'd' in MULTI DELETE.", 7, 13])]
    public function testReportsTargetNamingNoTableOfTheClause(string $sql, string $message, int $start, int $end): void
    {
        $semantics = new Semantics('8.0.44', null, ParameterStyle::Native, new SearchPath('test'));
        $tables = array_map(static fn (string $ddl): Statement => $semantics->analyze($ddl), ['CREATE TABLE other (id INT)', 'CREATE TABLE t (id INT)', 'CREATE TABLE t2 (id INT)', 'CREATE TABLE db2.t (id INT)', 'CREATE TABLE db2.other (id INT)']);
        $statement = $semantics->inspect($sql, $tables);

        self::assertEquals([new Diagnostic(DiagnosticCode::UnknownDeleteTarget, $message, new Span($start, $end))], $statement->diagnostics());
        self::assertSame([], $statement->writeClauses());
    }

    public function testReportsEveryTargetNamingNoTableAndWritesTheOthers(): void
    {
        $semantics = new Semantics('8.0.44', null, ParameterStyle::Native, new SearchPath('test'));
        $tables = array_map(static fn (string $ddl): Statement => $semantics->analyze($ddl), ['CREATE TABLE other (id INT)', 'CREATE TABLE t (id INT)', 'CREATE TABLE t2 (id INT)', 'CREATE TABLE db2.t (id INT)', 'CREATE TABLE db2.other (id INT)']);
        $statement = $semantics->inspect('DELETE x, other, y FROM other', $tables);

        self::assertSame([DiagnosticCode::UnknownDeleteTarget, DiagnosticCode::UnknownDeleteTarget], array_map(static fn (Diagnostic $diagnostic): DiagnosticCode => $diagnostic->code, $statement->diagnostics()));
        self::assertSame(['other'], array_map(static fn ($write): string => $write->table->name->name, $statement->writeTargets()));
    }

    public function testReportsTargetListedTwiceBeforeTheDiagnosticsOfTheClause(): void
    {
        $semantics = new Semantics('8.0.44', null, ParameterStyle::Native, new SearchPath('test'));
        $tables = array_map(static fn (string $ddl): Statement => $semantics->analyze($ddl), ['CREATE TABLE other (id INT)', 'CREATE TABLE t (id INT)', 'CREATE TABLE t2 (id INT)', 'CREATE TABLE db2.t (id INT)', 'CREATE TABLE db2.other (id INT)']);
        $statement = $semantics->inspect('DELETE t, test.t FROM t JOIN missing ON TRUE', $tables);

        self::assertEquals([
            new Diagnostic(DiagnosticCode::DuplicateAlias, "Not unique table/alias: 't'.", new Span(10, 16)),
            new Diagnostic(DiagnosticCode::UnknownTable, "Table 'missing' doesn't exist.", new Span(29, 36)),
        ], $statement->diagnostics());
    }

    public function testReportsTargetNamingTwoTables(): void
    {
        $semantics = new Semantics('8.0.44', null, ParameterStyle::Native, new SearchPath('test'));
        $tables = array_map(static fn (string $ddl): Statement => $semantics->analyze($ddl), ['CREATE TABLE other (id INT)', 'CREATE TABLE t (id INT)', 'CREATE TABLE t2 (id INT)', 'CREATE TABLE db2.t (id INT)', 'CREATE TABLE db2.other (id INT)']);
        $statement = $semantics->inspect('WITH c AS (SELECT 1 AS id) DELETE c FROM db2.other AS c, test.c', $tables);
        $codes = array_map(static fn (Diagnostic $diagnostic): DiagnosticCode => $diagnostic->code, $statement->diagnostics());

        self::assertSame(DiagnosticCode::DuplicateAlias, $codes[count($codes) - 1]);
        self::assertSame("Not unique table/alias: 'c'.", $statement->diagnostics()[count($codes) - 1]->message);
        self::assertSame([], $statement->writeClauses());
    }

    public function testSingleTableDeleteWritesItsTable(): void
    {
        $semantics = new Semantics('8.0.44', null, ParameterStyle::Native, new SearchPath('test'));
        $tables = array_map(static fn (string $ddl): Statement => $semantics->analyze($ddl), ['CREATE TABLE other (id INT)', 'CREATE TABLE t (id INT)', 'CREATE TABLE t2 (id INT)', 'CREATE TABLE db2.t (id INT)', 'CREATE TABLE db2.other (id INT)']);
        self::assertSame(['other'], array_map(static fn ($write): string => $write->table->name->name, $semantics->inspect('DELETE FROM other AS o WHERE o.id = 1', $tables)->writeTargets()));
    }

    public function testMatchesTargetsOfMySql56(): void
    {
        $semantics = new Semantics('5.6.51');
        $other = $semantics->analyze('CREATE TABLE other (id INT)');

        self::assertSame(DiagnosticCode::UnknownDeleteTarget, $semantics->inspect('DELETE x FROM other', [$other])->diagnostics()[0]->code);
        self::assertSame([], $semantics->inspect('DELETE o FROM other AS o', [$other])->diagnostics());
        self::assertSame(DiagnosticCode::UnknownDeleteTarget, $semantics->inspect('DELETE FROM x USING other', [$other])->diagnostics()[0]->code);
        self::assertSame(['other'], array_map(static fn ($write): string => $write->table->name->name, $semantics->inspect('DELETE FROM o.* USING other AS o JOIN other AS p ON TRUE', [$other])->writeTargets()));
    }

    #[TestWith([null, 'o', 'o', true])]
    #[TestWith(['test', 'o', 'o', false])]
    #[TestWith([null, 'other', 'o', false])]
    public function testNamesAnAliasedTableByItsAliasOnly(?string $database, string $name, string $alias, bool $expected): void
    {
        $reference = new TableReference(new Span(0, 5), new QualifiedName(null, 'other'), $alias, TableResolutionKind::Declared);

        self::assertSame($expected, DeleteTargets::names(new VisibleRelation($alias, new RowShape([], false), $reference), $database, $name, 'test'));
    }

    #[TestWith([null, 'other', null, true])]
    #[TestWith(['test', 'other', null, true])]
    #[TestWith(['test', 'other', 'test', true])]
    #[TestWith([null, 'other', 'test', true])]
    #[TestWith(['db2', 'other', null, false])]
    #[TestWith([null, 'other', 'db2', false])]
    #[TestWith([null, 'Other', null, false])]
    public function testNamesATableWithoutAliasByItsNameInItsDatabase(?string $database, string $name, ?string $tableDatabase, bool $expected): void
    {
        $reference = new TableReference(new Span(0, 5), new QualifiedName($tableDatabase, 'other'), null, TableResolutionKind::Declared);

        self::assertSame($expected, DeleteTargets::names(new VisibleRelation('other', new RowShape([], false), $reference), $database, $name, 'test'));
    }

    public function testNamesADerivedTableByItsAliasOnly(): void
    {
        $derived = new VisibleRelation('d', new RowShape([], false));

        self::assertTrue(DeleteTargets::names($derived, null, 'd', 'test'));
        self::assertFalse(DeleteTargets::names($derived, 'test', 'd', 'test'));
    }
}
