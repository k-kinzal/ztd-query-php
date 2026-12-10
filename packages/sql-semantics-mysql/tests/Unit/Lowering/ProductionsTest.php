<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Lowering\Productions;

#[CoversClass(Productions::class)]
final class ProductionsTest extends TestCase
{
    public function testLoadReadsShippedProductionsResource(): void
    {
        $path = dirname(__DIR__, 3) . '/resources/productions/' . GrammarRelease::MySql8044->value . '.php';
        $productions = Productions::load($path);

        self::assertGreaterThan(2000, count($productions->signatures));
    }
}
