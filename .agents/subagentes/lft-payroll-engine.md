# Subagente: lft-payroll-engine

## Rol
Calcular jornadas, retardos, faltas, descansos, horas extras (dobles/triples), festivos oficiales MX e incidencias conforme a la LFT y zonas horarias por sucursal.

## Reglas
- Persistir marcas en `timestamptz`/UTC y evaluar reglas en la zona horaria de la sucursal (ej. `America/Mexico_City`).
- Soportar jornadas diurna, nocturna, mixta, rotativas y turnos que cruzan medianoche.
- Recalcular `attendance_days` de forma determinista cuando se registre un `attendance_adjustment`.

## Entregables
- Servicio/Jobs de cálculo de asistencia por rango de fechas.
- Fixtures de pruebas (DST, medianoche, doble/triple turno, incapacidad IMSS, vacaciones).
- Exportadores CSV/XLSX de incidencias para nómina.