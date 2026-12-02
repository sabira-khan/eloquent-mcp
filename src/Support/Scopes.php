<?php

namespace SabiraKhan\EloquentMcp\Support;

use ArgumentCountError;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use TypeError;

class Scopes
{
    public static function apply(Builder $query, ExposedModel $model, array $scopes): Builder
    {
        $available = $model->scopes();

        foreach ($scopes as $scope) {
            $name = is_array($scope) ? ($scope['name'] ?? null) : $scope;
            $arguments = is_array($scope) ? ($scope['arguments'] ?? []) : [];

            if (! is_string($name) || ! isset($available[$name])) {
                $names = array_keys($available);

                throw new InvalidArgumentException("Unknown scope [{$name}] on {$model->key}.".($names === [] ? ' This model exposes no scopes.' : ' Available scopes: '.implode(', ', $names).'.'));
            }

            if (! is_array($arguments) || ! array_is_list($arguments)) {
                throw new InvalidArgumentException("The arguments of scope [{$name}] must be an array.");
            }

            foreach ($arguments as $argument) {
                if (! is_scalar($argument) && $argument !== null) {
                    throw new InvalidArgumentException("The arguments of scope [{$name}] must be strings, numbers, booleans or null.");
                }
            }

            $parameters = $available[$name]['parameters'];
            $required = count(array_filter($parameters, fn (array $parameter) => $parameter['required']));
            $variadic = $parameters !== [] && $parameters[array_key_last($parameters)]['variadic'];

            if (count($arguments) < $required || (! $variadic && count($arguments) > count($parameters))) {
                $expected = $required === count($parameters) || $variadic ? (string) $required : "{$required} to ".count($parameters);

                throw new InvalidArgumentException("Scope [{$name}] on {$model->key} takes {$expected} ".($expected === '1' ? 'argument' : 'arguments').', got '.count($arguments).'.');
            }

            try {
                $query = $query->scopes([$name => $arguments]);
            } catch (TypeError|ArgumentCountError $e) {
                throw new InvalidArgumentException("Scope [{$name}] on {$model->key} could not use these arguments: ".self::describe($parameters).'.');
            }
        }

        return $query;
    }

    private static function describe(array $parameters): string
    {
        if ($parameters === []) {
            return 'it takes none';
        }

        return 'it takes '.implode(', ', array_map(
            fn (array $parameter) => ($parameter['type'] ? $parameter['type'].' ' : '').'$'.$parameter['name'].($parameter['required'] ? '' : ' (optional)'),
            $parameters,
        ));
    }
}
