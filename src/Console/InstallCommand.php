<?php

namespace SabiraKhan\EloquentMcp\Console;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;

class InstallCommand extends Command
{
    protected $signature = 'eloquent-mcp:install
        {--path= : Directory to scan for models, defaults to app/Models}
        {--namespace= : Namespace of that directory, defaults to App\\Models}
        {--force : Overwrite an existing config/eloquent-mcp.php}';

    protected $description = 'Find your Eloquent models and write config/eloquent-mcp.php with their safe columns, relations and scopes';

    private const SENSITIVE = '/(password|passwd|secret|token|api_?key|remember|two_factor|2fa|otp|ssn|iban|card_?number|cvv|pin_code)/i';

    public function handle(Filesystem $files): int
    {
        $target = config_path('eloquent-mcp.php');

        if ($files->exists($target) && ! $this->option('force') && ! $this->confirm('config/eloquent-mcp.php already exists. Overwrite it?')) {
            $this->components->warn('Nothing was written. Run with --force to overwrite.');

            return self::FAILURE;
        }

        $path = $this->option('path') ?: app_path('Models');
        $namespace = trim($this->option('namespace') ?: 'App\\Models', '\\');
        $classes = $this->discover($files, $path, $namespace);

        if ($classes === []) {
            $this->components->error("No Eloquent models found in {$path}.");

            return self::FAILURE;
        }

        $models = [];

        foreach ($classes as $class) {
            $columns = $this->columns($class);

            if ($columns === null) {
                $this->components->warn("Skipped {$class}: its table could not be read.");

                continue;
            }

            $models[$class] = $columns;
        }

        $rows = [];

        foreach ($models as $class => $columns) {
            $models[$class] = [
                'columns' => $columns['allowed'],
                'relations' => $this->relations($class, array_keys($models)),
                'scopes' => $this->scopes($class),
            ];

            $rows[] = [class_basename($class), implode(', ', $columns['allowed']), implode(', ', $columns['excluded']) ?: '-'];
        }

        $stub = $files->get(__DIR__.'/../../config/eloquent-mcp.php');
        $files->put($target, str_replace("    'models' => [],", $this->export($models), $stub));

        $this->components->info('Wrote config/eloquent-mcp.php with '.count($models).' '.Str::plural('model', count($models)).'.');
        $this->table(['Model', 'Columns exposed', 'Left out'], $rows);
        $this->line('Review the file, remove anything the agent should not read, then connect your client:');
        $this->line('  claude mcp add eloquent -- php artisan mcp:start '.config('eloquent-mcp.handle', 'eloquent'));

        return self::SUCCESS;
    }

    private function discover(Filesystem $files, string $path, string $namespace): array
    {
        if (! $files->isDirectory($path)) {
            return [];
        }

        $classes = [];

        foreach ($files->allFiles($path) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $relative = str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            $class = $namespace.'\\'.$relative;

            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $classes[] = $class;
            }
        }

        sort($classes);

        return $classes;
    }

    private function columns(string $class): ?array
    {
        $model = new $class;

        try {
            $columns = array_column(Schema::connection($model->getConnectionName())->getColumns($model->getTable()), 'name');
        } catch (Throwable) {
            return null;
        }

        if ($columns === []) {
            return null;
        }

        $casts = $model->getCasts();
        $allowed = [];
        $excluded = [];

        foreach ($columns as $column) {
            $cast = is_string($casts[$column] ?? null) ? $casts[$column] : '';
            $encrypted = str_starts_with($cast, 'encrypted') || str_starts_with(class_basename(Str::before($cast, ':')), 'AsEncrypted');
            $notVisible = $model->getVisible() !== [] && ! in_array($column, $model->getVisible(), true);

            if (in_array($column, $model->getHidden(), true) || $encrypted || $notVisible || preg_match(self::SENSITIVE, $column)) {
                $excluded[] = $column;
            } else {
                $allowed[] = $column;
            }
        }

        return ['allowed' => $allowed, 'excluded' => $excluded];
    }

    private function relations(string $class, array $exposed): array
    {
        $relations = [];

        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $type = $method->getReturnType();

            if ($method->class !== $class
                || $method->isStatic()
                || $method->getNumberOfRequiredParameters() > 0
                || ! $type instanceof ReflectionNamedType
                || ! is_a($type->getName(), Relation::class, true)
                || is_a($type->getName(), MorphTo::class, true)) {
                continue;
            }

            try {
                $related = (new $class)->{$method->getName()}()->getRelated()::class;
            } catch (Throwable) {
                continue;
            }

            if (in_array($related, $exposed, true)) {
                $relations[] = $method->getName();
            }
        }

        sort($relations);

        return $relations;
    }

    private function scopes(string $class): array
    {
        $scopes = [];

        foreach ((new ReflectionClass($class))->getMethods() as $method) {
            if ($method->class !== $class || $method->isStatic() || $method->isPrivate()) {
                continue;
            }

            if (str_starts_with($method->getName(), 'scope') && strlen($method->getName()) > 5 && $method->isPublic()) {
                $scopes[] = lcfirst(substr($method->getName(), 5));
            } elseif ($method->getAttributes(Scope::class) !== []) {
                $scopes[] = $method->getName();
            }
        }

        sort($scopes);

        return $scopes;
    }

    private function export(array $models): string
    {
        $lines = ["    'models' => ["];

        foreach ($models as $class => $options) {
            $lines[] = "        {$class}::class => [";

            foreach ($options as $key => $values) {
                if ($values !== []) {
                    $lines[] = "            '{$key}' => [".implode(', ', array_map(fn (string $value) => var_export($value, true), $values)).'],';
                }
            }

            $lines[] = '        ],';
        }

        $lines[] = '    ],';

        return implode("\n", $lines);
    }
}
