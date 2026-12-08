<?php

namespace App\Http\Controllers\Api;

use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExpenseController extends VendorController
{
    public function index(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        return response()->json([
            'data' => $vendor->expenses()->latest('spent_on')->limit(100)->get(),
        ]);
    }

    public function store(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        $data = $request->validate([
            'category' => ['required', 'string', 'max:80'],
            'label' => ['required', 'string', 'max:160'],
            'amount' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'spent_on' => ['required', 'date'],
        ]);

        $expense = $vendor->expenses()->create($data);

        return response()->json(['data' => $expense], 201);
    }
}