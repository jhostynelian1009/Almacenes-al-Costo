# Documento: Reglas de Negocio

> **Alineación vigente:** Customer puede existir sin User; EP-004 crea la orden; el pago manual pasa a Pago en revisión y requiere decisión auditada. Las reglas de pasarela son futuras.

## 1. Objetivos del Documento
Establecer las reglas lógicas e inmutables que norman el comportamiento del sistema **Almacenes al Costo** y los ciclos de vida de los dominios clave.

---

## 2. Reglas del Negocio (MVP)

*   **RN-01 — Compra sin cuenta obligatoria**: Un cliente puede buscar, seleccionar y comprar productos sin tener una cuenta registrada previamente en la plataforma.
*   **RN-02 — Métodos de pago aceptados**: El MVP acepta tres métodos durante el Checkout: (1) Tarjeta de crédito/débito vía pasarela, (2) Transferencia bancaria directa, (3) Deuna. El cliente elige libremente.
*   **RN-03 — Validación manual exclusiva para pagos manuales**: La revisión de comprobantes por el Administrador aplica **solo** para Transferencia y Deuna. El pedido pasa a `validating` al subir el comprobante y a `approved` tras confirmación manual de fondos.
*   **RN-04 — Procesamiento automatizado de tarjeta**: Al pagar con Tarjeta, el cobro lo procesa la pasarela. El `PaymentWebhookController` recibe la notificación, valida la firma y actualiza el pedido a `paid` y el pago a `completed`.
*   **RN-05 — Registro opcional post-compra**: El cliente puede opcionalmente registrar una contraseña en la pantalla de confirmación para crear su cuenta, heredando los datos del checkout.
*   **RN-06 — Bloqueo temporal de stock**: Al iniciar una transacción con Tarjeta, el stock se reserva temporalmente por **15 minutos**. Si el pago falla o expira, el stock se libera automáticamente (Job). Si el pago es exitoso, la reserva se consolida como descuento definitivo.
*   **RN-07 — Montos calculados en servidor**: El total del pedido siempre se calcula en el servidor (a partir de los precios en base de datos). El cliente no puede manipular precios desde el frontend.
*   **RN-08 — Idempotencia de webhooks**: Un evento de webhook con el mismo `event_id` solo se procesa una vez. Los reintentos de la pasarela siempre reciben un HTTP 200 sin efectos secundarios adicionales.
*   **RN-09 — Recuperación de pedidos de invitados**: Un cliente que compró sin cuenta puede recuperar el acceso a su pedido demostrando que controla el correo registrado en él. Solo aplica a pedidos con `orders.user_id = NULL`; los pedidos vinculados a una cuenta dependen siempre de la autenticación de su propietario. Requisito: [RFC-11](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/02-requirements/01-functional-requirements.md).

---

## 3. Ciclos de Vida de los Dominios

### 3.1 Ciclo de Vida del Pedido (`orders.status`)

Los estados del pedido reflejan el **estado operativo** del proceso de fulfillment, independientemente del estado del cobro.

| Estado | Código | Descripción | Transición siguiente permitida | Responsable |
| :--- | :--- | :--- | :--- | :--- |
| Pendiente de Pago | `pending_payment` | Pedido registrado desde checkout con reserva de stock, esperando inicio o confirmación de pago. | `validating` (subida comprobante), `paid` (pasarela), `canceled` (cancelación admin o fallo pasarela) | EP-004 / EP-005 / **EP-009** (cancelación admin) |
| Validando | `validating` | El cliente subió el comprobante manual. Esperando revisión del Administrador. | `approved` / `pending_payment` (rechazo para re-subir) | **EP-005** (NO duplicar en EP-009) |
| Pagado | `paid` | Cobro confirmado automáticamente por pasarela. El stock reservado se descuenta definitivamente. | `preparing` | **EP-009** |
| Aprobado | `approved` | Administrador confirmó el pago manual en EP-005. El stock reservado se descuenta definitivamente. | `preparing` | **EP-009** |
| En preparación | `preparing` | El administrador inició la preparación del pedido para despacho o retiro. | `shipped` | **EP-009** |
| Despachado | `shipped` | El pedido fue entregado al courier o puesto en ruta de entrega. | `delivered` | **EP-009** |
| Entregado | `delivered` | El cliente recibió el pedido (estado final exitoso). | — | — |
| Cancelado | `canceled` | Pedido cancelado (desde `pending_payment` por admin en EP-009, o por fallo de pasarela). El stock reservado se libera mediante `InventoryService::release()` / `ReleaseReservedStock`. | — | EP-005 / **EP-009** |

> **Reglas operativas EP-009 (vigentes):**
> - Los 8 estados anteriores coinciden exactamente con el `ENUM` migrado en `orders.status` (`draft` no existe en la migración real y no se utiliza).
> - **Cancelación administrativa:** permitida **únicamente** desde `pending_payment`. Debe ejecutarse dentro de una transacción con `lockForUpdate()` sobre el registro `orders` y liberar las reservas de inventario usando los servicios existentes (`ReleaseReservedStock` / `InventoryService::release()`).
> - **Concurrencia con pagos/webhooks:** la cancelación administrativa y los procesos que actualizan pedidos desde pagos/webhooks (`PaymentService`) deben coordinarse mediante transacciones y bloqueos compatibles (`lockForUpdate()`) sobre el mismo pedido (`orders`). Una notificación tardía de pago **no** debe reactivar un pedido `canceled` ni cambiarlo a `paid`; la anomalía debe registrarse para revisión administrativa (log/registro de auditoría), sin implementar reembolsos en EP-009.
> - **No se permite** la cancelación automática ni operativa desde `approved`, `paid`, `preparing`, `shipped`, `delivered` o `validating`.
> - **No se incluyen devoluciones ni reembolsos** en EP-009.
> - **Trazabilidad obligatoria (historial completo):** **toda** modificación de `orders.status` debe generar un registro inmutable en `order_status_histories` mediante un mecanismo compartido por todos los flujos que cambian el estado del pedido (sin trasladar la lógica de pagos de EP-005 a EP-009):
>   - Creación inicial en checkout: `NULL → pending_payment`.
>   - Subida de comprobante manual: `pending_payment → validating`.
>   - Aprobación manual (EP-005): `validating → approved`.
>   - Rechazo manual (EP-005): `validating → pending_payment`.
>   - Confirmación de pasarela: `pending_payment → paid`.
>   - Transiciones operativas de EP-009 (`approved`/`paid → preparing → shipped → delivered`).
>   - Cancelación administrativa (`pending_payment → canceled`) o fallo de pasarela (`pending_payment → canceled`).
> - **Separación con EP-005:** la aprobación y rechazo de comprobantes manuales (`validating → approved` y `validating → pending_payment`) permanecen exclusivamente en `Admin\PaymentReviewController` y `PaymentService`. EP-009 no aprueba pagos, no gestiona `validating`, no asigna `approved` ni `paid` como destino y solo enlaza a la revisión de EP-005 sin duplicarla.

### 3.2 Ciclo de Vida del Pago (`payments.status`)

Los estados del pago reflejan el **estado del cobro** asociado, independientemente del estado operativo del pedido.

| Estado | Código | Descripción |
| :--- | :--- | :--- |
| Pendiente | `pending` | Intento de pago registrado. La pasarela está procesando o el cliente aún no ha subido el comprobante. |
| Procesando | `processing` | La pasarela está procesando activamente el cobro (ej. 3D Secure en curso). |
| Completado | `completed` | El cobro fue procesado exitosamente y los fondos están confirmados. |
| Fallido | `failed` | El cobro fue rechazado (fondos insuficientes, tarjeta expirada, error de la pasarela). |
| Expirado | `expired` | La ventana de pago (15 min) o la sesión de la pasarela venció sin que el cliente completara el proceso. |
| Reembolsado | `refunded` | El cobro fue revertido total o parcialmente. (Alcance V1.0: documentado pero no automatizado.) |

### 3.3 Regla de Correlación entre Dominios

| Evento | Estado del Pago resultante | Estado del Pedido resultante |
| :--- | :--- | :--- |
| Cliente elige Tarjeta y confirma checkout | `pending` | `pending_payment` |
| Pasarela confirma cobro exitoso (webhook) | `completed` | `paid` |
| Pasarela notifica fallo o rechazo | `failed` | `canceled` |
| Tiempo de reserva de stock expira (15 min) | `expired` | `canceled` |
| Cliente sube comprobante manual | `pending` (sin cambio) | `validating` |
| Admin aprueba comprobante manual | `completed` | `approved` |
| Admin rechaza comprobante manual | `failed` | `pending_payment` |

---

## 4. Referencias y Dependencias
*   [01-business/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/01-business/README.md)
*   [11-decisions/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/11-decisions/README.md)
*   [02-requirements/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/02-requirements/README.md)
*   [05-database/02-schema-definition.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/02-schema-definition.md)
