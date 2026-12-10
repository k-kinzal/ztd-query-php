<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Overlay\StatementKind;
use SqlSemantics\Platform\PostgreSql\Contract\GrammarRelease;
use SqlSemantics\Platform\PostgreSql\Operation;
use SqlSemantics\Platform\PostgreSql\Semantics;

#[CoversClass(Operation::class)]
final class OperationTest extends TestCase
{
    public function testToStringPreservesExactSql(): void
    {
        $sql = 'SELECT /* keep */ 1 AS one';
        $op = (new Semantics())->analyze($sql);

        self::assertSame($sql, $op->toString());
    }

    public function testOverlayReturnsSemanticOverlay(): void
    {
        $op = (new Semantics())->analyze('SELECT 1 AS one');

        self::assertSame(StatementKind::Select, $op->overlay()->kind);
    }

    public function testTreeReturnsLosslessCst(): void
    {
        $sql = 'SELECT  1   AS one';
        $op = (new Semantics())->analyze($sql);

        self::assertSame($sql, $op->tree()->toString());
    }

    public function testProfileReturnsLanguageProfile(): void
    {
        $op = (new Semantics(GrammarRelease::PostgreSql166->value))->analyze('SELECT 1');

        self::assertSame(GrammarRelease::PostgreSql166, $op->profile()->grammar);
    }

    public function testDeclarationsReturnsCreatedTables(): void
    {
        $op = (new Semantics())->analyze('CREATE TABLE items (id INT PRIMARY KEY, name TEXT)');

        self::assertCount(1, $op->declarations());
        self::assertSame('items', $op->declarations()[0]->name->name);
    }

    public function testFieldsReturnsOrderedResultFields(): void
    {
        $op = (new Semantics())->analyze('SELECT 1 AS a, 2 AS b');

        self::assertCount(2, $op->fields());
        self::assertSame('a', $op->fields()[0]->name);
        self::assertSame('b', $op->fields()[1]->name);
    }

    public function testFieldFindsCaseSensitively(): void
    {
        $op = (new Semantics())->analyze('SELECT 1 AS "MixCase", 2 AS plain');

        self::assertNotNull($op->field('MixCase'));
        self::assertNull($op->field('mixcase'));
        self::assertNotNull($op->field('plain'));
    }
}
