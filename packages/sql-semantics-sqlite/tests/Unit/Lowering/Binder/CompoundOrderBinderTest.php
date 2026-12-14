<?php

declare(strict_types=1);

namespace Tests\Unit\Lowering\Binder;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlParser\Parser\Node;
use SqlSemantics\Diagnostic\DiagnosticCode;
use SqlSemantics\Nullability;
use SqlSemantics\Platform\Sqlite\Contract\AnalysisContext;
use SqlSemantics\Platform\Sqlite\Contract\GrammarRelease;
use SqlSemantics\Platform\Sqlite\Contract\LanguageProfile;
use SqlSemantics\Platform\Sqlite\Contract\ParameterStyle;
use SqlSemantics\Platform\Sqlite\Lowering\Analyzer;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\CompoundOrderBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\DdlBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\ExprBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\FromBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SchemaTables;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\Scope;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\SelectBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableBodyChecker;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableConstraintBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\TableDefinitionBinder;
use SqlSemantics\Platform\Sqlite\Lowering\Binder\VisibleRelation;
use SqlSemantics\Platform\Sqlite\Lowering\BindingVerifier;
use SqlSemantics\Platform\Sqlite\Lowering\NameCodec;
use SqlSemantics\Platform\Sqlite\Lowering\ProductionLedger;
use SqlSemantics\Platform\Sqlite\Lowering\Productions;
use SqlSemantics\Platform\Sqlite\Lowering\StatementAnalysisBuilder;
use SqlSemantics\Platform\Sqlite\Lowering\TypeMapper;
use SqlSemantics\Platform\Sqlite\Platform;
use SqlSemantics\Platform\Sqlite\Semantics;
use SqlSemantics\Platform\Sqlite\Statement;
use SqlSemantics\QualifiedName;
use SqlSemantics\RelationKind;
use SqlSemantics\Schema\Catalog;
use SqlSemantics\Schema\ColumnDeclaration;
use SqlSemantics\Schema\TableDeclaration;
use SqlSemantics\TypeCategory;
use SqlSemantics\TypeHint;

#[CoversClass(CompoundOrderBinder::class)]
#[UsesClass(AnalysisContext::class)]
#[UsesClass(GrammarRelease::class)]
#[UsesClass(LanguageProfile::class)]
#[UsesClass(Analyzer::class)]
#[UsesClass(DdlBinder::class)]
#[UsesClass(ExprBinder::class)]
#[UsesClass(FromBinder::class)]
#[UsesClass(SchemaTables::class)]
#[UsesClass(Scope::class)]
#[UsesClass(SelectBinder::class)]
#[UsesClass(TableBodyChecker::class)]
#[UsesClass(TableConstraintBinder::class)]
#[UsesClass(TableDefinitionBinder::class)]
#[UsesClass(VisibleRelation::class)]
#[UsesClass(BindingVerifier::class)]
#[UsesClass(NameCodec::class)]
#[UsesClass(ProductionLedger::class)]
#[UsesClass(Productions::class)]
#[UsesClass(StatementAnalysisBuilder::class)]
#[UsesClass(TypeMapper::class)]
#[UsesClass(Platform::class)]
#[UsesClass(Semantics::class)]
#[UsesClass(Statement::class)]
final class CompoundOrderBinderTest extends TestCase
{
    /**
     * @param list<string> $codes
     */
    #[TestWith(['SELECT u.id FROM users u UNION SELECT age FROM users ORDER BY u.id', []])]
    #[TestWith(['SELECT id AS k FROM users UNION SELECT id FROM users ORDER BY k COLLATE NOCASE', []])]
    #[TestWith(['SELECT id FROM users UNION SELECT age a FROM users ORDER BY A', []])]
    #[TestWith(['SELECT id + 1 FROM users u UNION SELECT 2 ORDER BY u.id + 1', []])]
    #[TestWith(['SELECT * FROM users UNION SELECT * FROM users ORDER BY age', []])]
    #[TestWith(['SELECT id FROM users UNION SELECT id FROM users ORDER BY age', ['unknown_column']])]
    #[TestWith(['SELECT id FROM users UNION SELECT id FROM users ORDER BY 1, 2', ['invalid_ordinal']])]
    public function testBindChecksTermsAgainstResultColumns(string $sql, array $codes): void
    {
        $semantics = new Semantics();
        $ddl = $semantics->analyze('CREATE TABLE users (id INTEGER PRIMARY KEY, age INTEGER)');

        $result = $semantics->inspect($sql, [$ddl]);

        self::assertSame($codes, array_map(static fn ($d) => $d->code->value, $result->diagnostics()));
    }

    public function testBindReportsTermPositionLikeSqlite(): void
    {
        $sql = 'SELECT id FROM users UNION SELECT id FROM users ORDER BY id, age';
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql);
        $users = new TableDeclaration(new QualifiedName('main', 'users'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
            new ColumnDeclaration('age', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::Nullable),
        ]);
        $builder = new StatementAnalysisBuilder();

        CompoundOrderBinder::bind($tree->find('sortlist')[0], SelectBinder::compoundBranches($tree->find('selectnowith')[0]), new Scope(new Catalog([$users], ['main'], true, true, 'main')), 1, $builder, $sql);

        self::assertSame(['2nd ORDER BY term does not match any column in the result set.'], array_map(static fn ($d) => $d->message, $builder->diagnostics));
        self::assertSame(DiagnosticCode::UnknownColumn, $builder->diagnostics[0]->code);
    }

    #[TestWith(['users.id', true])]
    #[TestWith(['age', false])]
    public function testMatchesComparesResolvedExpressions(string $term, bool $expected): void
    {
        $sql = 'SELECT id FROM users UNION SELECT id FROM users ORDER BY ' . $term;
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql);
        $users = new TableDeclaration(new QualifiedName('main', 'users'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
            new ColumnDeclaration('age', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::Nullable),
        ]);
        $expr = CompoundOrderBinder::terms($tree->find('sortlist')[0])[0];

        self::assertSame($expected, CompoundOrderBinder::matches($expr, SelectBinder::compoundBranches($tree->find('selectnowith')[0]), new Scope(new Catalog([$users], ['main'], true, true, 'main')), $sql));
    }

    public function testAliasesAnswersNormalizedAsNames(): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse('SELECT id AS "Key", age a, id FROM users');

        self::assertSame(['key', 'a'], CompoundOrderBinder::aliases(SelectBinder::flattenSelectList($tree->find('selcollist')[0])));
    }

    public function testCanonicalReplacesColumnsWithTheirIdentity(): void
    {
        $sql = 'SELECT u.id + 1, ID + 1, nope FROM users u';
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse($sql);
        $users = new TableDeclaration(new QualifiedName('main', 'users'), RelationKind::BaseTable, [
            new ColumnDeclaration('id', new TypeHint(TypeCategory::Integer, 'INTEGER'), Nullability::NonNull),
        ]);
        $scope = (new Scope(new Catalog([$users], ['main'], true, true, 'main')))->withRelation(new VisibleRelation('u', VisibleRelation::shapeOf($users), null, false, $users));
        $items = SelectBinder::flattenSelectList($tree->find('selcollist')[0]);
        $exprs = array_map(static fn (Node $item): ?Node => NameCodec::childNode($item, 'expr'), $items);
        self::assertNotNull($exprs[0]);
        self::assertNotNull($exprs[1]);
        self::assertNotNull($exprs[2]);

        $first = CompoundOrderBinder::canonical($exprs[0], $scope, $sql);

        self::assertSame($first, CompoundOrderBinder::canonical($exprs[1], $scope, $sql));
        self::assertSame(['+', '1'], array_slice($first ?? [], 1));
        self::assertNull(CompoundOrderBinder::canonical($exprs[2], $scope, $sql));
    }

    public function testTermsAnswersSortExpressionsInOrder(): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse('SELECT 1 ORDER BY a, b DESC, c');

        self::assertSame(['a', 'b', 'c'], array_map(static fn (Node $n) => trim($n->toString()), CompoundOrderBinder::terms($tree->find('sortlist')[0])));
    }

    public function testWithoutCollationStripsTopLevelCollate(): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse('SELECT 1 ORDER BY a COLLATE NOCASE');
        $expr = CompoundOrderBinder::terms($tree->find('sortlist')[0])[0];

        self::assertSame('a', trim(CompoundOrderBinder::withoutCollation($expr)->toString()));
    }

    #[TestWith(['2', 2])]
    #[TestWith(['a', null])]
    #[TestWith(['1 + 1', null])]
    public function testOrdinalAnswersIntegerLiterals(string $term, ?int $expected): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse('SELECT 1 ORDER BY ' . $term);

        self::assertSame($expected, CompoundOrderBinder::ordinal(CompoundOrderBinder::terms($tree->find('sortlist')[0])[0]));
    }

    #[TestWith(['Abc', 'abc'])]
    #[TestWith(['"Abc"', 'abc'])]
    #[TestWith(['t.a', null])]
    public function testBareNameAnswersSingleIdentifiers(string $term, ?string $expected): void
    {
        $platform = Platform::shared();
        $tree = $platform->parser($platform->profile(null, null, ParameterStyle::Native))->parse('SELECT 1 ORDER BY ' . $term);

        self::assertSame($expected, CompoundOrderBinder::bareName(CompoundOrderBinder::terms($tree->find('sortlist')[0])[0]));
    }

    #[TestWith([1, '1st'])]
    #[TestWith([2, '2nd'])]
    #[TestWith([3, '3rd'])]
    #[TestWith([4, '4th'])]
    #[TestWith([11, '11th'])]
    #[TestWith([12, '12th'])]
    #[TestWith([13, '13th'])]
    #[TestWith([21, '21st'])]
    #[TestWith([112, '112th'])]
    public function testNthSpellsPositionsLikeSqlite(int $position, string $expected): void
    {
        self::assertSame($expected, CompoundOrderBinder::nth($position));
    }
}
