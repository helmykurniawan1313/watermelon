<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\LedgerController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\InstallmentController;
use Illuminate\Support\Facades\Route;

// Public Routes
Route::middleware('throttle:6,1')->group(function () {
    Route::post('/register', [AuthController::class, 'register']);
    Route::post('/login', [AuthController::class, 'login']);
});

// Protected Routes
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', function (Illuminate\Http\Request $request) { return $request->user(); });
    Route::put('/user', [AuthController::class, 'updateProfile']);
    Route::put('/user/password', [AuthController::class, 'updatePassword']);
    Route::apiResource('accounts', App\Http\Controllers\Api\AccountController::class)->only(['update', 'destroy']);
    Route::apiResource('transactions', App\Http\Controllers\Api\TransactionController::class)->only(['update', 'destroy']);
    Route::apiResource('categories', CategoryController::class)->only(['update', 'destroy']);
    Route::put('installments/{id}', [App\Http\Controllers\Api\InstallmentController::class, 'update']);
    Route::delete('installments/{id}', [App\Http\Controllers\Api\InstallmentController::class, 'destroy']);

    // Ledgers & Sharing
    Route::get('/ledgers', [LedgerController::class, 'index']);
    Route::post('/ledgers', [LedgerController::class, 'store']);
    Route::put('/ledgers/{ledger}', [LedgerController::class, 'update']);
    Route::get('/ledgers/{ledger}/activity', [LedgerController::class, 'activity']);
    Route::delete('/ledgers/{ledger}/members/{user}', [LedgerController::class, 'removeMember']);
    // Partner invites (single-use codes shared privately; no consent-free "add by email")
    Route::middleware('throttle:10,1')->group(function () {
        Route::post('/ledgers/{ledger}/invite', [LedgerController::class, 'invite']);
        Route::get('/invites/{code}', [LedgerController::class, 'previewInvite']);
        Route::post('/invites/{code}/accept', [LedgerController::class, 'acceptInvite']);
    });
    Route::get('ledgers/{ledger}/active-months', [\App\Http\Controllers\Api\TransactionController::class, 'activeMonths']);
    Route::get('ledgers/{ledger}/net-worth-trend', [\App\Http\Controllers\Api\TransactionController::class, 'netWorthTrend']);

    // Categories
    Route::get('/ledgers/{ledger}/categories', [CategoryController::class, 'index']);
    Route::post('/ledgers/{ledger}/categories', [CategoryController::class, 'store']);

    // Transactions & Dashboard
    Route::get('/ledgers/{ledger}/transaction-totals', [TransactionController::class, 'totals']);
    Route::get('/ledgers/{ledger}/transactions', [TransactionController::class, 'index']);
    Route::post('/ledgers/{ledger}/transactions', [TransactionController::class, 'store']);
    Route::post('/ledgers/{ledger}/transactions/bulk-delete', [TransactionController::class, 'bulkDestroy']);
    Route::post('/ledgers/{ledger}/transactions/bulk-duplicate', [TransactionController::class, 'bulkDuplicate']);
    Route::get('/ledgers/{ledger}/summary', [ReportController::class, 'summary']);
    Route::get('/ledgers/{ledger}/accounts', [App\Http\Controllers\Api\AccountController::class, 'index']);
Route::post('/ledgers/{ledger}/accounts', [App\Http\Controllers\Api\AccountController::class, 'store']);

   // Installment Routes
    Route::get('ledgers/{ledger}/installments', [App\Http\Controllers\Api\InstallmentController::class, 'index']);
    Route::post('ledgers/{ledger}/installments', [App\Http\Controllers\Api\InstallmentController::class, 'store']);
    Route::post('installments/{installment}/pay', [App\Http\Controllers\Api\InstallmentController::class, 'pay']);

    Route::post('/accounts/reorder', [App\Http\Controllers\Api\AccountController::class, 'reorder']);

    // AI-assisted quick add (parses free text into a draft transaction; never saves directly)
    Route::middleware('throttle:20,1')->post(
        '/ledgers/{ledger}/parse-transaction',
        [App\Http\Controllers\Api\AiParseController::class, 'parseTransaction']
    );

    // User-managed AI API keys (multiple providers, multiple keys, failover order)
    Route::get('/api-keys', [App\Http\Controllers\Api\UserApiKeyController::class, 'index']);
    Route::post('/api-keys', [App\Http\Controllers\Api\UserApiKeyController::class, 'store']);
    Route::put('/api-keys/{apiKey}', [App\Http\Controllers\Api\UserApiKeyController::class, 'update']);
    Route::delete('/api-keys/{apiKey}', [App\Http\Controllers\Api\UserApiKeyController::class, 'destroy']);
});