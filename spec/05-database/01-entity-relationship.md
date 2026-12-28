# Documento: Modelo Entidad-Relación

> **Alineación vigente:** No existe tabla `customers` en las migraciones actuales; el vínculo con `users` se almacena como `orders.user_id` nullable para soportar checkout invitado. Las tablas `payments`, `payment_transactions`, `payment_receipts` y `webhook_logs` ya existen en el esquema migrado (`2026_07_23_000001_create_payments_table.php`). `PROMOTIONS` y `SETTINGS` permanecen como entidades conceptuales/futuras sin migración actual.

## 1. Objetivos del Documento
Definir gráficamente las entidades principales del sistema y sus relaciones para soportar los procesos operativos de la tienda virtual.

> Los estados documentados en este diagrama reflejan el esquema real migrado. Toda la documentación debe referenciar estos valores exactos.

---

## 2. Diagrama Entidad-Relación (Conceptual y Actual)

```mermaid
erDiagram
    USERS ||--o{ ORDERS : "realiza (opcional)"
    CATEGORIES o|--o{ CATEGORIES : "padre de"
    CATEGORIES ||--o{ PRODUCTS : "contiene"
    PRODUCTS ||--o| INVENTORIES : "tiene (0..1 BD / 1:1 app)"
    PRODUCTS o|--o{ ORDER_ITEMS : "incluye (nullable)"
    ORDERS ||--o{ ORDER_ITEMS : "posee (0..N BD / 1..N checkout)"
    ORDERS ||--o{ PAYMENTS : "genera"
    ORDERS ||--o{ PAYMENT_RECEIPTS : "tiene (BD sin UNIQUE)"
    PAYMENTS ||--o{ PAYMENT_TRANSACTIONS : "registra"
    PAYMENTS o|--o{ PAYMENT_RECEIPTS : "vinculado (nullable, sin UNIQUE)"
    USERS o|--o{ INVENTORY_MOVEMENTS : "registra (nullable)"
    INVENTORIES ||--o{ INVENTORY_MOVEMENTS : "posee"
    ORDERS ||--o{ ORDER_STATUS_HISTORIES : "registra transiciones (EP-009)"
    USERS o|--o{ ORDER_STATUS_HISTORIES : "cambia estado (nullable, EP-009)"

    USERS {
        bigint id PK
        string name
        string email UK
        string password
        string role
        boolean is_active
        timestamp created_at
    }
    CATEGORIES {
        bigint id PK
        string name UK
        string slug UK
        text description "nullable"
        string image "nullable"
        string icon "nullable"
        bigint parent_id FK "nullable"
        int display_order "unsigned default 0"
        boolean is_active "default true"
        timestamp created_at
        timestamp updated_at
    }
    PRODUCTS {
        int id PK
        bigint category_id FK
        string name
        string slug UK
        string sku UK
        decimal price
        boolean is_active
        timestamp deleted_at "nullable"
    }
    INVENTORIES {
        bigint id PK
        int product_id FK_UK
        int stock
        int reserved_stock
        int min_stock
        timestamp updated_at "nullable"
    }
    INVENTORY_MOVEMENTS {
        bigint id PK
        bigint inventory_id FK
        string type
        int stock_delta
        int reserved_delta
        int stock_before
        int stock_after
        int reserved_before
        int reserved_after
        bigint created_by FK "nullable"
        string idempotency_key UK "nullable"
        timestamp created_at "nullable"
    }
    ORDERS {
        bigint id PK
        bigint user_id FK "nullable"
        string reference UK
        string checkout_idempotency_key UK
        string customer_name
        string customer_email
        string customer_phone
        string customer_identification "nullable"
        string delivery_method
        decimal subtotal
        decimal shipping_cost
        decimal tax_base_zero "nullable"
        decimal tax_base_taxable "nullable"
        decimal tax_amount "nullable"
        decimal total
        string status "pending_payment | paid | validating | approved | preparing | shipped | delivered | canceled"
    }
    ORDER_ITEMS {
        bigint id PK
        bigint order_id FK
        int product_id FK "nullable"
        string product_name "snapshot"
        string product_sku "snapshot"
        decimal unit_price "snapshot"
        int quantity
        decimal subtotal
    }
    PAYMENTS {
        bigint id PK
        bigint order_id FK
        string gateway "manual | deuna | datafast"
        string payment_method "card | transfer | deuna"
        decimal amount
        string currency
        string status "pending | processing | completed | failed | expired | refunded"
        string transaction_id "nullable"
        string gateway_response_code "nullable"
    }
    PAYMENT_TRANSACTIONS {
        bigint id PK
        bigint payment_id FK
        string event_type "request | response | webhook_received | callback_received | error"
        json payload "sanitizado"
        timestamp created_at "nullable"
    }
    PAYMENT_RECEIPTS {
        bigint id PK
        bigint order_id FK
        bigint payment_id FK "nullable"
        string file_path
        string original_filename "nullable"
        string payment_method "transfer | deuna"
        string transaction_reference "nullable"
        string rejection_reason "nullable"
        timestamp uploaded_at
    }
    WEBHOOK_LOGS {
        bigint id PK
        string gateway
        string event_type "nullable"
        string event_id UK
        json payload "sanitizado"
        boolean signature_verified
        boolean processed
        string processing_error "nullable"
        timestamp created_at "nullable"
    }
    ORDER_STATUS_HISTORIES {
        bigint id PK
        bigint order_id FK
        string from_status "nullable"
        string to_status
        bigint changed_by FK "nullable"
        text reason "nullable"
        timestamp created_at "not null"
    }
```

> **Entidades planificadas para EP-009 (migración pendiente):** `ORDER_STATUS_HISTORIES` todavía no existe en `database/migrations/`; se incorporará mediante una nueva migración en EP-009 para auditar cada transición operativa de `orders.status`.
>
> **Entidades conceptuales/futuras (sin migración actual):** `PROMOTIONS` y `SETTINGS` no existen en `database/migrations/` actualmente. Se conservan como referencia de diseño futuro y no se deben asumir como tablas disponibles hasta crear sus migraciones.

---

## 3. Notas de Cardinalidad e Integridad

| Relación | Cardinalidad | Nota |
| :--- | :--- | :--- |
| `USERS` → `ORDERS` | 0..N | El usuario es opcional; un cliente invitado tiene `user_id = NULL`. |
| `CATEGORIES` → `CATEGORIES` | 0..N | Una categoría puede tener cero o una categoría padre y múltiples subcategorías. La autorrelación admite múltiples niveles; la aplicación impide autorreferencias y ciclos. |
| `CATEGORIES` → `PRODUCTS` | 0..N | Una categoría puede contener múltiples productos. La eliminación se restringe mientras existan productos asociados. |
| `PRODUCTS` → `INVENTORIES` | 0..1 (BD) / 1:1 (app) | La migración define `UNIQUE` y FK (`ON DELETE RESTRICT`) en `inventories.product_id`, por lo que la BD garantiza **como máximo un** inventario por producto (`0..1`), pero no obliga a que exista. La aplicación crea el inventario automáticamente para cada producto creado vía Eloquent mediante `ProductObserver::created()` (registrado en `AppServiceProvider`). |
| `INVENTORIES` → `INVENTORY_MOVEMENTS` | 0..N | Movimientos inmutables de saldo físico y reservado (`ON DELETE RESTRICT`). |
| `PRODUCTS` → `ORDER_ITEMS` | 0..1 a 0..N | `order_items.product_id` es nullable (`ON DELETE SET NULL`), por lo que un ítem puede no referenciar un producto vigente. |
| `USERS` → `INVENTORY_MOVEMENTS` | 0..1 a 0..N | `inventory_movements.created_by` es nullable (`ON DELETE SET NULL`), permitiendo movimientos sin usuario asociado (ej. procesos del sistema). |
| `ORDERS` → `PAYMENTS` | 0..N (BD) | Un pedido puede existir antes de inicializar un pago (p. ej., recién creado en checkout con `status = pending_payment`) y también puede registrar múltiples intentos de pago (reintentos). Solo uno debe llegar a `status = completed`. |
| `PAYMENTS` → `PAYMENT_RECEIPTS` | 0..1 a 0..N (BD) | `payment_receipts.payment_id` es nullable (`ON DELETE SET NULL`) y tiene índice **no único** (permite múltiples filas). En aplicación, `Payment::receipt()` usa relación `HasOne`. |
| `ORDERS` → `PAYMENT_RECEIPTS` | 0..N (BD) | La migración define índice **no único** en `order_id` (permite múltiples filas). En aplicación, `Order::receipt()` usa `HasOne` y `ReceiptUploadService::store()` usa `updateOrCreate(['order_id' => $order->id], ...)`. |
| `ORDERS` → `ORDER_ITEMS` | 0..N (BD) / 1..N (checkout) | La migración no impone en BD un mínimo de ítems por pedido (`0..N`). En el flujo de aplicación, `CheckoutService::placeOrder()` valida que el carrito no esté vacío y crea los ítems dentro de una transacción (`1..N`). Los ítems son snapshots de producto/precio. |
| `ORDERS` → `ORDER_STATUS_HISTORIES` | 0..N (EP-009) | Tabla planificada (inmutable, solo inserción, sin `updated_at`). Registra `from_status`, `to_status`, `changed_by` (nullable, `ON DELETE SET NULL`), `reason` y `created_at` obligatorio en cada cambio de `orders.status` de cualquier flujo (checkout, EP-005, pasarelas y EP-009). |
| `USERS` → `ORDER_STATUS_HISTORIES` | 0..1 a 0..N (EP-009) | `changed_by` es nullable (`ON DELETE SET NULL`) para admitir transiciones automáticas del sistema (ej. webhooks o jobs) y preservar historial si se elimina el usuario. |
| `WEBHOOK_LOGS` | independiente | No tiene FK a `PAYMENTS` por diseño: el log es previo a la verificación y puede fallar antes de resolverse. |

La eliminación de una categoría se restringe cuando tiene subcategorías o productos asociados. Las categorías inactivas se excluyen del sitio público y las categorías públicas se ordenan por `display_order` y luego por `name`.

---

## 4. Referencias y Dependencias
*   [05-database/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/README.md)
*   [05-database/02-schema-definition.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/02-schema-definition.md)
*   [01-business/01-business-rules.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/01-business/01-business-rules.md)
