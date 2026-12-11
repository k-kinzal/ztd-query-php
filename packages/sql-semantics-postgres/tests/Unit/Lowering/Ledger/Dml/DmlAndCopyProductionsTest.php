<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Dml;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Contract\ProductionRole;
use SqlSemantics\Platform\PostgreSql\Lowering\Ledger\Dml\DmlAndCopyProductions;

#[CoversClass(DmlAndCopyProductions::class)]
final class DmlAndCopyProductionsTest extends TestCase
{
    public function testRepresentativeProductionRole(): void
    {
        self::assertSame(ProductionRole::ObjectRef, DmlAndCopyProductions::ROLES['CopyStmt: COPY opt_binary qualified_name opt_column_list copy_from opt_program copy_file_name copy_delimiter opt_with copy_options where_clause']);
    }
}
