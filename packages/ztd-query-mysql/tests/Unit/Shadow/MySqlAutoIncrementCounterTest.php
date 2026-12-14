<?php

declare(strict_types=1);

namespace Tests\Unit\Shadow;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Platform\MySql\Shadow\MySqlAutoIncrementCounter;
use ZtdQuery\Shadow\Row\GeneratedKeys;

#[CoversClass(MySqlAutoIncrementCounter::class)]
#[UsesClass(GeneratedKeys::class)]
final class MySqlAutoIncrementCounterTest extends TestCase
{
    /**
     * @param list<int> $generated
     */
    #[TestWith([0, [], null, null])]
    #[TestWith([1, [], 7, 8])]
    #[TestWith([2, [1, 2], 2, 3])]
    #[TestWith([2, [8], 8, 10])]
    #[TestWith([2, [2], 2, 4])]
    #[TestWith([2, [1], 7, 8])]
    #[TestWith([4, [1, 6, 7], 7, 8])]
    #[TestWith([0, [1, 2, 3], 3, 4])]
    #[TestWith([0, [3, 4], 4, 6])]
    #[TestWith([0, [1, 2, 3, 4, 5], 5, 8])]
    #[TestWith([0, [8, 9], 9, 11])]
    #[TestWith([0, [2, 3], 30, 31])]
    public function testAfterAnswersTheKeyTheCounterHandsOutNext(int $listed, array $generated, ?int $largest, ?int $expected): void
    {
        self::assertSame($expected, (new MySqlAutoIncrementCounter())->after(new GeneratedKeys('t', 'id', $listed, $generated, $largest)));
    }

    public function testAfterReservesNoMoreThan65535KeysAtOnce(): void
    {
        $generated = range(1, 200000);

        self::assertSame(1 + (1 + 2 + 4 + 8 + 16 + 32 + 64 + 128 + 256 + 512 + 1024 + 2048 + 4096 + 8192 + 16384 + 32768) + 3 * 65535, (new MySqlAutoIncrementCounter())->after(new GeneratedKeys('t', 'id', 0, $generated, 200000)));
    }
}
