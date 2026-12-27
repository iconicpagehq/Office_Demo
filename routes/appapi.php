<?php

use App\Http\Controllers\AppApi\Admin;
use App\Http\Controllers\AppApi\AuthController;
use App\Http\Controllers\AppApi\Client;
use App\Http\Controllers\AppApi\DeviceTokenController;
use App\Http\Controllers\AppApi\NotificationController;
use App\Http\Controllers\AppApi\Staff;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile App API (v1)
|--------------------------------------------------------------------------
|
| Supported roles:
|   - admin  : full staff workspace (Spatie role `admin`)
|   - staff  : managers, sales, HR, and employees (non-client Spatie roles)
|   - client : client portal (Spatie role `client_reporting`)
|
| Every route answers with the { success, data, message } envelope. Bearer
| tokens are issued by /api/v1/auth/login (Laravel Sanctum).
|
*/

Route::prefix('v1')->name('app.')->group(function () {
    // ---- Public ------------------------------------------------------------
    Route::get('client/onboarding/logo/{user}/{filename}', [Client\OnboardingController::class, 'showLogo'])
        ->whereNumber('user')
        ->where('filename', '[A-Za-z0-9._-]+')
        ->name('client.onboarding.logo');
    Route::get('meta', fn () => response()->json([
        'success' => true,
        'data' => [
            'name' => config('app.name'),
            'version' => 'v1',
            'roles' => ['admin', 'staff', 'client'],
            'server_time' => now()->toIso8601String(),
        ],
        'message' => 'App metadata.',
    ]));

    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

    Route::get('auth/google/available', function () {
        $available = filter_var(config('services.google.enabled'), FILTER_VALIDATE_BOOLEAN)
            && filled(config('services.google.client_id'))
            && filled(config('services.google.client_secret'));

        return response()->json([
            'success' => true,
            'data' => [
                'available' => $available,
                'url' => $available ? route('portal.auth.google.redirect', ['spa' => 1]) : null,
            ],
            'message' => 'Google sign-in availability.',
        ]);
    });

    // ---- Authenticated (either role) --------------------------------------
    Route::middleware(['auth:sanctum', 'active'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('me', [AuthController::class, 'me']);
        Route::put('me', [AuthController::class, 'updateProfile']);
        Route::post('me/change-password', [AuthController::class, 'changePassword']);

        Route::get('notifications', [NotificationController::class, 'index']);
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('notifications/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::post('notifications/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::post('notifications/{id}/unread', [NotificationController::class, 'markAsUnread']);
        Route::delete('notifications/{id}', [NotificationController::class, 'destroy']);

        // Push notification device tokens (FCM / APNs)
        Route::get('devices', [DeviceTokenController::class, 'index']);
        Route::post('devices/register', [DeviceTokenController::class, 'register']);
        Route::post('devices/unregister', [DeviceTokenController::class, 'unregister']);
        Route::delete('devices/{deviceToken}', [DeviceTokenController::class, 'destroy'])->whereNumber('deviceToken');

        // ---- Admin ---------------------------------------------------------
        Route::prefix('admin')->name('admin.')->middleware('role:admin')->group(function () {
            require __DIR__ . '/appapi_admin.php';

            Route::get('dashboard', [Admin\DashboardController::class, 'index']);
            Route::get('dashboard/breakdown', [Admin\DashboardController::class, 'breakdown']);
            Route::get('lookups', [Admin\LookupController::class, 'index']);
            Route::get('lookups/enums', [Admin\LookupController::class, 'enums']);
            Route::get('lookups/customers', [Admin\LookupController::class, 'customers']);
            Route::get('lookups/staff', [Admin\LookupController::class, 'staff']);
            Route::get('lookups/projects', [Admin\LookupController::class, 'projects']);
            Route::get('lookups/brands', [Admin\LookupController::class, 'brands']);
            Route::get('lookups/services', [Admin\LookupController::class, 'services']);
            Route::get('lookups/expense-categories', [Admin\LookupController::class, 'expenseCategories']);

            // Leads
            Route::get('leads', [Admin\LeadController::class, 'index']);
            Route::get('leads/stats', [Admin\LeadController::class, 'stats']);
            Route::post('leads', [Admin\LeadController::class, 'store']);
            Route::get('leads/{lead}', [Admin\LeadController::class, 'show']);
            Route::put('leads/{lead}', [Admin\LeadController::class, 'update']);
            Route::patch('leads/{lead}/status', [Admin\LeadController::class, 'updateStatus']);
            Route::delete('leads/{lead}', [Admin\LeadController::class, 'destroy']);
            Route::post('leads/{lead}/notes', [Admin\LeadController::class, 'addNote']);
            Route::delete('leads/{lead}/notes/{note}', [Admin\LeadController::class, 'deleteNote']);
            Route::post('leads/{lead}/followups', [Admin\LeadController::class, 'addFollowup']);
            Route::post('leads/{lead}/followups/{followup}/complete', [Admin\LeadController::class, 'completeFollowup']);
            Route::post('leads/{lead}/convert', [Admin\LeadController::class, 'convert']);

            // Customers
            Route::get('customers', [Admin\CustomerController::class, 'index']);
            Route::post('customers', [Admin\CustomerController::class, 'store']);
            Route::get('customers/{customer}', [Admin\CustomerController::class, 'show']);
            Route::put('customers/{customer}', [Admin\CustomerController::class, 'update']);
            Route::delete('customers/{customer}', [Admin\CustomerController::class, 'destroy']);

            // Projects
            Route::get('projects', [Admin\ProjectController::class, 'index']);
            Route::get('projects/{project}', [Admin\ProjectController::class, 'show']);
            Route::put('projects/{project}', [Admin\ProjectController::class, 'update']);
            Route::delete('projects/{project}', [Admin\ProjectController::class, 'destroy']);
            Route::get('projects/{project}/tasks', [Admin\ProjectController::class, 'tasks']);
            Route::get('projects/{project}/updates', [Admin\ProjectController::class, 'updates']);
            Route::post('projects/{project}/updates', [Admin\ProjectController::class, 'storeUpdate']);
            Route::delete('projects/{project}/updates/{update}', [Admin\ProjectController::class, 'destroyUpdate'])->whereNumber('update');

            // Tasks
            Route::get('tasks', [Admin\TaskController::class, 'index']);
            Route::get('tasks/stats', [Admin\TaskController::class, 'stats']);
            Route::get('tasks/{task}', [Admin\TaskController::class, 'show']);
            Route::put('tasks/{task}', [Admin\TaskController::class, 'update']);
            Route::patch('tasks/{task}/status', [Admin\TaskController::class, 'updateStatus']);
            Route::delete('tasks/{task}', [Admin\TaskController::class, 'destroy']);
            Route::post('tasks/{task}/comments', [Admin\TaskController::class, 'addComment']);
            Route::post('tasks/{task}/subtasks', [Admin\TaskController::class, 'addSubtask']);
            Route::patch('tasks/{task}/subtasks/{subtask}', [Admin\TaskController::class, 'updateSubtask']);
            Route::delete('tasks/{task}/subtasks/{subtask}', [Admin\TaskController::class, 'deleteSubtask']);

            // Invoices
            Route::get('invoices', [Admin\InvoiceController::class, 'index']);
            Route::post('invoices', [Admin\InvoiceController::class, 'store']);
            Route::get('invoices/{invoice}', [Admin\InvoiceController::class, 'show']);
            Route::put('invoices/{invoice}', [Admin\InvoiceController::class, 'update']);
            Route::delete('invoices/{invoice}', [Admin\InvoiceController::class, 'destroy']);
            Route::post('invoices/{invoice}/send', [Admin\InvoiceController::class, 'send']);
            Route::post('invoices/{invoice}/cancel', [Admin\InvoiceController::class, 'cancel']);
            Route::post('invoices/{invoice}/payments', [Admin\InvoiceController::class, 'addPayment']);
            Route::get('invoices/{invoice}/pdf', [Admin\InvoiceController::class, 'pdf']);

            // Expenses
            Route::get('expenses', [Admin\ExpenseController::class, 'index']);
            Route::get('expenses/pending', [Admin\ExpenseController::class, 'pending']);
            Route::get('expenses/stats', [Admin\ExpenseController::class, 'stats']);
            Route::get('expenses/categories', [Admin\ExpenseController::class, 'categories']);
            Route::post('expenses', [Admin\ExpenseController::class, 'store']);
            Route::get('expenses/{expense}', [Admin\ExpenseController::class, 'show']);
            Route::put('expenses/{expense}', [Admin\ExpenseController::class, 'update']);
            Route::delete('expenses/{expense}', [Admin\ExpenseController::class, 'destroy']);
            Route::post('expenses/{expense}/decide', [Admin\ExpenseController::class, 'decide']);

            // Content calendar
            Route::get('content', [Admin\ContentController::class, 'index']);
            Route::get('content/stats', [Admin\ContentController::class, 'stats']);
            Route::get('content/calendar', [Admin\ContentController::class, 'calendar']);
            Route::post('content', [Admin\ContentController::class, 'store']);
            Route::get('content/{post}', [Admin\ContentController::class, 'show']);
            Route::put('content/{post}', [Admin\ContentController::class, 'update']);
            Route::delete('content/{post}', [Admin\ContentController::class, 'destroy']);
            Route::post('content/{post}/media', [Admin\ContentController::class, 'uploadMedia']);
            Route::post('content/{post}/submit-review', [Admin\ContentController::class, 'submitReview']);
            Route::post('content/{post}/review', [Admin\ContentController::class, 'decideReview']);
            Route::post('content/{post}/publish', [Admin\ContentController::class, 'publish']);
            Route::post('content/{post}/fail', [Admin\ContentController::class, 'fail']);
            Route::post('content/{post}/reschedule', [Admin\ContentController::class, 'reschedule']);

            // Leaves
            Route::get('leaves', [Admin\LeaveController::class, 'index']);
            Route::get('leaves/types', [Admin\LeaveController::class, 'types']);
            Route::post('leaves/types', [Admin\LeaveController::class, 'storeType']);
            Route::match(['put', 'patch'], 'leaves/types/{type}', [Admin\LeaveController::class, 'updateType'])->whereNumber('type');
            Route::delete('content/media/{media}', [Admin\ContentController::class, 'deleteMedia']);
            Route::get('content/media/{media}', [Admin\ContentController::class, 'previewMedia']);
            Route::get('content/media/{media}/download', [Admin\ContentController::class, 'downloadMedia']);
        });

        // ---- Admin/HR/Manager Shared Endpoints -----------------------------
        Route::prefix('admin')->name('admin.')->middleware('staff')->group(function () {
            Route::post('projects', [Admin\ProjectController::class, 'store']);
            Route::post('tasks', [Admin\TaskController::class, 'store']);
            Route::get('attendance', [Admin\AttendanceController::class, 'daily']);
            Route::get('attendance/daily', [Admin\AttendanceController::class, 'daily']);
            Route::get('attendance/monthly', [Admin\AttendanceController::class, 'monthly']);
            Route::post('attendance/mark-absents', [Admin\AttendanceController::class, 'markAbsents']);
            Route::post('attendance', [Admin\AttendanceController::class, 'store']);
            Route::match(['put', 'patch'], 'attendance/{attendance}', [Admin\AttendanceController::class, 'update'])->whereNumber('attendance');
            Route::delete('attendance/{attendance}', [Admin\AttendanceController::class, 'destroy'])->whereNumber('attendance');
            Route::get('leaves/balances', [Admin\LeaveController::class, 'balances'])->middleware('permission:leaves.view');
            Route::post('leaves/balances/{balance}', [Admin\LeaveController::class, 'updateBalance'])->whereNumber('balance')->middleware('permission:leaves.settings');
        });

        // ---- Staff (Admin, Manager, Sales, HR, Employee) -------------------
        Route::prefix('staff')->name('staff.')->middleware('staff')->group(function () {
            Route::get('dashboard', [Staff\DashboardController::class, 'index']);
            Route::get('dashboard/breakdown', [Staff\DashboardController::class, 'breakdown']);

            // Attendance
            Route::get('attendance/status', [Staff\AttendanceController::class, 'status']);
            Route::post('attendance/punch-in', [Staff\AttendanceController::class, 'punchIn']);
            Route::post('attendance/punch-out', [Staff\AttendanceController::class, 'punchOut']);
            Route::post('attendance/heartbeat', [Staff\AttendanceController::class, 'heartbeat']);
            Route::get('attendance/history', [Staff\AttendanceController::class, 'history']);

            // Leaves (self-service + manager/HR approvals)
            Route::get('leaves', [Staff\LeaveController::class, 'index']);
            Route::post('leaves', [Staff\LeaveController::class, 'store']);
            Route::get('leaves/approvals', [Staff\LeaveController::class, 'approvals'])->middleware('permission:leaves.view');
            Route::post('leaves/{leave}/approve', [Staff\LeaveController::class, 'approve'])->whereNumber('leave')->middleware('permission:leaves.approve');
            Route::post('leaves/{leave}/reject', [Staff\LeaveController::class, 'reject'])->whereNumber('leave')->middleware('permission:leaves.approve');

            // My Expenses
            Route::get('expenses', [Staff\ExpenseController::class, 'index']);
            Route::post('expenses', [Staff\ExpenseController::class, 'store']);
            Route::delete('expenses/{expense}', [Staff\ExpenseController::class, 'destroy'])->whereNumber('expense');

            // Projects & Progress Updates
            Route::get('projects', [Staff\ProjectController::class, 'index']);
            Route::post('projects', [Admin\ProjectController::class, 'store']);
            Route::get('projects/{project}', [Staff\ProjectController::class, 'show'])->whereNumber('project');
            Route::get('projects/{project}/updates', [Staff\ProjectController::class, 'updates'])->whereNumber('project');
            Route::post('projects/{project}/updates', [Staff\ProjectController::class, 'storeUpdate'])->whereNumber('project');
            Route::delete('projects/{project}/updates/{update}', [Staff\ProjectController::class, 'destroyUpdate'])->whereNumber('project')->whereNumber('update');

            // Tasks
            Route::get('tasks', [Staff\TaskController::class, 'index']);
            Route::get('tasks/stats', [Staff\TaskController::class, 'stats']);
            Route::get('tasks/delegates', [Staff\TaskController::class, 'delegates']);
            Route::post('tasks', [Admin\TaskController::class, 'store']);
            Route::get('tasks/{task}', [Staff\TaskController::class, 'show'])->whereNumber('task');
            Route::match(['put', 'patch'], 'tasks/{task}', [Staff\TaskController::class, 'update'])->whereNumber('task');
            Route::patch('tasks/{task}/status', [Staff\TaskController::class, 'updateStatus'])->whereNumber('task');
            Route::post('tasks/{task}/delegate', [Staff\TaskController::class, 'delegate'])->whereNumber('task');
            Route::post('tasks/{task}/comments', [Staff\TaskController::class, 'addComment'])->whereNumber('task');
            Route::post('tasks/{task}/subtasks', [Staff\TaskController::class, 'addSubtask'])->whereNumber('task');
            Route::patch('tasks/{task}/subtasks/{subtask}', [Staff\TaskController::class, 'updateSubtask'])->whereNumber('task')->whereNumber('subtask');
            Route::delete('tasks/{task}/subtasks/{subtask}', [Staff\TaskController::class, 'deleteSubtask'])->whereNumber('task')->whereNumber('subtask');

            // Team Chat (1-to-1)
            Route::get('team-chat', [Staff\TeamChatController::class, 'index']);
            Route::get('team-chat/{userId}', [Staff\TeamChatController::class, 'messages'])->whereNumber('userId');
            Route::post('team-chat/{userId}/messages', [Staff\TeamChatController::class, 'send'])->whereNumber('userId');

            // Internal Tickets
            Route::get('tickets', [Staff\TicketController::class, 'index']);
            Route::post('tickets', [Staff\TicketController::class, 'store']);
            Route::get('tickets/{ticket}', [Staff\TicketController::class, 'show'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/reply', [Staff\TicketController::class, 'reply'])->whereNumber('ticket');
            Route::post('tickets/{ticket}/resolve', [Staff\TicketController::class, 'resolve'])->whereNumber('ticket');

            // Staff Content Calendar
            Route::get('content', [Admin\ContentController::class, 'index'])->middleware('permission:content.view');
            Route::get('content/{post}', [Admin\ContentController::class, 'show'])->whereNumber('post')->middleware('permission:content.view');
            Route::post('content/{post}/submit-review', [Admin\ContentController::class, 'submitReview'])->whereNumber('post')->middleware('permission:content.edit');
            Route::post('content/{post}/media', [Admin\ContentController::class, 'uploadMedia'])->whereNumber('post')->middleware('permission:content.edit');

            // Email Marketing & WhatsApp Campaigns/Templates (Read-Only KPIs)
            Route::get('marketing/dashboard', [Staff\MarketingController::class, 'dashboard'])->middleware('permission:email_marketing.view');
            Route::get('marketing/campaigns', [Staff\MarketingController::class, 'campaigns'])->middleware('permission:email_marketing.view');
            Route::get('wa/campaigns', [Staff\WhatsappController::class, 'campaigns'])->middleware('permission:whatsapp.view');
            Route::get('wa/templates', [Staff\WhatsappController::class, 'templates'])->middleware('permission:whatsapp.view');

            // Sales, Leads, Follow-Ups & Team
            Route::get('leads', [Staff\SalesController::class, 'leads'])->middleware('permission:leads.view');
            Route::post('leads', [Staff\SalesController::class, 'storeLead'])->middleware('permission:leads.create');
            Route::get('leads/{lead}', [Staff\SalesController::class, 'showLead'])->whereNumber('lead')->middleware('permission:leads.view');
            Route::patch('leads/{lead}/status', [Staff\SalesController::class, 'updateLeadStatus'])->whereNumber('lead')->middleware('permission:leads.edit');
            Route::post('leads/{lead}/notes', [Staff\SalesController::class, 'addNote'])->whereNumber('lead')->middleware('permission:leads.view');
            Route::post('leads/{lead}/followups', [Staff\SalesController::class, 'addFollowup'])->whereNumber('lead')->middleware('permission:leads.view');
            Route::post('leads/{lead}/followups/{followup}/complete', [Staff\SalesController::class, 'completeFollowup'])->whereNumber('lead')->whereNumber('followup')->middleware('permission:leads.view');
            Route::get('followups/calendar', [Staff\SalesController::class, 'followupsCalendar'])->middleware('permission:followups.view');
            Route::get('sales-tracking', [Staff\SalesController::class, 'salesTracking'])->middleware('permission:sales_tracking.view');
            Route::get('team', [Staff\SalesController::class, 'team'])->middleware('permission:team.view');
            Route::get('team/{user}', [Staff\SalesController::class, 'teamMember'])->whereNumber('user')->middleware('permission:team.view');

            // WhatsApp Inbox
            Route::get('whatsapp/conversations', [Staff\WhatsappController::class, 'conversations'])->middleware('permission:whatsapp.view');
            Route::get('whatsapp/conversations/{conversation}', [Staff\WhatsappController::class, 'show'])->whereNumber('conversation')->middleware('permission:whatsapp.view');
            Route::post('whatsapp/conversations/{conversation}/messages', [Staff\WhatsappController::class, 'sendMessage'])->whereNumber('conversation')->middleware('permission:whatsapp.send');
            Route::post('whatsapp/conversations/{conversation}/messages/media', [Staff\WhatsappController::class, 'sendMedia'])->whereNumber('conversation')->middleware('permission:whatsapp.send');
        });

        // ---- Client --------------------------------------------------------
        Route::prefix('client')->name('client.')->middleware([
            'role:client_reporting',
            'permission:client_reporting.view',
            'app_client',
        ])->group(function () {
            // Available before onboarding is complete.
            Route::get('onboarding', [Client\OnboardingController::class, 'show']);
            Route::patch('onboarding/draft', [Client\OnboardingController::class, 'saveDraft']);
            Route::post('onboarding', [Client\OnboardingController::class, 'store']);
            Route::post('onboarding/logo', [Client\OnboardingController::class, 'uploadLogo']);
            Route::put('profile', [Client\OnboardingController::class, 'update']);

            Route::middleware('app_client_onboarded')->group(function () {
                Route::get('overview', [Client\OverviewController::class, 'index']);
                Route::get('projects', [Client\ProjectController::class, 'index']);
                Route::get('projects/{project}', [Client\ProjectController::class, 'show'])->whereNumber('project');
                Route::get('invoices', [Client\InvoiceController::class, 'index']);
                Route::get('invoices/{invoice}', [Client\InvoiceController::class, 'show'])->whereNumber('invoice');
                Route::get('invoices/{invoice}/pdf', [Client\InvoiceController::class, 'pdf'])->whereNumber('invoice');
                Route::get('monthly-plans', [Client\MonthlyPlanController::class, 'index']);
                Route::get('monthly-plans/{plan}', [Client\MonthlyPlanController::class, 'show'])->whereNumber('plan');
                Route::post('monthly-plans/{plan}/approve', [Client\MonthlyPlanController::class, 'approve'])->whereNumber('plan');
                Route::post('monthly-plans/{plan}/request-changes', [Client\MonthlyPlanController::class, 'requestChanges'])->whereNumber('plan');
                Route::post('monthly-plans/{plan}/posts/{post}/flag', [Client\MonthlyPlanController::class, 'flagPost'])->whereNumber('plan')->whereNumber('post');
                Route::post('monthly-plans/{plan}/posts/{post}/approve', [Client\MonthlyPlanController::class, 'approvePost'])->whereNumber('plan')->whereNumber('post');
                Route::get('content', [Client\ContentController::class, 'index']);
                Route::get('content/{post}', [Client\ContentController::class, 'show'])->whereNumber('post');
                Route::get('media/{media}', [Client\ContentController::class, 'previewMedia'])->whereNumber('media');
                Route::get('media/{media}/download', [Client\ContentController::class, 'downloadMedia'])->whereNumber('media');
            });
        });
    });
});