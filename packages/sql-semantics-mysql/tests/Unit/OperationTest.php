<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Operation;
use SqlSemantics\Platform\MySql\Semantics;

#[CoversClass(Operation::class)]
final class OperationTest extends TestCase
{
    public function testToStringPreservesLosslessSql(): void
    {
        $sql = 'SELECT /* keep */ id, name FROM users WHERE id = 1';
        $op = (new Semantics('8.0.44'))->analyze($sql);

        self::assertSame($sql, $op->toString());
    }

    public function testOverlayReturnsResultShape(): void
    {
        $op = (new Semantics('9.1.0'))->analyze('SELECT 1 AS one');

        self::assertSame('one', $op->overlay()->shape?->fields[0]->name);
    }

    public function testTreePreservesSqlText(): void
    {
        $op = (new Semantics('9.1.0'))->analyze('SELECT 1 AS one');

        self::assertSame('SELECT 1 AS one', $op->tree()->toString());
    }

    public function testProfileMatchesSemanticsProfile(): void
    {
        $semantics = new Semantics('9.1.0');
        $op = $semantics->analyze('SELECT 1 AS one');

        self::assertTrue($op->profile()->compatibleWith($semantics->profile()));
    }

    public function testDeclarationsReturnsDdlTables(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY, title VARCHAR(100) NOT NULL)');

        self::assertCount(1, $ddl->declarations());
        self::assertSame('items', $ddl->declarations()[0]->name->name);
    }

    public function testFieldsReturnsOutputFields(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY, title VARCHAR(100) NOT NULL)');
        $ctx = $semantics->context()->withTables(...$ddl->declarations());
        $query = $semantics->analyze('SELECT id, title FROM items', $ctx);

        self::assertCount(2, $query->fields());
    }

    public function testFieldFindsColumnCaseInsensitively(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE items (id INT PRIMARY KEY, title VARCHAR(100) NOT NULL)');
        $ctx = $semantics->context()->withTables(...$ddl->declarations());
        $query = $semantics->analyze('SELECT id, title FROM items', $ctx);

        self::assertSame('id', $query->field('ID')?->name);
        self::assertNull($query->field('missing'));
    }
}
