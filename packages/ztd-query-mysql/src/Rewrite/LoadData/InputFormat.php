<?php

declare(strict_types=1);

namespace ZtdQuery\Platform\MySql\Rewrite\LoadData;

/**
 * Validated delimiters, quoting and line prefix from a LOAD DATA statement.
 *
 * @visibility ZtdQuery\Platform\MySql
 */
final class InputFormat
{
    /**
     * Construct a record format from validated single-byte quotes and nonempty delimiters.
     */
    public function __construct(
        /**
         * fieldTerminator configured by LOAD DATA.
         */
        public readonly string $fieldTerminator,
        /**
         * enclosure configured by LOAD DATA.
         */
        public readonly string $enclosure,
        /**
         * escape configured by LOAD DATA.
         */
        public readonly string $escape,
        /**
         * linePrefix configured by LOAD DATA.
         */
        public readonly string $linePrefix,
        /**
         * lineTerminator configured by LOAD DATA.
         */
        public readonly string $lineTerminator,
    ) {
    }
}
