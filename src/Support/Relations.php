<?php

namespace SabiraKhan\EloquentMcp\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use InvalidArgumentException;

class Relations
{
    public const OPERATORS = ['>=', '>', '=', '<', '<='];

    public static function related(ExposedModel $model, ModelRegistry $registry, mixed $name, ?string $connection): ExposedModel
    {
        $relation = is_string($name) ? $model->relation($name) : null;
        $related = $relation && ! $relation instanceof MorphTo ? $registry->forClass($relation->getRelated()::class) : null;

        if ($related === null) {
            $names = $model->relationNames();

            throw new InvalidArgumentException("Unknown relation [{$name}] on {$model->key}.".($names === [] ? ' This model exposes no relations.' : ' Available relations: '.implode(', ', $names).'.'));
        }

        $relatedConnection = $relation->getQuery()->getConnection()->getName();

        if ($relatedConnection !== $connection) {
            throw new InvalidArgumentException("Relation [{$name}] on {$model->key} reads from the [{$relatedConnection}] connection instead of [{$connection}].");
        }

        return $related;
    }

    public static function filter(Builder $query, ExposedModel $model, ModelRegistry $registry, array $filters): Builder
    {
        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                throw new InvalidArgumentException('Each relation filter must be an object with a relation.');
            }

            $name = $filter['relation'] ?? null;
            $related = self::related($model, $registry, $name, $query->getConnection()->getName());
            $operator = $filter['operator'] ?? '>=';
            $count = $filter['count'] ?? 1;

            if (! in_array($operator, self::OPERATORS, true)) {
                throw new InvalidArgumentException("Unsupported count operator [{$operator}]. Use one of: ".implode(', ', self::OPERATORS).'.');
            }

            if (! is_numeric($count) || (int) $count != $count || (int) $count < 0) {
                throw new InvalidArgumentException('The count of a relation filter must be a whole number of 0 or more.');
            }

            $query->whereHas($name, fn (Builder $relatedQuery) => self::constrain($relatedQuery, $related, $filter), $operator, (int) $count);
        }

        return $query;
    }

    public static function counts(Builder $query, ExposedModel $model, ModelRegistry $registry, array $counts): array
    {
        $aliases = [];

        foreach ($counts as $count) {
            if (! is_array($count)) {
                throw new InvalidArgumentException('Each relation count must be an object with a relation.');
            }

            $name = $count['relation'] ?? null;
            $related = self::related($model, $registry, $name, $query->getConnection()->getName());
            $alias = "{$name}_count";

            if (in_array($alias, $aliases, true)) {
                throw new InvalidArgumentException("Relation [{$name}] is counted more than once.");
            }

            $query->withCount(["{$name} as {$alias}" => fn (Builder $relatedQuery) => self::constrain($relatedQuery, $related, $count)]);
            $aliases[] = $alias;
        }

        return $aliases;
    }

    private static function constrain(Builder $query, ExposedModel $related, array $options): void
    {
        Filters::apply($query, $related, $options['where'] ?? []);
        Scopes::apply($query, $related, $options['scopes'] ?? []);
    }
}
