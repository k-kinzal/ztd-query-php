<?php

declare(strict_types=1);

namespace Tests\Integration;

use mysqli;
use mysqli_result;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use Tests\MySqlDatabase;

#[CoversNothing]
#[Large]
final class MySqlDatabaseTest extends TestCase
{
    public function testDatabasesOnTheSameServerHaveIndependentTablesAndLifetimes(): void
    {
        $first = new MySqlDatabase();
        try {
            $a = $first->endpoint;
            $connection = new mysqli($a->host, $a->username, $a->password, $a->database, $a->port);
            $connection->query('CREATE TABLE accounts (id INT PRIMARY KEY)');
            $connection->query('INSERT INTO accounts VALUES (1)');

            $second = new MySqlDatabase();
            try {
                $b = $second->endpoint;
                self::assertSame([$a->host, $a->port], [$b->host, $b->port]);
                self::assertNotSame($a->database, $b->database);
                $other = new mysqli($b->host, $b->username, $b->password, $b->database, $b->port);
                $other->query('CREATE TABLE accounts (id INT PRIMARY KEY)');
                $other->query('INSERT INTO accounts VALUES (2)');
                $other->close();
            } finally {
                $second->drop();
            }

            $result = $connection->query('SELECT id FROM accounts');
            self::assertInstanceOf(mysqli_result::class, $result);
            self::assertSame([['1']], $result->fetch_all());
            $schemas = $connection->query("SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = '{$b->database}'");
            self::assertInstanceOf(mysqli_result::class, $schemas);
            self::assertSame([], $schemas->fetch_all());
            $connection->close();
        } finally {
            $first->drop();
        }
    }
}
