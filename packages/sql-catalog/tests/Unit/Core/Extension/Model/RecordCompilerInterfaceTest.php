<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Extension\Model;

use Deriver\Deriver\Evaluator\Term;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Analysis\BindingSet;
use SqlCatalog\Core\Analysis\FunctionModel\Registry;
use SqlCatalog\Core\Analysis\Reading;
use SqlCatalog\Core\Analysis\Record;
use SqlCatalog\Core\Analysis\RecordReader;
use SqlCatalog\Core\Analysis\Term\Domains;
use SqlCatalog\Core\Analysis\Term\Origins;
use SqlCatalog\Core\Evaluation\ArrayEntry;
use SqlCatalog\Core\Evaluation\ArrayTerm;
use SqlCatalog\Core\Evaluation\Domain;
use SqlCatalog\Core\Evaluation\LiteralTerm;
use SqlCatalog\Core\Evaluation\OpaqueTerm;
use SqlCatalog\Core\Evaluation\PatternTerm;
use SqlCatalog\Core\Extension\Model\QueryOutput;
use SqlCatalog\Core\Extension\Model\RecordCompilerInterface;
use SqlCatalog\Core\Text\LiteralText;
use SqlCatalog\Core\Text\TextPattern;
use SqlCatalog\Core\Type\TypeShape;

#[CoversClass(RecordCompilerInterface::class)]
#[UsesClass(BindingSet::class)]
#[UsesClass(Reading::class)]
#[UsesClass(Record::class)]
#[UsesClass(RecordReader::class)]
#[UsesClass(Domains::class)]
#[UsesClass(Origins::class)]
#[UsesClass(Registry::class)]
#[UsesClass(ArrayEntry::class)]
#[UsesClass(ArrayTerm::class)]
#[UsesClass(Domain::class)]
#[UsesClass(LiteralTerm::class)]
#[UsesClass(OpaqueTerm::class)]
#[UsesClass(PatternTerm::class)]
#[UsesClass(QueryOutput::class)]
#[UsesClass(LiteralText::class)]
#[UsesClass(TextPattern::class)]
#[UsesClass(TypeShape::class)]
final class RecordCompilerInterfaceTest extends TestCase
{
    public function testStatementsBuildsTheTextAndValuesFromThePayload(): void
    {
        $compiler = new class () implements RecordCompilerInterface {
            public function statements(Domain $payload): array
            {
                $arguments = $payload->soleArray()?->positional() ?? [];

                return [new QueryOutput(
                    Domain::literal('SELECT * FROM ')->concat($arguments[0] ?? Domain::unknown())->concat(Domain::literal(' WHERE id = ?')),
                    $arguments[1] ?? Domain::literal(null),
                )];
            }
        };
        $payload = Domain::of(new ArrayTerm([
            new ArrayEntry(null, Domain::literal('users')),
            new ArrayEntry(null, Domain::of(new ArrayTerm([new ArrayEntry(null, Domain::literal(5))]))),
        ]));

        $outputs = $compiler->statements($payload);

        self::assertCount(1, $outputs);
        self::assertSame('SELECT * FROM users WHERE id = ?', $outputs[0]->sql->soleLiteral()?->value);
        self::assertSame(5, $outputs[0]->bindings->soleArray()?->positional()[0]->soleLiteral()?->value);
    }

    public function testStatementsAreWhatTheRecordReaderReadsFromAModelRecord(): void
    {
        $compiler = new class () implements RecordCompilerInterface {
            public function statements(Domain $payload): array
            {
                $arguments = $payload->soleArray()?->positional() ?? [];

                return [
                    new QueryOutput(Domain::literal('SELECT * FROM ')->concat($arguments[0] ?? Domain::unknown()), Domain::literal(null)),
                    new QueryOutput(Domain::literal('DELETE FROM ')->concat($arguments[0] ?? Domain::unknown()), Domain::literal(null), true, true),
                ];
            }
        };
        $record = Record::term(Record::MODEL, [
            'sink' => Term::constant('app.table'),
            'model' => Term::constant('app.compiler'),
            'payload' => Term::fromNative(['users']),
        ]);

        $readings = (new RecordReader(new Domains(), ['app.compiler' => $compiler]))->read($record);

        self::assertSame(['SELECT * FROM users', 'DELETE FROM users'], array_map(static fn (Reading $reading): mixed => $reading->sql->soleLiteral()?->value, $readings));
        self::assertSame(['app.table', 'app.table'], array_map(static fn (Reading $reading): string => $reading->sink, $readings));
        self::assertSame([false, true], array_map(static fn (Reading $reading): bool => $reading->truncated, $readings));
        self::assertSame([false, true], array_map(static fn (Reading $reading): bool => $reading->combined, $readings));
    }
}
