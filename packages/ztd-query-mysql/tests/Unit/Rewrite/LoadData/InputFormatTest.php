<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite\LoadData;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Rewrite\LoadData\InputFormat;

#[CoversClass(InputFormat::class)]
final class InputFormatTest extends TestCase
{
    public function testKeepsTheFieldAndLineOptions(): void
    {
        $format = new InputFormat(',', '"', '!', '#', ';');

        self::assertSame(',', $format->fieldTerminator);
        self::assertSame('"', $format->enclosure);
        self::assertSame('!', $format->escape);
        self::assertSame('#', $format->linePrefix);
        self::assertSame(';', $format->lineTerminator);
    }
}
