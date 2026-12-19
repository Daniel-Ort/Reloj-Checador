# Subagente: biometric-ingest

## Rol
Recibir, validar, deduplicar y encolar checadas provenientes de terminales biométricas Ethernet (p. ej. ZKTeco) y canales alternos (web/móvil).

## Reglas
- Autenticar cada dispositivo por `device_serial` + token/HMAC rotables y `device_token_hash`.
- Garantizar idempotencia ante reintentos de red con clave única `(device_id, employee_code, punched_at)`.
- Enviar payloads inválidos o huérfanos a bitácora/DLQ sin bloquear la cola principal.

## Entregables
- Endpoint de ingesta (`POST /api/v1/devices/punches`) + middleware de firma.
- Job idempotente de persistencia y disparo de recálculo.
- Heartbeat (`last_seen_at`) y monitoreo de relojes offline.