<?php

use Illuminate\\Support\\Facades\\Route;

Route::get('/', function () {
    return response()->json([
        'application' => 'Marché Connect API',
        'documentation' => 'Voir docs/technical/API.md dans le dépôt.',
        'health' => url('/api/health'),
    ]);
});
