<?php

namespace SabiraKhan\EloquentMcp\Tools;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use SabiraKhan\EloquentMcp\Events\ToolCalled;
use SabiraKhan\EloquentMcp\Support\Arguments;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;
use SabiraKhan\EloquentMcp\Support\QueryTimedOut;
use SabiraKhan\EloquentMcp\Support\TenantMissing;

abstract class EloquentTool extends Tool
{
    private ?ModelRegistry $registry = null;

    public function usingRegistry(ModelRegistry $registry): static
    {
        $this->registry = $registry;

        return $this;
    }

    public function handle(Request $request, ModelRegistry $registry, Dispatcher $events): Response|ResponseFactory
    {
        $registry = $this->registry ?? $registry;
        $started = hrtime(true);
        $response = null;

        try {
            $error = Arguments::check(JsonSchema::object($this->schema(...))->toArray(), $request->all());

            return $response = $error === null ? $this->run($request, $registry) : Response::error($error);
        } catch (QueryTimedOut|TenantMissing $e) {
            return $response = Response::error($e->getMessage());
        } finally {
            $events->dispatch(new ToolCalled(
                tool: $this->name(),
                model: is_string($request->get('model')) ? $request->get('model') : null,
                arguments: $request->all(),
                rowCount: $this->rowCount($response),
                durationMs: (int) round((hrtime(true) - $started) / 1_000_000),
                errored: $response === null || $this->isError($response),
                tenant: $registry->tenant(),
            ));
        }
    }

    protected function features(): array
    {
        $models = ($this->registry ?? Container::getInstance()->make(ModelRegistry::class))->all();

        return [
            'scopes' => collect($models)->contains(fn ($model) => $model->scopes() !== []),
            'relations' => collect($models)->contains(fn ($model) => $model->relationNames() !== []),
            'trashed' => collect($models)->contains(fn ($model) => $model->allowsTrashed()),
        ];
    }

    abstract protected function run(Request $request, ModelRegistry $registry): Response|ResponseFactory;

    private function isError(Response|ResponseFactory $response): bool
    {
        $responses = $response instanceof ResponseFactory ? $response->responses() : collect([$response]);

        return $responses->contains(fn (Response $item) => $item->isError());
    }

    private function rowCount(Response|ResponseFactory|null $response): ?int
    {
        $content = $response instanceof ResponseFactory ? $response->getStructuredContent() : null;

        foreach (['rows', 'groups', 'models'] as $key) {
            if (isset($content[$key]) && is_array($content[$key])) {
                return count($content[$key]);
            }
        }

        return is_array($content) && array_key_exists('value', $content) ? 1 : null;
    }
}
