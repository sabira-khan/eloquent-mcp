<?php

namespace SabiraKhan\EloquentMcp\Events;

class ToolCalled
{
    public function __construct(
        public readonly string $tool,
        public readonly ?string $model,
        public readonly array $arguments,
        public readonly ?int $rowCount,
        public readonly int $durationMs,
        public readonly bool $errored,
    ) {}

    public function toArray(): array
    {
        return [
            'tool' => $this->tool,
            'model' => $this->model,
            'arguments' => $this->arguments,
            'row_count' => $this->rowCount,
            'duration_ms' => $this->durationMs,
            'errored' => $this->errored,
        ];
    }
}
