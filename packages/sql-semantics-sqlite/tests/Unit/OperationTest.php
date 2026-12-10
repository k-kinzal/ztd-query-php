<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Platform\Sqlite\Operation;
use SqlSemantics\Platform\Sqlite\Semantics;

#[CoversClass(Operation::class)]
final class OperationTest extends TestCase
{
    public function testToStringPreservesInputLosslessly(): void
    {
        $sql = '  SELECT /* c */ id, name AS user_name FROM users  ';
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)')]);
        $op = $s->analyze($sql, $ctx);

        self::assertSame($sql, $op->toString());
    }

    public function testOverlayReturnsSemanticOverlay(): void
    {
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY)')]);
        $op = $s->analyze('SELECT id FROM users', $ctx);

        self::assertSame(StatementKind::Select, $op->overlay()->kind);
    }

    public function testTreeReturnsCstRoot(): void
    {
        $s = new Semantics();
        $op = $s->analyze('SELECT 1');

        self::assertSame('SELECT 1', $op->tree()->toString());
    }

    public function testProfileReturnsLanguageProfile(): void
    {
        $s = new Semantics();
        $op = $s->analyze('SELECT 1');

        self::assertSame($s->profile(), $op->profile());
    }

    public function testDeclarationsReturnsDeclaredTablesOnCreate(): void
    {
        $s = new Semantics();
        $op = $s->analyze('CREATE TABLE items (id INTEGER PRIMARY KEY, price REAL)');

        self::assertCount(1, $op->declarations());
        self::assertSame('items', $op->declarations()[0]->name->name);
    }

    public function testFieldsReturnsOutputFields(): void
    {
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)')]);
        $op = $s->analyze('SELECT id, name FROM users', $ctx);

        self::assertCount(2, $op->fields());
        self::assertSame('id', $op->fields()[0]->name);
        self::assertSame('name', $op->fields()[1]->name);
    }

    public function testFieldLooksUpOutputFieldCaseInsensitively(): void
    {
        $s = new Semantics();
        $ctx = $s->context([$s->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)')]);
        $op = $s->analyze('SELECT id, name FROM users', $ctx);

        self::assertNotNull($op->field('NAME'));
        self::assertNull($op->field('missing'));
    }
}
