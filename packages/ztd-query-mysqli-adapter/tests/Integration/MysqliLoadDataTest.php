<?php

declare(strict_types=1);

namespace Tests\Integration;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\ZtdMysqli;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\UnsupportedSqlException;

#[\PHPUnit\Framework\Attributes\CoversClass(ZtdMysqli::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Session\MultiQueryExecution::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\ZtdMysqliStatement::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Session\StatementExecution::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Native\MysqliStatementBindingBridge::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(ZtdMysqliException::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor::class)]
#[Large]
final class MysqliLoadDataTest extends TestCase
{
    public function testLocalInfileLoadsOnlyTheShadowTable(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $rawMysqli = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $rawMysqli->set_charset('utf8mb4');
        $table = 'load_' . bin2hex(random_bytes(8));
        $rawMysqli->query(sprintf('CREATE TABLE `%s` (id INT PRIMARY KEY, name VARCHAR(100))', $table));
        try {
            $ztdMysqli = ZtdMysqli::fromMysqli($rawMysqli);

            $stream = tmpfile();
            self::assertIsResource($stream);
            self::assertSame(14, fwrite($stream, "1\tAlice\n2\tBob\n"));
            $metadata = stream_get_meta_data($stream);
            $path = $metadata['uri'] ?? null;
            self::assertIsString($path);

            self::assertNotFalse($ztdMysqli->query(sprintf(
                "LOAD DATA LOCAL INFILE '%s' INTO TABLE `%s`",
                str_replace("'", "''", $path),
                $table,
            )));
            self::assertSame(2, $ztdMysqli->lastAffectedRows());

            $rows = $ztdMysqli->query(sprintf('SELECT id, name FROM `%s` ORDER BY id', $table));
            self::assertInstanceOf(mysqli_result::class, $rows);
            self::assertSame([
                ['id' => '1', 'name' => 'Alice'],
                ['id' => '2', 'name' => 'Bob'],
            ], $rows->fetch_all(MYSQLI_ASSOC));

            $physical = $rawMysqli->query(sprintf('SELECT COUNT(*) AS count FROM `%s`', $table));
            self::assertInstanceOf(mysqli_result::class, $physical);
            self::assertSame([['count' => '0']], $physical->fetch_all(MYSQLI_ASSOC));
        } finally {
            $rawMysqli->query("DROP TABLE `{$table}`");
            $rawMysqli->close();
        }
    }

    public function testInfileWithoutLocalIsRefusedAsMySqlRefusesItInsteadOfLoadingTheClientsFile(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $rawMysqli = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $rawMysqli->set_charset('utf8mb4');
        $table = 'load_' . bin2hex(random_bytes(8));
        $rawMysqli->query(sprintf('CREATE TABLE `%s` (id INT PRIMARY KEY, name VARCHAR(255))', $table));
        $stream = tmpfile();
        self::assertIsResource($stream);
        self::assertSame(8, fwrite($stream, "1\tCarol\n"));
        $path = stream_get_meta_data($stream)['uri'] ?? null;
        self::assertIsString($path);
        $sql = sprintf("LOAD DATA INFILE '%s' INTO TABLE `%s`", str_replace("'", "''", $path), $table);
        mysqli_report(MYSQLI_REPORT_OFF);
        try {
            self::assertFalse($rawMysqli->query($sql));
            self::assertSame(1290, $rawMysqli->errno);
        } finally {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        }
        try {
            $ztdMysqli = ZtdMysqli::fromMysqli($rawMysqli);
            self::assertNotFalse($ztdMysqli->query(sprintf("INSERT INTO `%s` (id, name) VALUES (1, 'Alice')", $table)));
            try {
                $ztdMysqli->query($sql);
                self::fail('Expected the session to refuse LOAD DATA without LOCAL.');
            } catch (ZtdMysqliException $exception) {
                $databaseException = $exception->getPrevious();
                self::assertInstanceOf(DatabaseException::class, $databaseException);
                $refusal = $databaseException->getPrevious();
                self::assertInstanceOf(UnsupportedSqlException::class, $refusal);
                self::assertSame('LOAD DATA without LOCAL cannot be simulated', $refusal->getCategory());
            }
            $rows = $ztdMysqli->query(sprintf('SELECT id, name FROM `%s` ORDER BY id', $table));
            self::assertInstanceOf(mysqli_result::class, $rows);
            self::assertSame([['id' => '1', 'name' => 'Alice']], $rows->fetch_all(MYSQLI_ASSOC));
            $physical = $rawMysqli->query(sprintf('SELECT COUNT(*) AS count FROM `%s`', $table));
            self::assertInstanceOf(mysqli_result::class, $physical);
            self::assertSame([['count' => '0']], $physical->fetch_all(MYSQLI_ASSOC));
        } finally {
            $rawMysqli->query("DROP TABLE `{$table}`");
            $rawMysqli->close();
        }
    }
}
