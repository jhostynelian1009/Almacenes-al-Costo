# AGENTS.md — Almacenes al Costo

## 1. Propósito

Estas instrucciones se aplican a todo el repositorio.

El agente de código debe leer este archivo antes de analizar, modificar o probar el
proyecto. Las instrucciones específicas entregadas en el prompt de una
tarea prevalecen cuando exista una contradicción explícita.

## 2. Stack oficial

- Laravel 12.
- PHP 8.2 o superior compatible con el proyecto.
- MySQL en producción y desarrollo local.
- SQLite en memoria para pruebas automatizadas.
- Blade.
- Bootstrap 5.3 mediante npm y Vite.
- JavaScript nativo.
- PHPUnit mediante `php artisan test`.

No introducir:

- Tailwind CSS.
- Laravel Breeze.
- Jetstream.
- Livewire.
- Inertia.
- Vue.
- React.
- jQuery.
- DataTables.
- paquetes externos sin autorización explícita.

## 3. Arquitectura

Mantener la arquitectura MVC de Laravel.

Responsabilidades:

- Controllers: coordinación de solicitudes y respuestas.
- Form Requests: autorización y validación.
- Models: relaciones, casts, scopes y comportamiento propio del modelo.
- Services: reglas de negocio reutilizables o transaccionales.
- Observers: efectos automáticos del ciclo de vida.
- Blade: presentación, sin consultas Eloquent.
- Tests: protección de contratos funcionales y regresiones.

Reglas:

- No colocar HTML en controladores.
- No ejecutar consultas Eloquent en vistas.
- Evitar lógica de negocio compleja en controladores.
- Evitar duplicar reglas de dominio.
- Usar eager loading para prevenir N+1.
- Mantener nombres de rutas y convenciones existentes.
- No crear capas o servicios innecesarios.

## 4. Fuentes de verdad

Antes de implementar una Feature, inspeccionar únicamente las secciones
relevantes de:

- `spec/`
- Issue o Epic vigente.
- código existente relacionado.
- pruebas existentes relacionadas.

La SPEC está congelada durante tareas funcionales.

No modificar sin autorización explícita:

- `spec/`
- `project-management/`
- `README.md`
- ADR
- roadmap
- backlog
- documentación general

Cuando exista una contradicción real entre documentos o entre la SPEC y
el esquema, detenerse y reportar el bloqueo antes de inventar una decisión.

No detenerse por diferencias mecánicas previsibles en pruebas, como una
expectativa de cantidad de rutas directamente afectada por la Feature.

## 5. Alcance

Implementar únicamente la Feature indicada en el prompt.

No anticipar Features posteriores.

No refactorizar módulos ajenos salvo que una prueba demuestre un defecto
directamente relacionado con la tarea.

No instalar dependencias ni modificar configuración global para resolver
un problema local.

Si es necesario tocar un archivo fuera del alcance autorizado:

1. detenerse;
2. explicar por qué es indispensable;
3. solicitar autorización específica.

## 6. Base de datos e integridad

- Crear migraciones nuevas; no modificar migraciones históricas.
- Mantener claves primarias y foráneas existentes.
- Respetar los tipos exactos de las columnas relacionadas.
- Mantener compatibilidad con MySQL y SQLite cuando sea posible.
- No ejecutar `migrate:fresh` sobre MySQL local.
- No eliminar datos existentes.
- No usar modelos Eloquent dentro de migraciones de backfill.
- Usar transacciones en operaciones que modifican varias entidades.
- Usar `lockForUpdate()` en operaciones de inventario concurrentes.
- Conservar Soft Deletes donde ya estén implementados.
- No debilitar restricciones UNIQUE o claves foráneas.

## 7. Seguridad

- Validar mediante Form Requests cuando corresponda.
- Aplicar autorización en rutas, requests y controladores.
- Mantener middleware `auth`, `active` y `admin` en administración.
- No aceptar campos derivados o protegidos desde formularios.
- No exponer IDs internos en URLs públicas cuando exista un identificador
  público contractual.
- No mostrar SKU, saldos internos o datos administrativos públicamente
  cuando la Feature no lo autorice.
- Blade debe conservar escape automático.
- No usar `{!! !!}` con contenido del usuario.
- Productos o recursos ocultos deben responder con 404 uniforme.
- No mostrar excepciones, SQL o detalles internos al usuario.

## 8. Inventario

Toda modificación de:

- `stock`
- `reserved_stock`

debe realizarse mediante `InventoryService`.

No actualizar esos campos directamente desde controladores o vistas.

Mantener siempre:

- `reserved_stock <= stock`
- `available_stock = stock - reserved_stock`

Los movimientos de inventario son inmutables.

Modificar `min_stock` no constituye un movimiento y no debe alterar los
saldos.

## 9. Interfaz

- Reutilizar layouts y componentes existentes.
- Mantener Bootstrap 5.3.
- No rediseñar páginas completas fuera del alcance.
- Un único `h1` por página.
- Labels asociados a campos.
- Errores accesibles.
- Navegación mediante teclado.
- Foco visible.
- No depender únicamente del color.
- Imágenes con texto alternativo.
- Diseño responsive mobile-first.
- Estados vacíos claros.
- No mostrar acciones todavía no implementadas.

## 10. Git

El usuario administra ramas, commits, pushes, merges y Pull Requests
mediante GitHub Desktop.

El agente de código no debe ejecutar comandos Git de escritura:

- `git add`
- `git commit`
- `git push`
- `git merge`
- `git rebase`
- `git reset`
- `git restore`
- `git checkout`
- `git switch`
- `git branch`

Se permiten comandos Git de lectura:

- `git status`
- `git diff`
- `git log`
- `git branch --show-current`
- `git rev-parse`
- `git merge-base`

Nunca hacer commit automáticamente.

## 11. Compuerta inicial optimizada

Antes de modificar archivos:

1. Confirmar la rama solicitada.
2. Confirmar que el árbol estaba limpio.
3. Confirmar que la rama contiene las integraciones requeridas.
4. Inspeccionar archivos y pruebas relacionados.

No ejecutar la suite completa al inicio salvo que:

- el prompt lo solicite expresamente;
- el estado inicial sea dudoso;
- exista una regresión previa;
- la tarea sea una auditoría integral.

Para una Feature normal, ejecutar primero únicamente pruebas enfocadas.

## 12. Estrategia de pruebas

Durante el desarrollo:

- ejecutar solo las pruebas relacionadas;
- añadir una prueba antes de corregir un defecto real;
- no debilitar pruebas existentes;
- no eliminar aserciones para hacer pasar la suite;
- no usar `sleep`;
- no depender de IDs aleatorios exactos;
- usar `RefreshDatabase`;
- usar `Storage::fake('public')` cuando corresponda.

El agente de código puede actualizar expectativas contractuales anteriores directamente
afectadas por la Feature, como:

- cantidad total de rutas;
- arreglo de nombres de rutas;
- presencia de una nueva columna;
- nuevo comportamiento contractual.

Solo cuando:

- el cambio sea consecuencia directa de la Feature;
- no se eliminen rutas anteriores;
- no se eliminen ni debiliten otras aserciones.

## 13. Validaciones finales

Ejecutar una sola vez al finalizar, según el tipo de cambio.

### Cambios PHP o de base de datos

```bash
php artisan test <pruebas-enfocadas>
vendor/bin/pint --test
php artisan test
php artisan route:list
git diff --check
git status --short --untracked-files=all
```
