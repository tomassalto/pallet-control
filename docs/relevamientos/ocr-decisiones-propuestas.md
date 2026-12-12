# OCR — decisiones concretas propuestas

**Fecha:** 2026-12-11 · **Base:** `214eedc4cc16cedc6ce42f62e2062715264037b2` (PR #18).
**Estado:** recomendaciones pendientes de aprobación; no implementación ni publicación.

Aplica la propuesta [OCR v1.2 consolidada](ocr-recuperacion-propuesta.md).
D1–D10 son etiquetas de esa propuesta; no son decisiones vigentes de
DECISIONES.md. Aprobar el diseño no autoriza commit/push/PR, merge, deploy,
migraciones, detención de workers ni operaciones productivas.

## Recomendación por decisión

| ID | Recomiendo | Consecuencia o límite que hay que aceptar |
|---|---|---|
| D1 | Incluir H-054 y H-055 juntos. Cinco estados explícitos (pendiente, encolado, ejecutando, completado, fallido), UUID de generación, error saneado y contador durable: cuatro columnas aditivas. Exponer el UUID, sin contador ordinal de intento alternativo. | El timestamp marca éxito sólo para ejecuciones nuevas. Toda escritura nueva respeta intento, estado, processed_at NULL y pedido abierto. La migración y el contrato requieren tests reales. |
| D2 | Responder 200 idempotente cuando la foto ya está encolada/ejecutando, con already_queued=true y estado efectivo real. No crear intento ni job adicional por ese request. Mantener 409 para completado y pedido done; 404/429 conservados. | Repetir la acción no acelera el job; la recuperación de una cola trabada queda en D4. Documentar junto a D-025 el cambio de contrato. |
| D3 | Un OCR exitoso con cero EANs es completado, sin error y sin nuevo escaneo por esta ruta. | Un resultado vacío no se confunde con fallo. No se agrega reescaneo ilimitado de resultados ya terminados. Cualquier cambio futuro de esa política es otro alcance. |
| D4 | Barrido supervisado cada 60 s, vencimiento tras 360 s sin progreso, runner único y máximo de 3 recuperaciones automáticas por intención manual. Encolado reutiliza UUID; ejecutando recibe uno nuevo. Agotamiento deja fallido/recovery_exhausted visible y una señal técnica saneada. | Son valores iniciales propuestos: no garantizan recuperación en seis minutos. Con cola cargada puede haber redespacho o una llamada paga adicional. El contador se conserva al rotar UUID; los dos intentos de cola se mantienen separados. La pantalla conserva su corte de sondeo de 5 min y permite volver a consultar; no declara fallido un trabajo sólo por ese corte. |
| D5 | No modificar ni reclasificar fotos históricas automáticamente. Con processed_at informado quedan completadas efectivas y 409, aunque ocr_data sea null. Inventario opcional de sólo lectura con conteos/IDs y sin extractos crudos. | Este bloque corrige fallos futuros; no recupera las fotos antiguas ambiguas. Si se necesita recuperar alguna, preparar una acción administrativa explícita, auditada y separada, preservando la evidencia. |
| D6 | Mantener D-031: no escribir resultados ni metadatos OCR en pedidos done, y excluirlos del barrido. No ampliar permisos para resolver un estado visual. | Puede quedar un estado activo sin terminar mientras el pedido está cerrado. La UI debe explicar que requiere reapertura; tras una reapertura auditada, consulta/barrido reconcilian según antigüedad. Probarlo antes de cerrar el bloque. |
| D7 | Sanear todos los campos y eventos nuevos: códigos controlados, IDs/clase cuando corresponda, sin mensaje crudo del proveedor, secretos, rutas, headers ni payload. Mantener como bloque separado el saneamiento integral del ocr_log existente. | No declarar protección global de logs ni exposición productiva comprobada. El riesgo de los textos existentes sigue abierto y visible. Tampoco volcar muestras crudas en el inventario de D5. |
| D8 | Reintento manual confirmado sólo desde fallido/pendiente; conservar el throttle 10,1 vigente y advertencia de costo. Sin nuevo límite vitalicio por foto. Reiniciar el presupuesto automático sólo al aceptar una intención manual nueva. | No existe un tope global de llamadas/gasto. Un usuario puede volver a intentar al fallar; aumentar restricciones exige una decisión de producto separada. |
| D9 | Exigir evidencia de topología y un procedimiento que asegure la salida efectiva de todos los workers viejos antes de admitir trabajos nuevos. Recomiendo congelar disparos, drenar o detener efectivamente workers previos y verificar el cierre; no aceptar baja actividad como sustituto. | **Precondición todavía no acreditada.** El repo muestra web/worker bajo supervisor en la imagen candidata, pero no prueba los servicios ni el rollout de Render. Verificación remota de sólo lectura y ejecución operativa requieren alcances autorizados propios. No declarar listo para implementar/desplegar mientras falte resolverla según el diseño. |
| D10 | Hacer obligatoria la guarda legada del worker nuevo: payload sin UUID escribe sólo con ocr_status NULL y processed_at NULL, bajo la misma autoridad de pedido. Proteger también logs incrementales y evitar trabajo del proveedor cuando ya se sabe que el job fue superado. | Protege esas escrituras, pero no convierte al worker viejo en seguro ni prueba una sola llamada externa de jobs legados. Mantener D9 y tests de mezcla/duplicados, incluidos rechazos tardíos. |

## Valores y alcance de la evidencia

- El simulador original se conserva byte a byte: 54 checks sobre un modelo
  secuencial por pasos, T_STALE=300 y MAX_RECOVERIES=3. No acredita el
  intervalo de 60 s ni el umbral propuesto de 360 s en runtime.
- El corte de polling actual es 300 s; D4 puede recuperar después. La UI
  debe distinguir demora de fallo y poder consultar el estado al volver.
- Reclamar una ejecución y escribir con guardas evita determinadas
  duplicaciones y resultados viejos; no hay promesa de exactly-once ante
  proveedor externo, reintento, crash o worker legado.
- No se ejecutaron migraciones, OCR real, tests de producto, PostgreSQL ni
  despliegues en esta consolidación. Los checks de PR #18 acreditan esa
  base y se importan como evidencia externa, no como tests de OCR nuevo.

## Orden recomendado tras resolver las decisiones

1. Registrar sólo lo que el usuario apruebe en DECISIONES, manteniendo la
   precondición D9 explícita y sin inventar datos del dashboard.
2. Resolver la verificación de topología y el plan de transición con
   alcance de lectura autorizado; no ejecutar la transición productiva.
3. Preparar un bloque backend (esquema, trigger/job/barrido y pruebas) y
   un bloque frontend dependiente (estado, demora, error y reintento),
   ambos sin commit por Devin. Son partes de un único cambio de contrato;
   no se habilita parcialmente en producción.
4. Exigir tests de PostgreSQL con procesos concurrentes y proveedor
   ficticio, SQLite, Vitest y compatibilidad legado/rollback. La revisión
   del SQL debe cerrar las carreras y guardas enumeradas en el anexo de
   consolidación; el simulador no las sustituye.
5. Publicación, merge y ventana productiva siguen sujetos a sus
   autorizaciones independientes y al runbook de recuperación.

**Recomendación de aprobación:** D1–D8 y D10 como diseño, más el criterio
preventivo D9; dejar asentado que la topología todavía es una incógnita,
no una decisión humana que pueda dar por verificado el despliegue.
H-054/H-055 siguen abiertos hasta implementar y acreditar el cambio.
