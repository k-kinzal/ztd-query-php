<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Mode;

#[CoversClass(Mode::class)]
final class ModeTest extends TestCase
{
    public function testFromStringParsesLexicalModesAndIgnoresOthers(): void
    {
        $mode = Mode::fromString('STRICT_TRANS_TABLES,ansi_quotes,PIPES_AS_CONCAT,NO_BACKSLASH_ESCAPES');

        self::assertTrue($mode->ansiQuotes);
        self::assertTrue($mode->pipesAsConcat);
        self::assertFalse($mode->highNotPrecedence);
        self::assertTrue($mode->noBackslashEscapes);
        self::assertFalse($mode->ignoreSpace);
    }

    public function testToStringFormatsCanonicalOrder(): void
    {
        $mode = new Mode(ansiQuotes: true, ignoreSpace: true);

        self::assertSame('ANSI_QUOTES,IGNORE_SPACE', $mode->toString());
        self::assertSame('', (new Mode())->toString());
    }
}
