# DM-2 — Archivo administrativo preservador de categorías

## Estado y autoridad

| Nivel | Estado |
| --- | --- |
| Producto | Dirección aprobada el 2026-12-14. D1, D2 y D3 aprobadas el 2026-12-15 ([registro](07-decisions.md#dm-2--decisiones-finales-de-archivo-administrativo)). |
| Implementación | Archivo y reactivación operacionales, desplegados en producción. |
| Aceptación | **PASS local de DM-2 y Gate H-1.** [Evidencia](05-testing.md#dm-2--archivo-administrativo-de-categorías). Aceptado en staging, [nivel 3](05-testing.md#g05e--migración-y-aceptación-en-staging), y desplegado en producción, [nivel 4](05-testing.md#g05f--despliegue-y-cierre-en-producción), donde no se ha archivado ninguna categoría de prueba. Las nueve categorías reales se archivaron el 2026-12-31, ocho de ellas tras [A3](05-testing.md#a3--producción-y-cierre-del-archivo-de-categorías). |

Contrato de partida: [documento 39 §8](39-competitive-history-deletion-guards.md#8-reconciliación-de-adr-063-y-manifests),
caso B4 y comparación de mecanismos, y su tabla de decisiones de §12.
ADR-063 no cambia. La anulación sigue NO AUTORIZADA. Archivar no oficializa,
no retira participantes, no anula resultados y no equivale a `is_public=false`.

## Problema que resuelve

Con c3 activo, el primer manifest hace la categoría físicamente indeleble
aunque no se haya jugado ningún partido. Sin una salida preservadora, una
categoría abandonada seguiría en el trabajo activo, retendría pistas y, como
D07 opera por campeonato, podría bloquear la Liga de sus categorías hermanas.

## Contrato implementado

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
- `category_archive_event_matches` registra cada partido aplazado, con su
  estado, fecha y pista anteriores por valor. Su FK al partido impide perder
  esa referencia por borrado. Las dos tablas tienen triggers contra UPDATE y DELETE
  ordinarios. ID y nombre de actor se preservan por valor.
- Cada aplazamiento añade una revisión `admin_status_changed` con motivo,
  evento real y UUID de operación común. El writer valida actor, categoría,
  partido, transición y fechas/pista contra la evidencia del evento. El
  esquema y las revisiones anteriores de partidos se conservan.
- El servicio verifica la alternancia de acciones. `archived_at` coincide
  exactamente con el instante del último archivo vigente. E6 y D07 comprueban
  la proyección bajo bloqueo antes de decidir.
- Los eventos de archivo son historia administrativa durable. El lector E6 los
  clasifica como evidencia protegida y el borrado ancestral los respeta.

El DDL local es aditivo. Crea las tablas y triggers y añade la proyección
nullable con `ALGORITHM=INSTANT`. Usa un PDO dedicado, lock asesor por esquema,
límite de espera de metadata y el journal durable de revisiones con identidad
DM-2 propia. Un DDL parcial o un esquema presente sin registro de Laravel
requiere inspección y recuperación manual forward-only conforme a ADR-041.
No se reejecuta ni se compensa automáticamente. El [procedimiento
remoto](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate)
es común al de c2/c2b y está aplicado en staging y en producción. La activación debe cubrir todos los
writers: un binario anterior ignora el archivo y no reconoce las revisiones
con causa de archivo. El rollout debe impedir escrituras mixtas y preservar
el esquema y la evidencia si hay que volver temporalmente a un binario previo.

### Operaciones

Archivar y reactivar siguen el patrón de la retirada: previsualización de
solo lectura con impacto y bloqueos, y confirmación con huella, actor y motivo,
en una raíz transaccional propia.

| Operación | Archivar | Reactivar |
| --- | --- | --- |
| Precondiciones | Categoría viva no archivada. Sin partidos en `submitted`/`under_review`, [reportes sin resolver](#reportes-históricos-y-trabajo-pendiente) ni reprogramaciones `submitted`: se resuelven antes por los flujos existentes. | Categoría archivada. Campeonato y temporada vivos. |
| Efecto | Fija `archived_at` y escribe el evento. Aplaza el conjunto de partidos futuros `scheduled` sin historia que impida el cambio y libera su ocupación mediante el índice existente. Un impedimento rechaza el archivo completo. | Limpia `archived_at` y escribe el evento. No restaura automáticamente partidos liberados: se reprograman por la edición administrativa, que vuelve a adquirir ocupación. |
| Locks | Prefijo E6 y locks de competición. Después se bloquean en orden las pistas de los partidos a aplazar y se valida el actor. La liberación usa el índice de ocupación vigente. | Mismo prefijo de competición. La reactivación no toma locks de pista. |

MariaDB 11.4 puede esperar en la referencia a `Venue` al cambiar el estado
del partido. El archivo usa los locks ordenados del servicio de ocupación
para que adquisición y liberación compartan la misma disciplina. Tras
bloquear las pistas, la captura adicional de revisiones lee las filas de
competición que la raíz ya bloqueó y verifica su contexto en READ COMMITTED.

### Reportes históricos y trabajo pendiente

Un reporte `submitted` o `conflict` impide archivar salvo en dos casos:

- su partido está `validated`: el resultado ya lo resuelve, con la misma regla que
  la retirada y las [incidencias de Liga](42-league-incidents-and-withdrawal-administration.md);
- lo cerró una [resolución de incidencia](#interacción-con-g04).

Ambos estados son normales en un partido validado. Tras resolver una discrepancia,
los dos reportes siguen en `conflict`. Si la organización valida un partido con un
solo reporte sin respuesta, este sigue en `submitted`. No se exige que coincidan
los tanteos ni que exista una revisión, porque hay resultados legítimos anteriores
al diario. El archivo no modifica ningún reporte.

El estado del partido se lee bajo los bloqueos de la operación y forma parte de la
huella. Si el partido deja de estar validado tras la previsualización, la
confirmación se rechaza. Los reportes sin cerrar de partidos `scheduled`,
`postponed` o `cancelled` siguen impidiendo el archivo.

Hasta A1, el criterio miraba solo el estado del reporte y bloqueaba categorías ya
terminadas. [Defecto y pruebas](05-testing.md#a1--archivo-de-categorías-con-reportes-ya-resueltos).
La corrección está en producción desde el 2026-12-31.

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

Archivar admite resultados validados, categorías con Liga oficial, con Copa
oficial o con ambas si las restantes guardas permiten la operación.
Los resultados y versiones oficiales conservan su estado, snapshots y digest.
Una clasificación no oficial sigue sin oficializarse. Se conservan las
contribuciones genuinas a categoría, campeonato, temporada e histórico, según
las reglas vigentes. E4 y E5 conservan su alcance.

### Lectores y superficies

- Blade: el listado separa categorías activas y archivadas. Vista histórica de
  solo lectura con eventos, actor y motivo. Acciones de archivar y reactivar,
  ambas con previsualización.
- API pública y privada: `archived_at` UTC o nulo en las representaciones de
  categoría. Los workflows de participante devuelven `category_archived`; el
  calendario de participación y las acciones pendientes excluyen las archivadas.
  Los partidos históricos permanecen accesibles y la visibilidad efectiva sigue
  dependiendo de los tres niveles editoriales.
- React: indicador «Archivada» en categoría, listado de campeonato y partido,
  con navegación histórica y sin controles deportivos incompatibles.
- Permisos: administrador activo (`auth` + `IsAdmin`). Sin API administrativa
  en la versión mínima.

## Pruebas de aceptación

Sobre MariaDB desechable con datos sintéticos:

1. Archivar y reactivar con y sin manifests, resultados, retiradas y versión
   oficial. Comparación de la evidencia y de sus relaciones antes y después.
2. Rechazo de cada writer de la tabla de guardas, sin DML.
3. Liberación de ocupación y nueva reserva de esos horarios por otra
   categoría. Una reactivación no recupera el horario.
4. D07 con una categoría archivada con genesis y manifest: genera las
   hermanas y deja la archivada intacta.
5. E6: categoría archivada con evidencia rechazada en D01–D06. Sin evidencia,
   el borrado sigue la política vigente.
6. Precondiciones: reportes pendientes, conflictos y reprogramaciones
   `submitted` impiden archivar. Los reportes de partidos validados no.
7. Carreras en ambos órdenes contra reporte de jugador, edición administrativa,
   confirmación de retirada, D07, D08, borrado de categoría y la operación
   inversa.
8. Huella caducada, motivo ausente, usuario no administrador e inactivo.
9. Coherencia entre `archived_at` y los eventos, y rechazo de UPDATE o DELETE
   ordinario sobre los eventos.
10. Regresión de Resources públicos, privacidad de menores y rankings.

## Decisiones aprobadas el 2026-12-15

| Decisión | Contrato |
| --- | --- |
| D1 · Reservas | Alternativa A. Aplazar el conjunto autorizado en la misma transacción que evento, revisiones y proyección. La reactivación no recupera ocupación. Las revisiones protegen los fixtures frente a regeneración destructiva según E3. |
| D2 · Visibilidad | Alternativa A. Consultar la categoría archivada como histórica, con el indicador «Archivada» y la visibilidad efectiva habitual. |
| D3 · Resultados | Alternativa A. Admitir archivo con resultados validados, oficiales o no, bajo las demás guardas. Conservar la oficialidad y el histórico íntegros. |


## Interacción local con B2.c3+c4

D07 instrumentado mantiene el mismo filtro bajo bloqueo. Conserva íntegros
los manifests y demás evidencia de las categorías excluidas. Una revisión de
archivo de un fixture acreditado puede guardar el manifest y conserva
`archive_event_id` como causa. El loader reconoce el archivo como impedimento
para una nueva oficialización. [Contrato operativo](36-league-provenance-and-official-evidence.md#b2c3c4--implementación-local).

## Interacción operacional con B3

La emisión y reapertura de Liga v2 respetan el mutex de categoría. Si el
archivo se confirma primero, la emisión rechaza la categoría archivada. Si
la emisión se confirma primero, el archivo recalcula su previsualización y
rechaza la huella anterior. DM-2 permite archivar una Liga oficial a partir de
una previsualización vigente y con los requisitos de archivo satisfechos. La
visibilidad pública sigue dependiendo de la rama competitiva.
[Validación B3](05-testing.md#g03-b3--activación-operacional-de-liga-v2).

## Interacción con Copa B4.1

La generación desde Liga oficial y la renuncia de Copa rechazan una categoría
archivada. El archivo incluye la evidencia de Copa en su huella E6, de modo que
una renuncia o un cuadro confirmados antes invalidan una previsualización
anterior. Ambos órdenes se validan con esperas InnoDB reales.
[Validación B4.1](05-testing.md#g03-b41--copa-desde-la-liga-oficial).

## Interacción con Copa B4.2

La retirada de Copa y DM-2 comparten el bloqueo de categoría. Si se confirma
la retirada primero, la huella de archivo se invalida. Si el archivo se
confirma primero, la retirada exige una nueva consulta y queda indisponible
mientras la categoría siga archivada. El archivo conserva la evidencia, el
cuadro y los resultados. Una reserva futura en un partido protegido por
retirada o resolución bloquea su liberación mediante DM-2, conforme a la
guarda de reservas con historia. Las fases generadas con una resolución
conocida carecen de reserva. Las solicitudes de reprogramación preexistentes
conservan el tratamiento de DM-2.
[Validación B4.2](05-testing.md#g03-b42--retiradas-de-copa).

## Interacción con Copa B4.3

El cargador interno de Copa v2 comprueba el archivo después de bloquear
la categoría y lo devuelve como impedimento de disponibilidad. La
reconstrucción histórica trabaja con evidencia de solo lectura y puede
verificar los eventos DM-2 ya vinculados a las revisiones del partido.
Con B4.3b, la emisión y la reapertura de Copa v2 rechazan una categoría
archivada (`CategoryArchivedException`) y la vista previa de archivo queda
obsoleta si una emisión o reapertura se confirma antes. Ambos órdenes están
acreditados con procesos concurrentes. El archivo conserva la versión v2,
que sigue verificando, y la clasificación de impacto del archivo usa la
protección de tercer puesto de Copa v2.
[Contrato B4.3b](41-cup-withdrawals.md#7-b43b--agregado-oficial-de-copa-v2).

B4.3c aplica estas restricciones desde las rutas ordinarias de Blade.
El modo archivado conserva la consulta de la versión oficial y distingue
resoluciones y reservas anteriores. Una versión v2 archivada sigue
publicándose si la rama de competición cumple la visibilidad efectiva.

## Interacción con G0.4

Los reportes y las solicitudes cerrados por una resolución de incidencia de
Liga ya no bloquean el archivo como pendientes. Las resoluciones cuentan como
historia protegida al liberar reservas. Ni la resolución de incidencias ni la
retirada de Liga admiten categorías archivadas.
