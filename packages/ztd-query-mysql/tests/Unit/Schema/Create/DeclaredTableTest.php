<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Create;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\ReferentialAction as DeclaredAction;
use SqlSemantics\Schema\TableDeclaration;
use ZtdQuery\Platform\MySql\Schema\Create\DeclaredTable;
use ZtdQuery\Platform\MySql\Schema\MySqlColumnTypeMapper;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Schema\ColumnDeclaration;
use ZtdQuery\Schema\ColumnTypeFamily;
use ZtdQuery\Schema\Key\ForeignKeyDefinition;
use ZtdQuery\Schema\Key\IdentityGenerationStrategy;
use ZtdQuery\Schema\Key\ReferentialAction;
use ZtdQuery\Schema\Partition\TablePartitioning;

#[CoversClass(DeclaredTable::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
#[UsesClass(MySqlColumnTypeMapper::class)]
#[UsesClass(\ZtdQuery\Platform\MySql\Schema\Create\CheckConstraints::class)]
#[UsesClass(\ZtdQuery\Schema\CheckConstraint::class)]
final class DeclaredTableTest extends TestCase
{
    public function testDefinitionOfADeclaredTable(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze(
            "CREATE TABLE child (id INT AUTO_INCREMENT PRIMARY KEY, code VARCHAR(10) NOT NULL DEFAULT ('x'), "
            . "parent_id INT, kind ENUM('a','b'), total INT AS (id * 2) STORED, UNIQUE (code))",
        );
        self::assertNotNull($statement);

        $definition = (new DeclaredTable())->definition($statement->declarations()[0], new TablePartitioning(['p0' => 'TRUE']));

        self::assertNotNull($definition);
        self::assertSame(['id', 'code', 'parent_id', 'kind', 'total'], $definition->columns);
        self::assertSame(['id' => 'INT', 'code' => 'VARCHAR(10)', 'parent_id' => 'INT', 'kind' => "ENUM('a','b')", 'total' => 'INT'], $definition->columnTypes);
        self::assertEquals([
            'id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
            'code' => new ColumnDeclaration(ColumnTypeFamily::STRING, 'VARCHAR(10)'),
            'parent_id' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
            'kind' => new ColumnDeclaration(ColumnTypeFamily::STRING, "ENUM('a','b')"),
            'total' => new ColumnDeclaration(ColumnTypeFamily::INTEGER, 'INT'),
        ], $definition->typedColumns);
        self::assertSame(['id'], $definition->primaryKeys);
        self::assertSame(['id', 'code'], $definition->notNullColumns);
        self::assertSame(['code' => ['code']], $definition->uniqueConstraints);
        self::assertSame(['code' => "'x'"], $definition->columnDefaults);
        self::assertSame(['id' => IdentityGenerationStrategy::MaxValue], $definition->identityStrategies);
        self::assertSame(['total' => 'id * 2'], $definition->generatedExpressions);
        self::assertEquals(new TablePartitioning(['p0' => 'TRUE']), $definition->partitioning);
    }

    public function testDefinitionIsNullForADeclarationWithoutColumns(): void
    {
        self::assertNull((new DeclaredTable())->definition(new TableDeclaration(new QualifiedName(null, 'e'), RelationKind::BaseTable, [])));
    }

    public function testUniqueConstraintsNamesUnnamedKeysAfterTheirFirstColumn(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (code INT, kind INT, UNIQUE (code), UNIQUE (code, kind), UNIQUE KEY named (kind))');
        self::assertNotNull($statement);

        self::assertSame(
            ['code' => ['code'], 'code_2' => ['code', 'kind'], 'named' => ['kind']],
            (new DeclaredTable())->uniqueConstraints($statement->declarations()[0]),
        );
    }

    public function testUniqueConstraintsLeavesOutAKeyOnThePrimaryKeyColumns(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE t (id INT, UNIQUE (id), PRIMARY KEY (id))');
        self::assertNotNull($statement);

        self::assertSame([], (new DeclaredTable())->uniqueConstraints($statement->declarations()[0]));
    }

    /**
     * @param array<string, list<string>> $taken
     */
    #[TestWith(['a', [], 'a'])]
    #[TestWith(['code', ['code' => ['code']], 'code_2'])]
    #[TestWith(['code', ['code' => ['code'], 'CODE_2' => ['x']], 'code_3'])]
    #[TestWith(['primary', [], 'primary_2'])]
    #[TestWith(['Primary', [], 'Primary_2'])]
    public function testFreeName(string $column, array $taken, string $expected): void
    {
        self::assertSame($expected, DeclaredTable::freeName($column, $taken));
    }

    public function testForeignKeysNamesUnnamedKeysAfterTheTable(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze(
            'CREATE TABLE child (id INT, parent_id INT, '
            . 'FOREIGN KEY (parent_id) REFERENCES parent (id) ON DELETE CASCADE, '
            . 'CONSTRAINT fk2 FOREIGN KEY (parent_id) REFERENCES parent (id) ON UPDATE SET NULL, '
            . 'FOREIGN KEY (parent_id) REFERENCES other (id))',
        );
        self::assertNotNull($statement);
        $declaration = $statement->declarations()[0];

        self::assertEquals([
            'child_ibfk_1' => new ForeignKeyDefinition(['parent_id'], 'parent', ['id'], ReferentialAction::Cascade, ReferentialAction::NoAction),
            'fk2' => new ForeignKeyDefinition(['parent_id'], 'parent', ['id'], ReferentialAction::NoAction, ReferentialAction::SetNull),
            'child_ibfk_2' => new ForeignKeyDefinition(['parent_id'], 'other', ['id'], ReferentialAction::NoAction, ReferentialAction::NoAction),
        ], (new DeclaredTable())->foreignKeys('child', $declaration->foreignKeys));
    }

    public function testForeignKeysLeavesOutAKeyWithoutColumns(): void
    {
        self::assertSame([], (new DeclaredTable())->foreignKeys('t', [new ForeignKeyConstraint(null, [], new QualifiedName(null, 'p'))]));
    }

    #[TestWith([DeclaredAction::Cascade, ReferentialAction::Cascade])]
    #[TestWith([DeclaredAction::Restrict, ReferentialAction::Restrict])]
    #[TestWith([DeclaredAction::SetNull, ReferentialAction::SetNull])]
    #[TestWith([DeclaredAction::SetDefault, ReferentialAction::SetDefault])]
    #[TestWith([DeclaredAction::NoAction, ReferentialAction::NoAction])]
    #[TestWith([null, ReferentialAction::NoAction])]
    public function testAction(?DeclaredAction $action, ReferentialAction $expected): void
    {
        self::assertSame($expected, DeclaredTable::action($action));
    }

    public function testDefinitionReadsTheCheckConstraints(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('CREATE TABLE stock (qty INT CHECK (qty >= 0))');
        self::assertNotNull($statement);

        $definition = (new DeclaredTable())->definition($statement->declarations()[0], null);

        self::assertNotNull($definition);
        self::assertSame('stock_chk_1', $definition->checkConstraints[0]->name ?? null);
        self::assertSame('qty >= 0', $definition->checkConstraints[0]->expression ?? null);
    }
}
