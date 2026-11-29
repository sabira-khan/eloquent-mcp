<?php

namespace SabiraKhan\EloquentMcp\Listeners;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Log\LogManager;
use SabiraKhan\EloquentMcp\Events\ToolCalled;

class LogToolCall
{
    public function __construct(
        private readonly Repository $config,
        private readonly LogManager $log,
    ) {}

    public function handle(ToolCalled $event): void
    {
        $channel = $this->config->get('eloquent-mcp.log_channel');

        if (! is_string($channel) || $channel === '') {
            return;
        }

        $this->log->channel($channel)->info("eloquent-mcp {$event->tool}", $event->toArray());
    }
}
