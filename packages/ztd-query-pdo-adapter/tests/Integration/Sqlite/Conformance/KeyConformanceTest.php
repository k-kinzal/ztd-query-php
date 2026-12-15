<?php

declare(strict_types=1);

namespace Tests\Integration\Sqlite\Conformance;

use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Conformance\KeyCase;
use Tests\Fake\Conformance\KeySpace;
use Tests\Fake\Conformance\Sqlite\SqliteKeyForm;
use Tests\Fake\WriteObservation;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_sqlite
 */
#[CoversNothing]
#[Large]
final class KeyConformanceTest extends TestCase
{
    /**
     * @return iterable<string, array{KeyCase}>
     */
    public static function providerWrites(): iterable
    {
        return KeySpace::cases(SqliteKeyForm::cases());
    }

    #[DataProvider('providerWrites')]
    public function testZtdWritesWhatSqliteWrites(KeyCase $case): void
    {
        $native = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        array_map($native->exec(...), $case->layout->create());
        $raw = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        array_map($raw->exec(...), $case->layout->create());

        self::assertSame(
            WriteObservation::of($native, [KeyCase::EXISTING], $case->sql(), KeyCase::READ),
            WriteObservation::of(ZtdPdo::fromPdo($raw), [KeyCase::EXISTING], $case->sql(), KeyCase::READ),
            $case->name(),
        );
    }
}
