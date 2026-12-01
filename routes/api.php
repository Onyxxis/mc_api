<?php

use App\Http\Controllers\Api\V1\Admin\AdminController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ClosureController;
use App\Http\Controllers\Api\V1\EmployeeController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SaleController;
use App\Http\Controllers\Api\V1\ShopController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\Api\V1\TransferController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {

    // ---- Public (limité en débit) -------------------------------------------------
    Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:login')->name('auth.login');
    Route::post('auth/password/forgot', [AuthController::class, 'forgot'])->middleware('throttle:otp')->name('auth.forgot');
    Route::post('auth/password/reset', [AuthController::class, 'reset'])->middleware('throttle:otp')->name('auth.reset');

    // ---- Authentifié, tous profils ------------------------------------------------
    Route::middleware(['auth:sanctum', 'account.active', 'throttle:api'])->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::post('auth/logout-all', [AuthController::class, 'logoutAll'])->name('auth.logout_all');
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/refresh', [AuthController::class, 'refresh'])->name('auth.refresh');
        Route::get('auth/sessions', [AuthController::class, 'sessions'])->name('auth.sessions');
        Route::delete('auth/sessions/{id}', [AuthController::class, 'revokeSession'])->name('auth.sessions.revoke');
        Route::post('auth/password/change', [AuthController::class, 'changePassword'])->middleware('throttle:sensitive')->name('auth.change_password');

        // Enrôlement MFA (session limitée du superadministrateur)
        Route::post('auth/mfa/begin', [AuthController::class, 'mfaBegin'])->middleware(['role:superadmin', 'ability:mfa:setup'])->name('auth.mfa.begin');
        Route::post('auth/mfa/confirm', [AuthController::class, 'mfaConfirm'])->middleware(['role:superadmin', 'ability:mfa:setup', 'throttle:sensitive'])->name('auth.mfa.confirm');
    });

    // ---- Boutique : propriétaire et employés (jamais le superadministrateur) ------
    Route::middleware(['auth:sanctum', 'ability:shop', 'account.active', 'role:owner,employee', 'throttle:api'])->group(function () {
        Route::get('notification-settings', [AuthController::class, 'notificationSettings']);
        Route::put('notification-settings', [AuthController::class, 'updateNotificationSettings']);
        Route::put('profile/locale', [AuthController::class, 'updateLocale']);

        Route::get('shop', [ShopController::class, 'show']);
        Route::patch('shop', [ShopController::class, 'update']);

        Route::get('employees', [EmployeeController::class, 'index']);
        Route::post('employees', [EmployeeController::class, 'store'])->middleware('throttle:sensitive');
        Route::get('employees/{id}', [EmployeeController::class, 'show']);
        Route::patch('employees/{id}', [EmployeeController::class, 'update']);
        Route::put('employees/{id}/permissions', [EmployeeController::class, 'permissions']);
        Route::post('employees/{id}/activate', [EmployeeController::class, 'activate']);
        Route::post('employees/{id}/deactivate', [EmployeeController::class, 'deactivate']);
        Route::post('employees/{id}/reset-password', [EmployeeController::class, 'resetPassword'])->middleware('throttle:sensitive');

        Route::get('categories', [ProductController::class, 'categories']);
        Route::post('categories', [ProductController::class, 'storeCategory']);
        Route::get('products', [ProductController::class, 'index']);
        Route::post('products', [ProductController::class, 'store']);
        Route::get('products/{id}', [ProductController::class, 'show']);
        Route::patch('products/{id}', [ProductController::class, 'update']);
        Route::delete('products/{id}', [ProductController::class, 'destroy']);
        Route::post('products/{id}/activate', [ProductController::class, 'activate']);
        Route::post('products/{id}/deactivate', [ProductController::class, 'deactivate']);
        Route::post('products/{id}/photo', [ProductController::class, 'uploadPhoto']);
        Route::get('products/{id}/photo', [ProductController::class, 'photo']);

        Route::get('sales', [SaleController::class, 'index']);
        Route::get('sales/product-day', [SaleController::class, 'productDay']);
        Route::post('sales', [SaleController::class, 'store']);
        Route::post('sales/recap', [SaleController::class, 'recap']);
        Route::post('calculator/commit', [SaleController::class, 'commitCalculator']);
        Route::get('sales/{id}', [SaleController::class, 'show']);
        Route::patch('sales/{id}', [SaleController::class, 'update']);
        Route::post('sales/{id}/cancel', [SaleController::class, 'cancel']);

        Route::get('reference/transfers', [TransferController::class, 'reference']);
        Route::get('transfers', [TransferController::class, 'index']);
        Route::get('transfers/summary', [TransferController::class, 'daySummary']);
        Route::post('transfers', [TransferController::class, 'store']);
        Route::get('transfers/{id}', [TransferController::class, 'show']);
        Route::patch('transfers/{id}', [TransferController::class, 'update']);
        Route::post('transfers/{id}/cancel', [TransferController::class, 'cancel']);

        Route::get('closures/status', [ClosureController::class, 'status']);
        Route::get('closures/recap', [ClosureController::class, 'recap']);
        Route::get('closures/history', [ClosureController::class, 'history']);
        Route::post('closures/employee', [ClosureController::class, 'closeEmployee']);
        Route::post('closures/shop', [ClosureController::class, 'closeShop']);
        Route::post('closures/shop/reopen', [ClosureController::class, 'reopenShop']);
        Route::post('closures/employee/reopen', [ClosureController::class, 'reopenEmployee']);

        Route::get('dashboard', [ReportController::class, 'dashboard']);
        Route::get('reports', [ReportController::class, 'summary']);
        Route::get('exports/report', [ReportController::class, 'export'])->middleware('throttle:sensitive');

        Route::post('sync/batch', [SyncController::class, 'batch'])->middleware('throttle:sync');
        Route::get('sync/pending', [SyncController::class, 'pending']);
        Route::post('sync/pending/{id}/resolve', [SyncController::class, 'resolve']);
    });

    // ---- Administration : superadministrateur avec MFA ----------------------------
    Route::prefix('admin')->middleware(['auth:sanctum', 'ability:admin', 'account.active', 'role:superadmin', 'throttle:api'])->group(function () {
        Route::get('overview', [AdminController::class, 'overview']);
        Route::get('shops', [AdminController::class, 'shops']);
        Route::post('shops', [AdminController::class, 'createShop'])->middleware('throttle:sensitive');
        Route::get('shops/{id}', [AdminController::class, 'showShop']);
        Route::patch('shops/{id}', [AdminController::class, 'updateShop']);
        Route::post('shops/{id}/status', [AdminController::class, 'setShopStatus'])->middleware('throttle:sensitive');
        Route::get('owners', [AdminController::class, 'owners']);
        Route::post('owners/{id}/active', [AdminController::class, 'setOwnerActive'])->middleware('throttle:sensitive');
        Route::post('owners/{id}/reset-password', [AdminController::class, 'resetOwnerPassword'])->middleware('throttle:sensitive');
        Route::get('audit-logs', [AdminController::class, 'auditLogs']);
        Route::get('security-events', [AdminController::class, 'securityEvents']);
        Route::get('reference', [AdminController::class, 'referenceLists']);
        Route::put('reference/{kind}', [AdminController::class, 'upsertReference']);
    });
});
