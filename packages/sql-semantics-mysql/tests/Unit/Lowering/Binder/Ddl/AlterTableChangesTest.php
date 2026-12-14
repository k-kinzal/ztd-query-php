<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\AlterTableChanges;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\SchemaEffectKind;
use SqlSemantics\Span;
use SqlSemantics\TypeHint;

#[CoversClass(AlterTableChanges::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(Platform::class)]
#[UsesClass(ColumnAttributes::class)]
final class AlterTableChangesTest extends TestCase
{
    public function testAddColumnConstraintsRecordsInlineKeysReferencesAndChecks(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql847))->parse('ALTER TABLE t ADD COLUMN a INT PRIMARY KEY UNIQUE CHECK (a > 0) REFERENCES p (id)');
        $item = DdlBinder::findDescendant($tree, ['alter_list_item']);
        self::assertNotNull($item);
        $changes = new AlterTableChanges();

        $changes->addColumnConstraints($item, new ColumnDeclaration('a', TypeHint::fromDeclaredType('INT')));

        self::assertSame(['a'], $changes->addedPrimaryKey);
        self::assertSame([['a']], array_map(static fn ($unique): array => $unique->columns, $changes->addedUniqueConstraints));
        self::assertSame([['a'], 'p'], [$changes->addedForeignKeys[0]->columns, $changes->addedForeignKeys[0]->referencedTable->name]);
        self::assertSame(['a > 0'], array_map(static fn ($check): string => $check->expression, $changes->addedCheckConstraints));
    }

    public function testAddKeyClassifiesTheKeyAndRemembersIt(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql5744))->parse('ALTER TABLE t ADD PRIMARY KEY (a, b), ADD UNIQUE KEY u (c)');
        $changes = new AlterTableChanges();

        array_map(static fn ($key) => $changes->addKey($key), DdlBinder::findAllDescendants($tree, ['key_def']));

        self::assertSame(['a', 'b'], $changes->addedPrimaryKey);
        self::assertSame([['u', ['c']]], array_map(static fn ($unique): array => [$unique->name, $unique->columns], $changes->addedUniqueConstraints));
        self::assertCount(2, $changes->addedKeys);
    }

    public function testEffectCarriesEveryAccumulatedChange(): void
    {
        $changes = new AlterTableChanges();
        $changes->droppedColumns = ['a'];
        $changes->droppedPrimaryKey = true;
        $changes->droppedConstraints = ['fk'];
        $changes->columnPositions = ['b' => null];

        $effect = $changes->effect(new Span(0, 10), new QualifiedName(null, 't'));

        self::assertSame(SchemaEffectKind::AlterTable, $effect->kind);
        self::assertSame(['a'], $effect->droppedColumns);
        self::assertTrue($effect->droppedPrimaryKey);
        self::assertNull($effect->addedPrimaryKey);
        self::assertSame(['fk'], $effect->droppedConstraints);
        self::assertSame(['b' => null], $effect->columnPositions);
    }
}
