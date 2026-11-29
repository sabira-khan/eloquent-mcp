<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use PDOException;
use SabiraKhan\EloquentMcp\EloquentServer;
use SabiraKhan\EloquentMcp\Support\ModelRegistry;
use SabiraKhan\EloquentMcp\Support\QueryTimedOut;
use SabiraKhan\EloquentMcp\Support\ReadOnlyTransaction;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Note;
use SabiraKhan\EloquentMcp\Tools\EloquentTool;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

class QueryLimitsTest extends TestCase
{
    public function test_mysql_sets_and_restores_the_session_time_limit(): void
    {
        $connection = $this->recordingConnection('mysql');

        ReadOnlyTransaction::run($connection, fn () => null, 1500);

        $this->assertSame([
            'SELECT @@session.max_execution_time AS value',
            'SET SESSION max_execution_time = 1500',
            'SET TRANSACTION READ ONLY',
            'SET SESSION max_execution_time = 0',
        ], $connection->statements);
    }

    public function test_postgres_sets_a_local_statement_timeout(): void
    {
        $connection = $this->recordingConnection('pgsql');

        ReadOnlyTransaction::run($connection, fn () => null, 1500);

        $this->assertSame([
            'SET TRANSACTION READ ONLY',
            'SET LOCAL statement_timeout = 1500',
        ], $connection->statements);
    }

    public function test_no_time_limit_statements_without_a_limit(): void
    {
        $connection = $this->recordingConnection('mysql');

        ReadOnlyTransaction::run($connection, fn () => null);

        $this->assertSame(['SET TRANSACTION READ ONLY'], $connection->statements);
    }

    public function test_timeouts_become_query_timed_out(): void
    {
        foreach ([['HY000', 3024], ['70100', 1969], ['57014', 7]] as $errorInfo) {
            $connection = $this->recordingConnection('pgsql');

            try {
                ReadOnlyTransaction::run($connection, fn () => throw $this->queryException($errorInfo), 250);
                $this->fail('No exception was thrown.');
            } catch (QueryTimedOut $e) {
                $this->assertSame(250, $e->limitMs);
                $this->assertSame(0, $connection->transactionLevel());
            }
        }

        $this->expectException(QueryException::class);

        ReadOnlyTransaction::run($this->recordingConnection('pgsql'), fn () => throw $this->queryException(['42P01', 7]), 250);
    }

    public function test_a_timed_out_tool_call_returns_a_clear_error(): void
    {
        TimingOutServer::tool(TimingOutTool::class, [])
            ->assertHasErrors(['The query took too long and was stopped after 250 ms. Add filters or ask for fewer rows.']);
    }

    public function test_relations_read_from_the_configured_connection(): void
    {
        config(['database.connections.replica' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $this->createTables('replica');

        $replica = DB::connection('replica');
        $replica->table('customers')->insert(['id' => 1, 'name' => 'Replica Amna', 'email' => 'r@example.com', 'password' => 'x']);
        $replica->table('orders')->insert(['id' => 1, 'customer_id' => 1, 'status' => 'from-replica', 'total' => 1]);

        Customer::create(['name' => 'Primary Amna', 'email' => 'p@example.com', 'password' => 'x']);

        config(['eloquent-mcp.connection' => 'replica', 'eloquent-mcp.columns_default' => 'allow']);
        $this->app->forgetInstance(ModelRegistry::class);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['id', 'name'], 'with' => ['orders']])
            ->assertOk()
            ->assertStructuredContentPath('rows.0.name', 'Replica Amna')
            ->assertStructuredContentPath('rows.0.orders.0.status', 'from-replica')
            ->assertDontSee('Primary Amna');
    }

    public function test_relations_pinned_to_another_connection_are_rejected(): void
    {
        config([
            'database.connections.pinned' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
            'eloquent-mcp.models.'.Customer::class => ['relations' => ['notes']],
            'eloquent-mcp.models.'.Note::class => ['columns' => ['id', 'value']],
        ]);
        $this->app->forgetInstance(ModelRegistry::class);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'with' => ['notes']])
            ->assertHasErrors(['Relation [notes] on Customer reads from the [pinned] connection instead of [testing].']);
    }

    private function recordingConnection(string $driver): SQLiteConnection
    {
        return new class(fn () => null, $driver) extends SQLiteConnection
        {
            public array $statements = [];

            private int $level = 0;

            public function __construct($pdo, private string $fakeDriver)
            {
                parent::__construct($pdo);
            }

            public function getDriverName()
            {
                return $this->fakeDriver;
            }

            public function statement($query, $bindings = [])
            {
                $this->statements[] = $query;

                return true;
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                $this->statements[] = $query;

                return (object) ['value' => 0];
            }

            public function beginTransaction(): void
            {
                $this->level++;
            }

            public function rollBack($toLevel = null): void
            {
                $this->level = 0;
            }

            public function transactionLevel()
            {
                return $this->level;
            }
        };
    }

    private function queryException(array $errorInfo): QueryException
    {
        $pdo = new PDOException('driver error');
        $pdo->errorInfo = [$errorInfo[0], $errorInfo[1], 'driver error'];

        return new QueryException('testing', 'select 1', [], $pdo);
    }
}

class TimingOutServer extends EloquentServer
{
    protected array $tools = [TimingOutTool::class];
}

class TimingOutTool extends EloquentTool
{
    protected function run(Request $request, ModelRegistry $registry): Response|ResponseFactory
    {
        throw new QueryTimedOut(250);
    }
}
