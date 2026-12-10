<?php

namespace App\Http\Controllers\Api;

use App\Models\Supplier;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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

    public function destroy(Request $request, Vendor $vendor, Supplier $supplier): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        abort_unless((int) $supplier->vendor_id === (int) $vendor->id, 404);

        // Keep historical receipt references intact; only archive the supplier.
        $supplier->update(['is_active' => false]);

        return response()->json(['message' => 'Fournisseur archivé.']);
    }
}
