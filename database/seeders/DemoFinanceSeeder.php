<?php

namespace Database\Seeders;

use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use App\Models\Service;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoFinanceSeeder extends Seeder
{
    public function run(): void
    {
        $adminId = User::where('email', 'admin@iconicpages.com')->value('id') ?? 1;
        $salesManagerId = User::where('email', DemoUserSeeder::email('sales_manager'))->value('id') ?? $adminId;

        $this->seedInvoices($salesManagerId);
        $this->seedExpenses($adminId);
    }

    protected function seedInvoices(int $salesManagerId): void
    {
        $invoices = [
            [
                'number' => 'INV-2026-1001', 'customer' => 'nova', 'issued' => -45, 'due' => -30, 'status' => 'paid', 'discount' => 2000,
                'items' => [['service' => 'Social Media Management', 'qty' => 1], ['service' => 'Paid Ads Management', 'qty' => 1]],
                'payments' => [['fraction' => 1, 'days' => -32, 'method' => 'bank_transfer', 'ref' => 'NEFT-1001']],
            ],
            [
                'number' => 'INV-2026-1002', 'customer' => 'apex', 'issued' => -30, 'due' => -5, 'status' => 'paid', 'discount' => 5000,
                'items' => [['service' => 'Website Development', 'qty' => 1]],
                'payments' => [['fraction' => 1, 'days' => -8, 'method' => 'bank_transfer', 'ref' => 'NEFT-1002']],
            ],
            [
                'number' => 'INV-2026-1003', 'customer' => 'sunrise', 'issued' => -25, 'due' => 5, 'status' => 'partial', 'discount' => 0,
                'items' => [['service' => 'Brand Identity Design', 'qty' => 1], ['service' => 'Content Writing', 'qty' => 1]],
                'payments' => [['fraction' => 0.5, 'days' => -10, 'method' => 'upi', 'ref' => 'UPI-1003']],
            ],
            [
                'number' => 'INV-2026-1004', 'customer' => 'bloom', 'issued' => -20, 'due' => -5, 'status' => 'paid', 'discount' => 0,
                'items' => [['service' => 'Social Media Management', 'qty' => 1]],
                'payments' => [['fraction' => 1, 'days' => -6, 'method' => 'bank_transfer', 'ref' => 'NEFT-1004']],
            ],
            [
                'number' => 'INV-2026-1005', 'customer' => 'technova', 'issued' => -18, 'due' => -3, 'status' => 'overdue', 'discount' => 0,
                'items' => [['service' => 'SEO Retainer', 'qty' => 1], ['service' => 'Monthly Performance Report', 'qty' => 1]],
                'payments' => [],
            ],
            [
                'number' => 'INV-2026-1006', 'customer' => 'urban', 'issued' => -12, 'due' => 3, 'status' => 'partial', 'discount' => 0,
                'items' => [['service' => 'Website Development', 'qty' => 1]],
                'payments' => [['fraction' => 0.4, 'days' => -4, 'method' => 'bank_transfer', 'ref' => 'NEFT-1006']],
            ],
            [
                'number' => 'INV-2026-1007', 'customer' => 'greenleaf', 'issued' => -35, 'due' => -20, 'status' => 'overdue', 'discount' => 0,
                'items' => [['service' => 'Social Media Management', 'qty' => 1], ['service' => 'Content Writing', 'qty' => 1]],
                'payments' => [],
            ],
            [
                'number' => 'INV-2026-1008', 'customer' => 'skyline', 'issued' => -7, 'due' => 10, 'status' => 'sent', 'discount' => 0,
                'items' => [['service' => 'Paid Ads Management', 'qty' => 1]],
                'payments' => [],
            ],
            [
                'number' => 'INV-2026-1009', 'customer' => 'nova', 'issued' => -3, 'due' => 15, 'status' => 'draft', 'discount' => 0,
                'items' => [['service' => 'Content Writing', 'qty' => 1]],
                'payments' => [],
            ],
            [
                'number' => 'INV-2026-1010', 'customer' => 'apex', 'issued' => -60, 'due' => -35, 'status' => 'paid', 'discount' => 0,
                'items' => [['service' => 'Social Media Management', 'qty' => 2]],
                'payments' => [['fraction' => 1, 'days' => -38, 'method' => 'bank_transfer', 'ref' => 'NEFT-1010']],
            ],
            [
                'number' => 'INV-2026-1011', 'customer' => 'sunrise', 'issued' => -5, 'due' => 12, 'status' => 'sent', 'discount' => 0,
                'items' => [['service' => 'SEO Retainer', 'qty' => 1]],
                'payments' => [],
            ],
        ];

        foreach ($invoices as $spec) {
            $customerId = DemoSalesSeeder::customerId($spec['customer']);

            if (! $customerId) {
                continue;
            }

            $subtotal = 0.0;
            $items = [];

            foreach ($spec['items'] as $index => $item) {
                $service = Service::where('name', $item['service'])->first();

                if (! $service) {
                    continue;
                }

                $lineTotal = round((float) $service->rate * $item['qty'], 2);
                $subtotal += $lineTotal;
                $items[] = [
                    'service_id' => $service->id,
                    'description' => $service->name,
                    'quantity' => $item['qty'],
                    'unit_price' => (float) $service->rate,
                    'total' => $lineTotal,
                    'item_order' => $index,
                ];
            }

            $tax = round($subtotal * 0.18, 2);
            $total = round($subtotal + $tax - $spec['discount'], 2);
            $invoiceDate = now()->addDays($spec['issued'])->startOfDay();

            $invoice = Invoice::updateOrCreate(
                ['invoice_number' => $spec['number']],
                [
                    'customer_id' => $customerId,
                    'invoice_date' => $invoiceDate->toDateString(),
                    'due_date' => now()->addDays($spec['due'])->toDateString(),
                    'subtotal' => round($subtotal, 2),
                    'tax_amount' => $tax,
                    'discount_amount' => $spec['discount'],
                    'total_amount' => $total,
                    'status' => $spec['status'],
                    'payment_terms' => 'Payment due within 15 days of the invoice date.',
                    'notes' => 'Demo invoice generated by the seeder.',
                    'created_by' => $salesManagerId,
                ]
            );

            if (! $invoice->items()->exists()) {
                foreach ($items as $item) {
                    InvoiceItem::create($item + ['invoice_id' => $invoice->id]);
                }
            }

            foreach ($spec['payments'] as $payment) {
                InvoicePayment::firstOrCreate(
                    ['invoice_id' => $invoice->id, 'reference_number' => $payment['ref']],
                    [
                        'amount' => round($total * $payment['fraction'], 2),
                        'payment_date' => now()->addDays($payment['days'])->toDateString(),
                        'payment_method' => $payment['method'],
                        'notes' => 'Demo payment recorded by the seeder.',
                        'created_by' => $salesManagerId,
                    ]
                );
            }
        }
    }

    protected function seedExpenses(int $adminId): void
    {
        $categories = ExpenseCategory::pluck('id', 'name');
        $fallbackCategoryId = $categories['Others'] ?? $categories->first();

        $expenses = [
            ['user' => 'sales_exec', 'category' => 'Travel Expense', 'amount' => 850.00, 'description' => 'Cab to the Nova Retail office for a proposal meeting.', 'days' => -3, 'status' => 'approved'],
            ['user' => 'sales_tl', 'category' => 'Trip Expense', 'amount' => 4200.00, 'description' => 'Two-day client visit to Pune for Sunrise Foods.', 'days' => -6, 'status' => 'approved'],
            ['user' => 'marketing_exec', 'category' => 'AI tools', 'amount' => 1999.00, 'description' => 'Monthly AI image and copy assistant subscription.', 'days' => -8, 'status' => 'approved'],
            ['user' => 'marketing_intern', 'category' => 'Others', 'amount' => 720.00, 'description' => 'Props purchased for the Nova Living product shoot.', 'days' => -2, 'status' => 'pending'],
            ['user' => 'dev_senior', 'category' => 'AI tools', 'amount' => 2999.00, 'description' => 'AI coding assistant annual plan instalment.', 'days' => -5, 'status' => 'pending'],
            ['user' => 'dev_mid', 'category' => 'Travel Expense', 'amount' => 340.00, 'description' => 'Auto fare to the Apex Fitness office for a requirement workshop.', 'days' => -9, 'status' => 'approved'],
            ['user' => 'hr_exec', 'category' => 'Others', 'amount' => 1500.00, 'description' => 'Team lunch for the November onboarding batch.', 'days' => -4, 'status' => 'rejected'],
            ['user' => 'sales_intern', 'category' => 'Travel Expense', 'amount' => 260.00, 'description' => 'Metro and auto fare for a client document pickup.', 'days' => -1, 'status' => 'pending'],
            ['user' => 'marketing_manager', 'category' => 'Trip Expense', 'amount' => 6500.00, 'description' => 'Mumbai trip for the Nova Living quarterly review.', 'days' => -12, 'status' => 'approved'],
            ['user' => 'dev_intern', 'category' => 'AI tools', 'amount' => 999.00, 'description' => 'AI code review tool monthly plan.', 'days' => -7, 'status' => 'pending'],
        ];

        foreach ($expenses as $expense) {
            $userId = User::where('email', DemoUserSeeder::email($expense['user']))->value('id');

            if (! $userId) {
                continue;
            }

            $categoryId = $categories[$expense['category']] ?? $fallbackCategoryId;
            $expenseDate = now()->addDays($expense['days'])->toDateString();
            $approved = $expense['status'] === 'approved';
            $rejected = $expense['status'] === 'rejected';

            Expense::firstOrCreate(
                [
                    'user_id' => $userId,
                    'description' => $expense['description'],
                    'expense_date' => $expenseDate,
                ],
                [
                    'category_id' => $categoryId,
                    'amount' => $expense['amount'],
                    'status' => $expense['status'],
                    'approved_by' => ($approved || $rejected) ? $adminId : null,
                    'approved_at' => ($approved || $rejected) ? now()->addDays($expense['days'] + 1) : null,
                    'rejection_reason' => $rejected ? 'Please include the itemised bill for team meals.' : null,
                ]
            );
        }
    }
}