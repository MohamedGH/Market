<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class StripeApiService
{
    private const API_BASE = 'https://api.stripe.com';

    public function isConfigured(): bool
    {
        return filled(config('services.stripe.secret'));
    }

    /**
     * Make a form-encoded request to Stripe. Connected-account requests use
     * Stripe-Account so the charge, reader and payout belong to the seller.
     *
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>
     */
    public function request(
        string $method,
        string $path,
        array $parameters = [],
        ?string $connectedAccountId = null,
        ?string $idempotencyKey = null,
    ): array {
        $secret = (string) config('services.stripe.secret');
        if ($secret === '') {
            throw new RuntimeException('Stripe n’est pas configuré. Ajoutez STRIPE_SECRET_KEY dans apps/api/.env.');
        }

        $headers = ['Accept' => 'application/json'];
        if ($connectedAccountId !== null) {
            $headers['Stripe-Account'] = $connectedAccountId;
        }
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        $request = Http::withToken($secret)
            ->withHeaders($headers)
            ->acceptJson()
            ->timeout(25);

        $url = self::API_BASE.$path;
        $method = strtoupper($method);

        $response = $method === 'GET'
            ? $request->get($url, $parameters)
            : $request
                ->withBody(http_build_query($parameters, '', '&', PHP_QUERY_RFC3986), 'application/x-www-form-urlencoded')
                ->send($method, $url);

        $body = $response->json();
        if (! $response->successful()) {
            $message = data_get($body, 'error.message', 'Stripe a refusé la requête.');
            $code = data_get($body, 'error.code');

            throw new StripeApiException(
                is_string($message) ? $message : 'Erreur Stripe.',
                $response->status(),
                is_string($code) ? $code : null,
            );
        }

        return is_array($body) ? $body : [];
    }

    /**
     * Validate the signature of a Stripe webhook using the raw request body.
     *
     * @return array<string, mixed>
     */
    public function verifyWebhook(string $payload, string $signatureHeader): array
    {
        $secret = (string) config('services.stripe.webhook_secret');
        if ($secret === '') {
            throw new RuntimeException('STRIPE_WEBHOOK_SECRET n’est pas configuré.');
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $signatureHeader) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, null);
            if ($key === 't' && $value !== null) {
                $timestamp = $value;
            } elseif ($key === 'v1' && $value !== null) {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || ! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > 300) {
            throw new RuntimeException('Signature Stripe absente ou expirée.');
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);
        $valid = false;
        foreach ($signatures as $signature) {
            $valid = $valid || hash_equals($expected, $signature);
        }
        if (! $valid) {
            throw new RuntimeException('Signature Stripe invalide.');
        }

        $event = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($event)) {
            throw new RuntimeException('Événement Stripe invalide.');
        }

        return $event;
    }
}
