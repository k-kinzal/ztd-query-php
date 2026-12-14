<?php

declare(strict_types=1);

namespace Tests\Unit\Schema;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\IndexDeclaration;
use SqlSemantics\Span;

#[CoversClass(IndexDeclaration::class)]
#[UsesClass(QualifiedName::class)]
#[UsesClass(Span::class)]
#[Small]
final class IndexDeclarationTest extends TestCase
{
    public function testExposesIndexDetails(): void
    {
        $idx = new IndexDeclaration(
            new QualifiedName(null, 'idx_active_email'),
            new QualifiedName(null, 'users'),
            ['email'],
            true,
            'deleted_at IS NULL',
            new Span(45, 63),
            new Span(0, 63),
        );

        self::assertSame('idx_active_email', $idx->name->name);
        self::assertSame('users', $idx->table->name);
        self::assertSame(['email'], $idx->columns);
        self::assertTrue($idx->unique);
        self::assertSame('deleted_at IS NULL', $idx->whereExpression);
        self::assertSame(45, $idx->whereSpan?->start);
        self::assertSame(0, $idx->span?->start);
    }
}
