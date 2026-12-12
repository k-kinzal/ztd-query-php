<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Semantics;
use SqlSemantics\Span;
use ZtdQuery\Platform\MySql\Sql\Analysis\MySqlStatementAnalyzer;
use ZtdQuery\Platform\MySql\Sql\Analysis\StatementText;

#[CoversClass(StatementText::class)]
#[UsesClass(MySqlStatementAnalyzer::class)]
final class StatementTextTest extends TestCase
{
    public function testBodySpansFromTheFirstTokenToTheLastBeforeTheTerminator(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze('  /* c */ SELECT 1 ; ');

        self::assertNotNull($statement);
        self::assertEquals(new Span(10, 18), (new StatementText($statement))->body());
    }

    public function testBodyIsNullForAStatementWithoutTokens(): void
    {
        self::assertNull((new StatementText((new Semantics())->inspect('-- only a comment')))->body());
    }

    public function testWithoutTerminatorReturnsTheBodyText(): void
    {
        $statement = (new MySqlStatementAnalyzer())->analyze("  /* c */ SELECT 'a;b' ; -- trailing");

        self::assertNotNull($statement);
        self::assertSame("SELECT 'a;b'", (new StatementText($statement))->withoutTerminator());
    }

    public function testWithoutTerminatorIsEmptyForAStatementWithoutTokens(): void
    {
        self::assertSame('', (new StatementText((new Semantics())->inspect('  ')))->withoutTerminator());
    }
}
