<?php

declare(strict_types=1);

namespace Tests\Integration\PostgreSql\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Conformance\KeyCase;
use Tests\Fake\Conformance\KeySpace;
use Tests\Fake\Conformance\PostgreSql\PostgreSqlKeyForm;
use Tests\Fake\Conformance\PostgreSql\PostgreSqlScratch;
use Tests\Fake\WriteObservation;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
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
        return KeySpace::cases(PostgreSqlKeyForm::cases());
    }

    #[DataProvider('providerWrites')]
    public function testZtdWritesWhatPostgreSqlWrites(KeyCase $case): void
    {
        $pdo = PostgreSqlScratch::connection();
        $create = static function () use ($pdo, $case): void {
            $pdo->exec('DROP TABLE IF EXISTS keyed_child');
            $pdo->exec('DROP TABLE IF EXISTS keyed');
            array_map($pdo->exec(...), $case->layout->create());
        };
        $create();
        $expected = WriteObservation::of($pdo, [KeyCase::EXISTING], $case->sql(), KeyCase::READ);
        $create();
        $actual = WriteObservation::of(ZtdPdo::fromPdo($pdo), [KeyCase::EXISTING], $case->sql(), KeyCase::READ);

        self::assertSame($expected, $actual, $case->name());
    }
}
