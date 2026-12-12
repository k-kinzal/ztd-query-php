<?php

declare(strict_types=1);

namespace Tests\Unit\Contract;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;

#[CoversClass(LexicalSettings::class)]
final class LexicalSettingsTest extends TestCase
{
    public function testEqualsIsOrderIndependent(): void
    {
        $first = new LexicalSettings('ANSI_QUOTES,PIPES_AS_CONCAT');
        $second = new LexicalSettings('PIPES_AS_CONCAT,ANSI_QUOTES');
        $other = new LexicalSettings('ANSI_QUOTES');

        self::assertTrue($first->equals($second));
        self::assertFalse($first->equals($other));
    }

    public function testToStringProducesCanonicalOrder(): void
    {
        $settings = new LexicalSettings('IGNORE_SPACE,ANSI_QUOTES');

        self::assertSame('ANSI_QUOTES,IGNORE_SPACE', $settings->toString());
        self::assertSame('', (new LexicalSettings())->toString());
    }
}
