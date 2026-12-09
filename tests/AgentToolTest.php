<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Laravel\Ai\AiServiceProvider;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Tools\Request;
use Laravel\Mcp\Server\McpServiceProvider;
use SabiraKhan\EloquentMcp\Agents\AgentTool;
use SabiraKhan\EloquentMcp\EloquentMcpServiceProvider;
use SabiraKhan\EloquentMcp\EloquentTools;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Order;
use SabiraKhan\EloquentMcp\Tests\Fixtures\ShopAgent;

class AgentToolTest extends TestCase
{
    protected function setUp(): void
    {
        if (! interface_exists(Tool::class)) {
            $this->markTestSkipped('laravel/ai is not installed.');
        }

        parent::setUp();

        $customer = Customer::create(['name' => 'Amna', 'email' => 'amna@example.com', 'password' => 'hashed-1']);
        $customer->orders()->create(['team_id' => 1, 'status' => 'paid', 'total' => 10, 'card_token' => 'tok_1']);
        $customer->orders()->create(['team_id' => 1, 'status' => 'pending', 'total' => 20]);
        $customer->orders()->create(['team_id' => 2, 'status' => 'paid', 'total' => 500]);
    }

    protected function getPackageProviders($app): array
    {
        return [McpServiceProvider::class, AiServiceProvider::class, EloquentMcpServiceProvider::class];
    }

    private function toolkit(): EloquentTools
    {
        return EloquentTools::for([
            Order::class => ['columns' => ['id', 'status', 'total'], 'tenant' => 'team_id', 'scopes' => ['paid']],
        ]);
    }

    private function tool(array $tools, string $name): AgentTool
    {
        return collect($tools)->first(fn (AgentTool $tool) => $tool->name() === $name);
    }

    public function test_it_builds_laravel_ai_tools_with_underscored_names(): void
    {
        $tools = $this->toolkit()->forTenant(1)->tools();

        $this->assertContainsOnlyInstancesOf(Tool::class, $tools);
        $this->assertSame(['list_models', 'describe_model', 'query_model', 'aggregate_model'], array_map(fn (AgentTool $tool) => $tool->name(), $tools));
        $this->assertNotSame('', $tools[2]->description());
        $this->assertArrayHasKey('model', $tools[2]->schema(new JsonSchemaTypeFactory));
    }

    public function test_the_toolkit_uses_its_own_models_instead_of_the_config(): void
    {
        $output = json_decode($this->tool($this->toolkit()->forTenant(1)->tools(), 'list_models')->handle(new Request), true);

        $this->assertSame(['Order'], array_column($output['models'], 'model'));
    }

    public function test_queries_only_read_the_tenants_rows_and_listed_columns(): void
    {
        $output = $this->tool($this->toolkit()->forTenant(1)->tools(), 'query_model')->handle(new Request(['model' => 'Order']));
        $rows = json_decode($output, true)['rows'];

        $this->assertCount(2, $rows);
        $this->assertSame(['id', 'status', 'total'], array_keys($rows[0]));
        $this->assertStringNotContainsString('tok_1', $output);
        $this->assertStringNotContainsString('500', $output);
    }

    public function test_a_toolkit_without_a_tenant_reads_nothing(): void
    {
        $output = $this->tool($this->toolkit()->tools(), 'aggregate_model')->handle(new Request(['model' => 'Order', 'function' => 'count']));

        $this->assertStringStartsWith('Error: Order is scoped to a tenant', $output);
    }

    public function test_errors_are_returned_as_text(): void
    {
        $output = $this->tool($this->toolkit()->forTenant(1)->tools(), 'query_model')->handle(new Request(['model' => 'Order', 'columns' => ['card_token']]));

        $this->assertSame('Error: Unknown column [card_token] on Order.', $output);
    }

    public function test_an_agent_runs_the_tools_in_its_tool_loop(): void
    {
        ShopAgent::fake([
            new ToolCall('call_1', 'aggregate_model', ['model' => 'Order', 'function' => 'sum', 'column' => 'total', 'scopes' => [['name' => 'paid']]]),
            'Paid orders total 10.',
        ]);

        $response = (new ShopAgent($this->toolkit()->forTenant(1)->tools()))->prompt('How much did paid orders bring in?');

        $this->assertSame('Paid orders total 10.', $response->text);
        $this->assertCount(1, $response->toolResults);
        $this->assertSame('aggregate_model', $response->toolResults[0]->name);
        $this->assertSame('10.00', json_decode($response->toolResults[0]->result, true)['value']);
    }

    public function test_the_mcp_tools_also_run_inside_an_agent_with_the_toolkits_scope(): void
    {
        ShopAgent::fake([
            new ToolCall('call_1', 'query-model', ['model' => 'Order']),
            'Done.',
        ]);

        $response = (new ShopAgent($this->toolkit()->forTenant(2)->mcpTools()))->prompt('List the orders.');
        $rows = json_decode($response->toolResults[0]->result, true)['rows'];

        $this->assertCount(1, $rows);
        $this->assertSame('500.00', $rows[0]['total']);
    }
}
