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
use Tests\Fake\Conformance\KeyCase;
use Tests\Fake\Conformance\KeySpace;
use Tests\Fake\Conformance\MySql\MySqlKeyForm;
use Tests\Fake\WriteObservation;
use ZtdQuery\Adapter\Pdo\ZtdPdo;

/**
 * @requires extension pdo_mysql
 * @group integration
 * @group mysql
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
        return KeySpace::cases(MySqlKeyForm::cases());
    }

    #[DataProvider('providerWrites')]
    public function testZtdWritesWhatMySqlWrites(KeyCase $case): void
    {
        $endpoint = Testcontainers::run(MySqlRelease::fromEnvironment())->getData(Endpoint::class);
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $admin = new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options);
        $drop = static function () use ($admin): void {
            $admin->exec('DROP TABLE IF EXISTS keyed_child');
            $admin->exec('DROP TABLE IF EXISTS keyed');
        };
        $create = static function () use ($admin, $case, $drop): void {
            $drop();
            array_map($admin->exec(...), $case->layout->create());
        };
        try {
            $create();
            $expected = WriteObservation::of(new PDO($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), [KeyCase::EXISTING], $case->sql(), KeyCase::READ);
            $create();
            $actual = WriteObservation::of(new ZtdPdo($endpoint->dsn(), $endpoint->username, $endpoint->password, $options), [KeyCase::EXISTING], $case->sql(), KeyCase::READ);
        } finally {
            $drop();
        }

        self::assertSame($expected, $actual, $case->name());
    }
}
