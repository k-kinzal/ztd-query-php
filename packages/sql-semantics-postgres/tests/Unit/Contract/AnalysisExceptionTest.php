<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SqlSemantics\Platform\PostgreSql\Contract\AnalysisException;

#[CoversClass(AnalysisException::class)]
final class AnalysisExceptionTest extends TestCase
{
    public function testPreservesMessageAndPrevious(): void
    {
        $prev = new RuntimeException('inner');
        $err = new AnalysisException('outer', 0, $prev);

        self::assertSame('outer', $err->getMessage());
        self::assertSame($prev, $err->getPrevious());
    }
}
