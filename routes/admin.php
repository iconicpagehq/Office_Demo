<?php

use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\ClientReportingController;
use App\Http\Controllers\Admin\CostingReportController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\FrameController;
use App\Http\Controllers\Admin\HolidayController;
use App\Http\Controllers\Admin\LeaveController;
use App\Http\Controllers\Admin\PeriodController;
use App\Http\Controllers\Admin\RecognitionController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin routes
|--------------------------------------------------------------------------
|
| Loaded from routes/web.php inside the existing authenticated group, so these
| inherit `auth:sanctum` and `active` (the deactivated-user check) and sit
| behind the same session handling as the rest of the app.
|
| Permissions:
|   /admin/users        users.view, users.create, users.edit
|   /admin/departments  departments.view, departments.create, departments.edit
|   /admin/roles        roles.view, roles.edit
|   /admin/audit-logs   audit_logs.view
|   /admin/settings     settings.view
|   /admin/gamification/frames        avatar_frames.view, .create, .edit,
|                                     .delete, .award, .revoke
|   /admin/gamification/recognitions  recognitions.view, .recommend, .manage
|   /admin/gamification/periods       performance_periods.view, .finalize
|
| Every mutating action is additionally re-checked inside the controller, so
| hiding a button is never the only thing standing between a user and a change.
|
| Note: there is no delete route. The User model has no SoftDeletes and every
| business table references users, so a hard delete would orphan data. Users
| are deactivated instead, which is reversible.
|
*/

Route::prefix('admin')->name('admin.')->group(function () {

    // ---- Users -------------------------------------------------------------
    Route::get('users', [UserController::class, 'index'])
        ->middleware('permission:users.view')->name('users.index');
    Route::get('users/create', [UserController::class, 'create'])
        ->middleware('permission:users.create')->name('users.create');
    Route::post('users', [UserController::class, 'store'])
        ->middleware('permission:users.create')->name('users.store');
    Route::get('users/{user}', [UserController::class, 'show'])
        ->name('users.show');
    Route::get('users/{user}/edit', [UserController::class, 'edit'])
        ->middleware('permission:users.edit')->name('users.edit');
    Route::match(['put', 'patch'], 'users/{user}', [UserController::class, 'update'])
        ->middleware('permission:users.edit')->name('users.update');
    Route::post('users/{user}/toggle', [UserController::class, 'toggleStatus'])
        ->middleware('permission:users.edit')->name('users.toggle');
    Route::post('users/{user}/reset-password', [UserController::class, 'resetPassword'])
        ->middleware('permission:users.edit')->name('users.reset-password');

    // ---- Client reporting --------------------------------------------------
    Route::prefix('client-reporting')->name('client-reporting.')->middleware('permission:client_reporting.manage')->group(function () {
        Route::get('/', [ClientReportingController::class, 'index'])->name('index');
        Route::get('customers/{customer}', [ClientReportingController::class, 'show'])->name('customers.show');
        Route::patch('customers/{customer}/portal', [ClientReportingController::class, 'updatePortal'])->name('customers.portal.update');
        Route::post('customers/{customer}/users', [ClientReportingController::class, 'storeUser'])->name('customers.users.store');
        Route::post('customers/{customer}/users/attach', [ClientReportingController::class, 'attachUser'])->name('customers.users.attach');
        Route::post('customers/{customer}/users/{user}/toggle', [ClientReportingController::class, 'toggleUser'])->name('customers.users.toggle');
        Route::delete('customers/{customer}/users/{user}', [ClientReportingController::class, 'detachUser'])->name('customers.users.detach');
    });

    // ---- Departments -------------------------------------------------------
    // No delete route: users.department stores the department name as a string,
    // so removing a row would strand its users with a department that no
    // longer exists. Deactivate instead, which is reversible.
    //
    // show must be registered before the {department}/edit pair so "edit" is
    // not swallowed as a department slug.
    Route::get('departments', [DepartmentController::class, 'index'])
        ->middleware('permission:departments.view')->name('departments.index');
    Route::get('departments/create', [DepartmentController::class, 'create'])
        ->middleware('permission:departments.create')->name('departments.create');
    Route::post('departments', [DepartmentController::class, 'store'])
        ->middleware('permission:departments.create')->name('departments.store');
    Route::get('departments/{department}', [DepartmentController::class, 'show'])
        ->middleware('permission:departments.view')->name('departments.show');
    Route::get('departments/{department}/edit', [DepartmentController::class, 'edit'])
        ->middleware('permission:departments.edit')->name('departments.edit');
    Route::match(['put', 'patch'], 'departments/{department}', [DepartmentController::class, 'update'])
        ->middleware('permission:departments.edit')->name('departments.update');

    // ---- Roles and permissions ---------------------------------------------
    Route::get('roles', [RoleController::class, 'index'])
        ->middleware('permission:roles.view')->name('roles.index');
    Route::get('roles/{role}/edit', [RoleController::class, 'edit'])
        ->middleware('permission:roles.edit')->name('roles.edit');
    Route::match(['put', 'patch'], 'roles/{role}', [RoleController::class, 'update'])
        ->middleware('permission:roles.edit')->name('roles.update');

    // ---- Audit log (read only) ---------------------------------------------
    Route::get('audit-logs', [AuditLogController::class, 'index'])
        ->middleware('permission:audit_logs.view')->name('audit-logs.index');

    // ---- Attendance (Employee Attendance Management) -----------------------
    Route::get('attendance', [AttendanceController::class, 'index'])
        ->middleware('permission:attendance.view')->name('attendance.index');
    Route::get('attendance/monthly', [AttendanceController::class, 'monthly'])
        ->middleware('permission:attendance.view')->name('attendance.monthly');
    Route::post('attendance/mark-absents', [AttendanceController::class, 'markAbsents'])
        ->middleware('permission:attendance.create')->name('attendance.mark-absents');
    Route::get('attendance/settings', [AttendanceController::class, 'settings'])
        ->middleware('permission:attendance.create')->name('attendance.settings');
    Route::post('attendance/settings', [AttendanceController::class, 'updateSettings'])
        ->middleware('permission:attendance.create')->name('attendance.settings.update');
    Route::post('attendance/auto-punch-out', [AttendanceController::class, 'triggerAutoPunchOut'])
        ->middleware('permission:attendance.create')->name('attendance.auto-punch-out');
    Route::get('attendance/create', [AttendanceController::class, 'create'])
        ->middleware('permission:attendance.create')->name('attendance.create');
    Route::post('attendance', [AttendanceController::class, 'store'])
        ->middleware('permission:attendance.create')->name('attendance.store');
    Route::get('attendance/{attendance}/edit', [AttendanceController::class, 'edit'])
        ->middleware('permission:attendance.edit')->name('attendance.edit');
    Route::match(['put', 'patch'], 'attendance/{attendance}', [AttendanceController::class, 'update'])
        ->middleware('permission:attendance.edit')->name('attendance.update');
    Route::delete('attendance/{attendance}', [AttendanceController::class, 'destroy'])
        ->middleware('permission:attendance.delete')->name('attendance.destroy');

    // ---- Holidays Management (HR Portal) -----------------------------------
    Route::get('holidays', [HolidayController::class, 'index'])
        ->middleware('permission:holidays.view')->name('holidays.index');
    Route::post('holidays', [HolidayController::class, 'store'])
        ->middleware('permission:holidays.create')->name('holidays.store');
    Route::match(['put', 'patch'], 'holidays/{holiday}', [HolidayController::class, 'update'])
        ->middleware('permission:holidays.edit')->name('holidays.update');
    Route::delete('holidays/{holiday}', [HolidayController::class, 'destroy'])
        ->middleware('permission:holidays.delete')->name('holidays.destroy');

    // ---- Leave Management --------------------------------------------------
    Route::get('leaves', [LeaveController::class, 'index'])
        ->middleware('permission:leaves.view')->name('leaves.index');
    Route::get('leaves/balances', [LeaveController::class, 'balances'])
        ->middleware('permission:leaves.view')->name('leaves.balances');
    Route::post('leaves/balances/{balance}', [LeaveController::class, 'updateBalance'])
        ->middleware('permission:leaves.settings')->name('leaves.balances.update');
    Route::get('leaves/types', [LeaveController::class, 'types'])
        ->middleware('permission:leaves.settings')->name('leaves.types');
    Route::post('leaves/types', [LeaveController::class, 'storeType'])
        ->middleware('permission:leaves.settings')->name('leaves.types.store');
    Route::match(['put', 'patch'], 'leaves/types/{type}', [LeaveController::class, 'updateType'])
        ->middleware('permission:leaves.settings')->name('leaves.types.update');
    Route::get('leaves/create', [LeaveController::class, 'create'])
        ->middleware('permission:leaves.create')->name('leaves.create');
    Route::post('leaves', [LeaveController::class, 'store'])
        ->middleware('permission:leaves.create')->name('leaves.store');
    Route::get('leaves/{leave}/edit', [LeaveController::class, 'edit'])
        ->middleware('permission:leaves.edit')->name('leaves.edit');
    Route::match(['put', 'patch'], 'leaves/{leave}', [LeaveController::class, 'update'])
        ->middleware('permission:leaves.edit')->name('leaves.update');
    Route::post('leaves/{leave}/approve', [LeaveController::class, 'approve'])
        ->middleware('permission:leaves.approve')->name('leaves.approve');
    Route::post('leaves/{leave}/reject', [LeaveController::class, 'reject'])
        ->middleware('permission:leaves.approve')->name('leaves.reject');
    Route::delete('leaves/{leave}', [LeaveController::class, 'destroy'])
        ->middleware('permission:leaves.delete')->name('leaves.destroy');

    // ---- Employee Costing & Company Reports (Owner / Admin) ----------------
    Route::get('reports/costing', [CostingReportController::class, 'index'])
        ->middleware('permission:reports.costing')->name('reports.costing');
    Route::post('employee-salaries/{salary}/approve', [CostingReportController::class, 'approveSalary'])
        ->middleware('permission:reports.costing')->name('salaries.approve');
    Route::post('employee-salaries/{salary}/reject', [CostingReportController::class, 'rejectSalary'])
        ->middleware('permission:reports.costing')->name('salaries.reject');

    // ---- Gamification ------------------------------------------------------
    Route::prefix('gamification')->name('gamification.')->group(function () {
        Route::get('frames', [FrameController::class, 'index'])
            ->middleware('permission:avatar_frames.view')->name('frames.index');
        Route::get('frames/create', [FrameController::class, 'create'])
            ->middleware('permission:avatar_frames.create')->name('frames.create');
        Route::post('frames', [FrameController::class, 'store'])
            ->middleware('permission:avatar_frames.create')->name('frames.store');
        Route::get('frames/{avatarFrame}', [FrameController::class, 'show'])
            ->whereNumber('avatarFrame')
            ->middleware('permission:avatar_frames.view')->name('frames.show');
        Route::get('frames/{avatarFrame}/edit', [FrameController::class, 'edit'])
            ->whereNumber('avatarFrame')
            ->middleware('permission:avatar_frames.edit')->name('frames.edit');
        Route::put('frames/{avatarFrame}', [FrameController::class, 'update'])
            ->whereNumber('avatarFrame')
            ->middleware('permission:avatar_frames.edit')->name('frames.update');
        Route::post('frames/{avatarFrame}/toggle', [FrameController::class, 'toggle'])
            ->whereNumber('avatarFrame')
            ->middleware('permission:avatar_frames.edit')->name('frames.toggle');
        Route::delete('frames/{avatarFrame}', [FrameController::class, 'destroy'])
            ->whereNumber('avatarFrame')
            ->middleware('permission:avatar_frames.delete')->name('frames.destroy');
        Route::post('frames/{avatarFrame}/award', [FrameController::class, 'award'])
            ->whereNumber('avatarFrame')
            ->middleware('permission:avatar_frames.award')->name('frames.award');
        Route::post('frame-unlocks/{unlock}/revoke', [FrameController::class, 'revoke'])
            ->whereNumber('unlock')
            ->middleware('permission:avatar_frames.revoke')->name('frames.revoke');

        Route::get('recognitions', [RecognitionController::class, 'index'])
            ->middleware('permission:recognitions.view')->name('recognitions.index');
        Route::post('recognitions', [RecognitionController::class, 'store'])
            ->middleware('permission:recognitions.recommend')->name('recognitions.store');
        Route::get('recognitions/{award}', [RecognitionController::class, 'show'])
            ->whereNumber('award')
            ->middleware('permission:recognitions.view')->name('recognitions.show');
        Route::post('recognitions/{award}/approve', [RecognitionController::class, 'approve'])
            ->whereNumber('award')
            ->middleware('permission:recognitions.manage')->name('recognitions.approve');
        Route::post('recognitions/{award}/award', [RecognitionController::class, 'award'])
            ->whereNumber('award')
            ->middleware('permission:recognitions.manage')->name('recognitions.award');
        Route::post('recognitions/{award}/reject', [RecognitionController::class, 'reject'])
            ->whereNumber('award')
            ->middleware('permission:recognitions.manage')->name('recognitions.reject');
        Route::post('recognitions/{award}/revoke', [RecognitionController::class, 'revoke'])
            ->whereNumber('award')
            ->middleware('permission:recognitions.manage')->name('recognitions.revoke');

        Route::get('periods', [PeriodController::class, 'index'])
            ->middleware('permission:performance_periods.view')->name('periods.index');
        Route::post('periods', [PeriodController::class, 'store'])
            ->middleware('permission:performance_periods.finalize')->name('periods.store');
        Route::get('periods/{period}', [PeriodController::class, 'show'])
            ->whereNumber('period')
            ->middleware('permission:performance_periods.view')->name('periods.show');
        Route::post('periods/{period}/finalize', [PeriodController::class, 'finalize'])
            ->whereNumber('period')
            ->middleware('permission:performance_periods.finalize')->name('periods.finalize');
        Route::post('periods/{period}/publish', [PeriodController::class, 'publish'])
            ->whereNumber('period')
            ->middleware('permission:performance_periods.finalize')->name('periods.publish');
        Route::post('periods/{period}/correct', [PeriodController::class, 'correct'])
            ->whereNumber('period')
            ->middleware('permission:performance_periods.finalize')->name('periods.correct');
        Route::post('periods/{period}/recognition', [PeriodController::class, 'generateRecognition'])
            ->whereNumber('period')
            ->middleware('permission:recognitions.manage')->name('periods.recognition');
    });

    // ---- Settings (placeholder) --------------------------------------------
    Route::get('settings', [SettingsController::class, 'index'])
        ->middleware('permission:settings.view')->name('settings.index');

    // ---- System Upgrade & Migrations (Admin Only) --------------------------
    Route::get('system/run-migrations', function () {
        if (! auth()->user()->isAdmin()) {
            abort(403);
        }

        \Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
        $output = \Illuminate\Support\Facades\Artisan::output();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        \Illuminate\Support\Facades\Artisan::call('optimize:clear');

        return response("<pre style='background:#1e293b;color:#10b981;padding:25px;border-radius:12px;font-family:monospace;font-size:14px;line-height:1.6;'><b>System Upgrade & Migrations Complete:</b>\n\n{$output}\n✅ Permissions cache flushed and synchronized successfully!\n\n<a href='/admin/roles' style='color:#38bdf8;text-decoration:underline;'>&larr; Return to Roles & Permissions</a></pre>");
    })->name('system.migrate');
});