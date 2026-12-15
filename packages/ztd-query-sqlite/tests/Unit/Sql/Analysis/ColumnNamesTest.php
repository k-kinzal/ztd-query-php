<?php

declare(strict_types=1);

namespace Tests\Unit\Sql\Analysis;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\Sqlite\Sql\Analysis\ColumnNames;
use ZtdQuery\Schema\TableDefinition;

#[CoversClass(ColumnNames::class)]
final class ColumnNamesTest extends TestCase
{
    public function testDeclaredIsTheColumnAsTheTableSpellsItOrNothing(): void
    {
        $table = new TableDefinition(['id', 'Code'], [], [], [], []);

        self::assertSame('Code', ColumnNames::declared($table, 'CODE'));
        self::assertNull(ColumnNames::declared($table, 'name'));
    }
}
