<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Search;

use Deriver\Deriver\Evaluator\Search\Boundary;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Boundary::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(SourceRef::class)]
#[Small]
final class BoundaryTest extends TestCase
{
    public function testRetainsLocalityAndSkippedSiblingCount(): void
    {
        $source = new SourceRef('s', 'owner.php', 4, 8);
        $boundary = new Boundary(Decision::Cut, 'return', 'target', $source, 2);
        self::assertSame(Decision::Cut, $boundary->decision);
        self::assertSame('return', $boundary->group);
        self::assertSame('target', $boundary->owner);
        self::assertSame($source, $boundary->source);
        self::assertSame(2, $boundary->remaining);
    }
}
