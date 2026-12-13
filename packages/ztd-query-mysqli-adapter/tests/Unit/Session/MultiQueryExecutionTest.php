<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution;
use ZtdQuery\Adapter\Mysqli\Session\MultiQueryExecution;
use ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;

#[CoversClass(MultiQueryExecution::class)]
#[Large]
#[UsesClass(ConnectionExecution::class)]
#[UsesClass(MysqliConnection::class)]
#[UsesClass(MysqliResultStatement::class)]
#[UsesClass(MysqliBinaryProtocolCoercion::class)]
#[UsesClass(MysqliResultColumnExtractor::class)]
#[UsesClass(MysqliResultProcessor::class)]
#[UsesClass(ZtdMysqliException::class)]
final class MultiQueryExecutionTest extends TestCase
{
    public function testMultiQueryRunsEachStatementWithTheWritesBeforeIt(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);
            $multi = new MultiQueryExecution($execution);

            self::assertTrue($multi->multiQuery('INSERT INTO items VALUES (7); SELECT id FROM items'));
            self::assertFalse($native->store_result());
            self::assertTrue($multi->moreResults());
            self::assertTrue($multi->nextResult());
            $result = $native->store_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
            self::assertFalse($multi->moreResults());
            self::assertFalse($multi->nextResult());
            $physical = $native->query('SELECT COUNT(*) FROM items');
            self::assertInstanceOf(mysqli_result::class, $physical);
            self::assertSame(['0'], $physical->fetch_row());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testMultiQueryRunsTheNativeStatementsWhenZtdIsDisabled(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $fixture = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $fixture->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);
            $multi = new MultiQueryExecution($execution);

            $execution->executor()->session()->disable();
            self::assertTrue($multi->multiQuery('INSERT INTO items VALUES (7); SELECT id FROM items'));
            self::assertFalse($native->store_result());
            self::assertTrue($multi->moreResults());
            self::assertTrue($multi->nextResult());
            $result = $native->store_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
            self::assertFalse($multi->moreResults());
        } finally {
            $native->close();
            $fixture->query('DROP TABLE items');
            $fixture->close();
        }
    }

    public function testMultiQueryLetsTheNativeConnectionRefuseAnEmptyQuery(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);
            $multi = new MultiQueryExecution($execution);

            $this->expectException(mysqli_sql_exception::class);
            $this->expectExceptionCode(1065);
            $multi->multiQuery(' ');
        } finally {
            $native->close();
        }
    }

    public function testMoreResultsReadsTheNativeConnectionOutsideASequence(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);
            $multi = new MultiQueryExecution($execution);

            self::assertTrue($native->multi_query('SELECT 1; SELECT 2'));
            $first = $native->store_result();
            self::assertInstanceOf(mysqli_result::class, $first);
            $first->free();
            self::assertTrue($multi->moreResults());
            self::assertTrue($multi->nextResult());
            $second = $native->store_result();
            self::assertInstanceOf(mysqli_result::class, $second);
            self::assertSame([['2']], $second->fetch_all());
            self::assertFalse($multi->moreResults());
        } finally {
            $native->close();
        }
    }

    public function testNextResultDiscardsAReadResultTheCallerDidNotTake(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        try {
            $native->set_charset('utf8mb4');
            $execution = new ConnectionExecution($native);
            $multi = new MultiQueryExecution($execution);

            self::assertTrue($multi->multiQuery('SELECT 1 AS a; SELECT 2 AS b'));
            self::assertTrue($multi->nextResult());
            $result = $native->store_result();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['b' => '2']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->close();
        }
    }

    public function testNextResultEndsTheSequenceAtAStatementThatFails(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);
            $multi = new MultiQueryExecution($execution);

            self::assertTrue($multi->multiQuery('INSERT INTO items VALUES (7); INSERT INTO items VALUES (7); SELECT id FROM items'));
            try {
                $multi->nextResult();
                self::fail('The duplicate key was accepted.');
            } catch (ZtdMysqliException $exception) {
                self::assertStringContainsString('Duplicate', $exception->getMessage());
            }
            self::assertFalse($multi->moreResults());
            self::assertFalse($multi->nextResult());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testStopEndsTheSequenceSoTheNativeConnectionAnswers(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $execution = new ConnectionExecution($native);
            $multi = new MultiQueryExecution($execution);

            self::assertTrue($multi->multiQuery('INSERT INTO items VALUES (7); INSERT INTO items VALUES (8)'));
            self::assertTrue($multi->moreResults());
            $multi->stop();
            self::assertFalse($multi->moreResults());
            self::assertFalse($multi->nextResult());
            $result = $execution->query('SELECT id FROM items', MYSQLI_STORE_RESULT);
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }
}
