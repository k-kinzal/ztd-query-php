<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\ReferentialAction;
use SqlSemantics\Span;

#[CoversClass(ForeignKeyConstraint::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
#[Small]
final class ForeignKeyConstraintTest extends TestCase
{
    public function testExposesConstraintDetails(): void
    {
        $fk = new ForeignKeyConstraint(
            'fk_orders_user',
            ['user_id'],
            new QualifiedName('public', 'users'),
            ['id'],
            ReferentialAction::Cascade,
            ReferentialAction::Restrict,
            new Span(10, 60),
        );

        self::assertSame('fk_orders_user', $fk->name);
        self::assertSame(['user_id'], $fk->columns);
        self::assertSame('users', $fk->referencedTable->name);
        self::assertSame(['id'], $fk->referencedColumns);
        self::assertSame(ReferentialAction::Cascade, $fk->onDelete);
        self::assertSame(ReferentialAction::Restrict, $fk->onUpdate);
        self::assertSame(10, $fk->span?->start);
    }
}
