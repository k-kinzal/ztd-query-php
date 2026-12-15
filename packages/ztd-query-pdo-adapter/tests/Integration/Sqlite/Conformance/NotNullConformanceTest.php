<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite\Conformance;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Conformance\Sqlite\SqliteWriteForm;
use Tests\Fake\Conformance\WriteCase;
use Tests\Fake\Conformance\WriteSpace;
use Tests\Fake\WriteObservation;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_sqlite
 */
#[CoversNothing]
#[Large]
final class NotNullConformanceTest extends TestCase
{
    /**
     * @return iterable<string, array{WriteCase}>
     */
    public static function providerWrites(): iterable
    {
        return WriteSpace::cases(SqliteWriteForm::cases());
    }

    #[DataProvider('providerWrites')]
    public function testZtdWritesWhatSqliteWrites(WriteCase $case): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $native->exec(WriteCase::TABLE);
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $raw->exec(WriteCase::TABLE);

        self::assertSame(
            WriteObservation::of($native, $case->setup(), $case->sql(), WriteCase::READ),
            WriteObservation::of(ZtdPdo::fromPdo($raw), $case->setup(), $case->sql(), WriteCase::READ),
            $case->sql(),
        );
    }
}
