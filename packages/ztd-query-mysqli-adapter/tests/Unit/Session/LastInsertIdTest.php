<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Fake\MysqliRows;
use Tests\Fake\MysqliServer;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliConnection;
use ZtdQuery\Adapter\Mysqli\Session\ConnectionExecution;
use ZtdQuery\Adapter\Mysqli\Session\LastInsertId;
use ZtdQuery\Adapter\Mysqli\Session\MysqliResultProcessor;
use ZtdQuery\Rewrite\QueryKind;
use ZtdQuery\Rewrite\RewritePlan;

#[CoversClass(LastInsertId::class)]
#[Large]
#[UsesClass(ConnectionExecution::class)]
#[UsesClass(MysqliConnection::class)]
#[UsesClass(MysqliResultProcessor::class)]
final class LastInsertIdTest extends TestCase
{
    public function testOfAnswersZeroUntilASimulatedInsertGeneratesAKey(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);
            $none = LastInsertId::of($native);
            $execution->query('CREATE TABLE numbered (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(5))', MYSQLI_STORE_RESULT);
            $execution->query("INSERT INTO numbered (name) VALUES ('a')", MYSQLI_STORE_RESULT);

            self::assertSame([0, 1], [$none, LastInsertId::of($native)]);
        } finally {
            $native->close();
        }
    }

    public function testApplySetsTheConnectionsLastInsertIdToTheSessionsKey(): void
    {
        $native = MysqliServer::connect();
        try {
            $execution = new ConnectionExecution($native);
            $execution->query('CREATE TABLE numbered (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(5))', MYSQLI_STORE_RESULT);
            $execution->query("INSERT INTO numbered (name) VALUES ('a')", MYSQLI_STORE_RESULT);
            $before = MysqliRows::of($native, 'SELECT LAST_INSERT_ID() AS id');

            LastInsertId::apply($native);

            self::assertSame([['id' => '0']], $before);
            self::assertSame([['id' => '1']], MysqliRows::of($native, 'SELECT LAST_INSERT_ID() AS id'));
        } finally {
            $native->close();
        }
    }

    public function testRememberKeepsTheKeyOfAnInsertThatInsertedARowWithItOnly(): void
    {
        $native = MysqliServer::connect();
        try {
            LastInsertId::remember($native, new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, generatedKey: 4), '0');
            $none = LastInsertId::of($native);
            LastInsertId::remember($native, new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, generatedKey: 4), '4');
            LastInsertId::remember($native, new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED, generatedKey: 5), '1');
            LastInsertId::remember($native, new RewritePlan('SELECT 1', QueryKind::WRITE_SIMULATED), '0');

            self::assertSame([0, 4], [$none, LastInsertId::of($native)]);
        } finally {
            $native->close();
        }
    }
}
