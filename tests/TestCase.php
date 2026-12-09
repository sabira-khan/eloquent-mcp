<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Server\McpServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use SabiraKhan\EloquentMcp\EloquentMcpServiceProvider;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Order;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [McpServiceProvider::class, EloquentMcpServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('eloquent-mcp.max_rows', 3);
        $app['config']->set('eloquent-mcp.columns_default', 'allow');
        $app['config']->set('eloquent-mcp.models', [
            Customer::class => [
                'description' => 'People who place orders.',
                'relations' => ['orders', 'secrets'],
                'scopes' => ['named'],
            ],
            Order::class => [
                'columns' => ['id', 'customer_id', 'status', 'total', 'fee', 'meta', 'notes', 'card_token', 'created_at'],
                'relations' => ['customer'],
                'scopes' => ['paid' => 'Orders that have been paid.', 'totalAbove', 'missing'],
            ],
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->createTables();
    }

    protected function createTables(?string $connection = null): void
    {
        $schema = Schema::connection($connection);

        $schema->create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->text('phone')->nullable();
            $table->timestamps();
        });

        $schema->create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id');
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('status');
            $table->decimal('total', 10, 2);
            $table->decimal('fee', 13, 3)->nullable();
            $table->json('meta')->nullable();
            $table->text('notes')->nullable();
            $table->string('card_token')->nullable();
            $table->string('internal_ref')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $schema->create('secrets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id');
            $table->string('value');
            $table->timestamps();
        });
    }
}
