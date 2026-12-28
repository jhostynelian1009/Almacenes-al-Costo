<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class OrderOperationException extends RuntimeException
{
    public static function invalidStatusTransition(string $from, string $to): self
    {
        return new self("No es posible cambiar el estado del pedido de {$from} a {$to}.");
    }

    public static function notCancelable(): self
    {
        return new self('Solo se pueden cancelar pedidos pendientes de pago.');
    }

    public static function cancellationReasonRequired(): self
    {
        return new self('Debe indicar el motivo de la cancelación.');
    }

    public static function paymentAlreadyCaptured(): self
    {
        return new self('No se puede cancelar el pedido porque tiene un pago ya cobrado.');
    }

    public static function reservationNotReleasable(?Throwable $previous = null): self
    {
        return new self(
            'No se canceló el pedido: sus reservas de inventario no pueden liberarse de forma segura. Revise el inventario de sus productos.',
            previous: $previous,
        );
    }
}
