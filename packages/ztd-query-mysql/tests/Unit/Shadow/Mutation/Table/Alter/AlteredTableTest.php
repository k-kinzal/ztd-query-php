<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Mutation\Table\Alter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Nullability;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffect;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;
use ZtdQuery\Platform\MySql\Shadow\Mutation\Table\Alter\AlteredTable;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;
use ZtdQuery\Platform\MySql\Sql\Value\MySqlCastRenderer;
use ZtdQuery\Schema\ColumnDeclaration as ColumnType;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\TableDefinition;

#[CoversClass(AlteredTable::class)]
#[UsesClass(MySqlCastRenderer::class)]
#[UsesClass(MySqlIdentifierQuoter::class)]
final class AlteredTableTest extends TestCase
{
    public function testSelectReadsKeptRenamedRedefinedAndAddedColumnsFromTheTableBefore(): void
    {
        $effect = new SchemaEffect(
            new Span(0, 0),
            SchemaEffectKind::AlterTable,
            new QualifiedName(null, 'users'),
            addedColumns: [new ColumnDeclaration('age', new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull)],
            renamedColumns: ['name' => 'full_name'],
            redefinedColumns: ['name' => new ColumnDeclaration('full_name', new TypeHint(TypeCategory::Text, 'VARCHAR(40)'))],
        );
        $altered = new TableDeclaration(new QualifiedName(null, 'users'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INT')),
            new ColumnDeclaration('full_name', new TypeHint(TypeCategory::Text, 'VARCHAR(40)')),
            new ColumnDeclaration('age', new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull),
        ]);
        $definition = new TableDefinition(
            ['id', 'full_name', 'age'],
            ['id' => 'INT', 'full_name' => 'VARCHAR(40)', 'age' => 'INT'],
            [],
            ['age'],
            [],
            [
                'id' => new ColumnType(ColumnTypeFamily::INTEGER, 'INT'),
                'full_name' => new ColumnType(ColumnTypeFamily::STRING, 'VARCHAR(40)'),
                'age' => new ColumnType(ColumnTypeFamily::INTEGER, 'INT'),
            ],
        );

        self::assertSame(
            'SELECT `id` AS `id`, CAST(`name` AS CHAR) AS `full_name`, CAST((0) AS SIGNED) AS `age` FROM `users`',
            (new AlteredTable(new MySqlCastRenderer()))->select($effect, $altered, $definition, 'users'),
        );
    }

    public function testSelectReadsTheRowsInTheOrderOfTheClusteredIndexTheTableHadBefore(): void
    {
        $effect = new SchemaEffect(
            new Span(0, 0),
            SchemaEffectKind::AlterTable,
            new QualifiedName(null, 't'),
            addedColumns: [new ColumnDeclaration('n', new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull, autoIncrement: true)],
            renamedColumns: ['id' => 'k', 'b' => 'id'],
        );
        $altered = new TableDeclaration(new QualifiedName(null, 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('k', new TypeHint(TypeCategory::Integer, 'INT')),
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INT')),
            new ColumnDeclaration('n', new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull, autoIncrement: true),
        ]);
        $before = new TableDefinition(['id', 'b'], ['id' => 'INT', 'b' => 'INT'], ['id'], ['id'], []);
        $after = new TableDefinition(['k', 'id', 'n'], ['k' => 'INT', 'id' => 'INT', 'n' => 'INT'], ['n'], ['k', 'n'], []);

        self::assertSame(
            'SELECT `id` AS `k`, `b` AS `id`, ROW_NUMBER() OVER (ORDER BY `t`.`id`) AS `n` FROM `t` ORDER BY `t`.`id`',
            (new AlteredTable(new MySqlCastRenderer()))->select($effect, $altered, $after, 't', $before),
        );
    }

    public function testSelectNumbersTheRowsOfATableWithoutAKeyInTheOrderTheSessionHoldsThem(): void
    {
        $effect = new SchemaEffect(
            new Span(0, 0),
            SchemaEffectKind::AlterTable,
            new QualifiedName(null, 't'),
            addedColumns: [new ColumnDeclaration('n', new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull, autoIncrement: true)],
        );
        $altered = new TableDeclaration(new QualifiedName(null, 't'), RelationKind::BaseTable, [
            new ColumnDeclaration('b', new TypeHint(TypeCategory::Integer, 'INT')),
            new ColumnDeclaration('n', new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull, autoIncrement: true),
        ]);
        $before = new TableDefinition(['b'], ['b' => 'INT'], [], [], []);
        $after = new TableDefinition(['b', 'n'], ['b' => 'INT', 'n' => 'INT'], ['n'], ['n'], []);

        self::assertSame(
            'SELECT `b` AS `b`, ROW_NUMBER() OVER () AS `n` FROM `t`',
            (new AlteredTable(new MySqlCastRenderer()))->select($effect, $altered, $after, 't', $before),
        );
    }

    public function testSelectQuotesTheSourceTableAndColumnNames(): void
    {
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'my`table'), renamedTo: new QualifiedName(null, 'renamed'));
        $altered = new TableDeclaration(new QualifiedName(null, 'renamed'), RelationKind::BaseTable, [
            new ColumnDeclaration('select', new TypeHint(TypeCategory::Integer, 'INT')),
        ]);
        $definition = new TableDefinition(['select'], ['select' => 'INT'], [], [], []);

        self::assertSame(
            'SELECT `select` AS `select` FROM `my``table`',
            (new AlteredTable(new MySqlCastRenderer()))->select($effect, $altered, $definition, 'my`table'),
        );
    }

    public function testValueReadsAKeptColumnUnderItsName(): void
    {
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'));
        $definition = new TableDefinition(['id'], ['id' => 'INT'], [], [], [], ['id' => new ColumnType(ColumnTypeFamily::INTEGER, 'INT')]);

        self::assertSame(
            '`id`',
            (new AlteredTable(new MySqlCastRenderer()))->value($effect, new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INT')), $definition),
        );
    }

    public function testValueCastsARedefinedColumnMatchedCaseInsensitively(): void
    {
        $effect = new SchemaEffect(
            new Span(0, 0),
            SchemaEffectKind::AlterTable,
            new QualifiedName(null, 'users'),
            redefinedColumns: ['NAME' => new ColumnDeclaration('name', new TypeHint(TypeCategory::Integer, 'INT'))],
        );
        $definition = new TableDefinition(['name'], ['name' => 'INT'], [], [], [], ['name' => new ColumnType(ColumnTypeFamily::INTEGER, 'INT')]);

        self::assertSame(
            'CAST(`name` AS SIGNED)',
            (new AlteredTable(new MySqlCastRenderer()))->value($effect, new ColumnDeclaration('name', new TypeHint(TypeCategory::Integer, 'INT')), $definition),
        );
    }

    public function testValueKeepsARedefinedColumnWithoutAKnownType(): void
    {
        $effect = new SchemaEffect(
            new Span(0, 0),
            SchemaEffectKind::AlterTable,
            new QualifiedName(null, 'users'),
            redefinedColumns: ['name' => new ColumnDeclaration('name', new TypeHint(TypeCategory::Integer, 'INT'))],
        );
        $definition = new TableDefinition(['name'], ['name' => 'INT'], [], [], []);

        self::assertSame(
            '`name`',
            (new AlteredTable(new MySqlCastRenderer()))->value($effect, new ColumnDeclaration('name', new TypeHint(TypeCategory::Integer, 'INT')), $definition),
        );
    }

    public function testValueReadsTheDefaultOfAnAddedColumn(): void
    {
        $column = new ColumnDeclaration('status', new TypeHint(TypeCategory::Text, 'VARCHAR(10)'), hasDefault: true, defaultExpression: "'new'");
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), addedColumns: [$column]);
        $definition = new TableDefinition(['status'], ['status' => 'VARCHAR(10)'], [], [], [], ['status' => new ColumnType(ColumnTypeFamily::STRING, 'VARCHAR(10)')]);

        self::assertSame("CAST(('new') AS CHAR)", (new AlteredTable(new MySqlCastRenderer()))->value($effect, $column, $definition));
    }

    public function testValueReadsNullForAnAddedNullableColumnWithoutAKnownType(): void
    {
        $column = new ColumnDeclaration('note', new TypeHint(TypeCategory::Text, 'TEXT'));
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), addedColumns: [$column]);
        $definition = new TableDefinition(['note'], ['note' => 'TEXT'], [], [], []);

        self::assertSame('(NULL)', (new AlteredTable(new MySqlCastRenderer()))->value($effect, $column, $definition));
    }

    public function testValueNumbersTheRowsOfAnAddedAutoIncrementColumn(): void
    {
        $column = new ColumnDeclaration('seq', new TypeHint(TypeCategory::Integer, 'INT'), Nullability::NonNull, autoIncrement: true);
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), addedColumns: [$column]);
        $definition = new TableDefinition(['seq'], ['seq' => 'INT'], [], ['seq'], [], ['seq' => new ColumnType(ColumnTypeFamily::INTEGER, 'INT')]);

        self::assertSame('ROW_NUMBER() OVER ()', (new AlteredTable(new MySqlCastRenderer()))->value($effect, $column, $definition));
    }

    public function testValueReadsNullForAGeneratedColumn(): void
    {
        $column = new ColumnDeclaration('upper_name', new TypeHint(TypeCategory::Text, 'VARCHAR(20)'), generated: true, generatedExpression: 'UPPER(name)');
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'));
        $definition = new TableDefinition(['upper_name'], ['upper_name' => 'VARCHAR(20)'], [], [], [], ['upper_name' => new ColumnType(ColumnTypeFamily::STRING, 'VARCHAR(20)')]);

        self::assertSame('NULL', (new AlteredTable(new MySqlCastRenderer()))->value($effect, $column, $definition));
    }

    public function testOldNameReturnsTheNameBeforeARename(): void
    {
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), renamedColumns: ['name' => 'Full_Name']);

        self::assertSame('name', (new AlteredTable(new MySqlCastRenderer()))->oldName($effect, 'full_name'));
    }

    public function testOldNameIsNullForAnAddedColumn(): void
    {
        $effect = new SchemaEffect(
            new Span(0, 0),
            SchemaEffectKind::AlterTable,
            new QualifiedName(null, 'users'),
            addedColumns: [new ColumnDeclaration('Email', new TypeHint(TypeCategory::Text, 'VARCHAR(50)'))],
        );

        self::assertNull((new AlteredTable(new MySqlCastRenderer()))->oldName($effect, 'email'));
    }

    public function testOldNameKeepsAColumnTheChangeLeavesAsItIs(): void
    {
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), renamedColumns: ['a' => 'b']);

        self::assertSame('id', (new AlteredTable(new MySqlCastRenderer()))->oldName($effect, 'id'));
    }

    #[TestWith([TypeCategory::Integer, 'INT', '0'])]
    #[TestWith([TypeCategory::Float, 'DOUBLE', '0'])]
    #[TestWith([TypeCategory::Numeric, 'DECIMAL(10,2)', '0'])]
    #[TestWith([TypeCategory::Boolean, 'BOOLEAN', '0'])]
    #[TestWith([TypeCategory::Text, 'VARCHAR(10)', "''"])]
    #[TestWith([TypeCategory::Blob, 'BLOB', "''"])]
    #[TestWith([TypeCategory::Json, 'JSON', "'null'"])]
    #[TestWith([TypeCategory::Unknown, 'GEOMETRY', 'NULL'])]
    #[TestWith([TypeCategory::Blob, 'POINT', 'NULL'])]
    #[TestWith([TypeCategory::DateTime, 'TIME', "'00:00:00'"])]
    #[TestWith([TypeCategory::DateTime, 'TIME(3)', "'00:00:00'"])]
    #[TestWith([TypeCategory::DateTime, 'DATE', 'NULL'])]
    #[TestWith([TypeCategory::DateTime, 'DATETIME', 'NULL'])]
    public function testImplicitDefaultIsTheValueMySqlFillsANotNullColumnWith(TypeCategory $category, string $declared, string $expected): void
    {
        $column = new ColumnDeclaration('c', new TypeHint($category, $declared), Nullability::NonNull);

        self::assertSame($expected, (new AlteredTable(new MySqlCastRenderer()))->implicitDefault($column));
    }

    public function testImplicitDefaultOfAnEnumIsItsFirstMember(): void
    {
        $column = new ColumnDeclaration('status', new TypeHint(TypeCategory::Text, " enum('it''s','b')", enumValues: ["it's", 'b']), Nullability::NonNull);

        self::assertSame("X'69742773'", (new AlteredTable(new MySqlCastRenderer()))->implicitDefault($column));
    }

    public function testImplicitDefaultOfASetIsTheEmptyString(): void
    {
        $column = new ColumnDeclaration('flags', new TypeHint(TypeCategory::Text, "SET('a','b')", enumValues: ['a', 'b']), Nullability::NonNull);

        self::assertSame("''", (new AlteredTable(new MySqlCastRenderer()))->implicitDefault($column));
    }

    #[TestWith(['TIMESTAMP', true])]
    #[TestWith([' timestamp(6)', true])]
    #[TestWith(['TIME', false])]
    #[TestWith(['DATETIME', false])]
    public function testIsTimestampTellsATimestampColumn(string $declared, bool $expected): void
    {
        $column = new ColumnDeclaration('c', new TypeHint(TypeCategory::DateTime, $declared), Nullability::NonNull);

        self::assertSame($expected, (new AlteredTable(new MySqlCastRenderer()))->isTimestamp($column));
    }

    public function testValueReadsTheZeroTimestampUncastForAnAddedNotNullTimestampColumn(): void
    {
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), addedColumns: [
            new ColumnDeclaration('at', new TypeHint(TypeCategory::DateTime, 'TIMESTAMP'), Nullability::NonNull),
        ]);
        $definition = new TableDefinition(['at'], ['at' => 'TIMESTAMP'], [], ['at'], [], ['at' => new ColumnType(ColumnTypeFamily::TIMESTAMP, 'TIMESTAMP')]);

        self::assertSame("'0000-00-00 00:00:00'", (new AlteredTable(new MySqlCastRenderer()))->value($effect, $effect->addedColumns[0], $definition));
    }

    public function testValueReadsNullForAnAddedNullableTimestampColumn(): void
    {
        $effect = new SchemaEffect(new Span(0, 0), SchemaEffectKind::AlterTable, new QualifiedName(null, 'users'), addedColumns: [
            new ColumnDeclaration('at', new TypeHint(TypeCategory::DateTime, 'TIMESTAMP')),
        ]);
        $definition = new TableDefinition(['at'], ['at' => 'TIMESTAMP'], [], [], [], ['at' => new ColumnType(ColumnTypeFamily::TIMESTAMP, 'TIMESTAMP')]);

        self::assertSame('NULL', (new AlteredTable(new MySqlCastRenderer()))->value($effect, $effect->addedColumns[0], $definition));
    }
}
