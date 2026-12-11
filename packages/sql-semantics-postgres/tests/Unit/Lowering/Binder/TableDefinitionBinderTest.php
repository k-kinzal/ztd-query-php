<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Overlay\Nullability;
use SqlSemantics\Overlay\TypeCategory;
use SqlSemantics\Platform\PostgreSql\Lowering\Binder\TableDefinitionBinder;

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
}
