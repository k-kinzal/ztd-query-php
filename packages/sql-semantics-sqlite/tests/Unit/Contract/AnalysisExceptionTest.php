<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisException;

#[CoversClass(AnalysisException::class)]
final class AnalysisExceptionTest extends TestCase
{
    public function testExceptionMessagePreserved(): void
    {
        $e = new AnalysisException('syntax error');
        self::assertSame('syntax error', $e->getMessage());
    }
}
