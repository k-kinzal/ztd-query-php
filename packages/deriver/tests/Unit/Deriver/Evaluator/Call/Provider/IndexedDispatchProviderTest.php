<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Call\Provider;

use Deriver\Deriver\Evaluator\Call\Provider\IndexedDispatchProvider;
use Deriver\Deriver\Evaluator\Call\Provider\MethodBinding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(IndexedDispatchProvider::class)]
#[Small]
final class IndexedDispatchProviderTest extends TestCase
{
    public function testMethodsForIncludesEveryWrittenSpellingOfABinding(): void
    {
        $lookup = static fn (IndexedDispatchProvider $model): array => $model->methodsFor('B::send');
        self::assertSame(['forward'], $lookup(new MethodBinding('rule', '1', 'forward', ['A::send', 'B::send'])));
    }
}
