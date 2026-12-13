<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use RuntimeException;

// Calls to the Stripe API with cURL, without libraries (RF21, RF22). The card data is only
// typed in the Stripe page, so the shop never receives it (RS13)
class StripeService
{
    private const API_URL = 'https://api.stripe.com/v1';

    // Time to pay. Stripe asks for at least 30 minutes; after that the payment page expires
    public const CHECKOUT_MINUTES = 31;

    private string $secretKey;
    private string $appUrl;

    public function __construct()
    {
        $config = require __DIR__ . '/../config/config.php';
        $this->secretKey = $config['stripe']['secretKey'];
        $this->appUrl = $config['stripe']['appUrl'];
    }

    /**
     * Creates the Stripe payment page of an order: one line per product and one for the shipping,
     * in euros and cents. Stripe sends the customer back to the confirmation page after paying,
     * or to the cart if they cancel. Returns the session, with its id and its url.
     */
    public function createCheckoutSession(Order $order, string $email): array
    {
        $lines = [];
        foreach ($order->items as $item) {
            $lines[] = $this->line($item->productName, $item->unitPrice, $item->quantity);
        }
        if ($order->shippingCost > 0) {
            $lines[] = $this->line('Gastos de envío', $order->shippingCost, 1);
        }

        return $this->request('POST', '/checkout/sessions', [
            'mode' => 'payment',
            // Only card (RF21). The other payment methods of the Stripe account are not offered
            'allowed_payment_method_types' => ['card'],
            'line_items' => $lines,
            'customer_email' => $email,
            'client_reference_id' => $order->orderNumber,
            'metadata' => ['order_number' => $order->orderNumber],
            'locale' => 'es',
            'expires_at' => time() + self::CHECKOUT_MINUTES * 60,
            // Stripe replaces {CHECKOUT_SESSION_ID} with the id of the session
            'success_url' => $this->appUrl . '/pedido-confirmado/' . $order->orderNumber . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => $this->appUrl . '/carrito?pago=cancelado&pedido=' . $order->orderNumber,
        ]);
    }

    public function getSession(string $sessionId): array
    {
        return $this->request('GET', '/checkout/sessions/' . rawurlencode($sessionId));
    }

    // Closes a payment page that is still open, so it can no longer be paid
    public function expireSession(string $sessionId): array
    {
        return $this->request('POST', '/checkout/sessions/' . rawurlencode($sessionId) . '/expire');
    }

    /**
     * Ends a pending order with what Stripe says (RF22, RF23, RS14): if it was paid, it becomes
     * «Pagado»; if not, its payment page is closed in Stripe and the order is cancelled, which
     * returns the stock once. Closing the page first means that a cancelled order cannot be
     * paid later. Throws RuntimeException if Stripe does not answer: then the order stays pending.
     */
    public function settleOrder(Order $order): void
    {
        if ($order->status !== 'pending_payment') {
            return;
        }

        if ($order->stripeSessionId !== null) {
            $session = $this->getSession($order->stripeSessionId);
            if ($session['status'] === 'open') {
                try {
                    $session = $this->expireSession($order->stripeSessionId);
                } catch (RuntimeException) {
                    // It was paid just now: read it again
                    $session = $this->getSession($order->stripeSessionId);
                }
            }
            if (($session['payment_status'] ?? '') === 'paid') {
                $order->markPaid();
                return;
            }
        }

        $order->cancel();
    }

    private function line(string $name, float $price, int $quantity): array
    {
        return [
            'price_data' => [
                'currency' => 'eur',
                'product_data' => ['name' => $name],
                'unit_amount' => (int) round($price * 100),
            ],
            'quantity' => $quantity,
        ];
    }

    // Sends a request to Stripe and returns its JSON answer. Errors are logged with the Stripe
    // message, and the exception only has a general message for the customer (RS18)
    private function request(string $method, string $path, array $data = []): array
    {
        if ($this->secretKey === '') {
            throw new RuntimeException('Falta la clave de Stripe (STRIPE_SECRET_KEY) en el archivo .env.');
        }

        $curl = curl_init(self::API_URL . $path);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->secretKey],
        ]);
        if ($method === 'POST') {
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($data));
        }

        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        $answer = is_string($body) ? json_decode($body, true) : null;
        if (!is_array($answer) || $status < 200 || $status >= 300) {
            error_log('Stripe ' . $method . ' ' . $path . ': ' . ($answer['error']['message'] ?? $curlError ?: 'HTTP ' . $status));
            throw new RuntimeException('No se ha podido conectar con el sistema de pago.');
        }

        return $answer;
    }
}
