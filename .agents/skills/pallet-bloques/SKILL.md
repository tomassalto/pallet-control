---
name: pallet-bloques
description: Abrir, ejecutar y cerrar bloques de Pallet Control con contexto selectivo, gates y continuidad documental. Usar para implementación, revisión y consolidación; una consulta informal no exige registro de cierre.
---

# Bloques de Pallet Control

## Abrir

1. Ejecutar `node tools/contexto-proyecto.mjs` desde la raíz. Confirmar rama/SHA,
   cambios ajenos y alcance antes de elegir base. No descartar cambios ni cambiar
   de rama para obtener un árbol limpio.
2. Clasificar por ROUTER y leer normas por ID con
   `node tools/contexto-proyecto.mjs --ids ID,ID`. Añadir las D/H pertinentes,
   DOMINIO/PRODUCTO si cambia comportamiento e instrucciones locales de la ruta.
3. Expresar objetivo, límites, riesgos, criterios y gates proporcionales.
   Si hay GAP teórico, detener la parte afectada según gobierno.

## Ejecutar

- Mantener PLAN como estado actual; leer historial si explica la tarea.
- Tratar informes externos como evidencia con fecha, origen, hash y alcance;
  no convertir una afirmación heredada en verificación propia.
- Aplicar autorización existente. Esta skill no concede acceso a servicios,
  migraciones, backups reales, publicación, merge ni deploy.
- Actualizar documentación cuando cambie estado, decisión, alcance, riesgo o
  resultado; consolidar antes del cierre, sin registrar cada edición menor.

## Cerrar y entregar continuidad

Leer [el contrato](../../../docs/CONTRATO-BLOQUES.md) al registrar un bloque.
Crear un JSON en `docs/bloques/`, enlazarlo desde EJECUCION, actualizar documentos
afectados y justificar no aplicables. Campos y ejemplo están en el contrato.

Registrar hora real con offset y zona, base, normas aplicadas, archivos cubiertos,
evidencia y checks ejecutados; dejar pendientes explícitos. No registrar CI futuro
como éxito ni crear commits sólo para anotar su propio run. Entregar resultado,
validación, límites y siguiente paso concreto.

Ejecutar los comandos de cierre de AGENTS y gates de la ruta. Si el alcance sólo
permite evidencia fuera del repo, entregar informe saneado y declarar consolidación
pendiente; no modificar documentación sin autorización.

Preferencia del usuario: SWE-2 Flash High para ejecución cotidiana si su plan lo
permite; Gemini 3.8 Flash es alternativa para probar/revisar. No es garantía de
calidad ni sustituye gates. La selección efectiva ocurre en Devin, fuera de la skill.
