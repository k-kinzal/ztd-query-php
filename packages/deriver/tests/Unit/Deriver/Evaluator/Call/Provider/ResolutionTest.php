<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Call\Provider;

use Deriver\Deriver\Evaluator\Call\Provider\Resolution;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Resolution::class)]
#[Small]
final class ResolutionTest extends TestCase
{
    public function testRecordsTheAssumptionsAtOneOccurrence(): void
    {
        $site = new SourceRef('s', 'a', 0, 1);
        $resolution = new Resolution('rule', '1', 'send', 'frame', $site, ['Mail::send'], true, ['local']);
        self::assertSame($site, $resolution->source);
        self::assertSame(['local'], $resolution->assumptions);
        self::assertTrue($resolution->exhaustive);
        self::assertSame(['Mail::send'], $resolution->targets);
    }
}
