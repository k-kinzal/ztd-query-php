<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\DeclaredTypeParser;
use SqlSemantics\Nullability;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\ColumnDefaultChange;
use SqlSemantics\Span;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(ColumnDefaultChange::class)]
#[UsesClass(DeclaredTypeParser::class)]
#[UsesClass(ColumnDeclaration::class)]
#[UsesClass(Span::class)]
#[UsesClass(TypeCategory::class)]
#[UsesClass(TypeHint::class)]
#[Small]
final class ColumnDefaultChangeTest extends TestCase
{
    public function testExposesTheColumnAndTheNewDefault(): void
    {
        $change = new ColumnDefaultChange('value', 'id + 1', new Span(10, 16));

        self::assertSame('value', $change->column);
        self::assertSame('id + 1', $change->expression);
        self::assertSame(10, $change->expressionSpan?->start);
    }

    public function testApplyToSetsTheDefaultOfTheColumn(): void
    {
        $column = new ColumnDeclaration('value', TypeHint::fromDeclaredType('INT'), Nullability::NonNull, false, false, true);

        $changed = (new ColumnDefaultChange('value', '3', new Span(40, 41)))->applyTo($column);

        self::assertTrue($changed->hasDefault);
        self::assertSame('3', $changed->defaultExpression);
        self::assertSame(40, $changed->defaultSpan?->start);
        self::assertSame(Nullability::NonNull, $changed->nullability);
        self::assertTrue($changed->primaryKey);
    }

    public function testApplyToDropsTheDefaultOfTheColumn(): void
    {
        $column = new ColumnDeclaration('value', TypeHint::fromDeclaredType('INT'), Nullability::Nullable, true, false, false, null, '3', new Span(0, 1));

        $changed = (new ColumnDefaultChange('value', null, null))->applyTo($column);

        self::assertFalse($changed->hasDefault);
        self::assertNull($changed->defaultExpression);
        self::assertNull($changed->defaultSpan);
    }
}
