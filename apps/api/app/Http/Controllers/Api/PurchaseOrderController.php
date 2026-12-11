<?php

namespace App\Http\Controllers\Api;

use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockItem;
use App\Models\StockMovement;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PurchaseOrderController extends VendorController
{
    public function suggestions(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $data = $request->validate(['market_id' => ['nullable', 'integer']]);
        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        $this->assertMarketBelongsToVendor($vendor, $marketId);

        $locationType = $marketId === null ? 'vendor' : 'market';
        $locationId = $marketId ?? $vendor->id;
        $products = $vendor->products()->where('is_active', true)->orderBy('name')->get();
        $productIds = $products->pluck('id');

        $stockRows = StockItem::query()
            ->whereIn('product_id', $productIds)
            ->where('location_type', $locationType)
            ->where('location_id', $locationId)
            ->get()
            ->keyBy('product_id');
        $centralThresholds = $marketId === null
            ? collect()
            : StockItem::query()
                ->whereIn('product_id', $productIds)
                ->where('location_type', 'vendor')
                ->where('location_id', $vendor->id)
                ->pluck('alert_threshold', 'product_id');

        $incomingRows = PurchaseOrderItem::query()
            ->whereHas('purchaseOrder', function ($query) use ($vendor, $marketId): void {
                $query->where('vendor_id', $vendor->id)
                    ->where('market_id', $marketId)
                    ->whereIn('status', ['ordered', 'partially_received']);
            })
            ->get(['product_id', 'ordered_quantity', 'received_quantity'])
            ->groupBy('product_id');

        $offers = DB::table('supplier_products as sp')
            ->join('suppliers as s', 's.id', '=', 'sp.supplier_id')
            ->where('sp.vendor_id', $vendor->id)
            ->whereIn('sp.product_id', $productIds)
            ->where('s.is_active', true)
            ->orderByDesc('sp.is_preferred')
            ->orderBy('sp.unit_price')
            ->get([
                'sp.product_id', 'sp.supplier_id', 's.name as supplier_name',
                'sp.supplier_sku', 'sp.unit_price', 'sp.minimum_order_quantity',
                'sp.lead_time_days', 'sp.is_preferred',
            ])
            ->groupBy('product_id');

        $latestPrices = DB::table('purchase_price_histories as h')
            ->join('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->where('h.vendor_id', $vendor->id)
            ->whereIn('h.product_id', $productIds)
            ->orderByDesc('h.received_at')
            ->orderByDesc('h.id')
            ->get(['h.product_id', 'h.unit_price', 's.name as supplier_name', 'h.received_at'])
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->first());

        $suggestions = $products->map(function (Product $product) use (
            $stockRows, $centralThresholds, $incomingRows, $offers, $latestPrices, $marketId
        ): ?array {
            $stock = $stockRows->get($product->id);
            $quantity = (float) ($stock?->quantity ?? 0);
            $threshold = (float) ($stock?->alert_threshold ?? $centralThresholds->get($product->id, 0));
            if ($quantity > $threshold) {
                return null;
            }

            $incoming = (float) ($incomingRows->get($product->id, collect())
                ->sum(fn (PurchaseOrderItem $item): float => max(0, (float) $item->ordered_quantity - (float) $item->received_quantity)));
            $target = max($threshold * 2, 1);
            $latest = $latestPrices->get($product->id);
            $supplierOptions = ($offers->get($product->id, collect()))->map(fn ($offer): array => [
                'supplier_id' => (int) $offer->supplier_id,
                'supplier_name' => $offer->supplier_name,
                'supplier_sku' => $offer->supplier_sku,
                'unit_price' => $offer->unit_price === null ? null : (float) $offer->unit_price,
                'minimum_order_quantity' => (float) $offer->minimum_order_quantity,
                'lead_time_days' => $offer->lead_time_days === null ? null : (int) $offer->lead_time_days,
                'is_preferred' => (bool) $offer->is_preferred,
            ])->values();

            return [
                'product_id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'unit' => $product->unit,
                'cost_price' => (float) $product->cost_price,
                'market_id' => $marketId,
                'quantity' => $quantity,
                'alert_threshold' => $threshold,
                'incoming_quantity' => round($incoming, 3),
                'target_quantity' => round($target, 3),
                'suggested_order_quantity' => round(max(0, $target - $quantity - $incoming), 3),
                'last_purchase_price' => $latest ? (float) $latest->unit_price : null,
                'last_supplier_name' => $latest?->supplier_name,
                'supplier_options' => $supplierOptions,
            ];
        })->filter()->values();

        return response()->json(['data' => $suggestions]);
    }

    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $data = $request->validate(['market_id' => ['nullable', 'integer']]);
        $marketId = $request->has('market_id') && $data['market_id'] !== null ? (int) $data['market_id'] : null;
        if ($request->has('market_id')) {
            $this->assertMarketBelongsToVendor($vendor, $marketId);
        }

        $orders = $vendor->purchaseOrders()
            ->when($request->has('market_id') && $marketId === null, fn ($query) => $query->whereNull('market_id'))
            ->when($request->has('market_id') && $marketId !== null, fn ($query) => $query->where('market_id', $marketId))
            ->with(['supplier:id,name,email,phone', 'market:id,name', 'items.product:id,name,sku,unit'])
            ->addSelect([
                'receipts_count' => DB::table('purchase_order_receipts')
                    ->selectRaw('count(*)')
                    ->whereColumn('purchase_order_receipts.purchase_order_id', 'purchase_orders.id'),
            ])
            ->latest()
            ->limit(100)
            ->get();

        return response()->json(['data' => $orders]);
    }

    public function show(Request $request, Vendor $vendor, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $purchaseOrder->vendor_id === (int) $vendor->id, 404);

        $receipts = DB::table('purchase_order_receipts as r')
            ->leftJoin('purchase_price_histories as h', 'h.receipt_id', '=', 'r.id')
            ->leftJoin('products as p', 'p.id', '=', 'h.product_id')
            ->where('r.purchase_order_id', $purchaseOrder->id)
            ->orderBy('r.received_at')
            ->get([
                'r.id', 'r.reference', 'r.notes', 'r.received_at',
                'h.product_id', 'p.name as product_name', 'h.quantity', 'h.unit_price',
            ])
            ->groupBy('id')
            ->map(fn ($rows) => [
                'id' => $rows->first()->id,
                'reference' => $rows->first()->reference,
                'notes' => $rows->first()->notes,
                'received_at' => $rows->first()->received_at,
                'items' => $rows->filter(fn ($row) => $row->product_id !== null)->values(),
            ])
            ->values();

        return response()->json([
            'data' => $purchaseOrder->load(['supplier:id,name,email,phone', 'market:id,name', 'items.product:id,name,sku,unit']),
            'receipts' => $receipts,
        ]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $data = $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'market_id' => ['nullable', 'integer'],
            'expected_delivery_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'currency' => ['nullable', 'in:EUR'],
            'idempotency_key' => ['required', 'uuid'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:999999'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0', 'max:999999'],
        ]);

        $supplier = $vendor->suppliers()->whereKey($data['supplier_id'])->where('is_active', true)->firstOrFail();
        $marketId = isset($data['market_id']) ? (int) $data['market_id'] : null;
        $this->assertMarketBelongsToVendor($vendor, $marketId);
        $canonicalItems = collect($data['items'])->map(fn (array $item): array => [
            'product_id' => (int) $item['product_id'],
            'quantity' => round((float) $item['quantity'], 3),
            'unit_price' => round((float) $item['unit_price'], 4),
        ])->sortBy('product_id')->values()->all();
        $payloadHash = hash('sha256', json_encode([
            'supplier_id' => (int) $supplier->id,
            'market_id' => $marketId,
            'expected_delivery_at' => $data['expected_delivery_at'] ?? null,
            'notes' => $data['notes'] ?? null,
            'currency' => $data['currency'] ?? 'EUR',
            'items' => $canonicalItems,
        ], JSON_THROW_ON_ERROR));

        $order = DB::transaction(function () use ($vendor, $supplier, $marketId, $data, $canonicalItems, $payloadHash): PurchaseOrder {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();
            $existing = PurchaseOrder::query()->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                abort_unless((int) $existing->vendor_id === (int) $vendor->id && hash_equals($existing->payload_hash, $payloadHash), 409, 'Cette clé d’idempotence est déjà utilisée pour une autre commande.');
                return $existing->load(['supplier:id,name', 'market:id,name', 'items']);
            }

            $products = $vendor->products()->whereIn('id', collect($canonicalItems)->pluck('product_id'))->where('is_active', true)->get()->keyBy('id');
            abort_unless($products->count() === count($canonicalItems), 404, 'Un produit de la commande est introuvable ou inactif.');

            $subtotal = collect($canonicalItems)->sum(fn (array $item): float => $item['quantity'] * $item['unit_price']);
            $order = $vendor->purchaseOrders()->create([
                'supplier_id' => $supplier->id,
                'market_id' => $marketId,
                'reference' => 'BC-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
                'status' => 'draft',
                'currency' => $data['currency'] ?? 'EUR',
                'subtotal' => round($subtotal, 2),
                'expected_delivery_at' => $data['expected_delivery_at'] ?? null,
                'notes' => $data['notes'] ?? null,
                'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash,
            ]);

            foreach ($canonicalItems as $line) {
                $product = $products->get($line['product_id']);
                $order->items()->create([
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'sku' => $product->sku,
                    'unit' => $product->unit,
                    'ordered_quantity' => $line['quantity'],
                    'received_quantity' => 0,
                    'unit_price' => $line['unit_price'],
                ]);

                $offer = DB::table('supplier_products')
                    ->where('vendor_id', $vendor->id)
                    ->where('supplier_id', $supplier->id)
                    ->where('product_id', $product->id)
                    ->first();
                if ($offer) {
                    DB::table('supplier_products')->where('id', $offer->id)->update([
                        'unit_price' => $line['unit_price'],
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('supplier_products')->insert([
                        'vendor_id' => $vendor->id,
                        'supplier_id' => $supplier->id,
                        'product_id' => $product->id,
                        'unit_price' => $line['unit_price'],
                        'minimum_order_quantity' => 1,
                        'is_preferred' => false,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            return $order->load(['supplier:id,name', 'market:id,name', 'items']);
        });

        return response()->json(['data' => $order], $order->wasRecentlyCreated ? 201 : 200);
    }

    public function markOrdered(Request $request, Vendor $vendor, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $purchaseOrder->vendor_id === (int) $vendor->id, 404);

        $order = DB::transaction(function () use ($vendor, $purchaseOrder): PurchaseOrder {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();
            $order = PurchaseOrder::query()->whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();
            abort_unless($order->status === 'draft', 409, 'Seul un bon de commande brouillon peut être confirmé.');
            $order->update(['status' => 'ordered', 'ordered_at' => now()->toDateString()]);

            return $order->load(['supplier:id,name', 'market:id,name', 'items']);
        });

        return response()->json(['data' => $order]);
    }

    public function cancel(Request $request, Vendor $vendor, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $purchaseOrder->vendor_id === (int) $vendor->id, 404);

        $order = DB::transaction(function () use ($vendor, $purchaseOrder): PurchaseOrder {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();
            $order = PurchaseOrder::query()->whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($order->status, ['draft', 'ordered'], true), 409, 'Une commande déjà réceptionnée ou partiellement réceptionnée ne peut pas être annulée ici.');
            abort_unless(! DB::table('purchase_order_receipts')->where('purchase_order_id', $order->id)->exists(), 409, 'Une commande ayant une réception ne peut pas être annulée.');
            $order->update(['status' => 'cancelled']);

            return $order->load(['supplier:id,name', 'market:id,name', 'items']);
        });

        return response()->json(['data' => $order]);
    }

    public function receive(Request $request, Vendor $vendor, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $purchaseOrder->vendor_id === (int) $vendor->id, 404);
        $data = $request->validate([
            'idempotency_key' => ['required', 'uuid'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.purchase_order_item_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001', 'max:999999'],
            'items.*.unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999'],
        ]);

        $canonicalItems = collect($data['items'])->map(fn (array $item): array => [
            'purchase_order_item_id' => (int) $item['purchase_order_item_id'],
            'quantity' => round((float) $item['quantity'], 3),
            'unit_price' => array_key_exists('unit_price', $item) && $item['unit_price'] !== null ? round((float) $item['unit_price'], 4) : null,
        ])->sortBy('purchase_order_item_id')->values()->all();
        $payloadHash = hash('sha256', json_encode([
            'items' => $canonicalItems,
            'notes' => $data['notes'] ?? null,
        ], JSON_THROW_ON_ERROR));

        [$receipt, $order, $duplicate] = DB::transaction(function () use (
            $request, $vendor, $purchaseOrder, $data, $canonicalItems, $payloadHash
        ): array {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();
            $order = PurchaseOrder::query()->whereKey($purchaseOrder->id)->lockForUpdate()->firstOrFail();

            $existing = DB::table('purchase_order_receipts')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                abort_unless((int) $existing->purchase_order_id === (int) $order->id && hash_equals($existing->payload_hash, $payloadHash), 409, 'Cette clé d’idempotence est déjà utilisée pour une autre réception.');
                $history = DB::table('purchase_price_histories')->where('receipt_id', $existing->id)->get();
                return [
                    ['id' => $existing->id, 'reference' => $existing->reference, 'received_at' => $existing->received_at, 'items' => $history],
                    $order->load(['supplier:id,name', 'market:id,name', 'items']),
                    true,
                ];
            }

            abort_unless(in_array($order->status, ['ordered', 'partially_received'], true), 409, 'Cette commande ne peut pas recevoir de livraison dans son état actuel.');
            $order->load('items');
            $itemIds = $order->items->pluck('product_id')->filter();
            $centralThresholds = $order->market_id === null
                ? collect()
                : StockItem::query()->whereIn('product_id', $itemIds)
                    ->where('location_type', 'vendor')
                    ->where('location_id', $vendor->id)
                    ->pluck('alert_threshold', 'product_id');

            $now = now();
            $receiptId = DB::table('purchase_order_receipts')->insertGetId([
                'purchase_order_id' => $order->id,
                'reference' => 'BR-'.now()->format('Ymd').'-'.Str::upper(Str::random(6)),
                'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash,
                'notes' => $data['notes'] ?? null,
                'received_at' => $now,
                'created_by' => $request->user()->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $locationType = $order->market_id === null ? 'vendor' : 'market';
            $locationId = $order->market_id ?? $vendor->id;

            foreach ($canonicalItems as $line) {
                $orderItem = $order->items->firstWhere('id', $line['purchase_order_item_id']);
                abort_unless($orderItem, 404, 'Ligne de commande introuvable.');
                $quantity = round((float) $line['quantity'], 3);
                if ($quantity <= 0) {
                    throw ValidationException::withMessages(['items' => ['Chaque quantité reçue doit être d’au moins 0,001 unité.']]);
                }

                $remaining = round((float) $orderItem->ordered_quantity - (float) $orderItem->received_quantity, 3);
                if ($quantity > $remaining + 0.0001) {
                    throw ValidationException::withMessages(['items' => ['La quantité reçue dépasse le reliquat de '.$orderItem->product_name.'.']]);
                }

                $product = $vendor->products()->whereKey($orderItem->product_id)->first();
                if (! $product) {
                    throw ValidationException::withMessages(['items' => ['Le produit '.$orderItem->product_name.' n’existe plus dans le catalogue.']]);
                }

                $unitPrice = $line['unit_price'] ?? (float) $orderItem->unit_price;
                $stock = StockItem::query()->firstOrCreate(
                    ['product_id' => $product->id, 'location_type' => $locationType, 'location_id' => $locationId],
                    ['quantity' => 0, 'alert_threshold' => (float) $centralThresholds->get($product->id, 0)]
                );
                $stock = StockItem::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
                $stock->update(['quantity' => round((float) $stock->quantity + $quantity, 3)]);

                DB::table('purchase_price_histories')->insert([
                    'vendor_id' => $vendor->id,
                    'supplier_id' => $order->supplier_id,
                    'product_id' => $product->id,
                    'purchase_order_id' => $order->id,
                    'receipt_id' => $receiptId,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'received_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                StockMovement::create([
                    'product_id' => $product->id,
                    'vendor_id' => $vendor->id,
                    'market_id' => $order->market_id,
                    'supplier_id' => $order->supplier_id,
                    'purchase_order_id' => $order->id,
                    'purchase_order_receipt_id' => $receiptId,
                    'movement_type' => 'receipt',
                    'location_type' => $locationType,
                    'location_id' => $locationId,
                    'quantity' => $quantity,
                    'reason' => 'Réception '.$order->reference,
                    'idempotency_key' => (string) Str::uuid(),
                    'occurred_at' => $now,
                ]);

                $orderItem->update(['received_quantity' => round((float) $orderItem->received_quantity + $quantity, 3)]);
                $product->update(['cost_price' => round($unitPrice, 2)]);

                DB::table('supplier_products')
                    ->where('vendor_id', $vendor->id)
                    ->where('supplier_id', $order->supplier_id)
                    ->where('product_id', $product->id)
                    ->update(['unit_price' => $unitPrice, 'updated_at' => $now]);
            }

            $order->load('items');
            $fullyReceived = $order->items->every(
                fn (PurchaseOrderItem $item): bool => (float) $item->received_quantity + 0.0001 >= (float) $item->ordered_quantity
            );
            $order->update([
                'status' => $fullyReceived ? 'received' : 'partially_received',
                'received_at' => $fullyReceived ? $now : null,
            ]);

            $receipt = DB::table('purchase_order_receipts')->where('id', $receiptId)->first();
            $history = DB::table('purchase_price_histories as h')
                ->join('products as p', 'p.id', '=', 'h.product_id')
                ->where('h.receipt_id', $receiptId)
                ->get(['h.id', 'h.product_id', 'p.name as product_name', 'h.quantity', 'h.unit_price']);

            return [
                ['id' => $receipt->id, 'reference' => $receipt->reference, 'received_at' => $receipt->received_at, 'items' => $history],
                $order->fresh()->load(['supplier:id,name', 'market:id,name', 'items']),
                false,
            ];
        });

        return response()->json([
            'data' => $receipt,
            'purchase_order' => $order,
            'duplicate' => $duplicate,
        ], $duplicate ? 200 : 201);
    }

    public function priceHistory(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $data = $request->validate([
            'product_id' => ['nullable', 'integer'],
            'supplier_id' => ['nullable', 'integer'],
        ]);
        if (isset($data['product_id'])) {
            abort_unless($vendor->products()->whereKey($data['product_id'])->exists(), 404);
        }
        if (isset($data['supplier_id'])) {
            abort_unless($vendor->suppliers()->whereKey($data['supplier_id'])->exists(), 404);
        }

        $history = DB::table('purchase_price_histories as h')
            ->join('products as p', 'p.id', '=', 'h.product_id')
            ->join('suppliers as s', 's.id', '=', 'h.supplier_id')
            ->join('purchase_orders as po', 'po.id', '=', 'h.purchase_order_id')
            ->where('h.vendor_id', $vendor->id)
            ->when(isset($data['product_id']), fn ($query) => $query->where('h.product_id', $data['product_id']))
            ->when(isset($data['supplier_id']), fn ($query) => $query->where('h.supplier_id', $data['supplier_id']))
            ->latest('h.received_at')
            ->limit(250)
            ->get([
                'h.id', 'h.product_id', 'p.name as product_name', 'p.unit',
                'h.supplier_id', 's.name as supplier_name', 'h.purchase_order_id',
                'po.reference as purchase_order_reference', 'h.quantity', 'h.unit_price', 'h.received_at',
            ]);

        return response()->json(['data' => $history]);
    }

    private function assertMarketBelongsToVendor(Vendor $vendor, ?int $marketId): void
    {
        if ($marketId !== null && ! $vendor->markets()->whereKey($marketId)->exists()) {
            abort(404);
        }
    }
}
