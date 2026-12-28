<x-mail::message>
# Recupera tu pedido

Usa este código para volver a abrir el pedido **{{ $orderReference }}**:

<x-mail::panel>
{{ $code }}
</x-mail::panel>

Escríbelo en la página donde lo solicitaste. Vence a los {{ App\Services\OrderRecoveryService::EXPIRES_IN_MINUTES }} minutos de haberlo pedido y solo puede usarse una vez.

No lo compartas con nadie. Si no lo solicitaste, ignora este mensaje: sin el código nadie puede abrir tu pedido.

Almacenes al Costo
</x-mail::message>
