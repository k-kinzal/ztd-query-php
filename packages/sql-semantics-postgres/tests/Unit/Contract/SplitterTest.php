<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Contract\Splitter;

#[CoversClass(Splitter::class)]
final class SplitterTest extends TestCase
{
    public function testSplitSeparatesStatementsAndPreservesLiterals(): void
    {
        $splitter = new Splitter(new PostgreSqlParser('pg-17.2'));

        self::assertSame(['SELECT 1;', " SELECT ';'"], $splitter->split("SELECT 1; SELECT ';'"));
        self::assertSame(['SELECT 1;   '], $splitter->split('SELECT 1;   '));
        self::assertSame([], $splitter->split('   '));
    }
}
