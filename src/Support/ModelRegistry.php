<?php

namespace SabiraKhan\EloquentMcp\Support;

use Illuminate\Config\Repository as ArrayRepository;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

class ModelRegistry
{
    private ?array $models = null;

    private mixed $tenant = null;

    public function __construct(private readonly Repository $config)
    {
        $this->tenant = $config->get('eloquent-mcp.tenant');
    }

    public static function make(array $models, array $settings = []): static
    {
        $defaults = require __DIR__.'/../../config/eloquent-mcp.php';

        return new static(new ArrayRepository([
            'eloquent-mcp' => array_merge($defaults, $settings, ['models' => $models]),
        ]));
    }

    public function forTenant(mixed $tenant): static
    {
        $registry = clone $this;
        $registry->tenant = $tenant;
        $registry->models = null;

        return $registry;
    }

    public function tenant(): mixed
    {
        return $this->tenant;
    }

    public function all(): array
    {
        if ($this->models !== null) {
            return $this->models;
        }

        $models = [];

        foreach ($this->config->get('eloquent-mcp.models', []) as $class => $options) {
            if (is_int($class)) {
                [$class, $options] = [$options, []];
            }

            if (! is_string($class) || ! is_a($class, Model::class, true)) {
                throw new InvalidArgumentException("[{$class}] is not an Eloquent model.");
            }

            $key = $options['as'] ?? class_basename($class);

            $models[$key] = new ExposedModel(
                $key,
                $class,
                $options,
                $this->config->get('eloquent-mcp.connection'),
                max(1, (int) $this->config->get('eloquent-mcp.max_string_length', 1000)),
                $this->config->get('eloquent-mcp.columns_default', 'deny') === 'allow',
                $this->tenant,
            );
        }

        return $this->models = $models;
    }

    public function find(string $key): ?ExposedModel
    {
        return $this->all()[$key] ?? null;
    }

    public function forClass(string $class): ?ExposedModel
    {
        foreach ($this->all() as $model) {
            if ($model->class === $class) {
                return $model;
            }
        }

        return null;
    }

    public function keys(): array
    {
        return array_keys($this->all());
    }

    public function maxExecutionMs(): ?int
    {
        $value = $this->config->get('eloquent-mcp.max_execution_ms');

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    public function maxRows(): int
    {
        return max(1, (int) $this->config->get('eloquent-mcp.max_rows', 50));
    }
}
