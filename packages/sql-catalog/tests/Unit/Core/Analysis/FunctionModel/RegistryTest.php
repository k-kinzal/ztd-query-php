<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis\FunctionModel;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\FunctionModel\BuiltinCallModel;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(Registry::class)]
#[UsesClass(BuiltinCallModel::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(TypeShape::class)]
final class RegistryTest extends TestCase
{
    public function testWithBuiltinsRetainsStandardModels(): void
    {
        $models = Registry::withBuiltins();

        self::assertSame('USERS', $models->evaluate('strtoupper', [Domain::literal('users')])?->soleLiteral()?->value);
        self::assertNull($models->evaluate('array_fill', []));
    }

    public function testRegisterOverridesAndCanDeferToEarlierModels(): void
    {
        $models = Registry::withBuiltins();
        $models->register('STRTOUPPER', static fn (array $arguments): ?Domain => ($arguments[0] ?? Domain::unknown())->soleLiteral()?->value === 'special' ? Domain::literal('override') : null);

        self::assertSame('override', $models->evaluate('strtoupper', [Domain::literal('special')])?->soleLiteral()?->value);
        self::assertSame('OTHER', $models->evaluate('strtoupper', [Domain::literal('other')])?->soleLiteral()?->value);
    }

    public function testRegisterOverridesTheBuiltinArrayFill(): void
    {
        $models = Registry::withBuiltins();
        $models->register('array_fill', static fn (array $arguments): Domain => Domain::literal('custom'));

        self::assertSame('custom', $models->evaluate('array_fill', [Domain::literal(0), Domain::literal(3), Domain::literal('?')])?->soleLiteral()?->value);
    }

    public function testSupportsKeepsNamespacedFunctionsSeparate(): void
    {
        $models = new Registry();
        $models->register('\\App\\table', static fn (array $arguments): Domain => Domain::literal('users'));

        self::assertTrue($models->supports('app\\TABLE'));
        self::assertFalse($models->supports('table'));
        self::assertFalse($models->supports('Other\\table'));
    }

    public function testEvaluateReturnsNullWhenEveryModelDeclines(): void
    {
        $models = new Registry();
        $models->register('table', static fn (array $arguments): ?Domain => null);

        self::assertNull($models->evaluate('table', []));
        self::assertNull($models->evaluate('unknown', []));
    }

    public function testEvaluatePassesTheArgumentsInSourceOrder(): void
    {
        $models = new Registry();
        $models->register('pick', static fn (array $arguments): ?Domain => $arguments[1] ?? null);

        self::assertSame('second', $models->evaluate('pick', [Domain::literal('first'), Domain::literal('second')])?->soleLiteral()?->value);
    }

    public function testNamesListsEveryModelledFunctionOnceNormalized(): void
    {
        $models = new Registry();
        $models->register('\\App\\Table', static fn (array $arguments): Domain => Domain::literal('users'));
        $models->register('app\\table', static fn (array $arguments): ?Domain => null);
        $models->register('Prefix', static fn (array $arguments): Domain => Domain::literal('wp_'));

        self::assertSame(['app\\table', 'prefix'], $models->names());
        self::assertSame([], (new Registry())->names());
    }

    public function testNamesOfTheBuiltinsIncludeTheTextShapingFunctions(): void
    {
        $names = Registry::withBuiltins()->names();

        self::assertContains('sprintf', $names);
        self::assertContains('implode', $names);
        self::assertContains('array_fill', $names);
    }

    public function testNormalizeKeepsTheNamespace(): void
    {
        self::assertSame('app\\implode', (new Registry())->normalize('\\App\\IMPlODE'));
    }
}
