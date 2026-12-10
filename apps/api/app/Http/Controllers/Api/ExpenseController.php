<?php

namespace App\Http\Controllers\Api;

use App\Models\Expense;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Str;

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
            'idempotency_key' => ['nullable', 'uuid'],
        ]);

        $idempotencyKey = $data['idempotency_key'] ?? (string) Str::uuid();
        $payloadHash = hash('sha256', json_encode([
            'category' => $data['category'],
            'label' => $data['label'],
            'amount' => number_format(round((float) $data['amount'], 2), 2, '.', ''),
            'spent_on' => $data['spent_on'],
        ], JSON_THROW_ON_ERROR));

        [$expense, $duplicate] = DB::transaction(function () use ($vendor, $data, $idempotencyKey, $payloadHash): array {
            Vendor::query()->whereKey($vendor->id)->lockForUpdate()->firstOrFail();

            $existing = Expense::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                abort_unless((int) $existing->vendor_id === (int) $vendor->id, 409, 'Cette clé d’idempotence appartient à une autre dépense.');
                if (is_string($existing->payload_hash)) {
                    abort_unless(
                        hash_equals($existing->payload_hash, $payloadHash),
                        409,
                        'Cette clé d’idempotence a déjà été utilisée pour une dépense différente.',
                    );
                } else {
                    $legacyMatches = $existing->category === $data['category']
                        && $existing->label === $data['label']
                        && round((float) $existing->amount, 2) === round((float) $data['amount'], 2)
                        && (string) $existing->spent_on->toDateString() === (string) $data['spent_on'];

                    abort_unless($legacyMatches, 409, 'Cette ancienne clé de dépense correspond à un contenu différent.');
                    $existing->update(['payload_hash' => $payloadHash]);
                }

                return [$existing, true];
            }

            $expense = $vendor->expenses()->create([
                'category' => $data['category'],
                'label' => $data['label'],
                'amount' => round((float) $data['amount'], 2),
                'spent_on' => $data['spent_on'],
                'idempotency_key' => $idempotencyKey,
                'payload_hash' => $payloadHash,
            ]);

            return [$expense, false];
        }, 3);

        return response()->json(['data' => $expense, 'duplicate' => $duplicate], $duplicate ? 200 : 201);
    }
}
