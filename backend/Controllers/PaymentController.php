<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Controller;
use App\Core\Response;
use App\Models\Order;
use App\Services\StripeService;
use RuntimeException;

// Card payment with Stripe Checkout (RF21–RF23). The customer always comes from the session,
// so nobody can pay, confirm or cancel an order of another user (RS7)
class PaymentController extends Controller
{
    private StripeService $stripe;

    public function __construct()
    {
        parent::__construct();
        $this->stripe = new StripeService();
    }

    // Creates the Stripe payment page of a pending order and returns its address (RF22).
    // Body: {"orderNumber": "MK-2026-7F3K9Q"}. If Stripe does not answer, the order is cancelled,
    // which returns the stock, and the products are still in the cart to try again
    public function createSession(): void
    {
        $user = $this->auth->requireLogin();

        $order = $this->ownOrder($user->id, $this->readJson()['orderNumber'] ?? null);
        if ($order === null) {
            Response::error('Pedido no encontrado', 404);
            return;
        }
        if ($order->status !== 'pending_payment' || $order->stripeSessionId !== null) {
            Response::error('Este pedido ya no se puede pagar.', 409);
            return;
        }

        try {
            $session = $this->stripe->createCheckoutSession($order, $user->email);
        } catch (RuntimeException) {
            $order->cancel();
            Response::error('No se ha podido conectar con el sistema de pago. Tus productos siguen en el carrito: inténtalo de nuevo en unos minutos.', 502);
            return;
        }

        // If another request saved a payment page for this order at the same time, or the order was
        // cancelled meanwhile, this page is closed in Stripe and its address is not sent, so the order
        // never has two payment pages that can be paid
        if (!$order->saveStripeSession($session['id'])) {
            try {
                $this->stripe->expireSession($session['id']);
            } catch (RuntimeException) {
                error_log('Stripe: the repeated payment page ' . $session['id'] . ' of the order ' . $order->orderNumber . ' could not be closed');
            }
            Response::error('Este pedido ya no se puede pagar.', 409);
            return;
        }

        Response::json(['url' => $session['url']]);
    }

    // Stripe sends the customer back here after paying. Body: {"sessionId": "cs_test_..."}.
    // The payment is checked with the Stripe API, not with data from the browser (RS14)
    public function confirm(): void
    {
        $user = $this->auth->requireLogin();

        $sessionId = $this->readJson()['sessionId'] ?? null;
        $order = is_string($sessionId) ? Order::findByStripeSession($sessionId) : null;
        if ($order === null || $order->userId !== $user->id) {
            Response::error('Pedido no encontrado', 404);
            return;
        }

        if ($order->status === 'pending_payment') {
            try {
                $session = $this->stripe->getSession($sessionId);
                if (($session['payment_status'] ?? '') === 'paid') {
                    $order->markPaid();
                } elseif ($session['status'] === 'expired') {
                    $this->stripe->settleOrder($order);
                }
            } catch (RuntimeException) {
                Response::error('No se ha podido comprobar el pago. Consulta el pedido en unos minutos en Mis pedidos.', 502);
                return;
            }
        }

        Response::json(['order' => Order::findByOrderNumber($order->orderNumber)->toArray()]);
    }

    // The customer cancelled in the Stripe page (RF23). Body: {"orderNumber": "MK-2026-7F3K9Q"}.
    // The payment page is closed and the order is cancelled, unless it was paid
    public function cancel(): void
    {
        $user = $this->auth->requireLogin();

        $order = $this->ownOrder($user->id, $this->readJson()['orderNumber'] ?? null);
        if ($order === null) {
            Response::error('Pedido no encontrado', 404);
            return;
        }

        try {
            $this->stripe->settleOrder($order);
        } catch (RuntimeException) {
            Response::error('No se ha podido comprobar el pago. Consulta el pedido en unos minutos en Mis pedidos.', 502);
            return;
        }

        Response::json(['order' => Order::findByOrderNumber($order->orderNumber)->toArray()]);
    }

    // Order of the customer in the session, or null
    private function ownOrder(int $userId, mixed $orderNumber): ?Order
    {
        $order = is_string($orderNumber) ? Order::findByOrderNumber($orderNumber) : null;

        return $order !== null && $order->userId === $userId ? $order : null;
    }
}
