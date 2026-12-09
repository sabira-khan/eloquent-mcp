<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\Support\Facades\Event;
use SabiraKhan\EloquentMcp\EloquentServer;
use SabiraKhan\EloquentMcp\Events\ToolCalled;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Order;
use SabiraKhan\EloquentMcp\Tools\AggregateModel;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

class TenantTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['eloquent-mcp.models' => [
            Customer::class => ['columns' => ['id', 'name']],
            Order::class => ['columns' => ['id', 'team_id', 'status', 'total'], 'tenant' => 'team_id'],
        ]]);

        $customer = Customer::create(['name' => 'Amna', 'email' => 'amna@example.com', 'password' => 'x']);
        $customer->orders()->create(['team_id' => 1, 'status' => 'paid', 'total' => 10]);
        $customer->orders()->create(['team_id' => 1, 'status' => 'paid', 'total' => 20]);
        $customer->orders()->create(['team_id' => 2, 'status' => 'paid', 'total' => 500]);
        $customer->orders()->create(['status' => 'paid', 'total' => 7]);
    }

    private function useTenant(mixed $tenant): void
    {
        config(['eloquent-mcp.tenant' => $tenant]);
        $this->app->forgetInstance(ModelRegistry::class);
    }

    public function test_a_tenant_model_reads_nothing_when_no_tenant_is_set(): void
    {
        $this->useTenant(null);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order'])
            ->assertHasErrors(['Order is scoped to a tenant, but no tenant was set, so nothing was read.']);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total'])
            ->assertHasErrors(['no tenant was set']);
    }

    public function test_an_empty_tenant_counts_as_missing(): void
    {
        $this->useTenant('');

        EloquentServer::tool(QueryModel::class, ['model' => 'Order'])->assertHasErrors(['no tenant was set']);
    }

    public function test_only_the_tenants_rows_are_read(): void
    {
        $this->useTenant(1);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total'])
            ->assertOk()
            ->assertStructuredContentPath('value', '30.00');

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'where' => [['column' => 'team_id', 'value' => 2]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', []);
    }

    public function test_models_without_a_tenant_column_are_not_scoped(): void
    {
        $this->useTenant(null);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer'])
            ->assertOk()
            ->assertStructuredContentPath('rows.0.name', 'Amna');
    }

    public function test_the_tenant_is_recorded_on_the_audit_event(): void
    {
        Event::fake([ToolCalled::class]);
        $this->useTenant(2);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order'])->assertOk();

        $this->assertSame(2, Event::dispatched(ToolCalled::class)->first()[0]->tenant);
    }
}
