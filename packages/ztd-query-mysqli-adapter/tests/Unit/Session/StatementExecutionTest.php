<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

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
use ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution;
use ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor;
use ZtdQuery\Adapter\Mysqli\Session\StatementExecution;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;

#[CoversClass(StatementExecution::class)]
#[Large]
#[UsesClass(MysqliConnection::class)]
#[UsesClass(MysqliResultStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion::class)]
#[UsesClass(MysqliResultColumnExtractor::class)]
#[UsesClass(MysqliResultProcessor::class)]
#[UsesClass(ZtdMysqliException::class)]
#[UsesClass(ConnectionExecution::class)]
final class StatementExecutionTest extends TestCase
{
    public function testNativeReturnsThePreparedStatement(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $plan = $executor->rewrite('INSERT INTO items VALUES (7)');
            $statement = $native->prepare($plan->sql());
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $execution = new StatementExecution($statement, $executor, $plan);

            self::assertSame($statement, $execution->native());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testResultTracksSimulatedWrites(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $plan = $executor->rewrite('INSERT INTO items VALUES (7)');
            $statement = $native->prepare($plan->sql());
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $execution = new StatementExecution($statement, $executor, $plan);

            self::assertNull($execution->result());
            self::assertTrue($execution->execute());
            self::assertNotNull($execution->result());
            self::assertSame(1, $execution->result()->rowCount());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testAffectedRowsReturnsTheSimulatedCount(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $plan = $executor->rewrite('INSERT INTO items VALUES (7)');
            $statement = $native->prepare($plan->sql());
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $execution = new StatementExecution($statement, $executor, $plan);

            self::assertTrue($execution->execute());
            self::assertSame(1, $execution->affectedRows());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testExecuteDoesNotWriteThePhysicalTable(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $plan = $executor->rewrite('INSERT INTO items VALUES (7)');
            $statement = $native->prepare($plan->sql());
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $execution = new StatementExecution($statement, $executor, $plan);

            self::assertTrue($execution->execute());
            $result = $native->query('SELECT COUNT(*) FROM items');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame(['0'], $result->fetch_row());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testGetResultReturnsTheBufferedSelect(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $plan = $executor->rewrite('SELECT 7 AS id');
            $statement = $native->prepare($plan->sql());
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $execution = new StatementExecution($statement, $executor, $plan);

            self::assertTrue($execution->execute());
            $result = $execution->getResult();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => 7]], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->close();
        }
    }

    public function testGetResultAnswersFalseAfterASimulatedWrite(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $plan = $executor->rewrite('INSERT INTO items VALUES (1)');
            $statement = $native->prepare($plan->sql());
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $execution = new StatementExecution($statement, $executor, $plan);

            self::assertTrue($execution->execute());
            self::assertFalse($execution->getResult());
            self::assertSame([['id' => 1]], $executor->session()->store()->get('items'));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testFetchReturnsNullForAWritingStatement(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $plan = $executor->rewrite('INSERT INTO items VALUES (7)');
            $statement = $native->prepare($plan->sql());
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $execution = new StatementExecution($statement, $executor, $plan);

            self::assertTrue($execution->execute());
            self::assertNull($execution->fetch());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testResetDiscardsTheSimulatedResult(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $plan = $executor->rewrite('INSERT INTO items VALUES (7)');
            $statement = $native->prepare($plan->sql());
            self::assertInstanceOf(mysqli_stmt::class, $statement);
            $execution = new StatementExecution($statement, $executor, $plan);

            self::assertTrue($execution->execute());
            self::assertNotNull($execution->result());
            self::assertTrue($execution->reset());
            self::assertNull($execution->result());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testPrepareRewritesTheStatementForTheSession(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $execution = new StatementExecution($native->stmt_init(), $executor, null);

            self::assertTrue($execution->prepare('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->execute());
            self::assertSame(1, $execution->affectedRows());
            self::assertTrue($execution->prepare('SELECT id FROM items'));
            self::assertTrue($execution->execute());
            $result = $execution->getResult();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => 7]], $result->fetch_all(MYSQLI_ASSOC));
            $physical = $native->query('SELECT COUNT(*) FROM items');
            self::assertInstanceOf(mysqli_result::class, $physical);
            self::assertSame(['0'], $physical->fetch_row());
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testPrepareUsesTheStatementAsWrittenWhenZtdIsDisabled(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $execution = new StatementExecution($native->stmt_init(), $executor, null);

            $executor->session()->disable();
            self::assertTrue($execution->prepare('INSERT INTO items VALUES (7)'));
            self::assertTrue($execution->execute());
            $physical = $native->query('SELECT id FROM items');
            self::assertInstanceOf(mysqli_result::class, $physical);
            self::assertSame([['id' => '7']], $physical->fetch_all(MYSQLI_ASSOC));
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }

    public function testPrepareWrapsRewriteRefusals(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        $native = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
        $native->set_charset('utf8mb4');
        $native->query('CREATE TABLE items (id INT PRIMARY KEY)');
        try {
            $executor = (new ConnectionExecution($native))->executor();
            $execution = new StatementExecution($native->stmt_init(), $executor, null);

            $this->expectException(ZtdMysqliException::class);
            $execution->prepare('INSERT INTO items VALUES (7, 8)');
        } finally {
            $native->query('DROP TABLE items');
            $native->close();
        }
    }
}
