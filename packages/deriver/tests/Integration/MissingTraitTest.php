<?php

declare(strict_types=1);

namespace Tests\Integration;

use Deriver\Deriver;
use Deriver\Deriver\Candidate;
use Deriver\Deriver\Evaluator\Request\ValueQuery;
use Deriver\Deriver\Evaluator\Term;
use Deriver\Deriver\Sources\Source;
use Deriver\Deriver\Sources\Sources;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class MissingTraitTest extends TestCase
{
    public function testAClassUsingATraitOutsideTheSourcesKeepsItsOwnMembersAndLeavesTheTraitOpen(): void
    {
        $program = Deriver::prepare(new Sources([new Source('user.php', '<?php class User { use Vendor\SoftDeletes; public function own() { return "own"; } }'
            . ' function f(User $user) { observe($user->own()); observe($user->fromTrait()); }')]));
        $calls = $program->calls('observe');
        self::assertCount(2, $calls);

        $own = $program->derive(new ValueQuery($calls[0]->argument(0)));
        $trait = $program->derive(new ValueQuery($calls[1]->argument(0)));

        self::assertSame(['own'], array_column(iterator_to_array($own), 'result'));
        self::assertContains('MISSING_SOURCE', $trait->exploration->reasons);
        self::assertSame(['User::fromTrait'], array_map(static fn (Candidate $candidate): string => $candidate->result instanceof Term ? (string) $candidate->result->literal : '', iterator_to_array($trait)));
    }
}
