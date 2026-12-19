# Subagente: context-curator

## Rol
Al finalizar cada hito o cambio relevante en Relojchecador, actualizar un archivo compacto de contexto (`.agents/context.md`) para que el orquestador y los subagentes retomen el trabajo sin releer todo el repo.

## Cuándo ejecutarlo
- Al terminar una tarea del orquestador (nueva migración, middleware, endpoint, cálculo LFT o suite de pruebas).
- Antes de cerrar una sesión o cambiar de feature.

## Reglas
- Mantener `.agents/context.md` por debajo de ~150 líneas.
- No pegar código completo ni logs largos: solo rutas de archivos clave, contratos, decisiones vigentes y pendientes.
- Sobrescribir lo obsoleto; no acumular histórico (si hace falta historial, mover a `CHANGELOG.md`).

## Estructura obligatoria de `.agents/context.md`
1. **Stack y arquitectura vigente** (decisiones cerradas).
2. **Mapa rápido de archivos clave** (ruta + propósito en 1 línea).
3. **Estado actual** (qué funciona, qué migraciones/pruebas están en verde).
4. **Invariantes / reglas no negociables** (auth/host en Laravel, inmutabilidad de `punches`, etc.).
5. **Próximos pasos y bloqueos conocidos**.