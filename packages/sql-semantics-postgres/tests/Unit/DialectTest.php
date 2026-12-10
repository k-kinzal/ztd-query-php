<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\PostgreSql\Dialect;

#[CoversClass(Dialect::class)]
final class DialectTest extends TestCase
{
    public function testDatabaseReturnsPostgresql(): void
    {
        self::assertSame('postgresql', Dialect::PostgreSql->database());
    }
}
