<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\MysqliReporting;
use Tests\Fake\MysqliServer;
use ZtdQuery\Adapter\Mysqli\Session\MysqliRefusal;
use ZtdQuery\Adapter\Mysqli\ZtdMysqliException;
use ZtdQuery\Connection\Exception\DatabaseException;
use ZtdQuery\Exception\Database\DatabaseError;

#[CoversClass(MysqliRefusal::class)]
#[UsesClass(ZtdMysqliException::class)]
#[Large]
final class MysqliRefusalTest extends TestCase
{
    public function testFailReturnsFalseAndLeavesMySqlsErrorOnTheConnectionWhenErrorsAreNotReported(): void
    {
        $connection = MysqliServer::connect();
        $error = new DatabaseError('23000', 1062, "Duplicate entry 'it's' for key 'users.PRIMARY'");
        $refusal = new ZtdMysqliException('refused', 0, new DatabaseException($error->message, 1062, 0, null, $error));

        $outcome = MysqliReporting::of(MYSQLI_REPORT_OFF, static fn (): bool => (new MysqliRefusal($connection))->fail($refusal, 'query'), $connection);
        $connection->close();

        self::assertSame(['returned' => false, 'warnings' => [], 'origins' => [], 'errno' => 1062, 'error' => "Duplicate entry 'it's' for key 'users.PRIMARY'", 'sqlstate' => '23000'], $outcome);
    }

    public function testFailThrowsTheMySqlErrorUnderStrictReporting(): void
    {
        $connection = MysqliServer::connect();
        $error = new DatabaseError('42000', 1064, "You have an error in your SQL syntax; check the manual that corresponds to your MySQL server version for the right syntax to use near 'SELEC 1' at line 1");
        $refusal = new ZtdMysqliException('refused', 0, new DatabaseException($error->message, 1064, 0, null, $error));

        $outcome = MysqliReporting::of(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT, static fn (): bool => (new MysqliRefusal($connection))->fail($refusal, 'real_query'));
        $connection->close();

        self::assertSame(['exception' => mysqli_sql_exception::class, 'code' => 1064, 'sqlstate' => '42000', 'message' => $error->message, 'warnings' => [], 'origins' => []], $outcome);
    }

    public function testFailRaisesAWarningNamingTheMethodUnderErrorReporting(): void
    {
        $connection = MysqliServer::connect();
        $error = new DatabaseError('42S01', 1050, "Table 'users' already exists");
        $refusal = new ZtdMysqliException('refused', 0, new DatabaseException($error->message, 1050, 0, null, $error));

        $outcome = MysqliReporting::of(MYSQLI_REPORT_ERROR, static fn (): bool => (new MysqliRefusal($connection))->fail($refusal, 'query'), $connection);
        $connection->close();

        self::assertSame(['returned' => false, 'warnings' => [[E_WARNING, "(42S01/1050): Table 'users' already exists"]], 'origins' => ['mysqli::query'], 'errno' => 1050, 'error' => "Table 'users' already exists", 'sqlstate' => '42S01'], $outcome);
    }

    public function testFailRethrowsARefusalThatAnswersNoMySqlError(): void
    {
        $connection = MysqliServer::connect();
        $refusal = new ZtdMysqliException('Table other.contacts of a database other than the current one', 0, new DatabaseException('unsupported'));

        $outcome = MysqliReporting::of(MYSQLI_REPORT_OFF, static fn (): bool => (new MysqliRefusal($connection))->fail($refusal, 'query'), $connection);
        $connection->close();

        self::assertSame(['exception' => ZtdMysqliException::class, 'code' => 0, 'message' => 'Table other.contacts of a database other than the current one', 'warnings' => [], 'origins' => []], $outcome);
    }

    public function testFailCutsAMessageLongerThanSignalTakesToItsFirst128CharactersInTheConnectionsError(): void
    {
        $connection = MysqliServer::connect();
        $message = 'Cannot add or update a child row: a foreign key constraint fails (`test`.`orders`, CONSTRAINT `orders_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`))';
        $error = new DatabaseError('23000', 1452, $message);
        $refusal = new ZtdMysqliException('refused', 0, new DatabaseException($message, 1452, 0, null, $error));

        $outcome = MysqliReporting::of(MYSQLI_REPORT_OFF, static fn (): bool => (new MysqliRefusal($connection))->fail($refusal, 'query'), $connection);
        $connection->close();

        self::assertSame(['returned' => false, 'warnings' => [], 'origins' => [], 'errno' => 1452, 'error' => mb_substr($message, 0, 128), 'sqlstate' => '23000'], $outcome);
    }
}
