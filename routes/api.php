<?php

use App\Http\Controllers\AttendanceApiController;
use App\Http\Controllers\EmployeeLeaveApiController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/presensi/{source}')
    ->middleware(['attendance.token', 'throttle:60,1'])
    ->group(function (): void {
        Route::get('/attendance', [AttendanceApiController::class, 'dashboard']);
        Route::post('/attendance/clock', [AttendanceApiController::class, 'clock']);
        Route::get('/attendance/month', [AttendanceApiController::class, 'month']);
        Route::get('/leave', [EmployeeLeaveApiController::class, 'index']);
        Route::post('/leave', [EmployeeLeaveApiController::class, 'store']);
        Route::get('/leave/approvals', [EmployeeLeaveApiController::class, 'approvals']);
        Route::post('/leave/{leaveRequest}/approve', [EmployeeLeaveApiController::class, 'approve']);
        Route::post('/leave/{leaveRequest}/reject', [EmployeeLeaveApiController::class, 'reject']);
        Route::post('/leave/push-subscriptions', [EmployeeLeaveApiController::class, 'subscribe']);
    });
