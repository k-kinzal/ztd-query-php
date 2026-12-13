<?php

declare(strict_types=1);

namespace Tests\Unit\Deriver\Evaluator\Search;

use Deriver\Deriver\Evaluator\Search\Coverage;
use Deriver\Deriver\Evaluator\Search\Decision;
use Deriver\Deriver\Evaluator\Search\Exploration;
use Deriver\Exception\InvalidInputException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

#[CoversClass(Exploration::class)]
#[Small]
final class ExplorationTest extends TestCase
{
    public function testWitnessesYieldToOriginAndAlternativePolicies(): void
    {
        self::assertTrue((new Exploration())->witnesses());
        self::assertFalse((new Exploration(Coverage::Origins))->witnesses());
        self::assertFalse((new Exploration(id: 'x', version: '1', after: static fn (): Decision => Decision::Continue))->witnesses());
    }

    public function testKeyTracksVersionRegistrationAndExternalFacts(): void
    {
        $policy = static fn (): Decision => Decision::Continue;
        $one = new Exploration(id: 'x', version: '1', before: $policy);
        self::assertSame($one->key(), (new Exploration(id: 'x', version: '1', before: static fn (): Decision => Decision::Continue))->key());
        self::assertNotSame($one->key(), (new Exploration(id: 'x', version: '1', after: $policy))->key());
        self::assertNotSame($one->key(), (new Exploration(id: 'x', version: '2', before: $policy))->key());
        self::assertNotSame($one->key(), (new Exploration(id: 'x', version: '1', before: $policy, configuration: 'new'))->key());
        self::assertNotSame($one->key(), (new Exploration(Coverage::Origins, 'x', '1', $policy))->key());
    }

    public function testMissingPolicyIdentityIsRejected(): void
    {
        $this->expectException(InvalidInputException::class);
        new Exploration(version: '1', before: static fn (): Decision => Decision::Cut);
    }
}
