<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\AlterItemCollector;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\AlterTableChanges;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Lowering\TypeMapper;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\TypeHint;

#[CoversClass(AlterItemCollector::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(AlterTableChanges::class)]
#[UsesClass(ColumnAttributes::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
final class AlterItemCollectorTest extends TestCase
{
    public function testCollectSkipsItemsThatChangeNoColumnOrNamedKey(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql847))->parse('ALTER TABLE t ALTER INDEX k INVISIBLE, RENAME INDEX k TO k2, ADD INDEX (a)');
        $changes = new AlterTableChanges();

        array_map(static fn ($item) => (new AlterItemCollector())->collect($item, $changes), DdlBinder::findAllDescendants($tree, ['alter_list_item']));

        self::assertEquals(new AlterTableChanges(), (static function (AlterTableChanges $changes): AlterTableChanges {
            $changes->addedKeys = [];

            return $changes;
        })($changes));
    }

    #[TestWith([GrammarRelease::MySql847, 'ALTER TABLE t ADD COLUMN (a INT, b INT UNIQUE)'])]
    #[TestWith([GrammarRelease::MySql5744, 'ALTER TABLE t ADD COLUMN (a INT, b INT UNIQUE)'])]
    public function testCollectAddReadsEveryAddedColumnAndItsInlineConstraints(GrammarRelease $release, string $sql): void
    {
        $item = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile($release))->parse($sql), ['alter_list_item']);
        self::assertNotNull($item);
        $changes = new AlterTableChanges();

        (new AlterItemCollector())->collectAdd($item, $changes);

        self::assertSame(['a', 'b'], array_map(static fn (ColumnDeclaration $column): string => $column->name, $changes->addedColumns));
        self::assertSame([['b']], array_map(static fn ($unique): array => $unique->columns, $changes->addedUniqueConstraints));
    }

    #[TestWith([GrammarRelease::MySql847, 'ALTER TABLE t CHANGE COLUMN label title VARCHAR(20) AFTER id'])]
    #[TestWith([GrammarRelease::MySql5744, 'ALTER TABLE t CHANGE COLUMN label title VARCHAR(20) AFTER id'])]
    #[TestWith([GrammarRelease::MySql5651, 'ALTER TABLE t CHANGE label title VARCHAR(20) AFTER id'])]
    public function testCollectRedefinitionReadsTheNewDeclarationNameAndPlace(GrammarRelease $release, string $sql): void
    {
        $item = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile($release))->parse($sql), ['alter_list_item']);
        self::assertNotNull($item);
        $changes = new AlterTableChanges();

        (new AlterItemCollector())->collectRedefinition($item, $changes);

        self::assertSame(['label'], array_keys($changes->redefinedColumns));
        self::assertSame(['title', 'VARCHAR(20)'], [$changes->redefinedColumns['label']->name, $changes->redefinedColumns['label']->type->declaredType]);
        self::assertSame(['label' => 'title'], $changes->renamedColumns);
        self::assertSame(['title' => 'id'], $changes->columnPositions);
    }

    /**
     * @param list<string> $columns
     * @param list<string> $constraints
     */
    #[TestWith(['ALTER TABLE t DROP PRIMARY KEY', [], [], true])]
    #[TestWith(['ALTER TABLE t DROP COLUMN c', ['c'], [], false])]
    #[TestWith(['ALTER TABLE t DROP c', ['c'], [], false])]
    #[TestWith(['ALTER TABLE t DROP FOREIGN KEY fk', [], ['fk'], false])]
    #[TestWith(['ALTER TABLE t DROP CHECK ck', [], ['ck'], false])]
    #[TestWith(['ALTER TABLE t DROP CONSTRAINT c', [], ['c'], false])]
    #[TestWith(['ALTER TABLE t DROP INDEX i', [], ['i'], false])]
    #[TestWith(['ALTER TABLE t DROP KEY k', [], ['k'], false])]
    public function testCollectDropTellsColumnsFromKeysAndConstraints(string $sql, array $columns, array $constraints, bool $primaryKey): void
    {
        $item = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql847))->parse($sql), ['alter_list_item']);
        self::assertNotNull($item);
        $changes = new AlterTableChanges();

        AlterItemCollector::collectDrop($item, explode(' ', $sql)[4], $changes);

        self::assertSame([$columns, $constraints, $primaryKey], [$changes->droppedColumns, $changes->droppedConstraints, $changes->droppedPrimaryKey]);
    }

    #[TestWith([GrammarRelease::MySql847, 'ALTER TABLE t ALTER COLUMN c SET DEFAULT (a + 1)', 'a + 1'])]
    #[TestWith([GrammarRelease::MySql847, "ALTER TABLE t ALTER c SET DEFAULT 'x'", "'x'"])]
    #[TestWith([GrammarRelease::MySql847, 'ALTER TABLE t ALTER c DROP DEFAULT', null])]
    #[TestWith([GrammarRelease::MySql5744, 'ALTER TABLE t ALTER c SET DEFAULT -1', '-1'])]
    public function testCollectAlterColumnReadsTheNewDefaultAsWritten(GrammarRelease $release, string $sql, ?string $expression): void
    {
        $item = DdlBinder::findDescendant(Platform::shared()->parser(new LanguageProfile($release))->parse($sql), ['alter_list_item']);
        self::assertNotNull($item);
        $changes = new AlterTableChanges();

        AlterItemCollector::collectAlterColumn($item, $changes);

        self::assertSame([['c', $expression]], array_map(static fn ($change): array => [$change->column, $change->expression], $changes->defaultChanges));
    }

    public function testCollectRenameReadsColumnAndTableRenames(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql847))->parse('ALTER TABLE t RENAME COLUMN a TO b, RENAME TO s.u, RENAME INDEX k TO k2');
        $changes = new AlterTableChanges();

        array_map(static fn ($item) => AlterItemCollector::collectRename($item, $changes), DdlBinder::findAllDescendants($tree, ['alter_list_item']));

        self::assertSame(['a' => 'b'], $changes->renamedColumns);
        self::assertSame('s.u', $changes->renamedTo?->toString());
    }

    public function testPlaceRecordsFirstAndAfter(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql847))->parse('ALTER TABLE t MODIFY a INT FIRST, MODIFY b INT AFTER a, MODIFY c INT');
        $items = DdlBinder::findAllDescendants($tree, ['alter_list_item']);
        $changes = new AlterTableChanges();

        AlterItemCollector::place($items[0], 'a', $changes);
        AlterItemCollector::place($items[1], 'b', $changes);
        AlterItemCollector::place($items[2], 'c', $changes);

        self::assertSame(['a' => null, 'b' => 'a'], $changes->columnPositions);
        self::assertCount(1, $changes->placements);
    }

    public function testNameOfAnswersTheLastPartOfTheName(): void
    {
        $tree = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql5744))->parse('ALTER TABLE t DROP `My Col`');
        $name = DdlBinder::findDescendant($tree, ['field_ident']);
        self::assertNotNull($name);

        self::assertSame('My Col', AlterItemCollector::nameOf($name));
    }

    public function testRenamedKeepsTheDeclarationUnderTheNewName(): void
    {
        $column = new ColumnDeclaration('a', TypeHint::fromDeclaredType('INT'));

        self::assertSame($column, AlterItemCollector::renamed($column, 'a'));
        self::assertSame(['b', 'INT'], [AlterItemCollector::renamed($column, 'b')->name, AlterItemCollector::renamed($column, 'b')->type->declaredType]);
    }
}
