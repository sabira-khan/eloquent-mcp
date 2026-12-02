<?php

namespace SabiraKhan\EloquentMcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;
use SabiraKhan\EloquentMcp\Tools\AggregateModel;
use SabiraKhan\EloquentMcp\Tools\DescribeModel;
use SabiraKhan\EloquentMcp\Tools\ListModels;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

#[Name('Eloquent')]
#[Version('0.1.0')]
#[Instructions('Read-only access to this Laravel application\'s data through its Eloquent models. Start with list-models, use describe-model to learn columns, relations and scopes, prefer aggregate-model for totals and counts, and use query-model to read rows. When a model has a scope for what you are filtering on, such as paid orders, use the scope instead of rebuilding it with where filters, because the scope is how the application itself defines it.')]
class EloquentServer extends Server
{
    protected array $capabilities = [
        self::CAPABILITY_TOOLS => [
            'listChanged' => false,
        ],
    ];

    protected array $tools = [
        ListModels::class,
        DescribeModel::class,
        QueryModel::class,
        AggregateModel::class,
    ];
}
