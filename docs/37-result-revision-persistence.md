# Persistencia de revisiones de resultado — G0.3-B2.c2b

## Etapa 2 — autorización y dependencia documental

El 2026-11-15 el usuario autoriza la implementación local y las pruebas aisladas
de writers transaccionales y precondiciones administrativas desde
`develop @ 25eaa15`. D1 y D2 quedan expresamente aprobadas en
[decisiones](07-decisions.md#g03-b2c2b--d1d2-precondición-administrativa-y-autoría-en-calendario).
La autorización no incluye guards de borrado de contenedores E6, P1/P2, c3,
preview v3, operaciones Git de escritura ni acciones remotas.

El usuario aportó posteriormente el paquete completo de diseño, auditoría
diferencial, adenda final y autorización. Los cinco Markdown superan la
verificación SHA-256. La adenda prevalece: raíz exclusiva RC para edición con
ocupación, sin nuevos locks shared de campeonato y predicados excluyentes.
La implementación local y sus límites se documentan en
[38-result-revision-writers.md](38-result-revision-writers.md); la auditoría
independiente de implementación sigue pendiente. No se afirma que la adenda
haya recibido una segunda auditoría independiente de diseño.

Los apartados siguientes documentan exclusivamente la etapa 1; sus resultados
no acreditan cobertura operacional de etapa 2. La obligatoriedad de tokens y
la preservación de autoría que entonces estaban pendientes se aprueban ahora
como D1/D2 y se implementan en la etapa 2 local descrita en el documento 38.

## Autoridad y frontera

Implementación autorizada exclusivamente para la etapa CREATE-only sobre
`develop @ d62626dbea94ce7bf3dde405ed75ba7de726f61b`. Referencias: ADR-062,
ADR-063, documento 36, diseño corregido c2b y adenda técnica final proporcionados
por el usuario. El SQL literal enlazado abajo reproduce el último candidato;
su aceptación efectiva se registra en `05-testing.md`: MariaDB 11.4.10, foco
normal/inverso 364 tests / 1.709 aserciones y backend completo 3.245 / 27.034,
PASS. Auditoría independiente sin BLOCKER/HIGH; condición obligatoria de
bootstrap E2E real satisfecha con PASS (evidencia en `05-testing.md`). Sin despliegue.

Esta etapa añade una tabla vacía y seguridad de migración. No instala modelo,
repositorio de resultados ni writer operacional. No cambia resultados,
retiradas, rankings, oficialización, regeneración, guards de borrado, contratos
API, Blade, React ni conocimiento canónico. La migración de c2, su ejecutor y
sus seis SQL permanecen intactos. El esquema vacío no acredita cumplimiento E6.

P1/P2, obligatoriedad de tokens/motivos administrativos, preservación de autoría
en edición pura de calendario, retención personal adicional, E1–E5 y política
amplia E3/Copa siguen pendientes. No hay reparación, backfill ni purga autorizada.

## Esquema exacto

- Candidato: [game_match_result_revisions.sql](../backend/database/schema/result-revisions/game_match_result_revisions.sql).
- Representación real: [game_match_result_revisions.effective.sql](../backend/database/schema/result-revisions/game_match_result_revisions.effective.sql).
- Migración: [2026_11_15_000000_create_game_match_result_revisions_table.php](../backend/database/migrations/2026_11_15_000000_create_game_match_result_revisions_table.php).

CREATE único, InnoDB/DYNAMIC, `utf8mb4_bin`, discriminantes/digests `ascii_bin`,
UTC DATETIME(6) explícito sin defaults temporales, sin `updated_at`. No contiene
`actor_name_snapshot` ni evento `baseline_observed`. El actor conocido queda por
ID histórico sin FK de usuario; no se copian nombres, comentarios o perfiles.
`reason` es nullable: la columna no aprueba su captura ni obligatoriedad futura.

Identidad lógica `(game_match_id, revision_sequence)` y unicidad por
`(game_match_id, operation_id)`. La primera secuencia declara `first_observed`;
las posteriores, `continuous`, con predecesor inmediato y FK autorreferente por
categoría/partido/secuencia/digest. Las seis FK usan DELETE/UPDATE RESTRICT.

La FK manifest usa la clave existente `uq_lgm_identity_category_digest`
`(id, category_id, manifest_digest)`. La FK causal usa la clave histórica
`category_entry_withdrawal_matches_match_unique (game_match_id)` y CHECK
`cause_game_match_id = game_match_id`. No requiere ALTER de padres.

SQL prueba existencia de retirada y evidencia del mismo partido. La igualdad
entre `cause_withdrawal_id` y la retirada de esa evidencia, la categoría real
del partido, participantes, acción y contenido de snapshots/digests corresponden
a servicios posteriores. JSON_VALID sólo prueba sintaxis. UNIQUE/FK/CHECK no
impiden UPDATE/DELETE directo de la evidencia hija ni autentican frente a SQL
privilegiado. No se añaden triggers ni nuevas políticas deportivas.

## Ejecución y journal independientes

[GameMatchResultRevisionMigration](../backend/app/Support/Migrations/GameMatchResultRevisionMigration.php)
usa una sesión física PDO dedicada, no persistente y sin ruta Laravel de
reconexión/replay DDL. Comprueba destino antes de conectar y contrasta base y
usuario autenticado. Requiere MariaDB 11.4, InnoDB, padres y claves candidatas
compatibles, migraciones previas únicas, SQL estricto, FK/CHECK activos, nombres
libres y constraints sin colisiones. Rechaza `--pretend` y transacción envolvente.

Allowlist cerrada: local en destinos de desarrollo explícitos; PHPUnit sólo
`test-db:3306/galotxas_testing/galotxas_test`; E2E sólo
`db:3306/galotxas_e2e/galotxas_e2e`. No URL, socket, prefijo, driver alternativo ni
read/write topology. La verificación de esta etapa usa los stacks test y E2E con
`/var/lib/mysql` tmpfs, sin conectar al desarrollo persistente.

La sesión adquiere GET_LOCK propio `g03-b2c2b:<schema hash>` y fija/verifica
`SESSION lock_wait_timeout=5` antes del preflight y del CREATE. No modifica
valores globales. Hashes del DDL y SHOW CREATE completos se comprueban antes de
DDL; una representación de otro patch falla cerrado y exige revisión, sin
regeneración ni aceptación automática. La normalización sólo permite token de
marcador, contador AUTO_INCREMENT de tabla y terminador.

`RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY` es obligatorio: directorio absoluto
existente, persistente bajo control del operador, sin fallback al contenedor.
El journal usa la infraestructura genérica `ExecutionJournal`, sin modificarla,
con directorio e identidad de migración separados de c2. Registra token, destino,
versión, conexión, baseline, hashes SQL/efectivo/migración/ejecutor, timeout,
estados y secuencia. `prepared` debe completarse con escritura, fflush/fsync y
sincronización del directorio antes del primer CREATE; permisos 0600.

En PHPUnit el bootstrap crea un directorio temporal independiente por proceso.
E2E tiene su propio tmpfs explícito, separado del journal c2. Son fixtures
sintéticas efímeras, no un journal operacional remoto.

## Fallos y recuperación

No hay compensación ni DROP automático, incluso tras un CREATE confirmado
vacío. Cualquier fallo posterior conserva tabla y journal. Resultado incierto,
conexión perdida o fallo de journal detienen SQL; no hay reconexión, replay,
adopción ni retry automático. Una ejecución no resuelta bloquea otro intento,
incluso si no hay tabla visible. `down()` siempre rechaza rollback destructivo.

`schema_verified_awaiting_laravel_record` acredita esquema y vacío, no que
Laravel haya registrado ya la migración. Si se interrumpe antes de ese registro,
la tabla sigue presente y un nuevo `up()` no la adopta.

Recuperación exclusivamente manual y con autorización separada:

1. Detener nuevos intentos; conservar el journal íntegro y comprobar que no
   queda un ejecutor activo.
2. Inspeccionar destino, journal, esquema completo, marcador exacto, filas,
   dependencias y registro `migrations`.
3. Sólo con autorización concreta, elegir registrar una vez el esquema ya
   verificado o retirar exclusivamente la tabla propia vacía y repetir con
   token nuevo. Una tabla poblada o ajena no se elimina.
4. Documentar la resolución y conservar el journal anterior fuera del directorio
   activo de intentos sólo después de la resolución aprobada. Nunca editarlo
   para fabricar éxito ni borrarlo para eludir la barrera.

No existe comando/API de recuperación. La eliminación de fixtures intencionales
por tests no es una capacidad del ejecutor ni una autorización operacional.

**Aplicadas en staging el 2026-12-24
([G0.5e](05-testing.md#g05e--migración-y-aceptación-en-staging)) y en producción el
2026-12-25 ([G0.5f](05-testing.md#g05f--despliegue-y-cierre-en-producción)).** C2 y c2b rechazan las
etiquetas remotas por separado. Desde G0.5d.2 solo las admiten durante la ventana
en memoria de [`withdrawals:migrate`](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate).
Las seis migraciones posteriores con guarda usan la de c2b.

## Harness histórico

[ManagesResultRevisionSchema](../backend/tests/Concerns/ManagesResultRevisionSchema.php)
es exclusivo de `testing/test-db/galotxas_testing`, fuera de transacción. Verifica
esquema y vacío; toma LOCK TABLES WRITE para cerrar comprobar-vacío/DROP sin
desactivar FK. Rechaza tabla poblada. Sólo restaura su propia suspensión mediante
el ejecutor c2b, con padres ya presentes, y verifica esquema/vacío.

`LeagueProvenanceMigrationTest` suspende c2b antes de retirar c2, también en
cleanup directo. Restaura c2 y su fila original de migración antes de c2b.
`CategoryEntryWithdrawalMigrationTest` usa orden de retirada c2b → c2 → evidencia
→ retirada; restauración inversa. Ambos conservan DatabaseTruncation y su
cobertura original. No cambia el helper ni artefactos cerrados de c2.

Las cachés de tablas se invalidan al desmontar/restaurar. Un fallo de
restauración invalida RefreshDatabaseState y hace el worker no reutilizable,
con diagnóstico del fallo original y de restauración. No hay desactivación
global de FK para forzar el harness.

## Límites de la verificación

La evidencia exacta está en `05-testing.md`. Los fallos de conexión antes del
CREATE y después de su ACK usan KILL real sobre la sesión dedicada. La segunda
rama inyecta incertidumbre en el wrapper después de que CREATE haya retornado;
no reproduce pérdida real del ACK en red ni interrupción de un CREATE en curso.
Las inyecciones de journal ejercitan la parada conservadora, no acreditan fallo
físico de disco. El test de interrupción de proceso invoca directamente el
runner; el Migrator se verifica por separado.

No se ejecutan writers, recuperación operacional, migraciones remotas ni una
política P1/P2. Las tablas vacías no extienden la protección legacy de los
servicios actuales. Las futuras etapas requieren sus propias aprobaciones y
la matriz de concurrencia acordada; esta etapa no las da por verificadas.

## Gate obligatorio de metadata locks antes de cualquier procedimiento remoto

La matriz específica de metadata locks de c2b es **obligatoria antes de revisar
y autorizar cualquier procedimiento futuro de migración remota**. El bootstrap
E2E exitoso y los ensayos MDL históricos de c2 no la sustituyen ni levantan el
bloqueo vigente de Railway.

Debe ensayarse en MariaDB 11.4 aislada el CREATE real frente a lecturas,
escrituras y locks de metadata sobre cada padre: `categories`, `game_matches`,
`league_generation_manifests`, `category_entry_withdrawals` y
`category_entry_withdrawal_matches`. La evidencia debe identificar sesiones y
locks efectivos, compatibilidad/esperas, duración, impacto sobre otros clientes,
respeto de `lock_wait_timeout=5`, aborto y estado final/journal. Las ramas
inciertas mantienen parada sin replay ni DROP automático.

El procedimiento remoto necesitará además revisión independiente, límites e
intervención documentados, backup verificado y autorización específica. Esta
remediación no ejecuta esa matriz ni prepara un bypass remoto.

**Completada en local el 2026-12-24** sobre MariaDB 11.4.10 y 11.4.12, con las
cinco tablas padre. [Resultados](05-testing.md#metadata-locks-de-c2b). Solo el
bloqueo global de lectura detiene el `CREATE`, que se rechaza con 1205 en el
límite previsto, sin replay ni DROP. No autoriza la ejecución remota.

## Inventario de archivos de esta etapa

Inventario completo de 24 archivos; sin cambios en servicios operacionales.

- [CHANGELOG.md](../CHANGELOG.md)
- [backend/.env.example](../backend/.env.example)
- [backend/README.md](../backend/README.md)
- [backend/app/Support/Migrations/GameMatchResultRevisionMigration.php](../backend/app/Support/Migrations/GameMatchResultRevisionMigration.php)
- [backend/config/result_revision_migration.php](../backend/config/result_revision_migration.php)
- [backend/database/migrations/2026_11_15_000000_create_game_match_result_revisions_table.php](../backend/database/migrations/2026_11_15_000000_create_game_match_result_revisions_table.php)
- [backend/database/schema/result-revisions/game_match_result_revisions.effective.sql](../backend/database/schema/result-revisions/game_match_result_revisions.effective.sql)
- [backend/database/schema/result-revisions/game_match_result_revisions.sql](../backend/database/schema/result-revisions/game_match_result_revisions.sql)
- [backend/docker/docker-compose.e2e.yml](../backend/docker/docker-compose.e2e.yml)
- [backend/tests/Concerns/CreatesResultRevisionFixtures.php](../backend/tests/Concerns/CreatesResultRevisionFixtures.php)
- [backend/tests/Concerns/ManagesResultRevisionSchema.php](../backend/tests/Concerns/ManagesResultRevisionSchema.php)
- [backend/tests/Feature/CategoryEntryWithdrawalMigrationTest.php](../backend/tests/Feature/CategoryEntryWithdrawalMigrationTest.php)
- [backend/tests/Feature/GameMatchResultRevisionMigrationTest.php](../backend/tests/Feature/GameMatchResultRevisionMigrationTest.php)
- [backend/tests/Feature/GameMatchResultRevisionPersistenceTest.php](../backend/tests/Feature/GameMatchResultRevisionPersistenceTest.php)
- [backend/tests/Feature/LeagueProvenanceMigrationTest.php](../backend/tests/Feature/LeagueProvenanceMigrationTest.php)
- [backend/tests/Support/ResultRevisionFaultRunner.php](../backend/tests/Support/ResultRevisionFaultRunner.php)
- [backend/tests/Support/ResultRevisionInterruptionWorker.php](../backend/tests/Support/ResultRevisionInterruptionWorker.php)
- [backend/tests/Unit/GameMatchResultRevisionConnectionGateTest.php](../backend/tests/Unit/GameMatchResultRevisionConnectionGateTest.php)
- [backend/tests/bootstrap.php](../backend/tests/bootstrap.php)
- [docs/05-testing.md](../docs/05-testing.md)
- [docs/36-league-provenance-and-official-evidence.md](../docs/36-league-provenance-and-official-evidence.md)
- [docs/37-result-revision-persistence.md](../docs/37-result-revision-persistence.md)
- [docs/CURRENT_STATE.md](../docs/CURRENT_STATE.md)
- [docs/README.md](../docs/README.md)
