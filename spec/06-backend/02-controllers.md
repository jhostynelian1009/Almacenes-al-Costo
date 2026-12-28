# Documento: Especificación de Controladores y Métodos

> **Alineación MVP:** Checkout genera la orden invitada; Payment gestiona instrucciones/comprobantes; la revisión administrativa es autorizada y auditada. `PaymentWebhookController` es futuro.

## 1. Objetivos del Documento
Definir las responsabilidades, métodos y lógica esperada de cada controlador de Laravel. Los controladores **no contienen lógica de negocio**: delegan en servicios y despachan eventos.

> **Regla de diseño**: Los controladores son responsables únicamente de (1) validar el request HTTP, (2) delegar en el servicio correspondiente, y (3) preparar la respuesta HTTP. La lógica de negocio reside en los servicios.

---

## 2. Controladores Públicos (Cliente)

### `CheckoutController`

*   **`index()`**: Retorna la vista `client.checkout`. Inyecta los métodos de pago disponibles desde la tabla `settings`.
*   **`store(Request $request)`**:
    1.  Valida los datos del cliente (nombre, cédula/RUC, dirección, teléfono, email) y el `cart_data` JSON del carrito.
    2.  Valida que el carrito no esté vacío y que los productos existan y estén activos.
    3.  Genera el `order_number` único (formato: `PED-AAAAMMDD-NNN`).
    4.  Crea la orden en BD con `status = pending_payment`. Registra cada ítem como snapshot en `order_items`.
    5.  Vacía el carrito de `localStorage` (instrucción al frontend vía respuesta JSON).
    6.  Despacha el evento `OrderCreated`.
    7.  Redirecciona a `order.payment` con el `order_number`.

*   **`registerAfterPurchase(Request $request, string $order_number)`**:
    1.  Valida que la orden exista y pertenezca al email del cliente en sesión.
    2.  Valida email único, contraseña y confirmación.
    3.  Crea el registro en `users` con los datos del cliente de la orden.
    4.  Vincula `order.user_id` al nuevo usuario.
    5.  Inicia sesión automáticamente.
    6.  Despacha `CustomerRegistered`.
    7.  Redirecciona a la vista de confirmación o perfil.

---

### `PaymentController`

*   **`showPaymentDetails(string $order_number)`**:
    *   Carga la orden. Si ya tiene `status = paid` o `approved`, redirecciona a confirmación (idempotencia de navegación).
    *   Si el método es manual: inyecta datos bancarios y QR desde `settings`.
    *   Retorna la vista `client.payment`.

*   **`processPayment(Request $request, string $order_number)`**:
    1.  Valida que la orden exista con `status = pending_payment`.
    2.  Valida el método de pago seleccionado.
    3.  Delega en `PaymentService::initialize($order, $gateway, $paymentMethod)`.
    4.  Si el `PaymentResponse::redirectUrl` no es `null` (pago por pasarela): retorna JSON con la URL para que el JS redirige al portal.
    5.  Si es pago manual: retorna la vista con instrucciones bancarias (el `ManualPaymentAdapter` no genera URL).
    *   **Responsabilidad del controlador termina aquí.** La reserva de stock la ejecuta `PaymentService`.

*   **`handleCallback(Request $request, string $gateway)`**:
    1.  Llama a `PaymentService::handleCallback($request, $gateway)`.
    2.  Lee el `order_number` del parámetro de la URL (proveído por la pasarela en la callback URL).
    3.  Consulta el `order.status` actual en BD.
    4.  **No actualiza estados** (eso lo hace el webhook). Solo lee el estado para renderizar la vista correcta al cliente.
    5.  Si `order.status = paid` → renderiza `client.payment.success`.
    6.  Si `order.status = canceled` → renderiza `client.payment.failed`.
    7.  Si `order.status = pending_payment` → renderiza `client.payment.pending` (el webhook puede llegar después).

*   **`uploadReceipt(Request $request, string $order_number)`**:
    1.  Valida que la orden exista con `status = pending_payment`.
    2.  Valida el archivo (MIME, tamaño) — la validación profunda la hace `ReceiptUploadService`.
    3.  Delega en `ReceiptUploadService::store($file, $order, $paymentMethod, $reference)`.
    4.  El servicio actualiza `order.status = validating`.
    5.  Redirecciona a `order.confirmation` con mensaje de espera de revisión.

---

### `PaymentWebhookController`

*   **`handleWebhook(Request $request, string $gateway)`**:
    1.  Delega **inmediatamente** en `PaymentService::handleWebhook($request, $gateway)`.
    2.  No realiza validación propia — toda la lógica reside en el servicio y el adaptador.
    3.  Si el servicio lanza `InvalidSignatureException` → responde `HTTP 401`.
    4.  Si el servicio lanza `InvalidArgumentException` (gateway no reconocido) → responde `HTTP 400`.
    5.  En cualquier otro caso (incluyendo excepciones de procesamiento interno) → responde `HTTP 200 OK`.
    *   **Principio**: El controlador de webhook es deliberadamente delgado. La lógica está en `PaymentService`. Ver especificación completa en [03-architecture/04-webhooks.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/03-architecture/04-webhooks.md).

---

### `OrderRecoveryController` *(existente — RFC-11)*

Delega toda la lógica en `OrderRecoveryService`.

*   **`create()`**: Muestra el formulario de referencia o el aviso de no disponibilidad.
*   **`store(RequestOrderRecoveryRequest $request)`**: Valida el formato de la referencia, solicita la recuperación y redirige a `orders.recovery.code`. Si se superan los límites, vuelve al formulario con el tiempo de espera.
*   **`code()`**: Muestra el formulario del código. Sin una solicitud previa en la sesión, redirige a `orders.recovery.create`.
*   **`verify(VerifyOrderRecoveryRequest $request)`**: Valida el formato del código y lo verifica. Si es correcto redirige a `orders.confirmation`; si no, vuelve al formulario con un mensaje genérico.

---

## 3. Controladores Administrativos (`Admin\`)

### `Admin\OrderController` *(planificado para EP-009)*

Coordina únicamente la gestión operativa de pedidos, delegando toda lógica transaccional e historial en `OrderStatusService`. **No duplica** la aprobación/rechazo de comprobantes ni la descarga de archivos de EP-005 (`Admin\PaymentReviewController` y `Admin\PaymentReceiptController`).

*   **`index(Request $request)`**: Lista pedidos paginados (`withQueryString()`) con eager loading (`items`, `payments`, `receipt`). Permite búsqueda por `reference`, `customer_name`, `customer_email`, `customer_identification`, y filtros por `status`, `delivery_method` (`store_pickup`, `home_delivery`) y rango de fechas (`created_at`).
*   **`show(int $id)`**: Vista detallada operativa del pedido (datos del cliente, entrega/facturación, ítems snapshot, totales/impuestos, intentos de pago, historial `order_status_histories` con usuario y fecha). Si el pedido tiene comprobante o está en `validating`, muestra enlace a `admin.payments.show` sin duplicar formularios de revisión. *(Nota verificada en código: actualmente `PaymentReviewController::show(int $id)` ejecuta `Order::query()->findOrFail($id)`, por lo que la ruta recibe `$order->id`, no `$payment->id`.)*
*   **`updateStatus(UpdateOrderStatusRequest $request, int $id)`**: Delega en `OrderStatusService::transition()` para avanzar únicamente por transiciones operativas válidas (`approved → preparing`, `paid → preparing`, `preparing → shipped`, `shipped → delivered`). No permite aprobar pagos, gestionar `validating`, ni asignar `approved` o `paid` como estados destino. Registra usuario responsable, motivo opcional y fecha en `order_status_histories`.
*   **`cancel(CancelOrderRequest $request, int $id)`**: Delega en `OrderStatusService::cancelPendingOrder()`. Permitido **únicamente** desde `pending_payment`, con motivo obligatorio. Coordina la transacción con bloqueo `lockForUpdate()` sobre el pedido y libera las reservas de inventario usando los servicios existentes (`ReleaseReservedStock` / `InventoryService::release()`). Rechaza cancelaciones de pedidos con pagos aprobados (`approved` / `paid`) o en estados posteriores.

### `Admin\PaymentReviewController` y `Admin\PaymentReceiptController` *(existentes — EP-005)*

*   `index()` / `show()` / `review()`: Revisión de comprobantes manuales (`validating → approved` y `validating → pending_payment`) delegada en `PaymentService`.
*   `download()`: Descarga protegida del archivo privado en disco `local` (`comprobantes/...`).

### `Admin\CategoryController`
*   Delega la gestión de categorías jerárquicas en la capa de aplicación y valida `name` y `slug` como únicos.
*   Al crear o actualizar, valida que `parent_id` exista cuando no sea `NULL`, que no apunte a la propia categoría y que la asignación no genere un ciclo entre ancestros y descendientes.
*   Al eliminar, rechaza la operación cuando la categoría tenga subcategorías o productos asociados. Las llaves foráneas con eliminación restringida respaldan esta regla.
*   La profundidad de la jerarquía no tiene un límite fijo; cualquier nivel se representa mediante la autorrelación `parent` / `children`.

### `Admin\ProductController` / `Admin\InventoryController`
*   CRUDs estándar de recursos con paginación, búsqueda y validación de formularios.
*   `InventoryController` solo expone `index`, `edit` y `update` (no crear/eliminar — el inventario se crea automáticamente con el producto).

### `Admin\SettingController`
*   `index()`: Lista configuraciones agrupadas (datos bancarios, QR Deuna, credenciales de pasarelas).
*   `update(Request $request)`: Actualiza la tabla `settings` usando upsert por `key`. Las llaves de pasarelas se validan como no vacías si la pasarela está activa.

---

## 4. Referencias y Dependencias
*   [06-backend/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/README.md)
*   [06-backend/01-routes-map.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/01-routes-map.md)
*   [06-backend/04-services-helpers.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/04-services-helpers.md)
*   [06-backend/05-events.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/05-events.md)
*   [03-architecture/04-webhooks.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/03-architecture/04-webhooks.md)
*   [05-database/02-schema-definition.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/02-schema-definition.md)
