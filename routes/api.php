<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| IMPORTANT: Prefix API route names with `api.` to avoid clashing with web
| resource route names like `customers.show` / `leads.index`, etc.
|
| These routes carry exactly the same permissions as their web equivalents, so
| a token client is never more privileged than a browser session.
|
| `active` logs out / blocks a deactivated user and revokes their tokens.
|
*/

Route::controller(AuthController::class)->group(function () {
    Route::post('login', 'login')->middleware('throttle:60,1');
});

// wa-gateway -> Laravel. Server-to-server, authenticated by the shared
// x-wa-webhook-secret header inside the controller. Deliberately outside the
// sanctum group: there is no user session on this call, and putting it inside
// would make an internal event depend on someone being logged in.
Route::post('wa/webhook', [\App\Http\Controllers\WaWebhookController::class, 'handle'])
    ->middleware('throttle:120,1');

// IMPORTANT: Prefix API route names with `api.` to avoid clashing with web
// resource route names like `customers.show` / `leads.index`, etc.
Route::middleware(['auth:sanctum', 'active', 'throttle:120,1'])->name('api.')->group(function () {
    Route::post('logout', [AuthController::class, 'logout']);

    // SPA shell + dashboard payload
    Route::get('bootstrap', [\App\Http\Controllers\Api\BootstrapController::class, 'index']);
    Route::get('dashboard', [\App\Http\Controllers\Api\DashboardController::class, 'index'])
        ->middleware('permission:dashboard.view');
    Route::get('dashboard/breakdown', [\App\Http\Controllers\Api\DashboardController::class, 'breakdown'])
        ->middleware('permission:dashboard.view');

    Route::get('/user', function (Request $request) {
        return $request->user();
    });

    // ---- Unified Personal Email Inbox (IMAP, strictly scoped to signed-in user) ----
    Route::get('email-inbox', [\App\Http\Controllers\Api\EmailInboxController::class, 'index']);
    Route::post('email-inbox/mailboxes', [\App\Http\Controllers\Api\EmailInboxController::class, 'storeMailbox']);
    Route::post('email-inbox/mailboxes/{mailbox}/sync', [\App\Http\Controllers\Api\EmailInboxController::class, 'syncMailbox']);
    Route::delete('email-inbox/mailboxes/{mailbox}', [\App\Http\Controllers\Api\EmailInboxController::class, 'destroyMailbox']);
    Route::post('email-inbox/sync-all', [\App\Http\Controllers\Api\EmailInboxController::class, 'syncAll']);
    Route::get('email-inbox/messages/{message}', [\App\Http\Controllers\Api\EmailInboxController::class, 'showMessage']);
    Route::patch('email-inbox/messages/{message}', [\App\Http\Controllers\Api\EmailInboxController::class, 'updateMessage']);

    // ---- Leads --------------------------------------------------------------
    Route::get('lead-sheets', [\App\Http\Controllers\Api\LeadSheetController::class, 'index'])
        ->middleware('permission:leads.view');
    Route::post('lead-sheets', [\App\Http\Controllers\Api\LeadSheetController::class, 'store'])
        ->middleware('permission:leads.create');
    Route::put('lead-sheets/{leadSheet}', [\App\Http\Controllers\Api\LeadSheetController::class, 'update'])
        ->middleware('permission:leads.create');
    Route::delete('lead-sheets/{leadSheet}', [\App\Http\Controllers\Api\LeadSheetController::class, 'destroy'])
        ->middleware('permission:leads.delete');
    Route::get('lead-sheets/{sheetKey}/dashboard', [\App\Http\Controllers\Api\LeadSheetController::class, 'sheetDashboard'])
        ->middleware('permission:leads.view');
    Route::get('leads/team-dashboard', [\App\Http\Controllers\Api\LeadSheetController::class, 'teamDashboard'])
        ->middleware('permission:leads.view');

    Route::get('leads/ids', [\App\Http\Controllers\Api\LeadController::class, 'ids'])
        ->middleware('permission:leads.view');
    Route::get('leads/push-options', [\App\Http\Controllers\Api\LeadController::class, 'pushOptions'])
        ->middleware('permission:leads.view');
    Route::get('leads/trash/list', [\App\Http\Controllers\Api\LeadController::class, 'trash'])
        ->middleware('permission:leads.view');
    Route::post('leads/{id}/restore', [\App\Http\Controllers\Api\LeadController::class, 'restore'])
        ->middleware('permission:leads.edit');
    Route::delete('leads/{id}/force-delete', [\App\Http\Controllers\Api\LeadController::class, 'forceDelete'])
        ->middleware('permission:leads.delete');
    Route::post('leads/{id}/convert', [\App\Http\Controllers\Api\LeadController::class, 'convertToCustomer'])
        ->middleware('permission:leads.convert');

    Route::get('leads/import/template', [\App\Http\Controllers\LeadController::class, 'downloadTemplate'])
        ->middleware('permission:leads.import');
    Route::post('leads/import', [\App\Http\Controllers\LeadController::class, 'bulkImportStore'])
        ->middleware('permission:leads.import');

    Route::apiResource('leads', \App\Http\Controllers\Api\LeadController::class)->only(['index', 'show'])
        ->middleware('permission:leads.view');
    Route::apiResource('leads', \App\Http\Controllers\Api\LeadController::class)->only(['store'])
        ->middleware('permission:leads.create');
    Route::apiResource('leads', \App\Http\Controllers\Api\LeadController::class)->only(['update'])
        ->middleware('permission:leads.edit');
    Route::apiResource('leads', \App\Http\Controllers\Api\LeadController::class)->only(['destroy'])
        ->middleware('permission:leads.delete');
    // (apiResource has no create route, so no /{lead}/create collision here.)

    // Lead actions shared with the web controllers (JSON responses).
    Route::patch('leads/{lead}/status', [\App\Http\Controllers\LeadController::class, 'updateStatus'])
        ->middleware('permission:leads.edit');
    Route::post('leads/bulk-reassign', [\App\Http\Controllers\LeadController::class, 'bulkReassign'])
        ->middleware('permission:leads.reassign');
    Route::post('leads/bulk-distribute', [\App\Http\Controllers\LeadController::class, 'bulkDistribute'])
        ->middleware('permission:leads.reassign');
    Route::post('leads/{lead}/reassign', [\App\Http\Controllers\LeadController::class, 'reassign'])
        ->middleware('permission:leads.reassign');
    Route::post('leads/{lead}/track-action', [\App\Http\Controllers\LeadController::class, 'trackAction'])
        ->middleware('permission:leads.edit');
    Route::post('leads/{lead}/notes', [\App\Http\Controllers\LeadNoteController::class, 'store'])
        ->middleware('permission:leads.notes.create');
    Route::delete('leads/{lead}/notes/{note}', [\App\Http\Controllers\LeadNoteController::class, 'destroy'])
        ->middleware('permission:leads.notes.delete');
    Route::post('leads/{lead}/followups', [\App\Http\Controllers\LeadFollowupController::class, 'store'])
        ->middleware('permission:followups.create');
    Route::post('leads/{lead}/followups/{followup}/complete', [\App\Http\Controllers\LeadFollowupController::class, 'complete'])
        ->middleware('permission:followups.edit');
    Route::post('leads/{lead}/followups/{followup}/reschedule', [\App\Http\Controllers\LeadFollowupController::class, 'reschedule'])
        ->middleware('permission:followups.edit');
    Route::post('leads/{lead}/followups/{followup}/cancel', [\App\Http\Controllers\LeadFollowupController::class, 'cancel'])
        ->middleware('permission:followups.edit');

    Route::get('assignable-users', function (Request $request, \App\Services\LeadHierarchyService $hierarchy) {
        $user = $request->user();

        return response()->json([
            'success' => true,
            'data' => $hierarchy->distributableUsers($user)->values(),
            'filter_users' => $hierarchy->filterableUsers($user)->values(),
            'meta' => $hierarchy->hierarchyMeta($user),
        ]);
    })->middleware('permission:leads.view');

    // ---- Tasks --------------------------------------------------------------
    Route::get('tasks/my-active', [\App\Http\Controllers\TaskController::class, 'myActiveTasks']);
    Route::get('tasks', [\App\Http\Controllers\TaskController::class, 'index']);
    Route::post('tasks', [\App\Http\Controllers\TaskController::class, 'store']);
    Route::get('tasks/{task}', [\App\Http\Controllers\TaskController::class, 'show'])->whereNumber('task');
    Route::match(['put', 'patch'], 'tasks/{task}', [\App\Http\Controllers\TaskController::class, 'update'])->whereNumber('task');
    Route::post('tasks/{task}/toggle', [\App\Http\Controllers\TaskController::class, 'toggleComplete'])->whereNumber('task');
    Route::post('tasks/{task}/subtasks', [\App\Http\Controllers\TaskSubtaskController::class, 'store'])->whereNumber('task');
    Route::match(['put', 'patch'], 'tasks/{task}/subtasks/{subtask}', [\App\Http\Controllers\TaskSubtaskController::class, 'update'])
        ->whereNumber('task')->whereNumber('subtask');
    Route::delete('tasks/{task}/subtasks/{subtask}', [\App\Http\Controllers\TaskSubtaskController::class, 'destroy'])
        ->whereNumber('task')->whereNumber('subtask');
    Route::patch('tasks/{task}/status', [\App\Http\Controllers\TaskController::class, 'updateStatus'])->whereNumber('task');
    Route::post('tasks/{task}/delegate', [\App\Http\Controllers\TaskController::class, 'delegate'])->whereNumber('task');
    Route::post('tasks/{task}/escalate', [\App\Http\Controllers\TaskController::class, 'escalate'])->whereNumber('task');
    Route::post('tasks/{task}/rework', [\App\Http\Controllers\TaskController::class, 'rework'])->whereNumber('task');
    Route::post('tasks/{task}/help-requests', [\App\Http\Controllers\TaskController::class, 'requestHelp'])->whereNumber('task');
    Route::post('tasks/{task}/help-requests/{helpRequest}/respond', [\App\Http\Controllers\TaskController::class, 'respondHelp'])->whereNumber('task');
    Route::post('tasks/{task}/collaborators', [\App\Http\Controllers\TaskController::class, 'addCollaborator'])->whereNumber('task');
    Route::delete('tasks/{task}/collaborators/{collaborator}', [\App\Http\Controllers\TaskController::class, 'removeCollaborator'])->whereNumber('task');
    Route::post('tasks/{task}/comments', [\App\Http\Controllers\TaskController::class, 'addComment'])->whereNumber('task');
    Route::delete('tasks/{task}/comments/{comment}', [\App\Http\Controllers\TaskController::class, 'deleteComment'])->whereNumber('task');
    Route::post('tasks/{task}/attachments', [\App\Http\Controllers\TaskController::class, 'uploadAttachment'])->whereNumber('task');
    Route::get('tasks/{task}/attachments/{attachment}/download', [\App\Http\Controllers\TaskController::class, 'downloadAttachment'])->whereNumber('task');
    Route::delete('tasks/{task}/attachments/{attachment}', [\App\Http\Controllers\TaskController::class, 'deleteAttachment'])->whereNumber('task');
    Route::post('tasks/{task}/review/submit', [\App\Http\Controllers\TaskController::class, 'submitForReview'])->whereNumber('task');
    Route::post('tasks/{task}/review/decide', [\App\Http\Controllers\TaskController::class, 'decideReview'])->whereNumber('task');
    Route::delete('tasks/{task}', [\App\Http\Controllers\TaskController::class, 'destroy'])->whereNumber('task');

    // ---- Projects -----------------------------------------------------------
    Route::get('projects', [\App\Http\Controllers\ProjectController::class, 'index']);
    Route::post('projects', [\App\Http\Controllers\ProjectController::class, 'store']);
    Route::get('projects/name-check', [\App\Http\Controllers\ProjectController::class, 'nameCheck']);
    Route::get('projects/{project}', [\App\Http\Controllers\ProjectController::class, 'show'])->whereNumber('project');
    Route::match(['put', 'patch'], 'projects/{project}', [\App\Http\Controllers\ProjectController::class, 'update'])->whereNumber('project');
    Route::delete('projects/{project}', [\App\Http\Controllers\ProjectController::class, 'destroy'])->whereNumber('project');
    Route::post('projects/{project}/deliver', [\App\Http\Controllers\ProjectController::class, 'toggleDelivered'])->whereNumber('project');
    Route::post('projects/{project}/client-visibility', [\App\Http\Controllers\ProjectController::class, 'updateClientVisibility'])->whereNumber('project');
    Route::post('projects/{project}/client-update', [\App\Http\Controllers\ProjectController::class, 'updateClientUpdate'])->whereNumber('project');
    Route::post('projects/{project}/updates', [\App\Http\Controllers\ProjectController::class, 'storeUpdate'])->whereNumber('project');
    Route::delete('projects/{project}/updates/{update}', [\App\Http\Controllers\ProjectController::class, 'destroyUpdate'])->whereNumber('project')->whereNumber('update');
    Route::post('projects/{project}/archive', [\App\Http\Controllers\ProjectController::class, 'toggleArchive'])->whereNumber('project');
    Route::post('projects/{project}/payments', [\App\Http\Controllers\ProjectController::class, 'storePayment'])->whereNumber('project');
    Route::delete('projects/{project}/payments/{payment}', [\App\Http\Controllers\ProjectController::class, 'destroyPayment'])->whereNumber('project')->whereNumber('payment');
    Route::post('projects/{project}/milestones', [\App\Http\Controllers\ProjectController::class, 'storeMilestone'])->whereNumber('project');
    Route::match(['put', 'patch'], 'projects/{project}/milestones/{milestone}', [\App\Http\Controllers\ProjectController::class, 'updateMilestone'])->whereNumber('project')->whereNumber('milestone');
    Route::delete('projects/{project}/milestones/{milestone}', [\App\Http\Controllers\ProjectController::class, 'destroyMilestone'])->whereNumber('project')->whereNumber('milestone');
    Route::post('projects/{project}/deliverables', [\App\Http\Controllers\ProjectController::class, 'storeDeliverable'])->whereNumber('project');
    Route::match(['put', 'patch'], 'projects/{project}/deliverables/{deliverable}', [\App\Http\Controllers\ProjectController::class, 'updateDeliverable'])->whereNumber('project')->whereNumber('deliverable');
    Route::delete('projects/{project}/deliverables/{deliverable}', [\App\Http\Controllers\ProjectController::class, 'destroyDeliverable'])->whereNumber('project')->whereNumber('deliverable');
    Route::post('projects/{project}/members', [\App\Http\Controllers\ProjectController::class, 'addMember'])->whereNumber('project');
    Route::match(['put', 'patch'], 'projects/{project}/members/{member}', [\App\Http\Controllers\ProjectController::class, 'updateMember'])->whereNumber('project')->whereNumber('member');
    Route::delete('projects/{project}/members/{member}', [\App\Http\Controllers\ProjectController::class, 'removeMember'])->whereNumber('project')->whereNumber('member');

    // ---- Profile ------------------------------------------------------------
    Route::middleware('staff')->group(function () {
        Route::get('profile', [\App\Http\Controllers\ProfileController::class, 'show']);
        Route::match(['put', 'patch'], 'profile', [\App\Http\Controllers\ProfileController::class, 'update']);
        Route::put('profile/password', [\App\Http\Controllers\ProfileController::class, 'updatePassword']);
        Route::post('profile/avatar', fn (Request $request) => app(\App\Http\Controllers\UserAvatarController::class)->update($request, $request->user()));
        Route::delete('profile/avatar', fn (Request $request) => app(\App\Http\Controllers\UserAvatarController::class)->destroy($request, $request->user()));

        // ---- Notifications --------------------------------------------------
        Route::get('notifications', [\App\Http\Controllers\NotificationController::class, 'index']);
        Route::post('notifications/mark-all-as-read', [\App\Http\Controllers\NotificationController::class, 'markAllAsRead']);
        Route::post('notifications/{id}/mark-as-read', [\App\Http\Controllers\NotificationController::class, 'markAsRead']);
        Route::post('notifications/{id}/mark-as-unread', [\App\Http\Controllers\NotificationController::class, 'markAsUnread']);
        Route::delete('notifications/{id}', [\App\Http\Controllers\NotificationController::class, 'destroy']);

        // ---- Confidential internal tickets ----------------------------------
        Route::get('tickets', [\App\Http\Controllers\InternalTicketController::class, 'index']);
        Route::get('tickets/create', [\App\Http\Controllers\InternalTicketController::class, 'create']);
        Route::post('tickets', [\App\Http\Controllers\InternalTicketController::class, 'store']);
        Route::get('tickets/{ticket}', [\App\Http\Controllers\InternalTicketController::class, 'show'])->whereNumber('ticket');
        Route::post('tickets/{ticket}/reply', [\App\Http\Controllers\InternalTicketController::class, 'reply'])->whereNumber('ticket');
        Route::post('tickets/{ticket}/resolve', [\App\Http\Controllers\InternalTicketController::class, 'resolve'])->whereNumber('ticket');
        Route::get('tickets/{ticket}/attachments/{attachment}/download', [\App\Http\Controllers\InternalTicketController::class, 'downloadAttachment'])->whereNumber('ticket');
    });

    // ---- Customers ----------------------------------------------------------
    Route::get('customers/services', [\App\Http\Controllers\Api\CustomerController::class, 'services'])
        ->middleware('permission:customers.create');
    Route::apiResource('customers', \App\Http\Controllers\Api\CustomerController::class)->only(['index', 'show'])
        ->middleware('permission:customers.view');
    Route::apiResource('customers', \App\Http\Controllers\Api\CustomerController::class)->only(['store'])
        ->middleware('permission:customers.create');
    Route::apiResource('customers', \App\Http\Controllers\Api\CustomerController::class)->only(['update'])
        ->middleware('permission:customers.edit');
    Route::apiResource('customers', \App\Http\Controllers\Api\CustomerController::class)->only(['destroy'])
        ->middleware('permission:customers.delete');
    Route::patch('customers/{customer}/mrr', [\App\Http\Controllers\Api\CustomerController::class, 'updateMrr'])
        ->whereNumber('customer')->middleware('permission:customers.edit');
    Route::patch('customers/{customer}/status', [\App\Http\Controllers\Api\CustomerController::class, 'toggleStatus'])
        ->whereNumber('customer')->middleware('permission:customers.edit');
    Route::post('customers/{customer}/contacts', [\App\Http\Controllers\Api\CustomerController::class, 'storeContact'])
        ->whereNumber('customer')->middleware('permission:customers.edit');
    Route::match(['put', 'patch'], 'customers/{customer}/contacts/{contact}', [\App\Http\Controllers\Api\CustomerController::class, 'updateContact'])
        ->whereNumber('customer')->whereNumber('contact')->middleware('permission:customers.edit');
    Route::delete('customers/{customer}/contacts/{contact}', [\App\Http\Controllers\Api\CustomerController::class, 'destroyContact'])
        ->whereNumber('customer')->whereNumber('contact')->middleware('permission:customers.edit');
    Route::post('customers/{customer}/payments', [\App\Http\Controllers\Api\CustomerController::class, 'storePayment'])
        ->whereNumber('customer')->middleware('permission:customers.view');
    Route::delete('customers/{customer}/payments/{payment}', [\App\Http\Controllers\Api\CustomerController::class, 'destroyPayment'])
        ->whereNumber('customer')->whereNumber('payment')->middleware('permission:customers.view');
    Route::get('customers/{customer}/onboarding', [\App\Http\Controllers\Api\CustomerController::class, 'onboarding'])
        ->whereNumber('customer')->middleware('permission:customers.view');
    Route::put('customers/{customer}/onboarding', [\App\Http\Controllers\Api\CustomerController::class, 'updateOnboarding'])
        ->whereNumber('customer')->middleware('permission:customers.edit');

    // ---- Invoices -----------------------------------------------------------
    Route::get('invoices', [\App\Http\Controllers\InvoiceController::class, 'index'])
        ->middleware('permission:invoices.view');
    Route::get('invoices/create', [\App\Http\Controllers\InvoiceController::class, 'create'])
        ->middleware('permission:invoices.create');
    Route::post('invoices', [\App\Http\Controllers\InvoiceController::class, 'store'])
        ->middleware('permission:invoices.create');
    Route::get('invoices/{invoice}', [\App\Http\Controllers\InvoiceController::class, 'show'])
        ->whereNumber('invoice')->middleware('permission:invoices.view');
    Route::get('invoices/{invoice}/edit', [\App\Http\Controllers\InvoiceController::class, 'edit'])
        ->whereNumber('invoice')->middleware('permission:invoices.edit');
    Route::match(['put', 'patch'], 'invoices/{invoice}', [\App\Http\Controllers\InvoiceController::class, 'update'])
        ->whereNumber('invoice')->middleware('permission:invoices.edit');
    Route::delete('invoices/{invoice}', [\App\Http\Controllers\InvoiceController::class, 'destroy'])
        ->whereNumber('invoice')->middleware('permission:invoices.delete');
    Route::post('invoices/{invoice}/send', [\App\Http\Controllers\InvoiceController::class, 'send'])
        ->whereNumber('invoice')->middleware('permission:invoices.send');
    Route::post('invoices/{invoice}/cancel', [\App\Http\Controllers\InvoiceController::class, 'cancel'])
        ->whereNumber('invoice')->middleware('permission:invoices.cancel');
    Route::get('invoices/{invoice}/pdf', [\App\Http\Controllers\InvoiceController::class, 'pdf'])
        ->whereNumber('invoice')->middleware('permission:invoices.export');
    Route::post('invoices/{invoice}/payments', [\App\Http\Controllers\InvoicePaymentController::class, 'store'])
        ->whereNumber('invoice')->middleware('permission:invoices.payments.create');
    Route::delete('invoices/payments/{payment}', [\App\Http\Controllers\InvoicePaymentController::class, 'destroy'])
        ->whereNumber('payment')->middleware('permission:invoices.payments.delete');

    // ---- Recurring invoices -------------------------------------------------
    Route::get('recurring-invoices', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'index'])
        ->middleware('permission:recurring_invoices.view');
    Route::get('recurring-invoices/create', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'create'])
        ->middleware('permission:recurring_invoices.create');
    Route::post('recurring-invoices', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'store'])
        ->middleware('permission:recurring_invoices.create');
    Route::get('recurring-invoices/{template}', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'show'])
        ->whereNumber('template')->middleware('permission:recurring_invoices.view');
    Route::get('recurring-invoices/{template}/edit', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'edit'])
        ->whereNumber('template')->middleware('permission:recurring_invoices.edit');
    Route::match(['put', 'patch'], 'recurring-invoices/{template}', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'update'])
        ->whereNumber('template')->middleware('permission:recurring_invoices.edit');
    Route::delete('recurring-invoices/{template}', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'destroy'])
        ->whereNumber('template')->middleware('permission:recurring_invoices.delete');
    Route::post('recurring-invoices/{template}/toggle', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'toggle'])
        ->whereNumber('template')->middleware('permission:recurring_invoices.toggle');
    Route::post('recurring-invoices/{template}/generate', [\App\Http\Controllers\RecurringInvoiceTemplateController::class, 'generate'])
        ->whereNumber('template')->middleware('permission:recurring_invoices.edit');

    // ---- Expenses -----------------------------------------------------------
    Route::get('expenses/pending', [\App\Http\Controllers\ExpenseController::class, 'pending'])
        ->middleware('permission:expenses.approve');
    Route::get('expenses/reports', [\App\Http\Controllers\ExpenseController::class, 'reports'])
        ->middleware('permission:expenses.export');
    Route::put('expenses/{expense}/approve', [\App\Http\Controllers\ExpenseApprovalController::class, 'update'])
        ->whereNumber('expense')->middleware('permission:expenses.approve');

    Route::get('expenses', [\App\Http\Controllers\ExpenseController::class, 'index'])
        ->middleware('permission:expenses.view');
    Route::get('expenses/create', [\App\Http\Controllers\ExpenseController::class, 'create'])
        ->middleware('permission:expenses.create');
    Route::post('expenses', [\App\Http\Controllers\ExpenseController::class, 'store'])
        ->middleware('permission:expenses.create');
    Route::get('expenses/{expense}', [\App\Http\Controllers\ExpenseController::class, 'show'])
        ->whereNumber('expense')->middleware('permission:expenses.view');
    Route::get('expenses/{expense}/edit', [\App\Http\Controllers\ExpenseController::class, 'edit'])
        ->whereNumber('expense')->middleware('permission:expenses.edit');
    Route::match(['put', 'patch'], 'expenses/{expense}', [\App\Http\Controllers\ExpenseController::class, 'update'])
        ->whereNumber('expense')->middleware('permission:expenses.edit');
    Route::delete('expenses/{expense}', [\App\Http\Controllers\ExpenseController::class, 'destroy'])
        ->whereNumber('expense')->middleware('permission:expenses.delete');

    // ---- Expense categories -------------------------------------------------
    Route::get('expense-categories', [\App\Http\Controllers\ExpenseCategoryController::class, 'index'])
        ->middleware('permission:expense_categories.view');
    Route::post('expense-categories', [\App\Http\Controllers\ExpenseCategoryController::class, 'store'])
        ->middleware('permission:expense_categories.create');
    Route::match(['put', 'patch'], 'expense-categories/{expenseCategory}', [\App\Http\Controllers\ExpenseCategoryController::class, 'update'])
        ->whereNumber('expenseCategory')->middleware('permission:expense_categories.edit');
    Route::delete('expense-categories/{expenseCategory}', [\App\Http\Controllers\ExpenseCategoryController::class, 'destroy'])
        ->whereNumber('expenseCategory')->middleware('permission:expense_categories.delete');

    // ---- Services -----------------------------------------------------------
    Route::get('services', [\App\Http\Controllers\ServiceController::class, 'index'])
        ->middleware('permission:services.view');
    Route::get('services/create', [\App\Http\Controllers\ServiceController::class, 'create'])
        ->middleware('permission:services.create');
    Route::post('services', [\App\Http\Controllers\ServiceController::class, 'store'])
        ->middleware('permission:services.create');
    Route::get('services/{service}', [\App\Http\Controllers\ServiceController::class, 'show'])
        ->whereNumber('service')->middleware('permission:services.view');
    Route::get('services/{service}/edit', [\App\Http\Controllers\ServiceController::class, 'edit'])
        ->whereNumber('service')->middleware('permission:services.edit');
    Route::match(['put', 'patch'], 'services/{service}', [\App\Http\Controllers\ServiceController::class, 'update'])
        ->whereNumber('service')->middleware('permission:services.edit');
    Route::delete('services/{service}', [\App\Http\Controllers\ServiceController::class, 'destroy'])
        ->whereNumber('service')->middleware('permission:services.delete');

    // ---- Team ---------------------------------------------------------------
    Route::get('team', [\App\Http\Controllers\TeamController::class, 'index'])
        ->middleware('permission:team.view');
    Route::get('team/{user}', [\App\Http\Controllers\TeamController::class, 'show'])
        ->whereNumber('user')->middleware('permission:team.view');

    // ---- Performance report -------------------------------------------------
    Route::get('reports/performance', [\App\Http\Controllers\PerformanceReportController::class, 'index']);

    // ---- Sales tracking -----------------------------------------------------
    Route::get('sales-tracking', [\App\Http\Controllers\SalesTrackingController::class, 'index'])
        ->middleware('permission:sales_tracking.view');

    // ---- Follow-up & meeting calendar --------------------------------------
    Route::get('followups/calendar', [\App\Http\Controllers\LeadFollowupController::class, 'calendar'])
        ->middleware('permission:followups.view');

    // ---- Saved lead segments -----------------------------------------------
    Route::prefix('lead-segments')->name('lead_segments.')->middleware('sales_only')->group(function () {
        Route::get('/', [\App\Http\Controllers\LeadSegmentController::class, 'index'])
            ->middleware('permission:lead_segments.view');
        Route::post('preview', [\App\Http\Controllers\LeadSegmentController::class, 'preview'])
            ->middleware('permission:lead_segments.view');
        Route::post('assist', [\App\Http\Controllers\LeadSegmentController::class, 'assist'])
            ->middleware('permission:lead_segments.create|lead_segments.edit')
            ->middleware('throttle:20,1');
        Route::get('create', [\App\Http\Controllers\LeadSegmentController::class, 'create'])
            ->middleware('permission:lead_segments.create');
        Route::post('/', [\App\Http\Controllers\LeadSegmentController::class, 'store'])
            ->middleware('permission:lead_segments.create');
        Route::get('{segment}/edit', [\App\Http\Controllers\LeadSegmentController::class, 'edit'])
            ->whereNumber('segment')->middleware('permission:lead_segments.edit');
        Route::match(['put', 'patch'], '{segment}', [\App\Http\Controllers\LeadSegmentController::class, 'update'])
            ->whereNumber('segment')->middleware('permission:lead_segments.edit');
        Route::patch('{segment}/share', [\App\Http\Controllers\LeadSegmentController::class, 'share'])
            ->whereNumber('segment')->middleware('permission:lead_segments.share');
        Route::delete('{segment}', [\App\Http\Controllers\LeadSegmentController::class, 'destroy'])
            ->whereNumber('segment')->middleware('permission:lead_segments.delete');
    });

    // ---- Bulk follow-up email ----------------------------------------------
    Route::post('leads/followups/bulk', [\App\Http\Controllers\LeadFollowupBulkController::class, 'store'])
        ->middleware(['sales_only', 'permission:followups.create']);
    Route::post('leads/followups/preview', [\App\Http\Controllers\LeadFollowupBulkController::class, 'preview'])
        ->middleware(['sales_only', 'permission:followups.create']);
    Route::post('leads/followups/email-overdue', [\App\Http\Controllers\LeadFollowupBulkController::class, 'emailOverdue'])
        ->middleware(['sales_only', 'permission:followup_email.send']);

    // ---- Lead email ---------------------------------------------------------
    Route::prefix('leads/email')->middleware('sales_only')->group(function () {
        Route::get('templates', [\App\Http\Controllers\LeadEmailController::class, 'templates'])
            ->middleware('permission:email_marketing.view');
        Route::post('preview', [\App\Http\Controllers\LeadEmailController::class, 'preview'])
            ->middleware('permission:email_marketing.view');
        Route::post('test', [\App\Http\Controllers\LeadEmailController::class, 'test'])
            ->middleware('permission:email_marketing.send');
        Route::post('send', [\App\Http\Controllers\LeadEmailController::class, 'send'])
            ->middleware('permission:email_marketing.send');
    });

    // ---- Quick Notes ---------------------------------------------------------
    Route::prefix('quick-notes')->middleware('permission:leads.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\QuickNoteController::class, 'index']);
        Route::post('/', [\App\Http\Controllers\Api\QuickNoteController::class, 'store']);
        Route::get('alerts', [\App\Http\Controllers\Api\QuickNoteController::class, 'alerts']);
        Route::post('{quickNote}/toggle-done', [\App\Http\Controllers\Api\QuickNoteController::class, 'toggleDone'])->whereNumber('quickNote');
        Route::post('{quickNote}/snooze', [\App\Http\Controllers\Api\QuickNoteController::class, 'snooze'])->whereNumber('quickNote');
        Route::delete('{quickNote}', [\App\Http\Controllers\Api\QuickNoteController::class, 'destroy'])->whereNumber('quickNote');
    });

    // ---- WhatsApp (wa-gateway / Baileys) ------------------------------------
    Route::get('wa/status', [\App\Http\Controllers\Api\WaSettingsController::class, 'status'])
        ->middleware('permission:whatsapp.view');
    Route::get('wa/qr', [\App\Http\Controllers\Api\WaSettingsController::class, 'qr'])
        ->middleware('permission:whatsapp.view');
    Route::post('wa/logout', [\App\Http\Controllers\Api\WaSettingsController::class, 'logout'])
        ->middleware('permission:whatsapp.view');

    Route::get('wa/templates', [\App\Http\Controllers\Api\WaTemplateController::class, 'index'])
        ->middleware('permission:whatsapp.view');
    Route::post('wa/templates', [\App\Http\Controllers\Api\WaTemplateController::class, 'store'])
        ->middleware('permission:whatsapp.templates');
    Route::delete('wa/templates/{template}', [\App\Http\Controllers\Api\WaTemplateController::class, 'destroy'])
        ->whereNumber('template')->middleware('permission:whatsapp.templates');

    Route::post('leads/{lead}/whatsapp', [\App\Http\Controllers\Api\WaLeadWhatsappController::class, 'send'])
        ->middleware('permission:whatsapp.send');
    Route::post('leads/{lead}/whatsapp/media', [\App\Http\Controllers\Api\WaLeadWhatsappController::class, 'sendMedia'])
        ->middleware('permission:whatsapp.send');
    Route::get('leads/{lead}/whatsapp/messages', [\App\Http\Controllers\Api\WaLeadWhatsappController::class, 'messages'])
        ->middleware('permission:whatsapp.view');

    // WhatsApp copy of the invoice send: the invoices.send gate plus the
    // separate whatsapp.send, so someone allowed to email invoices still
    // cannot message customers from the office number.
    Route::post('invoices/{invoice}/whatsapp', [\App\Http\Controllers\Api\WaInvoiceWhatsappController::class, 'send'])
        ->whereNumber('invoice')->middleware(['permission:invoices.send', 'permission:whatsapp.send']);
    Route::get('invoices/{invoice}/whatsapp', [\App\Http\Controllers\Api\WaInvoiceWhatsappController::class, 'messages'])
        ->whereNumber('invoice')->middleware(['permission:invoices.view', 'permission:whatsapp.view']);

    // Private bytes: the anchor — lead or invoice — decides who reads an
    // attachment, so this is never a public storage URL.
    Route::get('wa/messages/{message}/media', [\App\Http\Controllers\Api\WaMessageMediaController::class, 'show'])
        ->whereNumber('message')->middleware('permission:whatsapp.view');

    /*
    | WhatsApp Sales Hub.
    |
    | The read side is one permission (whatsapp.view) because a chat list you cannot
    | open is worse than none. Every write is named for what it does: answering
    | (send), moving a chat to somebody else (assign), and the things that repeat at
    | scale or delete history (manage). Controllers additionally run their own
    | policies, so a route grant can never widen who may see a particular thread.
    */
    Route::get('wa/dashboard', [\App\Http\Controllers\Api\WaDashboardController::class, 'index'])
        ->middleware('permission:whatsapp.view');

    // Connection manager. Reconnect is behind 'pair' rather than 'manage': it is the
    // button that dials WhatsApp as this number.
    Route::post('wa/reconnect', [\App\Http\Controllers\Api\WaSettingsController::class, 'reconnect'])
        ->middleware('permission:whatsapp.view');
    Route::get('wa/connection-logs', [\App\Http\Controllers\Api\WaSettingsController::class, 'logs'])
        ->middleware('permission:whatsapp.view');

    Route::prefix('wa/conversations')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\WaConversationController::class, 'index'])
            ->middleware('permission:whatsapp.view');
        Route::get('{conversation}', [\App\Http\Controllers\Api\WaConversationController::class, 'show'])
            ->whereNumber('conversation')->middleware('permission:whatsapp.view');
        // Status, priority, pin, mute, archive and the composer draft — the chat's
        // own housekeeping, not a message.
        Route::patch('{conversation}', [\App\Http\Controllers\Api\WaConversationController::class, 'update'])
            ->whereNumber('conversation')->middleware('permission:whatsapp.view');
        Route::post('{conversation}/link-lead', [\App\Http\Controllers\Api\WaConversationController::class, 'linkLead'])
            ->whereNumber('conversation')->middleware('permission:whatsapp.send');
        Route::delete('{conversation}', [\App\Http\Controllers\Api\WaConversationController::class, 'destroy'])
            ->whereNumber('conversation')->middleware('permission:whatsapp.manage');

        Route::post('{conversation}/messages', [\App\Http\Controllers\Api\WaConversationMessageController::class, 'store'])
            ->whereNumber('conversation')->middleware('permission:whatsapp.send');
        Route::post('{conversation}/messages/media', [\App\Http\Controllers\Api\WaConversationMessageController::class, 'storeMedia'])
            ->whereNumber('conversation')->middleware('permission:whatsapp.send');

        Route::post('{conversation}/notes', [\App\Http\Controllers\Api\WaNoteController::class, 'store'])
            ->whereNumber('conversation')->middleware('permission:whatsapp.view');
        Route::delete('{conversation}/notes/{note}', [\App\Http\Controllers\Api\WaNoteController::class, 'destroy'])
            ->whereNumber('conversation')->whereNumber('note')->middleware('permission:whatsapp.view');

        Route::post('{conversation}/tags', [\App\Http\Controllers\Api\WaChatTagController::class, 'attach'])
            ->whereNumber('conversation')->middleware('permission:whatsapp.view');
        Route::delete('{conversation}/tags/{tag}', [\App\Http\Controllers\Api\WaChatTagController::class, 'detach'])
            ->whereNumber('conversation')->whereNumber('tag')->middleware('permission:whatsapp.view');

        // A follow-up booked from inside a chat is still a lead_followups row, which
        // is why it needs both grants: the chat to read the thread, follow-ups to
        // write the work item.
        Route::post('{conversation}/followups', [\App\Http\Controllers\Api\WaFollowupController::class, 'store'])
            ->whereNumber('conversation')->middleware(['permission:whatsapp.view', 'permission:followups.create']);
    });

    // Resending a message that never left: the same send grant, and the policy that
    // proves the row belongs to a thread the caller may see.
    Route::post('wa/messages/{message}/retry', [\App\Http\Controllers\Api\WaConversationMessageController::class, 'retry'])
        ->whereNumber('message')->middleware('permission:whatsapp.send');

    Route::get('wa/tags', [\App\Http\Controllers\Api\WaChatTagController::class, 'index'])
        ->middleware('permission:whatsapp.view');
    Route::post('wa/tags', [\App\Http\Controllers\Api\WaChatTagController::class, 'store'])
        ->middleware('permission:whatsapp.manage');
    Route::delete('wa/tags/{tag}', [\App\Http\Controllers\Api\WaChatTagController::class, 'destroy'])
        ->whereNumber('tag')->middleware('permission:whatsapp.manage');

    Route::prefix('wa/contacts')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\WaContactController::class, 'index'])
            ->middleware('permission:whatsapp.view');
        Route::get('{contact}', [\App\Http\Controllers\Api\WaContactController::class, 'show'])
            ->whereNumber('contact')->middleware('permission:whatsapp.view');
        Route::patch('{contact}', [\App\Http\Controllers\Api\WaContactController::class, 'update'])
            ->whereNumber('contact')->middleware('permission:whatsapp.send');
        Route::post('{contact}/link-lead', [\App\Http\Controllers\Api\WaContactController::class, 'linkLead'])
            ->whereNumber('contact')->middleware(['permission:whatsapp.send', 'permission:leads.create']);
    });

    Route::get('wa/followups', [\App\Http\Controllers\Api\WaFollowupController::class, 'index'])
        ->middleware(['permission:whatsapp.view', 'permission:followups.view']);

    // Quick replies: the composer's palette and the settings screen's editor.
    Route::get('wa/quick-replies', [\App\Http\Controllers\Api\WaTemplateController::class, 'shortcuts'])
        ->middleware('permission:whatsapp.view');
    Route::get('wa/templates/{template}/preview', [\App\Http\Controllers\Api\WaTemplateController::class, 'preview'])
        ->whereNumber('template')->middleware('permission:whatsapp.view');
    Route::patch('wa/templates/{template}', [\App\Http\Controllers\Api\WaTemplateController::class, 'update'])
        ->whereNumber('template')->middleware('permission:whatsapp.templates');

    // Campaigns. Reads ride whatsapp.view so a rep can explain to a customer why
    // they were messaged; everything that can start a send is whatsapp.manage.
    Route::prefix('wa/campaigns')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\WaCampaignController::class, 'index'])
            ->middleware('permission:whatsapp.view');
        Route::post('preview', [\App\Http\Controllers\Api\WaCampaignController::class, 'preview'])
            ->middleware('permission:whatsapp.manage');
        Route::get('{campaign}', [\App\Http\Controllers\Api\WaCampaignController::class, 'show'])
            ->whereNumber('campaign')->middleware('permission:whatsapp.view');
        Route::post('/', [\App\Http\Controllers\Api\WaCampaignController::class, 'store'])
            ->middleware('permission:whatsapp.manage');
        Route::patch('{campaign}', [\App\Http\Controllers\Api\WaCampaignController::class, 'update'])
            ->whereNumber('campaign')->middleware('permission:whatsapp.manage');
        Route::post('{campaign}/start', [\App\Http\Controllers\Api\WaCampaignController::class, 'start'])
            ->whereNumber('campaign')->middleware('permission:whatsapp.manage');
        Route::post('{campaign}/pause', [\App\Http\Controllers\Api\WaCampaignController::class, 'pause'])
            ->whereNumber('campaign')->middleware('permission:whatsapp.manage');
        Route::post('{campaign}/resume', [\App\Http\Controllers\Api\WaCampaignController::class, 'resume'])
            ->whereNumber('campaign')->middleware('permission:whatsapp.manage');
        Route::post('{campaign}/cancel', [\App\Http\Controllers\Api\WaCampaignController::class, 'cancel'])
            ->whereNumber('campaign')->middleware('permission:whatsapp.manage');
        Route::delete('{campaign}', [\App\Http\Controllers\Api\WaCampaignController::class, 'destroy'])
            ->whereNumber('campaign')->middleware('permission:whatsapp.manage');
    })->middleware('throttle:60,1');

    // ---- Social content -----------------------------------------------------
    Route::prefix('content')->group(function () {
        Route::get('dashboard', [\App\Http\Controllers\ContentCalendarController::class, 'dashboard'])
            ->middleware('permission:content.view');
        Route::get('calendar', [\App\Http\Controllers\ContentCalendarController::class, 'calendar'])
            ->middleware('permission:content.view');
        Route::get('calendar/feed', [\App\Http\Controllers\ContentCalendarController::class, 'feed'])
            ->middleware('permission:content.view');
        Route::get('monthly-plans', [\App\Http\Controllers\ContentMonthlyPlanController::class, 'index'])
            ->middleware('permission:content.view');
        Route::get('monthly-plans/sheet', [\App\Http\Controllers\ContentMonthlyPlanController::class, 'sheet'])
            ->middleware('permission:content.view');
        Route::post('monthly-plans/sheet', [\App\Http\Controllers\ContentMonthlyPlanController::class, 'saveSheet'])
            ->middleware('permission:content.view');
        Route::post('monthly-plans/send', [\App\Http\Controllers\ContentMonthlyPlanController::class, 'send'])
            ->middleware('permission:content.review');
        Route::get('queue', [\App\Http\Controllers\ContentCalendarController::class, 'queue'])
            ->middleware('permission:content.publish');

        Route::get('posts', [\App\Http\Controllers\ContentPostController::class, 'index'])
            ->middleware('permission:content.view');
        Route::get('posts/meta/create', [\App\Http\Controllers\ContentPostController::class, 'create'])
            ->middleware('permission:content.create');
        Route::post('posts', [\App\Http\Controllers\ContentPostController::class, 'store'])
            ->middleware('permission:content.create');
        Route::get('posts/{post}', [\App\Http\Controllers\ContentPostController::class, 'show'])
            ->whereNumber('post')->middleware('permission:content.view');
        Route::get('posts/{post}/meta', [\App\Http\Controllers\ContentPostController::class, 'edit'])
            ->whereNumber('post')->middleware('permission:content.edit');
        Route::match(['put', 'patch'], 'posts/{post}', [\App\Http\Controllers\ContentPostController::class, 'update'])
            ->whereNumber('post')->middleware('permission:content.edit');
        Route::delete('posts/{post}', [\App\Http\Controllers\ContentPostController::class, 'destroy'])
            ->whereNumber('post')->middleware('permission:content.delete');

        Route::patch('posts/{post}/reschedule', [\App\Http\Controllers\ContentPostController::class, 'reschedule'])
            ->whereNumber('post')->middleware('permission:content.edit');
        Route::patch('posts/{post}/drive-link', [\App\Http\Controllers\ContentPostController::class, 'updateDriveLink'])
            ->whereNumber('post')->middleware('permission:content.edit');
        Route::post('posts/{post}/media', [\App\Http\Controllers\ContentPostController::class, 'uploadMedia'])
            ->whereNumber('post')->middleware('permission:content.edit');
        Route::delete('posts/{post}/media/{media}', [\App\Http\Controllers\ContentPostController::class, 'deleteMedia'])
            ->whereNumber('post')->whereNumber('media')->middleware('permission:content.edit');
        Route::get('posts/{post}/media/{media}', [\App\Http\Controllers\ContentPostController::class, 'previewMedia'])
            ->whereNumber('post')->whereNumber('media')->middleware('permission:content.view');
        Route::get('posts/{post}/media/{media}/download', [\App\Http\Controllers\ContentPostController::class, 'downloadMedia'])
            ->whereNumber('post')->whereNumber('media')->middleware('permission:content.view');

        Route::post('posts/{post}/submit-review', [\App\Http\Controllers\ContentPostController::class, 'submitReview'])
            ->whereNumber('post')->middleware('permission:content.edit');
        Route::post('posts/{post}/decide-review', [\App\Http\Controllers\ContentPostController::class, 'decideReview'])
            ->whereNumber('post')->middleware('permission:content.review');
        Route::post('posts/{post}/publish', [\App\Http\Controllers\ContentPostController::class, 'publish'])
            ->whereNumber('post')->middleware('permission:content.publish');
        Route::post('posts/{post}/fail', [\App\Http\Controllers\ContentPostController::class, 'fail'])
            ->whereNumber('post')->middleware('permission:content.publish');
        Route::post('posts/{post}/tasks', [\App\Http\Controllers\ContentPostController::class, 'createLinkedTask'])
            ->whereNumber('post')->middleware('permission:content.assign');
    });

    // ---- Brands & social accounts ------------------------------------------
    Route::get('brands', [\App\Http\Controllers\BrandController::class, 'index']);
    Route::get('brands/create', [\App\Http\Controllers\BrandController::class, 'create']);
    Route::post('brands', [\App\Http\Controllers\BrandController::class, 'store']);
    Route::get('brands/{brand}', [\App\Http\Controllers\BrandController::class, 'show'])->whereNumber('brand');
    Route::get('brands/{brand}/edit', [\App\Http\Controllers\BrandController::class, 'edit'])->whereNumber('brand');
    Route::match(['put', 'patch'], 'brands/{brand}', [\App\Http\Controllers\BrandController::class, 'update'])->whereNumber('brand');
    Route::delete('brands/{brand}', [\App\Http\Controllers\BrandController::class, 'destroy'])->whereNumber('brand');

    Route::post('social-accounts', [\App\Http\Controllers\SocialAccountController::class, 'store']);
    Route::match(['put', 'patch'], 'social-accounts/{socialAccount}', [\App\Http\Controllers\SocialAccountController::class, 'update'])
        ->whereNumber('socialAccount');
    Route::delete('social-accounts/{socialAccount}', [\App\Http\Controllers\SocialAccountController::class, 'destroy'])
        ->whereNumber('socialAccount');

    // ---- Marketing ----------------------------------------------------------
    Route::prefix('marketing')->middleware('sales_only')->group(function () {
        Route::get('dashboard', [\App\Http\Controllers\MarketingDashboardController::class, 'index'])
            ->middleware('permission:email_marketing.view');

        Route::get('reports', [\App\Http\Controllers\MarketingReportController::class, 'index'])
            ->middleware('permission:email_marketing.reports');
        Route::get('reports/export', [\App\Http\Controllers\MarketingReportController::class, 'export'])
            ->middleware(['permission:email_marketing.reports', 'permission:email_marketing.export']);
        Route::get('campaigns/{campaign}/recipients/export', [\App\Http\Controllers\MarketingReportController::class, 'recipientsExport'])
            ->whereNumber('campaign')
            ->middleware(['permission:email_marketing.reports', 'permission:email_marketing.export']);

        Route::get('templates', [\App\Http\Controllers\MarketingTemplateController::class, 'index'])
            ->middleware('permission:email_marketing.view');
        Route::middleware('permission:email_marketing.templates')->group(function () {
            Route::post('templates/assist', [\App\Http\Controllers\MarketingTemplateController::class, 'assist'])
                ->middleware('throttle:20,1');
            Route::get('templates/create', [\App\Http\Controllers\MarketingTemplateController::class, 'create']);
            Route::post('templates', [\App\Http\Controllers\MarketingTemplateController::class, 'store']);
            Route::get('templates/{template}/edit', [\App\Http\Controllers\MarketingTemplateController::class, 'edit'])
                ->whereNumber('template');
            Route::match(['put', 'patch'], 'templates/{template}', [\App\Http\Controllers\MarketingTemplateController::class, 'update'])
                ->whereNumber('template');
            Route::delete('templates/{template}', [\App\Http\Controllers\MarketingTemplateController::class, 'destroy'])
                ->whereNumber('template');
        });

        Route::get('suppressions', [\App\Http\Controllers\MarketingSuppressionController::class, 'index'])
            ->middleware('permission:email_marketing.suppressions.manage');
        Route::post('suppressions', [\App\Http\Controllers\MarketingSuppressionController::class, 'store'])
            ->middleware('permission:email_marketing.suppressions.manage');
        Route::delete('suppressions/{suppression}', [\App\Http\Controllers\MarketingSuppressionController::class, 'destroy'])
            ->whereNumber('suppression')
            ->middleware('permission:email_marketing.suppressions.manage');

        Route::get('campaigns', [\App\Http\Controllers\MarketingCampaignController::class, 'index'])
            ->middleware('permission:email_marketing.view');
        Route::get('campaigns/quick', [\App\Http\Controllers\MarketingCampaignController::class, 'quick'])
            ->middleware('permission:email_marketing.view');
        Route::post('campaigns/preview', [\App\Http\Controllers\MarketingCampaignController::class, 'preview'])
            ->middleware('permission:email_marketing.view');
        Route::get('campaigns/create', [\App\Http\Controllers\MarketingCampaignController::class, 'create'])
            ->middleware('permission:email_marketing.create');
        Route::post('campaigns', [\App\Http\Controllers\MarketingCampaignController::class, 'store'])
            ->middleware('permission:email_marketing.create');
        Route::get('campaigns/{campaign}', [\App\Http\Controllers\MarketingCampaignController::class, 'show'])
            ->whereNumber('campaign')->middleware('permission:email_marketing.view');
        Route::get('campaigns/{campaign}/progress', [\App\Http\Controllers\MarketingCampaignController::class, 'progress'])
            ->whereNumber('campaign')->middleware('permission:email_marketing.view');
        Route::get('campaigns/{campaign}/edit', [\App\Http\Controllers\MarketingCampaignController::class, 'edit'])
            ->whereNumber('campaign')->middleware('permission:email_marketing.edit');
        Route::match(['put', 'patch'], 'campaigns/{campaign}', [\App\Http\Controllers\MarketingCampaignController::class, 'update'])
            ->whereNumber('campaign')->middleware('permission:email_marketing.edit');
        Route::post('campaigns/{campaign}/send', [\App\Http\Controllers\MarketingCampaignController::class, 'sendNow'])
            ->whereNumber('campaign')->middleware('permission:email_marketing.edit');
        Route::post('campaigns/{campaign}/pause', [\App\Http\Controllers\MarketingCampaignController::class, 'pause'])
            ->whereNumber('campaign')->middleware('permission:email_marketing.edit');
        Route::post('campaigns/{campaign}/resume', [\App\Http\Controllers\MarketingCampaignController::class, 'resume'])
            ->whereNumber('campaign')->middleware('permission:email_marketing.edit');
        Route::delete('campaigns/{campaign}', [\App\Http\Controllers\MarketingCampaignController::class, 'destroy'])
            ->whereNumber('campaign')->middleware('permission:email_marketing.delete');
    });

    /*
    |---- Automations ----------------------------------------------------------
    |
    | Rules, runs and one contact's history. Definition-only: no route here can
    | make a message go out, because the engine's single transport is the
    | `automation:run` tick. `automations.view` is the widest grant (sales has it);
    | anything that changes what will be sent needs more.
    |
    */
    Route::prefix('automations')->middleware('sales_only')->name('automations.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\AutomationController::class, 'index'])
            ->middleware('permission:automations.view');
        Route::get('meta', [\App\Http\Controllers\Api\AutomationController::class, 'meta'])
            ->middleware('permission:automations.view');
        Route::post('estimate', [\App\Http\Controllers\Api\AutomationController::class, 'estimate'])
            ->middleware('permission:automations.view');
        Route::post('/', [\App\Http\Controllers\Api\AutomationController::class, 'store'])
            ->middleware('permission:automations.create');
        Route::get('lead/{lead}', [\App\Http\Controllers\Api\AutomationController::class, 'leadTimeline'])
            ->whereNumber('lead')->middleware('permission:automations.view');
        Route::get('{automation}', [\App\Http\Controllers\Api\AutomationController::class, 'show'])
            ->whereNumber('automation')->middleware('permission:automations.view');
        Route::get('{automation}/runs', [\App\Http\Controllers\Api\AutomationController::class, 'runs'])
            ->whereNumber('automation')->middleware('permission:automations.view');
        Route::match(['put', 'patch'], '{automation}', [\App\Http\Controllers\Api\AutomationController::class, 'update'])
            ->whereNumber('automation')->middleware('permission:automations.edit');
        Route::post('{automation}/activate', [\App\Http\Controllers\Api\AutomationController::class, 'activate'])
            ->whereNumber('automation')->middleware('permission:automations.edit');
        Route::post('{automation}/pause', [\App\Http\Controllers\Api\AutomationController::class, 'pause'])
            ->whereNumber('automation')->middleware('permission:automations.pause');
        Route::post('{automation}/archive', [\App\Http\Controllers\Api\AutomationController::class, 'archive'])
            ->whereNumber('automation')->middleware('permission:automations.pause');
        Route::delete('{automation}', [\App\Http\Controllers\Api\AutomationController::class, 'destroy'])
            ->whereNumber('automation')->middleware('permission:automations.delete');
    });

    // Deliberately outside the group: the admin in charge of the box is not
    // necessarily in the sales department, and this reads machine state only.
    Route::get('health/automation', [\App\Http\Controllers\Api\AutomationController::class, 'health'])
        ->middleware('permission:automations.view');

    // ---- Admin: Users -------------------------------------------------------
    Route::prefix('admin/users')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\UserController::class, 'index'])
            ->middleware('permission:users.view');
        Route::get('create', [\App\Http\Controllers\Admin\UserController::class, 'create'])
            ->middleware('permission:users.create');
        Route::post('/', [\App\Http\Controllers\Admin\UserController::class, 'store'])
            ->middleware('permission:users.create');
        Route::get('{user}', [\App\Http\Controllers\Admin\UserController::class, 'show'])
            ->whereNumber('user');
        Route::get('{user}/edit', [\App\Http\Controllers\Admin\UserController::class, 'edit'])
            ->whereNumber('user')->middleware('permission:users.edit');
        Route::match(['put', 'patch'], '{user}', [\App\Http\Controllers\Admin\UserController::class, 'update'])
            ->whereNumber('user')->middleware('permission:users.edit');
        Route::post('{user}/toggle', [\App\Http\Controllers\Admin\UserController::class, 'toggleStatus'])
            ->whereNumber('user')->middleware('permission:users.edit');
        Route::post('{user}/reset-password', [\App\Http\Controllers\Admin\UserController::class, 'resetPassword'])
            ->whereNumber('user')->middleware('permission:users.edit');
    });

    // ---- Admin: Departments -------------------------------------------------
    Route::prefix('admin/departments')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\DepartmentController::class, 'index'])
            ->middleware('permission:departments.view');
        Route::get('create', [\App\Http\Controllers\Admin\DepartmentController::class, 'create'])
            ->middleware('permission:departments.create');
        Route::post('/', [\App\Http\Controllers\Admin\DepartmentController::class, 'store'])
            ->middleware('permission:departments.create');
        Route::get('{department}', [\App\Http\Controllers\Admin\DepartmentController::class, 'show'])
            ->middleware('permission:departments.view');
        Route::get('{department}/edit', [\App\Http\Controllers\Admin\DepartmentController::class, 'edit'])
            ->middleware('permission:departments.edit');
        Route::match(['put', 'patch'], '{department}', [\App\Http\Controllers\Admin\DepartmentController::class, 'update'])
            ->middleware('permission:departments.edit');
    });

    // ---- Admin: Roles & permissions ----------------------------------------
    Route::prefix('admin/roles')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\RoleController::class, 'index'])
            ->middleware('permission:roles.view');
        Route::get('{role}/edit', [\App\Http\Controllers\Admin\RoleController::class, 'edit'])
            ->whereNumber('role')->middleware('permission:roles.edit');
        Route::match(['put', 'patch'], '{role}', [\App\Http\Controllers\Admin\RoleController::class, 'update'])
            ->whereNumber('role')->middleware('permission:roles.edit');
    });

    // ---- Admin: Audit log ---------------------------------------------------
    Route::get('admin/audit-logs', [\App\Http\Controllers\Admin\AuditLogController::class, 'index'])
        ->middleware('permission:audit_logs.view');

    // ---- Admin: Client reporting -------------------------------------------
    Route::prefix('admin/client-reporting')->middleware('permission:client_reporting.manage')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\ClientReportingController::class, 'index']);
        Route::post('customers', [\App\Http\Controllers\Admin\ClientReportingController::class, 'storeCustomer']);
        Route::get('username-suggestion', [\App\Http\Controllers\Admin\ClientReportingController::class, 'suggestUsername']);
        Route::get('customers/{customer}', [\App\Http\Controllers\Admin\ClientReportingController::class, 'show'])
            ->whereNumber('customer');
        Route::patch('customers/{customer}/portal', [\App\Http\Controllers\Admin\ClientReportingController::class, 'updatePortal'])
            ->whereNumber('customer');
        Route::post('customers/{customer}/users', [\App\Http\Controllers\Admin\ClientReportingController::class, 'storeUser'])
            ->whereNumber('customer');
        Route::post('customers/{customer}/users/attach', [\App\Http\Controllers\Admin\ClientReportingController::class, 'attachUser'])
            ->whereNumber('customer');
        Route::post('customers/{customer}/users/{user}/toggle', [\App\Http\Controllers\Admin\ClientReportingController::class, 'toggleUser'])
            ->whereNumber('customer')->whereNumber('user');
        Route::patch('customers/{customer}/users/{user}/cooldown', [\App\Http\Controllers\Admin\ClientReportingController::class, 'updateCooldown'])
            ->whereNumber('customer')->whereNumber('user');
        Route::delete('customers/{customer}/users/{user}', [\App\Http\Controllers\Admin\ClientReportingController::class, 'detachUser'])
            ->whereNumber('customer')->whereNumber('user');
    });

    // ---- Admin: Attendance --------------------------------------------------
    Route::prefix('admin/attendance')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\AttendanceController::class, 'index'])
            ->middleware('permission:attendance.view');
        Route::get('monthly', [\App\Http\Controllers\Admin\AttendanceController::class, 'monthly'])
            ->middleware('permission:attendance.view');
        Route::post('mark-absents', [\App\Http\Controllers\Admin\AttendanceController::class, 'markAbsents'])
            ->middleware('permission:attendance.create');
        Route::get('settings', [\App\Http\Controllers\Admin\AttendanceController::class, 'settings'])
            ->middleware('permission:attendance.create');
        Route::post('settings', [\App\Http\Controllers\Admin\AttendanceController::class, 'updateSettings'])
            ->middleware('permission:attendance.create');
        Route::post('auto-punch-out', [\App\Http\Controllers\Admin\AttendanceController::class, 'triggerAutoPunchOut'])
            ->middleware('permission:attendance.create');
        Route::get('create', [\App\Http\Controllers\Admin\AttendanceController::class, 'create'])
            ->middleware('permission:attendance.create');
        Route::post('/', [\App\Http\Controllers\Admin\AttendanceController::class, 'store'])
            ->middleware('permission:attendance.create');
        Route::get('{attendance}/edit', [\App\Http\Controllers\Admin\AttendanceController::class, 'edit'])
            ->whereNumber('attendance')->middleware('permission:attendance.edit');
        Route::match(['put', 'patch'], '{attendance}', [\App\Http\Controllers\Admin\AttendanceController::class, 'update'])
            ->whereNumber('attendance')->middleware('permission:attendance.edit');
        Route::delete('{attendance}', [\App\Http\Controllers\Admin\AttendanceController::class, 'destroy'])
            ->whereNumber('attendance')->middleware('permission:attendance.delete');
    });

    // ---- Admin: Holidays ----------------------------------------------------
    Route::prefix('admin/holidays')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\HolidayController::class, 'index'])
            ->middleware('permission:holidays.view');
        Route::post('/', [\App\Http\Controllers\Admin\HolidayController::class, 'store'])
            ->middleware('permission:holidays.create');
        Route::match(['put', 'patch'], '{holiday}', [\App\Http\Controllers\Admin\HolidayController::class, 'update'])
            ->whereNumber('holiday')->middleware('permission:holidays.edit');
        Route::delete('{holiday}', [\App\Http\Controllers\Admin\HolidayController::class, 'destroy'])
            ->whereNumber('holiday')->middleware('permission:holidays.delete');
    });

    // ---- Admin: Leave management -------------------------------------------
    Route::prefix('admin/leaves')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\LeaveController::class, 'index'])
            ->middleware('permission:leaves.view');
        Route::get('balances', [\App\Http\Controllers\Admin\LeaveController::class, 'balances'])
            ->middleware('permission:leaves.view');
        Route::post('balances/{balance}', [\App\Http\Controllers\Admin\LeaveController::class, 'updateBalance'])
            ->whereNumber('balance')->middleware('permission:leaves.settings');
        Route::get('types', [\App\Http\Controllers\Admin\LeaveController::class, 'types'])
            ->middleware('permission:leaves.settings');
        Route::post('types', [\App\Http\Controllers\Admin\LeaveController::class, 'storeType'])
            ->middleware('permission:leaves.settings');
        Route::match(['put', 'patch'], 'types/{type}', [\App\Http\Controllers\Admin\LeaveController::class, 'updateType'])
            ->whereNumber('type')->middleware('permission:leaves.settings');
        Route::get('create', [\App\Http\Controllers\Admin\LeaveController::class, 'create'])
            ->middleware('permission:leaves.create');
        Route::post('/', [\App\Http\Controllers\Admin\LeaveController::class, 'store'])
            ->middleware('permission:leaves.create');
        Route::get('{leave}/edit', [\App\Http\Controllers\Admin\LeaveController::class, 'edit'])
            ->whereNumber('leave')->middleware('permission:leaves.edit');
        Route::match(['put', 'patch'], '{leave}', [\App\Http\Controllers\Admin\LeaveController::class, 'update'])
            ->whereNumber('leave')->middleware('permission:leaves.edit');
        Route::post('{leave}/approve', [\App\Http\Controllers\Admin\LeaveController::class, 'approve'])
            ->whereNumber('leave')->middleware('permission:leaves.approve');
        Route::post('{leave}/reject', [\App\Http\Controllers\Admin\LeaveController::class, 'reject'])
            ->whereNumber('leave')->middleware('permission:leaves.approve');
        Route::delete('{leave}', [\App\Http\Controllers\Admin\LeaveController::class, 'destroy'])
            ->whereNumber('leave')->middleware('permission:leaves.delete');
    });

    // ---- Admin: Costing report & salary approvals --------------------------
    Route::get('admin/reports/costing', [\App\Http\Controllers\Admin\CostingReportController::class, 'index'])
        ->middleware('permission:reports.costing');
    Route::post('admin/employee-salaries/{salary}/approve', [\App\Http\Controllers\Admin\CostingReportController::class, 'approveSalary'])
        ->whereNumber('salary')->middleware('permission:reports.costing');
    Route::post('admin/employee-salaries/{salary}/reject', [\App\Http\Controllers\Admin\CostingReportController::class, 'rejectSalary'])
        ->whereNumber('salary')->middleware('permission:reports.costing');

    // ---- Admin: Employee KYC console ---------------------------------------
    // `documents/config` is registered before the {kyc} routes so the literal
    // segment is never mistaken for a record id.
    Route::prefix('admin/kyc')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\KycController::class, 'index'])
            ->middleware('permission:kyc.view');
        Route::get('documents/config', [\App\Http\Controllers\Admin\KycController::class, 'documentConfig'])
            ->middleware('permission:kyc.manage');
        Route::put('documents/{documentKey}/config', [\App\Http\Controllers\Admin\KycController::class, 'updateDocumentConfig'])
            ->where('documentKey', '[A-Za-z0-9_-]+')->middleware('permission:kyc.manage');
        Route::get('documents/{document}/download', [\App\Http\Controllers\Admin\KycController::class, 'download'])
            ->whereNumber('document')->middleware('permission:kyc.verify');
        Route::post('documents/{document}/review', [\App\Http\Controllers\Admin\KycController::class, 'reviewDocument'])
            ->whereNumber('document')->middleware('permission:kyc.verify');
        Route::get('{kyc}', [\App\Http\Controllers\Admin\KycController::class, 'show'])
            ->whereNumber('kyc')->middleware('permission:kyc.view');
        Route::post('{kyc}/decision', [\App\Http\Controllers\Admin\KycController::class, 'decision'])
            ->whereNumber('kyc')->middleware('permission:kyc.verify');
    });

    // ---- Admin: Settings placeholder ---------------------------------------
    Route::get('admin/settings', [\App\Http\Controllers\Admin\SettingsController::class, 'index'])
        ->middleware('permission:settings.view');

    // ---- Payroll ------------------------------------------------------------
    Route::prefix('payrolls')->group(function () {
        Route::get('/', [\App\Http\Controllers\PayrollController::class, 'index'])
            ->middleware('permission:payroll.view');
        Route::get('create', [\App\Http\Controllers\PayrollController::class, 'create'])
            ->middleware('permission:payroll.create');
        Route::post('/', [\App\Http\Controllers\PayrollController::class, 'store'])
            ->middleware('permission:payroll.create');
        Route::get('{payroll}', [\App\Http\Controllers\PayrollController::class, 'show'])
            ->whereNumber('payroll')->middleware('permission:payroll.view');
        Route::get('{payroll}/edit', [\App\Http\Controllers\PayrollController::class, 'edit'])
            ->whereNumber('payroll')->middleware('permission:payroll.edit');
        Route::match(['put', 'patch'], '{payroll}', [\App\Http\Controllers\PayrollController::class, 'update'])
            ->whereNumber('payroll')->middleware('permission:payroll.edit');
        Route::delete('{payroll}', [\App\Http\Controllers\PayrollController::class, 'destroy'])
            ->whereNumber('payroll')->middleware('permission:payroll.delete');
        Route::get('{payroll}/pdf', [\App\Http\Controllers\PayrollController::class, 'pdf'])
            ->whereNumber('payroll')->middleware('permission:payroll.view');
        Route::post('{payroll}/pay', [\App\Http\Controllers\PayrollController::class, 'markAsPaid'])
            ->whereNumber('payroll')->middleware('permission:payroll.edit');
    });

    // ---- Employee salary structures ----------------------------------------
    Route::prefix('employee-salaries')->group(function () {
        Route::get('/', [\App\Http\Controllers\EmployeeSalaryController::class, 'index'])
            ->middleware('permission:payroll.view');
        Route::get('{user}/edit', [\App\Http\Controllers\EmployeeSalaryController::class, 'edit'])
            ->whereNumber('user')->middleware('permission:payroll.edit');
        Route::match(['put', 'patch'], '{user}', [\App\Http\Controllers\EmployeeSalaryController::class, 'update'])
            ->whereNumber('user')->middleware('permission:payroll.edit');
    });

    // ---- Employee self-service ---------------------------------------------
    Route::get('attendance/status', [\App\Http\Controllers\AttendancePunchController::class, 'status']);
    Route::post('attendance/punch-in', [\App\Http\Controllers\AttendancePunchController::class, 'punchIn']);
    Route::post('attendance/punch-out', [\App\Http\Controllers\AttendancePunchController::class, 'punchOut']);
    Route::post('attendance/heartbeat', [\App\Http\Controllers\AttendancePunchController::class, 'heartbeat']);
    Route::get('my-attendance', [\App\Http\Controllers\Employee\MyAttendanceController::class, 'index']);
    Route::get('my-leaves', [\App\Http\Controllers\Employee\MyLeaveController::class, 'index']);
    Route::post('my-leaves', [\App\Http\Controllers\Employee\MyLeaveController::class, 'store']);
    Route::get('my-expenses', [\App\Http\Controllers\Employee\MyExpenseController::class, 'index']);
    Route::post('my-expenses', [\App\Http\Controllers\Employee\MyExpenseController::class, 'store']);
    Route::delete('my-expenses/{expense}', [\App\Http\Controllers\Employee\MyExpenseController::class, 'destroy'])
        ->whereNumber('expense');

    // Employee onboarding KYC. The permission is checked in the controller
    // rather than as middleware: an admin who reaches these routes is sent to
    // the Employee KYC console with a message, not shown an empty form.
    Route::prefix('my-kyc')->group(function () {
        Route::get('/', [\App\Http\Controllers\Employee\MyKycController::class, 'show']);
        Route::get('summary', [\App\Http\Controllers\Employee\MyKycController::class, 'summary']);
        Route::put('steps/{step}', [\App\Http\Controllers\Employee\MyKycController::class, 'updateStep'])
            ->where('step', '[A-Za-z0-9_-]+');
        Route::post('submit', [\App\Http\Controllers\Employee\MyKycController::class, 'submit']);
        Route::post('documents/{document}/upload', [\App\Http\Controllers\Employee\MyKycController::class, 'upload'])
            ->whereNumber('document');
        Route::get('documents/{document}/download', [\App\Http\Controllers\Employee\MyKycController::class, 'download'])
            ->whereNumber('document');
        Route::delete('documents/{document}', [\App\Http\Controllers\Employee\MyKycController::class, 'destroyDocument'])
            ->whereNumber('document');
    });

    // ---- Gamification -------------------------------------------------------
    /*
     | Self-service needs no permission: every action is scoped to the caller.
     | The Arena is visible to everyone because it reads only published snapshots.
     */
    Route::prefix('profile/frames')->name('frames.')->group(function () {
        Route::get('/', [\App\Http\Controllers\FrameCollectionController::class, 'index']);
        Route::post('revert', [\App\Http\Controllers\FrameCollectionController::class, 'revert']);
        Route::post('auto-upgrade', [\App\Http\Controllers\FrameCollectionController::class, 'autoUpgrade']);
        Route::post('{avatarFrame}', [\App\Http\Controllers\FrameCollectionController::class, 'equip'])
            ->whereNumber('avatarFrame');
    });
    Route::prefix('profile/xp')->name('xp.')->group(function () {
        Route::get('/', [\App\Http\Controllers\ProfileXpController::class, 'index']);
        Route::put('options', [\App\Http\Controllers\ProfileXpController::class, 'updateOptions']);
    });
    Route::get('arena', [\App\Http\Controllers\PerformanceArenaController::class, 'index']);
    Route::get('arena/hall-of-fame', [\App\Http\Controllers\PerformanceArenaController::class, 'hallOfFame']);

    // Batched avatar identity for lists the SPA already pages (users, team, tasks).
    // One call per screen instead of a join added to every list payload.
    Route::get('gamification/identities', [\App\Http\Controllers\Api\Gamification\IdentityController::class, 'batch']);

    Route::prefix('admin/gamification')->name('gamification.')->group(function () {
        Route::get('frames/options', [\App\Http\Controllers\Admin\FrameController::class, 'options'])
            ->middleware('permission:avatar_frames.view');
        Route::get('frames', [\App\Http\Controllers\Admin\FrameController::class, 'index'])
            ->middleware('permission:avatar_frames.view');
        Route::post('frames', [\App\Http\Controllers\Admin\FrameController::class, 'store'])
            ->middleware('permission:avatar_frames.create');
        Route::get('frames/{avatarFrame}', [\App\Http\Controllers\Admin\FrameController::class, 'show'])
            ->whereNumber('avatarFrame')->middleware('permission:avatar_frames.view');
        Route::match(['put', 'patch'], 'frames/{avatarFrame}', [\App\Http\Controllers\Admin\FrameController::class, 'update'])
            ->whereNumber('avatarFrame')->middleware('permission:avatar_frames.edit');
        Route::post('frames/{avatarFrame}/toggle', [\App\Http\Controllers\Admin\FrameController::class, 'toggle'])
            ->whereNumber('avatarFrame')->middleware('permission:avatar_frames.edit');
        Route::post('frames/{avatarFrame}/award', [\App\Http\Controllers\Admin\FrameController::class, 'award'])
            ->whereNumber('avatarFrame')->middleware('permission:avatar_frames.award');
        Route::delete('frames/{avatarFrame}', [\App\Http\Controllers\Admin\FrameController::class, 'destroy'])
            ->whereNumber('avatarFrame')->middleware('permission:avatar_frames.delete');
        Route::post('frame-unlocks/{unlock}/revoke', [\App\Http\Controllers\Admin\FrameController::class, 'revoke'])
            ->whereNumber('unlock')->middleware('permission:avatar_frames.revoke');

        Route::get('periods', [\App\Http\Controllers\Admin\PeriodController::class, 'index'])
            ->middleware('permission:performance_periods.view');
        Route::post('periods', [\App\Http\Controllers\Admin\PeriodController::class, 'store'])
            ->middleware('permission:performance_periods.finalize');
        Route::get('periods/{period}', [\App\Http\Controllers\Admin\PeriodController::class, 'show'])
            ->whereNumber('period')->middleware('permission:performance_periods.view');
        Route::post('periods/{period}/finalize', [\App\Http\Controllers\Admin\PeriodController::class, 'finalize'])
            ->whereNumber('period')->middleware('permission:performance_periods.finalize');
        Route::post('periods/{period}/publish', [\App\Http\Controllers\Admin\PeriodController::class, 'publish'])
            ->whereNumber('period')->middleware('permission:performance_periods.finalize');
        Route::post('periods/{period}/correct', [\App\Http\Controllers\Admin\PeriodController::class, 'correct'])
            ->whereNumber('period')->middleware('permission:performance_periods.finalize');
        Route::post('periods/{period}/recognition', [\App\Http\Controllers\Admin\PeriodController::class, 'generateRecognition'])
            ->whereNumber('period')->middleware('permission:recognitions.manage');

        Route::get('recognitions', [\App\Http\Controllers\Admin\RecognitionController::class, 'index'])
            ->middleware('permission:recognitions.view');
        Route::post('recognitions', [\App\Http\Controllers\Admin\RecognitionController::class, 'store'])
            ->middleware('permission:recognitions.recommend');
        Route::get('recognitions/{award}', [\App\Http\Controllers\Admin\RecognitionController::class, 'show'])
            ->whereNumber('award')->middleware('permission:recognitions.view');
        Route::post('recognitions/{award}/approve', [\App\Http\Controllers\Admin\RecognitionController::class, 'approve'])
            ->whereNumber('award')->middleware('permission:recognitions.manage');
        Route::post('recognitions/{award}/award', [\App\Http\Controllers\Admin\RecognitionController::class, 'award'])
            ->whereNumber('award')->middleware('permission:recognitions.manage');
        Route::post('recognitions/{award}/reject', [\App\Http\Controllers\Admin\RecognitionController::class, 'reject'])
            ->whereNumber('award')->middleware('permission:recognitions.manage');
        Route::post('recognitions/{award}/revoke', [\App\Http\Controllers\Admin\RecognitionController::class, 'revoke'])
            ->whereNumber('award')->middleware('permission:recognitions.manage');

        Route::get('xp', [\App\Http\Controllers\Admin\XpController::class, 'index'])
            ->middleware('permission:xp_rules.view');
        Route::put('xp/rules/{xpRule}', [\App\Http\Controllers\Admin\XpController::class, 'updateRule'])
            ->whereNumber('xpRule')->middleware('permission:xp_rules.edit');
        Route::put('xp/levels/{xpLevel}', [\App\Http\Controllers\Admin\XpController::class, 'updateLevel'])
            ->whereNumber('xpLevel')->middleware('permission:xp_rules.edit');
        Route::post('xp/adjust', [\App\Http\Controllers\Admin\XpController::class, 'adjust'])
            ->middleware('permission:xp_adjust');
    });

    // ---- Admin assistant (read-only chat over business data) -----------------
    // The third throttle argument gives it its own counter; without it the
    // limit would be shared with every other API call the admin makes.
    Route::prefix('admin/assistant')->middleware('admin')->group(function () {
        Route::get('conversations', [\App\Http\Controllers\Api\AssistantController::class, 'index']);
        Route::get('conversations/{conversation}', [\App\Http\Controllers\Api\AssistantController::class, 'show'])->whereNumber('conversation');
        Route::delete('conversations/{conversation}', [\App\Http\Controllers\Api\AssistantController::class, 'destroy'])->whereNumber('conversation');
        Route::patch('conversations/{conversation}/messages/{message}/actions/{block}', [\App\Http\Controllers\Api\AssistantController::class, 'action'])
            ->whereNumber(['conversation', 'message', 'block']);
        Route::post('messages', [\App\Http\Controllers\Api\AssistantController::class, 'send'])
            ->middleware('throttle:20,1,assistant');
    });

    // ---- Finance (Company Project Finance + All-Over Company Ledger) ---------
    Route::prefix('finance')->group(function () {
        Route::get('/', [\App\Http\Controllers\Api\FinanceController::class, 'index']);
        Route::post('monthly-entry', [\App\Http\Controllers\Api\FinanceController::class, 'upsertMonthlyEntry']);
    });
});

require __DIR__ . '/appapi.php';