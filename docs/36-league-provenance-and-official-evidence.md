# Procedencia de Liga y evidencia oficial v2 — G0.3-B2.c

## Estado, autoridad y alcance

B2.c1 establece el contrato. B2.c2 implementa y valida localmente el esquema
vacío de tres tablas. B2.c2b implementa localmente la tabla de revisiones,
writers y precondiciones. Los writers de procedencia, loader y agregado
oficial v2 de c3–c6 siguen pendientes. E1–E5 quedaron aprobadas como
decisiones de producto el 2026-12-14, sin implementación. E6 está aprobada por ADR-063, con avances y validación por operación
en el [documento 39](39-competitive-history-deletion-guards.md#estado-por-operación).
P1/P2 fueron aprobadas por el [registro E6-A](07-decisions.md#g03-e6--p1p2-aprobadas-y-condiciones-de-diseño-e6-a).
Las secciones de diseño y autorizaciones históricas se leen en su contexto.

Fuentes: [decisiones](07-decisions.md), ADR-063 (E6, supersesión limitada de
la consecuencia de borrado de ADR-062), ADR-062 (resto de retirada), ADR-041
(migraciones), ADR-048/049/050 (agregado oficial, mutex y v1) y ADR-057
(identidad competitiva); [dominio](01-domain.md) y [pruebas](05-testing.md).
La revisión de c1 no requirió cambios en `backend/`, `frontend/` ni
`knowledge/`. C2 sólo añade persistencia vacía y seguridad de migración en
backend; API, presentación y conocimiento canónico del deporte se preservan. La evidencia interna no crea una sección pública o CMS.

Inspección de implementación: [generación](../backend/app/Services/GenerateLeagueScheduleService.php),
[resultados](../backend/app/Services/MatchResultService.php),
[digest v1](../backend/app/Services/OfficialResultSourceDigestService.php),
[persistencia oficial](../backend/database/migrations/2026_09_03_000000_create_category_official_results_tables.php)
y [persistencia de retirada](../backend/database/migrations/2026_11_08_000000_create_category_entry_withdrawals_tables.php).

## B2.c2b — etapa 1 CREATE-only, autorización independiente

El usuario autorizó exclusivamente una tabla vacía de revisiones, ejecutor y
journal propios, seguridad local/aislada, pruebas y adaptaciones del harness.
Contrato de implementación y límites: [documento 37](37-result-revision-persistence.md).
El SQL exacto de esta etapa está allí enlazado; las estructuras conceptuales de
c1 siguientes no sustituyen ese candidato corregido. No se modifica c2 ni se
activan writers, E6, P1/P2, tokens, backfill o recuperación. Resultados reales:
`05-testing.md`, apartado B2.c2b etapa 1. La frontera remota permanece bloqueada.

## B2.c2b — etapa 2 local de writers y precondiciones

**Actualización de alcance c2b etapa 2:** el usuario autoriza por separado
writers transaccionales y precondiciones administrativas obligatorias (D1),
con preservación de autoría en calendario puro (D2). La adenda final del diseño
prevalece: raíz exclusiva RC para `updateFromAdmin`, sin nuevos shared locks
de campeonato. Implementación local y límites:
[documento 38](38-result-revision-writers.md). No se activan guards de borrado
E6, P1/P2, c3 ni operaciones remotas. Los apartados históricos de c1/c2 y
etapa 1 no sustituyen esta autorización ni acreditan sus pruebas operacionales.

## Implementación local B2.c2 — fuente revisada y seguridad de ejecución

El paquete externo recibido se leyó completo y se verificó antes de codificar:

| Artefacto | SHA-256 de los bytes originales |
| --- | --- |
| Diseño técnico revisado Codex, baseline `3a36693` | `c6b948c90fddd3152e3114ec05d29ee16d0375bd67ff6a0c8e6015bbe8013a84` |
| Auditoría independiente final Claude | `dc417136eaa98c4c5b8c2e37368a2fec6842ef5fdf0bf675fe433d8fe0a3bc63` |
| Handoff de implementación | `a72753117ad8c4024f5424d2780b3fbd40af25bed644e7144b7564d396f2fc63` |

El dictamen recibido fue **GO WITH CONDITIONS para implementación local**;
no era aceptación SQL ni autorización remota. Se incorporan N-1 (sin replay),
N-2/N-3 (journal configurable y durable), N-4 (observabilidad remota sólo
como requisito documental) y el harness histórico. La autorización expresa
posterior del usuario prevalece sobre las prohibiciones de inicio históricas
que describían c1 y la aprobación de ADR-063.

### DDL ejecutable y representación efectiva

La migración
[`2026_11_14_000000_create_league_provenance_tables.php`](../backend/database/migrations/2026_11_14_000000_create_league_provenance_tables.php)
ejecuta exactamente los tres CREATE del diseño revisado, en este orden:

| Tabla y DDL literal | Claves y protección principales |
| --- | --- |
| [league_category_geneses](../backend/database/schema/league-provenance/league_category_geneses.sql) | Una genesis por categoría; clave candidata `(id, category_id, genesis_digest)`; FK de categoría `CASCADE`, por lo que genesis sola permite borrado. |
| [league_generation_manifests](../backend/database/schema/league-provenance/league_generation_manifests.sql) | Unicidad categoría/secuencia y categoría/run; FK triple a genesis y autorreferencia por categoría/secuencia/digest anterior; predecesor inmediato obligatorio desde secuencia 2. Categoría y genesis `RESTRICT`. |
| [category_entry_withdrawal_observations](../backend/database/schema/league-provenance/category_entry_withdrawal_observations.sql) | Una observación por retirada; FK triple a genesis y a manifest con digest, FK restrictiva a retirada y categoría; nulos explícitos según contexto/origen. |

Todas las FK nuevas usan `ON UPDATE RESTRICT`. No hay ALTER histórico,
backfill ni tablas de c2b/c5. Los tres CREATE incluyen todos sus índices,
constraints y un mismo comentario `galotxas:g03-b2c2:<token aleatorio 128 bits>`.
Los SHA-256 de los tres SQL literales están fijados en el ejecutor y se
comprueban antes del DDL. Sólo se sustituye el token ilustrativo del comentario.

Los archivos contiguos `*.effective.sql` conservan el SHOW CREATE TABLE de
MariaDB 11.4.10 revisado contra el candidato. La verificación compara el texto
efectivo completo, normalizando sólo el token, el contador AUTO_INCREMENT de
tabla y el terminador. Se verifican por separado las acciones y el orden de
columnas FK en `information_schema`: MariaDB omite `RESTRICT` por defecto,
expresa `BINARY` como cast binario y elimina declaraciones redundantes de
collation heredada, sin cambiar semántica. Una representación distinta falla
cerrado; no se regenera ni se acepta automáticamente el archivo esperado.

Actores: exclusivamente `user` con ID histórico/nombre por valor o `system`
con clave identificable minúscula, con CHECK bidireccional y sin FK nueva a
usuarios. Discriminantes y hashes usan comparación binaria; payload LONGTEXT
`utf8mb4_bin` con JSON_VALID; timestamps UTC DATETIME(6), sin defaults ni
updated_at. SQL exige versiones de confirmación positivas, no una allowlist
operacional: c3/c4 deben rechazar versiones desconocidas y comprobar
compatibilidad frontera/contexto, categoría de retirada, payload y digests.

### Sesión PDO, preflight y compensación

[`LeagueProvenanceMigration`](../backend/app/Support/Migrations/LeagueProvenanceMigration.php)
resuelve una sesión física dedicada y desprende el PDO del Connection Laravel,
incluida su referencia circular a la gramática. Todas las consultas y DDL de
esa ejecución usan directamente ese mismo PDO con excepciones; nunca pasan
por `Connection::run`, `statement`, reconexión ni retry de Laravel.

El ejecutor sólo está habilitado en `local`, `testing` y E2E verificado.
Antes de conectar valida una allowlist de host/puerto/base/usuario MariaDB sin
prefijos, URL, socket ni topologías alternativas; después contrasta la base y
usuario autenticado de la sesión. E2E admite exclusivamente `db:3306`, base y
usuario `galotxas_e2e`, dentro del Compose aislado cuya guarda exige datos de
MariaDB en tmpfs sin volúmenes persistentes. No basta cambiar APP_ENV.
Las conexiones locales de desarrollo y la preparación del directorio obligatorio
para `composer setup`/`artisan migrate` están en
[backend/README.md](../backend/README.md#preparación-local-del-journal-de-migración-b2c2).
Rechaza `--pretend` y
transacción envolvente antes de obtener el PDO. Comprueba MariaDB 11.4,
InnoDB, PK unsigned de los padres, migración previa, SQL estricto, FK y CHECK
activos, nombres de tablas/vistas ausentes y constraints sin colisiones.
Usa GET_LOCK por schema para excluir otros ejecutores cooperantes de c2.
Aplica y verifica `SESSION lock_wait_timeout=5` antes de inspeccionar metadata
y antes de cada CREATE; no cambia defaults globales. La sesión se cierra al
salir. El mutex no acredita exclusión de clientes SQL no cooperantes.

Sólo los rechazos explícitos de servidor clasificados como resultado conocido
permiten compensación de los CREATE confirmados. Un fallo de transporte,
cancelación o resultado no reconocido detiene toda operación SQL, conserva el
journal y exige inspección/recuperación explícita; no se intenta averiguar el
resultado usando una reconexión. La compensación exige esquema conocido,
marcador exacto, tabla vacía y ausencia de consumidores ajenos, en orden
observaciones → manifests → genesis. LOCK TABLES WRITE cierra la carrera
entre comprobar vacío y DROP; nunca se desactivan FK ni se borran filas.
Cualquier duda o fallo de cleanup/journal detiene la compensación. `down()`
siempre rechaza rollback; no existe API de adopción ni recuperación automática.

### Bloqueo remoto vigente

**B2.c2 está aplicada en staging desde el 2026-12-24
([G0.5e](05-testing.md#g05e--migración-y-aceptación-en-staging)) y en producción desde
el 2026-12-25 ([G0.5f](05-testing.md#g05f--despliegue-y-cierre-en-producción)).** La
guarda sigue vigente: donde no esté aplicada, un
`php artisan migrate --force` ordinario se detiene al llegar a esta migración.
No lo evitan las variables de entorno, el journal ni las credenciales.

Desde G0.5d.2, la guarda admite el destino remoto exacto solo mientras el proceso
[`withdrawals:migrate`](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate)
mantiene abierta su ventana en memoria. Implementarlo no autoriza a ejecutarlo.
La [compatibilidad con MariaDB 11.4.12](05-testing.md#g05d3--compatibilidad-del-procedimiento-remoto)
está ensayada en local.

El corte **no impide todo DDL**: `2026_11_08` es anterior, no tiene guarda y se
aplica. El estado parcial resultante [está probado](05-testing.md#estados-parciales-e-interrupciones).
El arranque sigue sin migraciones automáticas.

### Alcance exacto de las seis inyecciones de conexión

| Rama, repetida para cada CREATE | Lo que realmente se ejecuta | Garantía y límite |
| --- | --- | --- |
| KILL antes de CREATE | Se mata la conexión antes de invocar PDO::exec(CREATE); falla el intento de envío. | Un intento del runner, sin replay; preservación del journal y barrera para reintentar. No es un CREATE interrumpido mientras corre. |
| KILL después de CREATE reconocido | PDO::exec(CREATE) devuelve éxito; se mata la conexión y falla SELECT 1 antes de que el wrapper de inyección retorne al runner. | Simula una salida incierta en la frontera del wrapper, conserva la tabla y no compensa. El ACK de CREATE sí fue recibido: no reproduce pérdida real del ACK en red. |

Los seis casos invocan `runner->up()` directamente, no al Migrator Laravel.
El spy del reconnector de la conexión Laravel por defecto no recibe llamadas;
la prevención estructural se apoya además en que el ejecutor sólo usa PDO y no
entra en Connection::run/statement, que es donde Laravel podría reemitir SQL.
No se afirma cobertura de pérdida real del ACK ni KILL durante un CREATE en
curso. El comportamiento conservador de resultado incierto sí se ejercita
mediante la excepción inyectada en el wrapper.

El Migrator se prueba aparte: éxito real en bootstrap PHPUnit/E2E y registro
único; rechazo de entornos remotos con posteriores pendientes sin ejecutar.
La interrupción tras CREATE 3 usa un proceso hijo y llamada directa al runner,
con la fila migrations ausente: tampoco es un crash dentro del Migrator.

### Identidad final y compatibilidad de patch MariaDB

Se mantiene `mariadb:11.4` en los dos Compose de pruebas; no se fija ni cambia
la política de imagen. El patch exacto de esta verificación se registra con los
resultados en `05-testing.md`. Los tres CREATE y los tres `*.effective.sql`
tienen SHA-256 fijados en el ejecutor y registrados en el journal. Antes de DDL
se comprueban los seis artefactos; los tests y bootstrap E2E verifican esos
mismos bytes. La evidencia anterior a esta remediación no acredita la aceptación
de los archivos finales: se repiten foco, normal/inverso, suite backend y E2E.

La comparación íntegra de SHOW CREATE TABLE conserva su normalización limitada
anterior. Si un patch cambia su representación, falla cerrado con tabla,
versión MariaDB, hash del archivo esperado y hashes de esquema esperado/real;
no se regenera ni se flexibiliza la expectativa. Hay pruebas de diagnóstico con
una versión/representación simulada; eso no acredita compatibilidad con un
patch distinto del realmente ejecutado.

### Journal y recuperación manual

[`ExecutionJournal`](../backend/app/Support/Migrations/ExecutionJournal.php)
usa un archivo exclusivo `<token>.jsonl`, modo 0600, append-only, con
comprobación de escritura completa, fflush y fsync por evento; también sincroniza
la entrada del directorio al preparar. La configuración
`LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY` es obligatoria: directorio
absoluto, existente, legible y escribible sobre almacenamiento local persistente
bajo control del operador. No hay fallback al filesystem del contenedor.

Cada registro identifica migración, token, entorno/schema, versión/conexión
MariaDB, baseline aprobado, SHA del diseño/DDL/esquema efectivo/migración/ejecutor, timeout,
secuencia, UTC y estado. `prepared` debe quedar sincronizado antes del primer
CREATE; si falla, cero CREATE. El token y la ruta se reportan antes del DDL.
Estados: intención/confirmación de CREATE, schema verificado pendiente del
registro Laravel, fallo conocido o resultado incierto, intención de lock/DROP,
confirmación de DROP, compensación completa y recuperación requerida.
Un journal truncado, ilegible o no terminal bloquea otro intento para ese
entorno/schema, incluso si todavía no hay tablas visibles. No se borra ni
resuelve automáticamente el journal anterior.

`schema_verified_awaiting_laravel_record` acredita esquema y vacío, **no** que
Laravel haya registrado ya su migración: `Migrator::log()` ocurre después de
retornar `up()`. Una interrupción en esa frontera conserva las tres tablas y
el journal; otro `up()` rechaza los nombres existentes. Antes de la recuperación
manual se inspeccionan journal, esquema, comentarios, filas, dependencias y
`migrations`. Sólo con autorización específica se elige A (registrar una vez
la migración ya verificada) o B (retirar objetos propios vacíos y repetir con
token nuevo). No se implementa un comando de recuperación. Un journal no
terminal se conserva en un archivo de retención fuera del directorio activo
sólo tras documentar la inspección y resolución humana autorizada; no se edita
para inventar éxito ni se elimina para eludir la barrera.

Retención operacional: conservar íntegros todos los intentos junto con la
evidencia de autorización, inspección, recuperación y batch mientras sea
necesario reconstruir esta intervención; no hay purga automática. Antes de una
operación remota futura deben fijarse responsable, ubicación y retención de
archivo según ADR-041. Un filesystem efímero Railway no es válido: requeriría
volumen persistente o evidencia exportada y conservada fuera del contenedor.
G0.5d.2 implementa la segunda opción:
`withdrawals:migrate` usa directorios del contenedor y copia cada evento a la
terminal después del fsync. El operador debe conservar ese registro. No se ha
ejecutado en remoto.

Las pruebas usan directorios temporales por proceso y por escenario, creados
por `tests/bootstrap.php` y eliminados como fixtures, sin reutilizar el journal
local. E2E usa su propio directorio tmpfs configurado en Docker, con la misma
vida que el stack de datos efímeros; su bootstrap contrasta el journal, los seis
hashes SQL y el registro real del Migrator antes del seeder y Playwright. Es
una excepción de aislamiento de tests, no almacenamiento operacional.
El harness histórico desmonta las tres dependencias vacías por separado de sus
dos tablas originales, las restaura con ambos `up()`, valida esquema/vacío e
invalida `static::$allTables`. Si falla restaurar, lanza error con el estado
original y de restauración e invalida `RefreshDatabaseState::$migrated`; nunca
deja marcado como utilizable un worker con esquema incompleto.

### Metadata locks y límites operacionales

Los ensayos locales usan conexiones independientes e instrumentación
METADATA_LOCK_INFO instalada sólo en el servidor desechable de pruebas.
En 11.4.10 los CREATE ensayados fueron compatibles con los locks observados
MDL_SHARED_READ, MDL_SHARED_WRITE y MDL_SHARED_NO_READ_WRITE de ambos padres.
No se observó una espera MDL sobre esos padres; no se extrapola a otro servidor
o a toda carga concurrente. FLUSH TABLES WITH READ LOCK provocó una espera
`Waiting for backup lock` de CREATE y error 1205 alrededor de cinco segundos,
sin tabla parcial ni replay; lecturas posteriores del padre fueron compatibles.
Se liberó el bloqueo de prueba antes de compensar las tablas anteriores.

El timeout limita esperas, no una duración universal del DDL. Supervisión
externa de 30 segundos, freeze/drain, transacciones largas, backup, migrador
único y observación completa siguen siendo requisitos documentales de una
futura operación remota. N-4: si METADATA_LOCK_INFO no está disponible, el plan
remoto debe aprobar una alternativa con INNODB_TRX/PROCESSLIST y freeze
verificado; si no ofrece visibilidad suficiente se rechaza la operación. No se
implementa ese runbook en c2. Se retiró el PROCESSLIST local cuyo resultado
no se evaluaba: ejecutar esa consulta no acreditaba observabilidad ni drenaje.
Las pruebas de locks siguen consultando PROCESSLIST con comprobaciones reales.
También se retiró el flock por archivo aleatorio: el handle es privado de un
solo writer, fopen x+b ya garantiza creación exclusiva y GET_LOCK serializa
ejecutores por schema. Se conservan escritura completa, fflush, fsync de cada
evento/directorio y todas las barreras ante incertidumbre.

Resultados reproducibles: [05-testing.md](05-testing.md#g03-b2c2--implementación-local-del-esquema-de-procedencia).
E6 operacional, guards 409/flash, protección legacy, writers, revisiones y
oficial v2 siguen reservados a sus bloques posteriores. SQL 1451 en fixtures
pobladas es defensa FK, no un HTTP 409 controlado; las tablas nuevas vacías
conservan los flujos administrativos ejecutables del baseline.

## Invariantes establecidos y realidad del código

- ADR-062: conservar resultados genuinos; excluir íntegramente para ambos lados
  los partidos contra retirados de categoría/campeonato; conservarlos en
  temporada/histórico con sus pesos. Cancelar sin tanteo ni ganador los no
  disputados. Un 10-0 no acredita por sí solo una anulación legacy.
- La retirada afecta a la entrada completa, incluida la pareja; no borra
  identidad, no sustituye miembros ni se revierte por el flujo normal.
- Reabrir una versión oficial conserva fuente y snapshots. Rectificar después
  requiere nueva versión; no sobrescribir la anterior.
- `league-source-v1` y `cup-source-v1` siguen siendo los formatos ejecutables.
  B2.a conserva `withdrawals_require_v2` hasta implementación y validación
  independiente de B3. Crear tablas o clasificar no levanta ese guard.
- B2.b es puro y siempre declara `original_cohort_unproven`. Comprueba el round
  robin contra S observado, sin demostrar cohorte original. No tiene loader ni
  acredita procedencia mediante fechas o ausencia de fixtures.
- `GenerateLeagueScheduleService` usa una transacción por campeonato, bloquea
  Championship y categorías ordenadas y reemplaza estructura aparentemente
  intacta. Rechaza oficiales históricos, evidencia de retirada, estados o
  campos de resultado, reportes y reprogramaciones. No hay manifests ni journal
  de revisiones. `MatchResultService::updateFromAdmin` puede devolver un
  validado a `scheduled` limpiando sus campos: el estado vivo puede perder la
  prueba anterior si no queda otra evidencia. c1 identifica el hueco.
- `category_official_league_rows` guarda ranking e identidad;
  `category_official_result_match_snapshots` exige tanteos no nulos. Sirve para
  resultados genuinos, no para cancelaciones con scores inventados.

El mínimo de tres de la readiness v1 vigente y la comprobación descriptiva de
elegibles en B2.b no son E1–E6. Tampoco lo es la compatibilidad con autoría
legacy anulable. c1 no cambia esos contratos ni las fórmulas deportivas.
**Liga v2, aprobado el 2026-12-14:** el mínimo deportivo pasa a **dos
elegibles**, también cuando se llega a dos tras retiradas. Con cero o uno no
se oficializa automáticamente. v1 conserva su mínimo para sus versiones
históricas y nunca actúa como fallback de una fuente v2 ausente, incoherente
o dañada. Copa no cambia hasta B4.

## E1–E6: decisiones aprobadas

E1–E5 conservan su numeración de c1 y quedaron **APPROVED como decisiones de
producto el 2026-12-14** ([registro](07-decisions.md#g03--continuidad-de-liga-v2-dp-1-dm-2-y-e1e5)).
La aprobación no acredita implementación ni aceptación. E6 se aprobó antes por
delegación expresa del usuario en ADR-063; sólo esa decisión sustituye la
consecuencia conflictiva de borrado de ADR-062.

| ID | Política aprobada | Consecuencia para c3–c6, B3 y G0.4 |
| --- | --- | --- |
| E1 — Perímetro de Liga v2 | El único campeonato real finalizado se conserva sin regularización retroactiva. Los campeonatos futuros usan procedencia instrumentada y v2. | No se desarrolla adopción legacy en este alcance. B3 no acepta adopción por mera existencia de un manifest. Antes de desplegar, confirmar que Liga y Copa de ese campeonato están cerradas. |
| E2 — Evidencia legacy insuficiente | Sin reconstrucción por inferencia ni conversión automática de resultados asignados anteriormente. | Una retirada legacy sin evidencia suficiente no es admisible para v2. Ausencia de fixtures, fechas o adopción posterior no suplen evidencia. Los resultados históricos no se modifican. |
| E3 — Regeneración | Veto de la regeneración destructiva con revisiones o evidencia protegida de los fixtures afectados. | Correcciones auditadas disponibles. E6 se conserva aunque el partido vuelva a `scheduled`. Corregir no permite borrar. |
| E4 — Composición | Frontera: primer resultado validado de la categoría. Un reset posterior no la elimina. | Antes de ella: altas, bajas y (re)generación si respetan E3, E6, restricciones oficiales e integridad. Después: sin altas ordinarias ni bajas destructivas; se usa la retirada. Ver [recorrido instrumentado](#e4--recorrido-instrumentado-de-composición). |
| E5 — Identidad histórica | Identidad interna minimizada y separada de la proyección pública. | Los retirados no tienen posición oficial. Se preservan las autorizaciones de identidad pública y la privacidad de menores. Presentación en G0.4. |
| E6 — Borrado con manifests o revisiones | Alternativa B: genesis aislada no protege; procedencia registrada e historia deportiva sí. | **APPROVED — ADR-063**. Categoría vacía, incluso con sólo genesis, eliminable. Manifest o historia real bloquean el borrado ordinario directo y ancestral. |

Hasta implementar cada política no hay fallback permisivo. Guardar evidencia
no la convierte en admisible para oficializar.

### E4 — Recorrido instrumentado de composición

Requisito para c3 y c4, sin diseño cerrado:

- La frontera se detecta por el estado vivo `validated` o por cualquier
  revisión que lo haya registrado. Sin revisiones, un validado legacy
  reseteado no se infiere (E2).
- Antes de la frontera, un cambio de cohorte y la regeneración de Liga del
  campeonato forman una sola unidad transaccional que conserva genesis y
  manifests anteriores y registra una nueva generación (c3). Quitar una
  entrada con fixtures no puede depender de borrar antes la Liga con
  pérdida de procedencia.
- Mientras la cohorte acreditada no coincida con los elegibles, la categoría
  no es oficializable. El recorrido debe permitir resolverlo regenerando o
  revirtiendo el cambio, sin bloqueos administrativos sin salida.
- Individual y dobles siguen las mismas reglas, con la pareja como unidad.

### E6 APPROVED — contrato normativo de borrado

**Actualización documental E6-A, 2026-11-21:** P1/P2 ya están aprobadas; la
presencia de inscripciones, equipos, entradas o fixtures generados sin uso no
es por sí sola evidencia protegida. Esos permisos no destruyen manifests,
revisiones (incluidas las de sólo estado), reportes, oficiales ni retiradas.
ADR-063 mantiene su protección. El diseño corregido sigue
[especificado y con implementación parcial](39-competitive-history-deletion-guards.md#estado-por-operación).
Las recomendaciones DE-1, DR-1 (requests submitted), DE-2 y DM-3 siguen
PENDING y no se presentan como políticas aprobadas. Las decisiones finales y
el alcance de la implementación DM-2 constan en el
[documento 40](40-category-administrative-archive.md).
E6-B puede implementar independientemente el evaluador interno triestado, sin
definir respuesta operacional a DEFER_PRODUCT. **E6-A N-1: opción A APPROVED**
por el usuario: rechazo temporal de DE-1/DR-1/DE-2 sin borrar ni modificar
registros, HTTP 409 en JSON administrativo y error visible Blade; no clasificación
permanente como historia protegida. E6-C1 D01–D06 sólo podrá activarse tras
implementar y verificar el contrato aprobado, aún pendiente y sin autorización
de implementación en este bloque. DEFER_PRODUCT no es HTTP ni permiso de borrado.
Gate/T51 en documento 39 §12.2; P1/P2 APPROVED y ADR-063 conservada. Las políticas
finales DE-1/DR-1/DE-2/DM-3 siguen PENDING.

**D07 y DP-1.** La generación y regeneración de Liga aplica un gate temporal
exclusivo de D07: cualquier genesis en una categoría afectada rechaza el
reemplazo, incluso en la primera generación. No cambia la regla de borrado:
una categoría con genesis aislada sigue siendo eliminable. **Relevo aprobado
el 2026-12-14:** el propio generador evoluciona hacia la generación
instrumentada de c3. DP-1 se retira sólo cuando ese recorrido acredite y
confirme calendario, genesis y manifests en la misma unidad transaccional.
Los writers de genesis no se activan antes. Implementación y
pruebas en el [documento 39 §33](39-competitive-history-deletion-guards.md#33-e6-d07--integración-del-generador-de-liga-y-dp-1).

Autoridad: ADR-063, 2026-11-14, alternativa B aprobada por delegación expresa del
usuario. Sustituye **sólo** la consecuencia de ADR-062 que permite destruir
evidencia de retirada mediante borrado de categoría/campeonato/temporada.
ADR-062 se conserva como registro histórico; sus demás reglas deportivas no cambian.

**Realidad ejecutable en `a2af5d9`:** Blade y API delegan en
`OfficialResultProtectedDeletionService`. Bloquea oficiales vigentes y cualquier
versión histórica, incluida `reopened`; bloquea filas de competición pero no
rechaza por resultados no oficiales ni retiradas. Las FK encadenan temporada →
campeonato → categoría → rondas/entradas → partidos → reportes/reprogramaciones
y evidencia de retirada. Los equipos sobreviven con categoría nula, al igual
que jugadores/usuarios; `category_registrations` se elimina en cascada con la
categoría. Las solicitudes de inscripción del campeonato se borran
con éste y sólo pierden la categoría sugerida cuando se borra esa categoría.
G0.1 protege participantes, no sus contenedores. Este cambio documental no
modifica esa implementación ni las FK existentes.

| Estado observado de la categoría | Borrado ordinario futuro E6 |
| --- | --- |
| Vacía, sin historia ni manifest, con o sin genesis | Permitido. Genesis sola no impone retención permanente. |
| Cualquier manifest append-only generado o adoptado, aunque no se haya jugado | Prohibido; conservar también manifests de generaciones sustituidas. |
| Historia deportiva real, incluso sin genesis/manifest | Prohibido. Incluye resultados validados, reportes relevantes, retiradas y evidencia, revisiones, oficiales y otra evidencia histórica de competición, incluidas reprogramaciones y autoría. |
| Genesis legacy sin manifests | No acredita ausencia histórica: evaluar el dominio vivo y su evidencia. |
| Entradas aprobadas, equipos o `category_registrations`, sin historia protegida | P1 APPROVED: eliminables como configuración preparatoria; comprobar toda evidencia y cascadas reales. |
| Fixtures legacy sólo `scheduled`, sin manifests ni otra evidencia protegida | P2 APPROVED: calendario generado por sí solo no bloquea; no exigir prueba retrospectiva ni inventar ausencia histórica. |
| Reprogramación con solicitudes `validated` | Evidencia protegida; no es una edición D2 del administrador. |
| Solicitud de reprogramación `submitted` como única señal | DR-1 PENDING: no atribuir a ADR-063 una decisión explícita sobre pendientes que su texto no contiene. Recomendación y gate de su rama en documento 39. |
| Oficial vigente o reabierto | Mantener la prohibición y defensa DB existentes de ADR-048/049. |

Campeonato y temporada se rechazan **atómicamente** si alguna categoría
descendiente está protegida: sin borrar hermanas, dependencias ni media. El
estado administrativo o visibilidad no exime de esta regla. La historia legacy
no depende de un backfill para quedar protegida; tampoco se permite crear una
genesis instrumentada retrospectiva para suplir su ausencia.

**Cierre de P1/P2 y ramas aún abiertas:** los dos casos preparatorios de la tabla
ya cuentan con aprobación; su implementación exige el catálogo y las lecturas
actuales del documento 39. Una revisión admin_status_changed, aunque no tenga
tanteos, protege por RESTRICT y append-only; no es un fixture nunca usado.
Una reprogramación validated está protegida; la política específica de una
solicitud submitted sigue pendiente (DR-1), sin inferir su aprobación de la
referencia general a reprogramaciones en ADR-063. DE-1 sólo trata estados legacy
sin otras señales; DE-2 y DM-3 mantienen su gate propio. Genesis sola eliminable
y E1–E5 no se modifican.

La regeneración legítima mantiene sus propios requisitos y no elimina
procedencia histórica. **Copa rechaza la operación si eliminaría o reemplazaría
un partido con evidencia append-only de revisiones de resultado.** Un partido
hoy `scheduled` no es automáticamente reemplazable si conserva revisiones.
No se bloquean operaciones sobre fixtures ajenos; generar finales sigue siendo
legítimo cuando se retienen las semifinales existentes, aunque tengan revisiones.
Esta preservación de fixtures con historia sigue E6 y no constituye aprobación
de la decisión más amplia E3. No decide elegibilidad de retirados, seeding ni B4.

**Diseño de los guards, anterior a la integración:** extender el servicio común de
borrado para Blade/API, conservando la precedencia del guard oficial, con
lecturas actuales bajo locks y orden canónico de ancestros/categorías. Examinar
dominio y evidencia, no sólo existencia de manifests; incluir retiradas legacy
sin observación y referencias incoherentes entre categorías que amplíen la
cascada, rechazándolas sin adquirir locks en orden inverso. Mantener rechazo
controlado `409`/flash y rollback íntegro antes de cualquier limpieza de media.
La cobertura incluye los puntos operacionales de borrado, en particular
categoría/campeonato/temporada por Blade y API. Stage 2 implementó el writer
de revisiones. E6 se integró por separado y su alcance ejecutable figura en
el [inventario por operación](39-competitive-history-deletion-guards.md#estado-por-operación).
Los guards básicos de historia legacy son independientes de E3.

**Responsabilidad y gates de despliegue (M-2), sin renumerar etapas:**

| Bloque | Responsabilidad E6 |
| --- | --- |
| B2.c2 | Sólo esquema de procedencia vacío; sin guards operacionales ni writers. |
| B2.c2b | Implementar guards administrativos básicos de historia legacy y revisiones; writer de revisiones y protección de regeneración. El núcleo legacy es independiente de la aprobación pendiente de E3. |
| B2.c3 | Extender la protección y sus pruebas funcionales/de concurrencia para manifests y observaciones de retirada cuando sus writers se hagan operacionales. Activación de manifests sujeta al HARD PREREQUISITE DM-2. |
| B2.c5 | Integrar la evidencia oficial v2 en la protección histórica de borrado existente. |

Hay una brecha temporal entre ADR-063 aprobada y su implementación en código
desplegado: el código actual todavía permite los borrados históricos descritos.
El esquema vacío o el commit documental no cierran esa brecha. No describir
producción como conforme con E6 hasta implementar y verificar todas las
protecciones requeridas por la evidencia que sus writers realmente escriben.
Cada bloque debe acreditar la protección de sus fuentes antes de activar esos
writers, con rechazo atómico de ancestros y cero limpieza parcial de media.

**HARD PREREQUISITE c3/manifests (H-1):** antes de activar operacionalmente los
writers de manifests, el archivo DM-2 debe estar implementado y verificado.
El contrato efectivo y su evidencia se enlazan desde el
[documento 40](40-category-administrative-archive.md). La activación de los
writers conserva los requisitos de cobertura y relevo DP-1. La anulación
sigue fuera del alcance y se mantiene ADR-063.

**Integridad DB esperada, sin FK definitivas:** genesis aislada no debe impedir
el borrado permitido. Las relaciones de manifests, observaciones y revisiones
deben impedir la destrucción de evidencia protegida al borrar sus padres,
incluidas todas las rutas transitivas/alternativas de cascada. Se preserva el
agregado oficial, también reabierto. No basta `CASCADE` con los guards actuales;
los guards ampliados y las FK deben verificarse conjuntamente. FK y UNIQUE no
impiden por sí solas UPDATE/DELETE directo de evidencia hija; SQL privilegiado
y writers que omitan los guards no reciben una garantía universal de inmutabilidad.
Los IDs por valor en payloads no protegen sus fuentes vivas ni deben impedir
regeneración segura de fixtures sólo por estar mencionados en un manifest.

La atribución histórica conocida debe sobrevivir sin retener innecesariamente
cuentas administrativas. Revisar evidencia histórica y vínculo vivo por
separado; `SET NULL` sin otra evidencia no basta, y un actor desconocido no se
inventa. No se cambian ahora las FK restrictivas de actores de ADR-062 ni se
aprueba anonimización nueva o E5.

No se fijan ahora `RESTRICT`, `CASCADE`, `SET NULL` ni DDL final. Sus definiciones
deben revisarse independientemente y verificarse en MariaDB **11.4** antes de
cerrarse. Un ALTER de tablas históricas requeriría justificación/revisión propia;
la aprobación de E6 no lo autoriza. Purgas auditadas excepcionales y anulación
administrativa quedan fuera de alcance y **NO AUTORIZADAS**.

**Autorización posterior:** B2.c2 se ha autorizado expresamente sólo para
implementación local aislada. Los criterios siguientes se aplican a ese bloque;
no activan writers ni adelantan c2b/c5 ni despliegues.

## Genesis, generaciones y límites de procedencia

La genesis instrumentada `empty_instrumented` debe insertarse en la **misma
transacción que crea la categoría**: categoría y genesis se confirman juntas
o no existe ninguna. No se difiere a un observer posterior al commit, job ni
primera generación. Una vez creada, las operaciones usan el mutex de categoría.
Antes de c3 debe existir un inventario de **todas las rutas operacionales de
alta**: servicio/controlador, comandos, jobs, importaciones y cualquier seeder
usado operacionalmente. El inventario debe verificar cobertura real, no dar
por cubierto un writer porque otro use `CategoryMutationService`.

Rollback y reintento de la transacción completa deben conservar esa atomicidad,
sin genesis huérfana, categorías sin genesis o duplicados. Las colisiones y
reintentos no permiten completar a posteriori una categoría histórica como si
se hubiera observado desde creación. La unicidad es por categoría; sólo hay
una frontera inicial, inmutable.

Una categoría preexistente **no recibe genesis instrumentada retrospectiva**,
aunque esté vacía. Si necesita frontera legacy, sólo el writer explícito de
frontera de c3 podrá registrar `legacy_boundary` bajo lock, en la misma
transacción de la operación instrumentada que la establece. Debe declarar
origen `legacy_observation`, instante actual, writer/actor conocido, alcance y
estado realmente observado; no atribuirse su creación ni ausencia de historia.
El alta nueva declara origen `category_creation`. C2 no crea fronteras ni las
rellena mediante migración. Una frontera existente se valida y conserva; no
se transforma en instrumentada. G0.4 conserva la adopción legacy auditada,
distinta de registrar esta observación limitada y sujeta a E1/E2.
Preview no crea esa frontera; si una operación requiere establecerla, debe
hacerse explícitamente antes de aceptar una preview v3 que dependa de ella.
Confirmar no puede crear una frontera para validar una propuesta que observó
su ausencia: debe rechazarla y requerir nueva preview tras el establecimiento
autorizado, sin inventar continuidad.

Genesis es una frontera de procedencia de aplicación, no un número de
generación ni prueba criptográfica contra SQL directo o writers sin
instrumentar. SHA-256 contrasta bytes con un digest retenido; no autentica
frente a quien pueda modificar ambos. UUID, timestamp y comentario de tabla
tampoco prueban historia. La garantía requiere cobertura de todos los writers
desde la frontera declarada.

Una generación instrumentada posterior en una categoría legacy acredita ese
nuevo lote, sin convertir en conocido el pasado anterior a la frontera.

Cada calendario acreditado añade un manifest inmutable con secuencia positiva
contigua por categoría. Genesis sin manifest significa cero generaciones
acreditadas, **no** ausencia histórica probada en legacy. Regenerar añade
secuencia; nunca actualiza/elimina manifests anteriores. El manifest conserva
por valor cohorte, identidad deportiva, rondas y fixtures, incluso si más tarde
se sustituye estructura programada sin historia. No se reutilizan sus IDs.

La generación instrumentada por campeonato tiene un único `generation_run_id`
UUID canónico común a los manifests de todas las categorías afectadas. Plan,
fixtures y manifests se confirman en la misma transacción; cualquier fallo
revierte el lote completo. No hay commits por categoría. La secuencia por
categoría es independiente de la versión oficial. El UUID correlaciona el
lote, pero SQL no garantiza por su presencia la completitud ni atomicidad.
El payload declara la lista ordenada de categorías afectadas, común al lote;
la aplicación contrasta esa lista con las categorías bloqueadas y los manifests
insertados antes del commit.

### Tipos de procedencia explícitos

| `provenance_type` propuesto | Qué acredita | Qué no acredita |
| --- | --- | --- |
| `instrumented_generation` | El writer instrumentado produjo esa cohorte y fixtures bajo genesis, locks y transacción comunes. | Generaciones anteriores a genesis, juego efectivo o inmunidad a SQL externo. |
| `audited_legacy_adoption` | Un procedimiento auditado certificó un estado observado concreto y su alcance al adoptar. | No prueba necesariamente el calendario original, participantes desaparecidos, generaciones borradas ni cronología anterior. No equivale al tipo instrumentado. |

Adoptar conserva instante real de observación, actor, procedimiento versionado,
alcance y evidencias disponibles, sin retrofechar la generación. Su
`generation_run_id` identifica el lote de adopción, no un run histórico
desconocido. Firmar no sanea inconsistencias. Cambiar lo observado requiere
otro registro, sin editar el anterior ni convertirlo en instrumentado. E1
decide si alguna adopción admite v2; G0.4 conserva el procedimiento operacional.

No se pueden reconstruir pruebas no guardadas. Calendario completo actual,
resultado vigente, declaración administrativa o retirada sin cruces no
recuperan automáticamente cohorte original, resultados sustituidos ni orden
de hechos perdido. Esa limitación permanece después de adoptar.

## Observación separada de retirada

Las dos tablas de retirada de ADR-062 permanecen intactas. Una tabla nueva
guarda la relación observada entre retirada y procedencia. La confirmación
instrumentada inserta esa observación en la misma transacción que estado,
retirada y evidencia de partidos.

| `generation_context` propuesto | Relación persistida | Validación de aplicación |
| --- | --- | --- |
| `before_first_generation` | Genesis y ningún manifest asociado. | Genesis `empty_instrumented`, cobertura desde creación y ninguna generación acreditada bajo lock. Ninguna generación posterior, primera o regeneración, incluye la entrada en su cohorte. |
| `manifested_generation` | Genesis y manifest específico vigente al confirmar. | Misma categoría y cohorte; conserva el tipo del manifest. Una adopción no prueba el pasado anterior a su observación. |
| `legacy_unproven` | Genesis legacy, sin asociación cronológica afirmada. | Falta prueba suficiente del momento respecto del calendario; permanece no acreditada, sujeta a E2. |

Una retirada existente sin observación no se clasifica como anterior al
calendario. La migración no la rellena. Una futura auditoría sólo registra una
observación actual explícitamente legacy; no inventa el contexto original.
La observación es única e inmutable por retirada, sin redirigirla a otra
generación. Acreditaciones suplementarias necesitarían otro contrato
append-only, fuera de c1.

Si ambos lados se retiran, se mantiene la retirada causal que canceló el
partido y su observación/manifest. No se reasigna al último retirado. El orden
serializado y la evidencia causal acreditan los hechos cubiertos por writers,
no cronología legacy inferida de timestamps. `confirmed_digest` de preview no
sustituye manifest ni prueba ese pasado.

### B2.c3 — contrato de preview/confirmación de retirada v3

Estos cambios pertenecen a los **writers de c3**, no al loader de c4. El
contrato vigente calcula el digest con `version: 2`; c1 no lo modifica.
Aceptación futura obligatoria:

1. Declarar proyecciones explícitas de columnas para **cada** consulta del
   snapshot de retirada y procedencia, con tipos, nulos y orden deterministas.
   Sin `SELECT *` ni columnas incidentales que cambien el digest al ampliar una
   tabla. No omitir fuentes que hoy sostienen un bloqueo; probar las consultas
   reales y su normalización PDO antes de construir el snapshot.
2. Publicar contrato de preview **v3**, con versión explícita y canonicalización
   documentada. Incluir estado observado de procedencia: genesis/tipo de
   frontera o ausencia explícita, generación manifestada o contexto desconocido,
   `manifest_id`, `generation_sequence`, `generation_run_id`, tipo de procedencia
   y digest del manifest cuando existan. Incorporarlos a la huella v3 junto
   con el estado/decisión de retirada; un nulo no acredita retirada previa.
3. Preview sigue siendo lectura, sin crear genesis, adopción u observaciones.
   Confirmar una retirada nueva exige releer estado actual bajo locks y
   contrastar **exactamente** versión, procedencia, identidad/digest de generación,
   huella completa y conjuntos propuestos. Cambios de generación, contexto o
   estado entre preview y confirmación invalidan la propuesta. No confiar en
   un precheck ni en el snapshot previo del llamador.
4. Estado, retirada, evidencia de partidos, observación y revisiones de resultado
   que correspondan se escriben atómicamente, con los guards de c2b/c3. Mantener
   las declaraciones colectivas y verificación especial existentes; v3 no
   suple la evidencia causal ni elimina bloqueos deportivos/administrativos.
5. Conservar intactas las retiradas existentes y su `confirmed_digest`: son la
   huella original de su decisión, **no** un digest de generación ni de v3.
   No recalcularlos, cambiar su significado o rellenar procedencia retroactiva.
   Para una retirada nueva v3, el mismo campo guarda la huella de esa
   confirmación v3; su versión y contexto deben quedar identificables en la
   observación nueva, según el formato aprobado para c3.
6. Reintentos exactos de retiradas ya confirmadas siguen contrastándose con la
   decisión original y su evidencia, incluida la hora original para verificar
   propuestas pasadas/sin fecha. Un retry legacy no requiere una observación que
   nunca existió ni se recalcula contra el estado posterior a la retirada.
   Actor, motivo, miembro, digest, conjuntos o acreditaciones divergentes
   fallan cerrado. Un retry exacto no duplica retirada, observación o revisión.
   El dispatch de versión se define explícitamente sin inferirla del SHA-256;
   la ausencia legacy de observación no se confunde con una v3 parcial corrupta.
7. Una preview v2 pendiente no autoriza una **nueva** retirada v3 omitiendo
   procedencia: requiere volver a previsualizar. Ese rechazo no debe romper
   los reintentos exactos de retiradas v2 ya confirmadas. Probar ambas rutas.

## Revisiones append-only de resultado — dependencia B2.c2b

Se propone un journal independiente del estado vivo y versiones oficiales.
Cada cambio de estado o campos deportivos/autoría del resultado registra bajo
lock de categoría y partido una revisión con antes/después, secuencia,
operación, actor conocido, motivo cuando proceda y contexto de procedencia.
Incluye validación, coincidencia/discrepancia de reportes, resolución,
rectificación, vuelta a programado y anulación legacy explícita. Reprogramar
sin alterar resultado no inventa una revisión.

Revisión y cambio vivo son atómicos. La primera captura legacy declara su
estado previo **observado ahora**, sin reconstruir revisiones desconocidas.
Una captura baseline sin cambio se distingue de un evento de mutación. Puede
guardar contexto aún no manifestado: c2b precede a la instrumentación y no
necesita fingir genesis o manifest para preservar un resultado preexistente.

Corregir sigue siendo posible con nueva revisión y guards vigentes de oficial
y retirada. No modifica revisiones ni versiones oficiales anteriores. Reabrir
tampoco elimina esa historia. La recomendación E3 exige comprobar revisiones
de **todos los partidos de todas las categorías afectadas** antes de regenerar,
aunque hoy estén `scheduled` sin tanteos, actores, reportes o snapshots. No
basta el estado vivo ni la última revisión. No se propone un bypass.

**B2.c2b es dependencia obligatoria antes de aceptar B2.c3 como seguro** y
necesita autorización propia. Auditará todos los writers de resultado y
borrado, incluidos `MatchResultService`, `MatchResultReportService`,
`CategoryEntryWithdrawalService`, administración, generación y cascadas de
ancestros. Implementará también los guards administrativos E6 de historia legacy
y revisiones; el núcleo de historia legacy no depende de aprobar E3. E3 sigue
pendiente para su política más amplia de regeneración; ni documentarla ni aplicar
la preservación E6 de fixtures revisados de Copa aprueba su recomendación.

## Estructuras propuestas por bloque — sin DDL aprobado en c1

Las estructuras siguientes separan **c2 (sólo procedencia)**, **c2b (revisiones)**
y **c5 (evidencia oficial v2)**. No son definiciones SQL aprobadas. Cada bloque
requiere revisión de su DDL y autorización propia; c5 además requiere formato
y decisiones de producto relevantes aprobados antes de su persistencia.
Ninguna tabla oficial v2 ni de revisiones pertenece a c2.

IDs positivos; secuencias `UNSIGNED` con
`CHECK > 0`; UUID `CHAR(36)` canónico; hashes `CHAR(64)` hexadecimales minúsculos
con comparación binaria. Observaciones con timestamps UTC explícitos, sin
reinterpretar `scheduled_date` civil Europe/Madrid.

La tabla conceptual siguiente conserva el mapa de c1. Para las tres tablas
c2 prevalecen el DDL literal y su representación efectiva enlazados en el
apartado de implementación; las tablas c2b/c5 siguen propuestas.

| Bloque | Tabla nueva propuesta | Columnas/claves mínimas | Restricciones propuestas; acciones de borrado por verificar conforme a E6 aprobada |
| --- | --- | --- | --- |
| B2.c2 | `league_category_geneses` | `id`, `category_id`, `boundary_kind`, `recorded_at`, `writer_version`, actor conocido opcional, `genesis_payload`, `genesis_digest`. | `UNIQUE(category_id)`; relación FK a categoría; sólo las dos fronteras declaradas. Sin `updated_at` mutable. |
| B2.c2 | `league_generation_manifests` | `id`, `category_id`, `genesis_id`, `generation_sequence`, `generation_run_id`, `provenance_type`, `recorded_at`, actor conocido opcional, `manifest_payload`, `manifest_digest`. | `UNIQUE(category_id, generation_sequence)` y `UNIQUE(category_id, generation_run_id)`; FK genesis/categoría compuesta; índice por run. |
| B2.c2 | `category_entry_withdrawal_observations` | `id`, `category_id`, `genesis_id`, `withdrawal_id`, `generation_context`, `manifest_id` nullable, `observed_at`, versión de confirmación cuando proceda, payload y digest de observación. | `UNIQUE(withdrawal_id)`; relaciones FK retirada/genesis/categoría y manifest/categoría compuesta. CHECK exige manifest sólo en `manifested_generation`; otros contextos exigen `NULL`. |
| B2.c2b | `game_match_result_revisions` | `id`, `category_id`, `game_match_id`, `revision_sequence`, `event_kind`, `manifest_id` nullable, contexto manifestado o `legacy_unproven`, `recorded_at`, actor conocido opcional, motivo, payload antes/después y digest. | `UNIQUE(game_match_id, revision_sequence)`; relaciones FK categoría/partido y manifest/categoría compuesta cuando exista. Índice categoría/partido para guard de regeneración. Resetear/cancelar no elimina evidencia. |
| B2.c5 | `category_official_result_sources` | `id`, `official_result_id`, `source_schema`, `canonical_payload`, `payload_digest`. | `UNIQUE(official_result_id)`; relación FK a resultado; inicialmente sólo `league-source-v2`. Una fila por versión v2, cero por v1 histórica. Digest igual a `category_official_results.source_digest`. |
| B2.c5 | `category_official_result_participants` | `id`, `official_result_id`, `source_entry_id`, `entry_type`, `source_player_id`/`source_team_id`, composición/roles históricos, pertenencia a cohorte, elegibilidad, referencias escalares de retirada/observación y proyecciones mínimas de identidad. | `UNIQUE(official_result_id, source_entry_id)`; relación FK a resultado; CHECK jugador/equipo exclusivo. Sin fila de ranking ni posición obligatoria para retirados. IDs históricos sin dependencia destructiva a identidad viva. |

Las FK compuestas necesitan claves candidatas explícitas en sus padres, por
ejemplo `(id, category_id)` en genesis/manifest. La correspondencia retirada →
entrada → categoría y partido → ronda → categoría requiere validación de
aplicación cuando el esquema vivo no ofrece clave compuesta. No se promete
una FK sobre propiedades que sólo existen dentro del JSON.

Payloads nuevos: texto UTF-8 con comparación binaria, sin normalizar bytes en
almacenamiento y con `CHECK JSON_VALID` explícito, incluido el payload canónico
guardado como texto. No basta confiar en el alias JSON. Forma, semántica y
canonicalización corresponden a aplicación. Los `source_*`, composición,
lados, tanteos y actores históricos se guardan por valor; una FK viva no los
sustituye. Actores operacionales conocidos requieren una política explícita de
conservación; no se elige su acción FK ahora ni se permite perder autoría
histórica por una mutación silenciosa. Nulos declaran sistema/autoría desconocida,
sin inventar administrador. Cada bloque cierra esa política para sus tablas,
con las acciones de borrado conformes a E6 aprobada y sujetas a verificación.

E6 aprueba el resultado de conservación, no una acción FK concreta. Se revisarán
constraints y guards de categoría, partido, retirada, versión oficial, ancestros
y actores, preservando el borrado con sólo genesis. El código actual mantiene
las cascadas anteriores; ADR-063 sustituye su consecuencia normativa conflictiva,
pendiente de implementación. Esta propuesta preferentemente CREATE-only no
modifica por sí misma las FK históricas ni aprueba su sustitución.

### Contenido mínimo de los payloads probatorios propuestos

- Genesis: esquema propio, categoría/campeonato/modalidad observados, tipo de
  frontera, versión del writer y alcance de la observación inicial. Distinguir
  «vacío observado» de «nuevo cubierto desde creación» sin una fecha inventada.
- Manifest: esquema propio, identidad de genesis/categoría/campeonato,
  secuencia/run/tipo de procedencia, categorías afectadas, versión del generador
  o procedimiento de adopción, cohorte ordenada por ID y su identidad
  jugador/equipo con miembros y roles, rondas con ID/orden/type/phase/stage y
  fixtures con ID/ronda/lados.
  La adopción conserva además el estado deportivo observado, sin llamarlo
  estado original. El manifest no es una FK a una estructura viva mutable.
- Observación de retirada: esquema propio, retirada/entrada/categoría, contexto,
  genesis y manifest/digest cuando proceda, y referencias causales a la evidencia
  de partidos. La ausencia de manifest es explícita y no significa pre-calendario.
- Revisión: esquema propio, partido/categoría/lados, secuencia/contexto,
  operación y antes/después de `status`, `home_score`, `away_score`,
  `winner_entry_id`, `submitted_by` y `validated_by`, con nulos explícitos.
  `event_kind` discrimina baseline observado y mutación; no confunde ausencia
  de estado anterior conocido con resultado vacío demostrado.

Cada payload tiene una canonicalización y digest propios, verificados al
escribir/leer. Metadatos operacionales como actor registrador, motivo libre y
fecha de observación permanecen en columnas de auditoría fuera del payload
deportivo; no se inventan para completar legacy. No se incluyen nombres de
presentación en esos payloads deportivos. El formato exacto y sus vectores se
cierran en los bloques propietarios, sin alterar la canonicalización v1.

## Fuente oficial v2 y proyecciones relacionales

La versión conserva raíz `category_official_results`, numeración y slot
vigente. Una única fila de fuente guarda los **bytes canónicos inmutables**
de `league-source-v2`; el digest raíz es SHA-256 de esos mismos bytes. No hay
payload distinto por participante ni otro documento editable. Los hijos son
proyecciones deportivas comprobables de la misma fuente, insertadas
atómicamente. Sus campos de identidad de presentación se validan separadamente
contra la resolución histórica de identidad de esa operación; no se afirma
que nombres excluidos del digest estén protegidos por él.

- **S**: participantes encontrados en fixtures observados, como en B2.b.
- **A**: cohorte acreditada por el manifest seleccionado, con su tipo de
  procedencia. Se contrasta S contra A; S no define A por conveniencia. Una
  adopción acredita sólo el alcance que declara.
- **E**: entradas competitivamente elegibles según estado, identidad y retirada.
  Un elegible ajeno a A bloquea: no se omite ni se añade al manifest anterior.
- **P**: participantes a conservar en la versión: A más las retiradas anteriores
  a la generación debidamente acreditadas, aunque no tengan fixtures. No trata
  como hechos probados las retiradas legacy de contexto desconocido.

La fuente congelará esquema/parte, categoría/modalidad, reglas deportivas
versionadas, genesis y manifest con sus tipos/digests, A/E/P, identidades
deportivas y composición/roles, retiradas y observaciones causales, desenlace
por fixture, revisiones fuente pertinentes y clasificación. Incluye **por
valor** lo necesario para verificar sin consultar estado vivo: IDs o hashes de
otros documentos solos no bastan. La presentación de identidad se congela
aparte del cálculo deportivo, como en ADR-050; la proyección pública se
resuelve a `officialized_at`.

B2.c5 fijará, tras aprobar formato y decisiones de producto relevantes y antes
de su persistencia, las claves y orden de listas (IDs, secuencias, posiciones),
tipos escalares, nulos y codificación. El digest
deportivo excluye programación, nombres de presentación, notas privadas,
motivos libres, actor de oficialización y timestamps operacionales. Incluye
referencias/hechos de procedencia, revisiones y causalidad necesarios para no
sustituir una fuente por otra. Los metadatos excluidos conservan su evidencia
de auditoría propia; no pasan a ser públicos. Cambiar después el formato exige
otro esquema, nunca reinterpretar bytes v2 emitidos.
La reconstrucción histórica independiente, igualdad de agregados y verificación
de compatibilidad de ese formato y sus vectores corresponden a B2.c6.

| Persistencia de la versión | Contenido obligatorio |
| --- | --- |
| Fuente canónica única | Toda la evidencia deportiva/causal admitida, incluidas cancelaciones `not_played` y `legacy_annulled`, valores previos reales y referencias. No inventa un resultado actual. |
| Participantes relacionales | Exactamente P; elegibilidad/pertenencia explícitas, identidad histórica mínima y proyección pública según E5 cuando se apruebe. Retirados conservados sin fila clasificatoria. |
| `category_official_league_rows` existente | Exactamente E, posiciones contiguas y estadísticas sólo de `genuine_eligible`. Sin posición ficticia ni fila a cero para representar un retirado. |
| `category_official_result_match_snapshots` existente | **Todos** los resultados genuinos validados: `genuine_eligible` y `genuine_withdrawn`, con tanteos reales, lados y ganador, aunque no cuenten en standings competitivos. |

Cada lado del snapshot debe tener evidencia de participante, sin exigir fila
de ranking. Cancelaciones no generan snapshots 0-0/10-0 ni convierten tanteos
previos de una anulación legacy en resultado genuino. Se conservan en payload
y evidencia tipada ADR-062. Un 10-0 genuino sí tiene snapshot. Pendientes,
ambiguos, inconsistencias y procedencia no admitida bloquean la aceptación.

## Compatibilidad v1 y reparto de integridad

`league-source-v1` se conserva **byte por byte**: serializer, orden,
canonicalización, reglas, digest y vector fijo
`backend/tests/Fixtures/official-results/league-source-v1.json`. No cambia la
semántica de filas/snapshots históricos ni se añade evidencia retrospectiva.
Cero backfill oficial, conversiones v1→v2 o recálculo de digests/identidad
histórica. `cup-source-v1` permanece fuera del cambio.

La fuente discrimina v2 sin columna nueva en la raíz: una versión v2 tiene
exactamente una fuente y sus participantes; v1 histórica no tiene ninguna.
B3 debe garantizar creación atómica y dispatch por esquema. Una fuente ausente,
incompleta o corrupta en una operación esperada como v2 es error, sin fallback
v1 después de capturarlo. La ausencia sola no detecta el borrado arbitrario de
todos los hijos v2: lo previenen los guards de inmutabilidad, con SQL
privilegiado fuera de esa garantía. Los lectores v1 existentes no verifican
automáticamente este nuevo contrato.

| Responsabilidad | SQL MariaDB 11.4 propuesto | Aplicación y aceptación futura |
| --- | --- | --- |
| Forma local | PK, UNIQUE, FK con acciones de borrado por verificar conforme a E6 aprobada, NOT NULL, CHECK de discriminantes/nulos, hashes, secuencias positivas y JSON válido sintácticamente. | DTO estricto, claves completas, tipos PDO normalizados explícitamente, esquema JSON cerrado y semántica. `JSON_VALID` no valida deporte. |
| Procedencia y cronología | Referencias y ausencia de duplicados. | Mutex, secuencias contiguas, lote completo, relación genesis/manifest/retirada, causalidad y límites legacy. Ningún CHECK prueba el pasado. |
| Identidad histórica | Exclusividad jugador/equipo escalar y unicidad por versión. | Congelar y validar composición/roles, identidad mínima y proyección pública vigente. No recalcular desde jugadores vivos. |
| Fuente y digest | Formato de hash y unicidad de fuente. | Canonicalizar, contrastar bytes y SHA-256, comparar digest de raíz y verificar proyecciones, cantidades y conjuntos antes del commit y en verificación histórica. Una FK no prueba igualdad con JSON. |
| Borrados | E6 APPROVED; acciones FK finales pendientes de revisión/verificación MariaDB 11.4, incluidas rutas alternativas de cascada. Un `source_*` sin FK no protege su fuente viva. | Implementación pendiente: genesis sola eliminable; manifest o historia real, también legacy, bloquean categoría y ancestros atómicamente. Guards de actores/identidad/borrados, sin borrar evidencia para superar un guard. |
| Append-only e inmutabilidad | UNIQUE no impide UPDATE/DELETE; no se presuponen triggers ni permisos SQL nuevos. | Repositorios sin setters/borrados, guards, revisión de todos los writers y validación integral. Reabrir sólo cambia el lifecycle permitido de raíz; fuente, participantes, filas y snapshots siguen inmutables. |

Una política futura de anonimización no concede permiso general para
reescribir evidencia. Conserva la separación entre fuente deportiva y
proyección pública, con aprobación y auditoría propias; c1 no implementa una
acción de anonimización.

## Transacciones, locks y versiones mixtas

Category es el primer **mutex de competición** de ADR-049; después oficiales
Liga/Copa vigentes, rondas/partidos, entradas/equipos/miembros y evidencia
asociada, con IDs ascendentes. Genesis/manifests/observaciones/revisiones se
leen/escriben bajo ese mutex. No se adquiere otra categoría siguiendo una
referencia discordante. Identidad/actor se bloquean después de las fuentes
deportivas. El orden dentro de evidencia será común a writers/loader; no se
introduce un lock inverso desde un hijo.

Se conserva el prefijo de ancestros cuando procede: generar ya bloquea
Championship antes de **todas** sus categorías ordenadas; borrar ancestros
usa el prefijo Season/Championship. «Category-first» no permite invertir ese
orden ni tomar Championship después de hijos. Planificar mantiene Venue tras
los locks de competición y no adquiere locks deportivos nuevos después.

Raíz: READ COMMITTED antes de BEGIN, sin cambiar el default de sesión;
lecturas actuales bajo locks, sin reutilizar una lectura consistente anterior
al mutex como autoridad. El loader debe entregar **todas** las rondas de
categoría, incluidas vacías/ambiguas, antes de excluir Copa reconocida. Se
conserva el criterio obligatorio B2.b/M-2 de `01-domain.md`: probar consulta
real, no sólo arrays ni eager-loading filtrado que oculte rondas inválidas.

Una transacción externa conserva su aislamiento, sin SET ni reintento interno.
Ante 1213/1205 se exige rollback completo explícito y fatal de invalidación de
la unidad externa, según G0.2c/B2.a. El llamador aborta y propaga, sin convertir
el fatal en recuperable ni continuar escribiendo. En raíz se conserva el mapeo
de conflicto de cada servicio; otros SQL no se ocultan. Savepoints no bastan;
ignorar el fatal permite autocommit posterior. El SET previo a BEGIN no cubre
reconexión intermedia ni promete independencia universal entre categorías.

Una migración aditiva no hace seguro un rollout mixto: binarios antiguos
pueden generar sin manifest, retirar sin observación, corregir sin revisión o
leer v2 suponiendo que todos sus snapshots cuentan en standings. Antes de
iniciar genesis utilizable se deben cubrir web, workers, CLI, scripts y todos
los writers administrativos; drenar operaciones en curso y congelar escrituras
cuando no se garantice compatibilidad. Registrar la frontera después de ese
gate, sin cobertura retroactiva. Volver a un binario que no conserva evidencia
requiere mantener el freeze; no seguir escribiendo ni borrar tablas. El
runbook concreto se revisará con la implementación. c1 no autoriza despliegues.
Un binario anterior que cree una categoría sin genesis no puede recibir
después `empty_instrumented` como reparación: su continuidad no está acreditada
y sólo cabe la frontera legacy declarada. El gate de cobertura precede al alta
instrumentada; coexistir versiones no permite afirmar una continuidad falsa.

## B2.c2 — aceptación de la implementación local

**Criterios aplicados en la implementación local autorizada de B2.c2.** El
cierre independiente de c1 y la autorización local ya están acreditados.
La revisión independiente del diseño revisado dio GO WITH CONDITIONS; la
aceptación SQL requiere la matriz MariaDB 11.4 de este bloque. Estos criterios
no autorizan ninguna ejecución remota ni una fase posterior.

1. Limitar c2 a `league_category_geneses`, `league_generation_manifests` y
   `category_entry_withdrawal_observations`. **Sin tabla de revisiones (c2b) ni
   tablas oficiales v2 (c5)**, writers, preview v3 o adopción. C2b tiene su propia
   persistencia y writer/guard; c5 sólo añade persistencia oficial tras aprobar
   su formato y decisiones de producto relevantes.
2. Validar DDL real en MariaDB **11.4**, no sólo compilar Blueprint o inspeccionar
   SQL generado. Comparar `SHOW CREATE TABLE` de cada tabla con el DDL propuesto
   revisado: columnas, tipos/nulos, engine/collation, CHECK, índices, FK y sus
   acciones. Acreditar equivalencias de representación del servidor sin aceptar
   diferencias semánticas. Revisar las claves compuestas.
   Preferir sólo CREATE de tablas nuevas, con constraints y marcador
   de propiedad en CREATE. Si Laravel emite ALTER posterior, limitarlo a tablas
   nuevas de esa ejecución y documentar cada fallo parcial. ALTER de tablas
   existentes exige justificación y revisión aparte. Cerrar columnas,
   nulabilidad, actores y acciones de borrado conforme a E6 sólo tras verificar
   el comportamiento real, antes de aceptar las definiciones como finales.
3. Tablas vacías, sin escribir dominio/oficiales ni genesis, adopciones u
   observaciones retroactivas. Comparar contenido/digests oficiales
   antes/después, no sólo conteos. Sin cambios v1, Copa ni guard B2.a.
   Verificar mediante las rutas reales de borrado que **tablas nuevas vacías**
   no alteran involuntariamente los flujos existentes de categoría/campeonato/
   temporada, en Blade y API. Con tablas nuevas vacías, conservar la conducta
   ejecutable del baseline, incluidos rechazos oficiales; esto no acredita que
   los guards legacy pendientes ya cumplan E6. La ausencia de filas no sustituye
   esa comprobación. La integración con evidencia poblada y guards completos
   corresponde a c2b/c3/c5, sin activar writers para aceptar el esquema vacío.
4. Evaluar explícitamente metadata locks al crear FK sobre tablas existentes:
   padres afectados, operaciones concurrentes, esperas y duración, límites de
   espera/aborto y procedimiento de intervención. No deducir que CREATE de una
   tabla hija vacía no bloquea a lectores/writers del padre. Ensayar en MariaDB
   aislada y revisar el riesgo operacional antes de cualquier ejecución remota.
5. Preflight fail-closed si existe **cualquiera** de los nombres de c2.
   Sin `IF NOT EXISTS` que adopte tablas parciales/ajenas ni ownership por nombre.
6. Asumir DDL no transaccional y commits implícitos. Cada ejecución usa marcador
   único dentro del CREATE, antes de fallos posteriores de índices/FK/CHECK.
   Compensación automática sólo sobre tablas **vacías** creadas por esa misma
   ejecución con marcador exacto, en orden inverso de dependencias. No elimina
   tablas preexistentes ni evidencia durable.
7. Simular fallo tras cada frontera DDL, colisión, fallo de limpieza e
   interrupción del proceso. Ante residuales: detenerse, inspeccionar esquema,
   filas, dependencias, marcador y registro de migraciones; recuperación manual
   expresamente autorizada. Sin rollback/fresh/drops indiscriminados ni marcar
   aplicada la migración sin verificarla.
8. `down()` rechaza la operación: **forward-only**, sin rollback destructivo ni
   borrado automático de evidencia. Corregir con migración forward revisada;
   restore sólo por decisión humana conforme a ADR-041.
9. Probar SQL directo en MariaDB aislada: hashes/JSON inválidos, nulos, contextos
   incompatibles, duplicados, referencias cruzadas y borrados por cascada.
   Separar rechazos SQL de los que sólo puede hacer el validador de aplicación.
   Usar fixtures sintéticos de las tres tablas, sin writers operacionales:
   categoría vacía con/sin genesis eliminable; manifest generado y adoptado
   bloquean categoría/campeonato/temporada aun sin resultados; observación de
   retirada protege sus relaciones, con/sin manifest según contexto. Ensayar
   DELETE directo y todas las rutas alternativas de cascada y comprobar que
   no desaparecen filas protegidas ni descendientes hermanos. No borrar antes
   evidencia para superar un rechazo. Las fixtures se limitan al entorno aislado;
   las tablas creadas para entrega permanecen vacías. No simular tablas c2b/c5
   ni atribuir a c2 la protección de revisiones que aún no existen.
10. No desplegar ni activar writers antes de las aprobaciones requeridas y de
   sus gates propios. Remotos: conservar preflight, backup/dump verificado y
   autorización manual ADR-041, independientes de autorizar la implementación;
   migración fuera del arranque. Preparar matriz de compatibilidad de binarios
   y freeze de writers antes de instrumentar.
11. Revisar el plan de guards antes de aceptar c2: c2b deberá implementar los
    guards de borrado de categoría y ancestros con historia legacy sin
    manifests/observaciones, estados retirados discordantes y referencias cruzadas; lecturas actuales,
    rechazo `409`/flash y ausencia de bajas parciales o limpieza de media. Incluir
    c2b/c3/c5 y Copa en la matriz integrada del apartado E6 de `05-testing.md`.
    Asignar a c2b la implementación del núcleo legacy y revisiones, sin depender
    de aprobar E3; a c3 la extensión de protección/concurrencia con manifests y
    observaciones operacionales; a c5 la integración oficial v2. Cerrar M-1 en
    el diseño antes de implementar guards y exigir verificación de toda evidencia
    realmente escrita antes de declarar conformidad E6 en producción.
    Este criterio exige un plan revisable, no incorporar código de guard en c2
    ni modificar ahora expectativas de tests ejecutables.
12. Acreditar la política de actores mediante fixtures: la evidencia histórica
    de autoría sobrevive al ciclo permitido del vínculo vivo sin retención
    innecesaria de cuentas administrativas. Conservar las FK y guards históricos
    que no cambie un bloque expresamente autorizado; `NULL` por sí solo no es
    evidencia de un actor conocido. Cerrar representación y acciones tras ensayo.

Son criterios de aceptación de B2.c2 local, con Docker/MariaDB aislados.
La evidencia de c1 siguió siendo documental; la ejecución de c2 tiene
autorización propia y resultados separados en `05-testing.md`.

## Fronteras de implementación y exclusiones

Esta descomposición delimita bloques futuros; ninguno se inicia por cerrar c1.

| Bloque | Alcance reservado y dependencia | No concede |
| --- | --- | --- |
| B2.c1 | Arquitectura y contrato de producto. Revisado independientemente y commiteado en `a2af5d9`. E6 aprobada posteriormente por ADR-063. | Código, migraciones, aprobación E1–E5 ni autorización c2. |
| B2.c2 | Esquema de persistencia de procedencia. Tres tablas vacías implementadas localmente bajo autorización propia; aceptación SQL y pruebas en `05-testing.md`. E6 APPROVED, sin conformidad operacional. | Persistencia de revisiones u oficial v2, guards de aplicación, writers, adopción o backfill. |
| B2.c2b | Persistencia append-only de revisiones, writer, protección de regeneración e implementación de guards administrativos E6 para historia legacy y revisiones. Depende de c2 y E6; el núcleo legacy no depende de aprobar E3. Cerrar diseño M-1 y auditar writers/borrados antes de c3; política amplia de regeneración sujeta a E3 pendiente. | Impedir correcciones auditadas, destruir historia, reconstruir revisiones perdidas ni aprobar E3 implícitamente. |
| B2.c3 | Writers de procedencia: genesis de categoría, generación, observaciones y preview v3; extender protección E6 y pruebas de concurrencia para manifests/observaciones operacionales. Depende de c2/c2b, inventario/cobertura de writers; genesis atómica con alta. | Procedencia retroactiva, adopción operacional ni activación administrativa de retirada. |
| B2.c4 | Loader de snapshot bloqueado, validación de procedencia e integración del clasificador. Depende de c3; verifica todas las rondas, manifests, observaciones y revisiones, respetando E1/E2/E4. | Hacer consultar DB a B2.b puro, cambiar preview, omitir bloqueos o certificar historia legacy original. |
| B2.c5 | Esquema oficial v2, payload canónico y participantes; integrar esa evidencia en la protección histórica de borrado existente. Tras aprobar formato y decisiones relevantes; depende de c4 y de su propia autorización DDL. | Adelantar tablas oficiales a c2, oficializar o levantar `withdrawals_require_v2`. |
| B2.c6 | Reconstrucción histórica, integridad del agregado y verificación de compatibilidad. Verifica c5 sin fuentes vivas, proyecciones/vectores y v1 byte por byte. | Reconstruir evidencia perdida, oficializar, exponer datos privados o aprobar producto. |
| B3 | Oficialización operacional de Liga compatible con retiradas. Depende de c6 y validación independiente/gates de producto; sólo entonces revisar guard B2.a. | Admitir adopción por mera existencia de manifest ni activar administrativamente G0.4. |
| B4 | Política de Copa. | Reinterpretar `cup-source-v1`, seeding o clasificación de Copa desde c1. |
| G0.4 | Activación administrativa de retirada y adopción legacy auditada. Incluye resolver solicitudes/reportes con auditoría y presentación Blade/React, tras aprobaciones aplicables. | Inventar prueba perdida, resultados o posiciones. |

B5 conserva el cierre integrado de G0.3. c1 no cambia endpoints, permisos, UI,
rankings vivos, desempates, mínimos, pesos, alineaciones ni sustituciones.
Autoría legacy y los LOW de B2.b siguen explícitos; el diseño de tablas no los
da por resueltos.

Las garantías forward-only, ausencia de backfill y recuperación segura del DDL
se aplican también a las migraciones **propias** de c2b/c5, sin incluir sus tablas
en c2 ni anticipar su aprobación. C5 exige primero formato y decisiones
relevantes explícitamente aprobados; c6 verifica después reconstrucción,
integridad histórica y compatibilidad de lo persistido.

## B2.c3+c4 — Implementación local

El alta Blade y el POST administrativo API pasan el administrador a
`CategoryMutationService`. El servicio bloquea el campeonato e inserta la
categoría y su genesis `empty_instrumented` en la transacción existente de
mutación de portada. La llamada de servicio sin usuario identifica al writer
por su clave de sistema. El inventario de alta no encontró comandos, jobs ni
importaciones operacionales de categorías. `DatabaseSeeder` siembra datos de
demostración y `E2ESmokeSeeder` siembra fixtures con SQL acotado al entorno E2E.
Esos datos sintéticos y las factories no acreditan un alta operacional.

D07 conserva el algoritmo y la raíz exclusivos por campeonato. Las
categorías archivadas quedan excluidas de la sustitución. El writer contrasta
el calendario vivo con el manifest acreditado cuando existe y establece
`legacy_boundary` para el alcance contemporáneo observado cuando procede.
La lista del lote se verifica por categoría y por run tras insertar todos los
manifests. El relevo de DP-1 se limita a este recorrido. La genesis aislada
sigue sujeta al borrado ordinario del contenedor autorizado por E6. El
manifest permanece protegido bajo borrado directo y ancestral. Una retirada
precalendario acreditada puede quedar fuera de la cohorte de la primera
generación y sigue presente en la historia.

La composición E4 usa el mutex de categoría para el recorrido ordinario y
el camino existente de D07 para cambiar una cohorte con Liga. El primer
validado se reconoce en vivo o en los estados anteriores o posteriores de
una revisión. El reemplazo por campeonato y el cambio de inscripción,
entrada o pareja comparten transacción cuando hay calendario. Una categoría
hermana que impida regenerar bloquea también el cambio de cohorte. El
borrado global de un jugador con una entrada en una categoría con Liga
requiere quitar esa entrada primero por el recorrido de composición
autorizado. La retirada, las correcciones y la reprogramación siguen sus
writers propios.

Genesis, manifests y observaciones usan JSON UTF-8 sin espacios ni escape
de Unicode o barras, claves de objeto en orden lexicográfico, listas en
orden explícito y escalares enteros, texto, booleanos y nulos. El digest
SHA-256 hexadecimal en minúsculas corresponde a los bytes del payload. El
manifest `league-generation-v1` identifica el generador `round-robin-v1`,
genesis, lote UUID v4, secuencia, categorías y coordenadas deportivas por
valor. Fecha y pista siguen en el calendario vivo y en la evidencia que
corresponda a los cambios administrativos. Las revisiones sólo enlazan
manifest cuando se acredita ID, ronda, lados y digest del fixture. Las
revisiones históricas mantienen sus bytes y el archivo conserva la causa
`archive_event_id`.

La huella de retirada v3 incluye la versión explícita, proyecciones SQL
declaradas y tipadas, contexto de frontera y manifest y los conjuntos de la
decisión. Una categoría legacy sin frontera requiere una preparación
autorizada que observa su estado actual bajo bloqueo antes de previsualizar.
El recorrido de retirada continúa siendo interno. La confirmación v3 registra
observación y versión dentro de la misma unidad que estado, retirada y
revisiones. `category_entry_withdrawal_confirmation_versions` añade una
marca independiente y restrictiva por retirada v3. La marca permite
distinguir una observación v3 ausente de un registro antiguo v2, incluso
sin partidos. Se crea con un único DDL forward-only. El esquema c2 y las
tablas de ADR-062 se conservan. No hay backfill y los reintentos históricos
siguen contrastando su digest y hora originales. Si un reintento omite la
versión, el writer usa la registrada para esa retirada. Una confirmación
nueva usa la huella v3.

`LoadLeagueCompetitionSource` utiliza la raíz y el lector de alcance
existentes. `withLockedSource` entrega la fuente al consumidor dentro de
la misma unidad física. Contrasta los manifiestos con el calendario,
las revisiones y la causalidad, incluye todas las rondas en la clasificación
y devuelve S/A/E/P, referencias oficiales y diagnósticos de impedimento
deportivo, procedencia insuficiente o incoherencia técnica. La Liga v2
usa el umbral aprobado de dos elegibles. La activación y la persistencia
oficial quedan en c5+c6/B3. Las versiones v1 mantienen sus fuentes,
serializadores y digests.

## B2.c5+c6 — Contrato de evidencia oficial Liga v2

Base comunicada `9784fce`. c4 acredita que una revisión del fixture
instrumentado pertenece al manifest vigente, que la cadena arranca en el
estado generado y que las diferencias deportivas tienen cobertura. La
corrección focal de c4 se aceptó con 21 pruebas y 112 aserciones.

### DDL de c5

El SQL literal de [fuentes](../backend/database/schema/league-official-v2/category_official_result_sources.sql),
[participantes](../backend/database/schema/league-official-v2/category_official_result_participants.sql)
y [triggers](../backend/database/schema/league-official-v2/immutability.sql)
fija las dos tablas y los cuatro triggers de esta migración CREATE-only.
`TOKEN` se sustituye únicamente por el identificador de ejecución del
journal. La FK de cada tabla a la raíz usa RESTRICT en ambas direcciones.
El SHA-256 de los bytes de fuente se comprueba en SQL. La correspondencia
con el digest de la raíz y con las proyecciones se comprueba al persistir
y reconstruir. Los CHECK fijan las tres combinaciones de cohorte, elegibilidad
y retirada, la exclusividad individual/pareja y la forma básica de miembros.
La aplicación comprueba el orden, la canonicalización y la pertenencia deportiva.

La admisión usa MariaDB 11.4, la conexión dedicada admitida por c2b,
un mutex por destino, preflight y el journal fsync de ADR-041. Las tablas
llevan el token de propiedad. Cada CREATE tiene intención durable, ACK
y verificación antes del recibo final. Un journal inconcluso o una
colisión exige inspección y recuperación manual autorizada. El
procedimiento remoto queda pendiente y `down()` se rechaza.

Para recuperar una ejecución incierta, conservar el journal y contrastar el
token, los CREATE reconocidos, `SHOW CREATE TABLE`, los triggers asociados,
las dependencias, las filas y el registro en `migrations` con el destino
admitido. Sólo una intervención autorizada puede reconciliar objetos de
propiedad confirmada o resolver el journal. Un esquema parcial, con datos o
de propiedad dudosa requiere mantener la ejecución bloqueada. El estado
`schema_verified_awaiting_laravel_record` acredita el esquema vacío y termina
la fase DDL. El registro de Laravel se comprueba por separado.

### Contrato canónico

Se usa `ResultRevisionCanonicalJson`, JSON UTF-8 sin espacios ni escape
de Unicode o barras, claves de objeto en orden lexicográfico y nulos
explícitos. Los objetos son cerrados, las listas pueden estar vacías y
conservan su orden. IDs y secuencias son enteros positivos, estadísticas
y tanteos enteros, flags booleanos. SHA-256 hexadecimal minúsculo sobre
los bytes exactos. El objeto raíz contiene estas claves obligatorias.

| Clave | Forma |
| --- | --- |
| `schema`, `competition_part` | Literales `league-source-v2`, `league`. |
| `category` | `id, championship_id, season_id, modality`. |
| `rules` | `version, match_target_score, points_total, close_loss_minimum, winner_points_close, loser_points_close, winner_points_otherwise, loser_points_otherwise, two_participant_tie, multi_participant_tie, minimum_eligible`. |
| `provenance` | `genesis, manifests`. Genesis contiene `id, digest, document`. Cada manifest contiene `id, digest, previous_sequence, previous_digest, document`. |
| `sets` | `S, A, E, P`, listas de IDs en orden ascendente. |
| `participants` | Lista por ID con `id, entry_type, player_id, team_id, members, cohort_member, eligible, withdrawal`. Los miembros contienen `player_id, role` en orden por jugador. La retirada nula o `id, observation_id, affected_player_id, context, manifest_id, confirmation_version`. |
| `fixtures` | Lista por ID con `id, round_id, home_entry_id, away_entry_id, outcome, state, revisions, withdrawal_cause`. |
| `classification` | Lista por posición con `position, entry_id, played, wins, losses, points, games_for, games_against, games_diff`. |

Genesis conserva el documento exacto `schema, category_id, championship_id,
modality, boundary_kind, boundary_origin, observed`. `observed` vale
`[]` en `empty_instrumented`; en `legacy_boundary` es un objeto
`scope, round_ids, fixture_ids`. El manifest contiene `schema,
category_id, championship_id, modality, genesis_id, genesis_digest,
generation_sequence, generation_run_id, provenance_type, generator_version,
affected_categories, cohort, rounds, fixtures`. En el manifest,
`cohort` usa `id, entry_type, player_id, team_id, members`,
`rounds` usa `id, order, type, phase, stage` y `fixtures` usa
`id, round_id, home_entry_id, away_entry_id`. Se cotejan los digests
originales al recodificar cada documento con el mismo canonicalizador.

El estado deportivo contiene `status, home_score, away_score,
winner_entry_id, reports`. Cada reporte contiene `id, side, player_id,
home_score, away_score, status`. Una revisión contiene `id, sequence,
manifest_id, event, before, after, withdrawal_id, archive_event_id,
report_id` y conserva así incluso una atribución con proyección deportiva
idéntica. Desde R1, `report_submitted` admite además la validación directa: desde
el estado inicial vacío hasta `validated`, con un único reporte `validated` cuyo
tanteo coincide con el del partido. `reports_disagreed` admite partir de
`validated` solo si la revisión anterior es esa validación directa. El esquema,
los documentos emitidos y sus digests no cambian. La causa de cancelación es nula o contiene `id, withdrawal_id,
observation_id, action, previous` con el estado deportivo anterior.

El digest relativo a este documento excluye nombres, autorizaciones,
actores, programación, motivos, los hashes completos c2b, el digest
de confirmación y el hash de la observación operacional. c4 valida bajo
bloqueo las cadenas operacionales, sus digests originales, las
observaciones y los vínculos causales con retirada y archivo. E5 resuelve
la identidad y su autorización pública al emitir. c6 verifica la
continuidad deportiva, los vínculos por valor y la cadena de la categoría.
El manifiesto conserva la composición declarada del lote. La comprobación
de sus filas hermanas, los actores y la cronología operacional corresponde
a c4 durante la emisión.

El ruleset `league-ranking-v1` congela individuales a 10, dobles a 12,
reparto 2–1 con ocho juegos de la parte perdedora y 3–0 en los demás casos,
mínimo de dos elegibles y orden primario por puntos. El empate de dos se
resuelve por victorias y diferencia en sus enfrentamientos directos. El de
más de dos usa diferencia y juegos a favor globales. Un empate deportivo
residual bloquea la versión.
Sólo cuentan los `genuine_eligible`. Los resultados genuinos frente a
retirados conservan snapshot y las cancelaciones conservan su causa y el
estado previo por valor.

### Emisión, identidad y reconstrucción

`PersistLeagueOfficialResultV2::persist` abre el recorrido por
`LoadLeagueCompetitionSource::withLockedSource`. La proyección deportiva,
la resolución de identidad de P y el actor, la raíz, la fuente, los
participantes, las filas de E y los snapshots comparten la conexión
física fijada por c4. Las identidades se resuelven con los permisos
vigentes al único `officialized_at`, mediante los servicios existentes.
El snapshot interno incluye a retirados. La etiqueta pública de un
jugador conserva las restricciones de menores y la de dobles sigue
el contrato vigente del nombre de equipo. La composición deportiva se
conserva por IDs y roles. La identidad pública de retirados se reserva
para la presentación posterior de G0.4. `public_anonymized_at` nace nulo.

Antes del COMMIT el writer vuelve a leer los cinco conjuntos persistidos
y verifica bytes, digest, claves, valores deportivos, clasificación,
lados, ganador, identidad emitida e instante de auditoría. El verificador
histórico usa este mismo contrato de igualdad con lecturas de las tablas
oficiales. Puede verificar una versión reabierta. La comparación de
identidad histórica comprueba la forma y la concordancia de proyecciones.
La autorización histórica queda acreditada en la emisión, separada del
digest deportivo.

El lector recibe el esquema esperado. Para v2 exige fuente, P, E y los
snapshots esperados. Para v1 contrasta el digest con la fuente v1 suministrada
por su llamador y verifica las proyecciones con el serializer existente.
La composición v1 histórica no se puede recuperar por valor sólo desde
sus filas antiguas. La ausencia de todos los hijos v2 tras SQL privilegiado
arbitrario puede parecerse a una versión antigua sin discriminante.
Las FK, triggers y guardas ordinarias protegen esa evidencia. B3 conserva
la activación operacional, el recorrido de preparación y sus gates.
La prueba de incertidumbre DDL interrumpe el retorno al migrador después
de un CREATE real. Es una inyección controlada del ACK, con journal
pendiente y rechazo de replay.

### Estructura del calendario verificada por c6

c6 aplica a cada manifest conservado, no sólo al vigente, las mismas
invariantes estructurales que c4 exige al calendario vivo. Para una
cohorte de tamaño N, con N mayor o igual que 2:

- N par exige N-1 rondas y N impar exige N rondas.
- Los órdenes de ronda son exactamente los consecutivos de 1 a R.
- Cada ronda contiene exactamente floor(N/2) encuentros.
- Cada pareja de la cohorte aparece una sola vez y ningún participante
  repite en una ronda.

Las rondas mantienen tipo `league`, fase `league` y etapa `matchday`, y
los fixtures sólo referencian rondas y miembros del propio manifest. El
cálculo usa únicamente el documento decodificado. No consulta tablas
deportivas vivas ni servicios reglamentarios mutables. Con todas las
parejas y sin repeticiones por ronda, el número de rondas y el reparto
por ronda se implican mutuamente. Un reparto irregular con el número
reglamentario de rondas requiere por tanto un conjunto de parejas
incompleto. c6 verifica las tres invariantes de forma explícita y
nombra cada causa de rechazo por separado.

### Vectores congelados

Los archivos en `backend/tests/Fixtures/official-results/` contienen los
bytes canónicos exactos. IDs, modalidad, horarios y UUID sintéticos se
fijan con fixtures reproducibles. Cada prueba genera el calendario con
D07, pasa la fuente por c4, emite con el writer y reconstruye desde c6.
El caso manifestado conserva tanto un genuino contra un retirado como
cancelaciones causales. El caso precalendario usa el genesis vacío real.

| Vector | SHA-256 |
| --- | --- |
| `league-source-v2-singles.json` | `422e56da0e691ff9d4b3c47a3148d00878f3960570d549592b5ff3ae8c478b3f` |
| `league-source-v2-manifested.json` | `7850c0ceef4b572186b664fd911d3aabe83277ed0352f8876d091f2f10a33658` |
| `league-source-v2-doubles.json` | `c9f15000793a52b9791ebe033b127c5d32c1f93fa5441a6445ffbd11fa439f02` |
| `league-source-v2-precalendar.json` | `42c53781d582eb1be66893bf2bf49e6c8833fdd64f226e482fd779e21e17ea5e` |

La representación efectiva de MariaDB 11.4.10 se fija en los artefactos
[fuentes](../backend/database/schema/league-official-v2/category_official_result_sources.effective.sql)
y [participantes](../backend/database/schema/league-official-v2/category_official_result_participants.effective.sql).
El migrador contrasta `SHOW CREATE TABLE` completo con esos artefactos y
verifica los triggers, FK y la ausencia de filas iniciales.

## B3 — Activación operacional

La rama de implementación parte de `c988421bdc054f7acec79278d9aafbf27b16af06`.
El POST de Liga en Blade y el servicio ordinario usan el writer v2. Copa
conserva su política, semillas, requisitos y lifecycle. E1–E6, DP-1, DM-2 y E4
conservan su alcance.

### Preparación y autoridad de emisión

El evaluador administrativo lee c4 bajo la raíz protegida. Devuelve disponibilidad
o un rechazo distinguible por oficial vigente, archivo, impedimento deportivo,
procedencia insuficiente o integridad. Usa el proyector de emisión y las reglas
congeladas para detectar un empate deportivo residual. Los diagnósticos usan
códigos y contextos controlados. La lectura no escribe genesis, manifests,
observaciones, revisiones ni versiones oficiales.

La confirmación invoca `PersistLeagueOfficialResultV2` dentro de
`LoadLeagueCompetitionSource::withLockedSource`. La raíz de competición fija
READ COMMITTED antes de BEGIN en el PDO que conserva hasta el final. Dentro
del mutex de categoría se obtiene una fuente nueva, se validan sus referencias
y se conserva el orden c4/E6. La última fase bloquea autorizaciones, jugadores
y usuarios, valida al administrador activo y toma los snapshots de identidad.
Liga v2 identifica las autorizaciones y bloquea cada registro por la clave
primaria en orden de jugador e ID. Una búsqueda bloqueante por el índice
secundario puede retener una entrada que necesita una revocación mientras
espera la fila primaria. Tras bloquear los jugadores se comprueba que la
pertenencia de las autorizaciones siga siendo la misma. Si un alta o enlace
se adelantó a esos locks se aborta la unidad con conflicto de concurrencia.
Se exige historia contigua, se genera el ordinal consecutivo y se comprueba
el agregado persistido antes del commit. El slot vigente sigue bajo unicidad
de MariaDB.

Emisión y reapertura de Liga exigen raíz propia. Rechazan una transacción
ambiental, tanto READ COMMITTED como REPEATABLE READ, antes de tocar el trabajo
del llamador. El controlador Blade invoca ambos servicios directamente.
Las invocaciones anidadas anteriores pertenecían a harnesses de prueba. Los
harnesses B3 retienen las barreras dentro del recorrido real o prueban el
rechazo previo y la preservación de la transacción externa.

Emisión conserva `LeagueAlreadyOfficialException`,
`LeagueOfficializationNotReadyException`, `CategoryArchivedException`,
`InvalidOfficialResultActorException` y la ausencia tipada de categoría.
La incoherencia deportiva determinista que impide clasificar usa el grupo de
empate de las reglas v2. Los errores SQL 1213/1205 y 1062 de las dos
restricciones de raíz conocidas se traducen a conflicto recuperable sólo con
atribución a la conexión protegida y rollback confirmado sin fallo de
limpieza. Los demás errores conservan su causa y el outcome del coordinador.
Un commit incierto queda propagado sin replay.

### Lifecycle y consumidores

El discriminante es la evidencia hija de c5. Una fuente presente exige fuente,
P, E y snapshots v2 coherentes y verificados por c6. Participantes sin fuente
son un fallo de integridad. Una operación que espera v2 exige ese esquema
aunque falte la fuente. Una raíz histórica admitida sin hijos v2 lee las
proyecciones v1. El caso explícito de verificación criptográfica v1 sólo
dispone de esa garantía si el llamador suministra la fuente original.
La desaparición privilegiada de toda la evidencia hija v2 puede hacer que
una raíz sea indistinguible de una antigua v1.

La reapertura verifica v2 antes de escribir, cambia sólo el lifecycle
permitido y vuelve a exigir v2, cotejando la fuente, proyecciones e identidad
por valor. La versión histórica conserva su origen. Una oficialización
posterior requiere procedencia suficiente y usa v2 con el siguiente ordinal.
El mínimo es dos elegibles. Una raíz de ordinal 1 puede usar formato v2.

La card Blade prepara disponibilidad y verifica la evidencia histórica v2.
El detalle muestra el ordinal y el formato de fuente y lee proyecciones
persistidas. El lector público usa un lock compartido de categoría durante
la selección de raíces, la carga, la visibilidad efectiva y la verificación
del agregado. Serializa exclusivamente las filas E de v2 bajo el contrato
JSON anterior. El lector histórico v1 y el de Copa conservan sus
proyecciones. Los snapshots v2 de partidos genuinos pueden referenciar
participantes de P sin fila en E. El detalle Blade muestra referencias de
partido directamente y E6 protege P y las referencias de fixtures por su
propia evidencia. React, rankings vivos, exportación y conocimiento
canónico mantienen sus fuentes y sus contratos.

### Preparación de un despliegue posterior

Antes de activar remotamente hay que acreditar la cobertura de todos los
writers de categoría, calendario, composición, resultados, retirada,
archivo, borrado y oficialización, incluidos procesos en segundo plano y
herramientas administrativas. Retirar o cercar binarios incompatibles y
aplicar freeze de escrituras cuando lo requiera el cambio de versión o la
ejecución del DDL ya autorizado para ese entorno. Confirmar el cierre del
campeonato previo según E1 y excluir procedimientos de adopción retroactiva.
Un rollback operativo debe conservar tablas, triggers, manifests, revisiones
y evidencia oficial. Un binario que desconozca esa evidencia no puede
reanudar escrituras. La aceptación integrada de E6 y la auditoría global
preceden a integrar o desplegar.

### Entradas y dependencias revisadas

| Superficie | Recorrido |
| --- | --- |
| Emisión y preparación | Controller y card Blade, servicio ordinario, readiness, loader c4, proyector, reglas, writer y verificadores c5+c6. Las rutas POST de Liga y Copa son independientes. No hay jobs, comandos ni ruta API de escritura de resultados oficiales. |
| Reapertura y guardas | Servicios de reapertura, mutex `OfficialResultLockService`, guardas de resultados y composición, writers de revisiones, retirada, D07–D10, archivo/reactivación y borrados directos o ancestrales. |
| Lectura | Card, detalle y formulario Blade, servicio público, controlador API y Resources de Liga/Copa. Los recursos v2 de Liga publican las filas persistidas E y excluyen P, las fuentes y referencias privadas. |
| Consumidores | La API de campeonato en React alimenta el resumen de categoría, clasificación y Copa. Los rankings, el PDF y el histórico vivo utilizan sus propios datos deportivos. E6 y el detalle Blade leen snapshots mediante sus referencias directas. Ninguna de estas superficies necesita una fila de clasificación para cada lado de un snapshot v2. |
| Transacciones de los llamadores | Blade invoca emisión y reapertura de Liga fuera de transacciones. `OfficialResultRaceWorker` y los workers de retirada tenían casos con transacción ambiental. Se adaptan a las raíces reales y se mantiene cobertura de su rechazo seguro. Los fixtures de migración, Copa y compatibilidad histórica siembran versiones v1 explícitamente. |

## B4.1 — Consumo por la Copa

La Copa B4 consume la carga verificada `league-source-v2` de la versión
oficial vigente: clasificación, participantes elegibles y coordenadas de la
categoría. No escribe en las tablas v2 ni altera su digest. La reapertura
ordinaria de Liga queda bloqueada mientras exista un cuadro vivo vinculado a
esa versión (`league_reopen_cup_draw`). Las versiones v1 no alimentan la Copa
B4. [Contrato B4](41-cup-withdrawals.md).

## B4.2 — Lectura del cuadro y resolución de Copa

La confirmación de retiradas de Copa y la generación de las fases posteriores
revalidan la clasificación oficial vinculada al cuadro. Las operaciones
conservan las inscripciones, partidos, revisiones, manifests, genesis, versiones
y snapshots de Liga. Una retirada compromete el cuadro vigente y D09 deja de
poder retirarlo, por lo que la guarda de reapertura de Liga sigue vigente.
[Contrato B4.2](41-cup-withdrawals.md#5-b42--retiradas-tras-el-sorteo).

## B4.3 — Fuente histórica de Copa v2

El candidato de Copa referencia por ID, ordinal, esquema y digest la versión
oficial de Liga acreditada en el cuadro. La reconstrucción aplica
`VerifyLeagueOfficialResult` a esa versión y compara clasificación e
identidades de procedencia con `cup-draw-v1`. Las renuncias se comprueban
contra la versión de Liga que justificó cada una, aunque una posterior haya
determinado el cuadro. La preparación y la reconstrucción son lecturas.
[Contrato B4.3](41-cup-withdrawals.md#6-b43--evidencia-cup-source-v2).

La emisión persistente de Copa v2 (B4.3b) no modifica filas de Liga: una
versión de Copa nunca escribe `category_official_league_rows` ni las tablas
`category_official_result_sources/participants`, y la reapertura de Copa v2
conserva intacta la versión de Liga que acredita el cuadro. La reapertura de
Liga sigue bloqueada por el cuadro acreditado (`league_reopen_cup_draw`),
también alrededor de una reapertura concurrente de Copa v2.
`VerifyLeagueOfficialResult::assertRoot` admite ahora la parte de competición
como parámetro y conserva `league` por defecto.
[Contrato B4.3b](41-cup-withdrawals.md#7-b43b--agregado-oficial-de-copa-v2).

B4.3c activa la dependencia desde Blade. La generación ordinaria consulta
Liga v2 vigente y verificable. Una renuncia vigente cambia la selección de
Copa. La emisión y reapertura de Copa conservan la evidencia de Liga y
mantienen la protección de su reapertura mientras exista el cuadro vinculado.

## G0.4 — Resoluciones de incidencia en league-source-v2

G0.4 amplía `league-source-v2` sin cambiar su esquema ni los bytes de los
vectores anteriores. Las decisiones están en [07](07-decisions.md#g04--resolución-auditada-de-incidencias-de-liga)
y la persistencia en [42](42-league-incidents-and-withdrawal-administration.md).

- **Proyección.** Si el partido tiene resoluciones, el fixture incorpora la
  clave opcional `incident_resolutions`. Cada entrada contiene `id`,
  `revision_sequence`, `evidence_digest` y la copia canónica `evidence`. La
  clave no aparece cuando el partido no tiene resoluciones, y nunca aparece
  vacía. No se proyectan el motivo, el administrador, la fecha, la operación ni
  el comentario del jugador.
- **Snapshot.** `LoadLeagueCompetitionSource` lee las resoluciones del partido o
  de sus reportes y solicitudes, bajo el mismo bloqueo, en
  `CompetitionSnapshot::$incidentResolutions`.
- **Clasificación.** Una cobertura inconsistente produce
  `inconsistent_incident_resolution`. Las solicitudes cerradas dejan de producir
  `pending_reschedule`, aunque siguen sujetas a la coherencia de estado y autor
  (`inconsistent_reschedule`). Los reportes cerrados en su totalidad dejan de
  producir `unresolved_reports`. Una resolución nunca convierte un partido en
  validado.
- **Verificación.** `VerifyLeagueOfficialSportV2` comprueba:
  - orden y unicidad global de las resoluciones;
  - el payload, y que su huella coincide;
  - que pertenecen al fixture, sin duplicados por tipo;
  - que el ancla es como máximo el número de revisiones;
  - que el jugador corresponde al lado;
  - para un reporte, que existe en el estado final con los mismos valores y que
    lo introdujo una revisión anterior al ancla;
  - para una solicitud, el estado `submitted`.

  El evento `withdrawal_not_played` acepta reportes previos solo si todos están
  cerrados con un ancla anterior a la revisión de la retirada.
- **Vector.** El décimo vector es `league-source-v2-incidents.json`
  (`c4a4221388988f359be22690ca718b6dddc5778e2e849e4987b98d2fc46003af`). Contiene
  un reporte huérfano cerrado en un partido `not_played` y una solicitud cerrada
  en un partido validado. Los nueve vectores anteriores no cambian ni contienen
  la clave.

### Comprobación causal antes de emitir (G0.5b-FIX M01)

La copia canónica de una resolución contiene `revision_sequence`, pero no
`revision_digest`. G0.5b-FIX no cambia el formato ni los vectores: la
comprobación completa del ancla se hace donde el diario vivo está disponible.

- **Antes de emitir.** `LoadLeagueCompetitionSource`, bajo el bloqueo de la
  categoría y tras verificar la cadena de revisiones, aplica
  `LeagueIncidentEvidence::anchored` a cada resolución. Comprueba la
  pertenencia a la categoría y al partido, la existencia de la secuencia, el
  digest, que el reporte figure en el prefijo anclado y que el ancla preceda a
  la retirada que consumió el partido. No compara relojes (G0.5b-FIX2).
  [Regla](42-league-incidents-and-withdrawal-administration.md#ancla-causal-verificada-m01).
  Una discordancia añade `inconsistent_incident_resolution`, readiness la trata
  como fallo técnico (`league_source_integrity`) y la emisión se rechaza sin
  escribir. Las discrepancias entre `recorded_at` y `resolved_at` son solo un
  aviso técnico en el log.
- **Límite de la evidencia persistida.** El diario no prueba a posteriori la
  cabeza exacta de cada cierre. Un ancla anterior real y causalmente
  compatible es indistinguible de una legítima. La garantía de cabeza reside
  en el writer, que la captura bajo el bloqueo del partido.
- **Límite del verificador histórico.** `VerifyLeagueOfficialSportV2` solo
  puede comprobar lo que el documento congela: que la secuencia no supera el
  número de revisiones y que el reporte se introdujo antes del ancla. No puede
  recomprobar el digest ni el prefijo anclado de un agregado ya emitido. Un
  agregado emitido antes de G0.5b-FIX con un ancla discordante seguiría
  verificando byte a byte. Solo una nueva clasificación en vivo, tras una
  reapertura, lo detectaría.
- Los diez vectores conservan sus bytes y sus digests.

## G0.5b-CLOCK — Integridad histórica ante discontinuidades del reloj

Los instantes persistidos (`recorded_at`, `observed_at`, `resolved_at`,
`withdrawn_at`, `officialized_at`, `reopened_at`) declaran cuándo escribió
cada writer según el reloj de la aplicación (UTC, sin cambio horario). No
acreditan por sí solos el orden entre escrituras independientes: un ajuste del
reloj puede retrasar una escritura posterior. El orden causal se acredita con
lo que los writers capturan bajo bloqueo y con las referencias persistidas.
Las discrepancias cronológicas que no deciden nada se tratan como diagnóstico,
con el mismo criterio que
[M01](42-league-incidents-and-withdrawal-administration.md#ancla-causal-verificada-m01).

### Observación de retirada

`LeagueWithdrawalObservation::read()` conserva las comprobaciones de
identidad, pertenencia, contexto, génesis, versión, digest, composición,
calendario y causas. Cambian dos reglas:

- **`manifested_generation`.** Ya no exige `observed_at >=
  manifest.recorded_at`. La observación nombra el manifiesto por id, digest,
  secuencia, run y tipo, y la retirada lo leyó bajo el bloqueo de la
  categoría. Esa referencia prueba que el manifiesto la precedía. La carga de
  Liga sigue exigiendo que sea el manifiesto vigente
  (`withdrawal_from_noncurrent_manifest`). La regeneración se niega mientras
  exista una observación `manifested_generation`.
- **`before_first_generation`.** Ya no exige `observed_at <=
  first.recorded_at`. El writer captura el contexto bajo bloqueo sin ningún
  manifiesto, y la generación solo inscribe entradas aprobadas. Por eso la
  regla causal es más estricta que la anterior: ningún manifiesto de la
  cadena, primero o posterior, puede contener la entrada retirada. Antes solo
  se comprobaba el primero.

`LeagueWithdrawalObservation::temporalDiagnostics` devuelve
`observation_recorded_before_manifest`,
`observation_recorded_after_first_manifest` o `unreadable_timestamps`.
`LoadLeagueCompetitionSource` las registra con `Log::warning`, con categoría,
retirada y códigos, sin datos personales. No bloquean.

### Ciclo de vida de la raíz oficial

`VerifyLeagueOfficialResult::assertRoot`, compartido por Liga v1/v2 y Copa v2,
ya no exige `reopened_at >= officialized_at`. Solo los writers de reapertura
pasan una raíz de `official` a `reopened`, bajo bloqueo, y esa transición
acredita el orden. Se conservan el estado, la plaza vigente, el autor, el
motivo y la presencia de `reopened_at`.
`VerifyLeagueOfficialResult::lifecycleDiagnostics` devuelve
`reopened_before_officialized` o `unreadable_timestamps`, y la preparación de
Liga lo registra como aviso.

### Comparaciones examinadas

Revisión acotada de procedencia, observaciones, revisiones, retirada,
resoluciones, oficialización y reapertura de Liga y Copa.

| Comparación | Clasificación | Decisión |
| --- | --- | --- |
| Observación `manifested_generation`: `observed_at >= manifest.recorded_at` | Dependencia temporal capaz de invalidar permanentemente evidencia legítima. Con el reloj retrasado, el reintento falla (`withdrawal_manifest_identity`), la carga pasa a `technical_failure` y la oficialización se rechaza. | Corregida. Orden causal por referencia al manifiesto. Diagnóstico. |
| Observación `before_first_generation`: `observed_at <= first.recorded_at` | Dependencia permanente. El reintento falla (`withdrawal_before_first_generation`), la regeneración se rechaza (`league_provenance`) y la oficialización también. | Corregida. Ningún cohort puede contener la entrada. Diagnóstico. |
| Raíz oficial: `reopened_at >= officialized_at` | Permanente en la reapertura v1, que no reverifica: persiste y readiness queda en `league_history_integrity`. Transitoria en Liga v2 y Copa v2, que reverifican antes de confirmar. | Corregida. Orden por la máquina de estados. Diagnóstico. |
| Copa: `resolved_at >= withdrawn_at` de la causa (`CupSportingProgress::assertResolutions`) | Rechazo transitorio recuperable. La retirada y la generación de fases posteriores releen la Copa bajo bloqueo antes de confirmar. Una discordancia revierte la transacción sin persistir nada y se supera cuando el reloj alcanza el instante de la causa. | Conservada. La causa ya se acredita también por la FK de la resolución. |
| Copa: `resolved_at` no decreciente entre walkover y doble retirada | Rechazo transitorio recuperable, por la misma relectura bajo bloqueo. El orden se acredita también por el id de la misma tabla. | Conservada. |
| Resoluciones de incidencias: `recorded_at` frente a `resolved_at` | Ya era diagnóstico desde G0.5b-FIX2. | Sin cambios. |
| Diario de revisiones, génesis y manifiestos | El orden se acredita por secuencia, digest y encadenamiento. Ninguna comparación de instantes. | Sin cambios. |
| Atestación especial: fecha del partido frente a `withdrawn_at` (`special_verification_match_ids`) y clasificación pasada/futura | Regla temporal funcional. Se recalcula con el instante de decisión persistido, también en los reintentos. | Conservada. |
| Reapertura: `reopened_at` igual al instante escrito, en la misma transacción | Comprobación de escritura, no de causalidad entre escrituras. | Conservada. |
| Archivo de categoría, caducidad y edad de autorizaciones, publicación y retenciones | Reglas temporales funcionales. | Conservadas. |

### Límites de las garantías retrospectivas

- Los instantes persistidos no prueban a posteriori el orden de dos
  escrituras independientes. La garantía causal reside en los writers, que
  capturan el contexto bajo bloqueo y en la misma transacción.
- Una observación `manifested_generation` que nombre un manifiesto anterior
  real y coherente solo se detecta porque la carga exige el manifiesto
  vigente. El verificador histórico no puede recomprobarlo en un agregado ya
  emitido.
- Los rechazos transitorios de Copa bloquean, durante como mucho la amplitud
  del retroceso, la generación de fases posteriores o una segunda retirada del
  mismo partido. No se pierde evidencia.
- No se añaden migraciones, formatos canónicos ni mecanismos de ordenación
  persistida. Los diez vectores conservan sus bytes.
