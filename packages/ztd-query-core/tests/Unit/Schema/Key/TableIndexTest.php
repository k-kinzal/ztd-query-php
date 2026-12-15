<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Key;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Schema\Key\TableIndex;

#[CoversClass(TableIndex::class)]
final class TableIndexTest extends TestCase
{
    public function testOpaqueKnowsTheNameButNoColumns(): void
    {
        $index = TableIndex::opaque('t_lower', true);

        self::assertSame('t_lower', $index->name);
        self::assertSame([], $index->columns);
        self::assertTrue($index->unique);
        self::assertFalse($index->modeled);
    }

    public function testIsKeyOnlyForAModeledUniqueIndexOverColumns(): void
    {
        self::assertTrue((new TableIndex('i', ['u'], true))->isKey());
        self::assertFalse((new TableIndex('i', ['u'], false))->isKey());
        self::assertFalse(TableIndex::opaque('i', true)->isKey());
        self::assertFalse((new TableIndex('i', [], true))->isKey());
    }

    public function testIsOpaqueKeyOnlyForAUniqueIndexZtdCannotModel(): void
    {
        self::assertTrue(TableIndex::opaque('i', true)->isOpaqueKey());
        self::assertFalse(TableIndex::opaque('i', false)->isOpaqueKey());
        self::assertFalse((new TableIndex('i', ['u'], true))->isOpaqueKey());
    }

    public function testIsNamedComparesLettersInAnyCase(): void
    {
        $index = new TableIndex('Users_Email', ['email'], true);

        self::assertTrue($index->isNamed('users_email'));
        self::assertFalse($index->isNamed('users_name'));
    }

    public function testWithRenamedColumnRenamesEveryMentionInAnyCase(): void
    {
        $index = (new TableIndex('i', ['u', 'v', 'U'], true))->withRenamedColumn('U', 'w');

        self::assertSame(['w', 'v', 'w'], $index->columns);
        self::assertSame('i', $index->name);
        self::assertTrue($index->unique);
    }

    public function testCoversAnswersWhetherTheIndexNamesAColumn(): void
    {
        $index = new TableIndex('i', ['Email'], false);

        self::assertTrue($index->covers('email'));
        self::assertFalse($index->covers('name'));
    }
}
