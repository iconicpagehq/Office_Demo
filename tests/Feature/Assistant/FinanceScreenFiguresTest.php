<?php

namespace Tests\Feature\Assistant;

use Carbon\Carbon;
use Tests\Feature\Rbac\RbacTestCase;

/**
 * Locks the Finance screen's numbers so the calculation can be moved into a
 * service that the assistant shares.
 */
class FinanceScreenFiguresTest extends RbacTestCase
{
    use FinanceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_finance_figures_for_this_month_and_all_time(): void
    {
        $admin = $this->admin();
        $this->seedMoney($admin);

        $month = $this->actingAs($admin, 'sanctum')->getJson('/api/finance?period=this_month')->assertOk()->json('data');

        $this->assertEquals(10000, $month['kpis']['mrr']);
        $this->assertEquals(120000, $month['kpis']['work_booked']);
        $this->assertEquals(50000, $month['kpis']['payment_booked']);
        $this->assertEquals(60000, $month['kpis']['pending']);
        $this->assertEquals(28000, $month['overall']['summary']['total_outflow']);
        $this->assertEquals(22000, $month['overall']['summary']['net_cashflow']);
        $this->assertEquals(700, $month['overall']['summary']['pending_expenses_amount']);

        $all = $this->actingAs($admin, 'sanctum')->getJson('/api/finance')->assertOk()->json('data');

        $this->assertEquals(128000, $all['kpis']['total_work_all_time']);
        $this->assertEquals(68000, $all['kpis']['total_payment_all_time']);
    }
}
