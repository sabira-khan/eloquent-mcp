<?php

namespace SabiraKhan\EloquentMcp\Tests;

use Illuminate\Support\Facades\DB;
use SabiraKhan\EloquentMcp\EloquentServer;
use SabiraKhan\EloquentMcp\Support\DatePeriod;
use SabiraKhan\EloquentMcp\Tests\Fixtures\Customer;
use SabiraKhan\EloquentMcp\Tools\AggregateModel;

class PeriodTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $customer = Customer::create(['name' => 'Amna', 'email' => 'amna@example.com', 'password' => 'x']);

        foreach ([
            ['2026-07-15 09:00:00', 'paid', 10],
            ['2026-08-03 12:00:00', 'paid', 20],
            ['2026-09-30 23:00:00', 'paid', 30],
            ['2026-10-01 08:00:00', 'paid', 40],
            ['2026-10-04 18:00:00', 'refunded', 5],
            ['2026-11-02 10:00:00', 'paid', 50],
        ] as [$at, $status, $total]) {
            $order = $customer->orders()->create(['status' => $status, 'total' => $total]);
            $order->forceFill(['created_at' => $at])->saveQuietly();
        }
    }

    public function test_it_sums_by_month_with_the_most_recent_months_oldest_first(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total', 'group_by' => 'created_at', 'period' => 'month'])
            ->assertOk()
            ->assertStructuredContentPath('period', 'month')
            ->assertStructuredContentPath('has_more', true)
            ->assertStructuredContentPath('groups', [
                ['group' => '2026-09', 'value' => '30.00'],
                ['group' => '2026-10', 'value' => '45.00'],
                ['group' => '2026-11', 'value' => '50.00'],
            ]);
    }

    public function test_periods_combine_with_scopes(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'function' => 'sum', 'column' => 'total', 'group_by' => 'created_at', 'period' => 'month', 'scopes' => [['name' => 'paid']]])
            ->assertOk()
            ->assertStructuredContentPath('groups.1', ['group' => '2026-10', 'value' => '40.00']);
    }

    public function test_it_counts_by_week_labelled_with_the_monday(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'group_by' => 'created_at', 'period' => 'week', 'where' => [['column' => 'created_at', 'operator' => '>=', 'value' => '2026-09-28']]])
            ->assertOk()
            ->assertStructuredContentPath('has_more', false)
            ->assertStructuredContentPath('groups', [
                ['group' => '2026-09-28', 'value' => 3],
                ['group' => '2026-11-02', 'value' => 1],
            ]);
    }

    public function test_it_groups_by_year_and_day(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'group_by' => 'created_at', 'period' => 'year'])
            ->assertOk()
            ->assertStructuredContentPath('groups', [['group' => '2026', 'value' => 6]]);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'group_by' => 'created_at', 'period' => 'day', 'where' => [['column' => 'created_at', 'operator' => '<', 'value' => '2026-09-01']]])
            ->assertOk()
            ->assertStructuredContentPath('groups', [['group' => '2026-07-15', 'value' => 1], ['group' => '2026-08-03', 'value' => 1]]);
    }

    public function test_periods_need_a_date_column(): void
    {
        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'group_by' => 'status', 'period' => 'month'])
            ->assertHasErrors(["Column [status] on Order is not a date column, so it can't be grouped by month."]);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'period' => 'month'])
            ->assertHasErrors(['Grouping by period needs a group_by date column, such as created_at.']);

        EloquentServer::tool(AggregateModel::class, ['model' => 'Order', 'group_by' => 'created_at', 'period' => 'quarter'])
            ->assertHasErrors(['Argument [period] must be one of: day, week, month, year.']);
    }

    public function test_sqlite_expressions(): void
    {
        $expected = ['day' => '2026-03-04', 'week' => '2026-03-02', 'month' => '2026-03', 'year' => '2026'];

        foreach ($expected as $period => $label) {
            $sql = 'select '.DatePeriod::expression('sqlite', "'2026-03-04 10:00:00'", $period).' as label';
            $this->assertSame($label, DB::selectOne($sql)->label, $period);
        }

        $this->assertSame('2026-03-02', DB::selectOne('select '.DatePeriod::expression('sqlite', "'2026-03-08 23:00:00'", 'week').' as label')->label);
        $this->assertSame('2026-03-09', DB::selectOne('select '.DatePeriod::expression('sqlite', "'2026-03-09 00:30:00'", 'week').' as label')->label);
    }
}
