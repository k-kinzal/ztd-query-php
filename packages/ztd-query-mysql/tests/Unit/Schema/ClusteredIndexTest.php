<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Schema\ClusteredIndex;
use ZtdQuery\Platform\MySql\Schema\MySqlSchemaParser;
use ZtdQuery\Platform\MySql\Sql\MySqlIdentifierQuoter;

#[CoversClass(ClusteredIndex::class)]
#[UsesClass(MySqlIdentifierQuoter::class)]
final class ClusteredIndexTest extends TestCase
{
    public function testColumnsAreThePrimaryKeyInKeyOrder(): void
    {
        self::assertSame(['b', 'a'], ClusteredIndex::columns(['b', 'a'], ['uk' => ['k']], ['a', 'b', 'k']));
    }

    public function testColumnsAreTheFirstUniqueKeyWhoseColumnsAreAllNotNullWithoutAPrimaryKey(): void
    {
        self::assertSame(['J', 'K'], ClusteredIndex::columns([], ['zz' => ['n'], 'aa' => ['J', 'K'], 'k' => ['k']], ['j', 'k']));
    }

    public function testColumnsAreEmptyWhenNoKeyCanClusterTheRows(): void
    {
        self::assertSame([], ClusteredIndex::columns([], ['uk' => ['k'], 'empty' => []], ['j']));
    }

    public function testOf(): void
    {
        $definition = (new MySqlSchemaParser())->parse('CREATE TABLE t (j INT, k INT NOT NULL, UNIQUE KEY uj (j), UNIQUE KEY uk (k))');
        self::assertNotNull($definition);

        self::assertSame(['k'], ClusteredIndex::of($definition));
    }

    public function testOrderByQualifiesEachColumn(): void
    {
        self::assertSame(' ORDER BY `x`.`b`, `x`.`a``b`', ClusteredIndex::orderBy(['b', 'a`b'], '`x`'));
        self::assertSame('', ClusteredIndex::orderBy([], '`x`'));
    }
}
