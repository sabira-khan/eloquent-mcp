<?php

namespace SabiraKhan\EloquentMcp\Support;

use RuntimeException;

class TenantMissing extends RuntimeException
{
    public function __construct(public readonly string $model)
    {
        parent::__construct("{$model} is scoped to a tenant, but no tenant was set, so nothing was read.");
    }
}
