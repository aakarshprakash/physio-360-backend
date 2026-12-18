<?php

namespace App\Services\Payments;

use App\Exceptions\DomainRuleViolation;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

/**
 * SYSNAC's self-hosted UPI Gateway (github.com/mynkdev-21/upi-gateway): a hosted
 * UPI QR checkout that the gateway verifies itself. INR only. A paid order is
 * confirmed by its signed webhook (`X-Signature: t=<unix>,v1=<hmac>`) or by
 * asking the gateway for the order's status, never by the browser.
 */
class UpiGateway
{
    public const NAME = 'upi';

    public const CURRENCY = 'INR';

    private const WEBHOOK_TOLERANCE_SECONDS = 300;

    public function isConfigured(): bool
    {
        // The API key and secret travel in headers, so anything but https is refused outside local development.
        $url = (string) config('services.upi_gateway.base_url');

        return ($url !== '' && (str_starts_with($url, 'https://') || app()->environment('local', 'testing')))
            && filled(config('services.upi_gateway.api_key'))
            && filled(config('services.upi_gateway.api_secret'));
    }

    /**
     * @param  array{name?: ?string, email?: ?string, mobile?: ?string}  $customer
     * @return array<string, mixed> the gateway's order (order_id, payment_url, ...)
     */
    public function createOrder(int $amountMinor, string $clientOrderId, array $customer, string $note, ?string $redirectUrl): array
    {
        // No retry: a repeated POST after a lost response would be rejected as a duplicate client_order_id.
        $response = $this->http()->post($this->url('orders'), array_filter([
            'amount' => number_format($amountMinor / 100, 2, '.', ''),
            'client_order_id' => $clientOrderId,
            'customer_name' => $this->clip($customer['name'] ?? null, 100),
            'customer_email' => $customer['email'] ?? null,
            'customer_mobile' => $this->clip($customer['mobile'] ?? null, 20),
            'note' => $this->clip($note, 50),
            // The gateway only accepts https URLs on the merchant's allow-list.
            'redirect_url' => $redirectUrl && str_starts_with($redirectUrl, 'https://') ? $redirectUrl : null,
        ], fn ($v) => $v !== null && $v !== ''));

        if ($response->failed() || ! $response->json('data.order_id') || ! $response->json('data.payment_url')) {
            report(new \RuntimeException('UPI gateway order failed: '.$response->status().' '.$response->body()));
            throw new DomainRuleViolation('The payment provider is not responding. Please try again, or pay by bank transfer or UPI.', 'gateway_error');
        }

        return $response->json('data');
    }

    /** @return array<string, mixed>|null the gateway's current view of an order, or null if it cannot be reached */
    public function fetchOrder(string $orderId): ?array
    {
        try {
            $response = $this->http()->retry(2, 500, throw: false)->get($this->url('orders/'.rawurlencode($orderId)));
        } catch (ConnectionException) {
            return null;
        }

        return $response->successful() ? $response->json('data') : null;
    }

    /**
     * Amount received in minor units when the order is paid, otherwise null.
     * Sandbox (test) payments are never real money, so they count only when UPI_GATEWAY_ALLOW_TEST is on;
     * an order that does not say it is live is treated as a test.
     *
     * @param  array<string, mixed>  $order
     */
    public function paidMinor(array $order): ?int
    {
        if (($order['status'] ?? null) !== 'paid' || (($order['test'] ?? true) !== false && ! config('services.upi_gateway.allow_test'))) {
            return null;
        }

        return (int) round(((float) ($order['amount'] ?? 0)) * 100);
    }

    /** Constant-time check of the timestamped HMAC-SHA256 over "{t}.{raw body}", refusing stale timestamps. */
    public function verifySignature(string $payload, ?string $header): bool
    {
        $secret = (string) config('services.upi_gateway.webhook_secret');

        if ($secret === '' || ! $header || ! preg_match('/^t=(\d+),v1=([a-f0-9]{64})$/', trim($header), $m)) {
            return false;
        }
        if (abs(time() - (int) $m[1]) > self::WEBHOOK_TOLERANCE_SECONDS) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $m[1].'.'.$payload, $secret), $m[2]);
    }

    private function http(): PendingRequest
    {
        return Http::withHeaders([
            'X-Api-Key' => (string) config('services.upi_gateway.api_key'),
            'X-Api-Secret' => (string) config('services.upi_gateway.api_secret'),
        ])->acceptJson()->timeout(15);
    }

    private function url(string $path): string
    {
        return rtrim((string) config('services.upi_gateway.base_url'), '/').'/api/v1/'.$path;
    }

    private function clip(?string $value, int $max): ?string
    {
        return $value === null ? null : mb_substr($value, 0, $max);
    }
}
