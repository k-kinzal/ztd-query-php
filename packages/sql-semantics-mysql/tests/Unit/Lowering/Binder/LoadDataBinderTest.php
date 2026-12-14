<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\ColumnReference;
use SqlSemantics\Binding\ColumnResolutionKind;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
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
use SqlSemantics\Platform\MySql\Lowering\Binder\LoadDataBinder;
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
use SqlSemantics\StatementKind;

#[CoversClass(LoadDataBinder::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(SearchPath::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(CteBinder::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(KeyColumnBinder::class)]
#[UsesClass(DmlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(ExprClauseBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(LegacySelectBinder::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(SelectItemBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
#[UsesClass(Semantics::class)]
#[UsesClass(Statement::class)]
final class LoadDataBinderTest extends TestCase
{
    #[TestWith(['8.4.7', "LOAD DATA LOCAL INFILE '/tmp/x.csv' INTO TABLE items FIELDS TERMINATED BY ',' (id, @v) SET value = @v + 1", StatementKind::ObjectCommand])]
    #[TestWith(['8.4.7', "LOAD XML INFILE '/tmp/x.xml' REPLACE INTO TABLE items ROWS IDENTIFIED BY '<row>' (id, @v) SET value = @v", StatementKind::ObjectCommand])]
    #[TestWith(['5.7.44', "LOAD DATA LOCAL INFILE '/tmp/x.csv' INTO TABLE items FIELDS TERMINATED BY ',' (id, @v) SET value = @v + 1", StatementKind::Admin])]
    #[TestWith(['5.6.51', "LOAD XML LOCAL INFILE '/tmp/x.xml' IGNORE INTO TABLE items ROWS IDENTIFIED BY '<row>' (id, @v) SET value = @v", StatementKind::Admin])]
    public function testBindBindsTheTargetTableAndItsColumns(string $version, string $sql, StatementKind $kind): void
    {
        $semantics = new Semantics($version);
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);

        $statement = $semantics->inspect($sql, $context);

        self::assertSame([], $statement->diagnostics());
        self::assertSame($kind, $statement->kind());
        self::assertSame(
            [['items', TableResolutionKind::Declared, true]],
            array_map(static fn (TableReference $ref): array => [$ref->name->name, $ref->resolution, $ref->writeTarget], $statement->tableReferences()),
        );
        self::assertSame(
            [['id', ColumnResolutionKind::Declared, 'items', 'id'], ['value', ColumnResolutionKind::Declared, 'items', 'value']],
            array_map(static fn (ColumnReference $ref): array => [$ref->name, $ref->resolution, $ref->table?->name->name, $ref->column?->name], $statement->columnReferences()),
        );
        self::assertSame([], $statement->writeClauses());
    }

    public function testBindBindsTheSetValuesAgainstTheColumnsOfTheTarget(): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);
        $sql = "LOAD DATA INFILE '/tmp/x.csv' REPLACE INTO TABLE items (id, @v) SET value = items.id + @v, label = CONCAT(label, 'x')";

        $statement = $semantics->inspect($sql, $context);

        self::assertSame([], $statement->diagnostics());
        self::assertSame(
            [[null, 'id', 'id'], [null, 'value', 'value'], ['items', 'id', 'id'], [null, 'label', 'label'], [null, 'label', 'label']],
            array_map(static fn (ColumnReference $ref): array => [$ref->qualifier, $ref->name, $ref->column?->name], $statement->columnReferences()),
        );
    }

    #[TestWith(["LOAD DATA INFILE '/tmp/x.csv' INTO TABLE items (id, nosuch)", 'unknown_column', "Unknown column 'nosuch'."])]
    #[TestWith(["LOAD DATA INFILE '/tmp/x.csv' INTO TABLE items (id, @v) SET nosuch = @v", 'unknown_column', "Unknown column 'nosuch'."])]
    #[TestWith(["LOAD DATA INFILE '/tmp/x.csv' INTO TABLE items (id, @v) SET value = nosuch", 'unknown_column', "Unknown column 'nosuch'."])]
    #[TestWith(["LOAD DATA INFILE '/tmp/x.csv' INTO TABLE nosuch", 'unknown_table', "Table 'nosuch' doesn't exist."])]
    public function testBindReportsNamesTheTargetDoesNotDeclare(string $sql, string $code, string $message): void
    {
        $semantics = new Semantics('8.4.7');
        $context = $semantics->context([$semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY NOT NULL, value INT, label VARCHAR(80))')]);

        $diagnostics = $semantics->inspect($sql, $context)->diagnostics();

        self::assertSame([[$code, $message]], array_map(static fn ($diagnostic): array => [$diagnostic->code->value, $diagnostic->message], $diagnostics));
    }

    public function testBindLeavesTheColumnsOfAnUndeclaredTargetOpen(): void
    {
        $semantics = new Semantics('8.4.7');

        $statement = $semantics->inspect("LOAD DATA INFILE '/tmp/x.csv' INTO TABLE t (a, @v) SET b = @v", $semantics->context([], false));

        self::assertSame([], $statement->diagnostics());
        self::assertSame([TableResolutionKind::Undeclared], array_map(static fn (TableReference $ref): TableResolutionKind => $ref->resolution, $statement->tableReferences()));
        self::assertSame(
            [['a', ColumnResolutionKind::Undeclared], ['b', ColumnResolutionKind::Undeclared]],
            array_map(static fn (ColumnReference $ref): array => [$ref->name, $ref->resolution], $statement->columnReferences()),
        );
    }
}
