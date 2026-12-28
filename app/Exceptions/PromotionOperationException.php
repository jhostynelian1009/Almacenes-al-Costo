<?php

namespace App\Exceptions;

use RuntimeException;

class PromotionOperationException extends RuntimeException
{
    public static function invalid(): self
    {
        return new self('El cupón no es válido.');
    }

    public static function expired(): self
    {
        return new self('El cupón ya venció.');
    }

    public static function exhausted(): self
    {
        return new self('El cupón ya alcanzó su máximo de usos.');
    }

    public static function discountChanged(): self
    {
        return new self('El descuento del cupón cambió después de tu revisión.');
    }

    public static function nothingLeftToPay(): self
    {
        return new self('El cupón no puede cubrir todo el valor de la compra.');
    }
}
