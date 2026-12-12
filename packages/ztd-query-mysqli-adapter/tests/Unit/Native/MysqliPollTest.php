<?php

declare(strict_types=1);

namespace Tests\Unit\Native;

use Container\Endpoint;
use Container\MySqlRelease;
use mysqli;
use mysqli_result;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Testcontainers\Testcontainers;
use ZtdQuery\Adapter\Mysqli\Native\MysqliPoll;

#[CoversClass(MysqliPoll::class)]
#[Large]
final class MysqliPollTest extends TestCase
{
    public function testPollAnswersTheLinkWhoseNativeConnectionIsReady(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        try {
            $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $link = new mysqli();
            $poll = new MysqliPoll(static fn (mysqli $candidate): mysqli => $candidate === $link ? $connection : $candidate);
            $connection->query('SELECT 7 AS id', MYSQLI_ASYNC);
            $read = [$link];
            $error = [$link];
            $reject = [];
            self::assertSame(1, $poll->poll($read, $error, $reject, 5, 0));
            self::assertSame([$link], $read);
            self::assertSame([], $error);
            self::assertSame([], $reject);
            $result = $connection->reap_async_query();
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['id' => '7']], $result->fetch_all(MYSQLI_ASSOC));
            $connection->close();
        } finally {
            $container->stop();
        }
    }

    public function testPollRejectsTheLinkWithoutAnAsynchronousQuery(): void
    {
        $container = Testcontainers::run(MySqlRelease::fromEnvironment());
        $endpoint = $container->getData(Endpoint::class);
        try {
            $connection = new mysqli($endpoint->host, $endpoint->username, $endpoint->password, $endpoint->database, $endpoint->port);
            $link = new mysqli();
            $poll = new MysqliPoll(static fn (mysqli $candidate): mysqli => $candidate === $link ? $connection : $candidate);
            $read = [$link];
            $error = [$link];
            $reject = [];
            self::assertSame(0, $poll->poll($read, $error, $reject, 0, 1000));
            self::assertSame([], $read);
            self::assertSame([], $error);
            self::assertSame([$link], $reject);
            $connection->close();
        } finally {
            $container->stop();
        }
    }

    public function testResolveReplacesEachLinkWithItsNativeConnection(): void
    {
        $link = new mysqli();
        $connection = new mysqli();
        $poll = new MysqliPoll(static fn (mysqli $candidate): mysqli => $candidate === $link ? $connection : $candidate);
        self::assertNull($poll->resolve(null));
        self::assertSame(['first' => $connection, 'second' => 'other'], $poll->resolve(['first' => $link, 'second' => 'other']));
    }

    public function testRestorePutsBackTheLinkEachConnectionStandsFor(): void
    {
        $link = new mysqli();
        $connection = new mysqli();
        $unrelated = new mysqli();
        $poll = new MysqliPoll(static fn (mysqli $candidate): mysqli => $candidate === $link ? $connection : $candidate);
        $poll->resolve([$link]);
        self::assertSame([$link, $unrelated, 'other'], $poll->restore([$connection, $unrelated, 'other']));
    }
}
