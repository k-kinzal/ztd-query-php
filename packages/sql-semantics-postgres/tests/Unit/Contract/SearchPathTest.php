<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\PostgreSql\Contract\SearchPath;

#[CoversClass(SearchPath::class)]
final class SearchPathTest extends TestCase
{
    public function testStoresConfiguredSchemas(): void
    {
        $path = new SearchPath('app', 'public');

        self::assertSame(['app', 'public'], $path->schemas);
    }

    public function testDefaultUsesPublicSchema(): void
    {
        self::assertSame(['public'], SearchPath::default()->schemas);
    }
}
