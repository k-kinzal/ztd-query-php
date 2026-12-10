<?php

declare(strict_types=1);

namespace SqlSemantics\Platform\PostgreSql\Contract;

use RuntimeException;
use SqlSemantics\AnalysisException as CoreAnalysisException;

/**
 * Raised when PostgreSQL SQL cannot be parsed or analyzed under the fixed profile.
 *
 * @visibility public
 * @example Constructing an analysis exception
 *     (new \SqlSemantics\Platform\PostgreSql\Contract\AnalysisException('syntax error'))->getMessage() // => 'syntax error'
 */
class AnalysisException extends RuntimeException implements CoreAnalysisException
{
}
