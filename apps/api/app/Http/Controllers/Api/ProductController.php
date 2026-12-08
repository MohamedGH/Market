<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ProductController extends VendorController
{
    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $products = $vendor->products()
            ->where('is_active', true)
            ->when($request->filled('search'), function ($query) use ($request): void {
                $term = '%'.strtolower($request->string('search')->toString()).'%';
                $query->where(function ($subQuery) use ($term): void {
                    $subQuery->whereRaw('LOWER(name) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(sku) LIKE ?', [$term])
                        ->orWhereRaw('LOWER(category) LIKE ?', [$term]);
                });
            })
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $products->map(fn (Product $product): array => $this->present($product, $vendor))]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'sku' => ['nullable', 'string', 'max:80', Rule::unique('products', 'sku')->where('vendor_id', $vendor->id)],
            'category' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:5000'],
            'price' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'cost_price' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'unit' => ['required', Rule::in(['piece', 'kg', '100g', 'liter', 'lot', 'barquette', 'botte', 'boite', 'pot', 'pack'])],
            'initial_stock' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'alert_threshold' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'is_published' => ['sometimes', 'boolean'],
        ]);

        $product = DB::transaction(function () use ($vendor, $data): Product {
            $product = $vendor->products()->create([
                'name' => $data['name'],
                'sku' => $data['sku'] ?? null,
                'slug' => Str::slug($data['name']).'-'.Str::lower(Str::random(6)),
                'category' => $data['category'] ?? null,
                'description' => $data['description'] ?? null,
                'price' => $data['price'],
                'cost_price' => $data['cost_price'],
                'unit' => $data['unit'],
                'is_published' => $data['is_published'] ?? false,
                'is_active' => true,
            ]);

            $quantity = (float) ($data['initial_stock'] ?? 0);
            StockItem::create([
                'product_id' => $product->id,
                'location_type' => 'vendor',
                'location_id' => $vendor->id,
                'quantity' => $quantity,
                'alert_threshold' => $data['alert_threshold'] ?? 0,
            ]);

            if ($quantity > 0) {
                StockMovement::create([
                    'product_id' => $product->id,
                    'vendor_id' => $vendor->id,
                    'movement_type' => 'receipt',
                    'quantity' => $quantity,
                    'reason' => 'Stock initial',
                    'idempotency_key' => (string) Str::uuid(),
                    'occurred_at' => now(),
                ]);
            }

            return $product;
        });

        return response()->json(['data' => $this->present($product, $vendor)], 201);
    }

    public function update(Request $request, Vendor $vendor, Product $product): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $product->vendor_id === (int) $vendor->id && $product->is_active, 404);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:80', Rule::unique('products', 'sku')->where('vendor_id', $vendor->id)->ignore($product->id)],
            'category' => ['sometimes', 'nullable', 'string', 'max:100'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'price' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:99999999'],
            'cost_price' => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999'],
            'unit' => ['sometimes', 'required', Rule::in(['piece', 'kg', '100g', 'liter', 'lot', 'barquette', 'botte', 'boite', 'pot', 'pack'])],
            'alert_threshold' => ['sometimes', 'numeric', 'min:0', 'max:999999'],
            'is_published' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($product, $vendor, $data): void {
            $product->fill(collect($data)->except('alert_threshold')->all());
            $product->save();

            if (array_key_exists('alert_threshold', $data)) {
                StockItem::query()->updateOrCreate(
                    ['product_id' => $product->id, 'location_type' => 'vendor', 'location_id' => $vendor->id],
                    ['alert_threshold' => $data['alert_threshold']]
                );
            }
        });

        return response()->json(['data' => $this->present($product->fresh(), $vendor)]);
    }

    public function destroy(Request $request, Vendor $vendor, Product $product): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $product->vendor_id === (int) $vendor->id, 404);

        $product->update(['is_active' => false, 'is_published' => false]);

        return response()->json(['message' => 'Produit archivé.']);
    }

    private function present(Product $product, Vendor $vendor): array
    {
        $stock = StockItem::query()
            ->where('product_id', $product->id)
            ->where('location_type', 'vendor')
            ->where('location_id', $vendor->id)
            ->first();

        return [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'category' => $product->category,
            'description' => $product->description,
            'price' => (float) $product->price,
            'cost_price' => (float) $product->cost_price,
            'unit' => $product->unit,
            'is_published' => $product->is_published,
            'is_active' => $product->is_active,
            'stock_quantity' => (float) ($stock?->quantity ?? 0),
            'alert_threshold' => (float) ($stock?->alert_threshold ?? 0),
            'created_at' => $product->created_at,
            'updated_at' => $product->updated_at,
        ];
    }
}