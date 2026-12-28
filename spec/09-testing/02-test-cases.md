# Documento: Casos de Prueba Detallados

> **Clasificación vigente:** pago manual y checkout invitado son obligatorios. Los casos 03–05 de tarjeta, fallo de pasarela e idempotencia de webhook se conservan como suite futura y no bloquean EP-005.

## 1. Objetivos del Documento
Definir los escenarios exactos de prueba de aceptación y técnicos que el sistema debe aprobar antes de pasar a producción.

## 2. Escenarios de Prueba

### Test Case 01: Creación de Pedido (Checkout Inteligente)
*   **Acción**: Agregar 2 productos al carrito, ir a Checkout, llenar el formulario de datos, elegir cualquier método de pago y dar clic en "Generar Pedido".
*   **Resultado Esperado**:
    1. Se crea la orden en la base de datos MySQL con estado `pending`.
    2. Se redirecciona al cliente a `/order/{order_number}/payment`.
    3. El carrito local en `localStorage` se vacía automáticamente solo tras la confirmación exitosa de creación.

### Test Case 02: Carga de Archivo Malicioso en Comprobante (Pago Manual)
*   **Acción**: En la pantalla de carga del comprobante (para pago manual), seleccionar un archivo con extensión `.php` o cambiar la extensión de un script a `.jpg` e intentar subirlo.
*   **Resultado Esperado**:
    1. La validación del tipo MIME real en el backend intercepta el archivo.
    2. La petición es rechazada, no se guarda ningún archivo en `storage/app/comprobantes` y se muestra un error al cliente.

### Test Case 03: Pago Exitoso con Tarjeta (Pasarela y Webhook)
*   **Acción**: Seleccionar método de pago "Tarjeta" e iniciar transacción. Simular una respuesta exitosa de la pasarela enviando un POST válido al Webhook con firma válida.
*   **Resultado Esperado**:
    1. El stock de los productos se bloquea temporalmente por 15 minutos en inventario.
    2. Se registra el webhook en `webhook_logs` y la transacción en `payment_transactions`.
    3. El estado del pago en `payments` cambia a `completed`.
    4. El estado del pedido en `orders` cambia automáticamente a `PAGADO`.
    5. Las existencias del stock se descuentan físicamente de forma permanente.

### Test Case 04: Transacción Fallida en Pasarela (Liberación de Stock)
*   **Acción**: Iniciar un pago por Tarjeta y simular error en cobro (rechazo de fondos o expiración del tiempo límite de 15 minutos).
*   **Resultado Esperado**:
    1. Se recibe notificación de error en transacción.
    2. El estado del pago se actualiza a `failed`.
    3. El stock reservado temporalmente se libera y regresa al inventario físico disponible.
    4. El cliente es redirigido a `/client/payment/failed` y se le permite intentar el cobro nuevamente.

### Test Case 05: Idempotencia de Webhook (Evitar Reprocesamiento)
*   **Acción**: Enviar una petición HTTP POST duplicada al endpoint del Webhook `/api/payment/webhook/{gateway}` con un `event_id` que ya fue procesado en el Test Case 03.
*   **Resultado Esperado**:
    1. El controlador `PaymentWebhookController` detecta la presencia del `event_id` en `webhook_logs`.
    2. El sistema detiene inmediatamente el procesamiento lógico de la orden.
    3. El sistema responde al servidor de la pasarela con un código de estado `200 OK` para evitar bucles, asegurando que no haya deducción de stock duplicada ni envíos duplicados de emails.

### Test Case 06: Recuperación de Pedido Invitado (RFC-11)
*   **Cobertura automatizada**: `tests/Feature/GuestOrderRecoveryTest.php`, con el envío de correo simulado.
*   **Acción**: Perder la sesión de una compra invitada, solicitar la recuperación con la referencia e introducir el código recibido.
*   **Resultado Esperado**:
    1. El código correcto abre únicamente el pedido recuperado; los demás siguen respondiendo 404.
    2. Se rechaza el código incorrecto, vencido (más de 10 minutos), reutilizado, reemplazado por otro o introducido desde otra sesión.
    3. Tras 5 intentos fallidos se rechaza también el código correcto.
    4. Se rechaza la cuarta solicitud en una hora para la misma referencia y la undécima desde la misma IP.
    5. Un pedido inexistente y uno de una cuenta registrada responden igual que uno recuperable y no generan ningún correo.
    6. El código no aparece en texto plano en la caché, la cola ni la sesión.
    7. Con un mailer sin entrega real, la función se muestra como no disponible.

## 3. Referencias y Dependencias
*   [09-testing/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/09-testing/README.md)
*   [08-security/02-upload-security.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/08-security/02-upload-security.md)
