<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Transport\FakeTransporter;
use Monolog\Handler\TestHandler;
use SabiraKhan\EloquentMcp\EloquentServer;
use SabiraKhan\EloquentMcp\Events\ToolCalled;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;
use SabiraKhan\EloquentMcp\Support\ReadOnlyTransaction;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Order;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Secret;
use SabiraKhan\EloquentMcp\Tools\AggregateModel;
use SabiraKhan\EloquentMcp\Tools\DescribeModel;
use SabiraKhan\EloquentMcp\Tools\ListModels;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

class ToolsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $amna = Customer::create(['name' => 'Amna', 'email' => 'amna@example.com', 'password' => 'hashed-1', 'phone' => '+965 5555 0101']);
        $omar = Customer::create(['name' => 'Omar', 'email' => 'omar@example.com', 'password' => 'hashed-2']);

        $amna->orders()->create(['status' => 'paid', 'total' => 120.5, 'card_token' => 'tok_1', 'internal_ref' => 'r1', 'fee' => '0.105', 'meta' => ['channel' => 'web']]);
        $amna->orders()->create(['status' => 'paid', 'total' => 30, 'fee' => '0.2', 'card_token' => 'tok_2']);
        $amna->orders()->create(['status' => 'refunded', 'total' => 15]);
        $omar->orders()->create(['status' => 'paid', 'total' => 200, 'fee' => '1234567.891', 'notes' => str_repeat('x', 2000)]);
        $omar->orders()->create(['status' => 'pending', 'total' => 9.99]);
        $omar->orders()->create(['status' => 'paid', 'total' => 999])->delete();

        Secret::create(['customer_id' => $amna->id, 'value' => 'do not leak']);
    }

    public function test_the_server_is_registered_as_a_local_server(): void
    {
        $this->assertNotNull(Mcp::getLocalServer('eloquent'));
    }

    public function test_tools_are_read_only(): void
    {
        foreach ([ListModels::class, DescribeModel::class, QueryModel::class, AggregateModel::class] as $tool) {
            $this->assertTrue((new $tool)->toArray()['annotations']['readOnlyHint']);
        }
    }

    public function test_it_lists_exposed_models_without_hidden_or_unlisted_columns(): void
    {
        EloquentServer::tool(ListModels::class)
            ->assertOk()
            ->assertStructuredContentPath('models.0.model', 'Customer')
            ->assertStructuredContentPath('models.0.columns', ['id', 'name', 'email', 'created_at', 'updated_at'])
            ->assertStructuredContentPath('models.0.relations', ['orders', 'secrets'])
            ->assertStructuredContentPath('models.1.columns', ['id', 'customer_id', 'status', 'total', 'fee', 'meta', 'notes', 'created_at'])
            ->assertDontSee(['password', 'card_token', 'internal_ref']);
    }

    public function test_it_describes_columns_and_relations(): void
    {
        EloquentServer::tool(DescribeModel::class, ['model' => 'Order'])
            ->assertOk()
            ->assertStructuredContentPath('primary_key', 'id')
            ->assertStructuredContentPath('columns.3', ['name' => 'total', 'type' => 'numeric', 'nullable' => false, 'cast' => 'decimal:2'])
            ->assertStructuredContentPath('relations', [['name' => 'customer', 'type' => 'BelongsTo', 'model' => 'Customer']]);
    }

    public function test_unknown_models_are_rejected(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Secret'])
            ->assertHasErrors(['Unknown model. Available models: Customer, Order.']);
    }

    public function test_it_filters_sorts_and_limits_rows(): void
    {
        EloquentServer::tool(QueryModel::class, [
            'model' => 'Order',
            'columns' => ['id', 'total'],
            'where' => [['column' => 'status', 'operator' => '=', 'value' => 'paid']],
            'order_by' => 'total',
            'direction' => 'desc',
        ])
            ->assertOk()
            ->assertStructuredContentPath('count', 3)
            ->assertStructuredContentPath('has_more', false)
            ->assertStructuredContentPath('rows', [
                ['id' => 4, 'total' => '200.00'],
                ['id' => 1, 'total' => '120.50'],
                ['id' => 2, 'total' => '30.00'],
            ]);
    }

    public function test_the_row_limit_is_capped_by_config(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'limit' => 500])
            ->assertStructuredContentPath('count', 3)
            ->assertStructuredContentPath('has_more', true);
    }

    public function test_soft_deleted_rows_stay_hidden(): void
    {
        EloquentServer::tool(QueryModel::class, [
            'model' => 'Order',
            'where' => [['column' => 'total', 'operator' => '>', 'value' => 500]],
        ])->assertStructuredContentPath('count', 0);
    }

    public function test_hidden_columns_cannot_be_selected_or_filtered(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'columns' => ['id', 'card_token']])
            ->assertHasErrors(['Unknown column [card_token] on Order.']);

        EloquentServer::tool(QueryModel::class, [
            'model' => 'Order',
            'where' => [['column' => 'internal_ref', 'value' => 'r1']],
        ])->assertHasErrors(['Unknown column [internal_ref] on Order.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer'])
            ->assertOk()
            ->assertDontSee(['password', 'hashed-1']);
    }

    public function test_in_filters_and_long_strings_are_truncated(): void
    {
        $response = EloquentServer::tool(QueryModel::class, [
            'model' => 'Order',
            'columns' => ['id', 'notes'],
            'where' => [['column' => 'id', 'operator' => 'in', 'values' => [4]]],
        ])->assertOk();

        $response->assertStructuredContentPath('rows.0.notes', str_repeat('x', 1000).'...');
    }

    public function test_relations_use_the_related_model_rules(): void
    {
        EloquentServer::tool(QueryModel::class, [
            'model' => 'Order',
            'columns' => ['id'],
            'where' => [['column' => 'id', 'value' => 1]],
            'with' => ['customer'],
        ])
            ->assertOk()
            ->assertStructuredContentPath('rows.0.customer.name', 'Amna')
            ->assertDontSee('hashed-1');
    }

    public function test_relations_to_unexposed_models_are_rejected(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'with' => ['secrets']])
            ->assertHasErrors(['Unknown relation [secrets] on Customer.'])
            ->assertDontSee('do not leak');
    }

    public function test_it_aggregates_with_and_without_grouping(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total', 'where' => [['column' => 'status', 'value' => 'paid']]])
            ->assertOk()
            ->assertStructuredContentPath('value', '350.50');

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'group_by' => 'status'])
            ->assertOk()
            ->assertStructuredContentPath('groups', [
                ['group' => 'paid', 'value' => 3],
                ['group' => 'pending', 'value' => 1],
                ['group' => 'refunded', 'value' => 1],
            ]);
    }

    public function test_min_and_max_keep_text_and_date_values(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Customer', 'function' => 'min', 'column' => 'email'])
            ->assertOk()
            ->assertStructuredContentPath('value', 'amna@example.com');

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'max', 'column' => 'status', 'group_by' => 'customer_id'])
            ->assertOk()
            ->assertStructuredContentPath('groups.0.value', 'refunded');

        $latest = Order::max('created_at');

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'max', 'column' => 'created_at'])
            ->assertOk()
            ->assertStructuredContentPath('value', $latest);
    }

    public function test_decimal_aggregates_keep_the_column_precision(): void
    {
        $paid = [['column' => 'status', 'value' => 'paid']];

        foreach (['sum' => '1234568.196', 'avg' => '411522.732', 'min' => '0.105', 'max' => '1234567.891'] as $function => $expected) {
            EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => $function, 'column' => 'fee', 'where' => $paid])
                ->assertOk()
                ->assertStructuredContentPath('value', $expected);
        }

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'fee', 'group_by' => 'customer_id'])
            ->assertOk()
            ->assertStructuredContentPath('groups.0.value', '1234567.891')
            ->assertStructuredContentPath('groups.1.value', '0.305');

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'count', 'column' => 'fee'])
            ->assertOk()
            ->assertStructuredContentPath('value', 3);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'columns' => ['fee'], 'order_by' => 'id', 'limit' => 1])
            ->assertOk()
            ->assertStructuredContentPath('rows.0.fee', '0.105');
    }

    public function test_columns_are_denied_by_default(): void
    {
        $this->assertSame('deny', (require __DIR__.'/../config/eloquent-mcp.php')['columns_default']);

        $this->useColumnsDefault('deny');

        EloquentServer::tool(DescribeModel::class, ['model' => 'Customer'])
            ->assertOk()
            ->assertStructuredContentPath('columns.0.name', 'id')
            ->assertStructuredContentPath('columns.1', null);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'order_by' => 'id'])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['id' => 1], ['id' => 2]])
            ->assertDontSee('amna@example.com');

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'where' => [['column' => 'email', 'value' => 'amna@example.com']]])
            ->assertHasErrors(['Unknown column [email] on Customer.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'columns' => ['status'], 'limit' => 1])
            ->assertOk()
            ->assertStructuredContentPath('rows.0.status', 'paid');
    }

    public function test_hidden_columns_stay_hidden_when_columns_are_allowed_by_default(): void
    {
        $this->useColumnsDefault('allow');

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['password']])
            ->assertHasErrors(['Unknown column [password] on Customer.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'columns' => ['card_token']])
            ->assertHasErrors(['Unknown column [card_token] on Order.']);
    }

    private function useColumnsDefault(string $value): void
    {
        config(['eloquent-mcp.columns_default' => $value]);
        $this->app->forgetInstance(ModelRegistry::class);
    }

    public function test_every_tool_call_dispatches_an_audit_event_without_row_data(): void
    {
        Event::fake([ToolCalled::class]);

        $arguments = ['model' => 'Order', 'columns' => ['id', 'status'], 'where' => [['column' => 'status', 'value' => 'paid']]];

        EloquentServer::tool(QueryModel::class, $arguments)->assertOk();
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'group_by' => 'status'])->assertOk();
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'limit' => 'ten'])->assertHasErrors();
        EloquentServer::tool(DescribeModel::class, ['model' => 'Nope'])->assertHasErrors();

        $events = Event::dispatched(ToolCalled::class)->map(fn (array $call) => $call[0])->values();

        $this->assertCount(4, $events);

        $this->assertSame('query-model', $events[0]->tool);
        $this->assertSame('Order', $events[0]->model);
        $this->assertSame($arguments, $events[0]->arguments);
        $this->assertSame(3, $events[0]->rowCount);
        $this->assertFalse($events[0]->errored);
        $this->assertGreaterThanOrEqual(0, $events[0]->durationMs);
        $this->assertSame(['tool', 'model', 'arguments', 'row_count', 'duration_ms', 'errored', 'tenant'], array_keys($events[0]->toArray()));
        $this->assertStringNotContainsString('120.50', json_encode($events[0]->toArray()));

        $this->assertSame('aggregate-model', $events[1]->tool);
        $this->assertSame(3, $events[1]->rowCount);

        $this->assertTrue($events[2]->errored);
        $this->assertNull($events[2]->rowCount);

        $this->assertSame('describe-model', $events[3]->tool);
        $this->assertTrue($events[3]->errored);
    }

    public function test_tool_calls_are_logged_when_a_log_channel_is_set(): void
    {
        config([
            'logging.channels.mcp-audit' => ['driver' => 'monolog', 'handler' => TestHandler::class],
            'eloquent-mcp.log_channel' => 'mcp-audit',
        ]);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total'])->assertOk();

        $records = Log::channel('mcp-audit')->getLogger()->getHandlers()[0]->getRecords();

        $this->assertCount(1, $records);
        $this->assertSame('eloquent-mcp aggregate-model', $records[0]['message']);
        $this->assertSame('Order', $records[0]['context']['model']);
        $this->assertSame(['model' => 'Order', 'function' => 'sum', 'column' => 'total'], $records[0]['context']['arguments']);
        $this->assertSame(1, $records[0]['context']['row_count']);
        $this->assertFalse($records[0]['context']['errored']);
    }

    public function test_nothing_is_logged_without_a_log_channel(): void
    {
        config(['logging.channels.mcp-audit' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);

        EloquentServer::tool(ListModels::class, [])->assertOk();

        $this->assertSame([], Log::channel('mcp-audit')->getLogger()->getHandlers()[0]->getRecords());
    }

    public function test_the_server_only_advertises_tools(): void
    {
        $capabilities = (new EloquentServer(new FakeTransporter))->createContext()->serverCapabilities;

        $this->assertSame(['tools' => ['listChanged' => false]], $capabilities);
    }

    public function test_aggregates_reject_hidden_columns(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'max', 'column' => 'card_token'])
            ->assertHasErrors(['Unknown column [card_token] on Order.']);
    }

    public function test_encrypted_columns_are_not_exposed_unless_listed(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Customer'])
            ->assertOk()
            ->assertDontSee('+965 5555 0101');

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['phone']])
            ->assertHasErrors(['Unknown column [phone] on Customer.']);
    }

    public function test_reads_run_in_a_read_only_transaction(): void
    {
        $connection = DB::connection();

        try {
            ReadOnlyTransaction::run($connection, fn () => $connection->table('customers')->delete());
            $this->fail('The write was not blocked.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('readonly', $e->getMessage());
        }

        $this->assertSame(2, $connection->table('customers')->count());
        $this->assertSame(0, $connection->transactionLevel());

        $connection->table('customers')->where('name', 'Omar')->update(['name' => 'Omar K']);
        $this->assertSame(1, $connection->table('customers')->where('name', 'Omar K')->count());
    }

    public function test_query_model_rejects_wrongly_typed_arguments(): void
    {
        $cases = [
            [['model' => 'Order', 'where' => 'status = paid'], 'Argument [where] must be an array, got string.'],
            [['model' => 'Order', 'columns' => 'status'], 'Argument [columns] must be an array, got string.'],
            [['model' => 'Order', 'columns' => ['status', 7]], 'Argument [columns.1] must be a string, got integer.'],
            [['model' => 'Order', 'with' => 'customer'], 'Argument [with] must be an array, got string.'],
            [['model' => 'Order', 'limit' => 'ten'], 'Argument [limit] must be an integer, got string.'],
            [['model' => 'Order', 'limit' => 0], 'Argument [limit] must be at least 1.'],
            [['model' => 'Order', 'direction' => 'down'], 'Argument [direction] must be one of: asc, desc.'],
            [['model' => 'Order', 'order_by' => ['total']], 'Argument [order_by] must be a string, got array.'],
            [['model' => 42], 'Argument [model] must be a string, got integer.'],
            [['limit' => 5], 'Argument [model] is required.'],
            [['model' => 'Order', 'where' => ['paid']], 'Argument [where.0] must be an object, got string.'],
            [['model' => 'Order', 'where' => [['operator' => '=']]], 'Argument [where.0.column] is required.'],
            [['model' => 'Order', 'where' => [['column' => 'status', 'value' => ['paid']]]], 'Argument [where.0.value] must be a string, a number or a boolean, got array.'],
            [['model' => 'Order', 'where' => [['column' => 'status', 'operator' => 'contains']]], 'Argument [where.0.operator] must be one of: =, !=, >, >=, <, <=, like, in, not_in, is_null, not_null.'],
        ];

        foreach ($cases as [$arguments, $message]) {
            EloquentServer::tool(QueryModel::class, $arguments)->assertHasErrors([$message]);
        }
    }

    public function test_numbers_sent_as_strings_are_accepted(): void
    {
        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'columns' => ['id'], 'limit' => '2'])
            ->assertOk()
            ->assertStructuredContentPath('count', 2);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'limit' => '0'])
            ->assertHasErrors(['Argument [limit] must be at least 1.']);

        EloquentServer::tool(QueryModel::class, ['model' => 'Order', 'limit' => '2.5'])
            ->assertHasErrors(['Argument [limit] must be an integer, got string.']);
    }

    public function test_aggregate_model_rejects_wrongly_typed_arguments(): void
    {
        $cases = [
            [['model' => 'Order', 'where' => ['status' => 'paid']], 'Argument [where] must be an array, got object.'],
            [['model' => 'Order', 'where' => 'status = paid'], 'Argument [where] must be an array, got string.'],
            [['model' => 'Order', 'function' => 'median', 'column' => 'total'], 'Argument [function] must be one of: count, sum, avg, min, max.'],
            [['model' => 'Order', 'function' => 'sum', 'column' => ['total']], 'Argument [column] must be a string, got array.'],
            [['model' => 'Order', 'group_by' => true], 'Argument [group_by] must be a string, got boolean.'],
        ];

        foreach ($cases as [$arguments, $message]) {
            EloquentServer::tool(AggregateModel::class, $arguments)->assertHasErrors([$message]);
        }
    }

    public function test_describe_model_requires_a_model_name(): void
    {
        EloquentServer::tool(DescribeModel::class, ['model' => ['Order']])
            ->assertHasErrors(['Argument [model] must be a string, got array.']);
    }
}
