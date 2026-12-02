<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use SabiraKhan\EloquentMcp\EloquentServer;
use SabiraKhan\EloquentMcp\Support\DatePeriod;
use SabiraKhan\EloquentMcp\Support\QueryTimedOut;
use SabiraKhan\EloquentMcp\Support\ReadOnlyTransaction;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tools\QueryModel;

class DatabaseDriversTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $driver = getenv('ELOQUENT_MCP_TEST_DRIVER');

        if (! in_array($driver, ['mysql', 'pgsql'], true)) {
            $this->markTestSkipped('Set ELOQUENT_MCP_TEST_DRIVER to mysql or pgsql to run these tests.');
        }

        config(['database.connections.driver' => [
            'driver' => $driver,
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => getenv('DB_PORT') ?: ($driver === 'mysql' ? 3306 : 5432),
            'database' => getenv('DB_DATABASE') ?: 'testing',
            'username' => getenv('DB_USERNAME') ?: 'root',
            'password' => getenv('DB_PASSWORD') ?: '',
        ]]);

        $this->connection = DB::connection('driver');
        $this->connection->statement('DROP TABLE IF EXISTS mcp_probe');
        $this->connection->statement('CREATE TABLE mcp_probe (id INT PRIMARY KEY)');
        $this->connection->table('mcp_probe')->insert(['id' => 1]);
    }

    public function test_writes_are_rejected_inside_the_transaction(): void
    {
        try {
            ReadOnlyTransaction::run($this->connection, fn () => $this->connection->table('mcp_probe')->insert(['id' => 2]));
            $this->fail('The write was not blocked.');
        } catch (QueryException) {
        }

        $this->assertSame(1, $this->connection->table('mcp_probe')->count());
        $this->connection->table('mcp_probe')->insert(['id' => 3]);
        $this->assertSame(2, $this->connection->table('mcp_probe')->count());
    }

    public function test_slow_queries_are_stopped_at_the_time_limit(): void
    {
        $slow = $this->connection->getDriverName() === 'mysql'
            ? 'SELECT id FROM mcp_probe WHERE SLEEP(3) = 0'
            : 'SELECT id FROM mcp_probe WHERE pg_sleep(3) IS NOT NULL';

        $started = microtime(true);

        try {
            ReadOnlyTransaction::run($this->connection, fn () => $this->connection->select($slow), 300);
            $this->fail('The slow query was not stopped.');
        } catch (QueryTimedOut $e) {
            $this->assertSame(300, $e->limitMs);
        }

        $this->assertLessThan(2.5, microtime(true) - $started);
        $this->assertSame([['id' => 1]], array_map(fn ($row) => (array) $row, ReadOnlyTransaction::run($this->connection, fn () => $this->connection->select('SELECT id FROM mcp_probe'), 300)));
    }

    public function test_the_session_time_limit_is_restored(): void
    {
        if ($this->connection->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Postgres uses SET LOCAL, which ends with the transaction.');
        }

        $this->connection->statement('SET SESSION max_execution_time = 0');

        ReadOnlyTransaction::run($this->connection, fn () => $this->connection->select('SELECT 1'), 300);

        $this->assertEquals(0, $this->connection->selectOne('SELECT @@session.max_execution_time AS value')->value);
    }

    public function test_postgres_statement_timeout_ends_with_the_transaction(): void
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('MySQL restores a session variable instead.');
        }

        $before = $this->connection->selectOne('SHOW statement_timeout')->statement_timeout;

        ReadOnlyTransaction::run($this->connection, fn () => $this->connection->select('SELECT 1'), 300);

        $this->assertSame($before, $this->connection->selectOne('SHOW statement_timeout')->statement_timeout);
    }

    public function test_date_period_expressions(): void
    {
        $driver = $this->connection->getDriverName();
        $cases = [
            ['2026-03-04 10:00:00', ['day' => '2026-03-04', 'week' => '2026-03-02', 'month' => '2026-03', 'year' => '2026']],
            ['2026-03-08 23:00:00', ['week' => '2026-03-02']],
            ['2026-03-09 00:30:00', ['week' => '2026-03-09']],
        ];

        foreach ($cases as [$timestamp, $expected]) {
            $value = $driver === 'mysql' ? "TIMESTAMP('{$timestamp}')" : "TIMESTAMP '{$timestamp}'";

            foreach ($expected as $period => $label) {
                $row = $this->connection->selectOne('SELECT '.DatePeriod::expression($driver, $value, $period).' AS label');
                $this->assertSame($label, (string) $row->label, "{$period} of {$timestamp}");
            }
        }
    }

    public function test_relation_filters_and_counts(): void
    {
        foreach (['secrets', 'orders', 'customers'] as $table) {
            Schema::connection('driver')->dropIfExists($table);
        }

        $this->createTables('driver');
        config(['eloquent-mcp.connection' => 'driver']);

        $amna = Customer::on('driver')->create(['name' => 'Amna', 'email' => 'amna@example.com', 'password' => 'x']);
        $omar = Customer::on('driver')->create(['name' => 'Omar', 'email' => 'omar@example.com', 'password' => 'x']);
        Customer::on('driver')->create(['name' => 'Sara', 'email' => 'sara@example.com', 'password' => 'x']);
        $amna->orders()->create(['status' => 'paid', 'total' => 120.5]);
        $amna->orders()->create(['status' => 'paid', 'total' => 30]);
        $omar->orders()->create(['status' => 'pending', 'total' => 200]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'has' => [['relation' => 'orders', 'operator' => '=', 'count' => 1]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Omar']]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'has' => [['relation' => 'orders', 'operator' => '<', 'count' => 1]]])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Sara']]);

        EloquentServer::tool(QueryModel::class, ['model' => 'Customer', 'columns' => ['name'], 'with_count' => [['relation' => 'orders', 'scopes' => [['name' => 'paid']]]], 'order_by' => 'orders_count', 'direction' => 'desc', 'limit' => 1])
            ->assertOk()
            ->assertStructuredContentPath('rows', [['name' => 'Amna', 'orders_count' => 2]]);
    }
}
