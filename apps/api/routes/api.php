<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\LossController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\StockController;
use App\Models\Market;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'application' => 'marche-connect-api',
        'timestamp' => now()->toISOString(),
    ]);
});

Route::get('/markets', function () {
    return response()->json([
        'data' => Market::query()
            ->where('status', 'published')
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'slug', 'city', 'postal_code', 'address', 'description', 'opening_days']),
    ]);
});

Route::prefix('auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
});

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::prefix('vendor/{vendor}')->group(function (): void {
        Route::get('/dashboard', [DashboardController::class, 'show']);

        Route::get('/products', [ProductController::class, 'index']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::patch('/products/{product}', [ProductController::class, 'update']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);

        Route::get('/stock', [StockController::class, 'index']);
        Route::get('/stock/movements', [StockController::class, 'movements']);
        Route::post('/stock/movements', [StockController::class, 'storeMovement']);

        Route::get('/sales', [SaleController::class, 'index']);
        Route::post('/sales', [SaleController::class, 'store']);

        Route::get('/losses', [LossController::class, 'index']);
        Route::post('/losses', [LossController::class, 'store']);

        Route::get('/expenses', [ExpenseController::class, 'index']);
        Route::post('/expenses', [ExpenseController::class, 'store']);
    });
});