<?php

declare(strict_types=1);

namespace Tests\Unit\Rewrite;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use ZtdQuery\Rewrite\RewriteStateCommitter;
use ZtdQuery\Shadow\Row\GeneratedKeys;

#[CoversNothing]
final class RewriteStateCommitterTest extends TestCase
{
    public function testCommitRewriteStateDefinesSuccessfulExecutionCommitBoundary(): void
    {
        $committer = new class () implements RewriteStateCommitter {
            public ?GeneratedKeys $committed = null;

            public function commitRewriteState(GeneratedKeys $generated = new GeneratedKeys()): void
            {
                $this->committed = $generated;
            }
        };
        $keys = new GeneratedKeys('users', 'id', 2, [[1, true], [2, true]]);

        $committer->commitRewriteState($keys);

        self::assertSame($keys, $committer->committed);
    }
}
