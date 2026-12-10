<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Mode;
use SqlSemantics\Platform\MySql\Semantics;

#[CoversClass(Semantics::class)]
final class SemanticsTest extends TestCase
{
    public function testProfileReflectsVersionAndMode(): void
    {
        $semantics = new Semantics('8.4.7', Mode::fromString('ANSI_QUOTES'));

        self::assertTrue($semantics->profile()->lexical->ansiQuotes);
    }

    public function testContextUsesCurrentDatabaseByDefault(): void
    {
        $semantics = new Semantics('8.4.7');

        self::assertSame('(current)', $semantics->context()->catalog->defaultSchema);
    }

    public function testAnalyzeBindsColumnsAndParameters(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL)');
        $ctx = $semantics->context()->withTables(...$ddl->declarations());

        $op = $semantics->analyze('SELECT u.id, u.name FROM users u WHERE u.id = ?', $ctx);

        self::assertFalse($op->overlay()->hasErrors());
        self::assertCount(2, $op->fields());
        self::assertCount(1, $op->overlay()->parameters);
    }

    public function testInspectReturnsOperationWithoutThrowing(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64) NOT NULL)');
        $ctx = $semantics->context()->withTables(...$ddl->declarations());

        $op = $semantics->inspect('SELECT u.id, u.name FROM users u WHERE u.id = ?', $ctx);

        self::assertCount(1, $op->overlay()->parameters);
        self::assertSame('users', $op->overlay()->tableReferences[0]->name->name);
    }

    public function testSplitBreaksScriptIntoStatements(): void
    {
        $semantics = new Semantics('8.0.44');
        $statements = $semantics->split('SELECT 1; SELECT 2');

        self::assertCount(2, $statements);
        self::assertSame('SELECT 1;', $statements[0]);
        self::assertSame(' SELECT 2', $statements[1]);
    }

    public function testApplyUpdatesContextImmutably(): void
    {
        $semantics = new Semantics('8.0.44');
        $base = $semantics->context([]);
        $create = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY, name VARCHAR(64))');
        $afterCreate = $semantics->apply($create, $base);

        self::assertCount(0, $base->catalog->tables);
        self::assertCount(1, $afterCreate->catalog->tables);

        $drop = $semantics->analyze('DROP TABLE users');
        $afterDrop = $semantics->apply($drop, $afterCreate);

        self::assertCount(0, $afterDrop->catalog->tables);
    }

    public function testAnalyzeAllAnalyzesScriptStatements(): void
    {
        $semantics = new Semantics('8.0.44');
        $ddl = $semantics->analyze('CREATE TABLE users (id INT PRIMARY KEY)');
        $ops = $semantics->analyzeAll('SELECT id FROM users; SELECT 1', [$ddl]);

        self::assertCount(2, $ops);
        self::assertSame('id', $ops[0]->fields()[0]->name);
        self::assertSame('1', $ops[1]->fields()[0]->name);
    }
}
