<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExpenseController;
use App\Http\Controllers\Api\LossController;
use App\Http\Controllers\Api\MarketplaceController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\PurchaseOrderController;
use App\Http\Controllers\Api\SaleController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\StockInventoryController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\StripeConnectController;
use App\Http\Controllers\Api\StripeWebhookController;
use App\Http\Controllers\Api\TerminalPaymentController;
use App\Models\Market;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'application' => 'marche-connect-api',
        'timestamp' => now()->toISOString(),
    ]);
});

Route::get('/marketplace/products', [MarketplaceController::class, 'products']);
Route::post('/marketplace/vendors/{vendor}/checkout', [MarketplaceController::class, 'checkout'])->middleware('throttle:10,1');
Route::get('/marketplace/checkout/{sessionId}', [MarketplaceController::class, 'checkoutStatus'])->where('sessionId', 'cs_[A-Za-z0-9_]+');
Route::get('/marketplace/orders/{reference}/tracking', [MarketplaceController::class, 'customerOrderTracking'])->whereUuid('reference')->middleware('throttle:60,1');

Route::get('/markets', function () {
    return response()->json([
        'data' => Market::query()
            ->where('status', 'published')
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name', 'slug', 'city', 'postal_code', 'address', 'description', 'opening_days']),
    ]);
});

Route::post('/webhooks/stripe', StripeWebhookController::class)->name('webhooks.stripe');

Route::prefix('auth')->group(function (): void {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
});

Route::middleware('auth:sanctum')->group(function (): void {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::prefix('vendor/{vendor}')->group(function (): void {
        Route::get('/online-orders', [MarketplaceController::class, 'vendorOrders']);
        Route::post('/online-orders/{order}/acknowledge', [MarketplaceController::class, 'acknowledgeOrderIssue']);
        Route::patch('/online-orders/{order}/fulfillment', [MarketplaceController::class, 'updateOrderFulfillment']);
        Route::get('/online-order-events', [MarketplaceController::class, 'vendorOrderEvents']);
        Route::post('/online-order-events/{event}/read', [MarketplaceController::class, 'markVendorOrderEventRead']);
        Route::get('/payments/stripe/status', [StripeConnectController::class, 'status']);
        Route::post('/payments/stripe/onboarding', [StripeConnectController::class, 'onboarding']);
        Route::post('/payments/terminal/location', [StripeConnectController::class, 'createLocation']);
        Route::post('/payments/terminal/readers', [StripeConnectController::class, 'registerReader']);
        Route::post('/payments/terminal/sessions', [TerminalPaymentController::class, 'create']);
        Route::get('/payments/terminal/sessions/{session}', [TerminalPaymentController::class, 'show']);
        Route::post('/payments/terminal/sessions/{session}/retry', [TerminalPaymentController::class, 'retry']);

        Route::get('/dashboard', [DashboardController::class, 'show']);

        Route::get('/products', [ProductController::class, 'index']);
        Route::post('/products', [ProductController::class, 'store']);
        Route::patch('/products/{product}', [ProductController::class, 'update']);
        Route::delete('/products/{product}', [ProductController::class, 'destroy']);

        Route::get('/markets', [StockController::class, 'markets']);
        Route::get('/stock', [StockController::class, 'index']);
        Route::get('/stock/alerts', [StockController::class, 'alerts']);
        Route::get('/stock/movements', [StockController::class, 'movements']);
        Route::post('/stock/movements', [StockController::class, 'storeMovement']);
        Route::post('/stock/transfers', [StockController::class, 'transfer']);
        Route::patch('/stock/{product}/threshold', [StockController::class, 'updateThreshold']);
        Route::get('/stock/inventories', [StockInventoryController::class, 'index']);
        Route::post('/stock/inventories', [StockInventoryController::class, 'store']);
        Route::get('/stock/inventories/{inventory}', [StockInventoryController::class, 'show']);
        Route::patch('/stock/inventories/{inventory}/counts', [StockInventoryController::class, 'updateCounts']);
        Route::post('/stock/inventories/{inventory}/finalize', [StockInventoryController::class, 'finalize']);

        Route::get('/suppliers', [SupplierController::class, 'index']);
        Route::get('/suppliers/{supplier}/products', [SupplierController::class, 'productIndex']);
        Route::put('/suppliers/{supplier}/products/{product}', [SupplierController::class, 'upsertProduct']);
        Route::post('/suppliers', [SupplierController::class, 'store']);
        Route::patch('/suppliers/{supplier}', [SupplierController::class, 'update']);
        Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy']);

        Route::get('/purchase-orders/suggestions', [PurchaseOrderController::class, 'suggestions']);
        Route::get('/purchase-orders/price-history', [PurchaseOrderController::class, 'priceHistory']);
        Route::get('/purchase-orders', [PurchaseOrderController::class, 'index']);
        Route::post('/purchase-orders', [PurchaseOrderController::class, 'store']);
        Route::get('/purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show']);
        Route::post('/purchase-orders/{purchaseOrder}/order', [PurchaseOrderController::class, 'markOrdered']);
        Route::post('/purchase-orders/{purchaseOrder}/cancel', [PurchaseOrderController::class, 'cancel']);
        Route::post('/purchase-orders/{purchaseOrder}/receipts', [PurchaseOrderController::class, 'receive']);

        Route::get('/sales', [SaleController::class, 'index']);
        Route::post('/sales', [SaleController::class, 'store']);

        Route::get('/losses', [LossController::class, 'index']);
        Route::post('/losses', [LossController::class, 'store']);

        Route::get('/expenses', [ExpenseController::class, 'index']);
        Route::post('/expenses', [ExpenseController::class, 'store']);
    });
});