<?php

namespace Tests\Feature\Assistant;

use App\Models\Customer;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Payroll;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\User;
use Carbon\Carbon;

/**
 * One fixed set of money records with hand-worked totals, shared by the
 * Finance screen test and the assistant tests. "Today" is 23 Dec 2026.
 */
trait FinanceFixtures
{
    protected function seedMoney(User $admin): Customer
    {
        Carbon::setTestNow(Carbon::parse('2026-12-23 12:00:00', 'Asia/Kolkata'));

        $customer = Customer::create([
            'name' => 'Asha Verma', 'email' => 'asha@example.test', 'company' => 'Acme',
            'status' => 'active', 'monthly_mrr' => 10000, 'created_by' => $admin->id,
        ]);

        $project = Project::create([
            'title' => 'Website', 'customer_id' => $customer->id, 'status' => 'active',
            'start_date' => '2026-12-01', 'deal_value' => 100000, 'created_by' => $admin->id,
        ]);

        foreach ([[40000, '2026-12-05', $project->id], [10000, '2026-11-10', $project->id], [5000, '2026-12-10', null]] as [$amount, $date, $projectId]) {
            ProjectPayment::create([
                'project_id' => $projectId, 'customer_id' => $customer->id,
                'amount' => $amount, 'payment_date' => $date,
            ]);
        }

        // Part paid and past due: stored as "overdue", still a partial invoice.
        $partial = $this->invoice($admin, $customer, 'INV-1', 20000, 'overdue', '2026-12-02', '2026-12-09');
        InvoicePayment::create([
            'invoice_id' => $partial->id, 'amount' => 5000, 'payment_date' => '2026-12-12',
            'payment_method' => 'upi', 'reference_number' => 'SECRET-REF-1', 'created_by' => $admin->id,
        ]);

        // Marked paid with no payment rows: counts in full.
        $this->invoice($admin, $customer, 'INV-2', 8000, 'paid', '2026-11-15', '2026-11-30');
        // Covered by its project's own figures.
        $this->invoice($admin, $customer, 'INV-3', 30000, 'sent', '2026-12-03', '2026-12-31', $project->id);
        $this->invoice($admin, $customer, 'INV-4', 999, 'draft', '2026-12-04', '2026-12-31');

        $category = ExpenseCategory::create(['name' => 'Office', 'created_by' => $admin->id]);
        foreach ([[3000, 'approved'], [700, 'pending'], [100, 'rejected']] as [$amount, $status]) {
            Expense::create([
                'user_id' => $admin->id, 'category_id' => $category->id, 'amount' => $amount,
                'expense_date' => '2026-12-08', 'status' => $status, 'description' => 'Test',
            ]);
        }

        Payroll::create([
            'user_id' => $admin->id, 'payroll_month' => 12, 'payroll_year' => 2026,
            'payroll_code' => 'PAY-T-1', 'net_salary' => 25000,
            'payment_status' => 'paid', 'payment_date' => '2026-12-01',
        ]);

        return $customer;
    }

    private function invoice(User $admin, Customer $customer, string $number, float $total, string $status, string $date, string $due, ?int $projectId = null): Invoice
    {
        return Invoice::create([
            'invoice_number' => $number, 'customer_id' => $customer->id, 'project_id' => $projectId,
            'invoice_date' => $date, 'due_date' => $due, 'subtotal' => $total,
            'total_amount' => $total, 'status' => $status, 'created_by' => $admin->id,
        ]);
    }
}
