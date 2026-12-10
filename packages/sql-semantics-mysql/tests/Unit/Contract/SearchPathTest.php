<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\SearchPath;

#[CoversClass(SearchPath::class)]
final class SearchPathTest extends TestCase
{
    public function testDefaultUsesCurrentDatabase(): void
    {
        self::assertSame(['(current)'], SearchPath::default()->schemas);
        self::assertSame(['shop'], (new SearchPath('shop'))->schemas);
    }
}
