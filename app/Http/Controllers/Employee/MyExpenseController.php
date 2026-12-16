<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class MyExpenseController extends Controller
{
    /**
     * Display personal expense reimbursement requests for the logged-in user.
     */
    public function index(Request $request)
    {
        if ($request->user()?->isAdmin()) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Admin accounts review and manage organization expenses.',
                ], 403);
            }

            return redirect()->route('expenses.index')->with('info', 'Admin accounts review and manage organization expenses.');
        }

        abort_unless(Gate::allows('my_expenses.view'), 403);

        $user = $request->user();

        $query = Expense::where('user_id', $user->id)
            ->with(['category', 'approver']);

        // Filter by status
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        // Filter by category
        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }

        // Filter by dates
        if ($request->filled('date_from')) {
            $query->where('expense_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->where('expense_date', '<=', $request->date_to);
        }

        // Search in description or category name
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhereHas('category', function ($catQuery) use ($search) {
                        $catQuery->where('name', 'like', "%{$search}%");
                    });
            });
        }

        // Summary statistics for this employee
        $allUserExpenses = Expense::where('user_id', $user->id)->get();
        $totalClaimed = (float) $allUserExpenses->sum('amount');
        $totalPending = (float) $allUserExpenses->where('status', 'pending')->sum('amount');
        $totalApproved = (float) $allUserExpenses->where('status', 'approved')->sum('amount');
        $totalRejected = (float) $allUserExpenses->where('status', 'rejected')->sum('amount');

        $countPending = $allUserExpenses->where('status', 'pending')->count();
        $countApproved = $allUserExpenses->where('status', 'approved')->count();
        $countRejected = $allUserExpenses->where('status', 'rejected')->count();

        $expenses = $query->latest('expense_date')->latest('id')->paginate(15);
        $categories = ExpenseCategory::orderBy('name')->get();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'summary' => [
                        'total_claimed' => $totalClaimed,
                        'total_pending' => $totalPending,
                        'total_approved' => $totalApproved,
                        'total_rejected' => $totalRejected,
                        'count_pending' => $countPending,
                        'count_approved' => $countApproved,
                        'count_rejected' => $countRejected,
                    ],
                    'expenses' => [
                        'data' => $expenses->getCollection()->map(fn (Expense $e) => [
                            'id' => $e->id,
                            'amount' => (float) $e->amount,
                            'expense_date' => $e->expense_date?->toDateString(),
                            'description' => $e->description,
                            'ai_tool' => $e->ai_tool,
                            'status' => $e->status,
                            'rejection_reason' => $e->rejection_reason,
                            'receipt_url' => $e->receipt ? asset('storage/' . $e->receipt) : null,
                            'category' => $e->category ? ['id' => $e->category->id, 'name' => $e->category->name] : null,
                            'approver' => $e->approver ? ['id' => $e->approver->id, 'name' => $e->approver->name] : null,
                            'can_cancel' => $e->isPending(),
                            'created_at' => $e->created_at?->toIso8601String(),
                        ])->values(),
                        'meta' => [
                            'current_page' => $expenses->currentPage(),
                            'last_page' => $expenses->lastPage(),
                            'per_page' => $expenses->perPage(),
                            'total' => $expenses->total(),
                        ],
                    ],
                    'categories' => $categories->map(fn (ExpenseCategory $c) => [
                        'id' => $c->id,
                        'name' => $c->name,
                    ])->values(),
                    'abilities' => [
                        'create' => Gate::allows('my_expenses.create'),
                    ],
                ],
            ]);
        }

        return view('employee.expenses.index', compact(
            'expenses',
            'categories',
            'totalClaimed',
            'totalPending',
            'totalApproved',
            'totalRejected',
            'countPending',
            'countApproved',
            'countRejected'
        ));
    }

    /**
     * Submit a new expense reimbursement request.
     */
    public function store(Request $request)
    {
        if ($request->user()?->isAdmin()) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Admin accounts do not submit personal reimbursement requests.',
                ], 403);
            }

            return redirect()->route('expenses.index')->with('info', 'Admin accounts do not submit personal reimbursement requests.');
        }

        abort_unless(Gate::allows('my_expenses.create'), 403);

        $validated = $request->validate([
            'category_id' => ['required', 'exists:expense_categories,id'],
            'ai_tool' => ['nullable', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999.99'],
            'expense_date' => ['required', 'date', 'before_or_equal:today'],
            'description' => ['required', 'string', 'max:1000'],
            'receipt' => ['nullable', 'file', 'mimes:jpeg,png,jpg,gif,webp,pdf', 'max:10240'],
        ]);

        $receiptPath = null;
        if ($request->hasFile('receipt')) {
            $receiptPath = $request->file('receipt')->store('expense-receipts', 'public');
        }

        $user = $request->user();
        $autoApprove = $user->isHr();

        $expense = Expense::create([
            'user_id' => $user->id,
            'category_id' => $validated['category_id'],
            'ai_tool' => $validated['ai_tool'] ?? null,
            'amount' => $validated['amount'],
            'expense_date' => $validated['expense_date'],
            'description' => $validated['description'],
            'receipt' => $receiptPath,
            'status' => $autoApprove ? 'approved' : 'pending',
            'approved_by' => $autoApprove ? $user->id : null,
            'approved_at' => $autoApprove ? now() : null,
        ]);

        $message = $autoApprove
            ? 'Expense recorded and approved.'
            : 'Expense reimbursement request submitted successfully. Waiting for approval.';

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'data' => ['id' => $expense->id],
            ], 201);
        }

        return redirect()->route('my-expenses.index')
            ->with('success', $message);
    }

    /**
     * Cancel an expense reimbursement request (only if still pending).
     */
    public function destroy(Expense $expense, Request $request)
    {
        if ($request->user()?->isAdmin()) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Admin accounts manage organization expenses.'], 403);
            }

            return redirect()->route('expenses.index');
        }

        abort_unless(Gate::allows('my_expenses.create') || Gate::allows('my_expenses.view'), 403);

        if ((int) $expense->user_id !== (int) $request->user()->id) {
            abort(403, 'Unauthorized action.');
        }

        if (! $expense->isPending()) {
            if ($request->wantsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only pending expense claims can be cancelled.',
                ], 422);
            }

            return redirect()->route('my-expenses.index')
                ->with('error', 'Only pending expense claims can be cancelled.');
        }

        if ($expense->receipt) {
            Storage::disk('public')->delete($expense->receipt);
        }

        $expense->delete();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Expense reimbursement request cancelled successfully.',
            ]);
        }

        return redirect()->route('my-expenses.index')
            ->with('success', 'Expense reimbursement request cancelled successfully.');
    }
}
