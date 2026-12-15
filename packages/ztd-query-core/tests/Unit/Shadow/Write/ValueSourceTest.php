<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Shadow\Write\ValueSource;

#[CoversClass(ValueSource::class)]
final class ValueSourceTest extends TestCase
{
    public function testCasesAreGivenAndOmitted(): void
    {
        self::assertSame([ValueSource::Given, ValueSource::Omitted], ValueSource::cases());
    }
}
