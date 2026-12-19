# Contexto vigente

## Stack y arquitectura vigente
- Laravel 13 / PHP 8.5. PostgreSQL separa el control plane de las bases operativas por tenant.
- El aprovisionador aplica migraciones del esquema tenant y actualiza la versión del esquema después de migrar.
- Las políticas LFT siguen siendo opcionales; no afirmar que están activas sin límites aprobados.

## Mapa rápido de archivos clave
- `database/migrations/tenant/2026_12_19_063953_add_tenant_workforce_schema.php`: migración incremental e idempotente para sucursales, empleados y marcas.
- `app/Services/Tenancy/TenantProvisioner.php`: usa la migración tenant vigente al aprovisionar.
- `app/Http/Controllers/TenantBranchController.php`: panel y operaciones de sucursales.
- `app/Http/Controllers/TenantEmployeeController.php`: panel, filtro/búsqueda y gestión de empleados/PIN.
- `app/Http/Controllers/TenantKioskPunchController.php`: registra marcas asociadas a sucursal y resuelve su zona horaria.
- `routes/web.php`: rutas tenant de sucursales, empleados y kiosco.
- `app/Services/PlanLimitService.php`: límites de recursos del plan.
- `tests/Feature/TenantWorkforceManagementTest.php`: cobertura del módulo de sucursales y empleados.
- `tests/Feature/PostgreSqlAcidIntegrationTest.php`: pruebas de integración PostgreSQL.
- `tests/Feature/TenantKioskPunchTest.php`: cobertura del kiosco y registro de marcas.

## Estado actual
- El esquema tenant agrega/normaliza `branches`; empleados requieren `branch_id` y admiten campos opcionales. Empleados históricos sin sucursal reciben `SUC-LEGACY`.
- La migración agrega `punches.branch_id` y claves foráneas. En PostgreSQL las FKs son `NOT VALID` para preservar históricos; en SQLite se crean cuando no hay huérfanos y se recrean los disparadores de inmutabilidad.
- Los paneles `/tenant/sucursales` y `/tenant/empleados` permiten acceso a `tenant_admin` y `manager`. Empleados tienen filtro por sucursal, búsqueda y creación/rotación de PIN almacenado únicamente como hash.
- Se respetan los límites `max_branches` y `max_employees`.
- El kiosco registra `branch_id`; aplica la zona horaria de la sucursal y usa la del tenant como fallback.
- Suite general: `php artisan test --compact` pasó 70 de 72 pruebas; 2 pruebas PostgreSQL se omitieron por configuración.
- Integración PostgreSQL: `RUN_POSTGRES_INTEGRATION_TESTS=1 php artisan test --compact tests/Feature/PostgreSqlAcidIntegrationTest.php` pasó 2/2 pruebas con 81 assertions.
- Pint finalizó correctamente.
- Las rutas de sucursales, empleados y kiosco están registradas (`/tenant/sucursales`, `/tenant/empleados` y `/tenant/reloj`).
- `npm run build` finalizó correctamente.
- La migración aún no se ejecutó contra bases tenant reales.

## Invariantes / reglas no negociables
- `punches` es inmutable: no actualizar ni borrar marcas; las correcciones usan `attendance_adjustments`. Preservar/recrear sus disparadores.
- El PIN nunca se almacena ni devuelve en texto plano; solo conservar su hash y permitir rotación segura.
- Las rutas tenant requieren autenticación, membresía/tenant activos y contexto de la base tenant correcto.
- Mantener `branch_id` obligatorio en empleados y asociar las nuevas marcas a sucursal válida; no asignar sucursal ficticia a marcas históricas.
- Las FKs PostgreSQL deben seguir `NOT VALID` para no invalidar la preservación de registros históricos.
- No afirmar que la nueva migración está aplicada en producción: no se ha corrido contra bases tenant reales.
- No inventar ni activar políticas LFT sin límites aprobados.

## Próximos pasos y bloqueos conocidos
- Antes de migrar bases tenant reales, obtener aprobación operativa, respaldos y plan de despliegue; luego verificar versión de esquema, datos de sucursal y constraints por tenant.
- No se ha validado aún el comportamiento de esta migración sobre bases tenant reales.
