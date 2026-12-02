<?php

namespace App\Http\Controllers;

use App\Models\ExpenseCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ExpenseCategoryController extends Controller
{
    /**
     * Display a listing of expense categories.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', ExpenseCategory::class);
        $categories = ExpenseCategory::with('creator')
            ->applyDataScope(auth()->user(), 'expense_categories')
            ->orderBy('is_custom')
            ->orderBy('name')
            ->paginate(20);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'categories' => $categories->through(fn (ExpenseCategory $category) => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'description' => $category->description,
                    'is_custom' => (bool) $category->is_custom,
                    'creator_name' => $category->creator?->name,
                    'created_at' => optional($category->created_at)?->toIso8601String(),
                ]),
                'abilities' => ['create' => $request->user()->can('create', ExpenseCategory::class)],
            ]]);
        }

        return view('expenses.categories', compact('categories'));
    }

    /**
     * Store a newly created category.
     */
    public function store(Request $request)
    {
        $this->authorize('create', ExpenseCategory::class);
        $request->validate([
            'name' => 'required|string|max:255|unique:expense_categories,name',
            'description' => 'nullable|string|max:500',
        ]);

        $category = ExpenseCategory::create([
            'name' => $request->name,
            'description' => $request->description,
            'is_custom' => true,
            'created_by' => Auth::id(),
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Category created successfully.',
                'data' => ['id' => $category->id, 'redirect' => '/expense-categories'],
            ], 201);
        }

        return redirect()->route('expense-categories.index')
            ->with('success', 'Category created successfully.');
    }

    /**
     * Update the specified category.
     */
    public function update(Request $request, ExpenseCategory $expenseCategory)
    {
        $this->authorize('update', $expenseCategory);
        $request->validate([
            'name' => 'required|string|max:255|unique:expense_categories,name,' . $expenseCategory->id,
            'description' => 'nullable|string|max:500',
        ]);

        // Only allow editing custom categories
        if (!$expenseCategory->is_custom) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Predefined categories cannot be edited.'], 422);
            }

            return redirect()->route('expense-categories.index')
                ->with('error', 'Predefined categories cannot be edited.');
        }

        $expenseCategory->update([
            'name' => $request->name,
            'description' => $request->description,
        ]);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Category updated successfully.',
                'data' => ['redirect' => '/expense-categories'],
            ]);
        }

        return redirect()->route('expense-categories.index')
            ->with('success', 'Category updated successfully.');
    }

    /**
     * Remove the specified category.
     */
    public function destroy(Request $request, ExpenseCategory $expenseCategory)
    {
        $this->authorize('delete', $expenseCategory);
        // Only allow deleting custom categories
        if (!$expenseCategory->is_custom) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Predefined categories cannot be deleted.'], 422);
            }

            return redirect()->route('expense-categories.index')
                ->with('error', 'Predefined categories cannot be deleted.');
        }

        // Check if category has expenses
        if ($expenseCategory->expenses()->count() > 0) {
            if ($request->wantsJson()) {
                return response()->json(['success' => false, 'message' => 'Cannot delete category with existing expenses.'], 422);
            }

            return redirect()->route('expense-categories.index')
                ->with('error', 'Cannot delete category with existing expenses.');
        }

        $expenseCategory->delete();

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Category deleted successfully.',
                'data' => ['redirect' => '/expense-categories'],
            ]);
        }

        return redirect()->route('expense-categories.index')
            ->with('success', 'Category deleted successfully.');
    }
}
