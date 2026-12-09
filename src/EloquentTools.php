<?php

namespace SabiraKhan\EloquentMcp;

use SabiraKhan\EloquentMcp\Agents\AgentTool;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;
use SabiraKhan\EloquentMcp\Tools\AggregateModel;
use SabiraKhan\EloquentMcp\Tools\DescribeModel;
use SabiraKhan\EloquentMcp\Tools\EloquentTool;
use SabiraKhan\EloquentMcp\Tools\ListModels;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

class EloquentTools
{
    public const TOOLS = [
        ListModels::class,
        DescribeModel::class,
        QueryModel::class,
        AggregateModel::class,
    ];

    private function __construct(private ModelRegistry $registry) {}

    public static function for(array $models, array $settings = []): static
    {
        return new static(ModelRegistry::make($models, $settings));
    }

    public static function fromConfig(): static
    {
        return new static(app(ModelRegistry::class));
    }

    public function forTenant(mixed $tenant): static
    {
        return new static($this->registry->forTenant($tenant));
    }

    public function registry(): ModelRegistry
    {
        return $this->registry;
    }

    public function mcpTools(): array
    {
        return array_map(fn (string $class): EloquentTool => (new $class)->usingRegistry($this->registry), self::TOOLS);
    }

    public function tools(): array
    {
        return array_map(fn (EloquentTool $tool): AgentTool => new AgentTool($tool), $this->mcpTools());
    }
}
