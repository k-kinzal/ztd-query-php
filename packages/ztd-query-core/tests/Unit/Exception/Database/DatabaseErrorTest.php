<?php

declare(strict_types=1);

namespace Tests\Unit\Exception\Database;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Exception\Database\DatabaseError;

#[CoversClass(DatabaseError::class)]
final class DatabaseErrorTest extends TestCase
{
    public function testCarriesWhatMySqlReports(): void
    {
        $error = new DatabaseError('23000', 1062, "Duplicate entry '1' for key 't.PRIMARY'");

        self::assertSame('23000', $error->sqlState);
        self::assertSame(1062, $error->driverErrorCode);
        self::assertSame("Duplicate entry '1' for key 't.PRIMARY'", $error->message);
        self::assertNull($error->detail);
        self::assertNull($error->position);
        self::assertNull($error->hint);
    }

    public function testCarriesWhatPostgreSqlReportsApartFromItsMessage(): void
    {
        $error = new DatabaseError('42601', null, 'syntax error at or near "SELEC"', 'detail', 1, 'hint');

        self::assertNull($error->driverErrorCode);
        self::assertSame('detail', $error->detail);
        self::assertSame(1, $error->position);
        self::assertSame('hint', $error->hint);
    }
}
