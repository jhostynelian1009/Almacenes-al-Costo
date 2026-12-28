# Documento: Configuración de Variables de Entorno

## 1. Objetivos del Documento
Especificar y explicar las variables críticas del archivo `.env` alineadas con `.env.example` y `config/payment.php` para **Almacenes al Costo**.

## 2. Variables de Entorno Clave

### Aplicación, base de datos y almacenamiento
*   `APP_NAME="Almacenes al Costo"`: Nombre del sistema.
*   `APP_ENV=local` / `production`: Determina el modo de depuración y nivel de seguridad.
*   `APP_KEY=base64:...`: Clave de encriptación de Laravel (se genera con `php artisan key:generate`).
*   `APP_DEBUG=true` / `false`: Debe estar en `false` en entornos de producción.
*   `DB_CONNECTION=mysql`: Conexión a la base de datos relacional.
*   `DB_HOST=127.0.0.1`: Host de MySQL (típicamente localhost en XAMPP).
*   `DB_DATABASE=almacenes_al_costo`: Nombre del esquema de la base de datos.
*   `FILESYSTEM_DISK=local`: Forzar el almacenamiento de archivos en disco privado.

### Métodos de pago habilitados
*   `PAYMENT_ENABLED_METHODS=transfer`: Lista separada por comas de métodos manuales aceptados para compradores (valor por defecto seguro: solo transferencia bancaria). Incluir `deuna` solo cuando se disponga del QR oficial en `DEUNA_QR_IMAGE_URL`.

### Transferencia bancaria manual (`config/payment.php`)
*   `PAYMENT_BANK_NAME=`: Nombre del banco.
*   `PAYMENT_BANK_ACCOUNT_HOLDER=`: Titular de la cuenta.
*   `PAYMENT_BANK_ACCOUNT_NUMBER=`: Número de cuenta bancaria.
*   `PAYMENT_BANK_ACCOUNT_TYPE=`: Tipo de cuenta (ej. ahorros/corriente).
*   `PAYMENT_BANK_IDENTIFICATION=`: RUC o cédula del titular.
*   `PAYMENT_BANK_REFERENCE_INSTRUCTIONS="Usar el número de pedido como referencia."`: Instrucciones de referencia para el comprador.

### Deuna — QR manual (independiente de la API)
*   `DEUNA_QR_IMAGE_URL=`: URL (`https://` o `http://`) o ruta relativa que inicie con `/` (no `//`, sin espacios ni `\`) de la imagen oficial del QR Deuna. Si está vacío o no supera la validación sintáctica de `PaymentController::isValidQrImageUrl()`, Deuna QR manual permanece deshabilitado aunque `deuna` esté listado en `PAYMENT_ENABLED_METHODS` o existan credenciales de API.
    *   *Limitación y recomendación:* `http://` **no** es un transporte seguro/cifrado; la validación actual solo comprueba sintaxis/esquema (rechaza `javascript:`, `data:`, etc.), no verifica que la URL apunte a un dominio autorizado ni el contenido MIME de la imagen. Para URLs externas se **recomienda usar `https://`** o alojar la imagen bajo una ruta local controlada.

### Deuna — Integración API independiente (deshabilitada)
*   `DEUNA_ENABLED=false`: Debe permanecer deshabilitado hasta disponer de credenciales y validación externa.
*   `DEUNA_BASE_URL=`: URL base oficial de la API Deuna.
*   `DEUNA_MERCHANT_ID=`: Identificador del comercio.
*   `DEUNA_API_KEY=`: Llave de autenticación API.
*   `DEUNA_WEBHOOK_SECRET=`: Secreto HMAC para validación de webhooks.
*   `DEUNA_TIMEOUT=30`: Tiempo máximo de espera en segundos (valor por defecto en `config/payment.php`).

### Datafast Dataweb (pendiente de contratación/certificación)
*   `DATAFAST_ENABLED=false`: Debe permanecer deshabilitado mientras no exista contrato Dataweb, credenciales, sandbox y certificación. **Datafast POS físico** está fuera del alcance web y no utiliza variables de entorno.
*   `DATAFAST_ENVIRONMENT=sandbox`: Entorno de ejecución (`sandbox` o `production`).
*   `DATAFAST_BASE_URL=`: URL base de Dataweb.
*   `DATAFAST_WIDGET_URL=`: URL base del widget de pago.
*   `DATAFAST_ENTITY_ID=`, `DATAFAST_AUTHORIZATION=`, `DATAFAST_MID=`, `DATAFAST_TID=`, `DATAFAST_ECI=`, `DATAFAST_PSERV=`, `DATAFAST_RISK_NAME=`: Parámetros técnicos provistos por Datafast. No deben inventarse ni configurarse sin contrato activo.
*   `DATAFAST_VERSION=2`: Versión del protocolo.
*   `DATAFAST_TEST_MODE=EXTERNAL`: Modo de pruebas en sandbox.
*   `DATAFAST_BRANDS="VISA MASTER AMEX DISCOVER"`: Marcas mostradas en el widget.
*   `DATAFAST_CONNECT_TIMEOUT=5`, `DATAFAST_TIMEOUT=15`: Límites de conexión y espera en segundos.

### Correo y colas (recuperación de pedidos de invitados, RFC-11)
*   `MAIL_MAILER=log`: Valor de `.env.example`; no entrega correos y mantiene la recuperación como no disponible. Para envíos reales, configurar `smtp`.
*   `MAIL_HOST=`, `MAIL_PORT=`, `MAIL_USERNAME=`, `MAIL_PASSWORD=`: Datos del proveedor SMTP. No deben inventarse ni versionarse.
*   `MAIL_SCHEME=`: `smtps` para TLS implícito (habitualmente puerto 465) o `null` para el puerto 587.
*   `MAIL_FROM_ADDRESS=`, `MAIL_FROM_NAME=`: Remitente autorizado por el proveedor.
*   `QUEUE_CONNECTION=database`: El código se envía desde la cola `default`. Requiere un worker activo, por ejemplo `php artisan queue:work --queue=critical,default,emails`.
*   `CACHE_STORE=database`: Guarda las solicitudes y los límites. El almacén debe ser compartido entre la aplicación web y el worker y admitir bloqueos.

> **Limitación:** la aplicación solo comprueba el tipo de mailer. Con credenciales incorrectas o sin worker, el formulario sigue visible pero el correo no llega. Como la vigencia se cuenta desde la solicitud, un retraso de la cola reduce el tiempo útil del código.

### Parámetros en `config/payment.php` NO consumidos actualmente (valores fijos en código)
Las siguientes variables existen en `config/payment.php`, pero **no son operativas hoy** porque el código usa valores fijos y modificarlas en `.env` no cambia el comportamiento actual:

*   `PAYMENT_WEBHOOK_TIMESTAMP_TOLERANCE=300`: Definida en `config/payment.php`, pero `PaymentService::handleWebhook()` compara directamente contra `300` segundos.
*   `PAYMENT_RECEIPT_MAX_SIZE_BYTES=4194304`: Definida en `config/payment.php`, pero `ReceiptUploadService` usa la constante `MAX_SIZE_BYTES = 4 * 1024 * 1024` y `UploadReceiptRequest` aplica la regla fija `max:4096`.

### Referencias históricas / retiradas
Las variables `PAYMENT_GATEWAY_DEFAULT`, `STRIPE_*`, `PAYPHONE_*` y `KUSHKI_*` no se utilizan en `app/`, `config/`, `routes/` ni `.env.example` dentro del repositorio actual y se retiraron de esta guía operativa. *(No se pudieron inspeccionar archivos `.env` de servidores externos de despliegue.)*

## 3. Referencias y Dependencias
*   [10-deployment/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/10-deployment/README.md)
*   [08-security/02-upload-security.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/08-security/02-upload-security.md)
