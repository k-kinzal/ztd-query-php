<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\PostgreSql\PostgreSqlParser;
use SqlSemantics\Platform\PostgreSql\Lowering\ConstraintTiming;
use SqlSemantics\Platform\PostgreSql\Lowering\NameCodec;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\ForeignKeyConstraint;
use SqlSemantics\Schema\ReferentialAction;

#[CoversClass(ConstraintTiming::class)]
#[UsesClass(NameCodec::class)]
final class ConstraintTimingTest extends TestCase
{
    public function testDeferredKeepsTheKeyWhenNoAttributeIsGiven(): void
    {
        $key = new ForeignKeyConstraint('fk', ['o'], new QualifiedName(null, 'p'), ['id'], ReferentialAction::Cascade, ReferentialAction::NoAction, null, true, true);

        $same = ConstraintTiming::deferred($key, []);

        self::assertSame(['fk', ['o'], ReferentialAction::Cascade, true, true], [$same->name, $same->columns, $same->onDelete, $same->deferrable, $same->initiallyDeferred]);
    }

    public function testDeferredReadsTheAttributesInOrder(): void
    {
        $key = new ForeignKeyConstraint('fk', ['o'], new QualifiedName(null, 'p'), ['id']);
        $tree = (new PostgreSqlParser('pg-17.2'))->parse('CREATE TABLE i (o INT, FOREIGN KEY (o) REFERENCES p(id) NOT DEFERRABLE INITIALLY DEFERRED)');

        $read = ConstraintTiming::deferred($key, $tree->find('ConstraintAttributeElem'));

        self::assertSame([false, true], [$read->deferrable, $read->initiallyDeferred]);
    }
}
