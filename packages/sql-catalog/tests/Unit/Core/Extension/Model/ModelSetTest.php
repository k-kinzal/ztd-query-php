<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Extension\Model;

use Deriver\Deriver\EvaluationOperation;
use Deriver\Deriver\Evaluator\Call\State\StateSlot;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\MicroEvaluator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Extension\Model\ModelSet;
use SqlCatalog\Core\Extension\Model\RecordCompilerInterface;

#[CoversClass(ModelSet::class)]
final class ModelSetTest extends TestCase
{
    public function testMergeKeepsEveryModelAndReplacesCompilersByKey(): void
    {
        $evaluator = new MicroEvaluator('a', '1', EvaluationOperation::Function, 'a', static fn (): Term => Term::constant(1));
        $first = self::createStub(RecordCompilerInterface::class);
        $second = self::createStub(RecordCompilerInterface::class);
        $merged = (new ModelSet([$evaluator], slots: [new StateSlot('a')], compilers: ['first' => $first, 'shared' => $first], ancestors: ['App\User' => ['Base']]))
            ->merge(new ModelSet([$evaluator], slots: [new StateSlot('b')], compilers: ['shared' => $second], ancestors: ['App\User' => ['Model', 'Base']]));
        self::assertSame([$evaluator, $evaluator], $merged->evaluators);
        self::assertSame(['a', 'b'], array_map(static fn (StateSlot $slot): string => $slot->id, $merged->slots));
        self::assertSame(['first' => $first, 'shared' => $second], $merged->compilers);
        self::assertSame(['App\User' => ['Base', 'Model']], $merged->ancestors);
    }

    public function testAncestorsOfJoinsTheClassesBothSetsKnow(): void
    {
        self::assertSame(['A' => ['X', 'Y'], 'B' => ['Z']], ModelSet::ancestorsOf(['A' => ['X']], ['A' => ['Y', 'X'], 'B' => ['Z']]));
    }
}
