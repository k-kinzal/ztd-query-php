<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\SearchPath;

#[CoversClass(SearchPath::class)]
final class SearchPathTest extends TestCase
{
    public function testDefaultIncludesTempAndMain(): void
    {
        $sp = SearchPath::default();
        self::assertSame(['temp', 'main'], $sp->schemas);
    }
}
