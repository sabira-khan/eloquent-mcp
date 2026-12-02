<?php

namespace SabiraKhan\EloquentMcp;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Facades\Mcp;
use SabiraKhan\EloquentMcp\Console\InstallCommand;
use SabiraKhan\EloquentMcp\Events\ToolCalled;
use SabiraKhan\EloquentMcp\Listeners\LogToolCall;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;

class EloquentMcpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/eloquent-mcp.php', 'eloquent-mcp');

        $this->app->singleton(ModelRegistry::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/eloquent-mcp.php' => config_path('eloquent-mcp.php'),
        ], 'eloquent-mcp-config');

        if ($this->app->runningInConsole()) {
            $this->commands([InstallCommand::class]);
        }

        $this->app->make(Dispatcher::class)->listen(ToolCalled::class, LogToolCall::class);

        if (config('eloquent-mcp.enabled')) {
            Mcp::local(config('eloquent-mcp.handle'), EloquentServer::class);
        }
    }
}
