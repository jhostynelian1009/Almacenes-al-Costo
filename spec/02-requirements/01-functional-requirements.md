# Documento: Requerimientos Funcionales

> **Alineación vigente:** el MVP exige checkout invitado, transferencia bancaria activa (con comprobante y revisión administrativa) y soporte opcional para **Deuna QR manual** (únicamente cuando exista un QR oficial válido, independiente de las credenciales de la API). **Datafast POS físico** queda fuera del alcance del sistema web. **Deuna API** y **Datafast Dataweb** conservan infraestructura preparada pero permanecen deshabilitados hasta disponer de contratación, credenciales, sandbox y validación externa.

## 1. Objetivos del Documento
Especificar formalmente el listado de requerimientos funcionales requeridos para el desarrollo de los módulos de Cliente y Administrador.

## 2. Requerimientos de Módulos del Cliente (RFC)
*   **RFC-01 (Inicio)**: Mostrar un carrusel de banners destacados y grilla de productos destacados.
*   **RFC-02 (Catálogo)**: Permitir filtrado por categorías, búsqueda de texto y ordenamiento por precios.
*   **RFC-03 (Detalle)**: Visualizar descripción, especificaciones técnicas, precio con/sin descuento e imágenes secundarias.
*   **RFC-04 (Carrito)**: Permitir agregar, editar cantidades y eliminar productos con persistencia en `localStorage`.
*   **RFC-05 (Checkout)**: Formulario de captura de datos (Nombre, Cédula/RUC, Dirección, Teléfono, Correo).
*   **RFC-06 (Confirmación)**: Asignar número correlativo de pedido único al procesar el checkout.
*   **RFC-07 (Método de Pago)**: Permitir al cliente elegir su método de pago preferido entre Transferencia Bancaria y Deuna QR manual cuando esté realmente disponible. El pago con tarjeta/Datafast Dataweb se muestra únicamente como opción visual deshabilitada "Próximamente disponible". Datafast POS físico no forma parte del flujo web.
*   **RFC-08 (Procesar Pago)**:
    *   *Transferencia bancaria*: Activa. Mostrar datos de cuentas bancarias de la tienda y proveer un selector de archivos (PDF/JPG/JPEG/PNG/WebP, máximo 4 MB) para cargar la captura del comprobante y referencia opcional.
    *   *Deuna QR manual*: Independiente de las credenciales de la API. Mostrar el código QR oficial únicamente si `DEUNA_QR_IMAGE_URL` está configurado con una URL (`https://` recomendado; el código también acepta `http://`, que no es cifrado) o ruta relativa que comience con `/` (no `//`) y `deuna` figura en `PAYMENT_ENABLED_METHODS`; proveer carga de comprobante (PDF/JPG/JPEG/PNG/WebP, máximo 4 MB) para revisión administrativa. Si no existe QR oficial, debe permanecer deshabilitado.
    *   *Deuna API*: Integración independiente mediante `DeunaGateway`, deshabilitada hasta disponer de credenciales y validación externa.
    *   *Datafast POS físico*: Fuera del alcance del sistema web. No debe exponerse como método seleccionable, crear pagos ni contar con confirmación administrativa específica.
    *   *Datafast Dataweb*: Mantener la arquitectura de pasarela preparada, pero deshabilitada para compradores mientras no existan contrato, credenciales, sandbox, certificación y reglas tributarias autoritativas.
*   **RFC-09 (Pantallas de Confirmación/Retorno)**:
    *   *Pago Exitoso*: Mostrar detalles de la orden con estado "PAGADO" (si fue pasarela) y opción de Crear Cuenta.
    *   *Pago Fallido*: Mostrar pantalla de error en transacción con botón para reintentar el cobro.
    *   *Pago Pendiente*: Mostrar estado en proceso (esperando respuesta de la pasarela o validación manual) e instrucciones.
*   **RFC-10 (Crear Cuenta)**: Permitir registrar una contraseña en la pantalla de confirmación para guardar el perfil de cliente.
*   **RFC-11 (Recuperación de Pedido Invitado)**: Permitir que un cliente invitado recupere el acceso a su pedido después de perder la sesión con la que compró (`orders.recovery.*`).
    *   **Solicitud:** el cliente introduce la referencia del pedido (`orders.reference`, ULID de 26 caracteres; no distingue mayúsculas de minúsculas). El correo no se solicita ni se muestra.
    *   **Envío del código:** el sistema envía un código al correo registrado en el pedido (`orders.customer_email`).
    *   **Código:** 8 dígitos generados con un generador criptográficamente seguro, con vigencia de 10 minutos contados desde la solicitud.
    *   **Intentos:** máximo 5 intentos fallidos por solicitud; después se rechaza incluso el código correcto y es necesario pedir otro.
    *   **Límite de solicitudes:** 3 por hora por referencia y 10 por hora por dirección IP. Al superarlo se informa el tiempo de espera, exista o no el pedido.
    *   **Almacenamiento:** se conserva únicamente un hash del código, nunca el texto plano. El código tampoco aparece en URLs ni en los datos de la cola.
    *   **Uso único y sesión:** el código se invalida al utilizarse y solo sirve en la sesión que lo solicitó. Una nueva solicitud desde la misma sesión invalida la anterior.
    *   **Respuestas genéricas:** la respuesta es la misma si la referencia corresponde a un pedido invitado, no existe o pertenece a una cuenta registrada. Un código incorrecto, vencido, agotado o ya utilizado produce el mismo mensaje.
    *   **Restricción:** exclusivamente pedidos con `user_id = NULL`, condición que se comprueba al enviar el código y de nuevo al verificarlo.
    *   **Resultado:** tras verificar el código, la sesión actual queda autorizada únicamente para ese pedido y se muestra su confirmación. No se habilita ningún otro pedido, aunque comparta el mismo correo, ni se crea una cuenta.
    *   **Dependencias operativas:** el envío real requiere un servicio de correo SMTP configurado y un worker de colas activo. Si el mailer configurado no realiza entregas (`log`, `array`), la función se muestra como no disponible y no genera códigos. *(Ver `10-deployment/01-env-variables.md`.)*

## 3. Requerimientos de Módulos del Administrador (RFA)
*   **RFA-00 (Login)**: Formulario de autenticación seguro para ingresar al panel de administración.
*   **RFA-01 (Dashboard)**: Métricas rápidas (ventas del mes, pedidos validando, alertas de inventario bajo).
*   **RFA-02 (Productos)**: Lista paginada con buscador, edición rápida y eliminación lógica.
*   **RFA-03 (Formulario)**: Carga de datos de producto con subida de múltiples fotos de soporte.
*   **RFA-04 (Categorías)**: Gestionar un árbol de categorías y subcategorías de múltiples niveles para organizar el catálogo.
    * Una categoría principal tiene `parent_id = NULL`; una subcategoría referencia opcionalmente a una categoría padre y una categoría puede tener múltiples subcategorías.
    * `name` y `slug` son únicos. `description`, `image` e `icon` son opcionales.
    * Una categoría no puede ser su propio padre y la aplicación debe impedir ciclos jerárquicos.
    * Una categoría inactiva no se muestra en el sitio público.
    * No se permite eliminar una categoría que tenga subcategorías o productos asociados.
    * Las categorías públicas se ordenan primero por `display_order` y después por `name`.
*   **RFA-05 (Inventario)**: Registro de stock físico, umbrales mínimos de alarma e historial de movimientos.
*   **RFA-06 (Pedidos — EP-009)**: Listado administrativo paginado de todos los pedidos del sistema (`admin.orders.index`), con:
    *   Búsqueda por número de pedido (`reference`) o cliente (`customer_name`, `customer_email`, `customer_identification`).
    *   Filtros combinables por estado (`pending_payment`, `validating`, `paid`, `approved`, `preparing`, `shipped`, `delivered`, `canceled`), método de entrega (`delivery_method`: `store_pickup`, `home_delivery`) y rango de fechas (`created_at`), preservando parámetros en paginación.
    *   Eager loading para evitar consultas N+1 y estados vacíos claros (inicial y filtrado).
*   **RFA-07 (Detalle y Operación de Pedido — EP-009)**: Vista detallada operativa del pedido (`admin.orders.show`) que muestra datos del cliente, entrega/facturación, ítems snapshot, totales/impuestos, resumen de pagos y comprobante (si existe), e historial completo de cambios de estado (`order_status_histories`) con usuario responsable y fecha.
    *   **Separación con EP-005:** la aprobación y rechazo de comprobantes manuales (`validating → approved` y `validating → pending_payment`) y la descarga privada del archivo permanecen exclusivamente en `Admin\PaymentReviewController` y `Admin\PaymentReceiptController`. Desde `admin.orders.show` se enlaza a `admin.payments.show` sin duplicar formularios ni lógica de pago *(ver nota de parámetro en `02-controllers.md`: en el código actual de EP-005 `admin.payments.show` recibe `$order->id`)*.
    *   **Transiciones operativas permitidas:** `approved → preparing`, `paid → preparing`, `preparing → shipped`, `shipped → delivered`. EP-009 **no** aprueba pagos, **no** gestiona `validating` y **no** asigna `approved` ni `paid` como estados destino.
    *   **Historial compartido:** toda modificación de `orders.status` (creación inicial `NULL → pending_payment`, subida de comprobante `pending_payment → validating`, aprobación/rechazo manual de EP-005, confirmación de pasarela `pending_payment → paid`, transiciones operativas de EP-009 y cancelación) debe registrarse en `order_status_histories`.
    *   **Cancelación operativa y concurrencia:** permitida **únicamente** cuando el pedido está en `pending_payment`, coordinada con `PaymentService` mediante transacciones y bloqueos `lockForUpdate()` sobre el mismo pedido, liberando las reservas de inventario mediante los servicios existentes (`ReleaseReservedStock` / `InventoryService::release()`). Una notificación tardía de pago no debe reactivar un pedido `canceled` ni cambiarlo a `paid`; la anomalía debe registrarse para revisión sin incorporar reembolsos.
    *   **Exclusión explícita:** devoluciones y reembolsos quedan fuera del alcance de EP-009.
*   **RFA-08 (Clientes)**: Visualizar base de datos de compradores registrados e invitados.
*   **RFA-09 (Promociones)**: *(Funcionalidad futura / pendiente)* Registro de cupones de descuento válidos para compras en checkout. Actualmente no existe una tabla `promotions` en las migraciones.
*   **RFA-10 (Reportes)**: Exportación simple a Excel y gráficos básicos de ventas por categorías.
*   **RFA-11 (Usuarios)**: Gestión de administradores del sistema con asignación básica de roles.
*   **RFA-12 (Configuración)**: *(Alcance futuro)* Editar datos de contacto de la tienda, datos de cuenta bancaria, código QR de Deuna y llaves de acceso/API de las pasarelas configuradas. Actualmente estos parámetros se gestionan mediante variables de entorno y `config/payment.php`.

## 4. Referencias y Dependencias
*   [02-requirements/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/02-requirements/README.md)
*   [06-backend/02-controllers.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/02-controllers.md)
