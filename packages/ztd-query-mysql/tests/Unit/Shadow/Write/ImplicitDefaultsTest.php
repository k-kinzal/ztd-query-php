<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow\Write;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Shadow\Write\ImplicitDefaults;
use ZtdQuery\Shadow\Write\ValueSource;

#[CoversClass(ImplicitDefaults::class)]
final class ImplicitDefaultsTest extends TestCase
{
    #[TestWith([true, false, true, false, false])]
    #[TestWith([true, false, false, false, false])]
    #[TestWith([true, true, true, true, true])]
    #[TestWith([true, true, false, true, true])]
    #[TestWith([false, false, true, true, false])]
    #[TestWith([false, false, false, true, true])]
    #[TestWith([false, true, true, true, true])]
    #[TestWith([false, true, false, true, true])]
    public function testFillsFollowsStrictModeIgnoreAndTheNumberOfRows(bool $strict, bool $ignore, bool $singleRow, bool $omitted, bool $given): void
    {
        $rule = new ImplicitDefaults($strict, $ignore, $singleRow);

        self::assertSame([$omitted, $given], [$rule->fills(ValueSource::Omitted), $rule->fills(ValueSource::Given)]);
    }
}
