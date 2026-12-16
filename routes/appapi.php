<?php

use App\Http\Controllers\AppApi\Admin;
use App\Http\Controllers\AppApi\AuthController;
use App\Http\Controllers\AppApi\Client;
use App\Http\Controllers\AppApi\NotificationController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Android App API (v1)
|--------------------------------------------------------------------------
|
| Exactly two roles are supported by this surface:
|   - admin  : full staff workspace (Spatie role `admin`)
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
            'roles' => ['admin', 'client'],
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

        // ---- Admin ---------------------------------------------------------
        Route::prefix('admin')->name('admin.')->middleware('role:admin')->group(function () {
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
            Route::post('projects', [Admin\ProjectController::class, 'store']);
            Route::get('projects/{project}', [Admin\ProjectController::class, 'show']);
            Route::put('projects/{project}', [Admin\ProjectController::class, 'update']);
            Route::delete('projects/{project}', [Admin\ProjectController::class, 'destroy']);
            Route::get('projects/{project}/tasks', [Admin\ProjectController::class, 'tasks']);

            // Tasks
            Route::get('tasks', [Admin\TaskController::class, 'index']);
            Route::get('tasks/stats', [Admin\TaskController::class, 'stats']);
            Route::post('tasks', [Admin\TaskController::class, 'store']);
            Route::get('tasks/{task}', [Admin\TaskController::class, 'show']);
            Route::put('tasks/{task}', [Admin\TaskController::class, 'update']);
            Route::patch('tasks/{task}/status', [Admin\TaskController::class, 'updateStatus']);
            Route::delete('tasks/{task}', [Admin\TaskController::class, 'destroy']);
            Route::post('tasks/{task}/comments', [Admin\TaskController::class, 'addComment']);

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
            Route::delete('content/media/{media}', [Admin\ContentController::class, 'deleteMedia']);
            Route::get('content/media/{media}', [Admin\ContentController::class, 'previewMedia']);
            Route::get('content/media/{media}/download', [Admin\ContentController::class, 'downloadMedia']);
        });

        // ---- Client --------------------------------------------------------
        Route::prefix('client')->name('client.')->middleware([
            'role:client_reporting',
            'permission:client_reporting.view',
            'app_client',
        ])->group(function () {
            // Available before onboarding is complete.
            Route::get('onboarding', [Client\OnboardingController::class, 'show']);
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
                Route::get('content', [Client\ContentController::class, 'index']);
                Route::get('content/{post}', [Client\ContentController::class, 'show'])->whereNumber('post');
                Route::get('media/{media}', [Client\ContentController::class, 'previewMedia'])->whereNumber('media');
                Route::get('media/{media}/download', [Client\ContentController::class, 'downloadMedia'])->whereNumber('media');
            });
        });
    });
});