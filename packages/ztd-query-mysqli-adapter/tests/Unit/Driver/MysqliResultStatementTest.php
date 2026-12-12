<?php

declare(strict_types=1);

namespace Tests\Unit\Driver;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use mysqli_stmt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Platform\ResultColumnTypeResolver;
use ZtdQuery\Schema\ColumnType;
use ZtdQuery\Schema\ColumnTypeFamily;

#[CoversClass(MysqliResultStatement::class)]
#[Large]
#[UsesClass(MysqliResultColumnExtractor::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion::class)]
final class MysqliResultStatementTest extends TestCase
{
    public function testExecuteRepresentsAWriteWithoutAResultSet(): void
    {
        $statement = new MysqliResultStatement(null, 2);
        self::assertTrue($statement->execute());
        self::assertTrue($statement->execute([1, 2]));
        self::assertSame([], $statement->fetchAll());
        self::assertSame(2, $statement->rowCount());
        self::assertSame([], $statement->resultColumns(self::createStub(ResultColumnTypeResolver::class)));
    }

    public function testRowCountRetainsZeroAndLargeAffectedRowCounts(): void
    {
        self::assertSame(0, (new MysqliResultStatement(null, 0))->rowCount());
        self::assertSame(PHP_INT_MAX, (new MysqliResultStatement(null, '999999999999999999999999999999'))->rowCount());
    }

    public function testFetchAllReadsNativeRowsWithoutLosingColumnNames(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        try {
            $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $connection->set_charset('utf8mb4');
            $result = $connection->query("SELECT 1 AS id, 'Alice' AS name UNION ALL SELECT 2, 'Bob'");
            self::assertInstanceOf(mysqli_result::class, $result);
            $statement = new MysqliResultStatement($result, 2);
            self::assertSame([['id' => '1', 'name' => 'Alice'], ['id' => '2', 'name' => 'Bob']], $statement->fetchAll());
            self::assertSame(2, $statement->rowCount());
            $connection->close();
        } finally {
            $container->stop();
        }
    }

    public function testFetchAllTypesTextRowsAsThePreparedProtocolDoesWhenAsked(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        try {
            $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $connection->set_charset('utf8mb4');
            $connection->query('CREATE TABLE typed (id INT, ratio DOUBLE, price DECIMAL(5, 2), name VARCHAR(5))');
            $connection->query("INSERT INTO typed VALUES (1, 0.5, 1.50, '7')");
            $text = $connection->query('SELECT id, ratio, price, name FROM typed');
            $statement = $connection->prepare('SELECT id, ratio, price, name FROM typed');
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            self::assertTrue($statement->execute());
            $prepared = $statement->get_result();
            self::assertInstanceOf(mysqli_result::class, $text);
            self::assertInstanceOf(mysqli_result::class, $prepared);
            $expected = $prepared->fetch_all(MYSQLI_ASSOC);
            self::assertSame([['id' => 1, 'ratio' => 0.5, 'price' => '1.50', 'name' => '7']], $expected);
            self::assertSame($expected, (new MysqliResultStatement($text, 1, true))->fetchAll());
            $connection->close();
        } finally {
            $container->stop();
        }
    }

    public function testResultColumnsResolvesResultColumnTypes(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        try {
            $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $connection->set_charset('utf8mb4');
            $result = $connection->query("SELECT 1 AS id, 'Alice' AS name");
            self::assertInstanceOf(mysqli_result::class, $result);
            $resolver = self::createStub(ResultColumnTypeResolver::class);
            $resolver->method('resolve')->willReturnCallback(static fn (array $metadata): ColumnType =>
                $metadata['name'] === 'id' ? new ColumnType(ColumnTypeFamily::INTEGER, 'INT') : new ColumnType(ColumnTypeFamily::STRING, 'VARCHAR'));
            $columns = (new MysqliResultStatement($result, 1))->resultColumns($resolver);
            self::assertSame(['id', 'name'], array_column($columns, 'name'));
            self::assertSame(ColumnTypeFamily::INTEGER, $columns[0]->type->family);
            self::assertSame(ColumnTypeFamily::STRING, $columns[1]->type->family);
            $connection->close();
        } finally {
            $container->stop();
        }
    }

}
