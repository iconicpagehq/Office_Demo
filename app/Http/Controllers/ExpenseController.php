<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreExpenseRequest;
use App\Http\Requests\UpdateExpenseRequest;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class ExpenseController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Expense::class);

        $query = Expense::with(['category', 'user']);

        // Data scope. No-op for the admin.
        $query->applyDataScope($request->user(), 'expenses');

        // Apply filters
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('date_from')) {
            $query->where('expense_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('expense_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhereHas('category', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $expenses = $query->latest('expense_date')->paginate(15);
        $categories = ExpenseCategory::orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'expenses' => $expenses->through(fn (Expense $expense) => $this->expenseSummary($expense)),
                'categories' => $this->categoryOptions($categories),
                'statuses' => $this->statusOptions(),
                'abilities' => [
                    'create' => $request->user()->can('create', Expense::class),
                    'approve' => $request->user()->can('approveAny', Expense::class),
                ],
            ]]);
        }

        return view('expenses.index', compact('expenses', 'categories'));
    }

    /**
     * Display pending expenses.
     */
    public function pending(Request $request)
    {
        $this->authorize('approveAny', Expense::class);

        $query = Expense::where('status', 'pending')->with(['category', 'user']);

        // An approver still only sees what their scope allows.
        $query->applyDataScope($request->user(), 'expenses');

        // Apply filters
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        if ($request->filled('date_from')) {
            $query->where('expense_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('expense_date', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhereHas('category', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    })
                    ->orWhereHas('user', function ($q) use ($search) {
                        $q->where('name', 'like', "%{$search}%");
                    });
            });
        }

        $expenses = $query->latest('expense_date')->paginate(15);
        $categories = ExpenseCategory::orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'expenses' => $expenses->through(fn (Expense $expense) => $this->expenseSummary($expense)),
                'categories' => $this->categoryOptions($categories),
                'abilities' => [
                    'create' => $request->user()->can('create', Expense::class),
                    'approve' => true,
                ],
            ]]);
        }

        return view('expenses.index', compact('expenses', 'categories'))->with('title', 'Pending Expenses');
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create(Request $request)
    {
        $this->authorize('create', Expense::class);

        $categories = ExpenseCategory::orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'categories' => $this->categoryOptions($categories),
                'defaults' => ['expense_date' => now()->toDateString()],
                'abilities' => ['create' => true],
            ]]);
        }

        return view('expenses.create', compact('categories'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(StoreExpenseRequest $request)
    {
        $this->authorize('create', Expense::class);

        $data = $request->validated();

        // Handle receipt upload
        if ($request->hasFile('receipt')) {
            $data['receipt'] = $request->file('receipt')->store('expense-receipts', 'public');
        }

        $user = Auth::user();
        $autoApprove = $user && ($user->isHr() || $user->isAdmin());

        $data['user_id'] = $user->id;
        $data['status'] = $autoApprove ? 'approved' : 'pending';
        if ($autoApprove) {
            $data['approved_by'] = $user->id;
            $data['approved_at'] = now();
        }

        $expense = Expense::create($data);

        $message = $autoApprove
            ? 'Expense recorded and approved.'
            : 'Expense submitted successfully. Waiting for approval.';

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['id' => $expense->id, 'redirect' => '/expenses/' . $expense->id],
            ], 201);
        }

        return redirect()->route('expenses.index')
            ->with('success', $message);
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, Expense $expense)
    {
        $this->authorize('view', $expense);

        $expense->load(['category', 'user', 'approver']);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'expense' => $this->expenseDetail($expense, $request->user()),
            ]]);
        }

        return view('expenses.show', compact('expense'));
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Expense $expense)
    {
        $this->authorize('update', $expense);

        if (!$expense->isPending()) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Only pending expenses can be edited.'], 422);
            }

            return redirect()->route('expenses.show', $expense)
                ->with('error', 'Only pending expenses can be edited.');
        }

        $categories = ExpenseCategory::orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'expense' => $this->expenseFormData($expense),
                'categories' => $this->categoryOptions($categories),
            ]]);
        }

        return view('expenses.edit', compact('expense', 'categories'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateExpenseRequest $request, Expense $expense)
    {
        $this->authorize('update', $expense);

        if (!$expense->isPending()) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Only pending expenses can be edited.'], 422);
            }

            return redirect()->route('expenses.show', $expense)
                ->with('error', 'Only pending expenses can be edited.');
        }

        $data = $request->validated();

        // Handle receipt upload
        if ($request->hasFile('receipt')) {
            // Delete old receipt if exists
            if ($expense->receipt) {
                Storage::disk('public')->delete($expense->receipt);
            }
            $data['receipt'] = $request->file('receipt')->store('expense-receipts', 'public');
        }

        $expense->update($data);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Expense updated successfully.',
                'data' => ['id' => $expense->id, 'redirect' => '/expenses/' . $expense->id],
            ]);
        }

        return redirect()->route('expenses.index')
            ->with('success', 'Expense updated successfully.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, Expense $expense)
    {
        $this->authorize('delete', $expense);

        if (!$expense->isPending()) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Only pending expenses can be deleted.'], 422);
            }

            return redirect()->route('expenses.index')
                ->with('error', 'Only pending expenses can be deleted.');
        }

        // Delete receipt if exists
        if ($expense->receipt) {
            Storage::disk('public')->delete($expense->receipt);
        }

        $expense->delete();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Expense deleted successfully.',
                'data' => ['redirect' => '/expenses'],
            ]);
        }

        return redirect()->route('expenses.index')
            ->with('success', 'Expense deleted successfully.');
    }

    /**
     * Display expense reports with charts (Admin only).
     */
    public function reports(Request $request)
    {
        // CHANGED from: if (!$user->isAdmin()) abort(403)
        // Now expressed as a permission, so any role granted expenses.export
        // can reach it. Admin is unaffected via Gate::before.
        $this->authorize('export', Expense::class);

        $user = $request->user();

        // Get date range filters
        $dateFrom = $request->get('date_from', now()->startOfMonth()->toDateString());
        $dateTo = $request->get('date_to', now()->endOfMonth()->toDateString());

        // Expenses by category
        $expensesByCategory = Expense::whereBetween('expense_date', [$dateFrom, $dateTo])
            ->applyDataScope($user, 'expenses')
            ->selectRaw('category_id, SUM(amount) as total')
            ->groupBy('category_id')
            ->with('category')
            ->get();

        // Expenses by status
        $expensesByStatus = Expense::whereBetween('expense_date', [$dateFrom, $dateTo])
            ->applyDataScope($user, 'expenses')
            ->selectRaw('status, SUM(amount) as total, COUNT(*) as count')
            ->groupBy('status')
            ->get();

        // Monthly trends
        $monthlyTrends = Expense::whereBetween('expense_date', [$dateFrom, $dateTo])
            ->applyDataScope($user, 'expenses')
            ->selectRaw(\App\Support\MonthExpression::for('expense_date').' as month, SUM(amount) as total')
            ->groupBy('month')
            ->orderBy('month')
            ->get();

        // Total statistics (respect the same data scope as the breakdowns)
        $scoped = fn () => Expense::whereBetween('expense_date', [$dateFrom, $dateTo])
            ->applyDataScope($user, 'expenses');

        $totalExpenses = $scoped()->sum('amount');
        $totalPending = $scoped()->where('status', 'pending')->sum('amount');
        $totalApproved = $scoped()->where('status', 'approved')->sum('amount');
        $totalRejected = $scoped()->where('status', 'rejected')->sum('amount');

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'totals' => [
                    'total' => (float) $totalExpenses,
                    'pending' => (float) $totalPending,
                    'approved' => (float) $totalApproved,
                    'rejected' => (float) $totalRejected,
                ],
                'by_category' => $expensesByCategory->map(fn ($row) => [
                    'id' => $row->category_id,
                    'name' => $row->category?->name ?? 'Uncategorized',
                    'total' => (float) $row->total,
                ])->values(),
                'by_status' => $expensesByStatus->map(fn ($row) => [
                    'status' => $row->status,
                    'label' => ucfirst($row->status),
                    'total' => (float) $row->total,
                    'count' => (int) $row->count,
                ])->values(),
                'monthly' => $monthlyTrends->map(fn ($row) => [
                    'month' => $row->month,
                    'total' => (float) $row->total,
                ])->values(),
            ]]);
        }

        return view('expenses.reports', compact(
            'expensesByCategory',
            'expensesByStatus',
            'monthlyTrends',
            'totalExpenses',
            'totalPending',
            'totalApproved',
            'totalRejected',
            'dateFrom',
            'dateTo'
        ));
    }

    /** @return array<string, string> */
    private function statusOptions(): array
    {
        return [
            'pending' => 'Pending',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
        ];
    }

    private function categoryOptions($categories): array
    {
        return $categories->map(fn (ExpenseCategory $category) => [
            'id' => $category->id,
            'name' => $category->name,
            'is_custom' => (bool) $category->is_custom,
        ])->values()->all();
    }

    private function expenseSummary(Expense $expense): array
    {
        return [
            'id' => $expense->id,
            'category_id' => $expense->category_id,
            'category' => $expense->relationLoaded('category') && $expense->category
                ? ['id' => $expense->category->id, 'name' => $expense->category->name]
                : null,
            'ai_tool' => $expense->ai_tool,
            'amount' => (float) $expense->amount,
            'description' => $expense->description,
            'expense_date' => optional($expense->expense_date)->toDateString(),
            'status' => $expense->status,
            'receipt' => $expense->receipt,
            'receipt_url' => $expense->receipt ? asset('storage/' . $expense->receipt) : null,
            'receipt_is_image' => $this->receiptIsImage($expense->receipt),
            'user' => $expense->relationLoaded('user') && $expense->user ? [
                'id' => $expense->user->id,
                'name' => $expense->user->name,
                'emp_id' => $expense->user->emp_id,
                'designation' => $expense->user->designation,
                'department' => $expense->user->department,
            ] : null,
            'approver_name' => $expense->relationLoaded('approver') ? $expense->approver?->name : null,
            'approved_at' => optional($expense->approved_at)?->toIso8601String(),
            'rejection_reason' => $expense->rejection_reason,
            'created_at' => optional($expense->created_at)?->toIso8601String(),
        ];
    }

    private function expenseDetail(Expense $expense, User $user): array
    {
        return $this->expenseSummary($expense) + [
            'abilities' => [
                'update' => $expense->isPending() && $user->can('update', $expense),
                'delete' => $expense->isPending() && $user->can('delete', $expense),
                'approve' => $expense->isPending() && $user->can('approve', $expense),
            ],
        ];
    }

    private function expenseFormData(Expense $expense): array
    {
        return [
            'id' => $expense->id,
            'category_id' => $expense->category_id,
            'ai_tool' => $expense->ai_tool,
            'amount' => (float) $expense->amount,
            'description' => $expense->description,
            'expense_date' => optional($expense->expense_date)->toDateString(),
            'receipt_url' => $expense->receipt ? asset('storage/' . $expense->receipt) : null,
            'receipt_is_image' => $this->receiptIsImage($expense->receipt),
        ];
    }

    private function receiptIsImage(?string $receipt): bool
    {
        if (!$receipt) {
            return false;
        }

        return (bool) preg_match('/\.(jpe?g|png|gif|webp)$/i', $receipt);
    }
}
