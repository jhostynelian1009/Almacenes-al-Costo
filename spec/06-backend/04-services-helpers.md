# Documento: Servicios, Contratos y DTOs del Backend

> **Vigencia:** En EP-005 se encuentran activos: **transferencia bancaria** (manual con comprobante y revisión administrativa) y **Deuna QR manual** (únicamente cuando existe `DEUNA_QR_IMAGE_URL` oficial válida y `deuna` está en `PAYMENT_ENABLED_METHODS`, sin depender de credenciales de API). **Deuna API** (`DeunaGateway`) y **Datafast Dataweb** (`DatafastGateway`) conservan su infraestructura preparada pero permanecen deshabilitados hasta disponer de credenciales y validación externa. **Datafast POS físico** está fuera del alcance web.

## 1. Objetivos del Documento
Especificar la responsabilidad de cada clase de servicio, contrato (interfaz), fábrica, adaptador y DTO del módulo de pagos, alineado con la implementación real del repositorio.

---

## 2. Contrato: `App\Contracts\PaymentGatewayInterface`

**Propósito**: Definir el contrato unificado que todos los adaptadores de pasarela deben cumplir (patrón Strategy).

**Métodos del contrato**:

| Método | Firma | Responsabilidad |
| :--- | :--- | :--- |
| `initializePayment` | `(Order $order, array $options = []): PaymentResponse` | Inicializar el pago (o retornar pendiente sin llamada externa en `ManualPaymentAdapter`). |
| `handleCallback` | `(Request $request): PaymentResponse` | Procesar la respuesta síncrona de retorno sin modificar el estado en BD. |
| `handleWebhook` | `(Request $request): PaymentResponse` | Parsear la notificación asíncrona servidor-servidor de la pasarela. |
| `validateSignature` | `(Request $request): bool` | Verificar la autenticidad del webhook mediante HMAC o el mecanismo del proveedor usando el cuerpo crudo. |

> **Regla**: Los adaptadores **no** modifican la base de datos. Solo traducen y retornan un `PaymentResponse`. La persistencia es responsabilidad de `PaymentService`.

---

## 3. Fábrica: `App\Services\Payments\PaymentFactory`

**Propósito**: Centralizar la resolución e instanciación del adaptador según el identificador `gateway` (`SUPPORTED_GATEWAYS = ['manual', 'deuna', 'datafast']`).

**Método principal**:

*   `make(string $gateway): PaymentGatewayInterface`
    *   Inyecta la configuración desde `config/payment.php`.
    *   Retorna `ManualPaymentAdapter` (`'manual'`, `'transfer'`), `DeunaGateway` (`'deuna'`) o `DatafastGateway` (`'datafast'`).
    *   En `'datafast'`, lanza `DatafastOperationException::disabled()` si `payment.datafast.enabled` es `false`.
    *   Lanza `PaymentOperationException::unsupportedGateway($gateway)` si el gateway no es reconocido.

---

## 4. Servicio: `App\Services\Payments\PaymentService`

**Propósito**: Orquestar las operaciones transaccionales de pago, auditoría sanitizada e idempotencia.

**Métodos principales**:

*   `initialize(Order $order, string $gateway, string $paymentMethod, array $options = []): PaymentResponse`
    1.  Verifica `$order->isPayable()`.
    2.  Si `$gateway === 'datafast'` o `$paymentMethod === 'card'`, delega en `initializeDatafast()`.
    3.  Si `$gateway === 'deuna'`, ejecuta `assertDeunaApiReady()`: rechaza con `PaymentOperationException` si `DEUNA_ENABLED` es `false` o faltan `base_url`, `merchant_id`, `api_key` o `webhook_secret`.
    4.  Reutiliza un pago `pending` existente para el mismo `(order_id, gateway, payment_method)` (idempotencia).
    5.  Invoca `adapter->initializePayment($order, $options)`, registra eventos `request`/`response` sanitizados en `payment_transactions` y despacha `PaymentInitiated` solo para pagos nuevos.
    6.  *Nota*: No ejecuta reserva de stock ni TTL de 15 minutos; la reserva se realiza previamente durante el checkout.
*   `approveManualPayment(Order $order, Payment $payment): void`
    *   Requiere pedido en estado `validating`. En transacción marca pago `completed`, pedido `approved` y despacha `OrderApproved`.
*   `rejectManualPayment(Order $order, Payment $payment, string $reason): void`
    *   Requiere pedido en estado `validating`. En transacción marca pago `failed`, regresa pedido a `pending_payment` y almacena `rejection_reason` en el comprobante.
*   `datafastReadiness(Order $order): array`
    *   Delega en `DatafastRequestBuilder::readiness($order)`.
*   `datafastWidgetData(Order $order, string $paymentReference): array`
    *   Prepara los datos del widget Dataweb para un pago Datafast inicializado.
*   `handleDatafastResult(Order $order, string $paymentReference, string $resourcePath): PaymentResponse`
    *   Verifica `resourcePath` y estado del pago contra Datafast; si no es terminal, aplica el resultado de forma idempotente.
*   `handleWebhook(Request $request, string $gateway): PaymentResponse`
    1.  Resuelve el adaptador con `PaymentFactory::make($gateway)`.
    2.  Valida firma (`validateSignature()`); en fallo lanza `PaymentOperationException::invalidSignature()` (HTTP 401).
    3.  Descarta eventos fuera de tolerancia de timestamp (5 minutos / 300 segundos fijos en `PaymentService::handleWebhook()`).
    4.  Garantiza idempotencia mediante `webhook_logs.event_id`.
    5.  Almacena `payload` **sanitizado** recursivamente y sin distinguir mayúsculas/minúsculas (claves sensibles y de tarjeta redactadas como `[REDACTED]`).
    6.  Aplica el resultado transaccionalmente y marca `processed = true`.

> *Nota:* El retorno síncrono genérico del navegador se atiende en `PaymentController::callback()`, leyendo únicamente el estado actual en BD sin modificar pagos. No existe un método `PaymentService::handleCallback()`.

---

## 5. Adaptadores y Auxiliares

### Adaptadores concretos (`app/Payments/`)
Implementan `PaymentGatewayInterface`:

| Clase | Gateway | Notas de implementación |
| :--- | :--- | :--- |
| `ManualPaymentAdapter` | `manual` | Utiliza `gateway = 'manual'` tanto para **transferencia bancaria** como para **Deuna QR manual**; el campo `payment_method` diferencia ambos (`'transfer'` vs `'deuna'`). No realiza llamadas HTTP ni requiere credenciales de API; `initializePayment()` retorna `PaymentResponse::pending()` con `redirectUrl = null`. `handleCallback()`, `handleWebhook()` y `validateSignature()` lanzan `RuntimeException`. |
| `DeunaGateway` | `deuna` | Integración API independiente, deshabilitada por configuración hasta disponer de credenciales y validación externa. Usa HTTP Client de Laravel (probado con `Http::fake()`), valida HMAC-SHA256 con `hash_equals()`, sanitiza payloads recursivamente y omite `body_preview` en logs de error. |
| `DatafastGateway` | `datafast` | Infraestructura Dataweb preparada pero deshabilitada (`DATAFAST_ENABLED=false`). No cubre POS físico. |

### Servicios auxiliares (`app/Services/Payments/`)
*   `DatafastRequestBuilder`: construcción de peticiones y verificación de readiness (`datafastReadiness`).
*   `DatafastResourcePathValidator`: validación estricta de `checkoutId` y `resourcePath`.

---

## 6. Servicio: `App\Services\ReceiptUploadService`

**Propósito**: Encapsular la validación y almacenamiento privado de comprobantes manuales (transferencia bancaria y Deuna QR manual).

**Métodos principales**:

*   `validateFile(UploadedFile $file): void`
    *   Valida MIME real (`image/jpeg`, `image/png`, `image/webp`, `application/pdf`).
    *   Valida tamaño máximo de 4 MB (`MAX_SIZE_BYTES = 4 * 1024 * 1024`).
*   `store(UploadedFile $file, Order $order, string $paymentMethod, ?string $reference = null, ?Payment $payment = null): PaymentReceipt`
    *   Genera un nombre seguro: `comprobantes/{slug_referencia}_{aleatorio}.{ext}`.
    *   Almacena en disco privado `local` (`storage/app/comprobantes/`).
    *   Crea o actualiza `payment_receipts` vinculado al pedido y al pago manual.

---

## 7. DTOs (`app/DTOs/`)

### `App\DTOs\PaymentResponse`

| Atributo | Tipo | Descripción |
| :--- | :--- | :--- |
| `status` | `string` | Estado: `pending`, `processing`, `completed`, `failed`, `expired`. |
| `transactionId` | `?string` | ID externo asignado por la pasarela o `null`. |
| `redirectUrl` | `?string` | URL de redirección al portal de la pasarela; `null` para pagos manuales. |
| `message` | `?string` | Mensaje descriptivo seguro. |
| `payload` | `array` | Datos de respuesta (sanitizados antes de persistirse o registrarse en logs). |

Constructores estáticos disponibles: `pending()`, `completed()`, `failed()`, `withRedirect()`.

### DTOs específicos de Datafast
*   `App\DTOs\DatafastCheckoutResponse`
*   `App\DTOs\DatafastPaymentResult`

---

## 8. Servicio planificado EP-009: `App\Services\OrderStatusService`

*(Pendiente de implementar en EP-009; reutiliza `Order`, `OrderStatusHistory`, `InventoryService` / `ReleaseReservedStock`.)*

**Propósito**: Centralizar las transiciones operativas de `orders.status`, la cancelación segura de pedidos pendientes de pago y el registro de auditoría en `order_status_histories`.

**Reglas obligatorias**:
*   **Transiciones operativas permitidas**:
    *   `approved` → `preparing`
    *   `paid` → `preparing`
    *   `preparing` → `shipped`
    *   `shipped` → `delivered`
    *   `pending_payment` → `canceled` (exclusivamente vía `cancelPendingOrder()`)
*   **Transiciones prohibidas en `OrderStatusService`**:
    *   No permitir que EP-009 apruebe pagos ni gestione transiciones desde `validating`.
    *   No permitir que EP-009 asigne `approved`, `paid` ni `validating` como estados destino.
    *   La aprobación (`validating → approved`) y el rechazo (`validating → pending_payment`) de comprobantes siguen siendo responsabilidad exclusiva de **EP-005** (`PaymentService` / `PaymentReviewController`).
    *   No permitir cancelaciones automáticas ni manuales desde `approved`, `paid`, `preparing`, `shipped`, `delivered` o `validating`.
    *   No implementar devoluciones ni reembolsos en EP-009.
*   **Historial compartido de transiciones (`order_status_histories`)**:
    *   Toda modificación de `orders.status` en cualquier flujo del sistema debe registrar una entrada inmutable (solo inserción, `created_at` obligatorio, sin `updated_at`) mediante un registrador compartido, sin trasladar lógica de pagos de EP-005 a EP-009:
        *   Creación inicial (checkout): `NULL → pending_payment`.
        *   Subida de comprobante manual: `pending_payment → validating`.
        *   Aprobación manual (EP-005): `validating → approved`.
        *   Rechazo manual (EP-005): `validating → pending_payment`.
        *   Confirmación de pasarela: `pending_payment → paid`.
        *   Transiciones operativas de EP-009 (`approved`/`paid → preparing → shipped → delivered`).
        *   Cancelación administrativa (`pending_payment → canceled`) o fallo de pasarela (`pending_payment → canceled`).
*   **Atomicidad, concurrencia e idempotencia**:
    *   Tanto `OrderStatusService` (transiciones y cancelación) como los procesos de pagos/webhooks (`PaymentService`) deben coordinarse mediante `DB::transaction()` y `lockForUpdate()` sobre el mismo registro `orders`.
    *   Una notificación tardía de pago/webhook **no** debe reactivar un pedido `canceled` ni cambiarlo a `paid`; debe registrar la anomalía para revisión administrativa (log/auditoría), sin ejecutar reembolsos.
    *   Al cancelar desde `pending_payment`, liberar las reservas de inventario usando los servicios existentes (`ReleaseReservedStock` o `InventoryService::release()` con claves de idempotencia consistentes).

---

## 9. Servicio: `App\Services\OrderRecoveryService` *(existente — RFC-11)*

**Propósito**: Devolver a un cliente invitado el acceso a un único pedido tras verificar que controla el correo registrado.

| Método | Responsabilidad |
| :--- | :--- |
| `isAvailable(): bool` | Indica si el mailer configurado realiza entregas. Rechaza `log`, `array`, mailers inexistentes y los compuestos (`failover`, `roundrobin`) que incluyan alguno de ellos. No comprueba credenciales, conexión ni worker. |
| `hasPendingChallenge(): bool` | Indica si la sesión tiene una solicitud de recuperación asociada. |
| `request(string $reference, ?string $ip): ?int` | Aplica los límites, crea la solicitud y despacha `SendOrderRecoveryCode`. Devuelve los segundos de espera si se superó un límite. |
| `sendCode(string $challengeId, string $reference): void` | Ejecutado por el job: busca el pedido invitado, genera el código, guarda su hash y envía `OrderRecoveryCodeMail`. |
| `verify(string $code): ?Order` | Comprueba el código, lo invalida, regenera el identificador de sesión y autoriza el pedido. Devuelve `null` ante cualquier fallo. |

**Reglas**:
*   **Persistencia**: la solicitud vive en la caché de Laravel hasta su vencimiento; no utiliza tablas propias. La sesión solo guarda su identificador aleatorio.
*   **Protección del código**: HMAC-SHA256 con `APP_KEY`, ligado a la solicitud y comparado con `hash_equals()`.
*   **Concurrencia**: los intentos y el consumo del código se serializan con `Cache::lock()`.
*   **No enumeración**: la solicitud HTTP no consulta el pedido; siempre crea la solicitud y despacha el job, exista o no la referencia.
*   **Límites**: `RateLimiter` con ventanas de una hora, por referencia (3) y por IP (10).
*   **Autorización**: se concede mediante `OrderAccessService::grantToSession()`, que solo admite pedidos con `user_id = NULL`. El acceso dura lo que dure la sesión.

---

## 10. Referencias y Dependencias
*   [06-backend/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/README.md)
*   [03-architecture/01-system-architecture.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/03-architecture/01-system-architecture.md)
*   [08-security/02-upload-security.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/08-security/02-upload-security.md)
*   [05-database/02-schema-definition.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/02-schema-definition.md)
