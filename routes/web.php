<?php

use App\Http\Controllers\Admin\AdminDashboardController;
use App\Http\Controllers\Admin\AdminTenantController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\TenantAttendanceReopenPermissionController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TenantAccessController;
use App\Http\Controllers\TenantAttendanceAdjustmentController;
use App\Http\Controllers\TenantAttendanceReportController;
use App\Http\Controllers\TenantBranchController;
use App\Http\Controllers\TenantEmployeeController;
use App\Http\Controllers\TenantKioskPunchController;
use App\Http\Controllers\TenantUserController;
use App\Http\Controllers\TenantWorkspaceController;
use App\Services\LoginDestination;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/dashboard', function (LoginDestination $destination) {
    $route = $destination->routeFor(request()->user());

    abort_if($route === null, 403);

    return redirect()->route($route);
})->middleware(['auth', 'active-user'])->name('dashboard');

Route::middleware(['auth', 'active-user'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'active-user', 'super-admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', AdminDashboardController::class)->name('dashboard');
    Route::get('/tenants', [AdminTenantController::class, 'index'])->name('tenants.index');
    Route::get('/tenants/create', [AdminTenantController::class, 'create'])->name('tenants.create');
    Route::post('/tenants', [AdminTenantController::class, 'store'])->name('tenants.store');
    Route::get('/tenants/{tenant}/edit', [AdminTenantController::class, 'edit'])->name('tenants.edit');
    Route::put('/tenants/{tenant}', [AdminTenantController::class, 'update'])->name('tenants.update');
    Route::post('/tenants/{tenant}/provision', [AdminTenantController::class, 'provision'])->name('tenants.provision');
    Route::post('/tenants/{tenant}/admin-password-reset', [AdminTenantController::class, 'sendAdminPasswordReset'])->name('tenants.admin-password-reset');
    Route::post('/tenants/{tenant}/attendance-reopen-permissions', [TenantAttendanceReopenPermissionController::class, 'store'])
        ->middleware('throttle:5,1')
        ->name('tenants.attendance-reopen-permissions.store');
    Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
    Route::get('/users/create', [AdminUserController::class, 'create'])->name('users.create');
    Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
    Route::get('/users/{user}/edit', [AdminUserController::class, 'edit'])->name('users.edit');
    Route::put('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
    Route::put('/users/{user}/password', [AdminUserController::class, 'resetPassword'])->name('users.password');
});

Route::middleware(['auth', 'active-user'])->group(function () {
    Route::get('/tenant/choose', [TenantAccessController::class, 'choose'])->name('tenant.choose');
    Route::post('/tenant/choose', [TenantAccessController::class, 'select'])->name('tenant.select');
    Route::get('/tenant', [TenantWorkspaceController::class, 'dashboard'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.dashboard');
    Route::middleware('tenant.context:tenant_admin')->prefix('/tenant/usuarios')->name('tenant.users.')->group(function () {
        Route::get('/', [TenantUserController::class, 'index'])->name('index');
        Route::post('/', [TenantUserController::class, 'store'])->name('store');
        Route::patch('/{user}', [TenantUserController::class, 'update'])->name('update');
        Route::delete('/{user}', [TenantUserController::class, 'destroy'])->name('destroy');
    });
    Route::get('/tenant/sucursales', [TenantBranchController::class, 'index'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.branches.index');
    Route::get('/tenant/sucursales/create', [TenantBranchController::class, 'create'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.branches.create');
    Route::post('/tenant/sucursales', [TenantBranchController::class, 'store'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.branches.store');
    Route::get('/tenant/sucursales/{branch}/edit', [TenantBranchController::class, 'edit'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.branches.edit');
    Route::put('/tenant/sucursales/{branch}', [TenantBranchController::class, 'update'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.branches.update');
    Route::patch('/tenant/sucursales/{branch}/estado', [TenantBranchController::class, 'setActive'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.branches.state');
    Route::get('/tenant/empleados', [TenantEmployeeController::class, 'index'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.employees.index');
    Route::get('/tenant/empleados/create', [TenantEmployeeController::class, 'create'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.employees.create');
    Route::post('/tenant/empleados', [TenantEmployeeController::class, 'store'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.employees.store');
    Route::get('/tenant/empleados/{employee}/edit', [TenantEmployeeController::class, 'edit'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.employees.edit');
    Route::put('/tenant/empleados/{employee}', [TenantEmployeeController::class, 'update'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.employees.update');
    Route::patch('/tenant/empleados/{employee}/estado', [TenantEmployeeController::class, 'setActive'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.employees.state');
    Route::get('/tenant/reportes/asistencia', TenantAttendanceReportController::class)
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.reports.attendance');
    Route::post('/tenant/asistencia/ajustes', [TenantAttendanceAdjustmentController::class, 'store'])
        ->middleware('tenant.context:tenant_admin')
        ->name('tenant.attendance.adjustments.store');
    Route::get('/tenant/reloj', [TenantWorkspaceController::class, 'kiosk'])
        ->middleware('tenant.context:tenant_admin,manager')
        ->name('tenant.clock');
    Route::post('/tenant/reloj/checada', [TenantKioskPunchController::class, 'store'])
        ->middleware(['tenant.context:tenant_admin,manager', 'throttle:tenant-kiosk-pin'])
        ->name('tenant.clock.punches.store');
    Route::get('/clock', [TenantWorkspaceController::class, 'clock'])
        ->middleware('tenant.context:employee,tenant_admin,manager')
        ->name('employee.clock');
});

require __DIR__.'/auth.php';
