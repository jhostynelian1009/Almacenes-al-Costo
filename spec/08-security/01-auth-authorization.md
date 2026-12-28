# Documento: Autenticación y Autorización

> **Distribución vigente:** EP-002 contiene autenticación base, sesiones, roles iniciales y panel protegido; EP-014 la administración avanzada. El checkout invitado no requiere autenticación.

## 1. Objetivos del Documento
Especificar los flujos de inicio de sesión de administradores y el control de accesos a las diferentes secciones protegidas del sistema.

## 2. Autenticación y Control de Accesos
*   **Autenticación de Administradores**:
    *   Formulario en `/admin/login`.
    *   Uso del framework nativo `Auth` de Laravel.
    *   Las contraseñas de los usuarios en `users` deben estar encriptadas usando la función `Hash::make()` (bcrypt).
*   **Guardias y Middleware**:
    *   El middleware `auth` se debe asociar al grupo de rutas `/admin/*`.
    *   Cualquier petición no autenticada a `/admin/*` debe ser redireccionada automáticamente a la pantalla de login `/admin/login`.
*   **Autenticación opcional del Cliente**:
    *   Si el cliente ingresa una contraseña en la confirmación post-checkout, se guarda el registro y se loguea al usuario usando `Auth::login($user)`.
*   **Acceso a pedidos y recuperación de invitados (RFC-11)**:
    *   Las páginas públicas del pedido exigen el middleware `order.owner`: cuenta propietaria para pedidos registrados, o autorización en la sesión para pedidos con `user_id = NULL`. En caso contrario responden 404.
    *   Un invitado sin esa autorización puede recuperarla con un código de un solo uso enviado al correo del pedido. Los límites, la vigencia y las respuestas genéricas se definen en [RFC-11](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/02-requirements/01-functional-requirements.md); el almacenamiento, en [04-services-helpers.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/04-services-helpers.md) → Sección 9.
    *   La recuperación no autentica al cliente ni da acceso a pedidos de cuentas registradas.
    *   **Limitación conocida:** la aplicación confía en las cabeceras de cualquier proxy (`trustProxies(at: '*')`), por lo que la IP usada en el límite por dirección puede falsearse. El límite por referencia no depende de la IP.

## 3. Referencias y Dependencias
*   [08-security/README.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/08-security/README.md)
*   [06-backend/01-routes-map.md](file:///c:/xampp/htdocs/Almacenes-al-Costo/spec/06-backend/01-routes-map.md)
