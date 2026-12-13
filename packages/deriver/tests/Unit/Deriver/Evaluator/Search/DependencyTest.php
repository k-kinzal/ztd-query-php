<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Search;

use Deriver\Deriver\Evaluator\Search\Dependency;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Dependency::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(SourceRef::class)]
#[Small]
final class DependencyTest extends TestCase
{
    public function testCanIdentifyTheScopeAndRemainingWorkWithoutEvaluatingInputs(): void
    {
        $source = new SourceRef('s', 'f.php', 0, 9);
        $point = new Dependency('owner', 'frame', $source, 'invoke', 'target', 4, 8);
        self::assertSame('owner', $point->owner);
        self::assertSame('frame', $point->context);
        self::assertSame('invoke', $point->operation);
        self::assertSame('target', $point->name);
        self::assertSame(4, $point->remainingDepth);
        self::assertSame(8, $point->workUnits);
    }
}
