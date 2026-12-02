<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ExpenseController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request)
    {
        $query = Expense::with(['category', 'user'])
            ->applyDataScope($request->user(), 'expenses');

        $this->applyFilters($query, $request);

        $expenses = $query->latest('expense_date')->latest('id')->paginate($this->perPage($request));

        return $this->paginated(
            $expenses,
            $expenses->getCollection()->map(fn (Expense $expense) => $this->expensePayload($expense))->values()->all(),
            'Expenses loaded.'
        );
    }

    public function pending(Request $request)
    {
        $query = Expense::with(['category', 'user'])
            ->where('status', 'pending')
            ->applyDataScope($request->user(), 'expenses');

        $this->applyFilters($query, $request);

        $expenses = $query->latest('expense_date')->paginate($this->perPage($request));

        return $this->paginated(
            $expenses,
            $expenses->getCollection()->map(fn (Expense $expense) => $this->expensePayload($expense))->values()->all(),
            'Pending expenses loaded.'
        );
    }

    public function stats(Request $request)
    {
        $base = Expense::query()->applyDataScope($request->user(), 'expenses');

        return $this->sendResponse([
            'total' => (clone $base)->count(),
            'pending' => (clone $base)->where('status', 'pending')->count(),
            'approved' => (clone $base)->where('status', 'approved')->count(),
            'rejected' => (clone $base)->where('status', 'rejected')->count(),
            'amount_pending' => (float) (clone $base)->where('status', 'pending')->sum('amount'),
            'amount_approved_this_month' => (float) (clone $base)
                ->where('status', 'approved')
                ->whereBetween('expense_date', [now()->startOfMonth(), now()->endOfMonth()])
                ->sum('amount'),
        ], 'Expense statistics loaded.');
    }

    public function show(Request $request, Expense $expense)
    {
        $this->ensureVisible($request, $expense);

        $expense->load(['category', 'user', 'approver']);

        return $this->sendResponse([
            ...$this->expensePayload($expense),
            'approver' => $this->userBrief($expense->approver),
        ], 'Expense loaded.');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'category_id' => 'required|exists:expense_categories,id',
            'ai_tool' => 'nullable|string|max:255',
            'amount' => 'required|numeric|min:0.01|max:999999999',
            'description' => 'required|string|max:2000',
            'expense_date' => 'required|date|before_or_equal:today',
            'receipt' => 'nullable|file|max:10240|mimes:png,jpg,jpeg,webp,pdf',
        ]);

        if ($request->hasFile('receipt')) {
            $validated['receipt'] = $request->file('receipt')->store('expense-receipts', 'public');
        }

        $expense = Expense::create([
            ...$validated,
            'user_id' => $request->user()->id,
            'status' => 'pending',
        ]);

        return $this->sendResponse(
            $this->expensePayload($expense->load(['category', 'user'])),
            'Expense submitted for approval.',
            201
        );
    }

    public function update(Request $request, Expense $expense)
    {
        $this->ensureVisible($request, $expense);

        if (! $expense->isPending()) {
            return $this->sendError('Only pending expenses can be edited.', [], 409);
        }

        $validated = $request->validate([
            'category_id' => 'sometimes|required|exists:expense_categories,id',
            'ai_tool' => 'nullable|string|max:255',
            'amount' => 'sometimes|required|numeric|min:0.01|max:999999999',
            'description' => 'sometimes|required|string|max:2000',
            'expense_date' => 'sometimes|required|date|before_or_equal:today',
            'receipt' => 'nullable|file|max:10240|mimes:png,jpg,jpeg,webp,pdf',
        ]);

        if ($request->hasFile('receipt')) {
            if ($expense->receipt) {
                Storage::disk('public')->delete($expense->receipt);
            }
            $validated['receipt'] = $request->file('receipt')->store('expense-receipts', 'public');
        }

        $expense->update($validated);

        return $this->sendResponse(
            $this->expensePayload($expense->fresh()->load(['category', 'user'])),
            'Expense updated.'
        );
    }

    public function destroy(Request $request, Expense $expense)
    {
        $this->ensureVisible($request, $expense);

        if (! $expense->isPending()) {
            return $this->sendError('Only pending expenses can be deleted.', [], 409);
        }

        if ($expense->receipt) {
            Storage::disk('public')->delete($expense->receipt);
        }

        $expense->delete();

        return $this->sendResponse([], 'Expense deleted.');
    }

    public function decide(Request $request, Expense $expense)
    {
        $this->ensureVisible($request, $expense);

        if (! $expense->isPending()) {
            return $this->sendError('This expense has already been processed.', [], 409);
        }

        $validated = $request->validate([
            'action' => 'required|in:approve,reject',
            'rejection_reason' => 'required_if:action,reject|nullable|string|max:500',
        ]);

        if ($validated['action'] === 'approve') {
            $expense->update([
                'status' => 'approved',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);
        } else {
            $expense->update([
                'status' => 'rejected',
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
                'rejection_reason' => $validated['rejection_reason'],
            ]);
        }

        return $this->sendResponse(
            $this->expensePayload($expense->fresh()->load(['category', 'user'])),
            $validated['action'] === 'approve' ? 'Expense approved.' : 'Expense rejected.'
        );
    }

    public function categories()
    {
        $categories = ExpenseCategory::orderBy('name')->get(['id', 'name', 'description']);

        return $this->sendResponse($categories, 'Expense categories loaded.');
    }

    private function applyFilters($query, Request $request): void
    {
        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('date_from')) {
            $query->whereDate('expense_date', '>=', $request->query('date_from'));
        }

        if ($request->filled('date_to')) {
            $query->whereDate('expense_date', '<=', $request->query('date_to'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($inner) use ($search) {
                $inner->where('description', 'like', "%{$search}%")
                    ->orWhere('ai_tool', 'like', "%{$search}%")
                    ->orWhereHas('category', fn ($category) => $category->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('user', fn ($user) => $user->where('name', 'like', "%{$search}%"));
            });
        }
    }

    private function ensureVisible(Request $request, Expense $expense): void
    {
        $visible = Expense::query()
            ->applyDataScope($request->user(), 'expenses')
            ->whereKey($expense->getKey())
            ->exists();

        abort_unless($visible, 404);
    }
}