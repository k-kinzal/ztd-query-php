<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\StorageAndServerDdlProductions;

#[CoversClass(StorageAndServerDdlProductions::class)]
final class StorageAndServerDdlProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('add_log_file: ADD lg_redofile', StorageAndServerDdlProductions::RULES);
    }
}
