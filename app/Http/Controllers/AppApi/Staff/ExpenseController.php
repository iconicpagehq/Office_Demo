<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\Employee\MyExpenseController;
use App\Models\Expense;
use Illuminate\Http\Request;

class ExpenseController extends BaseApiController
{
    public function index(Request $request, MyExpenseController $myExpenses)
    {
        $request->headers->set('Accept', 'application/json');

        return $myExpenses->index($request);
    }

    public function store(Request $request, MyExpenseController $myExpenses)
    {
        $request->headers->set('Accept', 'application/json');

        return $myExpenses->store($request);
    }

    public function destroy(Request $request, Expense $expense, MyExpenseController $myExpenses)
    {
        $request->headers->set('Accept', 'application/json');

        return $myExpenses->destroy($request, $expense);
    }
}
