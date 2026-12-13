<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Extension\Model;

use Deriver\Deriver;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlCatalog\Core\Extension\Model\ModelContext;
use SqlCatalog\Core\Php\ProgramIndex;

#[CoversClass(ModelContext::class)]
#[UsesClass(ProgramIndex::class)]
final class ModelContextTest extends TestCase
{
    public function testKeepsTheModelContractInputs(): void
    {
        $index = new ProgramIndex();
        $declarations = Deriver::prepare(new Sources([new Source('a.php', '<?php class A {}')]))->declarations();
        $context = new ModelContext($index, $declarations, 'pgsql');
        self::assertSame($index, $context->index);
        self::assertSame($declarations, $context->declarations);
        self::assertSame('pgsql', $context->dialect);
        self::assertSame('A', $context->declarations->class('A')?->name);
    }
}
