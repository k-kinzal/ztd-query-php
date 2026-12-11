<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\TypeCategory;

#[CoversClass(TableDefinitionBinder::class)]
final class TableDefinitionBinderTest extends TestCase
{
    public function testExtractColumnsHandlesPrimaryKeyAndGenerated(): void
    {
        $sql = 'CREATE TABLE t (id INT, name TEXT NOT NULL, full_name TEXT GENERATED ALWAYS AS (name) STORED, PRIMARY KEY (id))';
        $tree = (new PostgreSqlParser('pg-17.2'))->parse($sql);
        $create = $tree->find('CreateStmt')[0];
        $cols = TableDefinitionBinder::extractColumns($create);

        self::assertCount(3, $cols);
        self::assertTrue($cols[0]->primaryKey);
        self::assertSame(Nullability::NonNull, $cols[0]->nullability);
        self::assertSame(TypeCategory::Text, $cols[1]->type->category);
        self::assertTrue($cols[2]->generated);
    }

    public function testExtractColumnDefExtractsSingleColumn(): void
    {
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('CREATE TABLE t (age INTEGER NOT NULL)');
        $colDef = $tree->find('columnDef')[0];
        $col = TableDefinitionBinder::extractColumnDef($colDef);

        self::assertNotNull($col);
        self::assertSame('age', $col->name);
        self::assertSame(Nullability::NonNull, $col->nullability);
    }

    public function testExtractDefinitionIncludesConstraintsAndSerial(): void
    {
        $sql = 'CREATE TABLE t (id BIGSERIAL PRIMARY KEY, email TEXT UNIQUE, parent_id INT REFERENCES p(id), CHECK (id > 0))';
        $create = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('CreateStmt')[0];
        $def = TableDefinitionBinder::extractDefinition($create, $sql);

        self::assertSame(['id'], $def['primaryKey']);
        self::assertTrue($def['columns'][0]->autoIncrement);
        self::assertTrue($def['columns'][0]->hasDefault);
        self::assertCount(1, $def['uniques']);
        self::assertCount(1, $def['foreignKeys']);
        self::assertCount(1, $def['checks']);
    }

    public function testBuildColumnDeclarationAppliesSerialAndTablePk(): void
    {
        $sql = 'CREATE TABLE t (id SERIAL)';
        $colDef = (new PostgreSqlParser('pg-17.2'))->parse($sql)->find('columnDef')[0];
        $state = [
            'notNull' => false,
            'primaryKey' => false,
            'unique' => false,
            'hasDefault' => false,
            'defaultExpression' => null,
            'defaultSpan' => null,
            'autoIncrement' => false,
            'generated' => false,
            'generatedExpression' => null,
            'generatedSpan' => null,
            'generatedStorage' => null,
            'uniques' => [],
            'foreignKeys' => [],
            'checks' => [],
        ];
        $col = TableDefinitionBinder::buildColumnDeclaration($colDef, 'id', $state, ['id']);

        self::assertTrue($col->primaryKey);
        self::assertTrue($col->autoIncrement);
        self::assertSame(Nullability::NonNull, $col->nullability);
    }
}
