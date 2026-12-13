<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Search;

use Deriver\Deriver\Evaluator\Search\Branch;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Branch::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(SourceRef::class)]
#[\PHPUnit\Framework\Attributes\UsesClass(Term::class)]
#[Small]
final class BranchTest extends TestCase
{
    public function testRecordsTheAlternativeBeforePublication(): void
    {
        $value = Term::constant(false);
        $branch = new Branch('caller', 'f', 'frame', new SourceRef('s', 'f.php', 0, 8), 2, 4, $value, ['caller' => 'site'], null, 9);
        self::assertSame($value, $branch->value);
        self::assertSame(['caller' => 'site'], $branch->guard);
        self::assertSame(2, $branch->index);
        self::assertSame(4, $branch->count);
        self::assertSame(9, $branch->workUnits);
    }
}
