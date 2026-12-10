<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Dialect;

#[CoversClass(Dialect::class)]
final class DialectTest extends TestCase
{
    public function testDatabaseReturnsSqlite(): void
    {
        self::assertSame('sqlite', Dialect::Sqlite->database());
    }
}
