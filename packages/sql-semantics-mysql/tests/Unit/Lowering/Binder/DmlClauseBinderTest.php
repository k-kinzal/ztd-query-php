<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlSemantics\Binding\TableReference;
use SqlSemantics\Binding\TableResolutionKind;
use SqlSemantics\Clause\InsertSourceKind;
use SqlSemantics\Clause\UpsertAction;
use SqlSemantics\Platform\MySql\Contract\GrammarRelease;
use SqlSemantics\Platform\MySql\Contract\LanguageProfile;
use SqlSemantics\Platform\MySql\Contract\LexicalSettings;
use SqlSemantics\Platform\MySql\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\MySql\Lowering\Binder\DmlClauseBinder;
use SqlSemantics\Platform\MySql\Lowering\NameCodec;
use SqlSemantics\Platform\MySql\Platform;
use SqlSemantics\QualifiedName;
use SqlSemantics\Span;

#[CoversClass(DmlClauseBinder::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(LexicalSettings::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(Platform::class)]
final class DmlClauseBinderTest extends TestCase
{
    public function testBuildInsertClauseCapturesValuesSetQueryAndUpsert(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $target = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, null, null, true, 0);

        $valStmt = DdlBinder::findDescendant($parser->parse("INSERT IGNORE INTO users (id, name) VALUES (1, 'a'), (2, DEFAULT) ON DUPLICATE KEY UPDATE name = VALUES(name)"), ['insert_stmt']);
        self::assertNotNull($valStmt);
        $valClause = DmlClauseBinder::buildInsertClause($valStmt, false, $target, ['id', 'name'], 0);
        self::assertTrue($valClause->ignore);
        self::assertFalse($valClause->isReplace);
        self::assertSame(InsertSourceKind::Values, $valClause->sourceKind);
        self::assertCount(2, $valClause->valueRows);
        self::assertNotNull($valClause->upsert);
        self::assertSame(UpsertAction::DoUpdate, $valClause->upsert->action);

        $setStmt = DdlBinder::findDescendant($parser->parse("INSERT INTO users SET id = 1, name = 'b'"), ['insert_stmt']);
        self::assertNotNull($setStmt);
        $setClause = DmlClauseBinder::buildInsertClause($setStmt, false, $target, ['id', 'name'], 0);
        self::assertSame(InsertSourceKind::Assignments, $setClause->sourceKind);
        self::assertCount(2, $setClause->assignments);

        $selStmt = DdlBinder::findDescendant($parser->parse('REPLACE INTO users (id, name) SELECT id, name FROM other'), ['replace_stmt']);
        self::assertNotNull($selStmt);
        $selClause = DmlClauseBinder::buildInsertClause($selStmt, true, $target, ['id', 'name'], 0);
        self::assertTrue($selClause->isReplace);
        self::assertSame(InsertSourceKind::Query, $selClause->sourceKind);
        self::assertNotNull($selClause->querySpan);
    }

    public function testBuildUpdateClauseCapturesAssignmentsWhereOrderByAndLimit(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $sql = "UPDATE users SET name = 'bob', score = DEFAULT WHERE id > 1 ORDER BY id DESC LIMIT 5";
        $stmt = DdlBinder::findDescendant($parser->parse($sql), ['update_stmt']);
        self::assertNotNull($stmt);
        $target = new TableReference(new Span(7, 12), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, null, null, true, 0);

        $clause = DmlClauseBinder::buildUpdateClause($stmt, [$target], 0);

        self::assertCount(2, $clause->assignments);
        self::assertSame('name', $clause->assignments[0]->column);
        self::assertTrue($clause->assignments[1]->isDefault);
        self::assertNotNull($clause->whereSpan);
        self::assertSame('id > 1', $clause->whereSpan->slice($sql));
        self::assertNotNull($clause->orderBySpan);
        self::assertNotNull($clause->limitSpan);
    }

    public function testBuildDeleteClauseCapturesFromWhereOrderByAndLimit(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $sql = 'DELETE FROM users WHERE id < 10 ORDER BY id ASC LIMIT 2';
        $stmt = DdlBinder::findDescendant($parser->parse($sql), ['delete_stmt']);
        self::assertNotNull($stmt);
        $target = new TableReference(new Span(12, 17), new QualifiedName(null, 'users'), null, TableResolutionKind::Declared, null, null, true, 0);

        $clause = DmlClauseBinder::buildDeleteClause($stmt, [$target], 0);

        self::assertNotNull($clause->fromSpan);
        self::assertNotNull($clause->whereSpan);
        self::assertSame('id < 10', $clause->whereSpan->slice($sql));
        self::assertNotNull($clause->orderBySpan);
        self::assertNotNull($clause->limitSpan);
    }

    public function testCollectValueRowsReadsEachRowAndPositionalSpans(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $sql = "INSERT INTO users (id, name) VALUES (1, 'a'), (2, 'b')";
        $ctor = DdlBinder::findDescendant($parser->parse($sql), ['insert_from_constructor']);
        self::assertNotNull($ctor);

        $rows = DmlClauseBinder::collectValueRows($ctor);

        self::assertCount(2, $rows);
        self::assertSame('1', $rows[0]->valueSpans[0]->slice($sql));
        self::assertSame("'b'", $rows[1]->valueSpans[1]->slice($sql));
    }

    public function testCollectAssignmentsReadsQualifiedAndDefaultAssignments(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $sql = "UPDATE users u SET u.name = 'x', u.role = DEFAULT";
        $list = DdlBinder::findDescendant($parser->parse($sql), ['update_list']);
        self::assertNotNull($list);

        $assignments = DmlClauseBinder::collectAssignments($list);

        self::assertCount(2, $assignments);
        self::assertSame('u', $assignments[0]->qualifier);
        self::assertSame('name', $assignments[0]->column);
        self::assertSame("'x'", $assignments[0]->valueSpan->slice($sql));
        self::assertTrue($assignments[1]->isDefault);
    }

    public function testExtractUpsertClauseReadsOnDuplicateKeyUpdate(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $sql = "INSERT INTO users (id, name) VALUES (1, 'a') ON DUPLICATE KEY UPDATE name = 'b'";
        $stmt = DdlBinder::findDescendant($parser->parse($sql), ['insert_stmt']);
        self::assertNotNull($stmt);

        $upsert = DmlClauseBinder::extractUpsertClause($stmt);

        self::assertNotNull($upsert);
        self::assertSame(UpsertAction::DoUpdate, $upsert->action);
        self::assertCount(1, $upsert->assignments);
        self::assertSame('name', $upsert->assignments[0]->column);
    }

    /**
     * @param list<string> $columns
     */
    #[TestWith(['INSERT INTO users (id, name) VALUES (1, 2) AS new ON DUPLICATE KEY UPDATE name = new.name', 'new', []])]
    #[TestWith(['INSERT INTO users SET id = 1, name = 2 AS `n` (`a`, b) ON DUPLICATE KEY UPDATE name = b', 'n', ['a', 'b']])]
    #[TestWith(['INSERT INTO users (id, name) VALUES (1, 2) ON DUPLICATE KEY UPDATE name = 3', null, []])]
    public function testExtractRowAliasReadsTheAliasAndItsColumnAliases(string $sql, ?string $alias, array $columns): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $stmt = DdlBinder::findDescendant($parser->parse($sql), ['insert_stmt']);
        self::assertNotNull($stmt);

        self::assertSame([$alias, $columns], DmlClauseBinder::extractRowAlias($stmt));
        self::assertSame($alias, DmlClauseBinder::extractUpsertClause($stmt)?->rowAlias);
    }

    public function testExtractWhereSpanSlicesPredicateExpression(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $sql = 'DELETE FROM users WHERE active = 0';
        $stmt = DdlBinder::findDescendant($parser->parse($sql), ['delete_stmt']);
        self::assertNotNull($stmt);

        $span = DmlClauseBinder::extractWhereSpan($stmt);

        self::assertNotNull($span);
        self::assertSame('active = 0', $span->slice($sql));
    }

    public function testExtractOrderBySpanReturnsSpanWhenPresent(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $sql = 'DELETE FROM users ORDER BY id DESC';
        $stmt = DdlBinder::findDescendant($parser->parse($sql), ['delete_stmt']);
        self::assertNotNull($stmt);

        $span = DmlClauseBinder::extractOrderBySpan($stmt);

        self::assertNotNull($span);
        self::assertSame('id DESC', $span->slice($sql));
    }

    public function testExtractLimitSpanReturnsSpanWhenPresent(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $sql = 'DELETE FROM users LIMIT 3';
        $stmt = DdlBinder::findDescendant($parser->parse($sql), ['delete_stmt']);
        self::assertNotNull($stmt);

        $span = DmlClauseBinder::extractLimitSpan($stmt);

        self::assertNotNull($span);
        self::assertSame('3', $span->slice($sql));
    }

    public function testFindInsertTableIdentResolvesLegacyAndModernInsert(): void
    {
        $modern = DdlBinder::findDescendant(
            Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044))->parse('INSERT INTO users (id) VALUES (1)'),
            ['insert_stmt'],
        );
        $legacy = DdlBinder::findDescendant(
            Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql5651))->parse('INSERT INTO users (id) VALUES (1)'),
            ['insert'],
        );
        self::assertNotNull($modern);
        self::assertNotNull($legacy);

        self::assertNotNull(DmlClauseBinder::findInsertTableIdent($modern));
        self::assertNotNull(DmlClauseBinder::findInsertTableIdent($legacy));
    }

    public function testHasIgnoreDistinguishesIgnoreModifier(): void
    {
        $parser = Platform::shared()->parser(new LanguageProfile(GrammarRelease::MySql8044));
        $withIgnore = DdlBinder::findDescendant($parser->parse('INSERT IGNORE INTO users (id) VALUES (1)'), ['insert_stmt']);
        $withoutIgnore = DdlBinder::findDescendant($parser->parse('INSERT INTO users (id) VALUES (1)'), ['insert_stmt']);
        self::assertNotNull($withIgnore);
        self::assertNotNull($withoutIgnore);

        self::assertTrue(DmlClauseBinder::hasIgnore($withIgnore));
        self::assertFalse(DmlClauseBinder::hasIgnore($withoutIgnore));
    }
}
