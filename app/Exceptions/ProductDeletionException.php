<?php

namespace App\Exceptions;

use RuntimeException;

class ProductDeletionException extends RuntimeException
{
    public static function hasActiveReservations(): self
    {
        return new self(
            'No se puede eliminar el producto porque tiene unidades reservadas. Espere a que finalicen los pedidos pendientes o libere las reservas manuales.',
        );
    }
}
