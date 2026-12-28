<?php

namespace App\Support;

use App\Models\Order;

/**
 * What customers read about the persisted status of their order.
 */
final readonly class PublicOrderStatus
{
    private function __construct(
        public string $label,
        public string $variant,
        public string $message,
    ) {}

    public static function for(Order $order): self
    {
        return match ($order->status) {
            Order::STATUS_PENDING_PAYMENT => new self(
                'Pendiente de pago',
                'warning',
                'Aún no hemos confirmado un pago para este pedido. Si ya pagaste, no vuelvas a hacerlo: espera la confirmación o comunícate con la tienda.',
            ),
            Order::STATUS_VALIDATING => new self(
                'Comprobante en revisión',
                'info',
                'Recibimos tu comprobante y nuestro equipo lo está revisando.',
            ),
            Order::STATUS_PAID => new self(
                'Pago confirmado',
                'success',
                'Tu pago fue verificado. Pronto prepararemos tu pedido.',
            ),
            Order::STATUS_APPROVED => new self(
                'Pago aprobado',
                'success',
                'Aprobamos tu comprobante. Pronto prepararemos tu pedido.',
            ),
            Order::STATUS_PREPARING => new self(
                'En preparación',
                'info',
                'Tu pago está confirmado y estamos preparando tu pedido.',
            ),
            Order::STATUS_SHIPPED => new self(
                'Enviado',
                'info',
                'Tu pedido ya fue despachado.',
            ),
            Order::STATUS_DELIVERED => new self(
                'Entregado',
                'success',
                'Tu pedido fue entregado. Gracias por tu compra.',
            ),
            Order::STATUS_CANCELED => new self(
                'Cancelado',
                'danger',
                'Este pedido fue cancelado y no admite pagos. Si ya realizaste un pago, comunícate con la tienda e indica tu referencia.',
            ),
            default => new self(
                'En revisión',
                'secondary',
                'Comunícate con la tienda para conocer el estado de tu pedido.',
            ),
        };
    }
}
