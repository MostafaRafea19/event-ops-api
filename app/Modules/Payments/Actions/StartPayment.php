<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions;

use App\Modules\Ordering\Enums\OrderStatus;
use App\Modules\Ordering\Models\Order;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Exceptions\PaymentNotAllowedException;
use App\Modules\Payments\Models\Payment;
use Illuminate\Support\Facades\DB;

final readonly class StartPayment
{
    public function __construct(
        private PaymentGateway $gateway,
    ) {}

    public function handle(int $tenantId, int $orderId): Payment
    {
        return DB::transaction(function () use ($tenantId, $orderId): Payment {
            /** @var Order $order */
            $order = Order::query()
                ->where('tenant_id', $tenantId)
                ->whereKey($orderId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($order->total_minor <= 0) {
                throw PaymentNotAllowedException::zeroTotalOrder($order->id);
            }

            if ($order->status !== OrderStatus::Pending) {
                throw PaymentNotAllowedException::orderNotPending($order->id, $order->status->value);
            }

            $intent = $this->gateway->createPaymentIntent($order);

            /** @var Payment $payment */
            $payment = Payment::query()->create([
                'tenant_id' => $order->tenant_id,
                'order_id' => $order->id,
                'provider' => $intent->provider,
                'provider_payment_id' => $intent->providerPaymentId,
                'status' => PaymentStatus::Pending,
                'amount_minor' => $order->total_minor,
                'currency' => $order->currency,
                'checkout_url' => $intent->checkoutUrl,
                'raw_payload' => $intent->rawPayload,
            ]);

            return $payment;
        });
    }
}
