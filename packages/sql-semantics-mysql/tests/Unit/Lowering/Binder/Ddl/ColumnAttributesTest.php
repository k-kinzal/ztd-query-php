<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder\Ddl;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\Binder\Ddl\ColumnAttributes;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Platform;

#[CoversClass(ColumnAttributes::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(Platform::class)]
final class ColumnAttributesTest extends TestCase
{
    public function testIsPrimaryKeyReadsKeyAndPrimaryKeyButNotUniqueKey(): void
    {
        $attributes = DdlBinder::findAllDescendants(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE t (a INT KEY, b INT PRIMARY KEY, c INT UNIQUE KEY)'), ['column_attribute']);

        self::assertSame([true, true, false], array_map(ColumnAttributes::isPrimaryKey(...), $attributes));
    }

    public function testIsNotNullReadsNotNullButNotACheck(): void
    {
        $attributes = DdlBinder::findAllDescendants(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE t (a INT NOT NULL, b INT NULL, c INT CHECK (c IS NOT NULL))'), ['column_attribute']);

        self::assertSame([true, false, false], array_map(ColumnAttributes::isNotNull(...), $attributes));
    }

    public function testHasDirectTokenReadsOnlyDirectChildren(): void
    {
        [$attribute] = DdlBinder::findAllDescendants(Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('CREATE TABLE t (c INT CHECK (c IS NOT NULL))'), ['column_attribute']);

        self::assertTrue(ColumnAttributes::hasDirectToken(DdlBinder::findDescendant($attribute, ['check_constraint']) ?? $attribute, 'CHECK_SYM'));
        self::assertFalse(ColumnAttributes::hasDirectToken($attribute, 'NULL_SYM'));
    }

    public function testCollectReturnsAttributeNodes(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $colDef = DdlBinder::findDescendant(
            $parser->parse('CREATE TABLE t (id INT NOT NULL AUTO_INCREMENT)'),
            ['column_def'],
        );
        self::assertNotNull($colDef);

        self::assertCount(2, ColumnAttributes::collect($colDef));
    }
}
