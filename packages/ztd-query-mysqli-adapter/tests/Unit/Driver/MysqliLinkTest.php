<?php

declare(strict_types=1);

namespace Tests\Unit\Driver;

use mysqli;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Adapter\Mysqli\Driver\MysqliLink;
use ZtdQuery\Connection\Exception\DatabaseException;

#[CoversClass(MysqliLink::class)]
#[Small]
final class MysqliLinkTest extends TestCase
{
    public function testConnectionKeepsAConnectionThatDoesNotOwnTheSessionAlive(): void
    {
        $connection = new mysqli();
        $link = new MysqliLink($connection);
        $id = spl_object_id($connection);
        unset($connection);

        self::assertSame($id, spl_object_id($link->connection()));
    }

    public function testConnectionAnswersTheConnectionThatOwnsTheSessionWhileItExists(): void
    {
        $connection = new mysqli();
        $link = new MysqliLink($connection, true);

        self::assertSame($connection, $link->connection());
    }

    public function testAConnectionThatOwnsTheSessionIsReleasedWhenDropped(): void
    {
        $connection = new mysqli();
        $link = new MysqliLink($connection, true);
        unset($connection);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage('mysqli object is already closed');
        $link->connection();
    }
}
