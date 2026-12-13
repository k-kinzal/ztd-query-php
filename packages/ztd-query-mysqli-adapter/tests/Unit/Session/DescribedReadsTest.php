<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use mysqli_result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\MysqliServer;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultColumnExtractor;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliResultStatement;
use ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution;
use ZtdQuery\Adapter\Mysqli\Session\DescribedReads;
use ZtdQuery\Adapter\Mysqli\Session\MysqliDescribedResult;
use ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor;
use ZtdQuery\Adapter\Mysqli\Session\ResultColumns;

#[CoversClass(DescribedReads::class)]
#[Large]
#[UsesClass(ConnectionExecution::class)]
#[UsesClass(MysqliConnection::class)]
#[UsesClass(MysqliResultStatement::class)]
#[UsesClass(\ZtdQuery\Adapter\Mysqli\Driver\MysqliBinaryProtocolCoercion::class)]
#[UsesClass(MysqliResultColumnExtractor::class)]
#[UsesClass(MysqliResultProcessor::class)]
#[UsesClass(MysqliDescribedResult::class)]
#[UsesClass(ResultColumns::class)]
final class DescribedReadsTest extends TestCase
{
    public function testReadReportsTheMetadataOfTheColumnsItReadsFromSessionTables(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);
            self::assertTrue($execution->query('CREATE TABLE described (id INT PRIMARY KEY, name VARCHAR(5) NOT NULL)', MYSQLI_STORE_RESULT));

            $described = $execution->reads()->read($execution->executor()->rewrite('SELECT id, 1 AS one FROM described'), MYSQLI_STORE_RESULT);
            $plain = $execution->reads()->read($execution->executor()->rewrite('SELECT 1 AS one'), MYSQLI_STORE_RESULT);

            self::assertInstanceOf(MysqliDescribedResult::class, $described);
            self::assertSame(['described', 3, ''], [$described->fetch_fields()[0]->orgtable, $described->fetch_fields()[0]->type, $described->fetch_fields()[1]->orgtable]);
            self::assertInstanceOf(mysqli_result::class, $plain);
            self::assertNotInstanceOf(MysqliDescribedResult::class, $plain);
        } finally {
            $native->close();
        }
    }

    public function testSendLeavesTheResultForResultToTakeWithTheColumnsGiven(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);
            $plan = $execution->executor()->rewrite('SELECT 1 AS one, 2 AS two');

            self::assertTrue($execution->reads()->send($plan, [['orgtable' => 't'], null]));
            $result = $execution->reads()->result(MYSQLI_STORE_RESULT);

            self::assertInstanceOf(MysqliDescribedResult::class, $result);
            self::assertSame('t', $result->fetch_fields()[0]->orgtable);
            self::assertTrue($execution->reads()->send($plan, [['orgtable' => 't']]));
            self::assertSame([], $execution->reads()->takeResultColumns());
            self::assertInstanceOf(mysqli_result::class, mysqli_store_result($native));
        } finally {
            $native->close();
        }
    }

    public function testDescribedColumnsDescribesOnlyColumnsReadFromSessionTables(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);
            $native->set_charset('utf8mb4');
            self::assertTrue($execution->query('CREATE TABLE named (name VARCHAR(5) NOT NULL)', MYSQLI_STORE_RESULT));

            $columns = $execution->reads()->describedColumns($execution->executor()->rewrite('SELECT name, 1 FROM named'));

            self::assertNotNull($columns);
            self::assertSame([253, 20, 'named'], [$columns[0]['type'] ?? null, $columns[0]['length'] ?? null, $columns[0]['orgtable'] ?? null]);
            self::assertNull($columns[1]);
            self::assertNull($execution->reads()->describedColumns($execution->executor()->rewrite('SELECT 1')));
        } finally {
            $native->close();
        }
    }

    public function testTakeResultColumnsAnswersNullWithoutAResultAndForgetsWhatItAnswered(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);
            self::assertNull($execution->reads()->takeResultColumns());
            self::assertTrue($execution->reads()->send($execution->executor()->rewrite('SELECT 1 AS one'), [null]));

            self::assertSame([null], $execution->reads()->takeResultColumns());
            self::assertNull($execution->reads()->takeResultColumns());
            self::assertInstanceOf(mysqli_result::class, mysqli_store_result($native));
        } finally {
            $native->close();
        }
    }

    public function testResultTakesTheNativeResultWhenZtdDescribesNoColumn(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);
            self::assertTrue($execution->realQuery('SELECT 1 AS one'));

            $result = $execution->reads()->result(MYSQLI_USE_RESULT);

            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertNotInstanceOf(MysqliDescribedResult::class, $result);
            $result->free();
        } finally {
            $native->close();
        }
    }
}
