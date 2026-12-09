<?php

namespace SabiraKhan\EloquentMcp\Support;

use BackedEnum;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

class ExposedModel
{
    private ?array $columns = null;

    private ?array $schema = null;

    public function __construct(
        public readonly string $key,
        public readonly string $class,
        private readonly array $options,
        private readonly ?string $connection,
        private readonly int $maxStringLength,
        private readonly bool $allowColumnsByDefault = false,
        private readonly mixed $tenant = null,
    ) {}

    public function model(): Model
    {
        $model = new $this->class;

        if ($this->connection !== null) {
            $model->setConnection($this->connection);
        }

        return $model;
    }

    public function query(): Builder
    {
        $query = $this->model()->newQuery();
        $column = $this->tenantColumn();

        if ($column === null) {
            return $query;
        }

        if ($this->tenant === null || $this->tenant === '') {
            throw new TenantMissing($this->key);
        }

        return $query->where($query->qualifyColumn($column), $this->tenant);
    }

    public function allowsTrashed(): bool
    {
        return ($this->options['trashed'] ?? false) === true && in_array(SoftDeletes::class, class_uses_recursive($this->class), true);
    }

    public function withTrashed(Builder $query, mixed $mode): Builder
    {
        if ($mode === null || $mode === '') {
            return $query;
        }

        if (! $this->allowsTrashed()) {
            throw new InvalidArgumentException("{$this->key} does not expose deleted rows.");
        }

        return match ($mode) {
            'with' => $query->withTrashed(),
            'only' => $query->onlyTrashed(),
            default => throw new InvalidArgumentException('trashed must be "with" or "only".'),
        };
    }

    public function tenantColumn(): ?string
    {
        $column = $this->options['tenant'] ?? null;

        return is_string($column) && $column !== '' ? $column : null;
    }

    public function description(): ?string
    {
        return $this->options['description'] ?? null;
    }

    public function table(): string
    {
        return $this->model()->getTable();
    }

    public function schema(): array
    {
        if ($this->schema !== null) {
            return $this->schema;
        }

        $model = $this->model();

        return $this->schema = collect(Schema::connection($model->getConnectionName())->getColumns($model->getTable()))
            ->keyBy('name')
            ->all();
    }

    public function columns(): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }

        $model = $this->model();
        $columns = array_keys($this->schema());

        if (isset($this->options['columns'])) {
            $columns = array_values(array_intersect($columns, $this->options['columns']));
        } elseif (! $this->allowColumnsByDefault) {
            $columns = array_values(array_intersect($columns, [$model->getKeyName()]));
        }

        if ($model->getVisible() !== []) {
            $columns = array_values(array_intersect($columns, $model->getVisible()));
        }

        $columns = array_diff($columns, $model->getHidden());

        if (! isset($this->options['columns'])) {
            $columns = array_diff($columns, $this->encryptedColumns($model));
        }

        return $this->columns = array_values($columns);
    }

    private function encryptedColumns(Model $model): array
    {
        return array_keys(array_filter(
            $model->getCasts(),
            fn (mixed $cast) => is_string($cast) && (str_starts_with($cast, 'encrypted') || str_starts_with(class_basename(Str::before($cast, ':')), 'AsEncrypted')),
        ));
    }

    public function decimalScale(string $column): ?int
    {
        $cast = $this->model()->getCasts()[$column] ?? null;

        if (is_string($cast) && preg_match('/^decimal:(\d+)$/', $cast, $matches)) {
            return (int) $matches[1];
        }

        $type = $this->schema()[$column]['type'] ?? '';

        if (preg_match('/^(?:decimal|numeric)\(\d+,\s*(\d+)\)/i', $type, $matches)) {
            return (int) $matches[1];
        }

        return null;
    }

    public function isDateColumn(string $column): bool
    {
        $cast = $this->model()->getCasts()[$column] ?? null;

        if (is_string($cast) && preg_match('/^(date|datetime|immutable_date|immutable_datetime|timestamp)(:|$)/', $cast)) {
            return true;
        }

        $type = strtolower((string) ($this->schema()[$column]['type_name'] ?? ''));

        return str_contains($type, 'date') || str_contains($type, 'time');
    }

    public function hasColumn(string $column): bool
    {
        return in_array($column, $this->columns(), true);
    }

    public function scopes(): array
    {
        $scopes = [];

        foreach ($this->options['scopes'] ?? [] as $name => $description) {
            if (is_int($name)) {
                [$name, $description] = [$description, null];
            }

            $method = $this->scopeMethod((string) $name);

            if ($method === null) {
                continue;
            }

            $scopes[$name] = [
                'description' => is_string($description) ? $description : null,
                'parameters' => array_map(fn (ReflectionParameter $parameter) => [
                    'name' => $parameter->getName(),
                    'type' => $parameter->getType() instanceof ReflectionNamedType ? $parameter->getType()->getName() : null,
                    'required' => ! $parameter->isOptional(),
                    'variadic' => $parameter->isVariadic(),
                ], array_slice($method->getParameters(), 1)),
            ];
        }

        return $scopes;
    }

    private function scopeMethod(string $name): ?ReflectionMethod
    {
        if (method_exists($this->class, 'scope'.ucfirst($name))) {
            return new ReflectionMethod($this->class, 'scope'.ucfirst($name));
        }

        if (method_exists($this->class, $name)) {
            $method = new ReflectionMethod($this->class, $name);

            if (! $method->isPrivate() && $method->getAttributes(Scope::class) !== []) {
                return $method;
            }
        }

        return null;
    }

    public function relationNames(): array
    {
        return array_values(array_filter(
            $this->options['relations'] ?? [],
            fn (string $name) => $this->relation($name) !== null,
        ));
    }

    public function relation(string $name): ?Relation
    {
        if (! in_array($name, $this->options['relations'] ?? [], true) || ! method_exists($this->class, $name)) {
            return null;
        }

        $method = new ReflectionMethod($this->class, $name);

        if (! $method->isPublic() || $method->getNumberOfRequiredParameters() > 0) {
            return null;
        }

        $type = $method->getReturnType();

        if ($type instanceof ReflectionNamedType && ! is_a($type->getName(), Relation::class, true)) {
            return null;
        }

        $relation = $this->model()->{$name}();

        return $relation instanceof Relation ? $relation : null;
    }

    public function serialize(Model $model): array
    {
        $attributes = Arr::only($model->attributesToArray(), $this->columns());

        return array_map(fn ($value) => $this->clean($value), $attributes);
    }

    private function clean(mixed $value): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if (is_string($value) && mb_strlen($value) > $this->maxStringLength) {
            return Str::limit($value, $this->maxStringLength);
        }

        if (is_array($value)) {
            return array_map(fn ($item) => $this->clean($item), $value);
        }

        return $value;
    }
}
