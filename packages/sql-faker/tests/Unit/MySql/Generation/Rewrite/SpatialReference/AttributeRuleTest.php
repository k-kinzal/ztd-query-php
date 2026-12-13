<?php

declare(strict_types=1);

namespace Tests\Unit\MySql\Generation\Rewrite\SpatialReference;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use SqlFaker\Generation\Token\TerminalOccurrence;
use SqlFaker\Generation\Token\TerminalSequence;
use SqlFaker\MySql\Generation\Rewrite\SpatialReference\AttributeRule;

#[CoversClass(AttributeRule::class)]
#[UsesClass(TerminalOccurrence::class)]
#[UsesClass(TerminalSequence::class)]
final class AttributeRuleTest extends TestCase
{
    /**
     * @param list<string> $expected
     */
    #[DataProvider('providerAttributes')]
    public function testRewriteGivesEachAttributeStringItsDomain(string $rule, string $keyword, array $expected): void
    {
        $tokens = [
            new TerminalOccurrence($keyword, 0, [0], [$rule]),
            new TerminalOccurrence('TEXT_STRING', 1, [0], [$rule]),
        ];
        $input = new TerminalSequence($tokens, $tokens);
        $result = (new AttributeRule())->rewrite($input);

        self::assertSame($expected, $result->names());
        self::assertSame([0, 1], array_column($result->terminals, 'id'));
        self::assertSame($result, (new AttributeRule())->rewrite($result));
    }

    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function providerAttributes(): iterable
    {
        yield 'NAME' => ['srs_attributes', 'NAME_SYM', ['NAME_SYM', 'SRS_NAME_STRING']];
        yield 'ORGANIZATION' => ['srs_attributes', 'ORGANIZATION_SYM', ['ORGANIZATION_SYM', 'SRS_NAME_STRING']];
        yield 'DEFINITION' => ['srs_attributes', 'DEFINITION_SYM', ['DEFINITION_SYM', 'SRS_TEXT_STRING']];
        yield 'DESCRIPTION' => ['srs_attributes', 'DESCRIPTION_SYM', ['DESCRIPTION_SYM', 'SRS_TEXT_STRING']];
        yield 'NAME outside a spatial reference system' => ['srs_attributes_other', 'NAME_SYM', ['NAME_SYM', 'TEXT_STRING']];
        yield 'another keyword' => ['srs_attributes', 'IDENTIFIED_SYM', ['IDENTIFIED_SYM', 'TEXT_STRING']];
    }
}
