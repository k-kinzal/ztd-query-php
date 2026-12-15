<?php

declare(strict_types=1);

namespace Tests\Unit\Schema\Create;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Schema\Create\DeclaredIndex;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\ColumnNames;
use ZtdQuery\Schema\Key\TableIndex;
use ZtdQuery\Schema\TableDefinition;

#[CoversClass(DeclaredIndex::class)]
#[UsesClass(ColumnNames::class)]
#[UsesClass(TableIndex::class)]
final class DeclaredIndexTest extends TestCase
{
    public function testOfModelsAnIndexOverPlainColumnsAsTheTableSpellsThem(): void
    {
        $table = new TableDefinition(['id', 'Code', 'v'], [], ['id'], [], []);

        self::assertEquals(new TableIndex('i', ['Code', 'v'], true), (new DeclaredIndex())->of('i', 'CREATE UNIQUE INDEX i ON t ("CODE" DESC, v)', $table));
        self::assertEquals(new TableIndex('j', ['v'], false), (new DeclaredIndex())->of('j', 'CREATE INDEX j ON t (v)', $table));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function providerOpaque(): iterable
    {
        yield 'expression' => ['CREATE UNIQUE INDEX i ON t (lower(v))', true];
        yield 'collation' => ['CREATE INDEX i ON t (v COLLATE NOCASE)', false];
        yield 'partial' => ['CREATE UNIQUE INDEX i ON t (v) WHERE v IS NOT NULL', true];
        yield 'not a statement ZTD can analyze, taken as unique' => ['CREATE INDEX', true];
    }

    #[DataProvider('providerOpaque')]
    public function testOfKeepsOnlyTheNameOfAnIndexZtdCannotModel(string $sql, bool $unique): void
    {
        $index = (new DeclaredIndex())->of('i', $sql, new TableDefinition(['id', 'v'], [], ['id'], [], []));

        self::assertEquals(TableIndex::opaque('i', $unique), $index);
    }
}
