<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// Controllers
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\EmpPortalController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\LeaveStatusController;
use App\Http\Controllers\LeaveRequestController;

// ==================================
// 0. HEALTH CHECK
// ==================================
Route::get('/health', function () {
    try {
        DB::select('SELECT 1');
        return response()->json(['status' => 'ok', 'db' => 'up', 'time' => now()->toIso8601String()]);
    } catch (\Throwable $e) {
        Log::error('Health check failed', ['error' => $e->getMessage()]);
        return response()->json(['status' => 'degraded', 'db' => 'down'], 503);
    }
});

// ==================================
// 1. PUBLIC & AUTHENTICATION ROUTES
// ==================================
Route::get('/', function () {
    if (Auth::check()) {
        return Auth::user()->role === 'admin' ? redirect('/dashboard') : redirect('/portal');
    }
    return view('auth.guest_entry');
})->name('login');

Route::post('/login', [AuthController::class, 'login']);
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');


// ======================
// 2. EMPLOYEE WORKSPACE 
// ======================
Route::middleware(['auth'])->group(function () {

    Route::get('/portal', [EmpPortalController::class, 'index'])->name('employee.portal');

    Route::get('/portal/face/challenge', [EmpPortalController::class, 'faceChallenge']);
    Route::post('/portal/face/enroll',   [EmpPortalController::class, 'enrollFace']);
    Route::post('/portal/clock-in',  [EmpPortalController::class, 'clockIn']);
    Route::post('/portal/clock-out', [EmpPortalController::class, 'clockOut']);
    Route::post('/portal/leave-request', [EmpPortalController::class, 'requestLeave']);
    Route::post('/portal/leave/{id}/withdraw', [EmpPortalController::class, 'withdrawLeave']);
});


// ===================
// 3. ADMIN WORKSPACE 
// ===================
Route::middleware(['auth', 'role:admin'])->group(function () {

    Route::get('/dashboard', [AdminDashboardController::class, 'index'])->name('admin.dashboard');

    Route::get('/leave/status', [LeaveStatusController::class, 'index'])->name('admin.leave_status');

    Route::get('/leave/requests', [LeaveRequestController::class, 'index'])->name('admin.leavereq');
    Route::post('/leave/requests/approve-all', [LeaveRequestController::class, 'approveAllPending']);
    Route::post('/leave/requests/{id}/approve', [LeaveRequestController::class, 'approve']);
    Route::post('/leave/requests/{id}/reject', [LeaveRequestController::class, 'reject']);

    Route::get('/employees', [EmployeeController::class, 'index'])->name('admin.employees');

    Route::get('/attendance/records', [AttendanceController::class, 'index'])->name('admin.attendance');
    Route::get('/attendance/selfie/{employee}/{date}/{status}', [AttendanceController::class, 'selfie'])
        ->where(['date' => '\d{4}-\d{2}-\d{2}', 'status' => 'in|out']);
});