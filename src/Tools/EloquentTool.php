<?php

namespace SabiraKhan\EloquentMcp\Tools;

use Illuminate\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use SabiraKhan\EloquentMcp\Support\Arguments;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;

abstract class EloquentTool extends Tool
{
    public function handle(Request $request, ModelRegistry $registry): Response|ResponseFactory
    {
        $error = Arguments::check(JsonSchema::object($this->schema(...))->toArray(), $request->all());

        if ($error !== null) {
            return Response::error($error);
        }

        return $this->run($request, $registry);
    }

    abstract protected function run(Request $request, ModelRegistry $registry): Response|ResponseFactory;
}
