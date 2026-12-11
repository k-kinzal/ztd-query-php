<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Ddl\SchemaAndIndexDdlProductions;

#[CoversClass(SchemaAndIndexDdlProductions::class)]
final class SchemaAndIndexDdlProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('alter: ALTER DATABASE ident UPGRADE_SYM DATA_SYM DIRECTORY_SYM NAME_SYM', SchemaAndIndexDdlProductions::RULES);
    }
}
