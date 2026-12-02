<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\Testing\PendingCommand;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Order;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Secret;

class InstallCommandTest extends TestCase
{
    private string $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = config_path('eloquent-mcp.php');
        @unlink($this->config);
    }

    protected function tearDown(): void
    {
        @unlink($this->config);

        parent::tearDown();
    }

    private function install(array $options = []): PendingCommand
    {
        return $this->artisan('eloquent-mcp:install', [
            '--path' => __DIR__.'/Fixtures',
            '--namespace' => 'SabiraKhan\\EloquentMcp\\Tests\\Fixtures',
            ...$options,
        ]);
    }

    public function test_it_writes_safe_columns_relations_and_scopes(): void
    {
        $this->install()
            ->expectsOutputToContain('Wrote config/eloquent-mcp.php with 3 models.')
            ->expectsOutputToContain('Skipped SabiraKhan\\EloquentMcp\\Tests\\Fixtures\\Note: its table could not be read.')
            ->assertSuccessful();

        $config = require $this->config;

        $this->assertSame([Customer::class, Order::class, Secret::class], array_keys($config['models']));

        $this->assertSame([
            'columns' => ['id', 'name', 'email', 'created_at', 'updated_at'],
            'relations' => ['orders', 'secrets'],
            'scopes' => ['named'],
        ], $config['models'][Customer::class]);

        $order = $config['models'][Order::class];
        $this->assertNotContains('card_token', $order['columns']);
        $this->assertContains('status', $order['columns']);
        $this->assertContains('total', $order['columns']);
        $this->assertSame(['customer'], $order['relations']);
        $this->assertSame(['paid', 'refunded', 'totalAbove'], $order['scopes']);

        $this->assertSame('deny', $config['columns_default']);
        $this->assertSame(50, $config['max_rows']);
    }

    public function test_sensitive_column_names_are_left_out(): void
    {
        $this->install()->assertSuccessful();

        $config = require $this->config;

        foreach ($config['models'] as $options) {
            foreach ($options['columns'] as $column) {
                $this->assertDoesNotMatchRegularExpression('/password|token|secret/i', $column);
            }
        }

        $this->assertArrayNotHasKey('relations', $config['models'][Secret::class]);
    }

    public function test_an_existing_config_is_kept_unless_forced(): void
    {
        file_put_contents($this->config, "<?php return ['models' => []];");

        $this->install()
            ->expectsConfirmation('config/eloquent-mcp.php already exists. Overwrite it?', 'no')
            ->assertFailed();

        $this->assertSame("<?php return ['models' => []];", file_get_contents($this->config));

        $this->install(['--force' => true])->assertSuccessful();

        $this->assertArrayHasKey(Customer::class, (require $this->config)['models']);
    }

    public function test_it_fails_when_no_models_are_found(): void
    {
        $this->artisan('eloquent-mcp:install', ['--path' => __DIR__.'/missing'])
            ->expectsOutputToContain('No Eloquent models found')
            ->assertFailed();

        $this->assertFileDoesNotExist($this->config);
    }
}
