<?php

declare(strict_types=1);

namespace Tests\Integration\MySql\Conformance;

use Container\Endpoint;
use Container\MySqlRelease;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use Tests\Fake\Conformance\MySql\MySqlWriteForm;
use Tests\Fake\Conformance\WriteCase;
use Tests\Fake\Conformance\WriteSpace;
use Tests\Fake\WriteObservation;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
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
        return WriteSpace::cases(MySqlWriteForm::cases(), ['STRICT_TRANS_TABLES', '']);
    }

    #[DataProvider('providerWrites')]
    public function testZtdWritesWhatMySqlWrites(WriteCase $case): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION sql_mode = '$case->mode'"];
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        try {
            $admin->exec('DROP TABLE IF EXISTS written');
            $admin->exec(WriteCase::TABLE);
            $expected = WriteObservation::of(new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), $case->setup(), $case->sql(), WriteCase::READ);
            $admin->exec('DROP TABLE written');
            $admin->exec(WriteCase::TABLE);
            $actual = WriteObservation::of(new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), $case->setup(), $case->sql(), WriteCase::READ);
        } finally {
            $admin->exec('DROP TABLE IF EXISTS written');
        }

        self::assertSame($expected, $actual, $case->sql());
    }
}
