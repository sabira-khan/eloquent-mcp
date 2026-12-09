<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use SabiraKhan\EloquentMcp\EloquentServer;
use SabiraKhan\EloquentMcp\EloquentTools;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Order;
use SabiraKhan\EloquentMcp\Tools\AggregateModel;
use SabiraKhan\EloquentMcp\Tools\DescribeModel;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

class TrashedAndSchemaTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $customer = Customer::create(['name' => 'Amna', 'email' => 'amna@example.com', 'password' => 'x']);
        $customer->orders()->create(['status' => 'paid', 'total' => 10]);
        $customer->orders()->create(['status' => 'paid', 'total' => 20])->delete();
        $customer->orders()->create(['status' => 'paid', 'total' => 40])->delete();
    }

    private function useModels(array $models): void
    {
        config(['eloquent-mcp.models' => $models]);
        $this->app->forgetInstance(ModelRegistry::class);
    }

    public function test_deleted_rows_stay_hidden_by_default(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order'])
            ->assertOk()
            ->assertStructuredContentPath('value', 1);
    }

    public function test_a_model_must_allow_deleted_rows_before_they_can_be_read(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'trashed' => 'with'])
            ->assertHasErrors(['Order does not expose deleted rows.']);
    }

    public function test_deleted_rows_can_be_included_or_read_alone_when_allowed(): void
    {
        $this->useModels([Order::class => ['columns' => ['id', 'status', 'total'], 'trashed' => true]]);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'trashed' => 'with'])
            ->assertOk()
            ->assertStructuredContentPath('value', 3);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total', 'trashed' => 'only'])
            ->assertOk()
            ->assertStructuredContentPath('value', '60.00');

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'trashed' => 'only'])
            ->assertOk()
            ->assertStructuredContentPath('rows.0.total', '20.00');

        EloquentServer::tool(DescribeModel::class, ['model' => 'Order'])
            ->assertOk()
            ->assertSee('trashed');
    }

    public function test_trashed_needs_soft_deletes_on_the_model(): void
    {
        $this->useModels([Customer::class => ['columns' => ['id', 'name'], 'trashed' => true]]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'trashed' => 'with'])
            ->assertHasErrors(['Customer does not expose deleted rows.']);
    }

    public function test_the_schema_leaves_out_features_no_model_uses(): void
    {
        $plain = EloquentTools::for([Order::class => ['columns' => ['id', 'status']]])->mcpTools();
        $query = array_keys($plain[2]->schema(new JsonSchemaTypeFactory));
        $aggregate = array_keys($plain[3]->schema(new JsonSchemaTypeFactory));

        $this->assertSame(['model', 'columns', 'where', 'order_by', 'direction', 'limit'], $query);
        $this->assertSame(['model', 'function', 'column', 'group_by', 'period', 'where'], $aggregate);

        $full = EloquentTools::for([
            Customer::class => ['relations' => ['orders']],
            Order::class => ['scopes' => ['paid'], 'trashed' => true],
        ])->mcpTools();

        $this->assertSame(
            ['model', 'columns', 'where', 'scopes', 'has', 'with_count', 'order_by', 'direction', 'limit', 'with', 'trashed'],
            array_keys($full[2]->schema(new JsonSchemaTypeFactory)),
        );
    }
}
