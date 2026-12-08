<?php

use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'application' => 'marche-connect-api',
        'timestamp' => now()->toISOString(),
    ]);
});

Route::get('/markets', function () {
    $markets = DB::table('markets')
        ->where('status', 'published')
        ->orderBy('name')
        ->limit(100)
        ->get(['id', 'name', 'slug', 'city', 'postal_code', 'address', 'description', 'opening_days']);

    return response()->json(['data' => $markets]);
});
