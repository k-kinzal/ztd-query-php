<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Dml;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Dml\DmlAndLoadProductions;

#[CoversClass(DmlAndLoadProductions::class)]
final class DmlAndLoadProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('delete: DELETE_SYM opt_delete_options single_multi', DmlAndLoadProductions::RULES);
    }
}
