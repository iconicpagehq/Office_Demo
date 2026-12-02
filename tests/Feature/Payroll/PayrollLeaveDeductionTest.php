<?php

namespace Tests\Feature\Payroll;

use App\Models\EmployeeSalary;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\User;
use Tests\Feature\Rbac\RbacTestCase;

class PayrollLeaveDeductionTest extends RbacTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function unpaidLeaveType(): LeaveType
    {
        return LeaveType::create([
            'name' => 'Loss of Pay (LOP)',
            'code' => 'LOP',
            'days_allowed_per_year' => 0,
            'is_paid' => false,
            'requires_approval' => true,
            'is_active' => true,
        ]);
    }

    private function paidLeaveType(): LeaveType
    {
        return LeaveType::create([
            'name' => 'Casual Leave (CL)',
            'code' => 'CL',
            'days_allowed_per_year' => 12,
            'is_paid' => true,
            'requires_approval' => true,
            'is_active' => true,
        ]);
    }

    private function employeeWithSalary(array $attributes = []): User
    {
        $emp = User::factory()->create(['name' => 'Leave Test Employee', 'emp_id' => 'ICPG_LV1']);

        EmployeeSalary::create(array_merge([
            'user_id' => $emp->id,
            'basic_salary' => 40000,
            'hra' => 15000,
            'conveyance_allowance' => 2000,
            'special_allowance' => 3000,
            'other_allowances' => 0,
            'provident_fund' => 4800,
            'professional_tax' => 200,
            'tds' => 2000,
            'other_deductions' => 0,
            'gross_salary' => 60000,
            'total_deductions' => 7000,
            'net_salary' => 53000,
            'approval_status' => 'approved',
            'payment_method' => 'bank_transfer',
        ], $attributes));

        return $emp;
    }

    private function leave(User $user, LeaveType $type, string $start, string $end, array $overrides = []): LeaveRequest
    {
        return LeaveRequest::create(array_merge([
            'user_id' => $user->id,
            'leave_type_id' => $type->id,
            'start_date' => $start,
            'end_date' => $end,
            'total_days' => 1,
            'is_half_day' => false,
            'status' => 'approved',
        ], $overrides));
    }

    private function generatePayroll(User $admin, User $employee)
    {
        return $this->actingAs($admin)->post('/payrolls', [
            'payroll_year' => 2026,
            'payroll_month' => 10,
            'user_ids' => [$employee->id],
            'bonus' => [$employee->id => 5000],
            'overtime_pay' => [$employee->id => 1000],
            'payment_status' => 'pending',
        ]);
    }

    private function payrollFor(User $employee): Payroll
    {
        return Payroll::where('user_id', $employee->id)
            ->where('payroll_year', 2026)
            ->where('payroll_month', 10)
            ->firstOrFail();
    }

    public function test_approved_unpaid_leave_is_deducted_from_generated_payroll(): void
    {
        $admin = $this->admin();
        $emp = $this->employeeWithSalary();
        $this->leave($emp, $this->unpaidLeaveType(), '2026-10-05', '2026-10-08', ['total_days' => 4]);

        $this->generatePayroll($admin, $emp)->assertRedirect();

        $payroll = $this->payrollFor($emp);

        // Fixed pay 60,000 over 31 days = 1,935.4839/day; 4 days = 7,741.94
        $this->assertSame('4.0', (string) $payroll->unpaid_leave_days);
        $this->assertEqualsWithDelta(7741.94, (float) $payroll->leave_deduction, 0.01);
        // 7,000 salary deductions + leave
        $this->assertEqualsWithDelta(14741.94, (float) $payroll->total_deductions, 0.01);
        // 66,000 gross - 14,741.94
        $this->assertEqualsWithDelta(51258.06, (float) $payroll->net_salary, 0.01);
    }

    public function test_paid_leave_is_ignored(): void
    {
        $admin = $this->admin();
        $emp = $this->employeeWithSalary();
        $this->leave($emp, $this->paidLeaveType(), '2026-10-05', '2026-10-09', ['total_days' => 5]);

        $this->generatePayroll($admin, $emp)->assertRedirect();

        $payroll = $this->payrollFor($emp);
        $this->assertSame('0.0', (string) $payroll->unpaid_leave_days);
        $this->assertEqualsWithDelta(0, (float) $payroll->leave_deduction, 0.01);
        $this->assertEqualsWithDelta(59000, (float) $payroll->net_salary, 0.01);
    }

    public function test_half_day_unpaid_leave_counts_as_half_a_day(): void
    {
        $admin = $this->admin();
        $emp = $this->employeeWithSalary();
        $this->leave($emp, $this->unpaidLeaveType(), '2026-10-12', '2026-10-12', [
            'total_days' => 0.5,
            'is_half_day' => true,
            'half_day_type' => 'first_half',
        ]);

        $this->generatePayroll($admin, $emp)->assertRedirect();

        $payroll = $this->payrollFor($emp);
        $this->assertSame('0.5', (string) $payroll->unpaid_leave_days);
        // Half of 1,935.4839
        $this->assertEqualsWithDelta(967.74, (float) $payroll->leave_deduction, 0.01);
    }

    public function test_pending_and_out_of_period_unpaid_leave_is_ignored(): void
    {
        $admin = $this->admin();
        $emp = $this->employeeWithSalary();
        $lop = $this->unpaidLeaveType();

        $this->leave($emp, $lop, '2026-10-05', '2026-10-06', ['total_days' => 2, 'status' => 'pending']);
        $this->leave($emp, $lop, '2026-09-10', '2026-09-11', ['total_days' => 2]);
        $this->leave($emp, $lop, '2026-11-02', '2026-11-03', ['total_days' => 2]);

        $this->generatePayroll($admin, $emp)->assertRedirect();

        $payroll = $this->payrollFor($emp);
        $this->assertSame('0.0', (string) $payroll->unpaid_leave_days);
        $this->assertEqualsWithDelta(0, (float) $payroll->leave_deduction, 0.01);
    }

    public function test_leave_spanning_month_boundary_is_prorated(): void
    {
        $admin = $this->admin();
        $emp = $this->employeeWithSalary();
        // 29 Sep - 3 Oct = 5 requested days, only 1-3 Oct fall in the payroll month.
        $this->leave($emp, $this->unpaidLeaveType(), '2026-09-29', '2026-10-03', ['total_days' => 5]);

        $this->generatePayroll($admin, $emp)->assertRedirect();

        $payroll = $this->payrollFor($emp);
        $this->assertSame('3.0', (string) $payroll->unpaid_leave_days);
        $this->assertEqualsWithDelta(5806.45, (float) $payroll->leave_deduction, 0.01);
    }

    public function test_leave_deduction_is_recalculated_when_payroll_is_edited(): void
    {
        $admin = $this->admin();
        $emp = $this->employeeWithSalary();
        $this->leave($emp, $this->unpaidLeaveType(), '2026-10-05', '2026-10-08', ['total_days' => 4]);

        $payroll = Payroll::create([
            'user_id' => $emp->id,
            'payroll_month' => 10,
            'payroll_year' => 2026,
            'payroll_code' => 'PAY-202610-LVEDIT',
            'basic_salary' => 40000,
            'hra' => 15000,
            'allowances' => 5000,
            'provident_fund' => 4800,
            'professional_tax' => 200,
            'tds' => 2000,
            'other_deductions' => 0,
            'payment_status' => 'pending',
        ]);

        $this->actingAs($admin)->put("/payrolls/{$payroll->id}", [
            'basic_salary' => 40000,
            'hra' => 15000,
            'allowances' => 5000,
            'bonus' => 0,
            'overtime_pay' => 0,
            'provident_fund' => 4800,
            'professional_tax' => 200,
            'tds' => 2000,
            'other_deductions' => 0,
            'payment_status' => 'pending',
        ])->assertRedirect(route('payrolls.show', $payroll));

        $payroll->refresh();
        $this->assertSame('4.0', (string) $payroll->unpaid_leave_days);
        $this->assertEqualsWithDelta(7741.94, (float) $payroll->leave_deduction, 0.01);
        $this->assertEqualsWithDelta(14741.94, (float) $payroll->total_deductions, 0.01);
    }

    public function test_payslip_and_generation_page_surface_the_leave_deduction(): void
    {
        $admin = $this->admin();
        $emp = $this->employeeWithSalary();
        $this->leave($emp, $this->unpaidLeaveType(), '2026-10-05', '2026-10-08', ['total_days' => 4]);

        $this->actingAs($admin)->get('/payrolls/create?month=10&year=2026')
            ->assertSuccessful()
            ->assertSee('Unpaid Leave')
            ->assertSee('4 days')
            ->assertSee('7,741.94');

        $this->generatePayroll($admin, $emp)->assertRedirect();

        $payroll = $this->payrollFor($emp);

        $this->actingAs($admin)->get(route('payrolls.show', $payroll))
            ->assertSuccessful()
            ->assertSee('Loss of Pay (4 days)')
            ->assertSee('7,741.94');

        $pdfHtml = view('payroll.payslip-pdf', ['payroll' => $payroll])->render();
        $this->assertStringContainsString('Loss of Pay (4 days)', $pdfHtml);
        $this->assertStringContainsString('7,741.94', $pdfHtml);
    }

    public function test_marking_payroll_paid_refreshes_leave_approved_after_generation(): void
    {
        $admin = $this->admin();
        $emp = $this->employeeWithSalary();

        // Generated while the leave was still pending/nonexistent.
        $payroll = Payroll::create([
            'user_id' => $emp->id,
            'payroll_month' => 10,
            'payroll_year' => 2026,
            'payroll_code' => 'PAY-202610-LVPAY',
            'basic_salary' => 40000,
            'hra' => 15000,
            'allowances' => 5000,
            'provident_fund' => 4800,
            'professional_tax' => 200,
            'tds' => 2000,
            'other_deductions' => 0,
            'payment_status' => 'pending',
        ]);
        $payroll->computeTotals()->save();
        $payroll->refresh();

        $this->assertSame('0.0', (string) $payroll->unpaid_leave_days);

        $this->leave($emp, $this->unpaidLeaveType(), '2026-10-05', '2026-10-08', ['total_days' => 4]);

        $this->actingAs($admin)->post("/payrolls/{$payroll->id}/pay", [
            'payment_date' => '2026-10-31',
        ])->assertRedirect();

        $payroll->refresh();
        $this->assertSame('paid', $payroll->payment_status);
        $this->assertEqualsWithDelta(7741.94, (float) $payroll->leave_deduction, 0.01);
        $this->assertEqualsWithDelta(14741.94, (float) $payroll->total_deductions, 0.01);
        $this->assertEqualsWithDelta(45258.06, (float) $payroll->net_salary, 0.01);
    }
}