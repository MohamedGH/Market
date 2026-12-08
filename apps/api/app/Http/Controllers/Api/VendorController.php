<?php

namespace App\Http\Controllers\Api;

use App\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

abstract class VendorController extends Controller
{
    protected function authorizeVendor(Request $request, Vendor $vendor): void
    {
        abort_unless((int) $vendor->owner_user_id === (int) $request->user()->id, 404);
    }
}