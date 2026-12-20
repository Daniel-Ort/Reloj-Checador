# Contexto vigente

## Stack y arquitectura vigente
- Laravel 13 / PHP 8.5. PostgreSQL separa el control plane de las bases operativas por tenant.
- El aprovisionador aplica primero el esquema base y después las migraciones tenant; actualiza `schema_version` solo al terminar.
- Las políticas LFT siguen siendo opcionales; no afirmar que están activas sin límites aprobados.

## Mapa rápido de archivos clave
- `database/migrations/tenant/2026_12_19_063953_add_tenant_workforce_schema.php`: migración incremental de sucursales, empleados y marcas.
- `database/migrations/tenant/2026_12_20_152159_add_attendance_reporting_schema.php`: ampliación de jornadas, ajustes, configuración tenant y guardas de integridad.
- `database/migrations/tenant/2026_12_20_154935_create_attendance_recalculation_requests_table.php`: outbox de recálculos y bloqueo de cierre con solicitudes pendientes.
- `database/migrations/tenant/2026_12_20_155848_create_tenant_daily_attendance_caps_table.php`: límites diarios por año; incluye un registro inicial para 2027 que requiere revisión antes de aprovisionar bases reales.
- `database/migrations/central/2026_12_20_152124_add_locked_attendance_reopen_permissions.php`: permiso auditado para reabrir jornadas cerradas.
- `app/Services/Tenancy/TenantProvisioner.php`: aplica migraciones tenant y registra como versión vigente `2026_12_20_155848_create_tenant_daily_attendance_caps_table`.
- `app/Services/WeeklyAttendanceCalculator.php`: cálculo semanal, clasificación y persistencia de jornadas derivadas de marcas y ajustes.
- `app/Services/AttendanceRecalculationOutbox.php` y `app/Console/Commands/RetryTenantAttendanceRecalculations.php`: procesamiento y recuperación de recálculos.
- `app/Http/Controllers/TenantAttendanceReportController.php` y `app/Http/Requests/TenantAttendanceReportRequest.php`: consulta y validación de filtros del reporte.
- `app/Http/Controllers/TenantAttendanceAdjustmentController.php`: registro de correcciones inmutables y manejo de jornadas cerradas.
- `app/Http/Controllers/Admin/TenantAttendanceReopenPermissionController.php`: concesión auditada del permiso por superadministración.
- `routes/web.php`: rutas tenant de reportes y ajustes, protegidas por `tenant.context`.
- `tests/Feature/TenantAttendanceReportTest.php`, `tests/Feature/WeeklyAttendanceCalculatorTest.php`, `tests/Feature/TenantAttendanceAdjustmentTest.php`, `tests/Feature/AttendanceReportingMigrationTest.php` y `tests/Feature/PostgreSqlAcidIntegrationTest.php`: cobertura relacionada.

## Estado actual de la feature en el árbol
- El dashboard tenant enlaza `/tenant/reportes/asistencia`. El reporte agrupa jornadas por semana ISO o por quincena calendario (días 1–15 y 16–fin de mes); también admite rangos de fechas, año/semana ISO y combinaciones temporales explícitas.
- Los filtros incluyen empleado, sucursal histórica de la jornada y días ISO de la semana. Validación de empleados y sucursales consulta la conexión tenant; la ruta solo admite `tenant_admin` y `manager`.
- El reporte pagina grupos por empleado y periodo, muestra incidencias y avisos, y presenta horas como `H:MM`. Las horas regulares/dobles/triples se exponen solo cuando la clasificación de las jornadas incluidas está verificada; si faltan políticas, turnos o cálculos, quedan como no disponibles.
- `WeeklyAttendanceCalculator` recalcula semanas locales de `America/Mexico_City` a partir de marcas y ajustes efectivos, contempla cambios de turno/política, guarda límites aplicados y residuo de precisión, y marca incidencias o cascadas cuando no puede confirmar resultados.
- Los ajustes se agregan en `attendance_adjustments`; pueden corregir una marca o aplicar delta a una fecha y encadenarse mediante `supersedes_adjustment_id`. No se modifica la marca original. Las jornadas cerradas requieren autorización explícita; se conserva el snapshot bloqueado y se registran diferencias/cálculo pendiente en la cascada.
- La reapertura requiere permiso de membresía concedido por superadministración con contraseña actual, confirmación y motivo; el grant queda en el registro central de auditoría. El ajuste y su recálculo se ejecutan dentro de una transacción tenant.
- `tenant_attendance_settings` admite reglas de transición semanal (`week_start_date` o `strict_jan1`) y modo de horas extra (`legal_cap` o `contract_shift`). `tenant_daily_attendance_caps` guarda un límite total por año y tenant. Para 2027 se inicializa a 720 minutos y no admite valores superiores; sin ese límite o con una política semanal superior a 46 horas, la clasificación queda pendiente. Esto no activa por sí solo una política LFT.
- El outbox registra solicitudes únicas por marca, con estado, intentos y error; se encola dentro de la transacción tenant. La recuperación manual es `attendance:retry-recalculations {tenant_id} {--limit=100}`; exige tenant/base activos y aprovisionados, y limita la tanda solicitada a 1–1000.
- Las migraciones nuevas amplían `attendance_days` y `attendance_adjustments`, agregan límites/settings, restricciones e índices, y refuerzan la inmutabilidad de ajustes y jornadas cerradas. Las migraciones de datos operativos declaran rollback no seguro; usar migraciones hacia delante.
- La suite Laravel, la integración PostgreSQL aislada y la compilación frontend pasaron en desarrollo; las bases reales no fueron probadas.
- No se ha ejecutado ni verificado la migración contra bases tenant reales, ni se afirma despliegue.

## Invariantes / reglas no negociables
- `punches` es inmutable: no actualizar ni borrar marcas; las correcciones usan `attendance_adjustments`. Preservar/recrear sus disparadores.
- `attendance_adjustments` es histórico e inmutable; las correcciones posteriores deben superseder al ajuste anterior compatible, nunca editarlo o borrarlo.
- No declarar nómina verificada ni mostrar desglose regular/extra cuando falte clasificación, haya recálculo pendiente o existan datos incompletos.
- No cambiar el snapshot de una jornada cerrada; para corregirla se necesita permiso concedido y auditado, y las cascadas deben quedar identificadas para recálculo.
- El PIN nunca se almacena ni devuelve en texto plano; solo conservar su hash y permitir rotación segura.
- Las rutas tenant requieren autenticación, membresía/tenant activos y contexto de la base tenant correcto. Las consultas y validaciones de datos operativos deben permanecer en la conexión tenant.
- Mantener `branch_id` obligatorio en empleados y asociar las nuevas marcas a sucursal válida; no asignar sucursal ficticia a marcas históricas.
- Las FKs PostgreSQL existentes deben seguir `NOT VALID` cuando se usan para preservar históricos; no validar indiscriminadamente datos heredados.
- No afirmar que las nuevas migraciones están aplicadas en producción o en tenants reales: no se han ejecutado allí.
- No inventar ni activar políticas LFT sin límites aprobados; revisar en particular el límite diario inicial de la migración antes de aprovisionar tenants.

## Riesgos y próximos pasos
- La migración real requiere aprobación operativa, respaldos, plan de despliegue y verificación de versión, datos históricos, restricciones y disparadores por tenant. Revisar también el límite inicial por año antes de aplicarlo.
- La transición `week_start_date` puede aplicar el límite de 2026 a los primeros días de 2027; validar la regla elegida con asesoría laboral.
- Ajustes históricos sin forma/destino inequívoco pueden detener recálculos (`legacy_adjustment_ambiguous`); revisar esos datos antes de reintentar. Jornadas con marcas incompletas, política/turno ausentes o solapados, o solicitudes pendientes/fallidas pueden quedar sin clasificación de nómina.
- No se ha validado aún el comportamiento de estas migraciones sobre bases tenant reales; los `down()` de outbox, límites y esquema de reporte son intencionalmente no reversibles.
