<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\Shadow\ShadowRelations;

#[CoversClass(ShadowRelations::class)]
final class ShadowRelationsTest extends TestCase
{
    public function testHas(): void
    {
        $relations = new ShadowRelations(['Users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []]]);

        self::assertTrue($relations->has('USERS'));
        self::assertFalse($relations->has('orders'));
    }

    public function testName(): void
    {
        $relations = new ShadowRelations([
            'Users' => ['rows' => [], 'columns' => ['id'], 'columnTypes' => []],
            'USERS' => ['rows' => [], 'columns' => ['name'], 'columnTypes' => []],
        ]);

        self::assertSame('Users', $relations->name('users'));
        self::assertNull($relations->name('orders'));
    }

    public function testGet(): void
    {
        $relations = new ShadowRelations(['Active' => ['viewSql' => 'SELECT 1 AS id']]);

        self::assertSame(['viewSql' => 'SELECT 1 AS id'], $relations->get('active'));
        self::assertNull($relations->get('orders'));
    }

    public function testColumns(): void
    {
        $relations = new ShadowRelations([
            'users' => ['rows' => [], 'columns' => [2 => 'id', 5 => 'name'], 'columnTypes' => []],
            'active' => ['viewSql' => 'SELECT 1 AS id'],
        ]);

        self::assertSame(['id', 'name'], $relations->columns('USERS'));
        self::assertNull($relations->columns('active'));
        self::assertNull($relations->columns('orders'));
    }

    public function testRowColumns(): void
    {
        self::assertSame(['a', 'b', 'c'], ShadowRelations::rowColumns([['a' => 1], ['b' => 2, 'a' => 3], ['c' => null]]));
        self::assertSame([], ShadowRelations::rowColumns([]));
    }
}
