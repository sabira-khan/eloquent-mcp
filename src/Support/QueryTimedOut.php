<?php

namespace SabiraKhan\EloquentMcp\Support;

use RuntimeException;
use Throwable;

class QueryTimedOut extends RuntimeException
{
    public function __construct(public readonly int $limitMs, ?Throwable $previous = null)
    {
        parent::__construct("The query took too long and was stopped after {$limitMs} ms. Add filters or ask for fewer rows.", 0, $previous);
    }
}
