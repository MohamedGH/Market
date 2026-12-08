<?php

namespace App\Http\Controllers\Api;

use App\Models\StockItem;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends VendorController
{
    public function show(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $today = now()->toDateString();
        $salesQuery = $vendor->sales()->whereDate('sold_at', $today);
        $revenue = (float) (clone $salesQuery)->sum('total');
        $salesCount = (int) (clone $salesQuery)->count();

        $costOfGoods = (float) DB::table('sale_items')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('products', 'products.id', '=', 'sale_items.product_id')
            ->where('sales.vendor_id', $vendor->id)
            ->whereDate('sales.sold_at', $today)
            ->sum(DB::raw('sale_items.quantity * products.cost_price'));

        $lossesCost = (float) $vendor->losses()
            ->whereDate('occurred_at', $today)
            ->sum(DB::raw('quantity * unit_cost'));

        $expenses = (float) $vendor->expenses()->whereDate('spent_on', $today)->sum('amount');
        $lowStockCount = StockItem::query()
            ->join('products', 'products.id', '=', 'stock_items.product_id')
            ->where('products.vendor_id', $vendor->id)
            ->where('products.is_active', true)
            ->where('stock_items.location_type', 'vendor')
            ->where('stock_items.location_id', $vendor->id)
            ->whereRaw('stock_items.quantity <= stock_items.alert_threshold')
            ->count();

        return response()->json([
            'date' => $today,
            'currency' => 'EUR',
            'revenue' => round($revenue, 2),
            'sales_count' => $salesCount,
            'average_basket' => $salesCount > 0 ? round($revenue / $salesCount, 2) : 0,
            'cost_of_goods' => round($costOfGoods, 2),
            'losses_cost' => round($lossesCost, 2),
            'expenses' => round($expenses, 2),
            'estimated_result' => round($revenue - $costOfGoods - $lossesCost - $expenses, 2),
            'low_stock_count' => $lowStockCount,
            'active_products_count' => $vendor->products()->where('is_active', true)->count(),
        ]);
    }
}