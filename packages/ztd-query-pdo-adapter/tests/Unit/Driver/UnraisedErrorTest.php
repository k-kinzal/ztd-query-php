<?php

declare(strict_types=1);

namespace Tests\Unit\Driver;

use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Pdo\Driver\UnraisedError;

#[CoversClass(UnraisedError::class)]
final class UnraisedErrorTest extends TestCase
{
    public function testCarriesTheErrorInformationAsAPdoExceptionDoes(): void
    {
        $error = new UnraisedError(['23000', 19, 'cannot store TEXT value in INT column t.v']);

        self::assertSame('23000', $error->getCode());
        self::assertSame(['23000', 19, 'cannot store TEXT value in INT column t.v'], $error->errorInfo);
        self::assertSame('', $error->getMessage());
    }

    public function testRecordedByReadsTheErrorAStatementRecordedWithoutRaisingIt(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $statement = $pdo->query("SELECT CASE WHEN x = 2 THEN json_extract('{}', 'no path ' || x) ELSE x END FROM (SELECT 1 AS x UNION ALL SELECT 2)");
        self::assertNotFalse($statement);
        self::assertSame([[1]], [$statement->fetch(PDO::FETCH_NUM)]);
        self::assertFalse($statement->fetch(PDO::FETCH_NUM));

        $error = UnraisedError::recordedBy($statement);

        self::assertNotNull($error);
        self::assertSame(['HY000', 1, "bad JSON path: 'no path 2'"], $error->errorInfo);
    }

    public function testRecordedByIsNullWhereTheStatementSucceeded(): void
    {
        $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]);
        $statement = $pdo->query('SELECT 1');
        self::assertNotFalse($statement);
        $statement->fetchAll();

        self::assertNull(UnraisedError::recordedBy($statement));
    }
}
