<?php

namespace App\Http\Controllers\Api;

use App\Models\Vendor;
use App\Services\StripeApiException;
use App\Services\StripeApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class StripeConnectController extends VendorController
{
    public function __construct(private readonly StripeApiService $stripe)
    {
    }

    public function status(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        if (! $this->stripe->isConfigured()) {
            return response()->json([
                'configured' => false,
                'account' => null,
                'terminal' => null,
            ]);
        }

        $account = null;
        if ($vendor->stripe_account_id) {
            try {
                $account = $this->stripe->request('GET', '/v1/accounts/'.$vendor->stripe_account_id);
                $this->persistAccountStatus($vendor, $account);
            } catch (StripeApiException $exception) {
                Log::warning('Stripe account status could not be refreshed.', [
                    'vendor_id' => $vendor->id,
                    'stripe_status' => $exception->httpStatus,
                ]);
                throw $exception;
            }
        }

        $reader = null;
        if ($vendor->stripe_account_id && $vendor->stripe_terminal_reader_id) {
            try {
                $reader = $this->stripe->request(
                    'GET',
                    '/v1/terminal/readers/'.$vendor->stripe_terminal_reader_id,
                    [],
                    $vendor->stripe_account_id,
                );
            } catch (StripeApiException $exception) {
                Log::warning('Stripe Terminal reader status could not be refreshed.', [
                    'vendor_id' => $vendor->id,
                    'stripe_status' => $exception->httpStatus,
                ]);
            }
        }

        return response()->json([
            'configured' => true,
            'account' => $account ? [
                'id' => $account['id'] ?? $vendor->stripe_account_id,
                'charges_enabled' => (bool) ($account['charges_enabled'] ?? false),
                'payouts_enabled' => (bool) ($account['payouts_enabled'] ?? false),
                'details_submitted' => (bool) ($account['details_submitted'] ?? false),
                'requirements_due' => data_get($account, 'requirements.currently_due', []),
            ] : null,
            'terminal' => [
                'location_id' => $vendor->stripe_terminal_location_id,
                'reader' => $reader ? [
                    'id' => $reader['id'] ?? $vendor->stripe_terminal_reader_id,
                    'label' => $reader['label'] ?? $vendor->stripe_terminal_reader_label,
                    'status' => $reader['status'] ?? 'unknown',
                    'action_status' => data_get($reader, 'action.status'),
                ] : null,
            ],
        ]);
    }

    public function onboarding(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);

        if (! $this->stripe->isConfigured()) {
            return response()->json(['message' => 'Stripe n’est pas configuré sur le serveur.'], 503);
        }

        if (! $vendor->stripe_account_id) {
            $account = $this->stripe->request('POST', '/v1/accounts', [
                'type' => 'express',
                'country' => 'FR',
                'email' => $request->user()->email,
                'business_profile[name]' => $vendor->business_name,
                'capabilities[card_payments][requested]' => 'true',
                'capabilities[transfers][requested]' => 'true',
            ], null, 'market-connect-account-'.$vendor->id);

            $vendor = $this->persistVendorFields($vendor, ['stripe_account_id' => $account['id']]);
        }

        $frontendUrl = rtrim((string) config('services.stripe.frontend_url'), '/');
        if ($frontendUrl === '') {
            throw new RuntimeException('STRIPE_FRONTEND_URL doit être configuré.');
        }

        $link = $this->stripe->request('POST', '/v1/account_links', [
            'account' => $vendor->stripe_account_id,
            'type' => 'account_onboarding',
            'return_url' => $frontendUrl.'/?stripe_connect=returned',
            'refresh_url' => $frontendUrl.'/?stripe_connect=refresh',
        ]);

        return response()->json(['url' => $link['url']]);
    }

    public function createLocation(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $this->assertChargesEnabled($vendor);

        $data = $request->validate([
            'line1' => ['required', 'string', 'max:180'],
            'city' => ['required', 'string', 'max:120'],
            'postal_code' => ['required', 'string', 'max:12'],
        ]);

        if ($vendor->stripe_terminal_location_id) {
            return response()->json([
                'location_id' => $vendor->stripe_terminal_location_id,
                'message' => 'Un emplacement Stripe Terminal est déjà configuré.',
            ]);
        }

        $location = $this->stripe->request('POST', '/v1/terminal/locations', [
            'display_name' => mb_substr($vendor->business_name.' — Marché Connect', 0, 100),
            'address[line1]' => $data['line1'],
            'address[city]' => $data['city'],
            'address[postal_code]' => $data['postal_code'],
            'address[country]' => 'FR',
        ], $vendor->stripe_account_id, 'market-terminal-location-'.$vendor->id);

        $vendor = $this->persistVendorFields($vendor, ['stripe_terminal_location_id' => $location['id']]);

        return response()->json(['location_id' => $location['id']], 201);
    }

    public function registerReader(Request $request, Vendor $vendor): JsonResponse
    {
        $this->authorizeVendor($request, $vendor);
        $this->assertChargesEnabled($vendor);

        if (! $vendor->stripe_terminal_location_id) {
            throw ValidationException::withMessages([
                'location' => ['Créez d’abord l’emplacement du terminal.'],
            ]);
        }

        if ($vendor->stripe_terminal_reader_id) {
            throw ValidationException::withMessages([
                'reader' => ['Un lecteur est déjà associé à ce vendeur.'],
            ]);
        }

        $data = $request->validate([
            'registration_code' => ['required', 'string', 'max:100'],
            'label' => ['required', 'string', 'max:100'],
        ]);

        $reader = $this->stripe->request('POST', '/v1/terminal/readers', [
            'registration_code' => $data['registration_code'],
            'label' => $data['label'],
            'location' => $vendor->stripe_terminal_location_id,
        ], $vendor->stripe_account_id, 'market-terminal-reader-'.$vendor->id);

        $vendor = $this->persistVendorFields($vendor, [
            'stripe_terminal_reader_id' => $reader['id'],
            'stripe_terminal_reader_label' => $reader['label'] ?? $data['label'],
        ]);

        return response()->json([
            'reader' => [
                'id' => $reader['id'],
                'label' => $reader['label'] ?? $data['label'],
                'status' => $reader['status'] ?? 'unknown',
            ],
        ], 201);
    }


    /**
     * Persist a Stripe snapshot while serializing concurrent updates to the vendor.
     *
     * @param array<string, mixed> $attributes
     */
    private function persistVendorFields(Vendor $vendor, array $attributes): Vendor
    {
        return DB::transaction(function () use ($vendor, $attributes): Vendor {
            $locked = Vendor::query()
                ->whereKey($vendor->id)
                ->lockForUpdate()
                ->firstOrFail();

            $locked->update($attributes);

            return $locked;
        }, 3);
    }

    private function assertChargesEnabled(Vendor $vendor): void
    {
        if (! $this->stripe->isConfigured()) {
            abort(503, 'Stripe n’est pas configuré sur le serveur.');
        }

        if (! $vendor->stripe_account_id) {
            throw ValidationException::withMessages([
                'stripe' => ['Connectez d’abord votre compte Stripe.'],
            ]);
        }

        $account = $this->stripe->request('GET', '/v1/accounts/'.$vendor->stripe_account_id);
        $this->persistAccountStatus($vendor, $account);

        if (! ($account['charges_enabled'] ?? false)) {
            throw ValidationException::withMessages([
                'stripe' => ['Terminez la vérification de votre compte Stripe avant de configurer le terminal.'],
            ]);
        }
    }

    /**
     * @param array<string, mixed> $account
     */
    private function persistAccountStatus(Vendor $vendor, array $account): void
    {
        $this->persistVendorFields($vendor, [
            'stripe_charges_enabled' => (bool) ($account['charges_enabled'] ?? false),
            'stripe_payouts_enabled' => (bool) ($account['payouts_enabled'] ?? false),
            'stripe_details_submitted' => (bool) ($account['details_submitted'] ?? false),
        ]);
    }
}
