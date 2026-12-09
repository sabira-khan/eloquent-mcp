<?php

namespace SabiraKhan\EloquentMcp\Agents;

use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Request as McpRequest;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;
use SabiraKhan\EloquentMcp\Tools\EloquentTool;

class AgentTool implements Tool
{
    public function __construct(public readonly EloquentTool $tool) {}

    public function name(): string
    {
        return str_replace('-', '_', $this->tool->name());
    }

    public function description(): string
    {
        return $this->tool->description();
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->tool->schema($schema);
    }

    public function handle(Request $request): string
    {
        $container = Container::getInstance();

        $response = $this->tool->handle(
            new McpRequest($request->toArray()),
            $container->make(ModelRegistry::class),
            $container->make(Dispatcher::class),
        );

        return $this->text($response);
    }

    private function text(Response|ResponseFactory $response): string
    {
        $responses = $response instanceof ResponseFactory ? $response->responses() : collect([$response]);
        $error = $responses->first(fn (Response $item) => $item->isError());

        if ($error !== null) {
            return 'Error: '.$error->content();
        }

        $structured = $response instanceof ResponseFactory ? $response->getStructuredContent() : null;

        if (is_array($structured) && $structured !== []) {
            return json_encode($structured, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        }

        return (string) $responses->map(fn (Response $item) => (string) $item->content())->implode("\n");
    }
}
