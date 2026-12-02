<?php

namespace SabiraKhan\EloquentMcp\Support;

class Arguments
{
    public static function check(array $schema, array $arguments): ?string
    {
        foreach ($schema['required'] ?? [] as $name) {
            if (($arguments[$name] ?? null) === null) {
                return "Argument [{$name}] is required.";
            }
        }

        foreach ($schema['properties'] ?? [] as $name => $property) {
            if (($arguments[$name] ?? null) === null) {
                continue;
            }

            if ($error = self::value($name, $property, $arguments[$name])) {
                return $error;
            }
        }

        return null;
    }

    private static function value(string $path, array $property, mixed $value): ?string
    {
        $types = (array) ($property['type'] ?? []);

        if ($types !== [] && ! self::matchesAny($types, $value)) {
            return "Argument [{$path}] must be ".self::describe($types).', got '.self::typeOf($value).'.';
        }

        if (isset($property['enum']) && ! in_array($value, $property['enum'], true)) {
            return "Argument [{$path}] must be one of: ".implode(', ', $property['enum']).'.';
        }

        if (isset($property['minimum']) && is_numeric($value) && $value < $property['minimum']) {
            return "Argument [{$path}] must be at least {$property['minimum']}.";
        }

        if (isset($property['items']) && is_array($value)) {
            foreach ($value as $index => $item) {
                if ($error = self::value("{$path}.{$index}", $property['items'], $item)) {
                    return $error;
                }
            }
        }

        if (in_array('object', $types, true) && is_array($value)) {
            foreach ($property['required'] ?? [] as $name) {
                if (($value[$name] ?? null) === null) {
                    return "Argument [{$path}.{$name}] is required.";
                }
            }

            foreach ($property['properties'] ?? [] as $name => $child) {
                if (($value[$name] ?? null) !== null && ($error = self::value("{$path}.{$name}", $child, $value[$name]))) {
                    return $error;
                }
            }
        }

        return null;
    }

    private static function matchesAny(array $types, mixed $value): bool
    {
        foreach ($types as $type) {
            $matches = match ($type) {
                'string' => is_string($value),
                'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
                'number' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value)),
                'boolean' => is_bool($value),
                'array' => is_array($value) && array_is_list($value),
                'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
                'null' => $value === null,
                default => true,
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    private static function describe(array $types): string
    {
        $names = array_map(fn (string $type) => match ($type) {
            'integer' => 'an integer',
            'array' => 'an array',
            'object' => 'an object',
            default => "a {$type}",
        }, $types);

        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' or '.$last;
    }

    private static function typeOf(mixed $value): string
    {
        return match (true) {
            is_string($value) => 'string',
            is_int($value) => 'integer',
            is_float($value) => 'number',
            is_bool($value) => 'boolean',
            is_array($value) && array_is_list($value) && $value !== [] => 'array',
            is_array($value) => 'object',
            default => get_debug_type($value),
        };
    }
}
