<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Analysis;

use Deriver\Deriver\Evaluator\Call\Provider\DispatchRequest;
use Deriver\Deriver\Evaluator\Call\Provider\DispatchTarget;
use Deriver\Deriver\Evaluator\TargetProfile;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Evaluator\TermKind;
use Deriver\Deriver\Sources\SourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\Implementations;
use SqlCatalog\Core\Php\ProgramIndex;
use SqlCatalog\Core\Php\ProgramIndexBuilder;
use SqlCatalog\Core\Php\SourceParser;

#[CoversClass(Implementations::class)]
final class ImplementationsTest extends TestCase
{
    public function testIdNamesTheProvider(): void
    {
        self::assertSame('sql-catalog.implementations', (new Implementations(new ProgramIndex()))->id());
    }

    public function testVersionIsTheProviderVersion(): void
    {
        self::assertSame('1', (new Implementations(new ProgramIndex()))->version());
    }

    public function testMethodsForIsTheNameOfAMethod(): void
    {
        self::assertSame(['table'], (new Implementations(new ProgramIndex()))->methodsFor('Users::table'));
        self::assertSame([], (new Implementations(new ProgramIndex()))->methodsFor('table_name'));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerRequests')]
    public function testResolveListsTheImplementationsTheSourceDeclares(Term $receiver, string $method, bool $static, int $limit, array $expected, bool $exhaustive): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php interface Source { function table(): string; }'
            . ' final class Users implements Source { function table(): string { return "users"; } }'
            . ' final class Posts implements Source { function table(): string { return "posts"; } }'
            . ' abstract class Base { abstract function t(): string; }'
            . ' final class Impl extends Base { function t(): string { return "impl"; } }')]);
        $decision = (new Implementations($index, $limit))->resolve(new DispatchRequest($receiver, $method, $static, new SourceRef('s', 'a.php', 0, 0), new TargetProfile()));
        self::assertEqualsCanonicalizing($expected, array_map(static fn (DispatchTarget $target): string => $target->symbol, $decision->targets));
        self::assertSame($exhaustive, $decision->exhaustive);
    }

    /**
     * @return array<string, array{Term, string, bool, int, list<string>, bool}>
     */
    public static function providerRequests(): array
    {
        $reference = static fn (string $type): Term => new Term(TermKind::Reference, '$x', attributes: ['type' => $type]);

        return [
            'interface' => [$reference('Source'), 'table', false, 8, ['Users::table', 'Posts::table'], true],
            'abstract class' => [$reference('\Base'), 't', false, 8, ['Impl::t'], true],
            'over the limit' => [$reference('Source'), 'table', false, 1, [], false],
            'undeclared method' => [$reference('Source'), 'missing', false, 8, [], false],
            'undeclared type' => [$reference('PDO'), 'query', false, 8, [], false],
            'static call' => [$reference('Source'), 'table', true, 8, [], false],
            'known object' => [new Term(TermKind::Object, 'o', attributes: ['type' => 'Source']), 'table', false, 8, [], false],
        ];
    }

    public function testTypeOfIsTheDeclaredTypeOfAnObjectTheSourceDoesNotCreate(): void
    {
        $index = (new ProgramIndexBuilder())->build([(new SourceParser())->parse('a.php', '<?php interface Source { function table(): string; }'
            . ' final class Users implements Source { function table(): string { return "users"; } }'
            . ' final class Posts implements Source { function table(): string { return "posts"; } }'
            . ' abstract class Base { abstract function t(): string; }'
            . ' final class Impl extends Base { function t(): string { return "impl"; } }')]);
        $request = static fn (Term $receiver): DispatchRequest => new DispatchRequest($receiver, 'table', false, new SourceRef('s', 'a.php', 0, 0), new TargetProfile());
        self::assertSame('Source', (new Implementations($index))->typeOf($request(new Term(TermKind::Reference, '$x', attributes: ['type' => '\Source']))));
        self::assertNull((new Implementations($index))->typeOf($request(new Term(TermKind::Reference, '$x'))));
    }
}
