<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\MySql\Contract;

use RuntimeException;

/**
 * Raised when the MySQL parser rejects the SQL text.
 *
 * @visibility public
 * @example Constructing an analysis exception
 *     (new \SqlSemantics\Platform\MySql\Contract\AnalysisException('syntax error'))->getMessage() // => 'syntax error'
 */
final class AnalysisException extends RuntimeException implements \SqlSemantics\AnalysisException
{
}
