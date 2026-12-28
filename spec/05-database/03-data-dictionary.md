# Documento: Diccionario de Datos

> **Alineación vigente:** No existe tabla `customers` en las migraciones actuales; la cuenta de cliente es opcional mediante `orders.user_id` nullable. Las tablas `payments`, `payment_transactions`, `payment_receipts` y `webhook_logs` ya existen en `database/migrations/2026_07_23_000001_create_payments_table.php`. **Datafast POS físico** queda fuera del alcance web.

## 1. Objetivos del Documento
Describir detalladamente el propósito, tipo y restricciones de cada columna de las tablas clave de la base de datos para proveer una referencia inequívoca basada en las migraciones reales.

## 2. Diccionario de Datos de Tablas Clave

### Tabla: `categories`
| Campo | Tipo | Nulo | Llave | Predeterminado | Descripción |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `id` | BIGINT UNSIGNED | NO | PK | | Identificador único autoincremental de la categoría |
| `name` | VARCHAR(255) | NO | UNI | | Nombre único de la categoría |
| `slug` | VARCHAR(255) | NO | UNI | | Identificador único legible para URLs |
| `description` | TEXT | SI | | NULL | Descripción opcional de la categoría |
| `image` | VARCHAR(255) | SI | | NULL | Ruta opcional de la imagen asociada |
| `icon` | VARCHAR(255) | SI | | NULL | Referencia opcional del icono asociado |
| `parent_id` | BIGINT UNSIGNED | SI | FK | NULL | Categoría padre; `NULL` identifica una categoría principal |
| `display_order` | INT UNSIGNED | NO | | 0 | Orden de presentación ascendente |
| `is_active` | BOOLEAN | NO | | true | Determina si la categoría puede mostrarse en el sitio público |
| `created_at` | TIMESTAMP | SI | | NULL | Fecha de creación |
| `updated_at` | TIMESTAMP | SI | | NULL | Fecha de última actualización |

`parent_id` referencia `categories.id` con eliminación restringida y permite jerarquías de múltiples niveles. No puede coincidir con el propio `id`; la aplicación debe impedir ciclos. Una categoría no puede eliminarse mientras tenga subcategorías o productos asociados. Las consultas públicas incluyen únicamente categorías activas y se ordenan por `display_order` y después por `name`.

### Tabla: `orders`
| Campo | Tipo | Nulo | Llave | Predeterminado | Descripción |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `id` | BIGINT UNSIGNED | NO | PK | | Identificador único autoincremental de la orden |
| `user_id` | BIGINT UNSIGNED | SI | FK | NULL | ID del usuario si existe cuenta, `NULL` si es invitado |
| `reference` | VARCHAR(26) | NO | UNI | | Identificador público único del pedido (ULID) |
| `checkout_idempotency_key` | VARCHAR(100) | NO | UNI | | Clave de idempotencia del checkout |
| `customer_name` | VARCHAR(255) | NO | | | Nombre completo ingresado en el checkout |
| `customer_email` | VARCHAR(255) | NO | | | Correo electrónico para confirmaciones |
| `customer_phone` | VARCHAR(20) | NO | | | Teléfono de contacto |
| `customer_identification` | VARCHAR(30) | SI | | NULL | Cédula o RUC del cliente para facturación |
| `delivery_method` | VARCHAR(30) | NO | | | Modalidad de entrega (`store_pickup`, `home_delivery`) |
| `province` | VARCHAR(255) | SI | | NULL | Provincia de entrega |
| `city` | VARCHAR(255) | SI | | NULL | Ciudad de entrega |
| `address` | VARCHAR(255) | SI | | NULL | Dirección de entrega |
| `billing_province` | VARCHAR(255) | SI | | NULL | Provincia de facturación |
| `billing_city` | VARCHAR(255) | SI | | NULL | Ciudad de facturación |
| `billing_address` | VARCHAR(255) | SI | | NULL | Dirección de facturación |
| `delivery_reference` | VARCHAR(255) | SI | | NULL | Referencia adicional de entrega |
| `notes` | TEXT | SI | | NULL | Observaciones o notas del pedido |
| `subtotal` | DECIMAL(10,2) | NO | | | Subtotal del pedido |
| `shipping_cost` | DECIMAL(10,2) | NO | | 0.00 | Costo de envío |
| `tax_base_zero` | DECIMAL(10,2) | SI | | NULL | Base imponible tarifa 0% (snapshot fiscal) |
| `tax_base_taxable` | DECIMAL(10,2) | SI | | NULL | Base imponible gravada (snapshot fiscal) |
| `tax_amount` | DECIMAL(10,2) | SI | | NULL | Monto de IVA (snapshot fiscal) |
| `total` | DECIMAL(10,2) | NO | | | Importe total del pedido |
| `status` | ENUM | NO | | `'pending_payment'` | `'pending_payment'`, `'paid'`, `'validating'`, `'approved'`, `'preparing'`, `'shipped'`, `'delivered'`, `'canceled'` |
| `created_at` | TIMESTAMP | SI | | NULL | Fecha de creación del pedido |
| `updated_at` | TIMESTAMP | SI | | NULL | Fecha de última actualización del pedido |

### Tabla: `payments` (Registro General de Intentos de Cobro)
| Campo | Tipo | Nulo | Llave | Predeterminado | Descripción |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `id` | BIGINT UNSIGNED | NO | PK | | Identificador único autoincremental del intento de pago |
| `order_id` | BIGINT UNSIGNED | NO | FK | | Asociación directa al pedido (`ON DELETE RESTRICT`) |
| `gateway` | VARCHAR(50) | NO | | | Adaptador en código: `'manual'` (transferencia y Deuna QR manual), `'deuna'` (API independiente, deshabilitada), `'datafast'` (Dataweb futuro/deshabilitado) |
| `payment_method` | VARCHAR(30) | NO | | | Método: `'transfer'` (transferencia), `'deuna'` (QR manual o API), `'card'` (Dataweb futuro/deshabilitado) |
| `amount` | DECIMAL(10,2) | NO | | | Importe total tomado desde el pedido en BD |
| `currency` | VARCHAR(3) | NO | | `'USD'` | Moneda del pago |
| `status` | ENUM | NO | | `'pending'` | `'pending'`, `'processing'`, `'completed'`, `'failed'`, `'expired'`, `'refunded'` |
| `transaction_id` | VARCHAR(255) | SI | IDX | NULL | ID o referencia interna/externa de la transacción de pasarela (índice no único). No corresponde a la referencia manual del comprobante (`payment_receipts.transaction_reference`). |
| `gateway_response_code` | VARCHAR(50) | SI | | NULL | Código de respuesta de la pasarela |
| `created_at` | TIMESTAMP | SI | | NULL | Fecha de creación del intento de pago |
| `updated_at` | TIMESTAMP | SI | | NULL | Fecha de actualización del estado de pago |

### Tabla: `payment_transactions` (Historial y Auditoría)
| Campo | Tipo | Nulo | Llave | Predeterminado | Descripción |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `id` | BIGINT UNSIGNED | NO | PK | | ID autoincremental de log de transacción |
| `payment_id` | BIGINT UNSIGNED | NO | FK | | Vínculo al registro general de pago (`ON DELETE CASCADE`) |
| `event_type` | ENUM | NO | | | `'request'`, `'response'`, `'webhook_received'`, `'callback_received'`, `'error'` |
| `payload` | JSON | NO | | | Datos **sanitizados** del evento (claves sensibles redactadas antes de guardar) |
| `created_at` | TIMESTAMP | SI | | NULL | Estampa de tiempo del registro de log |

### Tabla: `payment_receipts` (Comprobantes de Pago Manual)
| Campo | Tipo | Nulo | Llave | Predeterminado | Descripción |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `id` | BIGINT UNSIGNED | NO | PK | | Identificador único autoincremental |
| `order_id` | BIGINT UNSIGNED | NO | FK | | Pedido asociado (`ON DELETE CASCADE`) |
| `payment_id` | BIGINT UNSIGNED | SI | FK | NULL | Pago manual asociado (`ON DELETE SET NULL`) |
| `file_path` | VARCHAR(500) | NO | | | Ruta relativa en disco privado `local` (`comprobantes/...`) |
| `original_filename` | VARCHAR(255) | SI | | NULL | Nombre original del archivo para referencia administrativa |
| `payment_method` | ENUM | NO | | | `'transfer'` o `'deuna'` (QR manual) |
| `transaction_reference` | VARCHAR(100) | SI | | NULL | Número/referencia del comprobante introducido por el cliente en pagos manuales (distinto de `payments.transaction_id`) |
| `rejection_reason` | TEXT | SI | | NULL | Motivo registrado cuando el administrador rechaza el comprobante |
| `uploaded_at` | TIMESTAMP | NO | | `CURRENT_TIMESTAMP` | Fecha y hora de carga del comprobante |

### Tabla: `webhook_logs` (Idempotencia y Trazabilidad)
| Campo | Tipo | Nulo | Llave | Predeterminado | Descripción |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `id` | BIGINT UNSIGNED | NO | PK | | ID autoincremental del log de webhook |
| `gateway` | VARCHAR(50) | NO | IDX | | Pasarela emisora del webhook (ej. `'deuna'`) |
| `event_type` | VARCHAR(100) | SI | | NULL | Tipo de evento informado por el proveedor |
| `event_id` | VARCHAR(255) | NO | UNI | | Identificador único del evento para idempotencia |
| `payload` | JSON | NO | | | Payload **sanitizado** recibido en formato JSON |
| `signature_verified` | BOOLEAN | NO | | `false` | Indica si superó la validación de firma |
| `processed` | BOOLEAN | NO | IDX | `false` | Bandera que indica si el evento ya fue aplicado |
| `processing_error` | TEXT | SI | | NULL | Detalle de error si falló el procesamiento |
| `created_at` | TIMESTAMP | SI | | NULL | Fecha de recepción de la petición |

### Tabla: `order_status_histories` *(EP-009 — migración pendiente)*
| Campo | Tipo | Nulo | Llave | Predeterminado | Descripción |
| :--- | :--- | :--- | :--- | :--- | :--- |
| `id` | BIGINT UNSIGNED | NO | PK | | Identificador único autoincremental del registro de historial |
| `order_id` | BIGINT UNSIGNED | NO | FK | | Pedido asociado (`ON DELETE CASCADE`) |
| `from_status` | VARCHAR(30) | SI | | NULL | Estado anterior del pedido |
| `to_status` | VARCHAR(30) | NO | | | Nuevo estado aplicado al pedido |
| `changed_by` | BIGINT UNSIGNED | SI | FK | NULL | Usuario que realizó la transición (`ON DELETE SET NULL`; `NULL` en eventos automáticos) |
| `reason` | TEXT | SI | | NULL | Motivo u observación (obligatorio en cancelación administrativa) |
| `created_at` | TIMESTAMP | NO | | `CURRENT_TIMESTAMP` | Fecha y hora exacta de la transición (obligatorio; tabla de solo inserción sin `updated_at`) |

## 3. Referencias y Dependencias
*   [05-database/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/README.md)
*   [05-database/02-schema-definition.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/02-schema-definition.md)
