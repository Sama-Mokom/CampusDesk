<?php

use App\Http\Controllers\AdministrativeActionController;
use App\Http\Controllers\AdminOverviewController;
use App\Http\Controllers\AdminReferenceController;
use App\Http\Controllers\AdminUserController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\DeptAdminController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\PickupController;
use App\Http\Controllers\ReferenceDataController;
use App\Http\Controllers\ReceiptController;
use App\Http\Controllers\RequestController;
use App\Http\Controllers\RequestStageController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/version', function () {
    return response()
        ->json([
            'build_sha' => config('app.build_sha'),
            'build_time' => config('app.build_time'),
        ])
        ->header('Cache-Control', 'no-store');
});

Route::middleware(['auth:sanctum', 'active_account'])->get('/user', function (Request $request) {
    return $request->user()->loadMissing(['studentProfile', 'staffProfile.departments']);
});
Route::middleware(['auth:sanctum', 'active_account'])->group(function () {
    Route::get('/attachments/{attachment}', [AttachmentController::class, 'show']);
});
Route::middleware(['auth:sanctum', 'active_account', 'throttle:60,1'])->group(function () {
    Route::get('/requests/{request}', [RequestController::class, 'show']);
    Route::get('/requests/{request}/receipt', [ReceiptController::class, 'show']);
    Route::get('/requests/{request}/receipt.pdf', [ReceiptController::class, 'pdf']);
    Route::post('/requests/{request}/reopen', [RequestController::class, 'reopen']);
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
});
Route::middleware(['auth:sanctum', 'active_account', 'student', 'throttle:60,1'])->group(function () {
    Route::get('/requests', [RequestController::class, 'index']);
});

Route::middleware(['auth:sanctum', 'active_account', 'student', 'throttle:30,1'])->group(function () {
    Route::post('/requests', [RequestController::class, 'store']);
    Route::patch('/requests/{request}/collect', [RequestController::class, 'collect']);
    Route::patch('/requests/{docRequest}/tier', [PaymentController::class, 'switchTier']);
    Route::post('/requests/{docRequest}/payments', [PaymentController::class, 'initiate']);
    Route::post('/requests/{docRequest}/payments/{payment}/verify', [PaymentController::class, 'verify']);
});

Route::post('/webhooks/payments/{provider}', [PaymentWebhookController::class, 'handle'])
    ->middleware('throttle:120,1');

Route::middleware(['auth:sanctum', 'active_account', 'staff', 'throttle:60,1'])->group(function () {
    // staff-only routes go here
    Route::get('/requests/{docRequest}/stages', [RequestStageController::class, 'forRequest']);
    Route::get('/stages', [RequestStageController::class, 'index']);
    Route::get('/stages/my-cases', [RequestStageController::class, 'myCases']);
    Route::post('requests/{docRequest}/stages/{stage}/claim', [RequestStageController::class, 'claim']);
    Route::patch('requests/{docRequest}/stages/{stage}/resolve', [RequestStageController::class, 'resolve']);
});
Route::middleware(['auth:sanctum', 'active_account', 'dept_admin', 'throttle:60,1'])->group(function () {
    Route::get('/dept-admin/requests', [DeptAdminController::class, 'index']);
    Route::patch('/dept-admin/stages/{stage}/reassign', [DeptAdminController::class, 'reassign']);
});

// Counter work: any staff member, scoped to their own departments in the controller.
Route::middleware(['auth:sanctum', 'active_account', 'staff', 'throttle:60,1'])->group(function () {
    Route::get('/pickup/receipts/{code}', [PickupController::class, 'lookup'])->middleware('throttle:30,1');
    Route::post('/pickup/handovers', [PickupController::class, 'handover']);
    Route::post('/pickup/handovers/override', [PickupController::class, 'override']);
    Route::get('/pickup/awaiting', [PickupController::class, 'awaiting']);
});

Route::prefix('admin')->middleware(['auth:sanctum', 'active_account', 'super_admin', 'throttle:60,1'])->group(function () {
    foreach (['faculties', 'departments', 'programmes', 'request-types'] as $kind) {
        Route::get($kind, [AdminReferenceController::class, 'index'])->defaults('kind', $kind);
        Route::post($kind, [AdminReferenceController::class, 'store'])->defaults('kind', $kind);
        Route::patch("$kind/{id}", [AdminReferenceController::class, 'update'])->defaults('kind', $kind);
        Route::delete("$kind/{id}", [AdminReferenceController::class, 'destroy'])->defaults('kind', $kind);
    }
    Route::get('users', [AdminUserController::class, 'index']);
    Route::post('users', [AdminUserController::class, 'store']);
    Route::get('users/{user}', [AdminUserController::class, 'show']);
    Route::patch('users/{user}', [AdminUserController::class, 'update']);
    Route::delete('users/{user}', [AdminUserController::class, 'destroy']);
    Route::patch('users/{user}/admin-level', [AdminUserController::class, 'adminLevel']);
    Route::patch('users/{user}/disable', [AdminUserController::class, 'disable']);
    Route::patch('users/{user}/enable', [AdminUserController::class, 'enable']);
    Route::get('stats', [AdminOverviewController::class, 'stats']);
    Route::get('requests', [AdminOverviewController::class, 'requests']);
    Route::get('requests/{request}', [AdminOverviewController::class, 'show']);
    Route::patch('requests/{request}/pickup-office', [PickupController::class, 'repointOffice']);
    Route::get('audit-log', [AdminOverviewController::class, 'audit']);
    Route::get('administrative-actions', [AdministrativeActionController::class, 'index']);
});

// Public Reference Data Endpoints
Route::get('/faculties', [ReferenceDataController::class, 'faculties']);
Route::get('/departments', [ReferenceDataController::class, 'departments']);
Route::get('/programmes', [ReferenceDataController::class, 'programmes']);
Route::get('/request-types', [ReferenceDataController::class, 'requestTypes']);
require __DIR__.'/auth.php';
