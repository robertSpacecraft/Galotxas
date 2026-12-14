# DM-2 — Archivo administrativo preservador de categorías

## Estado y autoridad

| Nivel | Estado |
| --- | --- |
| Producto | **Dirección APPROVED** el 2026-12-14: archivo no destructivo y reversible ([registro](07-decisions.md#g03--continuidad-de-liga-v2-dp-1-dm-2-y-e1e5)). |
| Diseño técnico | **PROPOSED.** Este documento concreta una implementación mínima. Las decisiones abiertas están en [Decisiones pendientes](#decisiones-pendientes-del-usuario). |
| Implementación | No iniciada. Sin PHP, migraciones ni pruebas. |
| Aceptación | Pendiente. **Gate H-1 vigente:** ningún writer de manifests se activa hasta implementar y verificar este archivo. |

Contrato de partida: [documento 39 §8](39-competitive-history-deletion-guards.md#8-reconciliación-de-adr-063-y-manifests),
caso B4 y comparación de mecanismos, y su tabla de decisiones de §12.
ADR-063 no cambia. La anulación sigue NO AUTORIZADA. Archivar no oficializa,
no retira participantes, no anula resultados y no equivale a `is_public=false`.

## Problema que resuelve

Con c3 activo, el primer manifest hace la categoría físicamente indeleble
aunque no se haya jugado ningún partido. Sin una salida preservadora, una
categoría abandonada seguiría en el trabajo activo, retendría pistas y, como
D07 opera por campeonato, podría bloquear la Liga de sus categorías hermanas.

## Propuesta mínima

### Alcance

- Unidad: **categoría**. Campeonato y temporada conservan sus estados actuales
  (`cancelled` incluido), sin equivalencia con el archivo.
- Archivar es ortogonal a `CategoryStatus` (`pending`/`active`) y a
  `is_public`. No se añade `archived` al enum ni se reutiliza `pending`.
- Si una categoría no tiene evidencia protegida, la previsualización indica
  que el borrado físico P1/P2 está disponible. El archivo está pensado para
  categorías que E6 no permite borrar.

### Persistencia

- `categories.archived_at` nullable: proyección del estado vigente, leída bajo
  el lock de categoría por todos los guards.
- Tabla append-only `category_archive_events`: `category_id` (FK RESTRICT),
  `action` (`archived`/`reactivated`), actor administrador conocido, motivo
  obligatorio, huella de la previsualización confirmada y `recorded_at` UTC.
  Sin `updated_at` ni borrado ordinario.
- Si se aprueba la liberación de reservas (decisión 1), una tabla hija
  `category_archive_event_matches` registra cada partido liberado, con su
  estado, fecha y pista anteriores por valor.
- Cada cambio de estado de un partido reutiliza el evento existente
  `admin_status_changed` de `game_match_result_revisions`, con un motivo que
  referencia el evento de archivo. **No hay ALTER** sobre la tabla de
  revisiones ni sobre sus CHECK.
- El servicio verifica la coherencia: `archived_at` no nulo si y sólo si el
  último evento es `archived`.
- Los eventos de archivo son historia administrativa durable. El lector E6 los
  clasifica como evidencia protegida y el borrado ancestral los respeta.

DDL CREATE-only más un ADD COLUMN nullable sobre `categories`, con preflight y
recuperación de ADR-041. Su procedimiento remoto se trata junto al de c2/c2b.

### Operaciones

Archivar y reactivar siguen el patrón de la retirada: previsualización de
solo lectura con impacto y bloqueos, y confirmación con huella, actor y motivo,
en una raíz transaccional propia.

| Operación | Archivar | Reactivar |
| --- | --- | --- |
| Precondiciones | Categoría viva no archivada. Sin reportes pendientes (`submitted`/`under_review`), conflictos ni reprogramaciones `submitted`: se resuelven antes por los flujos existentes. | Categoría archivada. Campeonato y temporada vivos. |
| Efecto | Fija `archived_at` y escribe el evento. Reservas según la decisión 1. | Limpia `archived_at` y escribe el evento. No restaura automáticamente partidos liberados: se reprograman por la edición administrativa, que vuelve a adquirir ocupación. |
| Locks | Prefijo E6: Championship → Category → partidos. Liberar ocupación no necesita locks de pista. | Mismo prefijo. Sin adquisición de pistas. |

### Guardas mientras la categoría está archivada

Se reutilizan los puntos de inserción de G0.2c, que ya serializan por
categoría, con un rechazo estable («La categoría está archivada»).

| Operación | Comportamiento |
| --- | --- |
| Reportes, confirmaciones y reprogramaciones de jugadores | Rechazo. |
| Edición, validación, corrección, reset y resolución administrativa de partidos | Rechazo. Para corregir se reactiva, con su traza. |
| Altas y bajas de entradas, equipos e inscripciones de categoría | Rechazo. |
| Retirada: previsualización y confirmación | Rechazo. |
| Oficialización y reapertura de Liga o Copa | Rechazo. Las versiones oficiales existentes se conservan íntegras. |
| D08–D10 de Copa | Rechazo. |
| D07 de Liga del campeonato | La categoría archivada **queda fuera** del conjunto reemplazado: se bloquea pero no se evalúa ni se modifica, y su genesis no activa DP-1. Las hermanas pueden generarse. |
| Borrado de categoría y ancestros (D01–D06) | Sin cambio: decide E6. Los eventos de archivo cuentan como evidencia protegida. |
| Edición de metadatos no deportivos (nombre, imagen, `is_public`) | Permitida. El cambio de modalidad mantiene su rechazo por dependencias. |

### Resultados y rankings

Archivar no modifica partidos con resultado ni sus revisiones. Los rankings de
temporada e histórico siguen incluyendo los resultados validados genuinos,
como ahora. La clasificación de la categoría archivada se calcula igual, pero
no es oficial. E4 y E5 no cambian.

### Lectores y superficies

- Blade: el listado separa categorías activas y archivadas. Vista histórica de
  solo lectura con eventos, actor y motivo. Acciones de archivar y reactivar,
  ambas con previsualización.
- API pública y privada: campo `archived_at` en los Resources de categoría. Las
  acciones de jugador sobre partidos de una categoría archivada no se ofrecen.
- React: indicador de archivo y ausencia de acciones, según la decisión 2.
- Permisos: administrador activo (`auth` + `IsAdmin`). Sin API administrativa
  en la versión mínima.

## Pruebas de aceptación

Sobre MariaDB desechable con datos sintéticos:

1. Archivar y reactivar con y sin manifests, resultados, retiradas y versión
   oficial. Todas las filas se conservan, con recuentos exactos antes y
   después.
2. Rechazo de cada writer de la tabla de guardas, sin DML.
3. Liberación de ocupación y nueva reserva de esos horarios por otra
   categoría. Una reactivación no recupera el horario.
4. D07 con una categoría archivada con genesis y manifest: genera las
   hermanas y deja la archivada intacta.
5. E6: categoría archivada con evidencia rechazada en D01–D06. Sin evidencia,
   el borrado sigue la política vigente.
6. Precondiciones: reportes pendientes, conflictos y reprogramaciones
   `submitted` impiden archivar.
7. Carreras en ambos órdenes contra reporte de jugador, edición administrativa,
   confirmación de retirada, D07, D08, borrado de categoría y la operación
   inversa.
8. Huella caducada, motivo ausente, usuario no administrador e inactivo.
9. Coherencia entre `archived_at` y los eventos, y rechazo de UPDATE o DELETE
   ordinario sobre los eventos.
10. Regresión de Resources públicos, privacidad de menores y rankings.

## Decisiones pendientes del usuario

| # | Decisión | Opciones | Recomendación |
| --- | --- | --- | --- |
| 1 | Reservas de pista de partidos sin disputar | A: archivar pasa a `postponed` los `scheduled` con fecha futura y sin evidencia, con revisión `admin_status_changed`, y libera la ocupación. B: archivar no toca partidos y las reservas siguen ocupando. C: exigir antes la eliminación del calendario, imposible con manifests. | **A.** Es una sola operación trazada y libera las pistas. Coste: crea revisiones durables, la reactivación no restaura horarios y, por E3, esos partidos ya no se regeneran: se reprograman uno a uno. |
| 2 | Visibilidad pública | A: visible como histórica, marcada «Archivada», con `is_public` como control editorial. B: oculta al público mientras esté archivada. | **A.** Conserva la consulta histórica sin crear una segunda vía de ocultación. |
| 3 | Archivar categorías con resultados validados sin oficializar | A: permitido, con clasificación visible como no oficial. B: sólo sin resultados validados. | **A.** Cubre el abandono a mitad de competición sin anular resultados. Con B, esa categoría se quedaría sin salida. |

El resto de la propuesta deriva de decisiones ya aprobadas y no requiere
aprobación adicional antes de implementar.
