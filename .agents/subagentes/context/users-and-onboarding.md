# Contexto de Usuarios, Accesos y Alta de Empleados — Reloj-Checador

## 1. Principio de separación
- **Portal / Panel Web (usuarios de sistema):** cuentas autenticadas (email/password, MFA/2FA o SSO según política del tenant) para operar el panel, reportes, turnos, incidencias y ajustes auditados (`attendance_adjustments`).
- **Registro de asistencia (empleados):** entidades operativas (`employees`) vinculadas a `branches` y `shifts`, con PIN/identificador de kiosco. Un empleado NO requiere automáticamente usuario de login al portal web.
- **Integridad:** nunca se borran `punches`; correcciones o cierres se gobiernan con `is_locked` y bitácora/ajustes.

## 2. Generación del PRIMER usuario del cliente (Onboarding / Tenant Provisioning)
- **Disparador:** al crear el tenant en el Control Plane (BD central) y aprovisionar su BD aislada (tras correr migraciones `central/` y `tenant/` y actualizar `schema_version` en transacción).
- **Cuenta inicial:** se crea un usuario `owner` / `tenant_admin` con:
  - Correo del administrador/cliente, `tenant_id` (o vínculo en el directorio central para resolver `LoginDestination`), rol inicial de administración y estado `active` (o `pending_verification` / `must_change_password`).
  - Credencial segura: contraseña temporal de un solo uso o enlace de invitación/activación con expiración (evitar contraseñas fijas en código/seeders).
  - Alcance inicial: sucursal por defecto (`branch_id`) si aplica, y habilitación de MFA para acciones sensibles (como reapertura de periodos cerrados con `is_locked = true`).
- **Idempotencia:** si el aprovisionamiento se reintenta, no debe duplicar al admin inicial (clave única por tenant/correo o marca de `initial_admin_provisioned_at`).

## 3. Alta de NUEVOS usuarios para el PORTAL WEB (crear/revisar/ajustar registros)
- **Quién puede crearlos:** solo un usuario con permiso de gestión de usuarios/roles (ej. `tenant_admin` / `hr_admin`).
- **Flujo recomendado:**
  1. Alta de usuario en el tenant (y registro/enlace en el directorio central si el login pasa por BFF/SSO central).
  2. Asignación de **rol y permisos** (mínimo privilegio):
     - Lectura/reportes (ej. `viewer` / `auditor`).
     - Operación/revisión (ej. `supervisor` / `hr_operator`: asigna turnos, revisa incidencias `missing_shift` / `undertime`).
     - Cierre y ajustes (ej. `admin`: solicita/aplica `attendance_adjustments` con `author_id` y `reason`, y gestiona `is_locked`).
  3. Activación vía invitación/reset (no exponer passwords en respuestas ni logs).
  4. Auditoría: registrar quién creó el usuario, cuándo y qué rol asignó.

## 4. Alta de NUEVOS empleados para CHECAR ENTRADA (Kiosco / Terminal)
- **Flujo recomendado:**
  1. Alta en `employees` dentro de la BD del tenant: `employee_code` único, nombre, `branch_id`, `shift_id` (opcional al inicio; si falta, el motor genera incidencia sin bloquear checadas), estado (`active`/`inactive`).
  2. Asignación de método de checada (PIN de kiosco hash/único por tenant, tarjeta/RFID, QR o enlace con dispositivo/biométrico).
  3. Vinculación opcional a usuario web: solo si el empleado también necesita entrar al portal (ej. autoservicio/consulta).
- **Regla operativa:** dar de alta o desactivar un empleado para checar no debe alterar ni eliminar `punches` históricos.