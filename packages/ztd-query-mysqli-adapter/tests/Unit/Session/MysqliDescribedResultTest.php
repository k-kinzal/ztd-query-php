<?php

declare(strict_types=1);

namespace Tests\Unit\Session;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Large;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\Fake\MysqliServer;
use ZtdQuery\Adapter\Mysqli\Session\MysqliDescribedResult;

#[CoversClass(MysqliDescribedResult::class)]
#[Large]
final class MysqliDescribedResultTest extends TestCase
{
    public function testFetch_fieldsReportsTheGivenMetadataInPlaceOfTheServers(): void
    {
        $connection = MysqliServer::connect();
        try {
            self::assertTrue($connection->real_query('SELECT 1 AS a, 2 AS b'));
            $result = new MysqliDescribedResult($connection, MYSQLI_STORE_RESULT, [['orgtable' => 't', 'flags' => 3], null]);

            $fields = $result->fetch_fields();

            self::assertSame(['a', 't', 3], [$fields[0]->name, $fields[0]->orgtable, $fields[0]->flags]);
            self::assertSame(['b', ''], [$fields[1]->name, $fields[1]->orgtable]);
            self::assertSame([['a' => '1', 'b' => '2']], $result->fetch_all(MYSQLI_ASSOC));
        } finally {
            $connection->close();
        }
    }

    public function testFetch_field_directReportsTheGivenMetadataOfTheColumn(): void
    {
        $connection = MysqliServer::connect();
        try {
            self::assertTrue($connection->real_query('SELECT 1 AS a, 2 AS b'));
            $result = new MysqliDescribedResult($connection, MYSQLI_USE_RESULT, [null, ['db' => 'shop']]);

            $field = $result->fetch_field_direct(1);

            self::assertInstanceOf(stdClass::class, $field);
            self::assertSame(['b', 'shop'], [$field->name, $field->db]);
            self::assertFalse($result->fetch_field_direct(2));
            $result->free();
        } finally {
            $connection->close();
        }
    }

    public function testFetch_fieldReportsTheGivenMetadataOfEachColumnInTurn(): void
    {
        $connection = MysqliServer::connect();
        try {
            self::assertTrue($connection->real_query('SELECT 1 AS a, 2 AS b'));
            $result = new MysqliDescribedResult($connection, MYSQLI_STORE_RESULT, [['length' => 11], ['length' => 22]]);

            $first = $result->fetch_field();
            $second = $result->fetch_field();

            self::assertInstanceOf(stdClass::class, $first);
            self::assertInstanceOf(stdClass::class, $second);
            self::assertSame([11, 22], [$first->length, $second->length]);
            self::assertFalse($result->fetch_field());
        } finally {
            $connection->close();
        }
    }

    public function testDescribedReplacesThePropertiesItIsGivenAndKeepsTheOthersInTheirOrder(): void
    {
        $connection = MysqliServer::connect();
        try {
            self::assertTrue($connection->real_query('SELECT 1 AS a'));
            $result = new MysqliDescribedResult($connection, MYSQLI_STORE_RESULT, [['type' => 3]]);
            $field = new stdClass();
            $field->name = 'a';
            $field->type = 8;

            $described = $result->described($field, 0);

            self::assertSame(['name' => 'a', 'type' => 3], get_object_vars($described));
        } finally {
            $connection->close();
        }
    }
}
