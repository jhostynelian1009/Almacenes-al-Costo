# ADR 04: Integración Desacoplada de Pasarela de Pagos

> **Estado vigente:** Diseño arquitectónico **aceptado**; activación productiva de pasarelas en línea **diferida**. El repositorio conserva la infraestructura Strategy/Adapter (incluyendo `DatafastGateway`, `DeunaGateway`, validación de firma HMAC, protección replay e idempotencia en webhooks), pero únicamente **transferencia bancaria** está activa por defecto. **Deuna QR manual** opera sobre `ManualPaymentAdapter` cuando existe `DEUNA_QR_IMAGE_URL` oficial válida. **Deuna API** y **Datafast Dataweb** permanecen deshabilitados por configuración.

## 1. Contexto y Problema
El diseño original contemplaba integrar cobros con tarjetas de crédito y débito en línea evaluando proveedores viables en Ecuador (por ejemplo, Datafast, además de alternativas evaluadas históricamente como Stripe, PayPhone o Kushki), cada uno con APIs, firmas de seguridad, mecanismos de redirección y webhooks distintos.
Acoplar el controlador del Checkout directamente a la API de un proveedor específico generaría una fuerte dependencia tecnológica (Vendor Lock-in) y haría costoso migrar o incorporar nuevos proveedores.

## 2. Decisión Tomada
Implementar una **Arquitectura de Pagos Desacoplada** utilizando los patrones de diseño **Strategy** y **Adapter**.
*   **Contrato Unificado**: Definir la interfaz `PaymentGatewayInterface` que obligue a los adaptadores a implementar la inicialización (`initializePayment`), el retorno síncrono (`handleCallback`), la notificación asíncrona (`handleWebhook`) y la validación de firma (`validateSignature`).
*   **Despacho Dinámico**: Crear un servicio central `PaymentService` junto con `PaymentFactory` para instanciar el adaptador correcto (`ManualPaymentAdapter`, `DeunaGateway` o `DatafastGateway`) y orquestar el flujo.
*   **Base de Datos No Acoplada**: Registrar los cobros en una tabla genérica `payments`, guardando detalles técnicos sanitizados en formato JSON en `payment_transactions` para auditoría y eventos de webhook en `webhook_logs`, evitando columnas específicas de proveedores en la tabla `orders`.
*   **Separación de pagos manuales y API**:
    *   **Transferencia bancaria y Deuna QR manual** se atienden mediante `ManualPaymentAdapter` con comprobante privado (`ReceiptUploadService`) y revisión administrativa, sin depender de credenciales de API.
    *   **Deuna API** (`DeunaGateway`) se mantiene como integración independiente, deshabilitada hasta disponer de credenciales y validación externa.

## 3. Consecuencias
*   *Positivo (Escalabilidad)*: Permite añadir nuevos proveedores de pago escribiendo únicamente un nuevo adaptador que implemente la interfaz, sin alterar el flujo del checkout ni las vistas generales.
*   *Positivo (Mantenimiento)*: Centraliza la lógica de auditoría, sanitización de payloads e idempotencia en `PaymentService`.
*   *Positivo (Seguridad)*: El sistema evita almacenar datos sensibles de tarjetas (número, vencimiento ni CVV) y delega su captura al formulario o widget de la pasarela. Esto reduce exposición, pero **no demuestra por sí solo cumplimiento PCI-DSS**, el cual depende del alcance contractual, infraestructura, controles operativos y evaluación formal correspondiente.
*   *Negativo (Esfuerzo Técnico)*: Requiere un mayor nivel de abstracción inicial en Laravel y DTOs (`PaymentResponse`, `DatafastCheckoutResponse`, `DatafastPaymentResult`) para estandarizar las respuestas.

## 4. Actualización EP-005: Datafast Dataweb y POS físico

El comercio dispone de un terminal POS físico Datafast, pero ese flujo es presencial y no aporta un método de pago remoto para la tienda web. No existe contrato Dataweb activo, credenciales, sandbox asignado ni certificación productiva. Por tanto:

*   **Datafast POS físico** queda fuera del alcance del sistema web y no debe exponerse como método seleccionable, crear pagos ni tener confirmación administrativa específica.
*   **Datafast Dataweb** se conserva como arquitectura preparada mediante `DatafastGateway`, `DatafastRequestBuilder`, `DatafastResourcePathValidator`, widget, diagnóstico `payments:datafast-check` y pruebas simuladas.
*   El pago con tarjeta se muestra al comprador solo como aviso visual: "Pago con tarjeta" / "Próximamente disponible".
*   Datafast Dataweb permanece deshabilitado por configuración hasta completar contrato, credenciales, sandbox, certificación y reglas tributarias autoritativas.

## 5. Referencias y Dependencias

*   [03-architecture/01-system-architecture.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/03-architecture/01-system-architecture.md)
*   [06-backend/04-services-helpers.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/04-services-helpers.md)
*   [05-database/02-schema-definition.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/05-database/02-schema-definition.md)
