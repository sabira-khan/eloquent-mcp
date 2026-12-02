<?php

namespace SabiraKhan\EloquentMcp\Tests;

use SabiraKhan\EloquentMcp\EloquentServer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tools\AggregateModel;
use SabiraKhan\EloquentMcp\Tools\DescribeModel;
use SabiraKhan\EloquentMcp\Tools\ListModels;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

class ScopesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $amna = Customer::create(['name' => 'Amna', 'email' => 'amna@example.com', 'password' => 'x']);
        $omar = Customer::create(['name' => 'Omar', 'email' => 'omar@example.com', 'password' => 'x']);

        $amna->orders()->create(['status' => 'paid', 'total' => 120.5]);
        $amna->orders()->create(['status' => 'paid', 'total' => 30]);
        $amna->orders()->create(['status' => 'refunded', 'total' => 15]);
        $omar->orders()->create(['status' => 'paid', 'total' => 200]);
        $omar->orders()->create(['status' => 'pending', 'total' => 9.99]);
    }

    public function test_listed_scopes_are_described_with_their_arguments(): void
    {
        EloquentServer::tool(ListModels::class, [])
            ->assertOk()
            ->assertStructuredContentPath('models.0.scopes', ['named'])
            ->assertStructuredContentPath('models.1.scopes', ['paid', 'totalAbove']);

        EloquentServer::tool(DescribeModel::class, ['model' => 'Order'])
            ->assertOk()
            ->assertStructuredContentPath('scopes', [
                ['name' => 'paid', 'description' => 'Orders that have been paid.', 'arguments' => []],
                ['name' => 'totalAbove', 'arguments' => [['name' => 'amount', 'type' => 'float', 'required' => true]]],
            ]);
    }

    public function test_query_model_applies_scopes(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'columns' => ['total'], 'scopes' => [['name' => 'paid']], 'order_by' => 'total'])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['total' => '30.00'], ['total' => '120.50'], ['total' => '200.00']]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'columns' => ['total'], 'scopes' => [['name' => 'paid'], ['name' => 'totalAbove', 'arguments' => [100]]], 'order_by' => 'total'])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['total' => '120.50'], ['total' => '200.00']]);
    }

    public function test_attribute_scopes_work(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'scopes' => [['name' => 'named', 'arguments' => ['Omar']]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Omar']]);
    }

    public function test_aggregate_model_applies_scopes(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total', 'scopes' => [['name' => 'paid']]])
            ->assertOk()
            ->assertStructuredContentPath('value', '350.50');

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'group_by' => 'customer_id', 'scopes' => [['name' => 'paid']]])
            ->assertOk()
            ->assertStructuredContentPath('groups', [['group' => 1, 'value' => 2], ['group' => 2, 'value' => 1]]);
    }

    public function test_unlisted_and_unknown_scopes_are_rejected(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'scopes' => [['name' => 'refunded']]])
            ->assertHasErrors(['Unknown scope [refunded] on Order. Available scopes: paid, totalAbove.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'scopes' => [['name' => 'missing']]])
            ->assertHasErrors(['Unknown scope [missing] on Order. Available scopes: paid, totalAbove.']);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'scopes' => [['name' => 'delete']]])
            ->assertHasErrors(['Unknown scope [delete] on Order. Available scopes: paid, totalAbove.']);
    }

    public function test_scope_arguments_are_checked(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'scopes' => [['name' => 'totalAbove']]])
            ->assertHasErrors(['Scope [totalAbove] on Order takes 1 argument, got 0.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'scopes' => [['name' => 'paid', 'arguments' => [1]]]])
            ->assertHasErrors(['Scope [paid] on Order takes 0 arguments, got 1.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'scopes' => [['name' => 'totalAbove', 'arguments' => ['lots']]]])
            ->assertHasErrors(['Scope [totalAbove] on Order could not use these arguments: it takes float $amount.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'scopes' => 'paid'])
            ->assertHasErrors(['Argument [scopes] must be an array, got string.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'scopes' => [['arguments' => []]]])
            ->assertHasErrors(['Argument [scopes.0.name] is required.']);
    }
}
