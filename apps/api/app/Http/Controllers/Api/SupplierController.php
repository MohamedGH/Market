<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\Supplier;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SupplierController extends VendorController
{
    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        return response()->json([
            'data' => $vendor->suppliers()
                ->withCount('stockMovements')
                ->when(! $request->boolean('include_inactive'), fn ($query) => $query->where('is_active', true))
                ->orderBy('name')
                ->get(),
        ]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $supplier = $vendor->suppliers()->create($data);

        return response()->json(['data' => $supplier], 201);
    }

    public function update(Request $request, Vendor $vendor, Supplier $supplier): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $supplier->vendor_id === (int) $vendor->id, 404);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'email' => ['sometimes', 'nullable', 'email', 'max:190'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $supplier->update($data);

        return response()->json(['data' => $supplier->fresh()]);
    }

    public function productIndex(Request $request, Vendor $vendor, Supplier $supplier): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $supplier->vendor_id === (int) $vendor->id, 404);

        $offers = DB::table('supplier_products as sp')
            ->join('products as p', 'p.id', '=', 'sp.product_id')
            ->where('sp.vendor_id', $vendor->id)
            ->where('sp.supplier_id', $supplier->id)
            ->orderBy('p.name')
            ->get([
                'sp.id', 'sp.product_id', 'sp.supplier_sku', 'sp.unit_price',
                'sp.minimum_order_quantity', 'sp.lead_time_days', 'sp.is_preferred',
                'p.name as product_name', 'p.sku', 'p.unit',
            ]);

        return response()->json(['data' => $offers]);
    }

    public function upsertProduct(Request $request, Vendor $vendor, Supplier $supplier, Product $product): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $supplier->vendor_id === (int) $vendor->id, 404);
        abort_unless((int) $product->vendor_id === (int) $vendor->id && $product->is_active, 404);

        $data = $request->validate([
            'supplier_sku' => ['nullable', 'string', 'max:100'],
            'unit_price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'minimum_order_quantity' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'lead_time_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'is_preferred' => ['sometimes', 'boolean'],
        ]);

        $offer = DB::transaction(function () use ($vendor, $supplier, $product, $data): object {
            if (($data['is_preferred'] ?? false) === true) {
                DB::table('supplier_products')
                    ->where('vendor_id', $vendor->id)
                    ->where('product_id', $product->id)
                    ->update(['is_preferred' => false, 'updated_at' => now()]);
            }

            $key = [
                'vendor_id' => $vendor->id,
                'supplier_id' => $supplier->id,
                'product_id' => $product->id,
            ];
            $values = [
                'supplier_sku' => $data['supplier_sku'] ?? null,
                'unit_price' => isset($data['unit_price']) ? round((float) $data['unit_price'], 4) : null,
                'minimum_order_quantity' => round((float) $data['minimum_order_quantity'], 3),
                'lead_time_days' => $data['lead_time_days'] ?? null,
                'is_preferred' => $data['is_preferred'] ?? false,
                'updated_at' => now(),
            ];
            $existing = DB::table('supplier_products')->where($key)->first();
            if ($existing) {
                DB::table('supplier_products')->where('id', $existing->id)->update($values);
            } else {
                DB::table('supplier_products')->insert($key + $values + ['created_at' => now()]);
            }

            return DB::table('supplier_products')->where($key)->first();
        });

        return response()->json(['data' => array_merge((array) $offer, ['is_preferred' => (bool) $offer->is_preferred])]);
    }

    public function destroy(Request $request, Vendor $vendor, Supplier $supplier): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $supplier->vendor_id === (int) $vendor->id, 404);

        // Keep historical receipt references intact; only archive the supplier.
        $supplier->update(['is_active' => false]);

        return response()->json(['message' => 'Fournisseur archivé.']);
    }
}
