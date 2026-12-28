# Documento: Definición del Esquema Relacional

> **Alineación vigente:** No existe tabla `customers` en las migraciones actuales; el vínculo con `users` se guarda en `orders.user_id` nullable. Las tablas `payments`, `payment_transactions`, `payment_receipts` y `webhook_logs` ya existen en la migración `2026_07_23_000001_create_payments_table.php`. `payment_receipts` no incluye columnas `reviewed_by` ni `reviewed_at` en el esquema actual. **Datafast POS físico** queda fuera del alcance web.

## 1. Objetivos del Documento
Especificar la definición física de las tablas de la base de datos MySQL, sus atributos, restricciones relacionales e índices actuales en `database/migrations/`.

> **Fuente de verdad de estados**: Los valores de los ENUMs de esta sección corresponden a las migraciones reales. Todos los documentos del SPEC deben referenciar estos valores exactos.

---

## 2. Definición de Tablas (Migraciones Actuales)

### Tabla: `users`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `name` VARCHAR(255) NOT NULL
*   `email` VARCHAR(255) UNIQUE NOT NULL — **ÍNDICE ÚNICO**
*   `password` VARCHAR(255) NOT NULL (Hash bcrypt)
*   `role` (añadido en `2026_07_20_000000_add_role_and_is_active_to_users_table.php`)
*   `is_active` BOOLEAN
*   `email_verified_at` TIMESTAMP NULL
*   `remember_token` VARCHAR(100) NULL
*   `created_at` TIMESTAMP
*   `updated_at` TIMESTAMP

### Tabla: `categories`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `name` VARCHAR(255) UNIQUE NOT NULL — **ÍNDICE ÚNICO**
*   `slug` VARCHAR(255) UNIQUE NOT NULL — **ÍNDICE ÚNICO**
*   `description` TEXT NULL
*   `image` VARCHAR(255) NULL
*   `icon` VARCHAR(255) NULL
*   `parent_id` BIGINT UNSIGNED NULL (`foreignId` nullable) FOREIGN KEY REFERENCES `categories(id)` ON DELETE RESTRICT
*   `display_order` INT UNSIGNED NOT NULL DEFAULT 0
*   `is_active` BOOLEAN NOT NULL DEFAULT TRUE
*   `created_at` TIMESTAMP
*   `updated_at` TIMESTAMP
*   **ÍNDICE**: `INDEX idx_categories_parent_id (parent_id)`
*   **RESTRICCIÓN**: `CHECK (parent_id IS NULL OR parent_id <> id)`

Una categoría con `parent_id = NULL` es principal. La autorrelación permite múltiples niveles mediante una categoría padre y múltiples subcategorías. La aplicación debe impedir ciclos jerárquicos, excluir categorías inactivas del sitio público y ordenar las categorías públicas por `display_order` ascendente y luego por `name` ascendente. No se permite eliminar una categoría con subcategorías o productos asociados; las llaves foráneas usan `ON DELETE RESTRICT` como respaldo de integridad.

### Tabla: `products`
*   `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `category_id` BIGINT UNSIGNED NOT NULL FOREIGN KEY REFERENCES `categories(id)` ON DELETE RESTRICT
*   `name` VARCHAR(255) NOT NULL
*   `slug` VARCHAR(255) UNIQUE NOT NULL — **ÍNDICE ÚNICO**
*   `sku` VARCHAR(50) UNIQUE NOT NULL — **ÍNDICE ÚNICO**
*   `description` TEXT NULL
*   `price` DECIMAL(10,2) NOT NULL
*   `image` VARCHAR(255) NULL
*   `is_active` BOOLEAN NOT NULL DEFAULT TRUE
*   `created_at` TIMESTAMP
*   `updated_at` TIMESTAMP
*   `deleted_at` TIMESTAMP NULL (Soft Deletes)
*   **ÍNDICE**: `INDEX idx_products_category_id (category_id)`
*   **ÍNDICE**: `INDEX idx_products_is_active (is_active)`

#### Contrato del identificador público de producto

`products.slug` se utiliza exclusivamente como identificador público persistente y clave de resolución de rutas de Product. No sustituye la clave primaria `id`, no sustituye `sku` y no contiene información sensible. Ni `products.id` ni `products.sku` se exponen en las URLs públicas.

El slug se genera en el servidor al crear el producto a partir de `name`: se eliminan espacios iniciales y finales, se normaliza a minúsculas, se utilizan caracteres compatibles con URLs y las palabras se separan mediante guiones. No puede contener barras, query strings ni fragmentos. Por ejemplo, `Aceite Castrol GTX 20W-50` genera `aceite-castrol-gtx-20w-50`. El alta administrativa no acepta un slug enviado libremente por el formulario.

La unicidad se resuelve conservando el slug base para el primer producto y agregando un sufijo numérico incremental cuando exista una colisión: `aceite-castrol`, `aceite-castrol-2`, `aceite-castrol-3`. La comprobación incluye productos activos, inactivos y eliminados lógicamente; los slugs de productos soft-deleted no se reutilizan automáticamente. La restricción `UNIQUE` de la base de datos constituye la protección final.

El slug es estable: se genera al crear el producto y un cambio posterior de `name` no lo modifica automáticamente. FT-003.4 no incorpora una interfaz administrativa para editarlo. Cualquier edición manual futura, redirección o historial de slugs requerirá un contrato específico posterior.

La migración de transición `database/migrations/2026_07_22_000004_add_slug_to_products_table.php` **ya está implementada**: añade `slug` como `VARCHAR(255)` nullable, procesa todos los registros existentes mediante `DB::table('products')` (incluyendo soft-deleted, ordenados por `id`) resolviendo colisiones con sufijos numéricos (`-2`, `-3`, ...), y finalmente aplica `NOT NULL` y la restricción `UNIQUE`. No modifica `id`, `sku`, `name`, inventario, imágenes, relaciones ni marcas de eliminación lógica.

### Tabla: `inventories`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `product_id` INT UNSIGNED NOT NULL UNIQUE FOREIGN KEY REFERENCES `products(id)` ON DELETE RESTRICT — relación 1:1 con `products`
*   `stock` INT UNSIGNED NOT NULL DEFAULT 0 (Stock físico)
*   `reserved_stock` INT UNSIGNED NOT NULL DEFAULT 0 (Stock bloqueado temporalmente por transacciones en curso)
*   `min_stock` INT UNSIGNED NOT NULL DEFAULT 0 (Umbral de alerta para el administrador)
*   `updated_at` TIMESTAMP NULL

> **Nota**: `stock` = existencias físicas reales; `reserved_stock` = cantidad bloqueada para pedidos con pago en curso. El stock "disponible para venta" se calcula como `stock - reserved_stock`.

### Tabla: `inventory_movements`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `inventory_id` BIGINT UNSIGNED NOT NULL FOREIGN KEY REFERENCES `inventories(id)` ON DELETE RESTRICT
*   `type` VARCHAR(30) NOT NULL
*   `stock_delta` INT NOT NULL DEFAULT 0
*   `reserved_delta` INT NOT NULL DEFAULT 0
*   `stock_before` INT UNSIGNED NOT NULL
*   `stock_after` INT UNSIGNED NOT NULL
*   `reserved_before` INT UNSIGNED NOT NULL
*   `reserved_after` INT UNSIGNED NOT NULL
*   `reason` VARCHAR(255) NULL
*   `created_by` BIGINT UNSIGNED NULL FOREIGN KEY REFERENCES `users(id)` ON DELETE SET NULL
*   `reference_type` VARCHAR(100) NULL
*   `reference_id` BIGINT UNSIGNED NULL
*   `idempotency_key` VARCHAR(100) NULL UNIQUE
*   `created_at` TIMESTAMP NULL

### Tabla: `orders`
*(Migraciones `2026_07_22_000005_create_orders_table.php` y `2026_07_24_000001_add_datafast_trusted_fields_to_orders.php`)*
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `user_id` BIGINT UNSIGNED NULL FOREIGN KEY REFERENCES `users(id)` ON DELETE SET NULL (Vínculo opcional para cliente invitado)
*   `reference` VARCHAR(26) UNIQUE NOT NULL — **ÍNDICE ÚNICO**
*   `checkout_idempotency_key` VARCHAR(100) UNIQUE NOT NULL — **ÍNDICE ÚNICO**
*   `customer_name` VARCHAR(255) NOT NULL
*   `customer_email` VARCHAR(255) NOT NULL
*   `customer_phone` VARCHAR(20) NOT NULL
*   `customer_identification` VARCHAR(30) NULL (Cédula o RUC)
*   `delivery_method` VARCHAR(30) NOT NULL
*   `province` VARCHAR(255) NULL
*   `city` VARCHAR(255) NULL
*   `address` VARCHAR(255) NULL
*   `billing_province` VARCHAR(255) NULL
*   `billing_city` VARCHAR(255) NULL
*   `billing_address` VARCHAR(255) NULL
*   `delivery_reference` VARCHAR(255) NULL
*   `notes` TEXT NULL
*   `subtotal` DECIMAL(10,2) NOT NULL
*   `shipping_cost` DECIMAL(10,2) NOT NULL DEFAULT 0.00
*   `tax_base_zero` DECIMAL(10,2) NULL
*   `tax_base_taxable` DECIMAL(10,2) NULL
*   `tax_amount` DECIMAL(10,2) NULL
*   `total` DECIMAL(10,2) NOT NULL
*   `status` ENUM('pending_payment', 'paid', 'validating', 'approved', 'preparing', 'shipped', 'delivered', 'canceled') NOT NULL DEFAULT 'pending_payment'
*   `created_at` TIMESTAMP NULL
*   `updated_at` TIMESTAMP NULL
*   **ÍNDICE**: `INDEX orders_status_index (status)`
*   **ÍNDICE**: `INDEX orders_customer_email_index (customer_email)`
*   **ÍNDICE**: `INDEX orders_user_id_index (user_id)`

### Tabla: `order_items`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `order_id` BIGINT UNSIGNED NOT NULL FOREIGN KEY REFERENCES `orders(id)` ON DELETE CASCADE
*   `product_id` INT UNSIGNED NULL FOREIGN KEY REFERENCES `products(id)` ON DELETE SET NULL
*   `product_name` VARCHAR(255) NOT NULL (Snapshot del nombre al momento de la compra)
*   `product_sku` VARCHAR(50) NOT NULL (Snapshot del SKU al momento de la compra)
*   `quantity` INT UNSIGNED NOT NULL
*   `unit_price` DECIMAL(10,2) NOT NULL (Snapshot del precio al momento de la compra)
*   `subtotal` DECIMAL(10,2) NOT NULL (`quantity × unit_price`)
*   **ÍNDICE**: `INDEX order_items_order_id_index (order_id)`

### Tabla: `payments`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `order_id` BIGINT UNSIGNED NOT NULL FOREIGN KEY REFERENCES `orders(id)` ON DELETE RESTRICT
*   `gateway` VARCHAR(50) NOT NULL — valores soportados en código: `'manual'`, `'deuna'`, `'datafast'`
*   `payment_method` VARCHAR(30) NOT NULL — valores soportados: `'transfer'`, `'deuna'`, `'card'` (Datafast Dataweb futuro/deshabilitado)
*   `amount` DECIMAL(10,2) NOT NULL
*   `currency` VARCHAR(3) NOT NULL DEFAULT 'USD'
*   `status` ENUM('pending', 'processing', 'completed', 'failed', 'expired', 'refunded') NOT NULL DEFAULT 'pending'
*   `transaction_id` VARCHAR(255) NULL (ID o referencia interna/externa de la transacción de pasarela, p. ej. referencia Datafast o ID devuelto por API; **no** almacena la referencia digitada por el cliente en comprobantes manuales, la cual pertenece a `payment_receipts.transaction_reference`)
*   `gateway_response_code` VARCHAR(50) NULL (Código de respuesta de la pasarela)
*   `created_at` TIMESTAMP NULL
*   `updated_at` TIMESTAMP NULL
*   **ÍNDICE**: `INDEX payments_order_id_index (order_id)`
*   **ÍNDICE**: `INDEX payments_status_index (status)`
*   **ÍNDICE**: `INDEX payments_transaction_id_index (transaction_id)`

> **Cardinalidad**: Un `order` puede tener múltiples `payments` (reintentos). Solo un `payment` por `order` debe llegar a `status = completed`. Para **Deuna QR manual**, `gateway = 'manual'` y `payment_method = 'deuna'`. `gateway = 'deuna'` se reserva para la integración API independiente (deshabilitada).

### Tabla: `payment_transactions`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `payment_id` BIGINT UNSIGNED NOT NULL FOREIGN KEY REFERENCES `payments(id)` ON DELETE CASCADE
*   `event_type` ENUM('request', 'response', 'webhook_received', 'callback_received', 'error') NOT NULL
*   `payload` JSON NOT NULL (Payload sanitizado con claves sensibles redactadas para auditoría)
*   `created_at` TIMESTAMP NULL (Solo inserción, inmutable)
*   **ÍNDICE**: `INDEX payment_transactions_payment_id_index (payment_id)`

### Tabla: `payment_receipts`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `order_id` BIGINT UNSIGNED NOT NULL FOREIGN KEY REFERENCES `orders(id)` ON DELETE CASCADE
*   `payment_id` BIGINT UNSIGNED NULL FOREIGN KEY REFERENCES `payments(id)` ON DELETE SET NULL
*   `file_path` VARCHAR(500) NOT NULL (Ruta relativa en `storage/app/comprobantes/`, disco privado `local`)
*   `original_filename` VARCHAR(255) NULL (Nombre original del archivo para referencia del admin)
*   `payment_method` ENUM('transfer', 'deuna') NOT NULL
*   `transaction_reference` VARCHAR(100) NULL (Referencia o número de comprobante ingresado por el cliente)
*   `rejection_reason` TEXT NULL (Motivo de rechazo si el admin rechaza el comprobante)
*   `uploaded_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
*   **ÍNDICE**: `INDEX payment_receipts_order_id_index (order_id)`
*   **ÍNDICE**: `INDEX payment_receipts_payment_id_index (payment_id)`

> **Alcance y cardinalidad:** `payment_receipts` almacena comprobantes de archivo para transferencia bancaria y Deuna QR manual. A nivel de esquema BD, tanto `order_id` como `payment_id` poseen índices **no únicos** (permiten múltiples registros); la aplicación mantiene un comprobante activo por pedido mediante `ReceiptUploadService::store()` (`updateOrCreate` por `order_id`). **Datafast POS físico** está fuera del alcance del sistema web y no registra pagos ni referencias en BD.

### Tabla: `webhook_logs`
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `gateway` VARCHAR(50) NOT NULL
*   `event_type` VARCHAR(100) NULL
*   `event_id` VARCHAR(255) UNIQUE NOT NULL — **ÍNDICE ÚNICO** (ID único del evento para garantizar idempotencia)
*   `payload` JSON NOT NULL (Payload sanitizado del webhook recibido)
*   `signature_verified` BOOLEAN NOT NULL DEFAULT FALSE
*   `processed` BOOLEAN NOT NULL DEFAULT FALSE
*   `processing_error` TEXT NULL
*   `created_at` TIMESTAMP NULL
*   **ÍNDICE**: `INDEX webhook_logs_gateway_index (gateway)`
*   **ÍNDICE**: `INDEX webhook_logs_processed_index (processed)`

---

## 3. Tablas Planificadas para EP-009 (migración pendiente)

### Tabla: `order_status_histories`
*(Pendiente de crear mediante nueva migración en EP-009; no modificar migraciones históricas)*
*   `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY
*   `order_id` BIGINT UNSIGNED NOT NULL FOREIGN KEY REFERENCES `orders(id)` ON DELETE CASCADE
*   `from_status` VARCHAR(30) NULL (Estado previo del pedido; `NULL` únicamente si se registra el evento inicial de creación)
*   `to_status` VARCHAR(30) NOT NULL (Nuevo estado del pedido: valores de `orders.status`)
*   `changed_by` BIGINT UNSIGNED NULL FOREIGN KEY REFERENCES `users(id)` ON DELETE SET NULL (Usuario responsable del cambio; `NULL` para transiciones automáticas del sistema)
*   `reason` TEXT NULL (Motivo u observación del cambio; obligatorio al cancelar desde administración)
*   `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP (Solo inserción, inmutable; sin `updated_at`)
*   **ÍNDICE**: `INDEX idx_order_status_histories_order_created (order_id, created_at)`
*   **ÍNDICE**: `INDEX idx_order_status_histories_changed_by (changed_by)`

> **Configuración Eloquent planificada (`OrderStatusHistory`):** tabla de solo inserción sin `updated_at`, por lo que el modelo deberá definir `public const UPDATED_AT = null;` (conservando `created_at` obligatorio) y no exponer operaciones de actualización ni eliminación. El registro histórico será compartido por todos los flujos que modifican `orders.status`.

---

## 4. Tablas Conceptuales / Futuras (sin migración actual)

No existen migraciones ni modelos en el repositorio actual para las siguientes tablas; se conservan únicamente como referencia de diseño futuro:

*   `promotions` (cupones de descuento)
*   `settings` (configuración editable desde administración)

---

## 5. Referencias y Dependencias
*   [05-database/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/README.md)
*   [05-database/01-entity-relationship.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/01-entity-relationship.md)
*   [05-database/03-data-dictionary.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/03-data-dictionary.md)
*   [01-business/01-business-rules.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/01-business/01-business-rules.md)
