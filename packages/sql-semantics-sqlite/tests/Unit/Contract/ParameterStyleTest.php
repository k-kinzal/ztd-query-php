<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;

#[CoversClass(ParameterStyle::class)]
final class ParameterStyleTest extends TestCase
{
    public function testCasesExposeNativeAndNamed(): void
    {
        self::assertSame('native', ParameterStyle::Native->value);
        self::assertSame('named', ParameterStyle::Named->value);
    }
}
