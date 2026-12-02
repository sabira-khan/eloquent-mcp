<?php

namespace SabiraKhan\EloquentMcp\Tests;

use SabiraKhan\EloquentMcp\EloquentServer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Order;
use SabiraKhan\EloquentMcp\Tools\AggregateModel;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

class RelationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $amna = Customer::create(['name' => 'Amna', 'email' => 'amna@example.com', 'password' => 'x']);
        $omar = Customer::create(['name' => 'Omar', 'email' => 'omar@example.com', 'password' => 'x']);
        Customer::create(['name' => 'Sara', 'email' => 'sara@example.com', 'password' => 'x', 'phone' => '+96500000000']);

        $amna->orders()->create(['status' => 'paid', 'total' => 120.5]);
        $amna->orders()->create(['status' => 'paid', 'total' => 30]);
        $amna->orders()->create(['status' => 'refunded', 'total' => 15]);
        $omar->orders()->create(['status' => 'pending', 'total' => 200]);
        $omar->orders()->create(['status' => 'paid', 'total' => 9.99])->delete();
    }

    public function test_has_keeps_rows_with_at_least_one_related_row(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'has' => [['relation' => 'orders']]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Amna'], ['name' => 'Omar']]);
    }

    public function test_has_filters_and_scopes_apply_to_the_related_rows(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'has' => [['relation' => 'orders', 'where' => [['column' => 'total', 'operator' => '>', 'value' => 100]]]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Amna'], ['name' => 'Omar']]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'has' => [['relation' => 'orders', 'scopes' => [['name' => 'paid'], ['name' => 'totalAbove', 'arguments' => [100]]]]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Amna']]);
    }

    public function test_has_counts_with_an_operator(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'has' => [['relation' => 'orders', 'operator' => '<', 'count' => 1]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Sara']]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'has' => [['relation' => 'orders', 'operator' => '>=', 'count' => '2']]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Amna']]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'has' => [['relation' => 'orders', 'operator' => '=', 'count' => 1]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Omar']]);
    }

    public function test_has_works_through_a_belongs_to_relation(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'columns' => ['total'], 'has' => [['relation' => 'customer', 'where' => [['column' => 'name', 'value' => 'Omar']]]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['total' => '200.00']]);
    }

    public function test_with_count_adds_a_count_per_row_and_can_be_sorted(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'with_count' => [['relation' => 'orders']], 'order_by' => 'orders_count', 'direction' => 'desc'])
            ->assertOk()
            ->assertStructuredContentPath('rows', [
                ['name' => 'Amna', 'orders_count' => 3],
                ['name' => 'Omar', 'orders_count' => 1],
                ['name' => 'Sara', 'orders_count' => 0],
            ]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'with_count' => [['relation' => 'orders', 'scopes' => [['name' => 'paid']]]], 'limit' => 1])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Amna', 'orders_count' => 2]]);
    }

    public function test_aggregate_model_accepts_relation_filters(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Customer', 'has' => [['relation' => 'orders', 'operator' => '<', 'count' => 1]]])
            ->assertOk()
            ->assertStructuredContentPath('value', 1);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total', 'has' => [['relation' => 'customer', 'where' => [['column' => 'name', 'value' => 'Amna']]]]])
            ->assertOk()
            ->assertStructuredContentPath('value', '165.50');
    }

    public function test_related_filters_only_use_readable_columns_of_the_related_model(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'has' => [['relation' => 'customer', 'where' => [['column' => 'password', 'value' => 'x']]]]])
            ->assertHasErrors(['Unknown column [password] on Customer.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'has' => [['relation' => 'customer', 'where' => [['column' => 'phone', 'operator' => 'not_null']]]]])
            ->assertHasErrors(['Unknown column [phone] on Customer.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'has' => [['relation' => 'orders', 'scopes' => [['name' => 'refunded']]]]])
            ->assertHasErrors(['Unknown scope [refunded] on Order.']);
    }

    public function test_unknown_unlisted_and_unexposed_relations_are_rejected(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'has' => [['relation' => 'notes']]])
            ->assertHasErrors(['Unknown relation [notes] on Customer. Available relations: orders, secrets.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'has' => [['relation' => 'secrets']]])
            ->assertHasErrors(['Unknown relation [secrets] on Customer.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'with_count' => [['relation' => 'secrets']]])
            ->assertHasErrors(['Unknown relation [secrets] on Customer.']);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Customer', 'has' => [['relation' => 'delete']]])
            ->assertHasErrors(['Unknown relation [delete] on Customer.']);
    }

    public function test_invalid_counts_and_operators_are_rejected(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'has' => [['relation' => 'orders', 'operator' => '!=']]])
            ->assertHasErrors(['Argument [has.0.operator] must be one of: >=, >, =, <, <=.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'has' => [['relation' => 'orders', 'count' => -1]]])
            ->assertHasErrors(['Argument [has.0.count] must be at least 0.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'has' => [['where' => []]]])
            ->assertHasErrors(['Argument [has.0.relation] is required.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'with_count' => [['relation' => 'orders'], ['relation' => 'orders']]])
            ->assertHasErrors(['Relation [orders] is counted more than once.']);
    }

    public function test_order_by_a_count_needs_the_count_requested(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'order_by' => 'orders_count'])
            ->assertHasErrors(['Unknown column [orders_count] on Customer.']);
    }

    public function test_morph_to_relations_are_refused(): void
    {
        config(['eloquent-mcp.models.'.Order::class.'.relations' => ['customer', 'subject']]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'with' => ['subject']])
            ->assertHasErrors(['Unknown relation [subject] on Order.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'has' => [['relation' => 'subject']]])
            ->assertHasErrors(['Unknown relation [subject] on Order.']);
    }
}
