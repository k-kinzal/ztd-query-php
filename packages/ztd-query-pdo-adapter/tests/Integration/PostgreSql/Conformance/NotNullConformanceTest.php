<?php

declare(strict_types=1);

namespace Tests\Integration\PostgreSql\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\Fake\Conformance\PostgreSql\PostgreSqlScratch;
use Tests\Fake\Conformance\PostgreSql\PostgreSqlWriteForm;
use Tests\Fake\Conformance\WriteCase;
use Tests\Fake\Conformance\WriteSpace;
use Tests\Fake\WriteObservation;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_pgsql
 * @group integration
 * @group postgres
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
        return WriteSpace::cases(PostgreSqlWriteForm::cases());
    }

    #[DataProvider('providerWrites')]
    public function testZtdWritesWhatPostgreSqlWrites(WriteCase $case): void
    {
        $pdo = PostgreSqlScratch::connection();
        $pdo->exec('DROP TABLE IF EXISTS written');
        $pdo->exec(WriteCase::TABLE);
        $expected = WriteObservation::of($pdo, $case->setup(), $case->sql(), WriteCase::READ);
        $pdo->exec('DROP TABLE written');
        $pdo->exec(WriteCase::TABLE);
        $actual = WriteObservation::of(ZtdPdo::fromPdo($pdo), $case->setup(), $case->sql(), WriteCase::READ);

        self::assertSame($expected, $actual, $case->sql());
    }
}
