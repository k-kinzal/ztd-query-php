<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Ledger\Admin;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Lowering\Ledger\Admin\ShowAndExplainProductions;

#[CoversClass(ShowAndExplainProductions::class)]
final class ShowAndExplainProductionsTest extends TestCase
{
    public function testContainsRepresentativeProduction(): void
    {
        self::assertContains('describe: describe_command opt_extended_describe explainable_command', ShowAndExplainProductions::RULES);
    }
}
