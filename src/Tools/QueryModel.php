<?php

namespace SabiraKhan\EloquentMcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use SabiraKhan\EloquentMcp\Support\ExposedModel;
use SabiraKhan\EloquentMcp\Support\Filters;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;
use SabiraKhan\EloquentMcp\Support\ReadOnlyTransaction;
use SabiraKhan\EloquentMcp\Support\Relations;
use SabiraKhan\EloquentMcp\Support\Scopes;

#[Description('Read rows of an exposed model with filters, the model\'s own query scopes, filters on related rows, relation counts, sorting, a row limit and optional relations. Global scopes such as soft deletes still apply, and hidden columns are never returned.')]
#[IsReadOnly]
#[IsIdempotent]
class QueryModel extends EloquentTool
{
    protected function run(Request $request, ModelRegistry $registry): Response|ResponseFactory
    {
        $model = $registry->find((string) $request->get('model'));

        if ($model === null) {
            return Response::error('Unknown model. Available models: '.implode(', ', $registry->keys()).'.');
        }

        $limit = min(max(1, (int) $request->get('limit', 20)), $registry->maxRows());
        $columns = $request->get('columns') ?: $model->columns();
        $relations = $request->get('with') ?: [];
        $relatedModels = [];
        $counts = [];

        try {
            foreach ($columns as $column) {
                $this->ensureColumn($model, $column);
            }

            $rows = ReadOnlyTransaction::run($model->query()->getConnection(), function () use ($request, $registry, $model, $relations, $limit, &$relatedModels, &$counts) {
                $query = Filters::apply($model->withTrashed($model->query(), $request->get('trashed')), $model, $request->get('where') ?: []);
                $query = Scopes::apply($query, $model, $request->get('scopes') ?: []);
                $query = Relations::filter($query, $model, $registry, $request->get('has') ?: []);
                $counts = Relations::counts($query, $model, $registry, $request->get('with_count') ?: []);

                if ($orderBy = $request->get('order_by')) {
                    if (! in_array($orderBy, $counts, true)) {
                        $this->ensureColumn($model, $orderBy);
                    }

                    $query->orderBy($orderBy, $request->get('direction') === 'desc' ? 'desc' : 'asc');
                }

                $eager = [];

                foreach ($relations as $name) {
                    $relatedModels[$name] = Relations::related($model, $registry, $name, $query->getConnection()->getName());
                    $eager[$name] = fn ($relation) => $relation->limit($registry->maxRows());
                }

                return $query->with($eager)->limit($limit + 1)->get();
            }, $registry->maxExecutionMs());
        } catch (InvalidArgumentException $e) {
            return Response::error($e->getMessage());
        }

        $more = $rows->count() > $limit;

        $data = $rows->take($limit)->map(function (Model $row) use ($model, $columns, $relatedModels, $counts) {
            $values = array_intersect_key($model->serialize($row), array_flip($columns));

            foreach ($counts as $alias) {
                $values[$alias] = (int) $row->getAttribute($alias);
            }

            foreach ($relatedModels as $name => $related) {
                $loaded = $row->getRelation($name);
                $values[$name] = $loaded instanceof Collection
                    ? $loaded->map(fn (Model $item) => $related->serialize($item))->all()
                    : ($loaded ? $related->serialize($loaded) : null);
            }

            return $values;
        })->values()->all();

        return Response::structured([
            'model' => $model->key,
            'count' => count($data),
            'has_more' => $more,
            'rows' => $data,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        $features = $this->features();

        return array_filter([
            'model' => $schema->string()->description('Model name from list-models.')->required(),
            'columns' => $schema->array()->items($schema->string())->description('Columns to return. Defaults to every readable column.'),
            'where' => self::whereSchema($schema)->description('Filters joined with AND. Use "in" and "not_in" with values, "like" with % wildcards.'),
            'scopes' => $features['scopes'] ? self::scopesSchema($schema) : null,
            'has' => $features['relations'] ? self::hasSchema($schema) : null,
            'with_count' => $features['relations'] ? $schema->array()->items($schema->object([
                'relation' => $schema->string()->required(),
                'where' => self::whereSchema($schema, false),
                'scopes' => self::scopesSchema($schema, false),
            ]))->description('Add <relation>_count to each row, counting related rows that match the optional where and scopes. You can order_by it.') : null,
            'order_by' => $schema->string()->description('Column, or a <relation>_count from with_count.'),
            'direction' => $schema->string()->enum(['asc', 'desc'])->default('asc'),
            'limit' => $schema->integer()->min(1)->description('Capped by the server.')->default(20),
            'with' => $features['relations'] ? $schema->array()->items($schema->string())->description('Relations to include, from describe-model.') : null,
            'trashed' => $features['trashed'] ? self::trashedSchema($schema) : null,
        ]);
    }

    public static function whereSchema(JsonSchema $schema, bool $describe = true): mixed
    {
        return $schema->array()->items($schema->object([
            'column' => $schema->string()->required(),
            'operator' => $schema->string()->enum(Filters::OPERATORS)->default('='),
            'value' => $describe ? $schema->union(['string', 'number', 'boolean'])->description('For comparison operators.') : $schema->union(['string', 'number', 'boolean']),
            'values' => $describe ? $schema->array()->description('For in and not_in.') : $schema->array(),
        ]));
    }

    public static function hasSchema(JsonSchema $schema): mixed
    {
        return $schema->array()->items($schema->object([
            'relation' => $schema->string()->required(),
            'where' => self::whereSchema($schema, false),
            'scopes' => self::scopesSchema($schema, false),
            'operator' => $schema->string()->enum(Relations::OPERATORS)->default('>='),
            'count' => $schema->integer()->min(0)->default(1),
        ]))->description('Keep rows by how many related rows match the optional where and scopes, such as customers with an order over 100. Defaults to at least one. Use operator "<" with count 1 for rows with none.');
    }

    public static function scopesSchema(JsonSchema $schema, bool $describe = true): mixed
    {
        $scopes = $schema->array()->items($schema->object([
            'name' => $schema->string()->required(),
            'arguments' => $schema->array()->items($schema->union(['string', 'number', 'boolean'])),
        ]));

        return $describe ? $scopes->description("The model's own query scopes, from describe-model, with arguments in order. Prefer a scope over rebuilding it with where.") : $scopes;
    }

    public static function trashedSchema(JsonSchema $schema): mixed
    {
        return $schema->string()->enum(['with', 'only'])->description('Include soft-deleted rows ("with") or read only them ("only"). Only for models that allow it.');
    }

    private function ensureColumn(ExposedModel $model, mixed $column): void
    {
        if (! is_string($column) || ! $model->hasColumn($column)) {
            throw new InvalidArgumentException("Unknown column [{$column}] on {$model->key}.");
        }
    }
}
