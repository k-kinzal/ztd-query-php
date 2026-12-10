<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\AnalysisException;

#[CoversClass(AnalysisException::class)]
final class AnalysisExceptionTest extends TestCase
{
    public function testExceptionPreservesMessage(): void
    {
        $exception = new AnalysisException('syntax error');

        self::assertSame('syntax error', $exception->getMessage());
    }
}
