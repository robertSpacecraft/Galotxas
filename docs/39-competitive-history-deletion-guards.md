# E6 — Protección de historia competitiva en borrados y regeneración

**Estado de implementación vigente:** los registros de §§16–25 describen las
entregas locales previas. §26 registra C1.2-B: protección operacional local de
ancestros, auditada y commiteada en `8ddc374`. §27 conserva la cualificación C
y su NO-GO inicial por C12C-H1; §28 registra la corrección M1 y su auditoría
diferencial superada: **M1 GO; C1.2-C GO WITH CONDITIONS para cierre LOCAL**.
C12C-H1 está corregido y validado. C + M1 están commiteados conjuntamente en
`596a5aa2e49314206d62343352ae5cd288bac3a0`; los gates de despliegue permanecen
OPEN: **LOCAL ONLY / NOT DEPLOYABLE**. §29 consolida D07–D10-B0 exclusivamente
documental: DP-1…DP-8 están **APROBADAS PARA IMPLEMENTACIÓN LOCAL** con las
delimitaciones de §29.9. §30 registra B1, autorizado e implementado sólo
localmente, con componentes sin conectar. DP-5 se corrigió en §30.7.
La auditoría inicial B1 concluyó **GO WITH CONDITIONS para commit LOCAL**;
la diferencial validó **M1: GO**. M3 está corregido en el harness ancestral
mediante H-1, auditado GO y cerrado en `b324d008654048b0183416c8a7ee73d34075b7a3`.
§30.9 registra el cierre documental M-A y el PASS del árbol combinado B1+H-1:
**4.637 tests / 68.506 aserciones / exit 0 / 256M**. B1 está listo para su
commit local por el usuario; los NO-GO de §§30.5–30.6 son históricos.
M2, R1, N1–N3 y los LOW conservados siguen abiertos; N1 afecta a otros
24 archivos de harness y requiere H-2 separado. No reabre M3 ancestral.
Ese cierre no autorizó B2–B5. La autorización posterior de **D07–D10-B2
exclusivamente estático** y su implementación **NOT VALIDATED** se registran
en §32. Su auditoría independiente dio **GO WITH CONDITIONS**, sin defectos de
código bloqueantes conocidos; correcciones documentales B2CR-M1/L1 en §32.6,
pendiente de checkpoint local. B3–B5 no se inician. A-H1 sigue OPEN hasta B3.
Los registros anteriores conservan sus estados históricos.
Las etiquetas PROPOSED de los apartados iniciales
describen el diseño original y no sustituyen estos registros de implementación.

**Control vigente P-1 (2026-11-29):** política de privacidad de evidencias en
[§31](#31-p-1--privacidad-de-evidencias-y-control-previo-a-w2).
Baseline local `bf0a9ec0f8f4ce57b07e4991d5e1a710d563f4b0`, tras H2-1a.
**W2 BLOQUEADO** hasta corregir y cualificar la captura/extracción mediante un
bloque separado autorizado. N1, N2 y N3 siguen OPEN; el inventario H2-1a es
27 deadlines en 21 archivos y el elapsed MDL. Los recuentos anteriores de
24 archivos describen la situación anterior al piloto, sin reabrir H-1.

## 1. Estado, autoridad y resultado propuesto

**PROPOSED / NOT IMPLEMENTED — E6-A, revisión 2026-11-21 del diseño de 2026-11-16.** Baseline inspeccionado:
`develop @ 82aeac2a0233d1e07c90f2ef6c4fd4e5f6ef4be2`, árbol inicialmente limpio.
El bloque E6-A original no implementó PHP, rutas, tests, DDL ni escrituras
de base de datos y no cambió ADR-063. Registra P1/P2 en documentación canónica sin cambiar sus
protecciones. **Actualización E6-B:** núcleo interno local implementado, sin
guards operacionales conectados; alcance y verificación en §16. No acredita
conformidad operacional E6 ni autoriza remotos.

Autoridad, en este orden: instrucciones del usuario para este bloque;
[AGENTS.md](../AGENTS.md); ADR-062 y ADR-063 en
[decisiones](07-decisions.md); [dominio](01-domain.md),
[roadmap](06-roadmap.md), [procedencia](36-league-provenance-and-official-evidence.md),
[persistencia c2b](37-result-revision-persistence.md) y
[writers Stage 2](38-result-revision-writers.md). Se contrastan con el código y
las migraciones indicados abajo. P1/P2 se registran canónicamente en
[decisiones E6-A](07-decisions.md#g03-e6--p1p2-aprobadas-y-condiciones-de-diseño-e6-a),
con actualizaciones de dominio, roadmap, documento 36 y CURRENT_STATE. Las
menciones históricas de P1/P2 PENDING no son su estado vigente. ADR-063 se conserva.

Fuente de auditoría leída íntegramente: Claude,
`galotxas_E6_auditoria_independiente_diseno_20261116.md`; SHA-256
`91017b341d3699bfa0c35d99cc3cc74edae373a78b03f08ea796a0a234696113`.
Su GO WITH CONDITIONS corresponde al núcleo P1/P2, no a aprobar las ramas de
producto pendientes ni a autorizar implementación. Correspondencia exacta de
H-1–H-3, M-1–M-6 y L-1–L-5 en §14.
La auditoría focal posterior confirma H-1–H-3/M-1–M-6 RESOLVED. Su nuevo
**E6-A N-1: opción A APPROVED** por aprobación expresa del usuario (§12.2).
La implementación y las pruebas del rechazo temporal siguen pendientes y son
requisito previo de activación E6-C1; E6-B permanece independiente. Seguimiento
N-1/N-L1–N-L4 en §15. No se autoriza implementación ni despliegue.

| Decisión | Estado y alcance vigente |
| --- | --- |
| P1 | **APPROVED.** Borrado de una categoría preparatoria con inscripciones, equipos o entradas si no existe historia competitiva ni otra evidencia protegida afectada. |
| P2 revisada | **APPROVED.** Tener fixtures generados no impide por sí solo borrar una categoría o calendario. Se permite estructura `scheduled` sin uso ni evidencia protegida. Incluye abandono por pocos participantes, errores, fusión y reestructuración legítima. |
| Reset y pérdida del estado vivo | **Sin permiso de borrado.** Se conserva toda evidencia previa: resultado, reporte, autoría, retirada, oficialización o revisión histórica. |
| ADR-063 / manifests | **Vigente, sin debilitar.** Un manifest generado/adoptado protege físicamente su categoría y ancestros, aunque no haya resultado. La solución de archivo/cancelación para esos casos sigue propuesta y separada en §8. |

Se descarta expresamente la propuesta antigua de bloquear **todo** calendario
legacy/no acreditado por su sola existencia. Tampoco se toma ausencia de
manifest como prueba de ausencia de historia: se inspeccionan todas las fuentes.

**Recomendación:** implementar después de auditoría el núcleo E6 de preservación
y permisos P1/P2 para destrucción sin evidencia, usando los predicados de §6.
E6-B puede avanzar independientemente; activar endpoints E6-C1 requiere
implementar y verificar la opción A ya aprobada (§12.2), bajo autorización de
implementación separada que no concede esta actualización documental.
La cancelación/archivo de categorías con manifests (DM-2) requiere decisión y
lifecycle propios: **HARD PREREQUISITE antes de activar writers de manifests c3**.
No basta posponerlo hasta después de c3. No condicionar el núcleo legacy a E3,
c3 o a una reconstrucción; ninguna implementación se autoriza en este bloque.

## 2. Comportamiento ejecutable comprobado

### 2.1 Inventario exhaustivo de entradas destructivas de competición

Rutas reales: [web.php](../backend/routes/web.php) y
[api.php](../backend/routes/api.php). Prefijos completos `/admin` para Blade y
`/api/v1/admin` para API. Blade usa `auth` + `IsAdmin`; API administrativa está
dentro de autenticación Sanctum, usuario activo y `IsAdmin`. No se sustituye
ninguna de esas barreras por un guard de historia.

| ID | Entrada existente | Controlador → servicio → destrucción real |
| --- | --- | --- |
| D01 | Blade `DELETE /admin/categories/{category}`, `admin.categories.destroy` | `Admin/CategoryController::destroy` → `OfficialResultProtectedDeletionService::deleteCategory` → `Category::delete`, cascadas y SET NULL de §3. |
| D02 | API `DELETE /api/v1/admin/categories/{category}`, recurso `categories` | `Api/V1/Admin/CategoryController::destroy` → el mismo `deleteCategory`; éxito 204. |
| D03 | Blade `DELETE /admin/championships/{championship}`, `admin.championships.destroy` | `Admin/ChampionshipController::destroy` → `deleteChampionship` del mismo servicio. |
| D04 | API `DELETE /api/v1/admin/championships/{championship}` | `Api/V1/Admin/ChampionshipController::destroy` → el mismo `deleteChampionship`; éxito 204. |
| D05 | Blade `DELETE /admin/seasons/{season}`, `admin.seasons.destroy` | `Admin/SeasonController::destroy` → el mismo servicio, `deleteSeason`. |
| D06 | API `DELETE /api/v1/admin/seasons/{season}` | `Api/V1/Admin/SeasonController::destroy` → el mismo `deleteSeason`; éxito 204. |
| D07 | Blade `POST /admin/championships/{championship}/generate-league`, `admin.championships.generate-league` | `ChampionshipController::generateLeague` → `GenerateLeagueScheduleService::generate` → DELETE masivo de `game_matches` de rondas league, DELETE de esas `rounds`, nueva planificación y altas. Una unidad para todo el campeonato. |
| D08 | Blade `POST /admin/categories/{category}/generate-cup`, `admin.categories.generate-cup` | `CategoryController::generateCup` → `GenerateCupService::generateSemifinals` → `mutate` → `deleteCupRounds` para **todas** las rondas con `type=cup`, incluidas finales/tercer puesto previos → alta de semifinales. |
| D09 | Blade `DELETE /admin/categories/{category}/cup`, `admin.categories.delete-cup` | `CategoryController::deleteCup` → `GenerateCupService::deleteCup` → `mutate` → `deleteCupRounds` de todas las rondas `type=cup`. No exige Liga; alcanza Copa pura. |
| D10 | Blade `POST /admin/categories/{category}/generate-finals`, `admin.categories.generate-finals` | `CategoryController::generateFinals` → `GenerateCupService::generateFinals` → `mutate` → `deleteCupRounds` sólo de `type=cup, phase=cup, stage IN(final,third_place)` → alta de final y tercer puesto; conserva semifinales. |
| D11 | Blade `DELETE /admin/categories/{category}/registrations/{registration}` | `CategoryRegistrationController::destroy` → transacción → `CategoryEntryService::lockForParticipantMutation`; singles: `deleteForPlayer` → `CompetitiveHistoryDeletionGuard::assertEntriesCanBeDeleted` → DELETE entradas; doubles: rechaza miembro de equipo asignado; finalmente DELETE inscripción. |
| D12 | Blade `DELETE /admin/categories/{category}/teams/{team}` | `CategoryTeamController::destroy` → transacción → `CategoryEntryService::lockForParticipantMutation` → `deleteForTeam` → guard de equipo y de todas sus entradas → DELETE entrada(s), DELETE equipo, cascada miembros. |
| D13 | Blade `DELETE /admin/players/{player}` | `PlayerController::destroy` → transacción propia RC cuando es raíz → guard oficial y locks de categorías/competición → `CompetitiveHistoryDeletionGuard::assertPlayerCanBeDeleted` → DELETE jugador. Sus FK alcanzan inscripciones, entradas, miembros, reportes y reprogramaciones. |
| D14 | Blade `DELETE /admin/users/{user}` | `UserController::destroy` → `ProfilePhotoService::deleteUser` → transacción del lifecycle de media → todas las categorías, competición, User y `assertUserCanBeDeleted` → DELETE usuario; rechaza jugador asociado y las referencias vivas/retiradas que consulta G0.1. No protege toda atribución histórica por valor; véase L-3 en §14. |
| D15 | Blade `DELETE /admin/venues/{venue}` | `VenueController::destroy` → `VenueDeletionService::deleteIfUnused`; raíz exclusiva RC, lock Venue y `isInUse`; devuelve false si hay partidos o solicitudes. No borra fixtures ni es una vía de calendario. |

**Ausencias verificadas en las rutas/controladores actuales:** no hay DELETE de
partido individual, DELETE de ronda individual, DELETE puro de Liga ni API de
generación/borrado de Copa/Liga. `PATCH /admin/categories/{category}/matches/{match}`
edita, no borra; las API de validar/resolver tampoco borran. Los endpoints
públicos son lectores y los de participante reportan/reprograman/solicitan
inscripción: no eliminan calendarios. No se crean esas rutas ausentes en E6.

`POST /api/v1/admin/categories/{category}/entries` sólo crea entradas.
Las solicitudes de inscripción de campeonato públicas y sus decisiones
administrativas actualizan registros preparatorios; sus FK participan en D01–D06.
No se encontró un comando/job operacional que borre calendarios ni un observer
de Category/Round/GameMatch que añada un guard implícito. Seeders, factories, migraciones, harness de esquema y SQL privilegiado no son endpoints operacionales
ni reciben permiso de destruir evidencia por esta enumeración.

### 2.2 Grafo común y transacciones actuales

```text
D01/D02 → OfficialResultProtectedDeletionService::deleteCategory
            → DB::transaction
            → guardAndLockForDeletion([category_id])
              → OfficialResultMutationGuard::lockAndGuardCategories(CATEGORY_DELETE)
                → OfficialResultLockService: categorías → oficiales vigentes
              → CategoryOfficialResult::exists (cualquier versión)
              → lockRoundsAndMatches → lockEntriesAndTeams
            → relectura Category FOR UPDATE → deleteAndCleanup

D03/D04 → deleteChampionship → DB::transaction
            → Championship FOR UPDATE → enumeración categorías
            → el mismo guardAndLockForDeletion → deleteAndCleanup

D05/D06 → deleteSeason → DB::transaction
            → Season FOR UPDATE → Championships FOR UPDATE
            → enumeración categorías → el mismo guard → deleteAndCleanup

deleteAndCleanup → DELETE raíz → CompetitionImageService::cleanupAfterCommit
                     → lifecycle de media; nunca eliminar media antes del commit

D07 → generate → DB::transaction → Championship → todas las categorías
        → oficial vigente y cualquier histórico → rondas/partidos
        → entradas/equipos/miembros → guards retirada/estado vivo/reportes/requests
        → Venue(s) → DELETE antiguo → planificación/altas → commit

D08/D09/D10 → GenerateCupService::mutate → DB::transaction
        → Championship → Category/oficial vigente de Copa/histórico de Copa
        → rondas/partidos → callback del caso
        → guard del conjunto que se reemplaza → Venue(s) → DELETE/altas → commit
```

Código comprobado: [servicio de borrado](../backend/app/Services/OfficialResultProtectedDeletionService.php),
[locks](../backend/app/Services/OfficialResultLockService.php),
[guard oficial](../backend/app/Services/OfficialResultMutationGuard.php),
[generador Liga](../backend/app/Services/GenerateLeagueScheduleService.php),
[generador Copa](../backend/app/Services/GenerateCupService.php),
[guard G0.1](../backend/app/Services/CompetitiveHistoryDeletionGuard.php),
[entradas](../backend/app/Services/CategoryEntryService.php).

Los contenedores hoy permiten anidación y no seleccionan RC: el `exists` de
histórico y enumeraciones pueden ver un snapshot RR externo antiguo. Los
generadores seleccionan RC sólo cuando empiezan en raíz, pero todavía admiten
ambient y no usan el contrato físico reforzado del writer Stage 2. D11/D12
usan DB::transaction; D13 conserva ambient si lo hay; D14 usa el lifecycle.
No se describe ese comportamiento como el contrato E6 futuro.

Actualmente la protección de revisiones es en último término FK: un resultado
validado y reseteado puede llegar al DELETE de un generador antes de recibir
1451. Los errores de generación se saneaban ya en Stage 2; un DELETE de
contenedor con revisión/manifest puede todavía dar 500. La historia legacy
sin oficial/revisión puede desaparecer por cascada. La prueba
`CategoryEntryWithdrawalPersistenceTest::test_category_deletion_keeps_its_cascading_policy_for_withdrawal_evidence`
acredita precisamente esa brecha; deberá cambiar su expectativa en E6.

## 3. Grafo de FK y alcance de destrucción

Fuente primaria: migraciones reales, no las relaciones Eloquent. `CASCADE`
elimina hijos, `SET NULL` cambia referencias y `RESTRICT` impide borrar el padre.
Las cascadas SQL no ejecutan los guards de G0.1 ni los eventos de cada hijo.

| Padre | Hijo y columna real | ON DELETE y consecuencia |
| --- | --- | --- |
| seasons | championships.season_id | CASCADE. |
| championships | categories.championship_id | CASCADE. |
| championships | championship_registration_requests.championship_id | CASCADE. |
| categories | rounds.category_id; category_entries.category_id; category_registrations.category_id | CASCADE por cada rama. |
| categories | teams.category_id | SET NULL: **el equipo y sus miembros sobreviven** al borrado de categoría. No añadir borrado automático de equipos, jugadores o usuarios. |
| categories | championship_registration_requests.suggested_category_id | SET NULL, incluso si una referencia legacy pertenece a otro campeonato. La solicitud no se elimina al borrar sólo categoría. |
| rounds | game_matches.round_id | CASCADE. |
| category_entries | game_matches.home_entry_id, away_entry_id | CASCADE, incluso si el partido está en una ronda de otra categoría. No hay FK compuesta que imponga concordancia. |
| category_entries | game_matches.winner_entry_id | SET NULL, incluso si el partido sobreviviría por su ronda/lados. También es una modificación histórica que debe inspeccionarse. |
| game_matches | match_result_reports.game_match_id; match_reschedule_requests.game_match_id | CASCADE: no existe defensa FK contra perder estos hechos legacy. |
| category_entries | category_entry_withdrawals.category_entry_id | CASCADE. Una retirada sin partidos también se perdería. |
| category_entry_withdrawals | category_entry_withdrawal_matches.withdrawal_id | CASCADE. |
| game_matches | category_entry_withdrawal_matches.game_match_id | CASCADE, UNIQUE por partido. |
| category_entries | category_entry_withdrawal_matches.previous_winner_entry_id | CASCADE: ruta alternativa hacia evidencia, potencialmente externa. |
| categories | category_official_results.category_id | RESTRICT. Protege raíz oficial vigente y reopened. |
| category_official_results | category_official_league_rows.official_result_id; category_official_cup_winners.official_result_id; category_official_result_match_snapshots.official_result_id | CASCADE desde la raíz oficial. E6 jamás borra ésta para desbloquear. |
| categories | league_category_geneses.category_id | CASCADE (`fk_lcg_category`): genesis sola eliminable. |
| categories | league_generation_manifests.category_id | RESTRICT (`fk_lgm_category`). |
| league_category_geneses | manifests.(genesis_id,category_id,genesis_digest) | RESTRICT (`fk_lgm_genesis`). |
| league_generation_manifests | su predecesor por categoría/secuencia/digest | RESTRICT (`fk_lgm_previous`); toda la cadena se conserva. |
| categories / genesis / retirada / manifest | category_entry_withdrawal_observations.category_id / (genesis_id,category_id,genesis_digest) / withdrawal_id / (manifest_id,category_id,manifest_digest) | Todas RESTRICT (`fk_cewo_category/genesis/withdrawal/manifest`). La FK retirada no incluye categoría; comprobar discordancias. |
| categories / game_matches | game_match_result_revisions.category_id / game_match_id | RESTRICT (`fk_gmrr_category`, `fk_gmrr_match`); no hay FK compuesta match/categoría. |
| revisiones / manifest / retirada / evidencia de partido | revisiones por predecesor / manifest compuesto / cause_withdrawal_id / cause_game_match_id → withdrawal_matches.game_match_id | RESTRICT (`fk_gmrr_previous/manifest/withdrawal/cause_match`). CHECK exige cause_game_match_id=game_match_id en eventos de retirada, pero no prueba toda la correspondencia causal. |
| teams | category_entries.team_id; team_members.team_id | CASCADE si se borra **el equipo**, no por SET NULL de categoría. |
| players | registrations.player_id; entries.player_id; team_members.player_id; reports.player_id; reschedule_requests.player_id | CASCADE; D13 ya aplica G0.1. |
| users | players.user_id; reports.user_id; reschedule_requests.user_id | CASCADE; D14 ya aplica G0.1. |
| users / players | championship_registration_requests.user_id / player_id | CASCADE de solicitudes preparatorias; no son hijos de Category salvo la referencia sugerida SET NULL. |
| users | game_matches.submitted_by, validated_by | SET NULL; autoría viva no equivale a referencia inocua. |
| users / players | withdrawal.actor_user_id / affected_player_id; withdrawal_matches.previous_submitted_by, previous_validated_by a users | RESTRICT; no alterar estas FK ni sus guards. |
| users | oficiales.officialized_by_user_id, reopened_by_user_id | SET NULL con snapshots de nombre existentes; distinto del resultado vivo. |
| venues | game_matches.venue_id / requests.requested_venue_id | SET NULL / RESTRICT; el guard D15 evita borrar pistas usadas. |

`source_entry_id`, `source_player_id`, `source_team_id`, `source_final_match_id`,
`source_game_match_id` y `source_round_id` de las proyecciones oficiales son IDs
**por valor, sin FK a su fuente viva**. Deben consultarse para no mutilar su
fuente por una referencia discordante. Los JSON de manifest son también
snapshots por valor: nombrar una fixture no equivale a una FK que la congele.
No hay soft delete, `deleted_at` ni estado de archivo en Category.

Migraciones verificadas:

- [championships](../backend/database/migrations/2026_03_12_182007_create_championships_table.php), [categories](../backend/database/migrations/2026_03_12_182008_create_categories_table.php), [rounds](../backend/database/migrations/2026_03_12_182009_create_rounds_table.php), [entries](../backend/database/migrations/2026_03_12_182010_create_category_entries_table.php).
- [matches](../backend/database/migrations/2026_03_12_182621_create_game_matches_table.php), [winner](../backend/database/migrations/2026_03_21_095829_add_winner_entry_id_to_game_matches_table.php), [reports](../backend/database/migrations/2026_03_20_083159_create_match_result_reports_table.php), [requests](../backend/database/migrations/2026_03_21_153839_create_match_reschedule_request_table.php).
- [registrations](../backend/database/migrations/2026_03_17_174318_create_category_registrations_table.php), [teams-category](../backend/database/migrations/2026_03_17_174412_add_category_id_to_teams_table.php), [members](../backend/database/migrations/2026_03_12_182015_create_team_members_table.php), [championship requests](../backend/database/migrations/2026_03_22_070222_create_championship_registration_requests_table.php).
- [officials](../backend/database/migrations/2026_09_03_000000_create_category_official_results_tables.php), [withdrawals](../backend/database/migrations/2026_11_08_000000_create_category_entry_withdrawals_tables.php).
- SQL protegidos de [genesis](../backend/database/schema/league-provenance/league_category_geneses.sql), [manifests](../backend/database/schema/league-provenance/league_generation_manifests.sql), [observations](../backend/database/schema/league-provenance/category_entry_withdrawal_observations.sql), [revisions](../backend/database/schema/result-revisions/game_match_result_revisions.sql), con sus migraciones c2/c2b intactas.

## 4. Matriz exacta de evidencia

Clases: **1** impide destruir el hecho o su fuente protegida; **2** dato
preparatorio/operacional eliminable en un alcance sin evidencia 1; **3** requiere
decisión adicional explícita. La clase no autoriza saltar otros guards, ni
convierte historia ajena al alcance en veto universal de toda la categoría.

| Evidencia real / predicado | Clase | Política y precisión |
| --- | --- | --- |
| game_matches.status=`scheduled`, ambos scores NULL, winner/submitted_by/validated_by NULL, sin relaciones protegidas ni caso clase 3 pendiente aplicable | 2 | Fixture candidata a borrado/sustitución. Fecha, pista, antigüedad o procedencia no acreditada no prueban que se jugó. Evaluar el resto de filas, no sólo esta condición. |
| status IN(`submitted`,`under_review`,`validated`), aun con scores NULL | 1 | Expresa resultado/reportado/revisión; vacío no permite borrar. |
| home_score IS NOT NULL OR away_score IS NOT NULL | 1 | Incluye **0**, un solo tanteo, empate o estado incoherente; no usar truthiness ni exigir ambos valores. No reparar antes de borrar. |
| winner_entry_id IS NOT NULL | 1 | Incluso sin tanteos o fuera de los lados; incoherencia no otorga permiso. |
| submitted_by IS NOT NULL OR validated_by IS NOT NULL | 1 | Autoría deportiva conocida, aun con status scheduled y scores NULL. |
| status=`postponed` o `cancelled` legacy, sin revisión ni otra evidencia | 3 — DE-1 final PENDING | DEFER_PRODUCT y rechazo temporal A aprobado para E6-C1 (§12.2), sin clasificación permanente ni descarte. La política final de borrado/archivo sigue pendiente. Si hay revisión, es clase 1 sin depender de DE-1. |
| Cualquier match_result_reports por game_match_id, cualquier side/status | 1 | Primer reporte, acuerdo, conflicto y reporte huérfano. El reporte tiene scores NOT NULL; quien puede no tener tanteo es **game_matches** tras el primer reporte o conflicto. No fabricar un reporte de scores NULL en tests. |
| match_reschedule_requests con status=`validated` | 1 | Reprogramación acordada y persistida; conservar ambas filas y trazabilidad. No equivale a una edición D2 del administrador. |
| match_reschedule_requests con status=`submitted` | 3 — DR-1 final PENDING | ADR-063 no resuelve expresamente la clasificación permanente de propuestas pendientes. El usuario sí aprobó A: DEFER_PRODUCT y rechazo temporal en E6-C1, sin convertirlo en clase 1. Los generadores conservan su rechazo actual; la política final sigue pendiente. |
| Cualquier game_match_result_revisions por categoría, partido o causa afectada | 1 | Todos los eventos, incluidas revisiones de estado/atribución y `admin_reset_result`. No basta mirar la cabeza o su after vacío. Una fila incoherente también impide borrado; no reparar ni recalcular digests. |
| category_official_results, status official o reopened, cualquier versión/part | 1 | Guard oficial vigente primero; histórico después. Preservar raíz, source_digest, actores y todas las proyecciones. |
| category_official_result_match_snapshots, por fuente de partido/ronda o entradas afectadas | 1 | También referencias fuera de la categoría esperada. IDs fuente no tienen FK; no inferir inexistencia por falta de relación Eloquent. |
| category_official_league_rows y category_official_cup_winners, por source_entry/player/team/final_match efectivamente afectado | 1 | Conservar fuentes y proyecciones, incluido histórico reabierto; comprobar referencias externas discordantes. Compartir jugador con otra categoría no propaga por sí solo su protección; Player/User sobreviven a D01–D10. |
| category_entries.status=`withdrawn`, incluso sin fila retirada | 1 | Señal histórica; discordancia requiere investigación, no eliminación. |
| category_entry_withdrawals por category_entry_id | 1 | Independiente del status actual y de tener o no partidos. Preservar confirmed_digest v2, actor y motivo. |
| category_entry_withdrawal_matches por withdrawal_id, game_match_id o previous_winner_entry_id afectado | 1 | Acciones not_played y legacy_annulled; preserva estado previo y autores. Comprobar todas las rutas de cascada. |
| category_entry_withdrawal_observations por category_id, genesis_id, withdrawal_id o manifest_id afectado | 1 | Protegida aunque no haya revisión. Tabla disponible, aún sin writer operacional c3; no se ignora por ello. |
| league_generation_manifests, cualquier secuencia y provenance_type permitido | 1 | Protege categoría y ancestros. En sustitución de fixtures sólo protege las filas de procedencia, no congela IDs de fixture por su mención en JSON; §8 separa autorización y writer futuro. |
| league_category_geneses aislada, empty_instrumented o legacy_boundary | 2 | Su CASCADE se permite si no hay manifest, observación ni otra historia. No usar genesis legacy como certificado de nunca-jugado. |
| rounds vacías o con sólo fixtures scheduled candidatos | 2 | La mera ronda, Liga o Copa pura no prueba historia. La estructura ambigua impide generar si lo exige el dominio, sin convertirla en historia ficticia. |
| category_registrations, entradas pending/approved/rejected sin señales anteriores, equipos/miembros sin uso | 2 | P1 APPROVED. El borrado de categoría elimina registros/entradas por FK y deja equipos sin categoría; los jugadores y usuarios sobreviven. G0.1 sigue aplicándose al borrado directo de participantes. |
| championship_registration_requests preparatorias con payment_status pending/not_required conocido | 2 | Mantener el tratamiento preparatorio del núcleo, sin otra evidencia. Borrar categoría conserva la solicitud/pago y pone la sugerencia a NULL; el borrado ancestral sin historia sigue su cascada preparatoria. La nueva protección financiera DE-2 no se presume aprobada. |
| championship_registration_requests con payment_status paid/refunded/failed o desconocido que un ancestro eliminaría | 3 — DE-2 final PENDING | No es historia deportiva ni protección financiera permanente aprobada. A sí aprueba contención temporal: DEFER_PRODUCT y rechazo E6-C1 sin cambios, incluidos estados desconocidos. Leer valores crudos bajo lock (§9.6); no activar hasta implementar/verificar ese contrato. Política final pendiente. |
| Metadatos category/championship/season, is_public, fechas, venue, portada | 2 | No prueban historia por sí mismos ni cancelan protecciones. Ocultar/cambiar status no autoriza borrar. Media sólo después de commit confirmado. |
| Estado/relación ilegible, contradicción de pertenencia o esquema requerido ausente | Integridad | Fail-closed técnico/409 de integridad según causa, sin inventar un hecho deportivo. No inferir clase 2 ni ofrecer bypass. |

**Tres resultados internos del evaluador E6-B:** `ALLOW_CORE` para un permiso aprobado
sin evidencia, `DENY_PROTECTED` para protección cierta y `DEFER_PRODUCT` para una
rama que requiere decisión. **DEFER_PRODUCT no es una respuesta HTTP ni una
autorización para borrar.** E6-B identifica y devuelve ese resultado interno;
no define su respuesta operacional. El rechazo temporal de la opción A ya está
aprobado para E6-C1, sin cambiar la clasificación del evaluador. D01–D06 no
pueden activarse hasta implementarlo y verificarlo según §12.2.
Las alternativas y su UX se documentan en §12; no se convierte clase 3 en clase 1
ni se ignoran esas filas para conceder un permiso.

La admisibilidad se basa en evidencia **observada y persistida**, no en certificar
un pasado que no existe en el sistema. Un legacy borrado previamente sin journal
no se reconstruye. Si hoy todas las señales son preparatorias y no hay
relaciones protegidas ni casos pendientes aplicables, P2 permite borrar; no añadir el antiguo veto global por
«historia no demostrada». Si sí queda evidencia, ni reset ni actores nulos la
neutralizan. D2 mantiene legítimas las ediciones de fecha/pista sin revisión:
la sola diferencia de calendario no se convierte aquí en evento deportivo.

### 4.1 H-2 — Historia administrativa duradera sin resultado

El writer vigente clasifica scheduled → postponed/cancelled como
`admin_status_changed` aunque home_score, away_score y winner sean NULL.
`MatchResultService::updateFromAdmin` inserta esa revisión en la misma unidad.
Volver a scheduled añade otra revisión de estado: no borra la anterior ni
convierte el partido en «nunca usado». Esto puede hacer físicamente indeleble
una categoría cuyo único historial es un aplazamiento administrativo erróneo;
es una consecuencia explícita, no prueba de que se disputó el partido.

`fk_gmrr_match` RESTRICT impide eliminar el partido, también por la cascada de
Round o de una entrada. `fk_gmrr_category` RESTRICT impide eliminar su categoría,
y por transitividad Championship/Season; no existe una excepción SQL por
scores NULL o event_kind. Append-only impide limpiar esas revisiones para
conceder P2. Se mantiene esta protección de Stage 1/Stage 2, sin cambiar FK,
digests ni eventos. **No se aprueba borrar ni debilitar revisiones de sólo estado.**

DE-1 se refiere sólo al legacy sin revisión ni otras señales. Dos postponed
aparentemente iguales pueden tener evidencias diferentes: con revisión son
clase 1 técnica; sin ella sigue pendiente la política final de clase 3, con
rechazo temporal A ya aprobado para E6-C1 (§12.2). No hacer
backfill para igualarlos. Cualquier propuesta futura de lifecycle para el caso
instrumentado debe conservar su historia; no queda autorizada por P2 ni por DE-1.

En cambio, una edición administrativa sólo de fecha/pista con estado deportivo
idéntico conserva actores y no añade revisión (D2). Si no hay evidencia anterior,
sigue siendo candidata P2. Si había una revisión, mover el calendario no la
neutraliza. Una reprogramación acordada por participantes deja solicitudes
validated aun sin revisión deportiva y protege por esa evidencia distinta.

## 5. Alcance real de cada operación y referencias discordantes

Definir un descriptor interno inmutable de operación, no un modelo con
relaciones cacheadas: raíz y IDs observados, categorías bloqueadas `C`, rondas
que se borran `R`, partidos que se borran `M`, entradas que se borran `E`,
filas que sólo sufrirían SET NULL y evidencia que alcanzan las FK. Los conjuntos
se calculan de nuevo bajo locks; cualquier lookup inicial sólo es una pista.

Para borrar contenedores, expandir conceptualmente el alcance antes de autorizar:

1. Descendientes estructurales por season/championship/category → `R` y `E`.
2. Partidos por round_id en `R` **o home_entry_id/away_entry_id en `E`**.
   Partidos supervivientes con winner_entry_id en `E` también son afectados.
3. Retiradas por entry en `E`; evidencia por esas retiradas, partidos de `M`
   o previous_winner_entry_id en `E`.
4. Revisiones por category_id en `C`, game_match_id en `M`, cause_withdrawal_id
   o cause_game_match_id que perderían sus padres; observaciones por cualquiera
   de sus padres afectados. No asumir que la categoría almacenada coincide
   con la ronda/entrada cuando la FK no lo impone.
5. Oficiales/proyecciones por categoría y también referencias por valor a `R`,
   `M`, `E` o equipos cuya asociación se modificaría. Revisar suggested_category_id
   de solicitudes y los equipos que quedarían a NULL.

No se sigue una referencia discordante adquiriendo otra categoría tras bloquear
hijos. Una cascada deportiva o pérdida de fuente protegida que salga del conjunto
de categorías bloqueado provoca aborto controlado
`scope_inconsistent`, incluso si el partido externo parece scheduled. No se
borra la categoría externa, se añaden locks tardíos ni se corrige la referencia.
Un usuario no obtiene un mecanismo de fusión/reasignación por esta vía.

Los SET NULL **esperados y preparatorios** de teams.category_id y
championship_registration_requests.suggested_category_id se enumeran por separado en el descriptor y no
son una cascada deportiva externa por sí mismos. Sus filas se releen/bloquean
antes de borrar, sin adquirir el campeonato ajeno. No se bloquea una categoría
preparatoria sólo porque un Player suyo tenga resultados en otra: no se borra
Player, ni se consulta source_player_id para convertir esa identidad compartida
en un veto global. En contenedores se buscan los IDs de entrada/partido/ronda
destruidos y las asociaciones de equipo realmente modificadas. Las comprobaciones
por source_player_id corresponden a D13, cuyo guard existente se conserva.

Primero bloquear los padres propios de las referencias FK (especialmente `E`)
y luego consultar referencias externas con lecturas actuales RC. Su ausencia no
se apoya en el snapshot inicial. Un INSERT concurrente que intente referenciar
ese padre por FK quedará bloqueado, o fallará al desaparecer éste. Las consultas
externas de diagnóstico no toman locks de la categoría ajena. Los source_* sin
FK dependen además de que sus writers operacionales sólo usen fuentes de su
categoría: se debe verificar esa precondición en la auditoría de writers y tests.
No se promete protección frente a SQL privilegiado que invente referencias
por valor durante el DELETE ni frente a evidencia ya destruida fuera del sistema.

Para reemplazar calendarios, `E` es vacío: no se borran participantes. El alcance
incluye sólo `R/M` seleccionados y sus dependencias; la historia conservada en
semifinales o Liga ajenas no se trata como si fuera eliminada. Los guards
oficiales y deportivos existentes pueden imponer restricciones adicionales.

## 6. Predicados y resultados por operación

### 6.1 Predicados propuestos

`sport_signal(m)` es verdadero si cualquiera de: status submitted/under_review/
validated, score de cualquier lado no NULL, winner no NULL, submitted_by no NULL
o validated_by no NULL. Se evalúan nulos explícitos y valores 0 por separado.

`unused_scheduled(m)` exige status scheduled, los cinco campos de resultado y
autoría NULL, ninguna señal ni fila protegida relacionada de §4 y pertenencias
coherentes. Antes de conceder ALLOW_CORE se excluye además cualquier caso clase 3
aplicable: una submitted pendiente no se ignora como si no existiera. No exige que la fecha sea futura ni que exista una genesis.

`protected_category(c)` es verdadero por cualquier evidencia clase 1 propia o
alcanzada por sus cascadas/SET NULL: incluye withdrawn sin partidos, cualquier
oficial, observación, manifest o revisión aun sin resultados vivos. No es
verdadero sólo por inscripciones, equipos, rondas o fixtures unused_scheduled.

`allow_container(root)` para `ALLOW_CORE` exige: contrato transaccional, autorización,
lectura actual coherente de todos sus descendientes y cero protected_category.
Si la operación destruiría datos clase 3 sin decidir, el resultado del diseño
es `DEFER_PRODUCT`; E6-C1 debe aplicar la contención A aprobada, aún no
implementada, sin cambiar esa clasificación. Se permite genesis
aislada. Un descendiente protegido rechaza **toda** la unidad, no sólo esa rama.

`allow_calendar_replacement(R,M)` exige: ámbito completo y coherente, cada
partido de `M` unused_scheduled, ninguna evidencia clase 1 destruida/modificada,
toda procedencia conservada y guards oficiales, de retirada y del generador
satisfechos. La presencia de un caso clase 3 deja su rama pendiente, sin ampliar
ni relajar el rechazo ya existente del generador. No usa protected_category
como veto total para una operación que
conserva su historia. Las rondas vacías del ámbito pueden desaparecer.

Estos son permisos del guard, no autorización para saltar requisitos de capacidad,
seeding, fechas, modalidad, estructura o writer instrumentado. No se introducen
eventos de revisión inventados para borrados de fixtures jamás usados ni nuevas
revisiones para regeneraciones puramente de calendario.

### 6.2 Matriz operacional propuesta

| Operación | Permitir | Rechazar / conservar |
| --- | --- | --- |
| Partido individual | No hay endpoint actual; si se autoriza uno en otro bloque, usar el mismo descriptor y predicado de fixture intacta. | No añadir un DELETE directo como atajo E6. Historia, relaciones o revisión impiden destruirlo. |
| Ronda individual | No hay endpoint actual; no se añade por E6. | No usarla para saltar checks de sus partidos o referencias. |
| Borrado puro de Liga conservando categoría | **DM-3 PENDING.** No hay comando/ruta actual. P2 permite el objetivo sin crear implícitamente el endpoint. | D07 es regeneración por campeonato, exige 2–10 aprobados y no sustituye esta operación cuando se desea abandonar una Liga o quitar un participante. §12 presenta alternativas y gate exacto. |
| Borrado puro Copa, incluida Copa pura | D09 elimina todas las rondas type=cup si el conjunto cumple el predicado, aunque exista Liga jugada que se conserve. | Reporte, resultado, autoría, request validated, revisión o evidencia de retirada afectada; oficial/histórico de Copa según guard existente. Request submitted conserva el rechazo actual del generador, sin decidir DR-1 para contenedores. |
| Regenerar Liga | D07 puede sustituir **atómicamente** una Liga totalmente intacta de todas las categorías del campeonato. P1/P2 no obligan a conservar fixtures inutilizados. | Un partido/evidencia afectada protege el lote entero. Mantener guard de cualquier oficial e histórico, rechazo de estructura Copa/dependiente y requisitos 2–10 aprobados, clasificación, ventana y pistas. Quitar antes una Copa intacta usa D09, no borrado implícito. |
| Crear/regenerar semifinales | D08 mantiene ranking/seeding existentes; sólo elimina las rondas cup intactas. Historia de Liga conservada no constituye bloqueo E6 por sí sola. | Revisión o historia en cualquier semifinal/final/tercer puesto que eliminaría. Mantener guard de Copa oficial/histórica y de retiradas. |
| Crear/regenerar finales | D10 preserva las dos semifinales validadas, incluidos sus reportes/revisiones. Sólo reemplaza final y tercer puesto seleccionados. | Historia en final/tercer puesto a reemplazar; no confundir historia retenida en semifinales con historia borrada. No alterar elegibilidad, ganador o reglas deportivas. |
| Borrar categoría | Vacía; con registros/entradas/equipos preparatorios; con Liga/Copa scheduled totalmente intacta; con genesis aislada, siempre sin otra protección ni caso pendiente aplicable. | Manifest, historia en cualquier parte o cascada externa/incoherente. Conservar registros de jugadores/usuarios y equipos huérfanos según FK real. |
| Borrar campeonato | Todos sus descendientes cumplen allow_container y solicitudes afectadas están autorizadas por §4. | Una sola categoría protegida bloquea todo, incluidas hermanas vacías. Evaluar requests propias y referencias sugeridas externas. |
| Borrar temporada | Todos sus campeonatos/categorías y dependencias cumplen lo anterior. | Cualquier descendiente protegido o caso no resuelto; no suprimir sólo ramas sin historia. |
| Borrar participante/inscripción/equipo directamente | G0.1 existente permite sólo los casos sin uso que ya soporta. | **P2 no relaja G0.1:** cualquier partido vinculado sigue impidiendo borrar directamente su participante. Para Copa usar D09 si el calendario es íntegramente intacto; para Liga no hay esa operación: DM-3 está pendiente. Hoy la alternativa que elimina Liga sin regenerarla es borrar su categoría, perdiendo configuración preparatoria. |

Un abandono o fusión sin historia se resuelve borrando configuraciones sin uso;
no se añade un servicio automático de fusión ni reasignación de partidos. Si
existe historia, la reestructuración debe conservar esa categoría y sus fuentes.
Una retirada ya registrada no se trata como «abandono preparatorio» eliminable.

## 7. Responsabilidades de servicios propuestas

Los nombres siguientes son **propuestos, no clases existentes** salvo cuando
se indica expresamente. Evitar duplicar las mismas consultas en seis controladores.

| Responsabilidad | Ubicación/contrato propuesto |
| --- | --- |
| Unidad raíz destructiva | `CompetitionDestructiveTransaction`, o extracción reutilizable de la primitiva física de `MatchParticipantTransaction`. Mismo PDO, raíz exclusiva RC, clasificación de fallos y rollback íntegro; no copiar/reducir sus garantías. Mensaje específico de operación, sin reutilizar el texto «edición administrativa» para un borrado. |
| Descriptor de alcance | `CompetitionDestructionScope`, inmutable; propósito explícito (container, league_replace, cup_replace, finals_replace), IDs bloqueados y filas afectadas. No mantiene relaciones Eloquent precargadas como autoridad. |
| Lectura de evidencia | `CompetitiveHistoryEvidenceReader`, únicamente dentro de la unidad bloqueada: proyecciones mínimas, queries acotadas y current reads; detecta pertenencia discordante y prueba ausencia de señales. No reinterpreta JSON histórico ni reconstruye datos. |
| Evaluación E6 común | `CompetitiveHistoryProtection`: aplicar §4–§6 con razones internas estables y mensajes seguros. Contenedores y fixtures son ámbitos distintos; no reutilizar el veto de G0.1 a cualquier match para calendar replacement. |
| Coordinador de contenedores existente | Extender `OfficialResultProtectedDeletionService`, manteniendo sus tres métodos y los seis consumidores; guard oficial primero, histórico después, E6 antes de DELETE y callbacks. Una fachada nueva sólo si conserva delegación de todas las rutas y evita dos políticas divergentes. |
| Generadores existentes | Insertar E6 en el ámbito exacto antes del primer DELETE; conservar reglas deportivas, mensajes tipados N-1, guards oficiales/retirada y planificación. El método privado deleteCupRounds no recibe permiso por ser privado: sólo un ámbito previamente validado en la misma unidad. |
| G0.1 existente | Mantener guards de participantes y sus referencias externas; no invocarlos como veto ciego de borrado de categoría permitido por P1/P2. Auditar que ninguna ruta D11–D14 omita esa política. |
| Media existente | Mantener `CompetitionImageService::cleanupAfterCommit` y lifecycle. No remover portadas ni variantes al rechazar, al hacer preflight o con commit incierto. |

Para denegar por **presencia** de revisiones no hace falta hidratar y canonicalizar
toda la cadena. Leer una fila actual suficiente impide el borrado tanto si la
cadena es válida como si requiere investigación. No convertir `head=null` por
error de lectura en ausencia, ni tocar `before/after/causal`, actor o digests.
No se añade un baseline ni un evento `deletion` al enum protegido.

## 8. Reconciliación de ADR-063 y manifests

Referencias normativas exactas: ADR-063, apartado «Decisión», segundo punto
«Desde el primer manifest append-only de calendario… se prohíbe el borrado
ordinario de la categoría, aunque no haya partidos jugados»; tercer punto
historia legacy; cuarto punto ancestros; quinto regeneración conservando
procedencia; sexto Copa/fixtures revisados. El noveno excluye purgas/anulación.
Documento 36 §«E6 APPROVED» repite la prohibición y aclara que IDs por valor no
deben congelar fixtures por su mera mención. §«Genesis, generaciones» exige
nueva secuencia al regenerar **instrumentadamente**, sin borrar generaciones.

| Caso | Lectura propuesta compatible con las decisiones vigentes |
| --- | --- |
| A. Sin manifest/observación/historia, con o sin genesis | P1/P2 autorizan destrucción física de categoría o calendario intacto. No hace falta debilitar ADR-063. |
| B1. Categoría con cualquier manifest, ningún partido jugado | Borrado físico de categoría y ancestros **DENY**. No eliminar manifest, genesis referenciada ni cambiar RESTRICT para satisfacer P2. |
| B2. Retirar sólo fixtures intactas manteniendo categoría, participantes necesarios y toda procedencia | La mención de IDs en manifest no es un veto deportivo. El guard E6 distingue el ámbito, no bloquea sólo por ese JSON. No presentar un manifest histórico como inventario de fixtures actualmente vivas. |
| B3. Regenerar un calendario instrumentado | Retener manifests y crear nueva secuencia atómica con fixtures pertenece al writer c3; **no implementarlo aquí**. La aprobación del predicado E6 no autoriza al generador Stage 2 sin instrumentación a fingir esa nueva generación acreditada. |
| B4. Sacar del trabajo activo una categoría abandonada con manifest | Requiere mecanismo preservador explícito, no DELETE físico. Archivo/cancelación propuestos abajo, aún no autorizados ni implementados. |

En este baseline no existe writer operacional de manifests ni verificador de
pertenencia de fixtures a ellos. Stage 2 escribe `legacy_unproven` y no infiere
procedencia por categoría. E6 debe reconocer y proteger filas presentes, incluso
fixtures SQL de test, sin instalar un writer c3 encubierto.

Para B2/B3 se propone separar dos comprobaciones: **el guard de historia no
inventa un bloqueo por simples IDs por valor**, pero el comando instrumental
requiere un workflow de procedencia compatible. Hasta disponer del writer c3
autorizado, no aceptar que un generador no instrumentado sustituya una generación
que pretenda conservar continuidad manifestada. La respuesta debe indicar que
el workflow de procedencia necesario no está disponible, no afirmar que hubo
un partido jugado. Las operaciones sobre Copa ajena al manifest no se atribuyen
a éste por pertenecer a la misma categoría. No analizar un JSON sintético o de
versión desconocida para conceder un permiso de destrucción dudoso.

**Decisión mínima pendiente DM-1:** delimitar con aprobación de producto el
comando de retirada de fixtures manifestadas sin reposición (B2): retención del
manifest como hecho histórico puede ser suficiente según ADR-063, pero el
registro explícito de cancelación y su UX no existen. Recomendación: no añadir
esa ruta especial en E6; mantener categoría/manifests y tratar su lifecycle
en un bloque propio coordinado con c3. No bloquear por este pendiente el caso A
ni operaciones sobre Copa ajena que no destruyen esa procedencia.

**DM-2 PENDING — HARD PREREQUISITE de activación c3/manifests:** para cumplir el objetivo práctico B4,
aprobar una alternativa de archivo administrativo que conserve filas,
participantes, manifests y evidencia, y describir visibilidad, acceso histórico,
reversibilidad, actor y auditoría. Si se denomina «anulación», requiere adenda
explícita a ADR-063 porque hoy está NO AUTORIZADA. Preferir archivo sin anular
resultados ni rankings y sin reclasificar withdrawn; también requiere diseño y
autorización propios. `CategoryStatus` sólo tiene pending/active; no hay estado
archived ni deleted_at. No improvisar archivo reutilizando pending o is_public.
Championship/Season tienen cancelled, pero su existencia no autoriza anulación
histórica ni proporciona archivo de categoría auditado.

**Gate H-1:** no activar operacionalmente writers c3 que creen manifests hasta
que DM-2 esté aprobado expresamente y exista un lifecycle no destructivo
implementado y verificado bajo autorización propia. Hace falta aceptación de
persistencia, lectores, UX histórica, permisos y trazabilidad; una nota de diseño
ni ocultar is_public satisfacen el gate. El núcleo E6 sin manifests puede avanzar;
el contenido final de DM-2 continúa sin aprobar y ADR-063 permanece intacta.

No hace falta cambiar ADR-063 para A ni para mantener B1 prohibido. Si se exige
eliminar físicamente B1, sí sería necesaria una supersesión explícita de su
prohibición y un nuevo diseño de preservación/FK: **no recomendado y fuera de
este paquete**, sin permiso implícito derivado de P2. Ningún ADR se modifica aquí.

Comparación de mecanismos para B4, sin autorización de ninguno en este bloque:

| Alternativa | Evaluación |
| --- | --- |
| Cambiar is_public | Oculta al público con infraestructura existente, pero no archiva el trabajo administrativo ni registra una cancelación. No sustituye el mecanismo solicitado. |
| Usar cancelled del campeonato/temporada | Estado existente, sin equivalencia de categoría; no implica anular resultados. No resuelve archivo individual ni permiso de DELETE. |
| Usar retirada de participantes | No apropiado como atajo de archivo: es irreversible por ADR-062, crea evidencia/posibles cancelaciones deportivas y hoy rechaza Copa. Alteraría el dominio para resolver un problema administrativo. |
| Archivo administrativo preservador | Recomendado para diseño posterior: conservar raíz e historia, distinguir trabajo activo de consulta histórica, auditar actor/motivo y fijar reversibilidad. Requiere contrato propio de persistencia/lectores/autorización, sin definir columnas o DDL ahora. |
| Copiar evidencia y borrar raíz / purga extraordinaria | No autorizado, incompatible con las FK y prohibición ordinaria actuales. Un dump o copia externa no habilita DELETE ni satisface por sí solo ADR-063. |

## 9. Contrato transaccional y orden de locks

### 9.1 Raíz exclusiva y conexión física

Aplicar raíz exclusiva READ COMMITTED a D01–D10, incluidos comandos de generación
que pueden reemplazar estructura. Por simplicidad verificable, los generadores
no aceptarán ambient tampoco cuando el conjunto inicial resulte vacío. Esto
endurece deliberadamente su contrato interno actual, no sus rutas HTTP.
Reportes, retiradas y reprogramaciones mantienen sus contratos ambient Stage 2;
no se introduce un lock compartido de Championship.

Antes de consultas decisivas o mutaciones, rechazar cualquier transacción
Laravel/PDO ambiental (incluida RC) o discrepancia de niveles. No hacer rollback
de trabajo externo sólo por rechazar una llamada anidada: todavía no se entró
en la unidad E6. Un savepoint no satisface el contrato. No añadir bypass para
RefreshDatabase ni para un coordinador no diseñado.

Capturar el PDO, seleccionar aislamiento de la **siguiente transacción**, abrir
BEGIN y verificar mismo PDO/en transacción antes del primer lock. No alterar
el default de sesión, reabrir en otra conexión o reintentar silenciosamente
consultas/escrituras. La variable de sesión de aislamiento sola no demuestra
el aislamiento de la transacción: las pruebas medirán comportamiento RC real.

La raíz mantiene la unidad completa desde preflight hasta DELETE/reemplazo y
commit, usando una única conexión. Ningún servicio hijo abre una raíz autónoma,
confirma por categoría, encola revisiones tras commit o continúa tras un error.
Un cambio de conexión previo a BEGIN aborta antes de escribir; pérdida de
conexión/ACK al commit conserva el resultado incierto, sin prometer rollback
confirmado ni reintentar la eliminación por detrás del usuario.

### 9.2 Prefijos y mutex

| Unidad | Prefijo real propuesto antes de leer hijos |
| --- | --- |
| Categoría | Category X; no adquirir Championship/Season después de la categoría. |
| Campeonato | Championship X → todas sus Category X ordenadas por ID. |
| Temporada | Season X → todos sus Championship X ordenados por ID → todas sus Category X ordenadas por ID global dentro de la unidad. |
| Liga | Championship X → todas sus Category X por ID, como el generador actual. |
| Copa/Finales | Championship X → Category X, como mutate actual. Revalidar tras el lock la pertenencia observada inicialmente. |

Category sigue siendo el primer mutex **de competición**. Los prefijos acotados
de ancestros no son un lock global. No adquirir todas las categorías del sistema
por defecto, ni introducir nuevos locks shared de campeonato para reportes.

Después del prefijo: oficiales vigentes (orden categoría, league antes de cup,
ID), histórico oficial relevante con current locking reads; rondas (categoría,
ID), partidos (ronda, ID), entradas (categoría, ID), equipos (categoría, ID),
miembros (equipo, jugador, ID); evidencia/inscripciones propias en orden fijo
de tabla y PK, sin salir del ámbito. Orden propuesto para el lector E6 tras
entradas: registros de inscripción, reportes, solicitudes de reprogramación,
retiradas, evidencia de retirada, genesis, manifests, observaciones, revisiones.
La presencia de una evidencia puede abortar antes de completar el recorrido.
Los joins/proyecciones oficiales externas se inspeccionan como en §5, sin
tomar una categoría nueva ni locks tardíos de identidad.

Los writers pueden usar un orden de evidencia más específico dentro del mismo
mutex ya exclusivo (el writer de revisión también consulta reports y cadena
antes de cargar identidades). No invertir **categoría → hijos**, ni asumir que
IDs de evidencia ordenados compensan no haber tomado todos los mutex necesarios.
El borrado de contenedores no necesita bloquear Player/User: éstos sobreviven;
evitar introducir por comodidad los locks de identidad de la oficialización.

Sólo después de completar el ámbito, los locks deportivos y el preflight se
adquieren Venue(s), en batch ascendente, en los generadores que ya los usan.
Conservar su disciplina actual de occupancy y el batch existente de D09; no
añadir locks GameMatch/Entry después de Venue. **D01–D06 no añaden locks de
Venue:** liberar ocupación por DELETE no adquiere un slot nuevo. Un generador
ajeno puede ver todavía el slot ocupado antes del commit y rechazar por
capacidad; después del commit sus lecturas RC ven la liberación. Es un rechazo
conservador permitido, no razón demostrada para un lock adicional global de
pistas. C12 debe comprobarlo con operaciones reales.

### 9.3 Prueba de exclusión de carreras y límites

| Inserción/cambio rival | Barrera concreta; revalidación |
| --- | --- |
| Reporte, corrección, validación, revisión o rescheduling coherentes | Comparten Category X antes de Match; la afirmación de mutex común sólo vale para fuentes de la misma categoría. Los accesos cruzados reales se enumeran en §9.5; no se dan por cubiertos por ese mutex. FK hacia Match X añade defensa, pendiente de ensayo empírico. |
| Retirada y causalidad | Confirm toma Category, competición/entradas y evidencia; E6 comparte mutex y comprueba retirada incluso sin fixture. FK hacia Entry/Match/Withdrawal bloqueados protege inserciones directas relacionadas, además de RESTRICT cuando existen observaciones/revisiones. |
| Nuevas rondas/fixtures/entradas | Category X y locks de padres que referencia la FK impiden commits de hijos nuevos entre preflight y DELETE. Los generadores toman Championship antes de Category; E6 no lo adquiere en orden inverso. |
| Nueva categoría bajo campeonato | Championship X; el INSERT requiere validación FK de ese padre y espera. Enumerar categorías **después** de bloquearlo, con current reads. |
| Nuevo campeonato bajo temporada | Season X; FK del INSERT o de una reasignación espera. Releer descendants después de los locks, no el resultado de un pluck RR previo. |
| Manifest/observación futuro | Category X del writer futuro y FK de categoría/genesis/retirada/manifest. Probar filas sintéticas ahora; antes de activar c3 volver a auditar todos sus writers, sin afirmar cobertura de un writer inexistente. |
| Source_* oficial sin FK | Mutex de la categoría de su writer y validación de pertenencia; consultas explícitas por valor detectan inconsistencias ya presentes. FK no proporciona cobertura universal aquí; SQL privilegiado fuera del protocolo es un límite expreso. |

RC no proporciona gap locks universales para las filas ausentes. La prueba de
ausencia usa mutex/locks de **padres** y adhesión de los writers al protocolo,
no un `SELECT ... FOR UPDATE` vacío por sí solo. No publicar un preflight
read-only y ejecutar después el DELETE en otra transacción.

### 9.4 Riesgos concretos que deben probarse

- **RR antiguo:** servicio actual de contenedores enumera categorías/exists
  histórico sin locking read. Nueva raíz RC y relectura bajo prefijos eliminan
  esa dependencia; una llamada ambient debe fallar antes, no fingir snapshot nuevo.
- **Hijo → padre:** un borrador que tomase Match/Entry antes de Category formaría
  ciclo con reporte/retirada. No diseñarlo así. Copa no puede tomar Category
  y después Championship; ya tiene el prefijo contrario.
- **Cambio de temporada de Championship:** `ChampionshipMutationService` toma
  Championship y después puede escribir season_id; la FK comprueba el nuevo
  Season. Un DELETE de Season toma Season y después sus Championship. Existe
  un orden potencialmente inverso si el enumerador alcanza una fila retenida
  por la reasignación mientras ésta espera el padre. La materialización del
  ciclo depende del momento del chequeo FK y de los locks de índice de InnoDB:
  no se afirma haberlo reproducido en este diseño. C08 debe demostrarlo o
  descartarlo observando las esperas reales. En cualquier caso, FK impide un
  commit inconsistente y una víctima 1213/1205 debe revertir toda su unidad.
  Si se demuestra necesaria prevención adicional, diseñar aparte el lock
  ordenado de temporadas origen/destino antes de Championship, sin lock global.
- **Referencias legacy externas:** bloqueo tardío de categoría externa puede
  invertir el orden de otro generador. Detectar y abortar §5, no perseguirla.
- **Venue → Match:** D15 bloquea Venue y lee uso en RC sin locks hijos; conservar
  eso. E6/generadores usan competición → Venue. Eliminar por cascada puede pedir
  locks implícitos FK/índices: hay que probarlos, no asumir sólo los explícitos.
- **SET NULL de equipos/sugerencias:** el motor también actualiza estas filas.
  No asumir que sólo borra rounds. Probar escrituras rivales sobre solicitudes
  y equipos; adquirir anticipadamente sus filas propias cuando sea necesario,
  o abortar por contención. No limpiar parcialmente dependencias para evitar 1451.
- **Oficialización/reapertura:** mutex de Category compartido; oficial vigente
  conserva precedencia y reopened protege siempre el contenedor. Un snapshot
  por valor externo exige la comprobación específica de §5.
- **Excepción al DELETE/INSERT o veto de modelo:** toda la unidad se revierte;
  no se debe registrar success ni ejecutar cleanup de media.

La atomicidad transaccional termina en el commit DB, no convierte storage en
recurso transaccional. Fallar al registrar un callback antes del commit revierte
la unidad; fallar al limpiar media **después de un commit confirmado** no permite
resucitar la categoría ni reintentar el DELETE. Preservar el manejo/logging del
lifecycle y distinguir ese fallo de mantenimiento del resultado deportivo ya
confirmado. No prometer rollback de cambios confirmados por un error posterior.

1213 real aborta transacción InnoDB; 1205 puede abortar sólo una sentencia.
La frontera E6 normaliza rollback **completo** y estado Laravel/PDO en ambos,
sin reintentar un DELETE, revisión o categoría de forma aislada. Propuesta:
sin retry automático en la primera implementación; el usuario podrá emitir
un comando nuevo tras respuesta controlada. SIGNAL con errno 1213/1205 es
inyección sintética adicional, no ejecución de un deadlock real.

### 9.5 M-5 — Writers existentes que alcanzan otra categoría

Inventario contrastado con código, además de D01–D15:

| Writer / helper existente | Locks y referencias cruzadas reales; consecuencia |
| --- | --- |
| `CategoryEntryWithdrawalService::confirm/snapshot` | Toma el mutex propio mediante CategoryEntryService y luego snapshot con FOR UPDATE. Matches incluye `round_id propio OR home_entry_id=entry OR away_entry_id=entry`; entradas incluyen los lados encontrados y equipos incluyen los team_id encontrados. Puede bloquear Match/Entry/Team ajenos antes de que matchBlocker detecte incoherencia. No es cierto que todos esos locks estén cubiertos por su Category X. |
| `CompetitionWithdrawalGuard::assertEntriesWritable` | Desde el Match ya bloqueado toma las dos entradas por ID y sus retiradas, sin mutex de la categoría extranjera si el partido cruza categorías. Lo usan resultados, reportes y rescheduling. |
| `GameMatchResultRevisionWriter::state/before` | Relee Round, toma los dos Entry por ID y comprueba después que category_id coincide; detecta la discordancia antes de escribir, pero puede haber esperado un lock ajeno antes de detectarla. |
| `MatchResultReportService::submitReport` | Después del guard y before carga con FOR UPDATE home/away Entry, Player, Team y team.players, incluido team_members del join. Composición incoherente puede ampliar el conjunto de locks. No consulta Championship con shared lock. |
| `MatchResultService` y `MatchRescheduleRequestService` | Comparten los guards de Match y de retirada; la confirmación de solicitud actualiza Match y ambas requests. No adquirir Championship después de Category por intentar cerrar una referencia externa. |
| `CategoryEntryService::deleteForTeam` / `CompetitiveHistoryDeletionGuard::assertTeamCanBeDeleted` | Revisa todas las entradas del equipo, también las de otra categoría legacy. CategoryTeamController puede llegar a esa consulta tras sus locks propios. Las comprobaciones de jugadores también amplían categorías/entradas por equipos y memberships. |
| `CategoryRegistrationController::store/destroy`, `CategoryTeamController::store/destroy`, API `CategoryController::storeEntry` | Mutex de la categoría propia; registros/entries/teams y miembros con FK. Las consultas de pertenencia no equivalen a tomar mutex de otra categoría. G0.1 se mantiene; no convertir P2 en permiso de borrar participantes individualmente. |
| `PlayerController::destroy` y `ProfilePhotoService::deleteUser` | Player descubre categorías y revalida sin añadir mutex tardíos; User ya bloquea todas las categorías antes del User. Ese lock existente no justifica introducir uno global en E6. No cubre por sí solo source_* sin FK. |
| `OfficializeLeagueResultService`, `OfficializeCupResultService` y reabrir oficiales | Mutex y fuentes oficiales; source_* se conservan por valor. Su validación de pertenencia, no una FK inexistente, debe impedir nuevas referencias arbitrarias externas desde el protocolo operacional. |
| Generadores, CategoryMutationService y ChampionshipMutationService | Generadores: Championship → categorías; CategoryMutation no permite reparenting de championship_id; ChampionshipMutation sí actualiza season_id tras su lock. Conservar C08 empírico, no presentar como probado un ciclo dependiente del orden FK/índice. |

**Regla obligatoria del lector E6:** antes de cualquier sentencia que pueda
adquirir un lock ajeno, incluido un DELETE en cascada, completar un preflight
externo **sin locking reads de esas filas ajenas**, en la raíz RC E6:

1. Bloquear únicamente el prefijo, categorías propias, oficiales propios,
   rondas/partidos de esas rondas y entradas/equipos propios por category_id.
   No llamar antes a un helper que siga los side IDs hacia entradas ajenas o
   evidencia discordante. Insertar esta comprobación de seguridad antes de esos
   accesos del guard de retirada, conservando la precedencia oficial y de retirada
   para los estados coherentes; no justificar un lock externo por preservar un
   mensaje que puede emitirse desde la evidencia leída de forma segura.
2. Con esos padres congelados, leer por joins/proyecciones actuales RC las
   referencias descritas en §5: lados/ganador fuera de alcance, matches externos
   que usan Entry propios, Entry externos de Team propio, previous_winner,
   retirada/evidencia/observación/revisión discordantes y fuentes oficiales.
   No añadir FOR UPDATE ni eager-loading que bloquee esas filas externas.
3. Si cualquier referencia deportiva sale del ámbito, abortar por
   `scope_inconsistent` **antes del primer DELETE, SET NULL, cancelación o INSERT
   de reemplazo**, sin perseguir otro mutex ni limpiar evidencia. Una fila
   preparatoria legítima que sólo pierde suggested_category_id se trata aparte.
4. Sólo tras cerrar el ámbito se bloquea evidencia adicional propia y se permite
   la operación. Padre/Entry/Team X impiden nuevas referencias por FK; las filas
   sin FK siguen requiriendo el protocolo de sus writers y prueba empírica.

Esto no afirma que los writers cruzados actuales nunca tomen locks ajenos: ya
los toman antes de rechazar varias inconsistencias. El plan debe demostrar que
E6 no cierra un ciclo tomando después esos locks externos. C20/C21 cubrirán
withdrawal/report contra ambas categorías, en ambos órdenes. Si hay 1213/1205,
se exige rollback completo; ninguna garantía de ausencia universal de deadlocks.
Las transacciones ambient RR de report/withdrawal conservan su contrato Stage 2:
no usar su lectura consistente vieja como prueba de ausencia externa ni cambiar
su aislamiento silenciosamente. Cualquier corrección adicional necesaria de
esos helpers se diseñará y autorizará en E6-B/D, sin implementarla ahora.

### 9.6 M-2 — Pago: bloqueo para evaluar DE-2 y aplicar la contención A

`Admin/ChampionshipRegistrationController::updatePaymentStatus`, ruta POST
`/admin/championships/{championship}/registration-requests/{registrationRequest}/payment-status`,
actualiza payment_status directamente. No toma Championship X ni establece una
unidad de lectura/bloqueo propia. Un padre Championship X impide INSERTs nuevos
por su FK, pero **no basta para impedir UPDATE de payment_status de una fila
existente** cuyo FK no cambia.

Para aplicar el rechazo temporal A ya aprobado, el borrado ancestral deberá
bloquear todas las filas de
`championship_registration_requests` de sus campeonatos, por ID, **FOR UPDATE
antes de leer/evaluar payment_status**, reteniendo esos X hasta commit/rollback.
El prefijo Championship X congela altas/reasignaciones y los locks de las
solicitudes serializan los cambios de pago. No usar un exists o colección
Eloquent precargada seguida de un DELETE posterior.

Leer el string crudo con Query Builder, no empezar por el cast enum del modelo:
la columna SQL es string NOT NULL sin CHECK de esos valores y permite un literal
desconocido como `legacy_unknown` o `PAID`. Una lectura por enum puede lanzar
ValueError antes de producir un error controlado. Con A aprobada, un desconocido
produce DEFER_PRODUCT y rechazo temporal controlado sin SQL en E6-C1; no se
convierte a pending ni a evidencia protegida permanente. La política final de
DE-2, incluida proteger permanentemente paid/refunded/failed o desconocidos,
**sigue PENDING**; cualquier alternativa futura debe conservar lectura actual
y bloqueo de los datos de pago que decidan el permiso.

Carrera a demostrar: si el UPDATE gana, el lector E6 espera y evalúa el valor
recién confirmado; si E6 gana, el UPDATE espera y, tras un DELETE confirmado,
debe releer la solicitud y dar 404, sin flash de pago actualizado para cero filas.
La adaptación del writer de pago que haga falta deberá usar lectura actual de
la fila/propiedad, sin adquirir un ancestro después de ella. No se implementa
ahora. A no permite introducir por inercia un veto permanente de pagos como
historia competitiva; la política final DE-2 permanece separada del núcleo.

### 9.7 Padres/FK precisos frente a cada phantom

Todas las filas enumeradas son **existentes y bloqueadas X** en la misma raíz;
un FOR UPDATE vacío en una tabla hija no es la barrera. `S` denota el lock de
validación FK del INSERT/UPDATE rival; su comportamiento concreto bajo RC en
MariaDB 11.4 se debe verificar, no se afirma ensayado aquí.

| Inserción o referencia nueva | Padre X concreto necesario | FK / límite |
| --- | --- | --- |
| Championship nuevo o cambiado de Season | Season destino bloqueada; Championship existente bloqueado en su enumeración | championships.season_id → seasons.id; C07/C08. |
| Category nueva | Championship bloqueado | categories.championship_id → championships.id. |
| Round o registration propia; Entry o Team nuevo en categoría | Category bloqueada | rounds/category_registrations/category_entries/teams.category_id → categories.id. |
| Match nuevo en ronda; reporte o request de Match | Round X para nuevo Match; Match X para reports/requests | game_matches.round_id; reports.game_match_id; requests.game_match_id. Category X sólo no es una FK directa de report a Category. |
| Side/winner de Match nuevo o modificado que referencia Entry propio | Cada Entry afectado X | home_entry_id/away_entry_id/winner_entry_id → category_entries.id. |
| Entry externo que referencia Team propio; miembro nuevo de Team | Team propio X | category_entries.team_id y team_members.team_id → teams.id. |
| Retirada nueva | Entry propio X | category_entry_withdrawals.category_entry_id → category_entries.id. |
| Evidencia de retirada nueva o causa cruzada | Withdrawal X, Match X y previous_winner Entry X, según referencia | withdrawal_matches.withdrawal_id/game_match_id/previous_winner_entry_id. No usar sólo Category como barrera de una FK que no existe en esta tabla. |
| Genesis / manifest nuevos | Category X; Genesis X si se usa; manifest predecesor X si se referencia | fk_lcg_category; fk_lgm_category/genesis/previous. No crear writers c3. |
| Observation nueva | Category X y sus padres existentes afectados | fk_cewo_category/genesis/withdrawal/manifest; no garantiza concordancia categoría-retirada. |
| Revision nueva | Match X, Category X y los padres causales/manifest que referencia | fk_gmrr_match/category/previous/manifest/withdrawal/cause_match. |
| Oficial nuevo / proyección nueva | Category X para raíz oficial; OfficialResult X para hijos | category_official_results.category_id; official_result_id de las proyecciones. |
| Nueva sugerencia de categoría en solicitud | Category X; Championship X si crea una request del campeonato borrado | suggested_category_id y championship_id. Filas existentes que sólo cambian pago necesitan además X propio, §9.6. |
| source_* oficial o IDs dentro de JSON | **No hay FK a la fuente viva** | Sólo protocolo operacional, validación de pertenencia y comprobación de inconsistencias. No prometer barrera SQL universal. |

### 9.8 Estado de las garantías y rollback

Verificado estáticamente: consultas/columnas/FK existentes, órdenes declarados,
writer de estado y huecos de ItemNotFound/Accept/pagos. Son requisitos de diseño,
**pendientes de evidencia empírica MariaDB 11.4**, los S-locks FK bajo RC, el
alcance de locks implícitos de CASCADE/SET NULL, los ciclos cruzados de §9.5,
el UPDATE de pago frente al lector y la reasignación de temporada. No declarar
probada su prevención por analizar sólo el código.

Para 1213, 1205 o FK inesperada en D01–D10: abortar la unidad raíz completa,
rollback explícito/normalización de Laravel y PDO; 1205 no se reduce a deshacer
la última sentencia. Descartar callbacks pendientes de media y no devolver
success/204. No reintentar un DELETE, una categoría o una revisión por separado.
Un FK no previsto se reporta como técnico; no se transforma automáticamente en
ProtectedCompetitiveHistoryException. Si la conexión impide confirmar rollback
o el commit es incierto, conservar ese estado y no anunciar rollback conocido.
Los fallos posteriores a commit confirmado siguen la distinción de media de §9.4.

## 10. Errores de dominio y presentación

Proponer `ProtectedCompetitiveHistoryException extends DomainException`, con
razones internas cerradas (`sporting_history`, `reports`, `rescheduling_history`,
`result_revisions`, `withdrawal_history`, `provenance_history`). No confundirla
con `CompetitiveHistoryDeletionBlockedException` de G0.1, cuyo mensaje habla de
participantes. No incorporar Throwable::getMessage a un mensaje permitido.

| Situación | Contrato propuesto |
| --- | --- |
| Autenticación/autorización | 401/403/redirect de login existentes, antes del dominio; no convertirlos en E6. |
| Request inválida, incluidos tokens gmrs1 donde ya se exigen | 422/errores Blade existentes. E6 no impone gmrs1 a reportes ni añade tokens genéricos de borrado. |
| Ambient incompatible con raíz E6 | Excepción de contrato propia, respuesta controlada 422/flash, antes de mutación; no etiquetar historia inexistente. |
| Oficial vigente / histórico | Conservar excepción y mensaje del guard oficial vigente; después el guard de cualquier versión relevante, incluido reopened. |
| Retirada que ya bloquea el generador | Conservar precedencia y feedback del guard de retirada; no sustituirlo por un fallo SQL. |
| Evidencia protegida identificada por E6 | API 409 con el envelope existente `{message, data:null}`; Blade redirect con flash error visible, sin success. Texto de contenedor: «No se puede eliminar este elemento porque conserva historia competitiva o procedencia protegida». Para fixture: «No se puede sustituir este calendario porque alguno de sus partidos conserva historia protegida». Razones internas no exponen SQL ni datos personales. |
| Pertenencia incoherente observada | 409 de ámbito/integridad, sin adquirir locks externos ni ejecutar DML destructivo. No se presenta como resultado jugado. |
| Caso clase 3 con política final pendiente: DE-1/DR-1/DE-2 | `DEFER_PRODUCT` sigue interno a E6-B. **Opción A APPROVED:** E6-C1 debe rechazar provisionalmente sin borrar ni modificar registros; HTTP 409 en la respuesta administrativa JSON pertinente y error/conflicto visible Blade, según §10.2. Mensaje estable: «Los datos existentes requieren revisión administrativa antes de eliminar este elemento». No clasificar permanentemente como historia protegida. Implementación/pruebas pendientes; activación condicionada a verificarlas (§12.2). |
| Workflow de generación manifestada requerido pero aún no disponible | 409 controlado de workflow/procedencia pendiente, distinto de afirmar historia deportiva. No ejecutar un generador sin instrumentación ni inventar un manifest para conceder permiso. |
| Raíz solicitada eliminada mientras esperaba | 404 tipado y renderizado según ruta, no flash técnico genérico. D01 ya usa Eloquent findOrFail; corregir el hueco de colección de D08–D10 y callers de participante descrito en §10.1. Mantener 204 sólo tras éxito propio. |
| 1213/1205 | Excepción diferenciada de concurrencia, propuesta 409 JSON/flash con instrucción de recargar/reintentar; rollback íntegro confirmado cuando sea conocido. No cambiar el 422 de los writers participantes fuera de E6. |
| FK 1451/1452 no prevista, otra QueryException, RuntimeException/Error inesperados | Reportar en servidor y mensaje técnico genérico; API 500 controlado, Blade feedback genérico. **No traducir todo 1451 a historia deportiva**. Preflight identifica causa de dominio antes de DELETE; una restricción inesperada es hallazgo técnico, no permiso de reparación. |
| Commit incierto/conexión perdida | Mensaje «No se pudo confirmar…», sin declarar rollback o éxito, sin replay automático; investigación y lectura posterior del estado. |

Las referencias JSON/API de esta tabla se aplican bajo la negociación de §10.2,
incluido Accept efectivo de SpaSessionMode. No crean un cambio global de formato
para peticiones sin Accept. La respuesta temporal aprobada pertenece al adaptador
E6-C1; el evaluador E6-B no conecta DEFER_PRODUCT con HTTP/controladores.

Para D07–D10 la propuesta vigente de §29.4 concreta un adaptador local,
coordinado con `HandlesScheduleMutationErrors`, sin modificar el renderer
global. Sustituye esa parte de la propuesta inicial de E6-A, no un contrato
ejecutable ya instalado. Preservar N-1: políticas/asignador emiten
ScheduleGenerationException sólo para validaciones conocidas; fallos técnicos
siguen genéricos y una causa PDO envuelta conserva precedencia.

Para D01–D06 hace falta también un adaptador técnico acotado de operación,
porque sus controladores actuales no tienen el catch saneado de generación.
Puede presentar un error técnico propio con causa original para logging y
renderer 500/flash genérico. No debe envolver una excepción arbitraria en
ScheduleGenerationException ni en ProtectedCompetitiveHistoryException para
hacerla «segura». Dejar pasar sin reclasificar autorización, validación,
ausencia 404, dominio oficial y errores E6 reconocidos. No reemplazar globalmente
todo Throwable de Laravel ni depender sólo de APP_DEBUG para sanear estas rutas.

Blade ya muestra error/success en las pantallas de categoría, campeonatos y
temporadas inspeccionadas. Verificar formularios reales y destino de redirect
en cada D01–D10; no confiar sólo en assertSessionHas. Si el Referer desapareció,
usar un listado/ancestro existente seguro. Un guard E6 de mutación no se aplica
a GET de lectura; preservar el 409 sin redirect/token para integridad Stage 2
y evitar bucles autorreferentes. API no devuelve detalles de constraint, SQL,
stack o path ni aun en errores técnicos. Antes de cualquier activación remota
deberá verificarse APP_DEBUG=false; esa activación sigue fuera de autorización.

### 10.1 M-1 y L-2 — Ausencia de categoría, sin falsa equivalencia con lista vacía

La remediación focal posterior E6-M1 está registrada en §25. El baseline y el
diseño siguientes explican la causa original; no sustituyen ese estado posterior.

En el baseline, `OfficialResultLockService::lockCategoryAndCurrentOfficialResults`
termina en `Collection::firstOrFail()`. La implementación local de Laravel lanza
`Illuminate\Support\ItemNotFoundException`, RuntimeException, **no**
`ModelNotFoundException` ni `RecordsNotFoundException`. D08–D10 la capturan como
fallo técnico; los callers de participante pueden devolver 500. No basta escribir
«404 por lectura actual» sin cerrar esa causa. D01 sí relee por findOrFail y ya
puede devolver ModelNotFoundException.

Diseño obligatorio: después del locking read del helper, comprobar la presencia
del **ID de Category explícitamente solicitado** y, si no está, emitir una
ModelNotFoundException de Category (o excepción de recurso ausente traducida
explícitamente a 404). No convertir globalmente toda ItemNotFoundException de
cualquier colección en 404. No dejar que el catch Throwable de generación ni el
adaptador técnico capturen de nuevo ese 404 como mensaje genérico: debe llegar
al renderer, igual que autorización/validación reconocidas.

Para D08–D10 y report/withdrawal con Category explícita, ausencia entre hint y
mutex → 404 sin writes. Parent desaparecido se maneja también como ausencia real,
no como FK de historia ni success. Raíz presente con pertenencia cambiada →
409 de ámbito, sin adquirir el nuevo ancestro después de Category.

Retirada sigue siendo un servicio interno sin ruta operacional: en su test se
comprueba la excepción de recurso ausente que correspondería a 404, no una API
de retirada inventada. Las verificaciones HTTP se hacen en rutas existentes de
generación, borrado y reportes; no activar G0.4 para obtener cobertura.

**Liga D07 es diferente:** el comando solicita un Championship, no una lista
inmutable de Category obtenida antes del lock. Bajo RC se reenumera tras el
prefijo y se omite la categoría ya borrada; puede generar para las restantes si
cumplen requisitos. Si ya no hay categorías, conserva su mensaje de prerrequisito
«El campeonato no tiene categorías para generar la liga», no un 404 ficticio.
Sólo si desaparece el Championship solicitado hay 404. Ese resultado concreto de
la espera/enumeración es una expectativa a probar en MariaDB, no ensayo ejecutado.
Una categoría bloqueada no puede desaparecer antes del commit por un rival;
si el propio descriptor pierde coherencia después, es error de unidad, no permiso
para omitirla en silencio.

### 10.2 API con y sin Accept; errores fijos

**Finalización E6-M1 tras auditoría (23/11/2026): opción B elegida.** Se retira
el renderer global de Category que amplió el alcance. bootstrap/app.php vuelve
a ser idéntico al baseline a8dd129. La ausencia tipada da 404 por el tratamiento
estándar de Laravel; su JSON preexistente incluye el modelo y el ID. No se
normaliza ese mensaje ni se introduce un contrato nuevo. Véase §25.2;
N-M1-L1 cerrado por retirada, N-M1-L2/L3 permanecen documentados.

**No se propone un cambio global de formato API.** El baseline usa
`expectsJson()` en sus renderers. [SpaSessionMode](../backend/app/Http/Middleware/SpaSessionMode.php),
antepuesto al grupo API, ya establece `Accept: application/json` si selecciona
modo sesión SPA y la petición no espera JSON. Para una ruta autenticada exige
capacidad activa, cabecera de modo sesión, Origin permitido, ausencia de
Authorization y cookie SPA; enviar sólo una cookie no basta. Las rutas
explícitas de sesión tienen sus condiciones actuales. Fuera de ese modo no
añade la cabecera. Sin Accept/AJAX, `expectsJson()` no es necesariamente true.

| Contexto real | Contrato que se conserva / diseño específico E6 |
| --- | --- |
| API con Accept: application/json, o petición en modo sesión SPA seleccionado aunque el cliente omita Accept | Negociación JSON existente. Diseño E6: conflicto de historia identificada 409 `{message,data:null}` y raíz ausente 404 tipado de §10.1; no convertir ausencia en flash técnico. Los errores inesperados siguen saneados. DELETE propio exitoso 204 sin body. |
| API sin Accept/AJAX, con */* o text/html, fuera del modo sesión SPA | Conservar negociación y renderizado actuales, incluidos los casos de redirect/HTML existentes. No imponer JSON por prefijo `/api/v1/*`, ni cambiar globalmente binding, autenticación, validación o fallos técnicos. |
| Petición no autenticada, con o sin Accept | Mantener el contrato actual de autenticación según modo y cabeceras efectivos: JSON 401 cuando corresponde o redirect de login donde ya existe. El middleware puede seleccionar modo sesión antes de resolver la autenticación; no inferir la respuesta sólo del Accept enviado por el cliente. Autorización 403 y validación conservan sus contratos. |
| Blade normal sin Accept JSON | Diseño E6: historia identificada, redirect a destino existente con flash error visible; raíz ausente, página 404; técnico, feedback genérico sin success. Éxito sólo tras commit conocido. |
| Blade que solicita JSON | Negociación JSON existente; mantener autenticación, autorización y validación. |

**Contrato E6 específico, separado:** §10.1 propone ausencia tipada 404 para el
recurso realmente desaparecido y §10 propone 409 para historia protegida
identificada. Su implementación futura se limita a esas operaciones/causas y
respeta la negociación existente; no implica un envelope uniforme para todos
los 404/409/422/500 de la API. Una excepción de formato para peticiones E6 sin
Accept fuera del modo sesión necesitaría aprobación explícita adicional y
pruebas acotadas; no se incluye ni se presupone aquí. La traducción operacional
de `DEFER_PRODUCT` corresponde a E6-C1: opción A aprobada en §12.2, sin conexión
HTTP en E6-B ni aprobación de las políticas finales.

T33/T45 deben usar también `delete`/`post` ordinarios, comprobar las condiciones
reales de SpaSessionMode y distinguir las cabeceras de entrada de las efectivas.
No basta deleteJson/postJson, que añaden Accept automáticamente. El 404 de
binding se prueba según el pipeline real, sin inventar un override global.

**L-5:** HandlesScheduleMutationErrors hoy permite literalmente los mensajes de
cualquier DomainException/InvalidArgumentException; es un comportamiento
preexistente, no una garantía de que cualquier mensaje futuro sea seguro. La
nueva excepción E6 sólo elegirá textos constantes de un catálogo cerrado por
razón, sin interpolar SQL, paths, mensajes de causas ni Throwable::getMessage.
Un PDOException envuelto mantiene el fallback técnico N-1. No se amplía aquí la
allowlist ni se implementa una limpieza global de excepciones ajenas.

## 11. Matriz de pruebas de implementación futura

**No ejecutadas en este bloque de diseño.** Todo SQL/FK/concurrencia se ensayará
con el runner oficial en MariaDB 11.4 aislada/desechable, nunca SQLite ni bases
persistentes. No se considera suficiente un mock de una excepción FK o un test
de arrays del evaluador.

### 11.1 Políticas, alcance y compatibilidad

| ID | Fixture y operación | Resultado y aserciones mínimas |
| --- | --- | --- |
| T01 | Categoría vacía, cada Blade/API D01/D02 | Eliminación permitida, redirect/204 y ausencia real de fila. |
| T02 | Inscripciones pending/approved y entradas sin partidos, singles/doubles | P1 permite categoría; se conservan Player/User, equipos quedan category_id NULL y miembros sobreviven. |
| T03 | Genesis aislada empty_instrumented y legacy_boundary | DELETE permitido y genesis cascada; no crear observación/manifest/revisión. |
| T04 | Liga generada realmente, todos scheduled y campos NULL, sin evidencia | P2 permite categoría y regeneración; no imponer manifest obligatorio ni veto por calendario no probado. |
| T05 | Calendario pasado o sin fecha, scheduled sin evidencia | Mismo permiso: fecha sola no prueba partido jugado. No inventar una acreditación de nunca-jugado. |
| T06 | Copa pura con semifinales/final/tercer puesto unused | D09 permitido sin Liga; D08/D10 sólo si cumplen además sus prerequisitos deportivos reales. |
| T07 | Error de configuración, abandono por pocos participantes o fusión preparatoria | Borrado de categoría permitido; no implementar fusión ni traslado automático de historia. |
| T08 | Primer reporte real | game_matches sin scores pero reporte con scores, status submitted y revisión: denegar categoría, ancestros y reemplazo de ese partido. |
| T09 | Dos reportes discrepantes | under_review sin scores/actores; conservar ambos reportes y revisiones; denegar. |
| T10 | Validación real / acuerdo de reportes | Denegar; preservar toda cadena y autores. |
| T11 | Validar y resetear por MatchResultService real | scheduled y campos NULL, revisiones existentes: preflight E6 deniega sin llegar al DELETE/FK. |
| T12 | Legacy validado sin revisión, sólo scores, sólo winner, sólo autor; scores 0 y un lado NULL | Denegar por cada señal; no crear revisiones para justificarlo. |
| T13 | submitted/under_review/validated vacíos; scheduled con datos contradictorios | Denegar/revisión de integridad según predicado; nunca autorizar por falta de ambos scores. |
| T14 | Sólo postponed/cancelled legacy sin revisión ni otras señales | E6-C1 aplica rechazo temporal A aprobado, con DEFER_PRODUCT y cero cambios (T51); política final DE-1 pendiente. Generadores mantienen su rechazo actual y no se fabrica historia jugada ni clasificación permanente. |
| T15 | Request de reprogramación confirmada por servicios reales | Filas validated protegen aunque no haya revisión de resultado. No igualar su historia a la edición D2; submitted se prueba separadamente en T42/DR-1. |
| T16 | Retirada real, not_played / legacy_annulled / resultado preservado | Denegar categoría/ancestros y destrucción causal; confirmed_digest v2, evidencia y revisiones idénticos. |
| T17 | Retirada sin partidos; status withdrawn sin fila; fila retirada con status discordante | Todos protegen; no fallback por ausencia de matches/observación. |
| T18 | Observación antes de generación, legacy_unproven y manifested_generation | Denegar destrucción de sus padres; probar FK real por todas las ramas. Fixtures sintéticas declaradas, sin activar c3. |
| T19 | Manifest solo generado y adoptado, también generación anterior | Categoría/ancestros denegados aunque no haya partidos; conservar todos los manifests/genesis. |
| T20 | Fixtures sólo mencionadas en payload manifest | No llamarlas jugadas ni congelarlas sólo por ID; ensayar separación E6/workflow de §8. B2/B3 no se habilitan instrumentalmente en E6 sin su aprobación/dependencia. |
| T21 | Oficial vigente y reopened, Liga/Copa | Preservar precedencia y mensajes actuales; API/Blade; no borrar ninguna proyección. |
| T22 | Fuente oficial por valor que refiere a entry/match/round externos | Denegar pérdida de fuente o ámbito incoherente; no depender de una FK inexistente. |
| T23 | Campeonato mixto con una categoría protegida y otra vacía | Denegar toda la operación: ningún DELETE parcial de hermanas, equipos/sugerencias ni cleanup de portadas. |
| T24 | Temporada con descendiente protegido en otro campeonato | Mismo rechazo íntegro; incluir primer y último ID para detectar salida prematura del loop. |
| T25 | Copa: revisión en semifinal retenida al generar finales | Permitir si los demás requisitos se cumplen; conservar semifinal y su revisión byte a byte. |
| T26 | Copa: revisión en final o tercer puesto que se reemplaza, tras reset | Denegar toda pareja nueva; no borrar primero la otra ronda intacta. |
| T27 | Liga jugada retenida, Copa nueva intacta | No veto E6 por historia ajena a `R/M`; mantener los guards oficiales de Copa reales. |
| T28 | Reemplazo de calendario intacto, fallo de capacidad/segundo INSERT | Restaurar todos los IDs/filas antiguos; cero lote nuevo parcial, misma ocupación global. |
| T29 | Cross-category home/away/winner y previous_winner_entry_id | Rechazo antes de DELETE, sin bloqueo tardío de categoría externa; preservar incluso su fixture scheduled. |
| T30 | Revisión con category_id discordante o causas FK a evidencia externa | Denegar por cualquiera de las ramas reales; no reparar cadenas ni contenido causal. |
| T31 | Inscripciones de campeonato y suggested_category_id | Categoria DELETE pone NULL sin eliminar solicitud, si no aparece otro caso pendiente/protegido; ancestor DELETE aplica A a los indicadores de pago con política DE-2 pendiente, sin descartarlos. |
| T32 | D11–D14 contra las mismas fixtures | G0.1 sigue bloqueando participantes con cualquier partido, aunque P2 permita eliminar el calendario completo por otra operación. |
| T33 | API sin credenciales/no admin/inactivo y Blade invitado/no admin, con JSON y sin Accept | Conservar contratos actuales según cabeceras efectivas y modo de autenticación: JSON 401 donde corresponde, redirect de login donde ya existe, autorización 403 y rechazo de inactivo sin cambios. Incluir modo SPA seleccionado (SpaSessionMode añade Accept) y petición fuera de ese modo; no imponer JSON global ni llamar al servicio destructivo ni mostrar success. |
| T34 | Error E6 real en cada formulario de contenedor/calendario y API | Texto visible en HTML tras redirect, 409 `{message,data:null}` en API, sin SQL/path/stack ni success. |
| T35 | Validación N-1 (fechas/ventana/edad/género) y error técnico del allocator | Instrucciones legítimas visibles; RuntimeException/PDOException/Error arbitrarios genéricos. No convertirlos en E6. |
| T36 | Cadena rota o estado no coincidente con revisión | El borrado denegado no repara, rellena ni elimina evidencia; GET mantiene fail-closed Stage 2. |
| T37 | official league-source-v1, ranking y withdrawal digest-v2 | Reutilizar suites/vectores y comparación de bytes existentes; sin duplicar tests del mismo algoritmo ni modificar artefactos. |
| T38 | SQL directo de test contra cada FK protegida | Reutilizar harness c2/c2b para RESTRICT real, genesis sola CASCADE y rutas alternativas; no duplicar toda su matriz ni cambiar DDL. Añadir sólo interleavings E6 que falten. |
| T39 | Categoría A preparatoria comparte Player con categoría B histórica | P1 permite borrar A conservando Player y toda B; no propagar el veto por identidad compartida. Sí denegar si la entrada concreta de A está referenciada discordantemente en B. |
| T40 | Estado-only real: scheduled→postponed/cancelled→scheduled | MatchResultService y writer reales con token vigente en cada comando; scores siempre NULL, dos admin_status_changed. Partido/categoría/ancestros y regeneración afectada quedan protegidos por revisiones/FK. No borrar la primera revisión ni clasificarlo como reset de resultado. |
| T41 | Movimiento administrativo D2 sin revisión, con y sin cadena anterior | Sin historia previa, cambiar fecha/pista conserva NULL/actores y cero revisiones, por lo que no bloquea P2. Con una revisión previa se conserva la cadena y el veto; D2 no la neutraliza. Comparar con movimiento acordado de T15. |
| T42 | Reprogramación submitted frente a validated | Usar servicios reales. Validated: denegación cierta. Submitted: mantener rechazo actual de generadores; en contenedores, DEFER_PRODUCT y rechazo temporal A aprobado (T51), sin clasificarla como historia protegida permanente. Política final DR-1 pendiente. |
| T43 | Pago conocido/desconocido: pending, not_required, paid, refunded, failed, legacy_unknown y PAID | Fixture SQL cruda en columna string, sin inventar NULL prohibido. Para estados sujetos a política pendiente, DEFER_PRODUCT y rechazo temporal A aprobado (T51), incluidos desconocidos; lectura bajo locks §9.6, sin ValueError, default pending ni SQL expuesto. Trato preparatorio conocido de §4 intacto; política final DE-2 pendiente. Activación sólo tras implementar/verificar A. |
| T44 | Category desaparece tras binding/hint en D08–D10, reporte y retirada; D01 como control | Ausencia del ID solicitado se traduce a 404 tipado antes de DML; no ItemNotFound 500 ni flash genérico, no success. Incluir helper y controlador con catch Throwable. |
| T45 | D02/D04/D06 y ausencia concurrente, Accept JSON, sin Accept/AJAX, `Accept: */*` y `Accept: text/html`, dentro y fuera del modo sesión SPA | Requests ordinarias: en SPA seleccionado, comprobar Accept efectivo JSON añadido por el middleware y errores E6 404/409 del diseño. Fuera del modo SPA, preservar negociación, binding, auth y validación existentes, incluidos HTML/redirect donde procedan; no exigir JSON uniforme 404/409/422/500 ni un override por prefijo API. Cualquier excepción E6 de formato sin Accept exige aprobación propia (§10.2); DEFER_PRODUCT se cubre sólo tras el gate T51. |
| T46 | Borrado puro Liga preservando categoría/configuración, sólo si DM-3 se aprueba | Definir ruta/alcance cuando se apruebe; scheduled sin evidencia permite quitar Liga y después participante por G0.1. Cualquier revisión/report/oficial/retirada impide perder evidencia. No ejecutar el caso contra un endpoint inventado hoy. |
| T47 | Categoría manifest-only, genesis-only y revision-only | Manifest requiere genesis válida; revision-only significa única evidencia protegida, con Match padre existente obligatorio y resto preparatorio. Manifest/revisión deniegan y genesis aislada permite. No crear una revisión sin su Match/FK para simular categoría vacía. |
| T48 | Textos fijos de nueva excepción y fallos técnicos envueltos | Razones E6 eligen catálogo fijo; no concatenar mensaje SQL/RuntimeException/path. Mantener fallback técnico cuando exista causa PDO. El trait preexistente no hace seguro un mensaje dinámico nuevo. |
| T49 | Contrato raíz en tests heredados que envuelven D01–D10 | Adaptar/split de las cinco suites de §11.3 a DatabaseTruncation para llamadas E6; pruebas ambient rechazan antes de mutación sin bypass. Conservar tests de media anidada como tales, no hacer E6 falsamente compatible. |
| T50 | Proyecciones oficiales y portadas en rechazo/rollback ancestral | Reutilizar AdminCompetitionApiTest, CompetitionImageTest y CategoryOfficialResultPersistenceTest para éxito preparatorio, todo motivo E6, cero cleanup previo al commit y snapshot íntegro. No reescribir bytes fuente v1. |
| T51 | Separación E6-B/E6-C1 y opción A APPROVED ante DEFER_PRODUCT por DE-1, DR-1 y DE-2 | E6-B devuelve los tres resultados internos sin decidir HTTP/controladores ni ejecutar borrados. E6-C1 rechaza temporalmente cada caso, incluidos pagos no reconocidos: HTTP 409 administrativo JSON y conflicto/error Blade realmente visible, con el mensaje estable de §12.2; negociación vigente y permisos intactos. Comparar todas las filas/evidencias/media antes y después: cero borrados o modificaciones, sin success. La clasificación sigue DEFER_PRODUCT, no DENY_PROTECTED permanente. Activación sólo tras implementación y pruebas aprobadas; no se crean ni ejecutan aquí. |

### 11.2 Concurrencia, transacciones y fallos

Todas las carreras con dos conexiones/procesos independientes, ambos órdenes y
IDs de conexión registrados. Barreras de archivos con rename o IPC, señales de
fases/BEGIN/locks y comprobación de INNODB_LOCK_WAITS/INNODB_TRX de las sesiones
concretas. No aprobar una carrera porque se durmió un número fijo de milisegundos.

| ID | Carrera/fallo | Resultado esperado |
| --- | --- | --- |
| C01 | Reporte vs categoría DELETE, ambos órdenes | Reporte primero: E6 ve reporte/revisión y deniega. DELETE primero: reporte no recrea match y termina por ausencia; no reporte/revisión huérfanos. |
| C02 | Validación/reset real vs regeneración | Revisiones preceden al check actual; reset no concede permiso. No calcular antes del mutex desde relaciones viejas. |
| C03 | Retirada sin y con partidos vs categoría/ancestro DELETE | Retirada primero protege; DELETE primero impide confirmar; sin pérdida causal ni escritura parcial. |
| C04 | Liga/Copa generadas sin uso vs DELETE de categoría, ambos órdenes | Generación primero puede terminar seguida de DELETE permitido por P2. Borrado primero: Copa da 404 tras M-1; Liga con Championship vivo reenumera y puede generar para categorías restantes (o da prerrequisito sin categorías). Si se borró también el Championship, Liga da 404. Confirmar esos resultados RC y no recrear raíces. |
| C05 | Dos administradores borran misma raíz | Un éxito real; otro 404 tras relectura, sin doble success/cleanup. |
| C06 | Borrados de padre/hijo y dos ancestros parcialmente solapados | Orden prefijos/mutex; rollback entero de víctima si hay 1213/1205; no excluir hermano protegido por un pluck inicial viejo. |
| C07 | INSERT de categoría/campeonato entre descubrimiento y locks de ancestro | Enumeración definitiva tras prefijo y FK de padres; nuevo protegido se observa o rival espera/falla. |
| C08 | Campeonato cambia season_id mientras se borra Season origen/destino | Demostrar o descartar el ciclo potencial de §9.4 observando locks FK/índice reales; si hay víctima, registrar errno y rollback completo. Nunca reasignar hacia un padre eliminado. |
| C09 | Report/request entre coordinate lookup y lock Category de E6/generador | Relectura actual detecta nueva evidencia; no RR stale ni token de formulario como prueba de permiso. |
| C10 | INSERT directo de reporte/revisión/withdrawal/manifest tras preflight | SQL de test con FK activas queda bloqueado por padres, o deniega operación; documentar evidencia legacy sólo protegida por protocolo de aplicación. |
| C11 | FK externa a Entry propio entre descubrimiento y cierre de ámbito | Congelar Entry; detectar referencia o rechazar al rival por FK. Nunca ampliar mutex en orden inverso. |
| C12 | Rescheduling/confirmación y generación rival por Venue liberado | Mantener occupancy/horario canónico; batch Venue tras competición, sin falso éxito ni slot duplicado. |
| C13 | Ambient RC, RR, savepoint y PDO transaccional sin nivel Laravel | D01–D10 rechazan antes de SET/lock/mutación; trabajo del dueño externo no alterado. Reports/withdrawal conservan su soporte ambient. |
| C14 | PDO sustituido entre SET y BEGIN, desconexión antes del DELETE/INSERT | Aborto antes de mutar o rollback completo; no replay en otra conexión. |
| C15 | Deadlock InnoDB real y lock timeout 1205 real | Provocar con locks reversos controlados/tiempo configurado en test; verificar niveles cero y ausencia total de cambios. SIGNAL sólo suplemento sintético. |
| C16 | FK 1451/1452 conocida protegida frente a FK ajena | Dominio se detecta por preflight; fallo inesperado genérico y reportado. No usar errno solo como causa deportiva. |
| C17 | Fallo tras cada boundary: lock/preflight, primer DELETE hijo, DELETE raíz, primer y último INSERT, callback y commit | Restauración del conjunto completo cuando rollback es conocido; incertidumbre de commit no se etiqueta rollback. Media no se elimina antes. |
| C18 | Oficialización/reapertura y borrado/generación | Mutex compartido y prioridad oficial; todo snapshot/digest se conserva. |
| C19 | Inserción de source_* sin FK por writer operacional | Validación de pertenencia bajo mutex demostrada; probar legacy externo ya presente. No prometer bloquear SQL privilegiado arbitrario. |
| C20 | Withdrawal A sobre Entry A referido por Match de B vs E6 que borra A o B | Ambos órdenes y conexiones reales. Snapshot de retirada puede bloquear Match/Entry/Team externos; E6 los lee sin lock y aborta antes de lock ajeno/DELETE/cancelación. Registrar locks reales, estado intacto y rollback completo de una eventual víctima 1213/1205. |
| C21 | Reporte/corrección/reprogramación en Match B con Entry/Team de A vs E6 A/B | Ejercitar assertEntriesWritable y before/state que toman Entry por ID antes de detectar incoherencia. E6 no sigue locks ajenos; ningún DELETE cascada ni INSERT de reporte/revisión se confirma tras el rechazo. Observar las consultas y locks por connection ID, no simular con arrays. |
| C22 | UPDATE de payment_status vs borrado ancestral, incluida contención A aprobada | UPDATE primero: E6 espera X de la request y evalúa el commit vigente; valor con política pendiente/desconocido produce rechazo temporal sin cambios. E6 primero: UPDATE espera y, si el borrado preparatorio permitido eliminó request, termina 404 sin success falso. Sin ValueError ni clasificación deportiva; política final DE-2 pendiente. Parent X solo no satisface la prueba. |
| C23 | Category desaparece entre hint y mutex para Copa/report/withdrawal y DELETE concurrente | Publicar fase antes del lock, confirmar borrado y continuar: excepción de ausencia tipada; 404 HTTP con/sin Accept sólo en rutas existentes, según negociación vigente y SpaSessionMode de §10.2, sin override global ni API de retirada inventada. No ItemNotFound, 500 ni redirect técnico. Cubrir Liga restante/C04, sin exigir 404 con Championship presente. |

### 11.3 Reutilización de fixtures, workers y cambios de expectativas

Reutilizar `CreatesWithdrawalWriterFixtures`, `CreatesCategoryParticipantFixtures`,
factories de oficiales, `CreatesResultRevisionFixtures` y
`CreatesLeagueProvenanceFixtures`. Las últimas contienen **SQL sintético** para
genesis/manifests/observaciones; nunca se presentan como writer c3 real.
Usar report/validate/reset/withdraw reales cuando se afirma historia operacional.

Extender con cuidado:

- `OfficialResultMutationGuardTest`: precedencia oficial y seis entradas de
  contenedores; `AdminCategoryTest`, `AdminChampionshipTest` y `AdminSeasonTest`
  para permisos y presentación reales. Añadir explícitamente `AdminCompetitionApiTest`,
  `CompetitionImageTest` y `CategoryOfficialResultPersistenceTest`, como exige
  `05-testing.md` §E6, incluidas las expectativas de media y fuentes oficiales.
- `GenerateLeagueScheduleServiceTest`, `GenerateCupServiceTest`: conservar los
  casos permitidos de fixtures intactas, ámbito preciso, rollback y slots,
  además de los textos de rechazo legítimos corregidos en N-1.
  `VenueOccupancyConcurrencyTest` requiere adaptar los casos de generación y
  `VenueOccupancyRaceWorker`: actualmente envuelven el generador en una raíz
  ambiental. No son compatibles sin cambios con la raíz exclusiva E6; la
  adaptación propuesta, todavía no autorizada, se concreta en §29.7.
- `ResultRevisionRegenerationFailureTest`: convertir la expectativa primaria
  de FK técnica por revisión en rechazo E6 **anterior al primer DELETE**;
  conservar casos de FK inesperada/fault injection como defensa final.
- `CategoryEntryWithdrawalPersistenceTest` citado en §2 cambia de borrar
  evidencia a conservarla. No tocar los CHECK/FK para que el test pase.
- `CompetitiveParticipantDeletionTest/ConcurrencyTest`,
  `CompetitionWithdrawalWritersTest`, `ResultRevisionStage2Test` y
  `ResultRevisionAdministrativeHtmlTest`: compatibilidad G0.1, digest v2,
  rollback y D1/D2.
- `LeagueProvenancePersistenceTest`, `GameMatchResultRevisionPersistenceTest`
  y sus migration harnesses: acciones FK y artefactos intactos.

Workers actuales `ResultRevisionRaceWorker`, `OfficialResultRaceWorker`,
`CompetitionWithdrawalWriterRaceWorker`, `CategoryEntryWithdrawalRaceWorker`
y `VenueOccupancyRaceWorker` sirven como referencia de bootstrap/acciones.
No se pueden invocar D01–D10 dentro de un ambient de test para simular que
son raíz. Adaptar los escenarios de generación de
`CompetitionWithdrawalWriterConcurrencyTest` que hoy llaman al generador dentro
de DB::beginTransaction: comandos destructivos en procesos raíz independientes,
barrier después de su lock, otro proceso de retirada real. No suavizar contrato.

Proponer nuevos workers aislados `CompetitiveHistoryDeletionRaceWorker` y
`CompetitionDestructiveFaultWorker` (nombres aún no existentes): ejecutar los
servicios comunes y publicar connection ID, adquisición de prefijo/mutex,
preflight completo, resultado y excepción. No introducir hooks HTTP productivos
de test. Para la integración D07–D10, usar instrumentación PDO del harness y
barreras posteriores al statement real: `DB::listen` instala un listener
QueryExecuted incompatible con los prerrequisitos. No introducir excepciones
de testing en el preflight; conservar la observación de DELETE reales (§29.7).

Usar `DatabaseTruncation` + limpieza oficial en tests de raíz. En el baseline
histórico de E6-A la auditoría mencionaba cuatro archivos; el contraste encontró **cinco** con
RefreshDatabase que alcanzan D01–D10: `AdminChampionshipTest`, `AdminSeasonTest`,
`CategoryEntryWithdrawalPersistenceTest`, `AdminCompetitionApiTest` y
`CompetitionImageTest`. Migrar o separar sus casos E6 a clases sin transacción
envolvente, sin bypass de contrato. `CategoryOfficialResultPersistenceTest`
también usa RefreshDatabase, pero sus borrados actuales son SQL/modelo directo
para probar FK; sólo sus futuros casos de servicio E6 requerirán raíz real.
No convertir pruebas intencionadas de media/savepoints en excepciones que
permitan anidar comandos destructivos. No se modifica ningún test en E6-A. Conservar 256 MB del runner oficial y la limpieza de
`Tests\TestCase` de Stage 2. La intermitencia documentada del helper antiguo
«No category-first wait observed» no se resuelve añadiendo sleeps: las nuevas
carreras deben confirmar la espera real y conservar logs incluso en fallo.

## 12. Decisiones pendientes, fases y gates

P1 y P2 revisada son **APPROVED**, con registro canónico E6-A. No se requiere
reaprobar esos objetivos ni implementar la propuesta antigua que veta cualquier
calendario. Son permisos condicionados a no destruir evidencia protegida,
incluida la historia administrativa durable de §4.1.

Las siguientes alternativas son **PROPOSED / PENDING**, no políticas aprobadas.
El default recomendado se describe para decidirlo, no para implementarlo sin
aprobación de la política final. La **opción A de N-1 sí está APPROVED**, como
contención temporal separada. `DEFER_PRODUCT` identifica una rama pendiente
sólo dentro del evaluador; no es una respuesta HTTP ni permiso de borrado. La distinción de
ramas permite desarrollar E6-B independientemente, pero **no permite activar
E6-C1** antes de implementar y verificar el rechazo temporal aprobado para ese
resultado. El gate global de activación de D01–D06 está en §12.2.

| Decisión | Alternativas y default recomendado (sin aprobación) | Consecuencia visible y rama exacta bloqueada |
| --- | --- | --- |
| **DE-1**: postponed/cancelled legacy sin otra evidencia | A: rechazar/archivo preservador; B: permitir como preparatorio tras un procedimiento explícito que no invente nunca-jugado. Recomendar A para alinear la UX con la historia instrumentada, pero sigue PENDING. | A retendría la categoría aun sin resultado y requeriría salida no destructiva; B permitiría un DELETE en ese legacy. Bloquea sólo la nueva rama D01–D06 que destruiría esos matches sin revisión ni otras señales. D07–D10 ya rechazan esos estados y no se cambia ese comportamiento. Con revisión, el veto es clase 1 y no espera DE-1. |
| **DR-1**: solicitud de reprogramación submitted | A: protegerla hasta resolución auditada futura G0.4; B: permitir cancelación/resolución preservadora expresamente diseñada; C: clasificarla como preparatoria eliminable mediante decisión explícita sobre ese alcance de ADR-063. Recomendar A, **sin aprobar clase 1 provisionalmente**. | A puede impedir borrar durante tiempo indefinido porque G0.4 no existe; B necesita flujo nuevo, sin forzar resultados; C perdería la propuesta por CASCADE y requiere decisión consciente. Bloquea sólo D01–D06 cuyo permiso dependería de eliminar la submitted como única señal. La validated ya está protegida; los generadores ya rechazan ambas, independientemente de esta clasificación pendiente. |
| **DE-2**: registros de pago y desconocidos | A: considerarlos preparatorios para E6; B: proteger paid/refunded/failed, permitir pending/not_required y rechazar valor desconocido; C: retención externa/lifecycle propio con autorización separada. Recomendar B con locks de §9.6; no presumir obligación legal ni ledger inexistente. | Con B el ancestro no se podría eliminar y mostraría motivo de pago/revisión de datos, no historia deportiva. Desconocidos no se convierten a pending. Bloquea la rama nueva D03–D06 que destruiría paid/refunded/failed o desconocidos sujetos a la regla propuesta. Pending/not_required conocidos mantienen el trato preparatorio sin otra historia; no añadir un veto financiero allí. D01/D02 conserva la solicitud/pago y sólo anula la sugerencia. |
| **DM-3**: borrado puro de Liga conservando categoría | A: crear operación explícita por categoría, sin regenerar; B: borrado puro por campeonato completo; C: aceptar que sólo pueda borrarse la categoría y perder su configuración. Recomendar A con el mismo predicado de calendario intacto; ruta, UI/API y validación requieren aprobación propia. | A permitiría retirar primero la Liga sin uso y después quitar un participante por G0.1; D07 no lo permite con menos de 2 o más de 10 aprobados ni es por categoría. C obliga hoy a borrar la categoría para abandonar la Liga sin regenerarla. Bloquea sólo esta operación nueva, inexistente en D01–D15; no P1/P2 de borrado de categoría ni regeneraciones existentes. |
| **DM-2**: lifecycle final de categorías manifestadas | Archivo preservador, cancelación lógica con conservación, u otra salida explícita sin destrucción. Recomendar archivo administrativo con acceso histórico, permisos, trazabilidad y reversibilidad definidos; el contenido final sigue PENDING. Anulación requiere adenda explícita a ADR-063; no se aprueba aquí. | Sin lifecycle, el primer manifest mantiene la categoría físicamente indeleble aunque no se juegue. **HARD PREREQUISITE:** bloquea activar operacionalmente cualquier writer de manifests c3 hasta aprobación, implementación y verificación autorizadas de la salida no destructiva. No bloquea el núcleo E6 sin manifests ni la protección B1 actual. No se satisface ocultando is_public o marcando pending. |
| **DM-1**: fixtures manifestadas sin reposición | Retener manifest histórico por valor con comando de lifecycle explícito, o diferir la operación. Recomendar no introducir ese comando en el núcleo; coordinarlo con DM-2/c3 y, para Liga, DM-3. | Sólo bloquea esa nueva retirada de fixtures manifestadas y su UX; no convierte IDs por valor en FK ni permite destruir la categoría/manifest. |

### 12.1 Etapas listas y etapas bloqueadas

«Lista» describía disponibilidad en diseño de E6-A. La autorización posterior
del usuario permite **E6-B exclusivamente**, implementado en §16; C1/C2/D/E
conservan autorización y aceptación propias, sin activación por este núcleo.

| Etapa | Estado de diseño / alcance listo | Límite o dependencia |
| --- | --- | --- |
| **E6-A — documentación** | Registro P1/P2, corrección H-1/H-2/H-3, alternativas pendientes y trazabilidad. | No cerrar DE-1/DR-1/DE-2/DM-2/DM-3 por recomendación de un auditor. Revisar este documento antes de E6-B. |
| **E6-B — primitiva, lector y evaluador** | **Núcleo implementado localmente (§16), sin integración operacional.** Alcance autorizado: garantía física reutilizada de MatchParticipantTransaction, raíz exclusiva RC, lector actual, errores internos tipados, recurso ausente y evaluación ALLOW_CORE / DENY_PROTECTED / DEFER_PRODUCT; sin DDL ni activación de endpoints. | No define ninguna respuesta operacional a DEFER_PRODUCT, provisional ni definitiva. El adaptador HTTP pertenece a E6-C1 y su gate N-1. No alterar digests; validar empíricamente §9 antes de afirmar garantías. |
| **E6-C1 — D01–D06** | Diseño del núcleo P1/P2, protección cierta y **opción A APPROVED**: rechazo temporal de DEFER_PRODUCT por DE-1/DR-1/DE-2, separado de historia protegida permanente. | **Implementación y pruebas PENDING; ACTIVACIÓN BLOQUEADA hasta implementar y verificar el contrato aprobado**, §12.2/T51. No activar sólo los casos claros omitiendo la contención temporal ni conectar HTTP en E6-B. Autorización de implementación separada requerida; la aprobación de producto no la concede. |
| **E6-C2 — D07–D10** | Preflight antes del primer DELETE por revisiones/historia cierta; FK final intacta; conservar criterios y mensajes del generador, ámbito Copa y finales retenidos. | No aprobar E3 ni alterar su política amplia de regeneración parcial. Los rechazos actuales de submitted/estados no scheduled no se relajan ni se presentan como nueva aprobación de sus ramas de contenedores. |
| **E6-D — concurrencia/fallos** | Matriz C01–C23, workers raíz y compatibilidad de writers cruzados; adaptación de tests ambient sin bypass. | Ejecución futura sólo MariaDB 11.4 aislada. Resultado no demostrado por este diseño ni por SIGNAL. C08/C20/C21/C22 son condiciones de aceptación, no garantías ya acreditadas. |
| **E6-E — regresión/auditoría** | Runner oficial plano a 256 MB, regresión de UI afectada, errores reales, hashes protegidos, logs completos y auditoría de implementación. | Sólo después de implementación expresamente autorizada y resolución de fallos reales. No se ejecuta ahora. |
| **DM-3 implementación** | Sólo propuesta, fuera de las rutas actuales. | Bloqueada hasta decisión de producto y especificación de ruta/consumidores/alcance. No crear comando silenciosamente en C1/C2. |
| **c3/manifests operacional** | Fuera de E6-A y fuera del núcleo sin procedencia. | **Bloqueado por DM-2 como prerequisito duro**, además de su autorización propia, cobertura de writers e integridad/concurrencia; ninguna excepción por «calendario no jugado». |

Pueden diseñarse y validarse de forma independiente las ramas sin decisiones
pendientes y E6-B. Esto no concede un GO parcial de activación a los endpoints
E6-C1: deben implementar y verificar el contrato temporal ya aprobado antes de
activarse. Ni la aprobación de producto ni este plan de tests son evidencia de
implementación o verificación ejecutada.

### 12.2 E6-A N-1 — Gate de producto antes de activar E6-C1

**OPCIÓN A APPROVED por aprobación expresa del usuario**, registrada el
2026-11-21. Supersede el estado anterior PENDING USER APPROVAL para la respuesta
temporal de E6-C1; la decisión de producto N-1 ya no espera aprobación.
**Implementación y pruebas PENDING; E6 PROPOSED / NOT IMPLEMENTED.**

| Opción | Estado | Contrato y límite |
| --- | --- | --- |
| **A — Rechazo temporal controlado** | **APPROVED** por el usuario; implementación/pruebas PENDING | Ante DEFER_PRODUCT por DE-1 (legacy postponed/cancelled sin otra evidencia protegida), DR-1 (reprogramación submitted) o DE-2 (información de pago con política de borrado no finalizada, incluidos estados no reconocidos): rechazar provisionalmente sin borrar ni modificar registros. HTTP 409 para la respuesta administrativa JSON pertinente y conflicto/error visible Blade conforme a §10.2. No descartar evidencia histórica mientras la política siga pendiente. No exponer detalles internos ni reclasificar permanentemente como historia protegida. |
| **B — Políticas finales de los tres casos** | **PENDING**, no aprobadas por A | DE-1/DR-1/DE-2 finales siguen requiriendo decisión completa, incluidos valores desconocidos, consecuencias visibles y locks aplicables. Una aprobación futura sustituiría la contención de su ámbito mediante actualización explícita de contrato/pruebas; no se presume aquí. |

Mensaje estable del contrato documental, sin SQL, constraints,
paths ni detalles de causa: **«Los datos existentes requieren revisión
administrativa antes de eliminar este elemento»**. El adaptador E6-C1 lo
presenta como revisión administrativa pendiente, distinto de afirmar historia
protegida cierta, y nunca devuelve success para un rechazo.

**DEFER_PRODUCT es interno:** no codifica un status, redirect, mensaje, éxito,
denegación de producto ni permiso para destruir. E6-B sólo lo devuelve con el
motivo pendiente, sin decidir el tratamiento operacional ni conectarlo a HTTP
o controladores. La decisión temporal aprobada es responsabilidad de E6-C1,
sin convertir DE-1/DR-1/DE-2 en clase 1 permanente. T51 especifica su aceptación.

E6-B permanece independiente de esa aprobación, bajo su autorización técnica
propia. E6-C1 permanece bloqueado para activación incluso en entornos locales
operacionales hasta implementar y verificar A, incluida T51. **La aprobación
de producto no autoriza implementar E6-C1 ni desplegar nada.** DM-2 y DM-3
mantienen sus gates distintos; A no aprueba sus mecanismos ni c3. Las políticas
finales DE-1/DR-1/DE-2 siguen PENDING; P1/P2 permanecen APPROVED y ADR-063 intacta.

E6 no habilita E1–E5, B4 ni G0.4. La preservación de revisiones ya la exigen FK y
ADR-063; **no resuelve E3**, incluida una futura regeneración parcial que conserve
fixtures históricos. No hay backfill, reparación, purga, force-delete, ranking
nuevo ni cambio deportivo. c5 sólo integrará oficial v2 cuando exista bajo su
propia autorización.

### 12.3 Prerrequisitos remotos, sin autorización de despliegue

El gate remoto de c2/c2b sigue intacto: un migrate --force remoto ordinario no
está autorizado ni se rodea su allowlist. **Los entornos remotos actuales aún no
tienen las migraciones B2.c2 ni B2.c2b Stage 1.** E6 sólo podrá activarse allí
después del despliegue previo y validado de ambas dependencias de esquema,
mediante procedimiento remoto revisado y expresamente autorizado. La existencia
local de las tablas o de los guards no satisface ese prerrequisito.

Los datos remotos pueden contener postponed/cancelled legacy sin revisión;
**DE-1 es operacionalmente relevante antes de activar E6-C1**, aunque los
writers nuevos protejan sus cambios de estado. No presumir que esa rama sea
inalcanzable ni que permita omitir N-1. No se han inspeccionado datos remotos
en esta revisión. Rollout/activación requieren además cobertura de
binarios/writers, APP_DEBUG=false y autorización expresa; ninguna parte de
E6-A toca bases persistentes o infraestructura remota.

## 13. Verificación documental, inventario y dictamen — cierre E6-A histórico

E6-A sigue **PROPOSED / NOT IMPLEMENTED**. Se ha leído íntegramente la auditoría
original (237 líneas) y contrastado sus hallazgos con fuentes del baseline,
incluidos Collection::firstOrFail, Handler/negociación JSON, el writer de estado,
el UPDATE de pago y los locks cruzados. No se ejecutan tests, PHP, Docker ni SQL.
La matriz es un plan de aceptación, no evidencia de implementación E6.

Inventario acumulado E6-A (ocho Markdown, sin código):

- [docs/01-domain.md](01-domain.md): permisos preparatorios, políticas finales pendientes y contención temporal A aprobada.
- [docs/05-testing.md](05-testing.md): expectativas P1/P2 actuales, T51 y gates; sin reescribir resultados históricos ejecutados.
- [docs/06-roadmap.md](06-roadmap.md): dependencias y gates E6-C1/N-1 y c3/DM-2.
- [docs/07-decisions.md](07-decisions.md): registro canónico P1/P2 y opción A N-1 APPROVED, con implementación/pruebas pendientes y sin alterar el texto ADR-063.
- [docs/36-league-provenance-and-official-evidence.md](36-league-provenance-and-official-evidence.md): clasificación y gates de producto.
- [docs/38-result-revision-writers.md](38-result-revision-writers.md): introducción histórica Stage 2 frente a P1/P2 aprobadas posteriormente; evidencia ejecutada conservada.
- [docs/CURRENT_STATE.md](CURRENT_STATE.md): puntero y estados vigentes, gate N-1 y prerrequisitos remotos.
- [docs/39-competitive-history-deletion-guards.md](39-competitive-history-deletion-guards.md): propuesta corregida y correspondencia completa, incluidos N-1/N-L1–N-L4.

Esta actualización de aprobación modifica los ocho Markdown de la lista;
se conservan las demás correcciones E6-A y su evidencia histórica.

Se preservan PHP, tests, migrations/SQL c2/c2b, frontend, knowledge, digests y
configuración. Verificación de cierre: UTF-8/LF, whitespace, enlaces locales,
numeración T01–T51 y C01–C23, diff acotado a estos ocho Markdown, ningún cambio
preparado, ADR-063 y los 51 artefactos protegidos comparados con el baseline.
No convertir un cambio documental ni un resultado previo de Stage 2 en prueba
de integridad/concurrencia E6 ejecutada.

**Resultado del cierre E6-A: PASS documental.** Enlaces locales y formato
UTF-8/LF comprobados; numeración completa de 74 escenarios. Se conservan los
14 hallazgos de la auditoría original y se añade el seguimiento focal de §15.
ADR-063 conserva los mismos bytes de su sección; los 51 artefactos protegidos
permanecen idénticos a 82aeac2. Git: siete Markdown versionados modificados y
la propuesta 39 sin seguimiento, cero cambios preparados. Sin ejecución de DB.

**GO para commit documental E6-A gestionado por el usuario**, con los estados de
§14/§15 explícitos. No es autorización de implementación ni aprobación de las
políticas finales pendientes. La opción A de N-1 está APPROVED; E6-C1 continúa
bloqueado hasta implementarla y verificarla; E6-B es independiente.
Las verificaciones MariaDB futuras de §9 son condiciones de aceptación.

## 14. Correspondencia exacta con la auditoría de Claude

Estado «corregido en diseño» no afirma que el código haya cambiado. Los puntos
de producto siguen abiertos donde se indica. La fuente es el informe de §1,
incluidas sus secciones 9 (pruebas), 10 (decisiones), 11 (correcciones) y 12
(etapas). No se atribuye al auditor la aprobación de una recomendación.

| ID original | Hallazgo y corrección trazable | Estado de esta entrega |
| --- | --- | --- |
| **H-1** | §1, §8 y §12: DM-2 es HARD PREREQUISITE de activar manifests c3; registro también en decisiones, doc36, roadmap y CURRENT_STATE. Lifecycle aprobado, implementado y verificado antes del primer manifest operacional. | **Corregido en diseño**; DM-2 final PENDING y activación de manifests c3 bloqueada. No adenda/archivo implementados. |
| **H-2** | §4.1 y T40/T41/T47: scheduled↔postponed/cancelled genera admin_status_changed sin scores. RESTRICT sobre Match/Category y append-only hacen persistente esa historia aunque se vuelva a scheduled. D2 y legacy sin revisión son casos diferentes. | **Corregido en documentación**; se reconoce el límite real de P2. No se eliminan/reclasifican revisiones para sortearlo; DE-1 sigue pendiente para legacy sin evidencia. |
| **H-3** | Registro P1/P2 en doc07 y sincronización de doc01/06/36/CURRENT_STATE/39. Se actualiza el estado vigente sin reescribir la autorización histórica Stage 2 ni las protecciones de ADR-063. | **Resuelto documentalmente** antes de E6-B; ningún PHP autorizado. |
| **M-1** | §10.1: identificar ItemNotFoundException real del helper, exigir ausencia tipada como ModelNotFoundException/404 y dejarla pasar por catches de generación. §10.2/T44/T45/C23 cubren API sin Accept y writers. D01 ya tenía findOrFail. | **Diseño técnico corregido**; implementación/pruebas futuras en B/C/D. No se afirma que el baseline ya devuelva esos 404. |
| **M-2** | §9.6 y §9.7: parent X no serializa UPDATE de pago; requests FOR UPDATE antes de evaluar string crudo. Desconocidos no pasan por enum ni se normalizan. T43/C22 y adaptación de updatePaymentStatus evitan success para fila desaparecida. | **Diseño técnico corregido**; política final DE-2 PENDING. Actualización posterior: A aprueba rechazo temporal, incluidos desconocidos; implementar/verificar locks y contrato antes de activar E6-C1. |
| **M-3** | §4 y §12: submitted pasa de clase 1 afirmada a clase 3 DR-1. Validated permanece protegida; §10 de la auditoría recomienda protección provisional, pero no la aprueba. T15/T42 separan ambos estados. | **Atribución incorrecta retirada**; política final DR-1 PENDING. La posterior aprobación del usuario de A autoriza sólo la contención temporal del contrato, no la clasificación permanente ni su implementación. |
| **M-4** | D07 no borra Liga sin reposición, exige 2–10 aprobados y opera por campeonato; G0.1 impide quitar primero el participante con fixture. §6/§12 exponen DM-3 y la alternativa actual de borrar categoría, sin prometer un endpoint inexistente. T46 sólo si se aprueba. | **Hueco funcional documentado**; DM-3 PENDING. No se presenta P2 plenamente accesible para conservar categoría abandonando Liga. |
| **M-5** | §9.5 enumera snapshot de retirada, assertEntriesWritable, writer/reportes y participantes que bloquean filas ajenas. Preflight E6 externo sin locks ajenos, tras congelar padres propios y antes de cualquier sentencia destructiva/lock externo. §9.7 precisa la FK y el padre, no sólo «Category». | **Diseño acotado corregido**; prueba empírica C20/C21 y rollback de víctimas pendientes. Sin garantía universal de ausencia de deadlocks ni nuevos mutex globales. |
| **M-6** | §11 incorpora todos los casos de §9 del informe, workers existentes, tests de 05-testing.md y supresión de redundancia T37/T38. T01–T50/C01–C23. Contraste local: cinco suites RefreshDatabase alcanzan D01–D10, no sólo las cuatro mencionadas por la auditoría. | **Matriz ampliada en diseño**; ninguna prueba creada, migrada ni ejecutada. |
| **L-1** | §2: eliminado el «+» de factories,+migraciones. | **Corregido**. |
| **L-2** | §10.1/C04/C23: Liga reenumera categorías restantes si Championship vive; sólo Copa solicitada pierde Category/404. Liga sin categorías conserva validación de prerrequisito; con Championship ausente sí 404. | **Expectativa corregida**, comportamiento de espera/RC aún por verificar. |
| **L-3** | D14 limita su descripción a referencias que el guard realmente consulta. No consulta actor_source_user_id de revisiones/manifests/observaciones; conservar esas filas no retiene automáticamente la cuenta ni resuelve su identidad histórica. | **Límite documentado**, tratamiento de identidad E5 fuera de E6. No añadir retención de cuentas/FK/nombres nuevos. |
| **L-4** | §12 y C2: RESTRICT y ADR-063 ya obligan a conservar revisiones; eso no decide E3 ni autoriza regeneración parcial. | **Alcance explicitado**; E3 pendiente fuera de este bloque. |
| **L-5** | §10.2/T48: reconocer allowlist amplia preexistente del trait; exigir textos constantes/catálogo cerrado para la nueva excepción y fallback técnico para PDO, sin interpolar mensajes arbitrarios. | **Contrato de diseño corregido**, sin modificar el trait ni fingir saneamiento global implementado. |

Detalle de L-3: la revisión guarda actor_source_user_id por valor, sin FK a User
ni actor_name_snapshot. Los manifests/observaciones sí tienen su snapshot de
nombre de actor en el SQL Stage 1, pero su ID fuente tampoco es un guard vivo
de borrado de cuenta. No confundir esa evidencia con G0.1 ni prometer identidad
resoluble perpetua. La decisión de representación/retención sigue perteneciendo
a E5; no se destruye ninguna fila de evidencia por esta corrección.

**GO para validación focal de DISEÑO E6-A.** No es GO de implementación, de las
ramas de producto pendientes, de c3 ni de operaciones remotas.

## 15. Limpieza final tras la auditoría focal E6-A

Fuente de esta revisión: auditoría focal comunicada por el usuario, que confirma
H-1–H-3 y M-1–M-6 RESOLVED. No se atribuye aprobación de políticas pendientes
a esa conformidad ni se modifica la correspondencia histórica de §14.
La posterior aprobación expresa del usuario de la opción A de N-1 sustituye
su anterior estado pendiente únicamente para la contención operacional temporal.

| Hallazgo focal | Corrección y estado |
| --- | --- |
| **E6-A N-1** | **Decisión de producto APPROVED: opción A**, por instrucción expresa del usuario, §12.2 y doc07. E6-B independiente y sin HTTP; E6-C1 debe rechazar temporalmente DE-1/DR-1/DE-2 sin cambios, HTTP 409 administrativo JSON y error visible Blade. T51 verifica el mensaje estable, atomicidad y distinción frente a historia protegida permanente. **Implementación/pruebas PENDING; activación bloqueada hasta verificarlas.** Políticas finales pendientes; no autorización de implementación ni despliegue. |
| **N-L1** | Doc05 actualiza expectativas con P1/P2 aprobadas, plan vigente y T51. Introducción doc38 distingue autorización histórica Stage 2 y aprobación posterior de P1/P2. Resultados/logs ejecutados conservados. **Corregido documentalmente.** |
| **N-L2** | §10.2 y T33/T45 reconocen Accept efectivo de SpaSessionMode y conservan negociación/no-Accept/autenticación existentes fuera de ese modo. 404/409 E6 se diseñan por causa/operación; no cambio global de formato API. **Corregido en diseño.** |
| **N-L3** | §1 conserva identificador/SHA-256 del informe original y elimina la ruta absoluta personal. **Corregido.** |
| **N-L4** | §12.3 exige despliegue remoto previo validado de B2.c2 y B2.c2b Stage 1, hoy ausentes de remotos. Gate remoto conservado; legacy postponed/cancelled hace relevante DE-1 antes de C1. **Prerrequisito documentado**, sin acceso remoto. |

**E6 PROPOSED / NOT IMPLEMENTED. P1/P2 APPROVED.** DE-1, DR-1, DE-2,
DM-2 y DM-3 finales siguen PENDING. **N-1 producto APPROVED (A), implementación
y pruebas PENDING. GO documental E6-A; no GO de activación E6-C1** hasta
implementar y verificar el contrato aprobado, ni de c3, remotos o etapas posteriores.

## 16. E6-B — Núcleo interno implementado localmente

Autorización expresa posterior: **E6-B exclusivamente**, desde árbol limpio
`develop @ 409eb22f083a1e2142118d89e5e83943ccc6a78c`. Los cierres de §13/§15
son evidencia histórica de E6-A documental. Este apartado registra el núcleo
PHP y sus pruebas aisladas; **E6-C1/C2/D/E y la conformidad operacional E6 no
están implementados**. No hay nuevo guard activo, endpoint, comando operacional,
migración, writer c3 ni cambio de reglas deportivas. P1/P2 y N-1 A APPROVED;
las políticas finales DE-1/DR-1/DE-2/DM-2/DM-3 siguen PENDING. DM-2 conserva
su HARD PREREQUISITE antes de activar manifests c3; el gate remoto sigue intacto.

### 16.1 Frontera reutilizable, sin integración operacional

`CompetitionDestructiveTransaction::run` recibe un callback con
`CompetitionTransactionContext`. Dentro de él se llama una sola vez a
`CompetitiveHistoryEvidenceReader::read(context, scope)` y después al evaluador
`CompetitiveHistoryProtection::evaluate(context, evidence, scope)`. El descriptor admite
categoría, campeonato, temporada, Liga por campeonato, Copa por categoría y
finales por categoría. No acepta ampliar el mutex mediante una segunda lectura
de otro ámbito en la misma unidad. El contexto se invalida al salir y su
identidad debe estar registrada en la raíz productora: ni construir uno en una
transacción ambiental ni clonar uno válido permite eludir el contrato.

La evaluación verifica contexto raíz activo, nivel uno, identidad física PDO/ID,
identidad del registro raíz pendiente real de Laravel y su manager compartido,
identidad exacta de la evidencia registrada por el lector y el mismo descriptor
de ámbito. La raíz registra la evidencia sólo tras completar la lectura bloqueada;
la entrada interna del lector rechaza llamadas que no provengan de esa lectura.
No se publica evidencia cuando la lectura falla. Construir, clonar o deserializar
un DTO no concede permiso; otra transacción, PDO o descriptor también se rechaza.
El contexto se cierra al salir del callback de trabajo, **antes** de COMMIT o de
intentar rollback, sin esperar a finally. Reabrir una transacción desde un callback
de finalización no revive la evaluación anterior, ni aun sobre el mismo PDO.
El registro raíz pendiente también detecta un commit/begin manual Laravel que
conserve nivel/PDO/ID: no equivale a la misma transacción. Los límites manuales
siguen prohibidos (no se promete detectar raw PDO manipulado al margen de Laravel).
Volver a evaluar después del cierre falla incluso
si se conserva el DTO. Los DTO de evidencia/evaluación son diagnósticos, no
credenciales transferibles de borrado. **No autorizan un DELETE posterior**.
C1/C2 deberán mantener evaluación y futura mutación en el mismo callback raíz,
reusar los guards oficiales/de retirada con su precedencia y verificar todos
los fallos del adaptador. ALLOW_CORE sólo expresa el permiso del componente E6;
no sustituye autorización, reglas del generador ni requisitos del workflow.
No se conecta todavía ningún consumidor a esta API interna.

Se extraen únicamente captura/preparación de sesión y comprobación física a
`ReadCommittedSession`, reutilizadas por `MatchParticipantTransaction` sin
cambiar sus contratos root/ambient ni sus callers. No se refactorizan otros
writers ni los servicios oficiales protegidos. La raíz E6 es exclusiva: rechaza
transacción Laravel o PDO ambiental y niveles incompatibles **antes** de SET,
locks o mutaciones; no revierte trabajo ajeno por ese rechazo.

La unidad instala temporalmente `CompetitionDatabaseManager` en facade,
contenedor y resolver Eloquent. El default **y el nombre original de conexión**
resuelven al mismo objeto Connection clonado sobre el PDO capturado; no abre
otro socket. Esto cubre modelos precargados e hidratados dentro de la unidad,
que Eloquent asocia por nombre: un alias sólo del default dejaba una vía a la
Connection original con nivel cero y replay. La regresión mata la conexión y
usa un modelo precargado: no hay reconexión ni autocommit parcial.

El manager rechaza otros nombres, build/connectUsing y reconnect; el Connection
fijado tampoco reconecta. Se restauran exactamente manager, binding y resolver
originales en finally, sin cambiar configuración ni dejar aliases/callbacks.
La conexión fijada y el binding global `db.transactions` comparten temporalmente
`CompetitionTransactionsManager`: DB::afterCommit, Queue con after_commit,
listeners afterCommit y ResponsiveMediaLifecycle observan la misma unidad.
Se rechaza estado global previo del mismo nombre de conexión; registros de
otras conexiones se conservan intactos en el manager original y se restauran.
El hook SET sólo se ejecuta para BEGIN raíz; **se admiten transacciones anidadas
mediante savepoints dentro de la raíz E6-B**. Laravel los usa al componer
Connection::transaction y ResponsiveMediaLifecycle con la transacción del
caller; prohibirlos impediría esa compatibilidad. Los savepoints comprueban el
PDO sin cambiar aislamiento ni abrir otra raíz. Esto no admite una transacción
ambiental anterior a run(), commits manuales ni retries independientes.
La seguridad ante deadlock anidado capturado y continuación no está resuelta:
es gate obligatorio C1/C2, N-L1 de §17.4.

Con ACK se publican callbacks una sola vez, con nivel cero y PDO fuera de
transacción. Ante rollback confirmado se ejecutan compensaciones, nunca los
callbacks de éxito. Se desprenden primero los registros de rollback y se
intenta cada compensación una vez, aun si otra lanza excepción; no se repiten
en finally. Ante COMMIT incierto o rollback no confirmado se descartan registros
sin publicar éxito ni compensar una mutación posiblemente durable: se conservan
media nueva y anterior para revisión manual. No hay retries ni commit propio
adicional. El manager registra el ACK raíz al entrar en commit, que Laravel
invoca tras el retorno exitoso de PDO y antes de callbacks. Ese registro no
depende del contador posterior: un callback puede abrir otra transacción y
fallar, pero la raíz original sigue committed; sus cambios parciales nuevos se
revierten sin reclasificar como rollback el commit durable. Sus compensaciones
pendientes se ejecutan una vez; las de la raíz confirmada ya fueron desprendidas
por Laravel antes de los callbacks y no se ejecutan como rollback. La excepción de un
callback tras ACK conserva outcome committed;
se mantiene la semántica Laravel de propagación de errores en callbacks de
éxito, sin garantizar que se ejecuten los posteriores al que falla.

No se admiten builders o Connection capturados antes de entrar, conexiones físicas externas, DDL,
cambios de conexión o límites transaccionales manuales dentro del callback.
Los futuros adaptadores deben auditar esas condiciones; no hay segundo commit.
La sustitución es acotada a la unidad en el proceso/request PHP: no se acredita
soporte de requests por corutinas concurrentes sobre el mismo contenedor.
Restaurar esos bindings tampoco invalida referencias retenidas por servicios
resueltos por primera vez dentro de la unidad (N-L2), ni limpia registros
transaccionales globales obsoletos ajenos (N-L3). Sus riesgos y gates se
concretan en §17.4; se conserva la prohibición de reconectar.

Un último hook previo a BEGIN comprueba identidad física y ejecuta/acuse
`SET TRANSACTION ISOLATION LEVEL READ COMMITTED` sobre el PDO capturado, después
de los hooks existentes. No cambia el default de aislamiento de sesión. El
acuse de SET en ese PDO precede inmediatamente al BEGIN sin replay; el ID se
comprueba al entrar, en las consultas del lector y antes de commit. Se exige
MariaDB con FK/CHECK activos. `@@tx_isolation` **no** verifica el aislamiento
de la siguiente transacción: se verificó RC con dos conexiones y dos lecturas
consistentes que observan un commit intermedio; el default de sesión sigue RR.

### 16.2 Contrato del lector y del evaluador

El lector usa Query Builder sobre la conexión de la unidad, con columnas
mínimas y sin relaciones Eloquent, payloads JSON históricos ni nombres de
participantes. Valida tablas/columnas requeridas aun en ámbitos vacíos; una
ausencia de esquema es fallo técnico, nunca ausencia de evidencia. Usa las FK
y claves protegidas ya existentes, sin repararlas ni sustituir su DDL.

Cobertura: señales deportivas vivas, incluidos cero/un solo score/ganador/actores;
reportes; revisiones de cualquier evento, reset y sólo estado; oficiales vigentes
e históricos y las tres proyecciones; entradas withdrawn, retiradas, causas y
observaciones; manifests y genesis; requests validated/submitted; solicitudes
de inscripción de campeonato y `payment_status` crudo, incluidos desconocidos;
registros, equipos, miembros, rondas y fixtures preparatorios.

La evidencia interna guarda IDs estructurales, C/H/S por entidad inspeccionada,
conjuntos afectados y conteos por razón cerrada. No devuelve modelos, scores,
usuarios, comentarios, motivos, nombres, payloads ni digests históricos. Los
digests necesarios para bloquear claves FK compuestas no se copian al resultado.
Los registros de inscripción de campeonato tienen categoría nula en su linaje:
su padre es Championship, no su sugerencia nullable. SET NULL esperado de equipos
y sugerencias se enumera aparte. En categoría raíz, Championship/Season son
coordenadas actuales observadas, **no ancestros bloqueados**; no sirven para
modificar ancestros ni prometen congelar una reasignación de temporada. Los
ámbitos Championship/Season sí mantienen su prefijo bloqueado completo.

La precedencia es **DENY_PROTECTED > DEFER_PRODUCT > ALLOW_CORE**. En un ancestro
mixto se conservan ambos conjuntos de razones, sin permitir bajas parciales ni
convertir una política pendiente en permiso. Integridad incoherente lanza
`CompetitionScopeIntegrityException` y no constituye un cuarto resultado del
evaluador. La ausencia del ID raíz solicitado lanza ModelNotFoundException del
modelo/ID concreto; no se captura globalmente ItemNotFoundException ni se
modifican renderers. Las excepciones técnicas conservan su causa interna.

DE-1 sólo se añade al partido legacy sin evidencia protegida propia; un reporte,
revisión, reprogramación validated o causa del mismo partido no se etiqueta
además como caso legacy irresuelto. Una señal de otro partido sí conserva su
razón pendiente en un ámbito mixto. No se infiere esa relación por categoría.

Un manifest protege su contenedor aunque no haya fixtures. En reemplazo se
conserva la procedencia y sólo se evalúan R/M afectados: una revisión retenida
en semifinal no bloquea por sí misma reemplazar una final intacta. Contar manifests
retenidos **no atribuye a ningún partido una generación** ni habilita un writer
sin instrumentación; el workflow de §8/c3 permanece independiente y bloqueado
por sus dependencias. No se canonicalizan ni reparan cadenas para detectar su
presencia: incluso una revisión sintética/incoherente impide conceder permiso.

DEFER_PRODUCT sigue interno. N-1 A no está conectado a HTTP/Blade: corresponde
al futuro C1 implementar su rechazo temporal 409/feedback y T51, sin clasificar
permanentemente DE-1/DR-1/DE-2 como historia protegida.

### 16.3 Locks actuales, referencias externas y hallazgos empíricos

Prefijos: Category X; Championship X → categorías ID ascendente; Season X →
campeonatos ID ascendente → categorías globalmente por ID. Liga usa prefijo
Championship; Copa/finales, hint actual → Championship X → Category X y
revalidación. Se consultan oficiales y después rondas/partidos/entradas/equipos/
miembros/evidencia propia. Dentro de cada consulta `FORCE INDEX(PRIMARY)` con
`id IN (...)`, la adquisición sigue el recorrido del índice PRIMARY; no el
ORDER BY del resultado. Por tanto no se garantiza adquisición de oficiales
vigentes antes del histórico ni de Liga antes de Copa. Los ORDER BY expresan
orden de resultados, no control de locks físicos. El mutex Category X acota
la concurrencia de writers adheridos; no sustituye probar los interleavings.
No hay locks shared de Championship ni nuevos locks globales, Player/User o Venue.

Bajo los padres bloqueados se enumeran IDs con lectura RC actual; después se
bloquean esas PK explícitas con PRIMARY, revalidando la pertenencia. Un WHERE
por categoría con ORDER BY no basta: el optimizador puede elegir un escaneo y
esperar por una fila ajena. Una prueba mantiene Entry externo X y demuestra
rechazo de pertenencia sin esperar por él. Las comprobaciones externas leen
actual en RC **sin** FOR UPDATE ni expansión tardía de categorías.

También se observó que un X sólo sobre PRIMARY de genesis no bloqueaba una
referencia por su UNIQUE compuesto. Se añaden búsquedas puntuales FOR UPDATE
sobre las claves referenciadas de genesis, identidad/predecesor de manifest,
predecesor de revisión y causa por partido. Se usan las tuplas completas, sin
escanear un índice secundario por una columna no inicial. No se modifica ninguna
clave ni constraint. El test de genesis fuerza manualmente su índice referenciado:
demuestra la barrera InnoDB de esa clave, no ejercita referenceIndexes del lector.

Las pruebas registran los dos CONNECTION_ID y requieren una fila real en
INNODB_LOCK_WAITS, enlazada a INNODB_TRX de solicitante y bloqueador. La espera
se sincroniza con señales de archivo atómicas y observación del motor; el
intervalo de polling permite refrescar la caché I_S y no se usa como prueba de
adquisición. Se guardan diagnósticos filtrados cuando falta la observación.

Propiedad del motor demostrada en MariaDB 11.4 aislada, reteniendo padres X
**manualmente en la mayoría de las pruebas**: se impide alta/referencia FK nueva de
Category/Championship/Round/Match/lado/Report/Reschedule/Withdrawal/causa y
procedencia/revisiones; INSERT reales de reportes, revisiones, rondas y retiradas.
Esto no prueba que cada lock sea adquirido por el lector real. Con el **lector
real** se ha demostrado UPDATE de pagos serializado por la request en ambos
órdenes; un reporte confirmado mientras el evaluador espera Category se observa
como protegido; desaparición
de Category durante espera se normaliza a recurso ausente. Los workers y sus
directorios temporales se retiran en tearDown; su archivo de soporte permanece
como fixture de test, sin entrada operacional.

Cobertura directa de las barreras (no sustituirla por una afirmación genérica):

| Padre/clave retenida | Referencia rival observada en los tests nuevos |
| --- | --- |
| Season PRIMARY X | UPDATE championship.season_id. |
| Championship PRIMARY X | UPDATE category.championship_id. |
| Category PRIMARY X | UPDATE round.category_id, manifest/revision/observation.category_id; INSERT Round. |
| Round PRIMARY X | UPDATE match.round_id. |
| Match PRIMARY X | UPDATE report/reschedule/revision.game_match_id; INSERT Report/Revision. |
| Entry PRIMARY X | UPDATE match.home_entry_id, withdrawal.category_entry_id; INSERT Withdrawal. |
| Withdrawal PRIMARY X | UPDATE causal.withdrawal_id y observation.withdrawal_id. |
| Genesis UNIQUE referenciada X | UPDATE manifest.genesis_id/category/digest; PRIMARY sola no bastó en el control observado. |
| Request PRIMARY X | UPDATE payment_status, ambos órdenes frente al lector. |

Separación de evidencia (L-4):

| Nivel de acreditación | Alcance |
| --- | --- |
| MariaDB real, conexión/lector real | RC, rechazo ambient, pagos en ambos órdenes, reporte durante espera Category, categoría desaparecida y referencia externa rechazada sin esperar Entry ajeno. Deadlock/timeout/KILL reales en transacciones sintéticas; callbacks Laravel/media reales en §17. |
| MariaDB real, padre bloqueado por el test | Barreras FK de la tabla anterior, salvo la request con lector real; UNIQUE genesis forzado manualmente. No acredita todas las consultas del lector. |
| Estructura de código, sin interleaving directo demostrado | Cada referenceIndexes, deriva del hint Copa/finales y reasignación Season del lector. SET inmediatamente anterior a BEGIN está respaldado por el hook, no por trazado servidor de cada sentencia. Pérdida real de red durante COMMIT no probada: sólo ACK inyectado. |
| Futuras C1/C2/D | DELETE/CASCADE/SET NULL reales, callbacks de borrado real, writers cruzados completos, ocupación y T51. No acreditados por evaluaciones sintéticas. |

No se ensayó individualmente la espera sobre cada FK/índice de §9.7: altas de
Entry/Team/member, away/winner/previous_winner, manifest como padre de revisión u
observación, sucesores de manifest/revisión y causa por match tienen claves
puntuales bloqueadas o padres/mutex comunes, pero sus interleavings específicos
siguen **sin demostración directa nueva**. Los harness de esquema sí verifican
sus constraints reales y la suite existente ejercita writers coherentes; eso
no equivale a probar cada espera de E6. Antes de activar sus integraciones se
completará la cobertura necesaria en D/c3, sin invocar este núcleo como prueba
universal de esos casos.

Esto **no acredita E6-D completo**: quedan carreras de DELETE/reemplazo real y
sus locks implícitos CASCADE/SET NULL, duplicidad de borrados administradores,
writers cruzados completos report/withdrawal frente a DELETE, ocupación de
pistas, limpieza de media, y reasignación de temporada frente al borrado real.
Las referencias oficiales por valor no tienen barrera FK frente a SQL privilegiado;
se exige la adhesión de sus writers al mutex y a la pertenencia de fuentes.
No se promete inmunidad universal a deadlocks, ni integridad frente a DDL/SQL
privilegiado que quite restricciones o altere evidencia fuera del protocolo.

### 16.4 Fallos, commit y fronteras pendientes

Pruebas de fallo: excepción de operación, FK inesperada, SIGNAL 1213/1205,
deadlock **InnoDB real** de dos workers/conexiones y timeout **real** contra X
retenido. Se comprueba rollback de los cambios sintéticos anteriores, una única
invocación y ausencia de reintentos. SIGNAL es inyección, no prueba de deadlock.
KILL CONNECTION antes de BEGIN y durante la unidad no reconecta ni reejecuta.

`CompetitionTransactionFailureException` conserva causa, errno cuando existe y
outcome interno: `rolled_back`, `rollback_unconfirmed`, `commit_uncertain` o
`committed` cuando Laravel ya recibió ACK y el fallo es posterior. No son
respuestas HTTP. Una pérdida de ACK inyectada tras commit durable conserva
`commit_uncertain`; no revierte ni reintenta una unidad posiblemente confirmada.
El error de callback después de ACK se diferencia de rollback. Ninguna
operación destructiva de media se ha conectado a esta raíz en E6-B. La
compatibilidad con ResponsiveMediaLifecycle sí se ejercita mediante mutaciones
sintéticas de perfil y Storage fake (§17), sin cambiar sus callers operacionales.

C1/C2 requieren autorización e integración futuras, auditoría de conexiones y
guards originales, tests de adaptadores y errores reales. C1 debe implementar A
y T51 antes de activar borrados; C2 debe integrar preflight antes del primer
DELETE sin cambiar reglas de los generadores ni decidir E3. D/E completarán
concurrencia/regresión y auditoría operacional. Las políticas finales y DM-2/DM-3
continúan pendientes. No hay despliegue, migración remota, c3, backfill, purga,
archivo, reparación, cambios a v1/digest v2/revisiones ni ranking.

### 16.5 Verificación e inventario E6-B

Inventario acumulado tras endurecimiento: **24 archivos** (14 de aplicación,
6 de pruebas y 4 Markdown).
Sólo se modifica un PHP preexistente, MatchParticipantTransaction; los demás
PHP son nuevos. No se modifican controllers, generadores, modelos ni artefactos
protegidos.

- [backend/app/Exceptions/CompetitionScopeIntegrityException.php](../backend/app/Exceptions/CompetitionScopeIntegrityException.php)
- [backend/app/Exceptions/CompetitionTransactionFailureException.php](../backend/app/Exceptions/CompetitionTransactionFailureException.php)
- [backend/app/Services/CompetitionHistory/CompetitionDatabaseManager.php](../backend/app/Services/CompetitionHistory/CompetitionDatabaseManager.php)
- [backend/app/Services/CompetitionHistory/CompetitionDestructionScope.php](../backend/app/Services/CompetitionHistory/CompetitionDestructionScope.php)
- [backend/app/Services/CompetitionHistory/CompetitionDestructiveTransaction.php](../backend/app/Services/CompetitionHistory/CompetitionDestructiveTransaction.php)
- [backend/app/Services/CompetitionHistory/CompetitionTransactionContext.php](../backend/app/Services/CompetitionHistory/CompetitionTransactionContext.php)
- [backend/app/Services/CompetitionHistory/CompetitiveHistoryEvaluation.php](../backend/app/Services/CompetitionHistory/CompetitiveHistoryEvaluation.php)
- [backend/app/Services/CompetitionHistory/CompetitiveHistoryEvidence.php](../backend/app/Services/CompetitionHistory/CompetitiveHistoryEvidence.php)
- [backend/app/Services/CompetitionHistory/CompetitiveHistoryEvidenceReader.php](../backend/app/Services/CompetitionHistory/CompetitiveHistoryEvidenceReader.php)
- [backend/app/Services/CompetitionHistory/CompetitiveHistoryOutcome.php](../backend/app/Services/CompetitionHistory/CompetitiveHistoryOutcome.php)
- [backend/app/Services/CompetitionHistory/CompetitiveHistoryProtection.php](../backend/app/Services/CompetitionHistory/CompetitiveHistoryProtection.php)
- [backend/app/Services/MatchParticipantTransaction.php](../backend/app/Services/MatchParticipantTransaction.php)
- [backend/app/Services/Transactions/ReadCommittedSession.php](../backend/app/Services/Transactions/ReadCommittedSession.php)
- [backend/tests/Feature/CompetitionTransactionTest.php](../backend/tests/Feature/CompetitionTransactionTest.php)
- [backend/tests/Feature/CompetitiveHistoryConcurrencyTest.php](../backend/tests/Feature/CompetitiveHistoryConcurrencyTest.php)
- [backend/tests/Feature/CompetitiveHistoryEvidenceTest.php](../backend/tests/Feature/CompetitiveHistoryEvidenceTest.php)
- [backend/tests/Support/CompetitionHistoryWorker.php](../backend/tests/Support/CompetitionHistoryWorker.php)
- [backend/app/Services/CompetitionHistory/CompetitionTransactionsManager.php](../backend/app/Services/CompetitionHistory/CompetitionTransactionsManager.php)
- [backend/tests/Feature/CompetitionAfterCommitTest.php](../backend/tests/Feature/CompetitionAfterCommitTest.php)
- [backend/tests/Feature/CompetitiveHistoryEvaluationLifetimeTest.php](../backend/tests/Feature/CompetitiveHistoryEvaluationLifetimeTest.php)
- [docs/05-testing.md](05-testing.md)
- [docs/06-roadmap.md](06-roadmap.md)
- [docs/39-competitive-history-deletion-guards.md](39-competitive-history-deletion-guards.md)
- [docs/CURRENT_STATE.md](CURRENT_STATE.md)

Evidencia histórica **anterior al endurecimiento M-1/M-2** (resultados actuales
en §17): foco ampliado **208 tests / 1.358 aserciones, 38,88 s, exit 0**:
cuatro suites E6-B, ResultRevisionStage2Test y LeagueProvenanceMigrationTest.
Incluye la propiedad exclusiva del contexto, construcción/clonado rechazados
y modelo precargado sin replay. Comando y salida íntegros:
`/tmp/galotxas-e6-b-final-focused.command`,
`/tmp/galotxas-e6-b-final-focused.log` y `.exit`.

**Suite completa final: 3.491 tests / 28.187 aserciones, 272,01 s, exit 0**.
Comando plano: `bash backend/scripts/run-tests.sh`, sin argumentos ni bootstrap
diagnóstico, con el php.ini original de **256 MB**. Registros:
`/tmp/galotxas-e6-b-final-full-256.command`,
`/tmp/galotxas-e6-b-final-full-256.log`, `.exit` y `.timing`.
MariaDB real: **11.4.10** sobre tmpfs aislado. El runner y los cinco archivos
asociados de bootstrap/configuración/Compose coinciden con 409eb22.

No se ocultan ejecuciones anteriores: dos suites intermedias pasaron
3.487 / 28.165 y 3.488 / 28.173; logs `galotxas-e6-b-full-256.log` y
`galotxas-e6-b-full-acceptance-256.log` en `/tmp`. Una tercera dio exit 1,
2 fallos / 3.488 PASS, antes del sellado final del contexto:
`/tmp/galotxas-e6-b-resolver-full-256.log`. Ambos fallos fueron del harness
**sin modificar** LeagueProvenanceMigrationTest: preflight encontró el lock
consultivo B2.c2 ocupado en el caso de recuperación manual y una medición MDL
fue 14,33 s frente al umbral <8 s. No se ha establecido su causalidad ni se
atribuyen automáticamente al baseline o a E6-B. El harness pasó después en el
foco ampliado y la suite final; no se alteraron su código, umbrales, DDL ni
ejecutor. Se conserva esta observación como condición de auditoría/seguimiento,
separada de la intermitencia histórica del observador Stage 2.

Pint `--test`, PHP syntax (18 archivos), enlaces locales nuevos, UTF-8/LF y
`git diff --check`: **PASS**. Logs de calidad:
`/tmp/galotxas-e6-b-pint-check.log` y `/tmp/galotxas-e6-b-php-lint.log`.
Los **51 artefactos protegidos y ADR-062/063 permanecen idénticos a 409eb22**;
no cambian fuente oficial v1, digest de retirada v2, digests de revisión,
rankings ni reglas. Manifiesto de hashes/inventario/resultados:
`/tmp/galotxas-e6-b-verification.json`. Los procesos y directorios de workers
se limpian y el stack test se elimina al terminar el runner.

**GO WITH CONDITIONS para auditoría independiente de implementación E6-B**:
revisar/seguir las dos observaciones del harness conservadas, sin presentarlas
como una reparación ya demostrada. Núcleo E6-B verificado localmente, sin
operación Git de escritura ni activación. E6-C1/C2/D/E permanecen pendientes;
E6 no se declara plenamente implementada. Producto N-1 A aprobado, integración
HTTP/Blade y T51 pendientes de C1; finales DE-1/DR-1/DE-2/DM-2/DM-3 PENDING.

## 17. Endurecimiento focal E6-B — auditoría de implementación

Referencia íntegra: `galotxas_E6B_auditoria_independiente_implementacion_20261121.md`,
SHA-256 `89bd1e21012e24d8219e9cd0ac11d37ff123cacf3572cc4ca8794381ad381931`.
Autorización limitada a M-1/M-2 y correcciones documentales L-1/L-4. No se
integran guards, controllers, generadores ni políticas pendientes. Los resultados
anteriores de §16.5 se conservan como evidencia histórica, sin sustituir la
verificación posterior de este endurecimiento.

### 17.1 Correspondencia de hallazgos y contrato corregido

| Hallazgo | Resolución o límite |
| --- | --- |
| **M-1 RESOLVED** | Gestor temporal compartido por Connection y `db.transactions`, restaurando el original y sus registros ajenos. Tests reales de Laravel DB::afterCommit, Queue sync con after_commit y listener ShouldHandleEventsAfterCommit, resueltos antes de entrar. Ninguno se ejecuta dentro de la unidad ni en rollback/COMMIT incierto. Commit confirmado: una llamada por callback con nivel cero y PDO sin transacción. Media usa su lifecycle real y storage fake: elimina antigua sólo tras ACK, compensa nueva una vez tras rollback y conserva ambas ante ACK incierto. Fallo tras registrar callbacks y observador de rollback que lanza excepción también cubiertos. Se registra ACK antes de callbacks: si uno abre otra transacción y falla, se revierten y compensan una vez sólo sus cambios nuevos y el resultado raíz sigue committed. No hay replay. |
| **M-2 RESOLVED** | Evaluación sólo con contexto raíz vivo y evidencia exacta registrada tras lectura bloqueada del mismo ámbito. Rechazo después de commit/rollback, en otra unidad aun con el mismo PDO, otro PDO, DTO fabricado/clonado/deserializado y descriptor distinto. Cierre antes de commit/rollback y verificación del registro raíz pendiente impiden revivir la evidencia desde callbacks que abren otra transacción en el mismo PDO o reemplazando el registro Laravel. La entrada interna del lector no permite emitir evidencia desde fuera de su lectura registrada. Lectura fallida no habilita una evaluación ficticia. No hay token transferible ni helper de test privilegiado. |
| **L-1 corregido documentalmente** | §16.3 distingue prefijos/mutex de recorrido PRIMARY físico. ORDER BY no controla adquisición FOR UPDATE con FORCE PRIMARY/IN; no se afirma orden físico oficial-vigente/histórico ni Liga/Copa. Las consultas de locks no se modifican en esta remediación. |
| **L-2 documentado, sin ampliar código** | Antes de BEGIN puede aparecer rollback_unconfirmed aunque no se iniciara la unidad; un 1205 ya revertido por un futuro caller ambient también puede conservar etiqueta conservadora. C1/C2 deben propagar el fallo fatal, sin capturarlo y seguir escribiendo: el assert final no impide autocommit de un caller que ignore el error. No se afirma un rollback confirmado cuando no se conoce. |
| **L-3 documentado, pendiente defensivo** | Los oficiales propios se bloquean por PK sin revalidar después category_id como hace rows(). Ningún writer vigente reparenta esos oficiales; una integración futura debe revisar esa premisa antes de permitir nuevos writers. No se cambia ese camino aquí. |
| **L-4 corregido documentalmente** | §16.3 separa pruebas reales con lector, propiedades InnoDB con padre manual y garantías sólo estructurales. Faltan interleavings del lector para deriva de hint Copa/finales y reasignación de temporada; son gates antes de C1/C2. La pérdida de ACK es inyectada, no pérdida de red real durante COMMIT. |
| **L-5 documentado, gate operativo** | Se exige driver Laravel mariadb; DB_CONNECTION=mysql falla cerrado aunque el servidor sea MariaDB. Verificar configuración real antes de activación remota, además de dependencias de esquema/gate remoto vigentes. No se inspeccionan remotos. |
| **L-6 documentado, gate de integración** | Manager/Connection/Builder capturados antes de run() conservan la conexión/reconnector original. No están admitidos; auditar cada caller C1/C2. Resolver facade/Eloquent dentro de la unidad no reescribe referencias PHP ya capturadas. |
| **NIT corregido** | Se elimina sólo la línea vacía duplicada del roadmap. |

La precedencia permanece **DENY_PROTECTED > DEFER_PRODUCT > ALLOW_CORE**,
con razones protegidas e irresueltas preservadas. El resultado es diagnóstico;
no habilita borrado posterior a la transacción. El consumidor futuro debe evaluar
y actuar dentro del mismo callback y antes de alterar su evidencia. DEFER_PRODUCT
no produce HTTP ni aprobación en B; N-1 A sólo se implementará/probará en C1.

### 17.2 Inventario de la remediación

Respecto del árbol E6-B auditado (no del baseline Git):

- Modificados: CompetitionDestructiveTransaction, CompetitionTransactionContext,
  CompetitiveHistoryEvidenceReader y CompetitiveHistoryProtection en
  `backend/app/Services/CompetitionHistory/`;
  `backend/tests/Feature/CompetitiveHistoryEvidenceTest.php`,
  `backend/tests/Support/CompetitionHistoryWorker.php`,
  `docs/05-testing.md`, `docs/06-roadmap.md`, este documento y `docs/CURRENT_STATE.md`.
- Nuevos: `backend/app/Services/CompetitionHistory/CompetitionTransactionsManager.php`,
  `backend/tests/Feature/CompetitionAfterCommitTest.php` y
  `backend/tests/Feature/CompetitiveHistoryEvaluationLifetimeTest.php`.
- Retirado del árbol aún sin commit:
  `backend/tests/Unit/CompetitionHistory/CompetitiveHistoryProtectionTest.php`.
  Sus DTO fabricados ya no representan un contrato válido; las clasificaciones
  y precedencia se prueban contra evidencia leída dentro de transacciones reales.

Inventario acumulado frente a 409eb22: **24 archivos**, listado exacto en §16.5.
MatchParticipantTransaction y ReadCommittedSession no cambian respecto de la
implementación E6-B auditada; la extracción previa permanece. Sin cambios a
controllers, generadores, schema, ADR-062/063, contratos históricos o ranking.

### 17.3 Evidencia de ejecución y condiciones futuras

Primer foco posterior a la corrección (anterior al sellado de contexto/ACK):
**229 tests / 2.516 aserciones, 42,99 s, exit 0**,
con E6-B, ResultRevisionStage2Test, ResponsiveMediaTransactionTest y
LeagueProvenanceMigrationTest. Log, comando y exit íntegros:
`/tmp/galotxas-e6-b-hardening-focused-2.log`, `.command` y `.exit`.
Primera suite completa posterior: 1 fallo / 3.498 PASS / 28.349 aserciones,
263,51 s, exit 1, sólo barrera MDL no alcanzada del harness sin modificar.
Causa no determinada; log íntegro `galotxas-e6-b-hardening-full-256.log` en
`/tmp`, junto a `.command`/`.exit`/`.timing`. Repetición completa y seguimiento
en testing; no confundir este síntoma con los anteriores.
Segunda candidata completa sin cambios: 1 fallo / 3.498 PASS / 28.356 aserciones,
263,73 s, exit 1. Pasó el harness de procedencia; falló sólo la comparación de
updated_at (12:34:09 → 12:34:10) del test de migración de imagen, que guarda
atributos antes de un update posterior. No se modifica ese test fuera de alcance.
Log `galotxas-e6-b-hardening-full-final-256.log` en `/tmp`, con comando/exit/timing;
el nombre final no denota un resultado verde. Ver el último resultado en testing.
Tercera candidata, aún anterior al sellado final de la vida del contexto:
1 fallo / 3.498 PASS / 28.352 aserciones, 280,39 s, exit 1, sólo elapsed MDL
14,6747 s frente a <8 s del mismo harness protegido. Log
`galotxas-e6-b-hardening-full-acceptance-256.log` en `/tmp`, con comando/exit/timing.
No se asume demostrada la causa de reloj propuesta en la auditoría. Estos tres
resultados no son una validación completa verde y se conservan sin ocultarlos.
La primera ejecución focal de desarrollo dio 5 fallos / 170 PASS / 1.621 aserciones,
exit 2: el hook SET raíz se ejecutaba también antes del savepoint de media.
Se corrigió sin bypass de tests; se conserva
`/tmp/galotxas-e6-b-hardening-focused-1.log`, `.command` y `.exit`.

Los tests de concurrencia conservan workers independientes y esperas observadas
por CONNECTION_ID en INNODB_LOCK_WAITS, no elapsed/sleep como prueba. Las pruebas
nuevas de callbacks usan clases Laravel reales, cola sync sin efectos externos,
Storage fake y transacciones sintéticas. ACK perdido se simula con COMMIT durable
en el hook committing seguido de excepción; no prueba pérdida de red real.
Sellado de contexto: foco 232 / 2.537, 42,16 s, exit 0 y suite completa
3.502 / 28.379, 263,35 s, exit 0 a 256 MB. Logs
`galotxas-e6-b-hardening-sealed-focused` y `galotxas-e6-b-hardening-sealed-full-256`
en `/tmp`, con `.command`/`.log`/`.exit` (y `.timing` de la suite). Esa ejecución
acabó y el runner retiró su stack antes del intento de detener el contenedor;
no fue abortada. Falta en esos resultados la aserción adicional del ACK cuando
un callback abre otra transacción y falla. Evidencia final de ese código,
calidad e integridad: registro posterior en
[testing](05-testing.md#g03-e6-b--endurecimiento-m-1m-2).

Foco del registro ACK, anterior a comprobar también la compensación del
trabajo nuevo del callback: **233 / 2.546, 42,44 s, exit 0**, 256 MB;
24 esperas verificadas. Evidencia `/tmp/galotxas-e6-b-hardening-ack-focused.command`,
`.log` y `.exit`. La suite plana posterior y sus resultados íntegros constan en
el apartado de testing enlazado, sin reutilizar el PASS del código anterior.

Código final con compensación del trabajo nuevo del callback:
**foco 233 / 2.547, 42,65 s, exit 0; backend 3.503 / 28.389, 266,26 s, exit 0**.
Runner oficial plano **256 MB**, MariaDB **11.4.10**; 24 esperas E6 verificadas
por IDs. Comando completo: `bash backend/scripts/run-tests.sh`. Logs finales
`/tmp/galotxas-e6-b-hardening-verified-focused.command`/`.log`/`.exit` y
`/tmp/galotxas-e6-b-hardening-verified-full-256.command`/`.log`/`.exit`/`.timing`.
Calidad, integridad y hashes reproducibles:
`/tmp/galotxas-e6-b-hardening-verification.json`, generado exclusivamente por
`galotxas-e6-b-hardening-verify.py` en `/tmp`. Los 51 artefactos protegidos y
ADR-062/063 siguen idénticos a 409eb22. Stack/worker temporal retirado.

**GO WITH CONDITIONS para auditoría diferencial final E6-B**, condicionado a
contrastar los resultados registrados y manteniendo los LOW/gates expresos.
No GO de activación E6-C1/C2/D/E, ni conformidad E6 operacional. P1/P2 y N-1 A
APPROVED; finales DE-1/DR-1/DE-2/DM-2/DM-3 PENDING. DM-2 conserva HARD PREREQUISITE
para c3. No Git de escritura, despliegue ni operaciones remotas.

### 17.4 Cierre documental de la auditoría diferencial final E6-B

Estado histórico del commit E6-B. El seguimiento posterior autorizado sólo de
C1.0 se encuentra en §18; no activa C1/C2 ni reescribe esta auditoría.

Según el dictamen final de Claude comunicado por el usuario: **GO WITH CONDITIONS;
M-1 RESOLVED, M-2 RESOLVED; sin nuevos BLOCKER, HIGH ni MEDIUM**. No se requieren
más correcciones de código E6-B antes del commit. Este cierre atiende únicamente
las condiciones documentales; E6-B está **implementado localmente y auditado
independientemente**, sin integración destructiva. Los resultados y logs de
§17.3 se conservan; no se ejecutan ni modifican pruebas en este cierre.

| Observación final | Contrato y riesgo restante | Gate obligatorio antes de activar C1/C2 |
| --- | --- | --- |
| **N-L1 — transacciones anidadas** | Los savepoints están soportados y son necesarios para componer Laravel y el lifecycle de media dentro de la raíz. No constituyen otra raíz ni autorizan replay. Un deadlock en una transacción anidada puede abortar la transacción física; si el caller captura la excepción y sigue ejecutando, la operación lógica exterior puede perder su atomicidad. Un assert al final no garantiza deshacer escrituras posteriores que ya hayan ocurrido fuera de la transacción esperada. **Este riesgo no está resuelto.** | Establecer y probar el comportamiento fail-closed del conjunto caller/servicios anidados: propagar el fallo que invalida la unidad e impedir continuar SQL destructivo, modificaciones parciales o success. Incluir deadlock anidado real y caminos donde la excepción se captura, además del caso propagado. Sin esa verificación no activar ninguna operación destructiva C1/C2. No se implementa aquí esa integración. |
| **N-L2 — referencias creadas dentro de la unidad** | Servicios resueltos por primera vez dentro de la unidad pueden retener su Connection temporal: por ejemplo QueueManager a través de sus drivers y otros servicios Laravel conscientes de la conexión. Al cerrar se restaura el resolver, pero las referencias PHP ya guardadas no se reescriben. La Connection temporal se desconecta y su reconnector permanece prohibido; su reutilización puede fallar en un proceso PHP de larga duración. Es un riesgo distinto del L-6 sobre referencias capturadas antes de entrar. | Auditar resolución, cachés y reutilización de servicios, establecer un ciclo de vida seguro y probar varias unidades y trabajo posterior en el mismo proceso, incluyendo primera resolución dentro de la unidad. Los tests actuales de Queue sync/listener resueltos antes de entrar no acreditan este caso. No activar C1/C2 sin verificarlo; no habilitar reconexión como solución. |
| **N-L3 — registros globales obsoletos** | Un fallo ajeno puede dejar registros pendientes/committed en el gestor global para el mismo nombre de conexión. Aunque no quede una transacción física activa, el rechazo inicial puede impedir unidades E6 posteriores en un proceso persistente. Es un riesgo de **disponibilidad fail-closed**, no permiso de borrado ni una clasificación de evidencia protegida. | Verificar en la integración la detección, diagnóstico y lifecycle del proceso ante ese estado, sin mutación ni success. No se implementa recuperación automática, limpieza silenciosa de registros ni bypass; cualquier recuperación operacional requiere diagnóstico y manejo explícito fuera de la operación rechazada. |

N-L1/N-L2 son gates de implementación/pruebas de C1/C2, **no correcciones ya
resueltas por este cierre documental**. N-L3 queda registrado como límite de
disponibilidad con rechazo seguro y verificación de lifecycle pendiente. Se
mantienen L-2 (etiquetas conservadoras y propagación de fallos fatales), L-3
(premisa/revalidación de pertenencia de oficiales), L-5 (driver mariadb) y L-6
(referencias anteriores a run()) como gates posteriores donde corresponda.
L-4 conserva la cobertura pendiente del lector para hint Copa/finales y
reasignación Season. Ninguno se elimina por cerrar M-1/M-2.

**Alcance de la evidencia:** las pruebas MariaDB reales de §16.3/§17.3 demuestran
los interleavings allí enumerados, incluyendo las propiedades FK con padre
retenido manualmente donde se indica. SIGNAL 1213/1205 y ACK perdido son
inyecciones controladas; **no se ha probado pérdida real de red durante COMMIT**.
La inspección estática acredita estructura/orden del código, no todos sus
interleavings. Las garantías de DELETE/reemplazo, CASCADE/SET NULL, writers
cruzados, N-L1/N-L2 y T51 requieren la integración destructiva y sus pruebas
futuras; no se atribuyen a los tests sintéticos actuales.

**Deuda de pruebas, separada por causa y certeza:**

| Categoría | Estado/evidencia conservada | Seguimiento recomendado, sin modificarlo aquí |
| --- | --- | --- |
| Defecto original de savepoints | Defecto de implementación identificado y **corregido**: el hook SET raíz se ejecutaba también antes del savepoint de media. Foco inicial con 5 fallos y posteriores PASS en §17.3. No atribuir ese defecto al entorno ni confundirlo con el riesgo anidado N-L1 pendiente. | Conservar la regresión existente de compatibilidad Laravel/media. C1/C2 deben añadir la cobertura de fallos anidados antes de activarse. |
| Inestabilidad MDL/barrera | Fallos de ready/elapsed y observaciones de lock consultivo conservados en los logs. La explicación ambiental de reloj/temporización y liberación asíncrona es plausible, pero **no está experimentalmente demostrada**. Un PASS posterior no prueba la causa. | Usar tiempo monotónico (hrtime) para duración y deadlines de diagnóstico, comparándolo con reloj de pared; añadir diagnóstico del advisory lock y su propietario/CONNECTION_ID, estado de servidor y del worker, salida/exit y avance de barreras. Investigación independiente sin relajar umbrales ni alterar artefactos protegidos en este pase. |
| Fixture timestamp-sensitive preexistente | CompetitionImageMigrationTest compara atributos guardados antes de un update posterior; updated_at puede cambiar de segundo. El diff observado 12:34:09 → 12:34:10 está preservado. Test y migración permanecen sin modificar. | Corregir la fixture en un bloque independiente: controlar explícitamente el tiempo o ajustar la expectativa de updated_at al update real, conservando la comprobación de integridad de la migración. |

**Condiciones documentales cerradas; GO para el commit E6-B gestionado por el
usuario.** No es autorización de activación ni de una etapa posterior:
E6-C1/C2/D/E siguen **no implementados**. P1/P2 y N-1 opción A **APPROVED**, pero
el rechazo temporal de N-1 A no está activado; C1 debe implementarlo y probar T51.
DE-1, DR-1, DE-2, DM-2 y DM-3 finales siguen **PENDING**. DM-2 continúa como
**HARD PREREQUISITE** antes de activar writers c3. ADR-062/063 y los 51 artefactos
protegidos se mantienen intactos. No hay cambios funcionales ni de schema,
operaciones remotas o Git de escritura en este cierre documental; se conserva
el gate remoto vigente.

## 18. E6-C1.0 — Endurecimiento transaccional previo a integración

**Implementación local C1.0 exclusivamente.** Auditoría independiente posterior
comunicada por el usuario: GO WITH CONDITIONS, N-L1 RESOLVED, N-L2 RESOLVED
en este alcance, N-L3 correctamente documentado, sin BLOCKER/HIGH y un único
MEDIUM nuevo M-C1. Su remediación y seguimiento están en §19.
Baseline real obtenido de Git: `develop @ 85956a7d7e0d44ba5d57215fff3650aaf4e6100d`
(E6-B), índice y árbol completamente limpios. E6-A está commiteado en
`409eb22f083a1e2142118d89e5e83943ccc6a78c`, ancestro inmediato. La autorización
no incluye C1.1, controllers, operaciones destructivas reales ni remotos.
**E6-C1 operacional y E6-C2 siguen sin implementar ni activar.**

### 18.1 N-L1 — Fallo SQL irreversible para la unidad

Inspección del framework instalado: Laravel **12.69.0**, `ManagesTransactions`,
`Connection::run/handleQueryException` y `DatabaseTransactionsManager`.
En transacción anidada, Laravel trata tanto 1213 como 1205 como concurrencia:
decrementa el contador y lanza `DeadlockException`, sin ejecutar rollback al
savepoint. Un error SQL ordinario que sale del callback intenta rollback al
savepoint. Una excepción capturada dentro del callback no llega a ese manejo.
Por tanto, capturar el error no demuestra que la raíz ni el trabajo parcial del
hijo sigan siendo utilizables.

La nueva `CompetitionConnection`, limitada a E6, conserva el primer fallo SQL
(o fallo de BEGIN/savepoint/rollback durante el trabajo). Desde ese instante
rechaza consultas, acceso normal a PDO, nuevos BEGIN y COMMIT, aun si el caller
captura el error. La comprobación final del contexto también rechaza la unidad.
No se limpia esa marca ni se reproduce el callback; `transaction(..., attempts)`
se limita a un intento dentro de E6. El rollback de limpieza conserva acceso al
PDO capturado y el error primario, incluso si Laravel falla después al deshacer
un savepoint desaparecido. Stage 2 conserva su conexión y contratos existentes.

Se preservan los savepoints válidos, el éxito anidado y el rollback confirmado
al savepoint de una excepción de aplicación no SQL. No se afirma que toda
excepción de aplicación invalide MariaDB. El contrato E6 es deliberadamente
más restrictivo ante errores SQL: también aborta la raíz ante 1205 con
`innodb_rollback_on_timeout=OFF` o un 1054 cuyo fallo de sentencia no destruye
por sí mismo la transacción física. Así no se acepta silenciosamente trabajo
parcial de un hijo al capturar una excepción.

**Evidencia real nueva:** dos ciclos InnoDB con dos procesos y espera previa
observada en `INNODB_LOCK_WAITS`. El otro proceso modifica 24 filas para que la
raíz E6, más ligera, sea la víctima; ambos casos reciben 1213 real y el otro
proceso confirma sus propios cambios. La captura ocurre dentro del callback
(nivel Laravel 2, `QueryException`) o fuera del anidado (nivel 1,
`DeadlockException`). En ambos casos la continuación DELETE de una fixture se
rechaza **antes** de consultar el diagnóstico, el callback se ejecuta una vez,
no se publica éxito y la compensación raíz se ejecuta una vez.

Hallazgo medido en PHP/MariaDB del contenedor: después de 1213,
`PDO::inTransaction()` todavía devuelve **true**, pero una consulta diagnóstica
raw, sólo de lectura y exclusiva del test, observa `@@in_transaction=0` y
actualiza el indicador PDO a false. No basta comprobar ese indicador para
impedir un autocommit posterior. El latch del error actúa antes de esa lectura.
El log conserva ambos valores, clase y nivel. No se usa este diagnóstico raw
como mecanismo de recuperación ni se permite SQL raw por PDO en los callers.

También se ejecutan 1205 real con fila bloqueada, 1054 real, captura dentro y
fuera del anidado, y 1054 raíz capturado seguido de intento de DELETE. El estado
persistido acredita rollback completo y supervivencia de las fixtures. El
éxito normal anidado mantiene PDO y callbacks hasta el ACK raíz. No se añaden
locks globales ni se alteran las reglas deportivas.
La fábrica copia el estado protegido de la Connection stock, como hacía el
clone E6-B, sobre el mismo PDO. Rechaza una subclase Connection personalizada
para no descartar silenciosamente sus overrides; su admisión requeriría una
revisión específica. Esta dependencia del framework también debe revisarse
al actualizar Laravel.

### 18.2 N-L2 — Servicios resueltos dentro de la unidad

El manager temporal pasa al estado retirado después de restaurar los bindings.
Un resolver retenido por `DatabasePresenceVerifier` o por los providers de
failed jobs deriva las resoluciones futuras al binding `db` vigente, incluida
otra unidad E6. No puede volver a resolver su conexión caducada. Durante la
unidad permanece la prohibición de conexiones alternativas/reconexión.
La Connection temporal se marca caducada y se desconecta en finally; una
referencia directa retenida no se promociona a conexión normal.
La caducidad también rechaza afterCommit/afterRollBack, aunque no ejecuten SQL.
El manager transaccional temporal se retira y rechaza begin/commit/rollback y
registro de callbacks: retenerlo no permite publicar inmediatamente un callback
sobre un registro ya desprendido. Se prueban estas referencias tras los cuatro
caminos de salida, además del rechazo de consultas.

`QueueManager` conserva drivers y `DatabaseQueue` captura una Connection
concreta. `CompetitionServiceReferences` elimina sólo los drivers database cuya
conexión es **idéntica** a la de la unidad, y `queue.connection` sólo si contiene
uno de ellos. Se mantienen el mismo manager, connectors, listeners y drivers
ajenos. El siguiente acceso obtiene un driver sobre la conexión vigente.
También se inspeccionaron `CacheManager/DatabaseStore` (conexiones de datos y
locks) y `DatabaseBatchRepository`: se liberan sólo stores/repositorios que
retienen esa misma conexión. No se vacía la caché de datos ni se descartan
servicios indiscriminadamente. Los handles directos anteriores caducan; los
callers deben resolver de nuevo esos drivers/repositorios tras el límite.

Laravel no expone una API pública por driver en QueueManager ni un getter de
instancias del contenedor: el helper lee esas cachés protegidas mediante
closures ligadas a los objetos. Es una dependencia explícita de la versión
instalada, cubierta por tests, que debe revisarse al actualizar Laravel.
No se aplica un flush global ni se recrean QueueManager/validator.

La infraestructura Event/Queue afterCommit resuelve `db.transactions` en cada
uso, mediante closures del contenedor; no captura el manager temporal en el
provider. El dispatcher Event ya existe durante el bootstrap normal; la prueba
registra un listener cuyo primer manejo se difiere dentro de la unidad y lo
reutiliza fuera. `ResponsiveMediaLifecycle` sólo retiene storage y detector de
concurrencia; obtiene Connection/manager por invocación y no necesita purga.

**Evidencia:** QueueManager y driver database, `queue.connection`, verificador,
validator, failed-job provider, repositorio de batches y lifecycle media
resueltos dentro; driver sync ajeno y store database creados dentro. Después,
en el mismo proceso, se prueban enqueue real en `jobs`, validación exists,
consulta de failed jobs/batches, lectura/escritura y lock de caché, mutación
media, listener y una nueva unidad. Se comprueban commit, rollback, fallo de
callback tras ACK y fallo de callback de rollback. Los managers/servicios que
se conservan mantienen identidad; sólo se renuevan los handles afectados.
El acceso mediante la antigua Connection/driver/store falla cerrado.

**Frontera que sigue siendo gate C1.1:** no hay un rastreo universal del grafo
PHP. `DatabaseSessionHandler` conserva Connection y estado de existencia de
sesión; no se vacía ni recrea una sesión en uso. El adaptador HTTP debe demostrar
que sesión/middleware están inicializados antes de entrar y se guardan después,
sin resolver/usar un nuevo handler database dentro del callback. Los wrappers
persistentes que capturen directamente un driver/store/repository (incluidas
extensiones de terceros o un RateLimiter construido tardíamente sobre un store
temporal) requieren revisión específica antes de admitirse. Este bloque no
acredita su reutilización automática. No exportar handles temporales ni DTO como
permiso posterior de borrado. El contenedor compartido entre corutinas sigue
fuera del contrato; un proceso secuencial no equivale a probar ese runtime.

### 18.3 N-L3 y LOW pendientes

| Hallazgo | Resultado C1.0 / gate conservado |
| --- | --- |
| N-L3 | Se conserva el rechazo inicial por registros globales pending/committed del mismo nombre sin transacción PDO activa. Tests construyen ambos estados y verifican identidad/contenido de los registros y cero callbacks/mutaciones. E6 no limpia esos registros ni intenta recuperarlos. Es un prerequisito de disponibilidad: diagnosticar y retirar/reiniciar el proceso afectado fuera de la operación rechazada mediante el lifecycle operacional aprobado. No hay recuperación automática probada. |
| L-2 | La primera causa SQL no se pierde aunque se capture; no permite continuar dentro de la Connection protegida. Un 1213 inyectado antes de BEGIN conserva `rollback_unconfirmed`: sólo se infiere rollback por 1213 si procede del fallo registrado durante la unidad protegida. El ACK booleano de PDO::rollBack también se respeta. Se conservan las etiquetas conservadoras antes de BEGIN y ante rollback no confirmado, así como `committed` tras ACK y `commit_uncertain` sin ACK. Antes de M-C1, el test interno de COMMIT/BEGIN manual sólo esperaba rechazo en el siguiente BEGIN y `rollback_unconfirmed`, aunque COMMIT ya podía ser durable. M-C1 (§19) rechaza COMMIT antes de PDO y comprueba rollback real; la prueba actual espera `rolled_back` únicamente tras el ACK de rollback del coordinador. Los callers deben propagar fallos fatales y no eludir la Connection mediante referencias/raw PDO prohibidos. |
| L-3 | Se revalida `category_id` de los oficiales propios después del SELECT por PK FOR UPDATE, como en los otros conjuntos del lector. Si sale del ámbito bloqueado, falla con `CompetitionScopeIntegrityException`. Test con reparent real por SQL en un interleaving inyectado entre enumeración y lectura bloqueada: rechazo y rollback del cambio. No demuestra una carrera de un nuevo writer operacional ni autoriza reparentar oficiales. |
| L-5 | El gate `driver=mariadb` permanece. Test local rechaza el driver mysql configurado contra el mismo servidor. Configuración real, FK/CHECK activos y despliegue previo autorizado de B2.c2/B2.c2b siguen siendo gates remotos sin verificar aquí. |
| L-6 | Conexiones/managers/builders capturados antes de run no se reescriben de forma universal. Auditar el grafo concreto de cada caller; resolver facade/Eloquent por nombre dentro de la unidad y conservar evaluación/mutación en el mismo callback. No introducir clientes PDO externos, DDL ni límites manuales. Los servicios resueltos antes de entrar también requieren ese examen; la prueba N-L2 no acredita automáticamente todas sus variantes previas. |

### 18.4 Verificación, alcance e integración pendiente

Evidencia y comandos íntegros en [testing](05-testing.md#g03-e6-c10--endurecimiento-previo-a-integración).
Foco final sellado: **250 tests / 2.830 aserciones, 46,79 s, exit 0**, MariaDB
11.4.10 desechable. Incluye E6-B, nuevas suites C1.0, Stage 2, lifecycle media y
harness de procedencia. Incluye el sello de callbacks caducados y el rechazo conservador antes de BEGIN.
Suite backend oficial final: **3.520 / 28.672, 287,08 s, exit 0**, runner plano
original a **256 MB**, sin bootstrap diagnóstico. Pint, lint de 12 PHP y
`git diff --check`: PASS. **51/51 protegidos**, ADR-062/063 (doc07 completo),
los seis archivos del runner/configuración y ocho de Stage 2/media comparados
byte a byte: intactos respecto de `85956a7`. Inventario exacto y hashes se conservan en
`/tmp/galotxas-e6-c10-verification.json`.

Los SIGNAL 1213/1205, pérdida de ACK y reparent por hook siguen identificados
como inyecciones; los nuevos deadlocks y timeouts anidados son fallos InnoDB
reales. KILL CONNECTION real sigue cubierto por la regresión existente. No se
ha probado pérdida real de red durante COMMIT ni un runtime remoto/concurrente
por corutinas. No se atribuyen a estas pruebas operaciones DELETE integradas,
CASCADES/SET NULL de controllers ni compatibilidad completa de writers cruzados
con una operación destructiva que todavía no existe.

**Antes de C1.1:** auditoría independiente C1.0 y autorización propia; examen de
referencias/lifecycle del caller real (incluida la sesión); mantener la unidad
raíz propia, identidad PDO/Connection y evaluación/mutación indivisibles;
implementar y verificar N-1 A, HTTP 409 y feedback Blade/T51 al integrar;
verificar precedencia oficial/retirada, locks y rollback ante los interleavings
concretos de D01–D06. Los prerequisitos de proceso y de despliegue/esquema siguen
abiertos donde requieren evidencia runtime. C2 mantiene sus gates específicos
de generadores y C20/C21/C22 no se dan por satisfechos.

ALLOW_CORE / DENY_PROTECTED / DEFER_PRODUCT y su precedencia permanecen iguales.
P1/P2 y N-1 A APPROVED, sin activación; políticas finales DE-1/DR-1/DE-2/DM-2/DM-3
PENDING, DM-2 hard prerequisite de c3. Sin cambios de controllers, generación,
resultados, reportes, retirada, historia oficial, schema, backfill, archivo o
purga. Frontend y knowledge no requieren cambios: no cambian API, presentación
ni conocimiento deportivo/editorial. Git y remotos permanecen bajo control del
usuario. Este bloque termina en C1.0.

Inventario C1.0 anterior a M-C1 (**15 archivos**, 7 de aplicación, 5 de pruebas, 3 docs); §19 añade una suite y mantiene el resto del alcance:

- [CompetitionConnection.php](../backend/app/Services/CompetitionHistory/CompetitionConnection.php) — nuevo.
- [CompetitionDatabaseManager.php](../backend/app/Services/CompetitionHistory/CompetitionDatabaseManager.php).
- [CompetitionDestructiveTransaction.php](../backend/app/Services/CompetitionHistory/CompetitionDestructiveTransaction.php).
- [CompetitionServiceReferences.php](../backend/app/Services/CompetitionHistory/CompetitionServiceReferences.php) — nuevo.
- [CompetitionTransactionContext.php](../backend/app/Services/CompetitionHistory/CompetitionTransactionContext.php).
- [CompetitionTransactionsManager.php](../backend/app/Services/CompetitionHistory/CompetitionTransactionsManager.php).
- [CompetitiveHistoryEvidenceReader.php](../backend/app/Services/CompetitionHistory/CompetitiveHistoryEvidenceReader.php).
- [CompetitionIntegrationPrerequisitesTest.php](../backend/tests/Feature/CompetitionIntegrationPrerequisitesTest.php) — nuevo.
- [CompetitionNestedTransactionTest.php](../backend/tests/Feature/CompetitionNestedTransactionTest.php) — nuevo.
- [CompetitionServiceLifetimeTest.php](../backend/tests/Feature/CompetitionServiceLifetimeTest.php) — nuevo.
- [CompetitiveHistoryEvaluationLifetimeTest.php](../backend/tests/Feature/CompetitiveHistoryEvaluationLifetimeTest.php).
- [CompetitionNestedWorker.php](../backend/tests/Support/CompetitionNestedWorker.php) — nuevo.
- [05-testing.md](05-testing.md).
- [39-competitive-history-deletion-guards.md](39-competitive-history-deletion-guards.md).
- [CURRENT_STATE.md](CURRENT_STATE.md).

**Dictamen local: GO WITH CONDITIONS para auditoría independiente C1.0.**
Las condiciones de §18.2/§18.3 son gates concretos para la futura integración
y el runtime, sin presentarlos como pruebas ya realizadas. No es GO de
activación C1.1/C1/C2, de conformidad operacional E6 ni de despliegue.

## 19. Remediación focal M-C1 — Finalización de la raíz reservada al coordinador

**Sólo M-C1 y documentación/pruebas relacionadas.** Baseline Git confirmado:
`develop @ 85956a7d7e0d44ba5d57215fff3650aaf4e6100d`. Al iniciar, los 15 archivos
C1.0 seguían sin commit y coincidían por SHA-256 con el manifiesto anterior a la
auditoría; índice limpio y ningún cambio ajeno. No se exige ni se crea un commit
intermedio para continuar este mismo bloque autorizado. Git sigue bajo control
del usuario. No se integra C1.1, ningún endpoint de borrado ni generador.

### 19.1 Mecanismo original y contrato corregido

La versión auditada permitía `DB::commit()` con nivel Laravel 1 mientras
`protecting=true`. El método heredado emitía TransactionCommitting, ejecutaba
PDO COMMIT y publicaba los callbacks. La comprobación posterior del contexto
llegaba tarde: no podía deshacer un commit durable, la media anterior podía
haberse eliminado y el resultado podía acabar como `rollback_unconfirmed`.
El `finishWork()` público sin autenticación también debía dejar de ser una vía
para desactivar esa protección desde el callback.

Se ha revisado `ManagesTransactions` de Laravel 12.69.0:

- `commit()` en nivel 1 confirma PDO; por encima de 1 sólo reduce el nivel y actualiza registros/eventos Laravel. Esos commits de savepoint se conservan.
- `rollBack()` sin destino calcula nivel actual menos uno; destino 0 finaliza la raíz, incluso solicitado desde un nivel anidado. Los destinos válidos mayores que cero son rollback a savepoint y siguen admitidos. Se respeta la semántica numérica de Laravel para `"0"` y false; los destinos fuera de rango conservan su no-op.
- `transaction()` tiene un COMMIT inline propio y no llama a `commit()`. Si el callback consume manualmente su savepoint, ese COMMIT puede alcanzar la raíz. Antes de devolver el callback al trait, la conexión E6 verifica nivel inicial + 1 y estado válido. Un desequilibrio se invalida antes del COMMIT inline, sin reproducir trabajo.

Durante la fase protegida, el intento de COMMIT en nivel 1 o de rollback válido
que alcance 0 registra un fallo irreversible y lanza **antes** de PDO, cambios
de contador/manager y callbacks de ese límite. Aunque el caller capture el
error, no puede escribir, confirmar ni devolver éxito desde run(). No se
publican callbacks afterCommit por ese intento. El coordinador conserva el PDO
capturado y revierte el trabajo; `rolled_back` se informa sólo después de su
ACK real (o de la evidencia de deadlock ya definida), no por el mero rechazo.
Los límites de resultado incierto y ACK perdido siguen vigentes.

Las transiciones `protect/finishWork` requieren ahora una capacidad opaca por
identidad de objeto, creada localmente por el coordinador y almacenada privada
y readonly en la Connection. No se entrega al contexto, callback ni contenedor;
no hay flag/setter público que permita desactivar la fase. Una identidad falsa
se rechaza e invalida la unidad. El coordinador cierra la evidencia y, con su
capacidad, termina la fase tanto para el COMMIT final legítimo como para el
rollback de limpieza. Se conservan las verificaciones de ownership del contexto,
registro raíz Laravel, Connection/PDO/ID, RC y prohibición de reconexión.

M-C1 no intenta interceptar PDO raw, SQL manual de control transaccional, DDL o
conexiones/builders/managers capturados fuera de la unidad. Siguen prohibidos;
los callers de C1.1 deben acreditar que no los usan. El acceso PHP a PDO no es
una autorización para confirmar ni mutar directamente. Tampoco se presenta la
capacidad como un sandbox contra reflexión/manipulación deliberada del runtime.

### 19.2 Evidencia MariaDB y límites de esa evidencia

La nueva `CompetitionRootBoundaryTest` usa transacciones MariaDB reales y una
segunda conexión observadora en autocommit. Verifica que los cambios previos al
intento no son visibles fuera, siguen presentes dentro de la transacción tras
el rechazo y desaparecen después del rollback del coordinador. Comprueba nivel,
PDO activo, cero eventos TransactionCommitting y cero callbacks de éxito antes
del cierre; no considera la etiqueta `rolled_back` una prueba de persistencia.

Cobertura de límites rechazados, tanto propagando como capturando el error:
COMMIT raíz, rollback raíz implícito y explícito, rollback(0) desde savepoint,
variantes `"0"`/false, promoción del COMMIT inline por consumo del savepoint y
transición con identidad falsa. Tras capturarlo se intentan otra escritura y
otro COMMIT; ambos fallan. El retorno normal del callback tampoco permite el
COMMIT final. Se verifica una compensación raíz, registros vacíos y dos unidades
válidas posteriores sobre el mismo PDO/proceso con persistencia observada.

El caso válido mantiene el orden de callbacks de Laravel (hijo confirmado
antes de raíz), el COMMIT final del coordinador, commits de savepoint tanto
manuales como mediante transaction(), y rollback anidado implícito/expreso al
nivel 1. Cuatro casos de media verifican bytes reales en Storage fake: no se
elimina ningún objeto anterior al rechazar el límite, no se publica éxito y se
elimina el set nuevo exactamente una vez al compensar; la referencia DB vuelve
al set anterior. Storage fake no acredita un fallo ni una operación S3 real.

Las nuevas pruebas M-C1 son llamadas reales a APIs sobre MariaDB, sin sustituir
PDO ni simular COMMIT/ROLLBACK. Las inyecciones históricas de SIGNAL, pérdida de
ACK y reparent por hook siguen identificadas como tales. No se añade evidencia
de pérdida real de red en COMMIT ni de una operación destructiva integrada.
Resultados, comandos, logs y exit exactos: [testing M-C1](05-testing.md#g03-e6-c10--remediación-focal-m-c1).

### 19.3 LOW conservados y gates posteriores

| Hallazgo | Estado preciso tras esta remediación |
| --- | --- |
| LC-2 — createOrFirst y APIs similares | El latch de cualquier fallo SQL sigue siendo deliberadamente fatal para toda la unidad E6, incluso una unique violation que createOrFirst/firstOrCreate pretenda capturar y resolver mediante otra lectura. Revertir el savepoint no limpia la marca. Auditar estos helpers en el caller; no capturar y continuar, no replay destructivo. No se amplía aquí el contrato para recuperar errores SQL esperados. Stage 2 fuera de E6 conserva su comportamiento. |
| LC-3 — diagnóstico que cambia el indicador PDO | El SELECT raw de @@in_transaction del test de deadlock puede actualizar PDO::inTransaction de true a false y cambiar la rama que ejecuta el coordinador. El rechazo de continuación ocurre antes del diagnóstico, pero esa prueba con diagnóstico acredita el fallback 1213 después de la lectura; no acredita por sí sola la rama PDO::rollBack con el indicador aún obsoleto. M-C1 no corrige ni elimina esa limitación de cobertura. Las lecturas diagnósticas nuevas de M-C1 ocurren en una transacción sana que continúa físicamente activa tras un límite rechazado. |
| LC-4 — excepción en cleanup de referencias desde finally | **ABIERTA / NO CORREGIDA.** Una excepción de CompetitionServiceReferences::release en finally puede enmascarar un resultado confirmado o su excepción tipada, incluso después de un COMMIT durable. La caducidad de la conexión continúa en su finally interno, pero eso no preserva el etiquetado del outcome. Los tests de callbacks fallidos no equivalen a una inyección de fallo de este cleanup y no lo acreditan resuelto. No inferir rollback ni autorizar retry a partir de una excepción genérica; requiere tratamiento específico posterior antes de depender de esa garantía. |
| LC-5/LC-6 — integración y disponibilidad | Se mantienen los gates de referencias previas, sesión/middleware, wrappers/custom, versión Laravel y configuración/esquema runtime de §18.2/§18.3. No hay cobertura universal del grafo de servicios ni soporte acreditado de corutinas. N-L3 sigue siendo un prerequisito operacional expreso en procesos de larga duración: registros globales obsoletos del mismo nombre rechazan E6 aunque PDO no tenga transacción; diagnosticar y gestionar/reiniciar el proceso fuera de la operación rechazada. No limpiar automáticamente registros ajenos ni presentar el rechazo seguro como recuperación de disponibilidad. |

N-L1 permanece RESOLVED y N-L2 RESOLVED dentro del alcance auditado C1.0;
N-L3 conserva su disponibilidad fail-closed. Las restricciones raw/pre-capturadas
y los LOW documentados no se declaran resueltos por describirlos. Antes de C1.1
siguen siendo necesarias autorización, revisión del caller real, gates runtime,
N-1 A/HTTP/Blade/T51 y pruebas de la operación destructiva concreta. La evaluación
mantiene ALLOW_CORE / DENY_PROTECTED / DEFER_PRODUCT y su precedencia.

Delta de esta remediación: dos PHP de aplicación (CompetitionConnection y
CompetitionDestructiveTransaction), actualización del test de lifetime del
contexto, nueva CompetitionRootBoundaryTest y estos tres documentos. Son siete
archivos respecto del C1.0 auditado; inventario acumulado respecto de E6-B:
16 archivos (9 modificados y 7 nuevos). No cambia la fuente de reglas deportivas,
el contrato API ni contenido editorial: frontend y knowledge siguen intactos.

### 19.4 Aceptación y dictamen local

**M-C1 RESOLVED en implementación y pruebas locales**, pendiente de auditoría
diferencial final. Foco ampliado C1.0/M-C1, media, Stage 2 y su concurrencia,
harness protegido: **290 pruebas / 3.464 aserciones, 52,93 s, exit 0**.
Suite backend completa: **3.541 / 29.191, 288,11 s, exit 0**, comando oficial
plano `bash backend/scripts/run-tests.sh`, sin argumentos ni bootstrap
diagnóstico, límite original **256 MB**, MariaDB **11.4.10** desechable.
Pint `--test`, lint de los 13 PHP afectados y `git diff --check`: PASS.

Comandos/salidas/exit íntegros: `/tmp/galotxas-e6-c10-mc1-focused.command`/`.log`/`.exit`
y `/tmp/galotxas-e6-c10-mc1-full-256.command`/`.log`/`.exit`. El stack de pruebas
se retiró al terminar. El manifiesto
`/tmp/galotxas-e6-c10-mc1-verification.json` incluye hashes, delta exacto de siete
archivos frente al C1.0 auditado e inventario acumulado de 16 frente al E6-B.
Diff acotado: `/tmp/galotxas-e6-c10-mc1-remediation.diff`. **51/51 protegidos**,
ADR-062/063 (doc07 completo), seis archivos de runner/configuración y ocho de
Stage 2/media siguen idénticos byte a byte al baseline `85956a7`. Las demás
fuentes C1.0 tampoco cambiaron respecto al snapshot previo a esta remediación.
HEAD e índice permanecen intactos; no hubo escrituras Git ni cambios remotos.

**GO WITH CONDITIONS para auditoría diferencial final y commit C1.0 gestionado
por el usuario.** El cierre local M-C1 no cierra LC-2–LC-6 ni los gates C1.1.
LC-4 permanece abierto, no corregido ni probado mediante inyección específica.
N-L3 sigue siendo un prerequisito operacional de disponibilidad en procesos
persistentes. No se conecta ningún borrado, generador o contrato HTTP/Blade,
no se decide política pendiente ni se cambia schema/historia deportiva.
Este pase termina en la remediación C1.0.

## 20. E6-C1.1-A — Prerrequisitos finales y auditoría del caller de categoría

**IMPLEMENTADO Y VERIFICADO LOCALMENTE; pendiente de auditoría independiente.**
Alcance autorizado: C1.1-A exclusivamente. Preflight: `develop`, índice y árbol
limpios, HEAD real `a2298ea5e2b3db9b9db3bf609743b56f1cb9f5e0`, que contiene
E6-C1.0/M-C1. E6-B `85956a7` y E6-A `409eb22` permanecen en su ascendencia.
Las menciones a LC-4 abierto en §19 describen aquel baseline; su estado actual
es el de este apartado. **C1.1 operacional no está completo ni activo**:
C1.1-B/C/D, endpoints/N-1 y operaciones destructivas nuevas no se implementan aquí.
No cambia el comportamiento administrativo existente ni el de generadores.

### 20.1 LC-4 — Outcome conservado ante fallo de cleanup

**RESOLVED dentro del contrato E6.** `CompetitionDestructiveTransaction::run`
conserva el resultado antes de liberar referencias. Después de COMMIT reconocido,
un fallo de restauración lanza `CompetitionTransactionFailureException` con
`outcome=committed`; nunca lo presenta como rollback ni como COMMIT incierto.
Un rollback reconocido conserva `rolled_back`; sin ACK de COMMIT ni rollback
reconocido conserva `commit_uncertain`. `rollback_unconfirmed` sigue disponible
para las salidas que no acreditan ninguno. Ninguna etiqueta autoriza replay.

Se mantiene la firma pública `run(Closure): mixed`. La excepción transaccional
mantiene sus tres argumentos y añade el opcional
`cleanupFailures: array<string, Throwable>`. Con cleanup correcto se propaga la
misma excepción anterior, sin envolver errores ordinarios innecesariamente.
Con cleanup fallido, `previous` retiene la excepción original completa, incluida
su cadena causal y, si existía, su envoltorio transaccional tipado. Si sólo falla
cleanup, `previous` es ese fallo. No se sustituye una causa SQL por el fallo de
liberación; se conserva también `databaseError`.

El finalizador intenta independientemente cerrar contexto, desprender registros,
retirar manager, restaurar `db.transactions`, resolver Eloquent y facade DB,
retirar resolver temporal, liberar servicios y caducar/desconectar Connection.
Cada fallo queda accesible por nombre de paso, sin handler global ni catch
silencioso añadido. `CompetitionServiceReferences::release` conserva su API
`void`: intenta los inventarios de queue/cache y cada driver/store/binding de
batch independientemente; agrega errores en
`CompetitionCleanupFailureException::failures`. Un store defectuoso no impide
liberar otro store o ambos bindings del repositorio batch.

La excepción informa un fallo técnico aunque las filas estén confirmadas.
El futuro adaptador debe informar/reportar ese estado sin ofrecer repetición de
la destrucción. Una referencia que no se pudo liberar puede seguir cacheada:
la Connection temporal caduca igualmente y su uso falla cerrado. Reparar esa
extensión o retirar el proceso queda fuera de la unidad. Las pruebas de
reutilización desactivan la inyección explícitamente; no acreditan una reparación
automática de servicios defectuosos ni recuperación de cualquier binding custom.

`CompetitionCleanupOutcomeTest` inyecta dos fallos de `getStore` en la liberación:
rechazo antes de COMMIT, COMMIT confirmado, rollback confirmado, COMMIT incierto,
fallo de callback post-COMMIT, fallo de compensación y error SQL 1054. Comprueba
outcome, causas, errores de ambos stores, restauración, liberación posterior de
batch/cache y caducidad. Cada caso repite dos unidades fallidas y dos sanas en
el mismo proceso. Un PDO independiente observa las filas persistidas.

### 20.2 LC-7 — Rama anidada de concurrencia de Laravel

**RESOLVED dentro de la frontera E6**, sin cambiar Stage 2 ni el framework.
Se inspeccionaron las fuentes instaladas de **Laravel v12.69.0**:
`ManagesTransactions::handleTransactionException` y `ConcurrencyErrorDetector`.
Cuando el detector acepta la excepción y el nivel es mayor que uno, Laravel
reduce el nivel, llama al manager de rollback y lanza `DeadlockException`.
**No ejecuta ROLLBACK TO SAVEPOINT en esa rama.** El detector reconoce texto
además de SQLSTATE; no exige que la excepción proceda de la Connection activa.

El override de `CompetitionConnection::handleTransactionException` marca la
primera causa de integridad **antes** de delegar a esa rama, sólo mientras la
protección está activa y concurre ese predicado anidado. Una QueryException
externa o una DomainException cuyo texto reconoce Laravel invalidan la unidad,
aunque el caller capture todo y el servidor conserve raíz/savepoint. Las
escrituras, el COMMIT y el cierre normal posterior fallan; sólo el coordinador
revierte la raíz física. No hay recuperación especulativa, reconexión ni retry.
Las excepciones ordinarias que no satisfacen el detector conservan su rollback
de savepoint y permiten continuar una raíz sana; éxito anidado también válido.

El ensayo de callback anidado que lanza reveló que el manager Laravel puede
volver a ejecutarlo al revertir la raíz si no avanzó su puntero. El manager
**temporal E6** desprende ahora también los registros anidados antes de compensar,
conserva la eliminación de registros hijos committed de Laravel e intenta todos
los callbacks afectados una sola vez. El manager global fuera de E6 permanece
intacto. No se alteran los servicios/transacciones Stage 2.

Evidencia diferenciada:

- **MariaDB real 1213:** dos procesos, víctima E6 y superviviente, barrera
  `INNODB_LOCK_WAITS`; raíz física desaparecida y savepoint `trans2` inexistente
  (1305). PDO puede conservar un indicador obsoleto hasta consultar al servidor.
  Se comprueba persistencia con conexión independiente y una sola compensación.
- **MariaDB real 1205:** lock externo y `innodb_lock_wait_timeout=1`; con la
  configuración ensayada sólo se revierte la sentencia. En la rama de captura
  exterior siguen activos raíz, escrituras parciales y `trans2`; un diagnóstico
  raw del harness confirma el savepoint. E6 impide continuarlas y revierte todo.
- **Inyección controlada:** QueryException construida con nombre `external`, o
  DomainException con texto `deadlock detected`, después de escritura real en
  un savepoint E6. No se atribuye un deadlock InnoDB a esas excepciones. Se observa
  que el savepoint no se revirtió, se rechazan escritura/COMMIT/contexto, se
  comprueban callbacks con y sin fallo y persistencia independiente. Una unidad
  posterior confirma correctamente.

Los PDO/ROLLBACK TO de diagnóstico pertenecen exclusivamente al harness, nunca
al contrato de un caller. La observación tras 1213 sigue refrescando el indicador
PDO: no cierra por sí sola la limitación LC-3 sobre la rama sin diagnóstico.
No se prueba pérdida real de red durante COMMIT ni ejecución por corutinas.

### 20.3 LC-8 — Restricciones verificadas para el callback destructivo

**Restricciones de integración obligatorias; no promesa universal contra COMMIT
implícito.** `Connection::run` no convierte DDL en una operación reversible.
Se inspeccionaron `Connection::statement/unprepared`,
`Query\Builder::truncate` y `Eloquent\Builder::createOrFirst/firstOrCreate`.
Dentro del futuro callback, incluidos todos sus servicios/eventos indirectos:

| Acceso prohibido | Motivo y alternativa contractual |
| --- | --- |
| Raw PDO, `getPdo/getRawPdo/getReadPdo` para ejecutar operaciones | Elude el latch, la reserva de raíz y las comprobaciones E6. El pin interno no es permiso de acceso raw. |
| SQL `BEGIN/START TRANSACTION/COMMIT/ROLLBACK/SAVEPOINT/RELEASE`, cambios de autocommit/aislamiento o de FK/CHECK | No se parsea todo SQL ni se puede reconciliar una frontera manual con callbacks/locks/evidencia. Sólo coordinador y savepoints Laravel admitidos. |
| DDL/Schema, `TRUNCATE`, incluido `DB::table(...)->truncate()` y `Model::truncate()` | Query Builder compila TRUNCATE y lo envía por `statement`; Eloquent lo delega al builder. Pasar por Connection no impide el COMMIT implícito de MariaDB. No añadir una heurística SQL como garantía. |
| Conexiones externas/alternativas, PDO nuevo o reconexión | El alias temporal rechaza nuevas conexiones por sus APIs, pero no controla clientes ya creados. Sólo facade/Eloquent resueltos dentro de E6 o `tx->connection`. |
| Connection, manager, builder, relación Eloquent ya construida o servicio que los capture antes de `run` | Mantienen el objeto previo aunque compartan PDO. Sólo transportar ID/modelo como identidad y construir queries/relaciones de nuevo dentro; no usar estado precargado como evidencia. |
| Helpers que capturan SQL fallido y siguen, incluido `createOrFirst` y rutas de creación de `firstOrCreate/updateOrCreate`; helpers con supresión como `insertOrIgnore` | Una unique violation invalida E6 incluso si Laravel pretende recuperarla leyendo tras savepoint. No limpiar el latch ni usar estos helpers como flujo esperado; sólo operaciones de lectura/DELETE verificadas y propagación de fallos. |

No aparecen esos helpers, DDL ni PDO directo en la cadena actual
`deleteCategory → guard/locks → deleteAndCleanup → cleanupAfterCommit`.
Los servicios guard/locks no capturan Connection: construyen queries al invocarse.
`CompetitionImageService` y `ResponsiveMediaLifecycle` capturan servicios de
storage, no un builder/Connection permanente. Esto admite su resolución previa,
pero no convierte todo el contenedor ni futuras extensiones en seguros.

### 20.4 LC-9 — Listeners y ventanas de lifecycle reales

La inspección de `app/`, `bootstrap/`, `routes/` y providers no encontró listeners
operacionales de transacción ni observers/deleting hooks de Category/Round/
GameMatch. `bootstrap/providers.php` sólo registra `AppServiceProvider`, cuyo
boot configura limiters y correo de reset. La prueba del dispatcher arrancado
confirma **cero** listeners para `TransactionBeginning`, `TransactionCommitting`,
`TransactionCommitted` y `TransactionRolledBack`, incluidos comodines resueltos.
Los listeners de fallos/ACK de las pruebas son inyecciones, no registros de app.

| Ventana Laravel real | Riesgo y límite para C1.1-B |
| --- | --- |
| Hooks `beforeStartingTransaction` y `TransactionBeginning` (este evento se dispara **después** del BEGIN/registro, antes de `protect`) | Hooks copiados del owner pueden ejecutar SQL/límites sin latch activo. El hook RC interno es conocido; todo hook adicional exige auditoría y no puede mutar dominio, hacer DDL ni cambiar PDO/raíz. El chequeo físico posterior no deshace un COMMIT implícito ya sucedido. |
| `TransactionCommitting` | Contexto cerrado y `finishWork` ya ejecutado; listeners no están cubiertos por el latch activo. Prohibido añadir mutaciones destructivas, DDL/raw/límites o consultas que pretendan recuperar errores. Una excepción antes del ACK se evalúa conservadoramente; nunca usar el listener como segunda fase de borrado. |
| Manager afterCommit y después `TransactionCommitted` | ACK ya registrado antes de callbacks; un fallo no revierte las filas originales. Los callbacks posteriores pueden quedar sin ejecutar si otro lanza. Sólo efectos post-COMMIT previstos; nada que use evidencia caducada o reintente el DELETE. |
| Rollback | El coordinador revierte primero PDO, después sincroniza Connection/manager; compensaciones se desprenden antes de invocar. Una compensación fallida no debe repetirse. Los listeners de rollback no pueden escribir ni abrir otra unidad sobre el PDO de E6. |

El callback **real** de esta cadena es el que registra
`CompetitionImageService::cleanupAfterCommit → ResponsiveMediaLifecycle::cleanupAfterCommit
→ DB::afterCommit → ResponsiveMediaStorage::deleteSet`. Es I/O posterior al ACK,
con eliminación best-effort y warnings propios, no atomicidad entre MariaDB y
storage ni garantía de retirada efectiva de todos los objetos. No se refactoriza
ese contrato aquí. Queue/Event afterCommit genéricos del framework están probados
en C1.0, pero no aparecen como tarea de dominio en el borrado de categoría actual.
Cada nuevo listener/hook/observer requerirá repetir esta auditoría; la ausencia
local no prueba la configuración remota ni plugins de otro proceso.

### 20.5 Grafo REAL D01/D02 y puntos C1.1-B (análisis read-only)

Fuentes revalidadas: rutas web/API, ambos CategoryController,
`OfficialResultProtectedDeletionService`, `OfficialResultMutationGuard`,
`OfficialResultLockService`, modelos y migraciones (§3), servicios de imagen/media,
`bootstrap/app.php`, middleware y tests administrativos actuales.

| Entrada | Flujo vigente y contrato |
| --- | --- |
| D01 `DELETE /admin/categories/{category}`; `admin.categories.destroy` | Grupo web `/admin`, `auth` e `IsAdmin`, sesión/CSRF web. Binding implícito `Category $category` por PK. `Admin\CategoryController::destroy` lee `$category->championship` para redirigir, llama a `deleteCategory(Category): void` y devuelve redirect a `admin.championships.categories` con success «Categoría eliminada». |
| D02 `DELETE /api/v1/admin/categories/{category}` | `Route::apiResource('categories', AdminCategoryController::class)` bajo `/api/v1/admin`: `SpaSessionMode`, `RejectLegacyBearer`, `auth:sanctum`, `EnsureUserIsActive`, `IsAdmin`. Binding implícito por PK. `Api\V1\Admin\CategoryController::destroy` llama al mismo servicio y devuelve 204 sin cuerpo. |

`IsAdmin` exige rol admin y activo; Blade invalida sesión y redirige al login
para inactivo; la API tiene previamente `EnsureUserIsActive` (403 y revocación).
No hay CategoryPolicy ni `authorize` adicional en esos destroy; no inventar uno.
El binding anterior a la raíz no bloquea la fila y su éxito no prueba existencia
cuando E6 adquiera locks. Ausencia durante la espera requiere relectura tipada.

La secuencia vigente, **sin cambio en C1.1-A**, es:
`deleteCategory → DB::transaction → guardAndLockForDeletion([$id]) →
lockAndGuardCategories(CATEGORY_DELETE) → exists de cualquier oficial →
lockRoundsAndMatches → lockEntriesAndTeams → Category FOR UPDATE/findOrFail →
deleteAndCleanup → $entity->delete() → registro cleanup media`. Oficial vigente
lanza `OfficialResultMutationBlockedException` primero; cualquier oficial,
incluso reopened, lanza `OfficialResultHistoryDeletionBlockedException` después.
No consulta el evaluador E6; permite raíz ambient y conserva las brechas legacy
ya descritas en §2.2. Los guards G0.1 de entradas/equipos no son invocados por
cascadas SQL de categoría ni hay observer que los añada.

Decisiones de integración para el bloque **futuro**, sin implementar:

| Punto solicitado | Propietario y ubicación concreta recomendados |
| --- | --- |
| **A. Dueño de la raíz** | Mantener `OfficialResultProtectedDeletionService::deleteCategory(Category): void` como único coordinador de D01/D02; sustituir sólo su raíz por `CompetitionDestructiveTransaction::run`. No anidar E6 dentro de su DB::transaction ni cambiar deleteChampionship/deleteSeason o generadores. |
| **B. Scope/locks** | Construir `CompetitionDestructionScope::category((int) $category->id)` desde identidad, sin transportar queries. Dentro de E6, releer/bloquear la categoría por ID, confirmar existencia y ejecutar guard oficial. `CompetitiveHistoryEvidenceReader::read($tx, $scope)` adquiere/revalida los locks completos mediante el contexto. En container category su prefijo no toma Championship X tardío. |
| **C. Evidencia/evaluación** | El mismo callback llama `reader->read` y `CompetitiveHistoryProtection::evaluate($tx, $evidence, $scope)`; usar evaluation vigente, sin caché, devolución de permiso ni intervalo entre validación y DELETE. Mantener precedencia DENY_PROTECTED sobre DEFER_PRODUCT. |
| **D. Guard oficial vigente** | Dentro de esa raíz, antes de decidir E6, conservar `lockAndGuardCategories(..., CATEGORY_DELETE)` y el rechazo de cualquier versión oficial. No llamar sin revisión al helper privado completo **antes** del lector: adelantaría rounds/entries a la lectura/bloqueo de todo oficial. C1.1-B deberá separar estrechamente la parte de guard de categoría del bloqueo restante, conservando la secuencia antigua para ancestros fuera de su alcance. |
| **E. DELETE C1.1-B** | Sólo después del guard y ALLOW_CORE en el callback, sobre Category recién leída/bloqueada; reutilizar `deleteAndCleanup` para sus comprobaciones y registro de portadas. No borrar manualmente hijos ni quitar constraints para evitar 1451. La implementación concreta y sus tests siguen pendientes. |
| **F. Referencias previas** | Inicializar sesión web/SPA, handler database, autenticación/usuario activo y el cache/RateLimiter de middleware antes de entrar, y guardar sesión después de salir; nunca usarlos para SQL dentro del callback. Resolver previamente los servicios de dominio/media (auditados sin Connection permanente) es admisible. No usar dentro un presence verifier/queue/cache/batch construido antes si captura manager/Connection original. Las referencias DB que use el callback se resuelven dentro; si crea drivers database de queue/cache/batch, caducan/liberan al salir y no se exportan. No resolver un handler de sesión nuevo dentro ni purgar el que está atendiendo la petición. |

Efectos FK confirmados, incluyendo **G**:

- Se eliminan entries, registrations, rounds y sus matches/reportes/requests por
  CASCADE; las retiradas y evidencia antigua también tienen cascadas. Esto no
  ejecuta guards ni eventos individuales. Deben bloquearse antes por evidencia.
- `teams.category_id` pasa a NULL; **equipos, miembros, jugadores y usuarios
  sobreviven**. No convertir el borrado de categoría en borrado de equipo.
- `game_matches.home_entry_id/away_entry_id` pueden provocar DELETE de partidos
  en otra categoría; `winner_entry_id` puede ponerse a NULL en un partido ajeno.
  `previous_winner_entry_id` puede borrar evidencia ajena. El lector rechaza
  incoherencia/entrantes antes de destruir; no persigue mutex ajenos tardíamente.
- Una entry de otra categoría que apunta a un equipo propio es una referencia
  cruzada a inspeccionar, aunque el SET NULL del equipo no borre esa entry.
  También se rechazan fuentes oficiales por valor ajenas, no cubiertas por FK.
- `championship_registration_requests.suggested_category_id` se pone a NULL,
  incluso en una solicitud de otro campeonato: la solicitud y sus pagos
  **sobreviven**. El lector bloquea suggestions y observa su ancestro sin X
  tardío. DE-2 clasifica solicitudes que borraría un **ancestro**; no hay que
  reclasificar pagos supervivientes como si categoría los borrase. Los cambios
  de pago del controlador administrativo no se serializan sólo por el padre:
  preservar los locks de filas de §9.6 cuando se integren ancestros, fuera de B.
- Oficiales, manifests, observaciones y revisiones RESTRICT protegen sus hechos;
  genesis sola CASCADE. Mantener esas FK y ADR-063, sin reparar ni purgar.

**H. Respuestas futuras:** conservar 204 y redirect/success sólo tras éxito real;
DENY_PROTECTED debe producir conflicto de dominio estable, conservando primero
los mensajes oficiales actuales. DEFER_PRODUCT exige N-1 A: rechazo atómico,
JSON administrativo pertinente 409 con `data: null` y «Los datos existentes
requieren revisión administrativa antes de eliminar este elemento»; Blade error
visible sin success. `bootstrap/app.php` ya renderiza las tres excepciones de
bloqueo existentes con `expectsJson() ? 409 JSON : back()->with('error', ...)`;
no existe aún excepción/rendering DEFER_PRODUCT ni mapping técnico E6.
Las vistas `admin/categories/index` y `show` muestran `session('error')`.

Binding/ausencia bajo lock: 404 negociado, no denegación ni éxito. Un fallo
SQL/FK/esquema/integridad inesperado es técnico, nunca «sin historia» ni una
clasificación indiscriminada de 1451: reportar en servidor y feedback genérico
sin SQL/paths/cadenas causales. JSON pertinente 500; Blade feedback genérico
controlado según §10.2. `committed` con error post-ACK debe conservar ese estado
al informar, sin afirmar cero cambios ni invitar a repetir; `commit_uncertain`
requiere revisión y no retry automático. No se implementa ninguno de esos mappings.

La API usa `expectsJson`, no sólo prefijo URL. `SpaSessionMode` añade Accept JSON
al seleccionar sesión; fuera de ese modo permanecen negociación HTML/redirect
cuando proceda. Verificar en B Accept JSON, ausente, `*/*`, HTML y AJAX, además de
sesión SPA on/off. No cambiar globalmente el handler por prefijo.

**I. Tests existentes que B deberá adaptar:**
`AdminCategoryTest::test_admin_can_delete_an_empty_category`, el CRUD de
`AdminCompetitionApiTest`, casos category de `CompetitionImageTest` y
`ResponsiveUploadLifecycleTest`: API e imagen de competición usan RefreshDatabase;
AdminCategory y ResponsiveUploadLifecycle ya usan DatabaseTruncation. Adaptar
los primeros al nuevo requisito de raíz y revisar los segundos manteniendo su
limpieza para no contaminar otras clases RefreshDatabase. Preservar los casos championship/
season, no ampliarlos incidentalmente. La expectativa de borrado de retiradas de
`CategoryEntryWithdrawalPersistenceTest::test_category_deletion_keeps_its_cascading_policy_for_withdrawal_evidence`
debe pasar a rechazo íntegro. Revisar sólo la parte category de
`OfficialResultMutationGuardTest` (vigente/reopened), y distinguir ensayos SQL
puro de `LeagueProvenancePersistenceTest`/`GameMatchResultRevisionPersistenceTest`:
los tests del esquema no se convierten en autorización de endpoint ni se
reescriben sus políticas físicas.

**J. Tests destructivos nuevos requeridos en B/D:** D01/D02 reales preparatorios
sin/con genesis y fixtures sin uso (P1/P2), equipos/miembros y suggestions
supervivientes; cada motivo protegido y DEFER_PRODUCT aplicable, precedencia
oficial, ausencia antes/después de binding, permisos/CSRF/negociación y flash
visible; snapshots íntegros de DB y media para todo rechazo; fallos antes/después
de DELETE y registro de cleanup; fallo post-ACK/ACK incierto sin replay;
conexiones/session/cache reales y segunda petición del proceso. Carreras de DELETE
contra report/withdrawal/reschedule/oficialización/generación y referencias
cruzadas CASCADE/SET NULL, locks reales, callback counts y observación independiente.
No se acreditan estas operaciones por los ensayos de UPDATE del núcleo.

### 20.6 Verificación y gates de salida

Foco final C1.1-A/E6/Stage 2/media/harness: **302 tests / 3.897 aserciones,
52,29 s, exit 0**, MariaDB **11.4.10-MariaDB-ubu2404** desechable. Los resultados
completos, comandos, exit codes e integridad se registran en
[testing C1.1-A](05-testing.md#g03-e6-c11-a--prerrequisitos-y-auditoría-de-integración).
Suite backend oficial plana: **3.553 tests / 29.624 aserciones, 288,88 s,
exit 0**, presupuesto original **256 MB**. Pint/lint de nueve PHP y diff-check
PASS. Comparación exhaustiva contra HEAD: **51/51 protegidos intactos**, ADR-062/063
(doc07 íntegro), Stage 2, controllers/borrado y generadores sin cambios; 1.566
archivos fuera de la allowlist idénticos byte a byte.
El inventario de C1.1-A es de doce archivos: dos excepciones, cuatro servicios
E6, tres tests y estos tres documentos. Sin cambios frontend/knowledge: no se
cambia API, presentación ni reglas editoriales/deportivas.

P1/P2 y N-1 A siguen APPROVED; DE-1/DR-1/DE-2 finales, DM-2/DM-3 siguen PENDING;
manifest conserva su protección ADR-063. El evaluador permanece
ALLOW_CORE / DENY_PROTECTED / DEFER_PRODUCT sin HTTP. C1.1-B necesita autorización
propia, integración/test de N-1 A, lifecycle de sesión y evidencia de DELETE real.
C1.1-C/D y E6-D conservan gates de concurrencia/destrucción; C2 no se implementa.
LC-2/LC-3, LC-5/LC-6 y N-L3 mantienen sus límites explícitos. No se prueba runtime
remoto, corutinas ni pérdida real de red; c2/c2b requieren despliegue previo
expresamente autorizado para E6 remoto. DM-2 sigue hard prerequisite de c3.
No hay DDL nuevo/migración, borrado operacional de categorías, modificación de
controllers/servicios de borrado/generadores, reparación histórica ni Git de
escritura. La suite oficial sí ejecuta sus regresiones existentes en DB temporal;
no se ejecuta un DELETE de categoría ad hoc ni se añade uno en este bloque.

**GO WITH CONDITIONS para auditoría independiente C1.1-A**, con los gates
anteriores conservados; no GO operacional C1.1 ni autorización C1.1-B/C/D/remota.

Inventario exacto C1.1-A (9 modificados, 3 nuevos; `+` indica nuevo):

- + [CompetitionCleanupFailureException.php](../backend/app/Exceptions/CompetitionCleanupFailureException.php).
- [CompetitionTransactionFailureException.php](../backend/app/Exceptions/CompetitionTransactionFailureException.php).
- [CompetitionConnection.php](../backend/app/Services/CompetitionHistory/CompetitionConnection.php).
- [CompetitionDestructiveTransaction.php](../backend/app/Services/CompetitionHistory/CompetitionDestructiveTransaction.php).
- [CompetitionServiceReferences.php](../backend/app/Services/CompetitionHistory/CompetitionServiceReferences.php).
- [CompetitionTransactionsManager.php](../backend/app/Services/CompetitionHistory/CompetitionTransactionsManager.php).
- + [CompetitionCleanupOutcomeTest.php](../backend/tests/Feature/CompetitionCleanupOutcomeTest.php).
- + [CompetitionExternalConcurrencyTest.php](../backend/tests/Feature/CompetitionExternalConcurrencyTest.php).
- [CompetitionNestedTransactionTest.php](../backend/tests/Feature/CompetitionNestedTransactionTest.php).
- [05-testing.md](05-testing.md).
- [39-competitive-history-deletion-guards.md](39-competitive-history-deletion-guards.md).
- [CURRENT_STATE.md](CURRENT_STATE.md).

## 21. E6-C1.1-B0 — Diagnóstico de compensación y atribución del rollback

**Remediación focal A1/A2, sin integración operacional.** Preflight obtenido de
Git: `develop @ 577c02cf7f07e30259fcf3fb6d274ac3fcff6c87`, índice y árbol limpios;
E6-C1.1-A commiteado en ese HEAD, con E6-B y C1.0 en su ascendencia. La auditoría
posterior de Claude identifica A1 (compensación perdida) y A2 (1213 externo
confundido con evidencia E6). Este apartado complementa §20: conservar el outcome
ante release fallido no acreditaba aún estas dos garantías. No se implementa
C1.1-B operacional, ningún endpoint, N-1 HTTP/Blade ni borrado de categoría.

### 21.1 A1 — Compensaciones fallidas conservadas

El manager temporal E6 sigue desprendiendo registros **antes** de compensar,
recorriendo los registros del nivel más profundo al padre y los callbacks de
cada registro en su orden de registro. Intenta todos una sola vez y sigue
propagando el primer fallo hacia Laravel; ahora conserva además **todos** los
fallos en una lista ordenada. Cada entrada tiene `connection`, `level`, `callback`
(índice del callback en su registro) y `exception` (Throwable original). Los
índices se pueden repetir entre niveles sin sobrescribir diagnósticos. La lista
pertenece a una sola unidad, no se borra al desprender registros y no habilita
repetición ni mutación del manager retirado.

El coordinador ya no descarta las excepciones de compensación. Sincroniza
Connection y manager en pasos independientes; si el primero lanza, el segundo
puede finalizar los registros restantes sin reproducir los ya desprendidos.
Recoge la lista incluso si un caller capturó el fallo anidado. Después de un
rollback PDO reconocido, el resultado sigue siendo `rolled_back`, aunque fallen
una o varias compensaciones o una restauración. Una compensación de trabajo
abierto por un callback después del ACK original tampoco cambia `committed`.

Se amplía **la misma** `CompetitionTransactionFailureException`, manteniendo los
argumentos previos y añadiendo parámetros opcionales:

| Campo | Interpretación interna |
| --- | --- |
| `outcome` | Resultado DB autoritativo/conservador existente; nunca derivado del éxito de Storage. |
| `databaseError` | Errno de la causa DB seleccionada; no prueba por sí solo que E6 fuera la víctima. |
| `databaseErrorSource` | `e6_connection` sólo si se observó en la frontera PDO de consultas E6; `unattributed` si procede de otra cadena sin esa atribución; NULL si no hay errno. |
| `compensationFailures` | Lista completa y ordenada de fallos afterRollBack, con ubicación y Throwable, separada de los fallos DB. |
| `rollbackFailure` | Throwable de la tentativa física de rollback del coordinador, si lanza; no se usa para un fallo de media. NULL no equivale por sí solo a rollback reconocido. |
| `cleanupFailures` | Fallos de sincronización/restauración/release; conserva el contrato LC-4 y los errores agrupados de release. |
| `previous` | Excepción de operación completa, eventualmente bajo el envoltorio tipado existente; conserva identidad y cadena causal. Los fallos adicionales van en sus campos, sin sustituirla. |

Si compensación y restauración son correctas, una excepción ordinaria raíz se
propaga idéntica, como antes. Con compensación fallida se devuelve el contrato
tipado incluso si la causa de operación era una RuntimeException ordinaria.
No hay jerarquía de excepciones paralela, catch global, retry, reconexión ni
reintento automático de compensación.

**Media:** los ensayos con `ResponsiveMediaLifecycle` usan un set preparado y
almacenado realmente en Storage fake, anidación/registro real de callbacks y
una inyección explícita en `ResponsiveMediaStorage::deleteSet` para que el fallo
alcance el callback. Sin inyección se elimina el set nuevo; con excepción
inyectada se conserva, se diagnostica y no se repite la compensación. En ambos
casos un PDO MariaDB independiente confirma la reversión de la referencia DB.
No se altera el contrato best-effort de deleteSet que registra warnings por
fallos de adaptador; esos fallos internos no se convierten en excepciones nuevas.
No se acredita atomicidad DB/storage, recuperación automática ni comportamiento
S3 por usar Storage fake.

### 21.2 A2 — Atribución del 1213 separada de LC-7

Laravel instalado sigue siendo 12.69.0. Se inspeccionó además
`Connection::run/runQueryCallback`: los hooks beforeExecuting y el evento
QueryExecuted están **fuera** del callback que ejecuta la consulta PDO. Capturar
una QueryException en `run` no distingue esos orígenes. Tampoco bastan su
connectionName, errorInfo, SQLSTATE ni mensaje: pueden proceder de otro adaptador.

`CompetitionConnection` conserva ahora una referencia separada al primer error
DB visto en `runQueryCallback`, sólo durante protección, con PDO idéntico al
pin y una causa PDOException en la excepción que envuelve Laravel. Los errores
de hooks/listeners y las excepciones externas de LC-7 conservan la invalidación
irreversible, pero **no rellenan esa evidencia DB**. El manager sigue sin poder
reproducir una transacción anidada. No se debilitan N-L1, M-C1, RC ni las
comprobaciones de nivel, PDO, contexto y lifetimes.

El coordinador intenta `rollBack()` sobre el PDO capturado si éste informa una
transacción activa. Su ACK permite `rolled_back` incluso si la excepción era
externa. Si PDO ya no informa transacción, la inferencia de rollback por 1213
requiere `databaseErrorSource=e6_connection`; la mera marca de integridad LC-7
no sirve. Un 1213 externo conserva su errno y Throwable con origen
`unattributed`, sin afirmar que MariaDB revirtió E6.

| Situación observada por el coordinador | Resultado y compensación raíz |
| --- | --- |
| Excepción externa, raíz E6 todavía activa y rollback PDO reconocido | `rolled_back`; compensar una vez. |
| 1213 propio atribuido a consulta E6, PDO sin transacción tras el fallo InnoDB | `rolled_back` por evidencia del servidor atribuible; compensar una vez. |
| Excepción externa, PDO sin transacción y sin ACK de finalización propia | `rollback_unconfirmed`; no inferir víctima InnoDB ni publicar compensación raíz por un 1213 ajeno. |
| PDO no disponible o rollback que lanza sin resultado acreditado | `rollback_unconfirmed` antes de COMMIT, con `rollbackFailure`; no reconectar ni publicar compensación raíz confirmada. |
| Fallo durante intento de COMMIT, sin ACK y sin rollback reconocido | `commit_uncertain`; no sustituirlo por rollback por código externo. |
| COMMIT original reconocido, después falla trabajo/callback/compensación | `committed`; conservar diagnóstico separado, nunca repetir la operación original. |

La etiqueta refleja lo que acredita la unidad, no información privilegiada del
harness. Una prueba puede observar después que KILL revirtió las filas, o que
un COMMIT raw inyectado las hizo durables; eso no autoriza al coordinador a
inventar un ACK que no recibió. Los callbacks anidados ya invocados por la rama
Laravel LC-7 no se repiten ni se confunden con una compensación raíz confirmada.

### 21.3 Interacción A3/A4 y LOW conservados

- **A3, LOW preexistente:** en la rama ordinaria de handleTransactionException,
  un callback de rollback anidado puede sustituir la excepción de aplicación.
  Preservarla resulta inseparable del requisito A1 de conservar la operación
  original. La corrección local E6 detecta que al delegar a Laravel aparecieron
  fallos nuevos de compensación y una excepción propagada distinta; retiene
  aquella causa de operación para la salida raíz. La propagación inmediata de
  Laravel al caller anidado permanece igual, y las compensaciones quedan en la
  lista. No se modifica el framework ni su handling global; una excepción
  ordinaria con savepoint/compensación correctos sigue sin invalidar la raíz.
- **A4, NIT/LOW conservado:** `release()` usa `queue.<nombre>` y
  `queue.connection` para un paso de binding; el nombre de driver `connection`
  puede colisionar en el registro de errores. No se modifica ese helper en B0.
  Los nuevos fallos de compensación usan una lista, no un mapa por nombre;
  sus índices repetidos en niveles distintos no sobrescriben entradas.
  `rollback_synchronization` y `rollback_records` son pasos separados de los
  pasos de restauración LC-4. No se afirma haber corregido la colisión antigua.

LC-2/LC-3, LC-5/LC-6 y N-L3 conservan los límites de §19/§20: ayudas que capturan
SQL, diagnóstico PDO tras deadlock, wrappers previos/custom, sesión, registros
obsoletos y corutinas. B0 no añade una promesa de recuperación de PDO después de
1213 sin diagnóstico ni una prueba real de pérdida de ACK por red.

### 21.4 Evidencia, inventario y salida

Los tests nuevos separan compensación correcta, fallo único, múltiples fallos,
fallo junto a SQL 1054 real, compensación anidada, media y trabajo post-ACK. La
matriz de atribución usa QueryException 1213 construida (incluso con nombre
`mariadb`) y DomainException concurrente con raíz activa, rollback raw, COMMIT
raw, KILL CONNECTION y fallo en TransactionCommitting; añade errores externos
en hooks antes/después de una consulta. Las manipulaciones raw son **inyecciones
prohibidas a callers**, no funcionalidades nuevas. Persistencia verificada con
observador MariaDB independiente, no inferida de Storage fake ni del mensaje.

La regresión de `CompetitionNestedTransactionTest` conserva los 1213 reales de
dos procesos y los 1205 reales por lock, y comprueba explícitamente atribución
`e6_connection`. El 1213 real usa el diagnóstico PDO existente; su limitación
LC-3 permanece declarada. No llamar «deadlock real» a la matriz de errores
construidos, ni «pérdida de red» a COMMIT raw seguido de una excepción.

Resultados finales, comandos exactos, logs completos, exit codes, versión
MariaDB, memoria e integridad: [testing B0](05-testing.md#g03-e6-c11-b0--remediación-focal-a1a2).
El runner completo conserva las regresiones destructivas existentes en su DB
desechable; no se introduce ni ejecuta un DELETE operacional/ad hoc nuevo.
P1/P2 y N-1 A siguen APPROVED; DE-1/DR-1/DE-2/DM-2/DM-3 PENDING, manifest protegido
por ADR-063. Evaluador y contratos HTTP permanecen iguales. Integración C1.1-B,
N-1/T51 y pruebas destructivas concurrentes siguen pendientes y requieren su
propio bloque autorizado. Frontend/knowledge sin cambios, al no cambiar API,
reglas deportivas, presentación ni fuente editorial.

Inventario B0 (**12 archivos: 10 modificados y 2 nuevos**, sin jerarquía nueva):

- [CompetitionTransactionFailureException.php](../backend/app/Exceptions/CompetitionTransactionFailureException.php).
- [CompetitionConnection.php](../backend/app/Services/CompetitionHistory/CompetitionConnection.php).
- [CompetitionDestructiveTransaction.php](../backend/app/Services/CompetitionHistory/CompetitionDestructiveTransaction.php).
- [CompetitionTransactionsManager.php](../backend/app/Services/CompetitionHistory/CompetitionTransactionsManager.php).
- [CompetitionRollbackDiagnosticsTest.php](../backend/tests/Feature/CompetitionRollbackDiagnosticsTest.php) — nuevo.
- [CompetitionRollbackAttributionTest.php](../backend/tests/Feature/CompetitionRollbackAttributionTest.php) — nuevo.
- [CompetitionAfterCommitTest.php](../backend/tests/Feature/CompetitionAfterCommitTest.php).
- [CompetitionServiceLifetimeTest.php](../backend/tests/Feature/CompetitionServiceLifetimeTest.php).
- [CompetitionNestedTransactionTest.php](../backend/tests/Feature/CompetitionNestedTransactionTest.php).
- [05-testing.md](05-testing.md).
- [39-competitive-history-deletion-guards.md](39-competitive-history-deletion-guards.md).
- [CURRENT_STATE.md](CURRENT_STATE.md).

Foco final **324 PASS / 4.289 aserciones, 50,50 s, exit 0**, sobre MariaDB
**11.4.10-MariaDB-ubu2404**, runner oficial y 256 MB. Incluye Stage 2/concurrencia,
media y harness protegido. Pint/lint de nueve PHP y diff-check PASS. Verificación
exhaustiva contra el baseline real: **1.568 archivos fuera de la lista autorizada
idénticos byte a byte**, incluidos los 51 protegidos y doc07 íntegro (ADR-062/063),
controllers, servicio de borrado, rutas, generadores, schema, rankings y Stage 2.

Suite backend oficial plana: **3.575 PASS / 30.016 aserciones, 276,82 s, exit 0**,
con el límite original **256 MB** (imagen verificada: PHP 8.2.32/256M).
Stack temporal retirado. HEAD e índice intactos; los doce archivos son el único
delta autorizado, sin Git de escritura ni remotos.

**A1 RESOLVED / A2 RESOLVED localmente. GO WITH CONDITIONS para auditoría
independiente focal B0**, manteniendo A4 LOW/NIT y los límites/gates explícitos
anteriores. A3 sólo recibe la conservación de causa inseparable de A1; el manejo
global Laravel permanece intacto. C1.1-B operacional, N-1/T51 y los ensayos de
DELETE/concurrencia destructiva no están implementados ni activos. Este bloque
termina en A1/A2; no concede GO de integración ni de despliegue.

## 22. E6-C1.1-B0.1 — Procedencia en StatementPrepared y excepciones distintas

**Sólo B0-1/B0-2, sin integración operacional.** Baseline Git real:
`develop @ 3520f51b61eb504ea7a0745e75edcfe44f7c2256`, índice y árbol limpios.
E6-A, E6-B, C1.0, C1.1-A y B0 están en su ascendencia. B0 está commiteado en ese
HEAD. El usuario facilitó durante el bloque el informe completo
`galotxas_E6-C1.1-B0_auditoria_independiente_20261122.md`, leído íntegramente;
SHA-256 `e9dc429883a95583f1ec08e7595a3dac0c9db84b10c1d41adfe51d545397a8fa`.
Audita el árbol B0 antes de su commit (base 577c02c), ahora contenido en el
baseline commiteado 3520f51. Sus §§4/6 confirman B0-1/B0-2; §7 mantiene A3 resuelto
en la salida raíz y A4 pendiente, y §13 conserva los gates operacionales.
Este apartado precisa y supersede las garantías insuficientes de §21 en esos
puntos, conservando su evidencia histórica. No implementa C1.1-B operacional,
N-1 HTTP/Blade ni ningún borrado nuevo.

### 22.1 B0-1 — Preparación no equivale a procedencia SQL

Se inspeccionó **Laravel 12.69.0** instalado:
`Connection::select/selectResultSets/cursor/prepared/runQueryCallback` y
`QueryException::__construct`. `prepared()` configura el fetch mode y despacha
`StatementPrepared` **dentro** del callback de consulta. `runQueryCallback`
intercepta Exception y la envuelve en una nueva QueryException. Esta clase
**hereda de PDOException** y copia errorInfo de su causa PDOException; por ello
un listener que lance QueryException o un PDOException directo puede producir
un envoltorio con 1213 indistinguible por tipo/código/nombre de un fallo PDO.
La condición B0 de «causa PDOException dentro de runQueryCallback» no bastaba.

`CompetitionConnection::prepared` añade una frontera local: si el hook de
preparación propaga un Throwable, registra **su identidad** en un WeakMap y lo
relanza sin sustituirlo. Cuando Laravel envuelve ese mismo objeto,
`runQueryCallback` excluye ese origen de `databaseFailure`. El mapa no mantiene
vivas excepciones que ya no se usen, no guarda estado global y pertenece sólo
a la Connection temporal. Se conserva el pin PDO y la marca de protección.
No se atribuye SQL por nombre de conexión, por texto ni por errno 1213 aislado.
Excluir sólo QueryException de la causa PDO no cubriría el PDOException directo
que un listener puede lanzar; la frontera por identidad cubre ambos casos.

La exclusión es deliberadamente conservadora para cualquier fallo que atraviese
`prepared`, incluido un fallo de configuración del statement: no equivale a
prueba de ejecución/rollback del statement por MariaDB. La preparación PDO que
ocurre antes de entrar en ese hook y la ejecución posterior conservan su
atribución cuando satisfacen la frontera E6 existente. Una preparación y un
listener correctos no invalidan consultas posteriores. Actualizar Laravel o
admitir wrappers/custom requiere revisar estas fronteras; no se promete
procedencia universal para callbacks o PDO externos prohibidos al caller.

La invalidación de integridad de `run` sigue siendo irreversible aunque el
caller capture el error; escritura, COMMIT y retorno normal no recuperan la
unidad. El coordinador sigue intentando rollback legítimo si PDO informa raíz
activa. Un ACK permite `rolled_back`; un 1213 del listener sin ACK no permite
inferirlo y conserva `rollback_unconfirmed` o `commit_uncertain` según la fase.
Un COMMIT reconocido permanece `committed`. No se cambian las reglas de ACK,
no se hace replay, reconexión ni recuperación especulativa.

**Listeners reales:** búsqueda en app/bootstrap/routes/providers sin registros
StatementPrepared y comprobación del dispatcher de la aplicación arrancada:
**0 listeners**, incluidos comodines resueltos. La prueba añade listeners sólo
a un dispatcher clonado para la Connection temporal y los retira en finally;
verifica identidad/listeners del owner y ejecuta otra unidad sana. No se altera
el registro global de eventos ni se atribuyen los listeners inyectados a la app.
La ausencia local no acredita configuración de extensiones remotas.

### 22.2 B0-2 — Causa original y salida posterior accesibles

El selector B0 `compensatedOperationFailure() ?? $exception` mantenía la causa
original de una compensación anidada, pero podía ocultar una excepción distinta
que el caller lanzase después. Se conserva el `previous` anterior por
compatibilidad y se añade un argumento opcional al mismo contrato tipado:
**`operationFailures: list<Throwable>`**.

El coordinador recoge, antes de crear sus envoltorios, la causa original y luego
la excepción que abandona la raíz, si es un objeto distinto. La comparación es
por identidad; relanzar el mismo objeto produce una sola entrada. Si la segunda
excepción ya envuelve la primera, se conservan sus identidades y cadena existente,
sin duplicar entradas ni alterar `previous`. No se conectan artificialmente
las dos cadenas, no se mutan las excepciones y no se incluye el nuevo envoltorio
dentro de su propia lista. Los consumidores anteriores siguen viendo el mismo
contrato/causa y los nuevos pueden inspeccionar ambas excepciones en orden.

`compensationFailures`, `rollbackFailure` y `cleanupFailures` siguen separados,
conservan sus objetos y no se usan como sustitutos de la excepción posterior.
Los envoltorios finales transportan la misma lista de operación sin volver a
insertar sus envoltorios internos. Si sólo falla cleanup después de una operación
correcta, la lista de operación está vacía. Un rollback reconocido sigue
`rolled_back`; añadir diagnóstico no lo vuelve incierto. No se repite ninguna
transacción, callback ni compensación. La lista no pretende registrar toda
excepción intermedia capturada dentro de código de aplicación que no sale de
las fronteras observadas.

### 22.3 Pruebas y evidencia de procedencia

- `CompetitionStatementPreparedAttributionTest`: QueryException construida con
  nombre `mariadb` y causa PDOException/1213, PDOException directo/1213 y
  QueryException obtenida de **otra conexión real** mediante SIGNAL controlado.
  Cada variante se lanza desde StatementPrepared con raíz activa, COMMIT raw,
  rollback raw o KILL inyectados. Se comprueban envoltorio Laravel, identidad de
  causa, origen unattributed, latch, rechazo de continuación, callbacks, limpieza
  de listeners y persistencia desde PDO independiente. SIGNAL externo no es un
  deadlock InnoDB ni evidencia sobre E6; los límites raw son inyecciones prohibidas
  al caller. No se prueba pérdida de red durante COMMIT.
- Un SELECT FOR UPDATE bloqueado produce **1205 InnoDB real** después de que un
  listener StatementPrepared correcto se haya ejecutado. Conserva e6_connection,
  rollback reconocido y cero persistencia parcial observada independientemente.
- La regresión mantiene los **1213 reales** de dos procesos y 1205 reales de
  CompetitionNestedTransactionTest con su atribución correcta, además de los
  casos externos y de ACK del bloque B0. La lectura diagnóstica después de 1213
  sigue refrescando PDO; no se elimina la limitación LC-3.
- `CompetitionOperationExceptionsTest`: compensación anidada fallida seguida de
  excepción de aplicación distinta, con/sin cleanup fallido, y con KILL real del
  harness. Comprueba ambas identidades y causas, orden, separación de los tres
  canales diagnósticos, deduplicación al relanzar y cadenas acíclicas. Una segunda
  excepción que envuelve la primera conserva ambas. DB observada independientemente;
  compensaciones una vez y unidad posterior sana. KILL se retira fuera de la
  unidad fallida; no hay reconexión E6 automática.

### 22.4 Inventario y gates conservados

Ocho archivos, **seis modificados y dos nuevos**:

- [CompetitionConnection.php](../backend/app/Services/CompetitionHistory/CompetitionConnection.php).
- [CompetitionDestructiveTransaction.php](../backend/app/Services/CompetitionHistory/CompetitionDestructiveTransaction.php).
- [CompetitionTransactionFailureException.php](../backend/app/Exceptions/CompetitionTransactionFailureException.php).
- [CompetitionStatementPreparedAttributionTest.php](../backend/tests/Feature/CompetitionStatementPreparedAttributionTest.php) — nuevo.
- [CompetitionOperationExceptionsTest.php](../backend/tests/Feature/CompetitionOperationExceptionsTest.php) — nuevo.
- [05-testing.md](05-testing.md).
- [39-competitive-history-deletion-guards.md](39-competitive-history-deletion-guards.md).
- [CURRENT_STATE.md](CURRENT_STATE.md).

Comandos, logs completos, exit codes, hashes y resultados:
[testing B0.1](05-testing.md#g03-e6-c11-b01--procedencia-y-diagnóstico-final).
Se conserva el runner oficial plano a 256 MB sobre MariaDB 11.4 desechable.
Sin cambios del manager de transacciones, release, servicios de borrado,
controllers/rutas, generadores, Stage 2, SQL/schema/migraciones, digests o rankings.
Frontend/knowledge revisados sin impacto: no cambia API ni contenido editorial.

A4 sigue LOW/NIT; LC-2/LC-3/LC-5/LC-6/N-L3 y los gates de listeners nuevos,
sesión/wrappers y runtime remoto permanecen. P1/P2 y N-1 A APPROVED, políticas
finales DE-1/DR-1/DE-2/DM-2/DM-3 PENDING, manifest protegido por ADR-063. Evaluador
tri-state sin HTTP. No hay conformidad operacional C1.1, integración N-1/T51,
c3, backfill, reparación, purga, Git de escritura ni operaciones remotas. El
runner completo conserva sus pruebas destructivas históricas en DB temporal;
no se añade ni ejecuta un borrado operacional/ad hoc nuevo. La auditoría §13
mantiene para C1.1-B el mapping por outcome/campos, N-1/T51/negociación SPA,
404 bajo lock, DELETE con snapshots DB/media y carreras D01/D02. El bypass
por ancestros CASCADE y D07/D09 siguen fuera de ese bloque, sin modificarlos aquí.

Foco final: **343 PASS / 4.763 aserciones, 53,33 s, exit 0**, MariaDB
**11.4.10-MariaDB-ubu2404**, 256 MB. Pint/lint de cinco PHP y diff-check PASS.
Comparación exhaustiva contra el baseline: **1.574 archivos fuera de la lista
autorizada idénticos**, incluidos los 51 protegidos y ADR-062/063 (doc07 completo).
Los cinco PHP conservan sus hashes de la ejecución focal.

**Incidencia de verificación conservada:** la primera suite completa dio un fallo
de restauración del harness protegido tras KILL: GET_LOCK B2.c2 no disponible,
**1 fallo / 3.593 PASS, 271,88 s, exit 2**. No se observó el propietario del lock
ni se estableció la causa raíz; no se presenta como fallo ambiental demostrado.
Sus seis variantes pasan después aisladas (**6 / 126, 1,79 s, exit 0**), con
fuentes/configuración protegidas intactas. El PASS no elimina la observación;
seguimiento y logs en testing B0.1, junto a la repetición completa separada.

La segunda suite completa conservó otro fallo, con el harness ya en PASS:
**1 fallo / 3.593 PASS, 272,11 s, exit 1**. Una aserción de
ResultRevisionRegenerationFailureTest encontró `1451` en todo el HTML; el log
abreviado no localiza la coincidencia. No se afirma que sea una coincidencia
inocua ni una fuga demostrada: causa sin establecer. Las cuatro variantes pasan
al revalidarse con captura temporal (**4 / 63, 1,18 s, exit 0**), sin coincidencias
en las respuestas nuevas. El helper diagnóstico se retiró y ninguna suite
completa lo usa. Tests/controllers/generadores intactos; evidencia y límites en
testing B0.1. Ambos fallos originales permanecen como observaciones separadas.

**Aceptación final B0.1:** suite backend plana **3.594 PASS / 30.490 aserciones,
276,53 s, exit 0**, límite original **256 MB**, sin bootstrap auxiliar. Los tests
que fallaron en los dos intentos anteriores pasan esta vez, sin cambiar ningún
PHP ni configuración; ambas observaciones y su incertidumbre permanecen en el
registro de testing. Stack temporal retirado, HEAD e índice intactos.

**B0-1 RESOLVED / B0-2 RESOLVED localmente. GO WITH CONDITIONS para auditoría
independiente focal**, condicionada a revisar el diff y el seguimiento de las dos
incidencias de verificación sin causa establecida, además de conservar los gates
anteriores. No es GO operacional C1.1-B, N-1/T51, ancestros/generadores ni remotos.
Este bloque termina exclusivamente en B0-1/B0-2.

## 23. E6-C1.1-B — Integración local del borrado directo de categoría

**Alcance autorizado: sólo D01/D02. LOCAL ONLY / NOT DEPLOYABLE.** Baseline
verificado `develop @ 7bfaaa84f4b6c1a7015d34b077c7d4e8ff2139b0`, B0.1
commiteado, índice/árbol inicialmente limpios, con E6-A/B/C1.0/C1.1-A/B0 en
ascendencia. Las secciones anteriores conservan la evidencia de sus respectivos
bloques; sus menciones a C1.1-B pendiente se actualizan únicamente para D01/D02
mediante esta sección. No se declara E6-C1.1 completo ni se habilitan remotos.

### 23.1 Servicio, scope, precedencia y DELETE atómico

Ambos destroy mantienen `OfficialResultProtectedDeletionService::deleteCategory`
como entrada pública. Sólo ese método sustituye su DB::transaction por
`CompetitionDestructiveTransaction::run`; no hay raíz ambient, retry ni una
transacción entre permiso y DELETE. La raíz sigue siendo exclusiva READ
COMMITTED, sobre el PDO fijado, con restauración/lifetime y contrato tipado B0.1
intactos. El método recibe el modelo sólo como identidad y construye
`CompetitionDestructionScope::category(id)`. Dentro de E6:

1. Category por PK `FOR UPDATE/findOrFail`: estado autoritativo y ausencia 404.
2. Guard oficial CATEGORY_DELETE: primero vigente, después cualquier oficial
   incluido reopened, conservando las dos excepciones y mensajes anteriores.
3. `CompetitiveHistoryEvidenceReader::read($tx, $scope)` y
   `CompetitiveHistoryProtection::evaluate($tx, $evidence, $scope)`, sin caché.
   Se conserva el orden completo del lector, sin Championship X tardío.
4. DENY_PROTECTED/DEFER_PRODUCT lanzan `CategoryDeletionConflictException` con
   la decisión diferenciada. Sólo ALLOW_CORE llega a `assertEvidence` y
   `deleteAndCleanup` sobre la fila recién bloqueada y su portada actual.
5. DELETE Eloquent y registro del cleanup media dentro de esa misma unidad;
   COMMIT/ROLLBACK y callbacks exclusivamente por el coordinador E6.

El helper privado separa estrechamente el guard oficial de los locks de
rounds/matches/entries/teams. deleteChampionship y deleteSeason conservan sus
cuerpos y la secuencia anterior de ese helper; **siguen siendo bypasses E6**.
No se añaden borrados de hijos ni se desactivan FK/CHECK. Las excepciones de
aplicación ordinarias que E6 propaga tras rollback confirmado se normalizan al
contrato tipado existente con rolled_back; un fallo previo a entrar en callback
no acredita rollback y queda rollback_unconfirmed. No se convierte ningún error
FK/SQL/esquema/ámbito en denegación deportiva.

P1 permite categoría preparatoria con registrations/entries/teams; P2 permite
fixtures League/Cup sin uso. Genesis sola no bloquea; **manifest protege incluso
sin partidos**, ADR-063. Revisiones, también tras reset del marcador, reports,
oficiales, retiradas/causas/observaciones y reprogramación validada mantienen su
protección. DENY tiene precedencia sobre DEFER y no se cambian las políticas.

### 23.2 N-1, negociación y diagnóstico HTTP

`CategoryDeletionResponse` es el adaptador local común. Controllers pequeños,
autorización/middleware/binding intactos, sin lógica E6 duplicada. Éxito conserva
API 204 vacío y Blade redirect/success «Categoría eliminada». Los conflictos
usan `{message, data: null}` en JSON, y redirect al listado del campeonato con
flash `error`, sin success, en HTML. Destino estable aunque la categoría ya no
exista. El flash se liga a la sesión **de la petición actual**: un Redirector
cacheado puede conservar otra Store tras alternar SPA/web en el mismo proceso;
no se modifica el middleware ni la infraestructura global de sesión.

| Causa/estado estructurado | JSON administrativo pertinente | Blade y semántica |
| --- | --- | --- |
| Oficial vigente / histórico | 409, mensajes existentes | Error visible, cero cambios |
| DENY_PROTECTED | 409, mensaje estable de histórico competitivo | Error visible, cero cambios |
| DEFER_PRODUCT | 409, «Los datos existentes requieren revisión administrativa antes de eliminar este elemento» | Mismo mensaje visible; provisional, cero cambios, T51 |
| Entidad ausente bajo lock | 404 del handler existente | 404 existente, sin DELETE ajeno |
| rolled_back técnico | 500, mensaje de reversión DB confirmada | Error controlado; no afirmar compensación storage exitosa |
| rollback_unconfirmed | 500, reversión no confirmada | Revisión administrativa y no repetir |
| commit_uncertain | 500, finalización del borrado no confirmada | Revisión administrativa y no repetir |
| committed + fallo posterior | 500, categoría eliminada y tarea posterior fallida | Confirmar borrado, revisión y no repetir; nunca afirmar rollback |

El adaptador inspecciona outcome, databaseError/databaseErrorSource,
operationFailures, compensationFailures, rollbackFailure y cleanupFailures.
Registra esos campos y la excepción en servidor. Un fallo del logger conserva
el mapping y usa error_log con excepciones/causas estructuradas y referencias
por identidad, sin recorrer objetos de la aplicación. No parsea mensajes para
inferir estado. Una causa de dominio/ausencia dentro de un error tipado sólo se reconoce
con rollback confirmado, **una** operationFailure, sin errno/atribución SQL ni
fallos de compensación/rollback/cleanup; una excepción posterior distinta impide
ocultar el fallo técnico. Ningún SQLSTATE, tabla, constraint o mensaje SQL llega
al cliente. No se introduce retry ni un handler global por prefijo API.

Se usa `expectsJson()` efectivo. SPA seleccionado por middleware añade Accept
JSON y mantiene sesión/CSRF; fuera de ese modo se conserva JSON explícito/AJAX
y HTML/redirect con Accept ausente, */* o text/html. Tests usan cookies y sesión
database reales en ambos modos, cache database/RateLimiter previo, segunda
petición y sesión web después de SPA. Se comprueba error realmente renderizado,
no sólo presencia de flash. Auth/activo/admin y CSRF no se eluden.

N-1 A queda implementado **para los casos aplicables a categoría**, DE-1
postponed/cancelled sin señal más fuerte y DR-1 submitted. DE-2 sigue PENDING:
el lector existente sólo lo aplica a solicitudes que borraría un ancestro.
En categoría, `suggested_category_id` pasa a NULL y solicitud/pago sobreviven;
no se inventa DEFER ni se eliminan/reclasifican pagos. Pruebas de los siete
strings pending/not_required/paid/refunded/failed/legacy_unknown/PAID confirman
supervivencia íntegra salvo SET NULL. La integración DE-2 de ancestros/T51
restante está fuera de B. DM-2/DM-3, políticas finales DE-1/DR-1/DE-2 pendientes.

### 23.3 Prerrequisitos Laravel y restricciones de ejecución

El grafo real sigue siendo auth/sesión/middleware → destroy → adaptador →
deleteCategory → guard/lector/evaluador → deleteAndCleanup → afterCommit media.
Sesión database y autenticación se resuelven antes de la raíz y se persisten
fuera; RateLimiter se resuelve explícitamente antes de E6. Servicios guard/locks,
lector/evaluador y media no conservan Connection/builders previos. Facade,
Eloquent y manager son los temporales E6 dentro y los originales al salir.
No se ejecuta sesión/cache/queue/presence verifier dentro del callback.

`CategoryDeletionPrerequisites` rechaza antes de entrar hooks de conexión
beforeStartingTransaction/beforeExecuting, listeners de transacción,
StatementPrepared y listeners QueryExecuted no auditados, así como
retrieved/deleting/deleted de Category/CategoryOfficialResult, incluidos los
comodines resueltos. **Inspección actual:** cero listeners de aplicación de
transacción/preparación/modelos en app/providers/bootstrap/routes. El renderer
de errores de Laravel 12.69.0 sí registra QueryExecuted cuando debug está activo:
`Illuminate\Foundation\Exceptions\Renderer\Listener::onQueryExecuted` guarda
hasta 101 diagnósticos y prepara bindings sin ejecutar SQL ni conservar Connection.
Sólo ese método concreto del tipo exacto está permitido; no se autoriza cualquier
closure ni un observer por compartir nombre. Nuevos listeners/hooks requieren revisión y se rechazan; un dispatcher sin
las APIs de enumeración revisadas también se rechaza. Los dispatchers custom
no se acreditan por esta inspección y mantienen su gate de auditoría. Este control depende de las APIs/properties
Laravel 12 inspeccionadas; repetir auditoría al actualizar framework.

LC-8 permanece obligatorio para el callback y dependencias: prohibidos PDO raw,
conexiones externas, SQL de control transaccional, DDL/TRUNCATE, alteración de
constraints/autocommit, builders/relaciones/Connection capturados y helpers que
capturan errores SQL y continúan (createOrFirst/firstOrCreate/updateOrCreate,
insertOrIgnore). No aparecen en el callback auditado; no se implementa parser
SQL ni una promesa universal frente a extensiones o COMMIT implícito. Las ventanas
LC-9 de §20.4 siguen restringidas. Los dobles PDO/listeners de tests son
inyecciones explícitas, nunca un patrón permitido al caller de producción.

### 23.4 FK y media comprobados con MariaDB real

Pruebas sin transacción ambient, servicio real y observador PDO independiente:
CASCADE elimina categoría, registrations, entries, rounds, fixtures sin uso y
genesis sola. SET NULL conserva teams, team_members, players/users y solicitudes
con pagos, incluso suggestions desde otro campeonato. Incoming home/away y
winner de otra categoría se rechazan antes del DELETE, evitando cascada o SET
NULL ajenos. Las FK RESTRICT de hechos protegidos se conservan y se verifican
además con la suite de persistencia existente; el servicio bloquea antes de que
el DELETE intente destruir sus hechos. No se modifica esquema ni se infieren los
efectos CASCADE/SET NULL sólo de las migraciones.

Portada administrada se resuelve de la categoría autoritativa; cleanup después
del ACK, una vez. Rollback confirmado conserva fila/referencia/objeto. DELETE
real seguido de fallo antes de COMMIT revierte; COMMIT real seguido de pérdida
inyectada de ACK queda commit_uncertain aunque el observador vea ausencia, sin
cleanup ni replay. Un callback post-ACK que lanza conserva committed y no invita
a repetir. ResponsiveMediaStorage mantiene su contrato best-effort/warnings:
fallo del adaptador de storage no implica rollback DB ni eliminación garantizada
de todos los objetos. No hay atomicidad MariaDB/storage ni compensación nueva
para una portada antigua; no se refactoriza media.

### 23.5 Evidencia y gates de salida

Tres clases nuevas de pruebas cubren servicio real, HTTP real y carreras básicas.
Snapshots de todas las tablas y media para rechazos del servicio; writers reales
Stage 2 (reporte y resultado/reset), retirada y petición de reprogramación antes
del intento de DELETE. El observador independiente comprueba persistencia sin
basarse en Storage fake. Se acredita READ COMMITTED y raíz nivel 1 en DELETE.

Carreras con procesos/PDO distintos, barreras y INNODB_LOCK_WAITS observado:
evidencia confirmada antes del lock se vuelve a leer y bloquea; desaparición
tras binding produce ModelNotFound; DELETE mantiene el lock hasta ACK e INSERT
FK tardío termina 1452. No son la matriz D01/D02 completa: reports, withdrawals,
rescheduling, officialization, generation y ambos órdenes con servicios reales
siguen pendientes de **C1.1-C**. 1205 de mutex es InnoDB real; pérdida de ACK,
fallos después de DELETE/antes de COMMIT/rollback/post-ACK son inyecciones
controladas alrededor de DELETE/COMMIT MariaDB reales. 1213/1205 genuinos del
núcleo se revalidan en el foco heredado; no se llama deadlock real a una excepción
sintética ni a un código SIGNAL inyectado.

Verificación ejecutada y logs: [testing C1.1-B](05-testing.md#g03-e6-c11-b--borrado-directo-de-categoría).
Foco final **822 PASS / 9.865 aserciones, 119,05 s, exit 0**, incluidos
savepoints/concurrencia externa, atribución de 1213/1205, compensaciones y Stage 2.
HTTP final **29 / 300, exit 0**; Pint --test y lint de 15 PHP PASS, PHP 8.2.32,
256 MB originales. Los fallos de desarrollo y sus correcciones de prueba/reporting
quedan explícitos en testing, sin elevar memoria ni modificar el coordinador.
Suite backend oficial **plana: 3.662 PASS / 30.927 aserciones, 275,36 s,
exit 0**, MariaDB 11.4.10 y 256 MB. Fuentes PHP idénticas al foco final; sin
bootstrap auxiliar. Comparación exhaustiva: 1.572 archivos fuera de allowlist
intactos, incluidos **51/51 protegidos**, ADR-062/063 (doc07 completo), Stage 2,
generadores y SQL/migraciones. Cuerpos públicos de ancestros byte a byte iguales.
Pint/lint/diff-check y UTF-8/LF PASS; stack test retirado. Los dos tests de
fiabilidad histórica pasan sin modificación; no se cierran sus observaciones.
**GO WITH CONDITIONS para auditoría independiente C1.1-B directa**, condicionado
a revisar implementación/diagnóstico y conservar los gates siguientes; no es GO
de despliegue ni conclusión de E6-C1.1.
Se conservan A4 LOW/NIT y LC-2/LC-3/LC-5/LC-6/N-L3; no hay garantía universal
sobre corutinas, wrappers custom, extensiones, indisponibilidad o ACK de red real.
Los seguimientos **advisory-lock del harness** y **HTML 1451** de B0.1 siguen
abiertos sin causa establecida; sus tests protegidos no se modifican ni se
presenta un PASS posterior como corrección.

**Sólo borrado directo de categoría. LOCAL ONLY / NOT DEPLOYABLE.** Ancestros
(deleteChampionship/deleteSeason), Cup deletion/regeneration y League/Cup
regeneration conservan sus gates separados. No C1.1-C/D, C1.2, C2/c3, DM-2/DM-3,
backfill/repair/purge/archive ni remotos. P1/P2/N-1 A y ADR-062/063 intactos.
Frontend/knowledge revisados: no existe consumidor de borrado administrativo en
React; se conserva el esquema API y se añade conflicto al flujo Blade existente,
sin contenido editorial nuevo ni cambios en esas capas. Git sólo lectura.

## 24. E6-C1.1-C — Concurrencia destructiva directa y diagnóstico operacional

**LOCAL ONLY / NOT DEPLOYABLE. Sólo C1.1-C.** Baseline real verificado:
`develop @ 1c4fdd5908386f2df05952aca2a69c9cd42bbdf7`, commit C1.1-B,
índice/árbol inicialmente limpios. E6-A/B/C1.0/C1.1-A/B0/B0.1 en ascendencia.
El GO WITH CONDITIONS independiente de B fue comunicado por el usuario para
commit local; no autoriza operación remota ni cierre del E6 completo.

### 24.1 B-L1 — Entrada conocida frente a resultado incierto

**RESOLVED localmente.** `CompetitionTransactionFailureException` conserva su
constructor y todos los campos anteriores; añade la factoría beforeStart y el
outcome **not_started**, sin jerarquía paralela. La raíz ofrece el argumento
opcional `reportPreflightFailure=false`: los llamadores previos conservan sus
excepciones de preflight originales. Sólo deleteCategory opta por el diagnóstico
tipado de entrada. No se modifica el manager global de Laravel.

Prerrequisitos de aplicación rechazados antes de invocar la raíz, raíz ambient,
registros globales obsoletos y fallo de conexión/capacidad en preparación
conocida read-only se informan not_started. No se revierte ni limpia la
transacción/los registros del llamador; los tests verifican su conservación.
No equivale a afirmar que un intento anterior o una transacción ajena carezca
de efectos: **la unidad destructiva solicitada no se ha iniciado**. N-L3 sigue
exigiendo diagnóstico del proceso/operación anterior fuera de la unidad rechazada.

La marca de establecimiento se activa antes del primer binding mutable del
framework, no sólo antes de PDO::beginTransaction. Desde ahí, un hook puede haber
hecho trabajo: PDO inactivo por sí solo no acredita not_started. Fallo antes del
BEGIN físico dentro de ese establecimiento puede quedar rollback_unconfirmed;
BEGIN físico seguido de fallo y ACK de rollback queda rolled_back. Un test del
núcleo inyecta un hook prohibido que escribe en autocommit y lanza: el observador
ve la escritura y el outcome sigue rollback_unconfirmed, **nunca not_started**.
El caller de categoría rechaza ese hook antes de ejecutarlo.

COMMIT confirmado, rollback confirmado, rollback no confirmado y COMMIT incierto
conservan su clasificación, atribución y diagnósticos. Las excepciones ordinarias
anteriores al callback se tipan con el resultado real del coordinador cuando se
opta por el nuevo contrato. Tras entrar en callback, las denegaciones y ausencia
ordinarias conservan sus tipos; no se convierten a fallos de preflight.
Error después de DELETE, rollback fallido, ACK perdido y fallo post-ACK se
revalidan con el servicio/HTTP reales y PDO observador independiente.

El administrador recibe para not_started: «El borrado no se ha iniciado. No se
han realizado cambios en esta operación.» No se le presenta como un borrado
completado cuyo resultado hay que investigar. No hay retry, reconnect ni replay.

### 24.2 B-L2 — Extensión aditiva local del error técnico

**RESOLVED localmente.** Se inspeccionó ApiResponse: base message/data y errors
opcional de validación; no existía código operacional de esta mutación. No se
renombra ni retira ningún campo, no cambia data, ningún 409 ni el 204 vacío.
Sólo las respuestas técnicas JSON pertinentes del borrado directo (HTTP 500)
añaden:

```json
{
  "message": "<mensaje administrativo controlado>",
  "data": null,
  "error": {
    "code": "category_deletion_failed",
    "outcome": "commit_uncertain",
    "incident_id": "<UUID por respuesta>",
    "retryable": false
  }
}
```

outcome tiene las cinco semánticas estables: not_started, committed,
commit_uncertain, rolled_back, rollback_unconfirmed. El código identifica la
operación; el outcome identifica el estado. No se parsean mensajes. Se conserva
el texto específico de cada estado de B, incluidos «No repitas el borrado» tras
COMMIT confirmado con fallo posterior o resultado incierto. not_started usa el
texto de §24.1. Los clientes deben atender el estado estructurado, sin inferir
reversión de un HTTP 500 ni repetir automáticamente.

Blade mantiene redirect/error visible y sin success; incorpora flash
category_deletion_diagnostic con ese mismo objeto y headers
`X-Galotxas-Deletion-Outcome` / `X-Galotxas-Incident-Id` para lectura estructurada
sin cambiar vistas. El diagnóstico de una respuesta anterior se retira en éxito
o conflicto de dominio. SPA seleccionado/negociación fuera de SPA permanecen
iguales. UUID correlaciona respuesta y log, que conserva databaseErrorSource,
operationFailures, compensationFailures, rollbackFailure y cleanupFailures por
separado, además de outcome/databaseError/exception. También llega al fallback
PHP si falla el logger. Nada de SQL/constraints/excepciones se envía al cliente.

Extensión compatible: los consumidores de message/data mantienen sus campos;
React no tiene un consumidor de borrado administrativo directo. La revisión de
api/client.js confirma que los 409/500 no se repiten: sólo existe la renovación
CSRF 419 previa a la mutación, ajena a este bloque. No se modifican frontend,
knowledge, rutas, controllers ni el handler global de excepciones.

### 24.3 Matriz REAL — 84 carreras y una reproducción separada M-1

Dos procesos/PDO distintos por caso, servicio real o endpoint DELETE real,
readiness/start/holding/release explícitos, plazos limitados y finally. La pausa
se introduce **después** de un statement PDO real mediante instrumentación de
test, no por listeners de aplicación. INNODB_LOCK_WAITS con thread IDs, tabla,
índice, modo y query acredita el orden; el polling no se usa como prueba temporal.
Cada worker conserva orden SQL, BEGIN/COMMIT/ROLLBACK, estado físico/counters al
salir, registros globales, snapshot previo al COMMIT y llamadas reales a media.
El observador independiente lee antes de release y después de ambos finales.
Los logs íntegros se enlazan en testing C1.1-C.

Cada fila de la tabla se ejecuta en **writer primero y DELETE primero**, y por
**API y Blade** (cuatro casos por operación):

| Operación real | Writer primero | DELETE primero |
| --- | --- | --- |
| MatchResultReportService::submitReport | Reporte/revisión comprometidos; DELETE 409 DENY, hechos intactos | DELETE permitido; writer aborta antes de DML por categoría ausente (M-1) |
| MatchResultService::updateFromAdmin con resultado | Revisión comprometida; DELETE 409 DENY | DELETE permitido; writer aborta antes de DML (M-1) |
| Reset real de resultado | Dos revisiones, marcador NULL; DELETE 409 DENY | Historia inicial impide DELETE; reset posterior conserva ambas revisiones |
| CategoryEntryWithdrawalService::confirm | Retirada/causa/revisión reales; DELETE 409 DENY | DELETE permitido; confirm aborta antes de DML (M-1); no API de retirada inventada |
| MatchRescheduleRequestService::submitRequest | Submitted comprometida; DELETE 409 DEFER | DELETE permitido; solicitud aborta antes de DML (M-1) |
| MatchRescheduleRequestService::confirmRequest | Validated comprometida; DELETE 409 DENY | Submitted inicial provoca 409 DEFER; confirm posterior valida sin destruir historia |
| OfficializeLeagueResultService::officialize | Agregado oficial completo; guard oficial prioritario 409 | Liga jugada ya bloquea DELETE; oficialización posterior persiste |
| OfficializeCupResultService::officialize | Agregado Cup completo; guard prioritario 409 | Liga/Copa jugadas bloquean DELETE; oficialización posterior persiste |
| GenerateLeagueScheduleService::generate | Fixtures reales sin uso; DELETE permitido P2 | DELETE permitido; generador rechaza campeonato sin categorías, raíz Championship todavía presente |
| Regeneración League con generate | Fixtures sin uso reemplazadas; DELETE permitido P2 | Igual; sin calendario parcial |
| GenerateCupService::generateSemifinals con liga jugada | Nueva Copa; DELETE 409 por historia de Liga | DELETE 409; Copa posterior persiste |
| Regeneración de semifinales sin uso, liga jugada | Reemplazo Cup real; DELETE 409 por Liga | DELETE 409; reemplazo posterior persiste |
| GenerateCupService::generateFinals | Semifinales jugadas/revisiones; DELETE 409 | DELETE 409; final/tercer puesto posteriores persisten |
| Semifinales Cup preparatorias, ranking a cero | El generador actual admite cuatro entradas sin resultados; DELETE permitido P2 | DELETE permitido; generador aborta por ausencia (M-1) |
| Regeneración Cup preparatoria sin uso | Reemplazo real; DELETE permitido P2 | DELETE permitido; generador aborta por ausencia (M-1) |
| CategoryEntryService::ensureForPlayer con sus locks | Entrada preparatoria comprometida; DELETE permitido P1 | DELETE permitido; alta aborta por ausencia (M-1) |
| CategoryRegistrationController::store | Inscripción/entry reales; DELETE permitido P1 | DELETE permitido; alta aborta por ausencia (M-1) |
| CategoryTeamController::store | Equipo/miembros/entry reales; DELETE aplica SET NULL/CASCADE P1 | DELETE permitido; alta aborta por ausencia (M-1) |

Son **72 carreras** de servicios/altas, sin simular sus mutaciones. Las fixtures
deportivas iniciales pueden ser legacy SQL/factory; los writers competidores son
los de producción. No se exige liga jugada donde el generador Cup actual no la
exige: no se define ni cambia aquí una política de clasificación a cero.

Otras **12 carreras** ejercitan UPDATE SQL transaccional real de las FK entrantes
home_entry_id, away_entry_id y winner_entry_id de un partido de otra categoría,
en ambos órdenes y ambos DELETE HTTP. Son pruebas físicas de integridad; **no**
un supuesto endpoint deportivo que permita introducir referencias incoherentes.
FK primero: DELETE detecta scope inconsistente, rollback confirmado y 500
JSON/flash técnico, nunca DENY deportivo, y ambas categorías siguen íntegras.
E6 primero (lock X de entries ya adquirido): FK espera y recibe **1452** tras
DELETE confirmado; el partido/categoría ajenos y su FK previa sobreviven.
En estas ejecuciones no se observó 1213 en esa carrera; la rama de victimización
no se presenta como ejercitada. No se han perdido hechos protegidos.

P1/P2 comprueban ausencia de hijos correspondientes y supervivencia de equipos,
jugadores/usuarios, con SET NULL. En denegaciones, los snapshots posteriores
coinciden con todas las filas capturadas antes del COMMIT del writer, incluidos
revisiones, reportes, retirada, agregados oficiales y sus hijos. No se ejecuta
DELETE ante DENY ni DEFER. Se verifica exactamente una raíz destructiva, cero
replay y un único cleanup de la portada después del ACK; tras rechazo, ninguna
llamada de cleanup. Los objetos son archivos locales reales compartidos entre
procesos, sin limpiar un Storage fake desde el segundo worker.

### 24.4 Orden categoría/partido y 1213/1205 reales

La inversión potencial no existe en el camino de resultados inspeccionado:
CompetitionWithdrawalGuard → OfficialResultMutationGuard::lockAndGuardMatch
lee coordenadas **sin lock**, después toma Category/current official → Round X
→ GameMatch X. La lectura inicial no es un lock de partido. El token del formulario
es una transacción read-only anterior a la petición de escritura, no una
transacción mutante que posea el match y espere Category. Los tests suministran
el token real previo, igual que el consumidor administrativo.

Los writers de resultados/reportes/reprogramación que esperan a E6 lo hacen en
Category antes de cualquier match X; orden SQL e InnoDB lo verifican. No se
reprodujo un deadlock categoría/partido con esos servicios reales y no se altera
su lock ordering. No se fabrica un ciclo con locks ajenos para atribuírselo al
servicio. Los 1213/1205 genuinos del núcleo E6 y sus savepoints se revalidan con
las suites existentes: root rollback del victim, savepoint eliminado, continuación
rechazada y observación independiente. Conservan la limitación LC-3 del SELECT
diagnóstico que refresca el indicador PDO; no equivalen a una carrera DELETE
con 1213 observada en esta matriz. Sin retry, reconnect o recovery nuevos.

### 24.5 M-1 abierto — Excepción de ausencia del writer perdedor

Estado histórico de C1.1-C; la remediación autorizada posterior, sus límites y
la nueva evidencia 404 figuran en §25. Se conserva aquí la reproducción original.

**MEDIUM, preexistente en §10.1/T44/C23, confirmado ahora; NO RESOLVED.**
Cuando DELETE gana, report/admin/withdraw/request/ensure/register/team y Cup
preparatoria pueden obtener `Illuminate\Support\ItemNotFoundException` de
OfficialResultLockService::lockCategoryAndCurrentOfficialResults →
Collection::firstOrFail. Se conservan las excepciones reales y las transacciones
abortadas en los resultados de workers. Confirm/reset/oficialización con historia
no pueden perder la categoría frente a un DELETE E6 permitido en sus estados
válidos; no se atribuye a esos casos una ausencia no ejercitada. League dirigida
a Championship existente sin categorías usa su ScheduleGenerationException;
no se inventa un 404 de Championship.

Reproducción independiente por **POST /api/v1/matches/{gameMatch}/submit-result**:
binding mientras E6 posee Category; espera InnoDB del reporte; COMMIT del DELETE;
respuesta real **HTTP 500** del reporte, cero reports/revisions persistidos y
ningún éxito falso. El comportamiento requerido es ausencia tipada/404. El DELETE
sigue devolviendo su 204 correcto. La reproducción se nombra como deuda conocida:
la aserción del 500 **registra el defecto, no lo aprueba como contrato permanente**.

Impacto: no se observó pérdida de integridad, persistencia parcial ni destrucción
de historia. Sí afecta al contrato funcional de error de los consumidores:
useMatchWorkflow captura el mensaje genérico, devuelve false y conserva el estado
previo de partido/workflow; no diferencia la desaparición ni repite el POST.
Los callers Blade sin catch apropiado también pueden tratarla como error técnico;
la confirmación HTTP de este bloque es la del reporte, no todos esos endpoints.
No basta prometer que cambiar 500 por 404 hará que el cliente borre su estado:
el hook actual no ramifica por ese status. Revisar consumidores al definir el
bloque posterior, sin alterar frontend aquí.

El usuario **autorizó reservar un bloque independiente posterior a la auditoría
C1.1-C**, manteniendo este helper y los contratos Stage 2 intactos. No autorizó
implementar todavía la corrección. Remedio a estudiar: ausencia explícita del ID
Category solicitado en el helper, ModelNotFoundException o tipo equivalente, y
paso a 404 por los catches de consumidores/generadores que corresponda. No un
mapping global de toda ItemNotFoundException. Ficheros candidatos de revisión:
OfficialResultLockService, consumidores de OfficialResultMutationGuard/
CategoryEntryService, catches de generación y endpoints de writers; alcance exacto
se definirá tras auditoría. Revisión candidata concreta (sin modificar aquí):
`backend/app/Services/OfficialResultLockService.php`,
`OfficialResultMutationGuard.php`, `CompetitionWithdrawalGuard.php`,
`CategoryEntryService.php`; callers
`backend/app/Http/Controllers/Api/V1/MatchController.php`,
`backend/app/Http/Controllers/Admin/GameMatchController.php`,
`CategoryRegistrationController.php`, `CategoryTeamController.php`,
`CategoryController.php` (generateCup) y
`backend/app/Http/Controllers/Concerns/HandlesScheduleMutationErrors.php`.
Los tres últimos nombres abreviados de controllers pertenecen al mismo directorio
Admin. Son candidatos a estudiar, no una autorización para editarlos. El POST de
reporte sí tiene HTTP real capturado; para otros callers se separa excepción real
del servicio e inferencia por su catch/renderer. Los payloads deportivos/digests
y las validaciones no se han demostrado incorrectos; el incumplimiento observado
es el tipo/status de ausencia y su tratamiento funcional por el consumidor.
Este camino de implementación queda detenido; las
pruebas independientes continúan sin ocultar M-1. No se cambia ningún componente
compartido/protegido para hacer verde la matriz.

### 24.6 B-L3, límites y casos no acreditados

El dispatcher observador de test registra la hidratación **real dentro de E6**
en éxito y guard oficial: sólo Category y CategoryOfficialResult. El lector usa
Query Builder/stdClass, incluso para Championship/Season; no se han añadido
modelos operacionales dentro del callback. El prerequisite check actual de ambos
modelos sigue siendo suficiente para este grafo, sin ampliación especulativa.
Los listeners/hook de transacción/StatementPrepared no auditados se siguen
rechazando antes de entrada; el único QueryExecuted admitido es el renderer de
Laravel inspeccionado. La instrumentación PDO/MessageLogged de tests no registra
listeners SQL/transaccionales de producción ni realiza mutaciones de dominio.

No existe endpoint/servicio implementado de traslado de un equipo existente a
otra categoría ni de nombramientos arbitrales que se haya encontrado en este
grafo: store/destroy de CategoryTeamController y oficialización League/Cup son
los caminos reales cubiertos. No se fabrica un servicio de reasignación.
Manifest/observations c3 no tienen writer operacional; sus carreras futuras no
se acreditan por generar fixtures actuales. Cup deletion por sí misma,
championship/season deletion, todas las combinaciones multicategoría y ancestros
siguen gates separados. No se implementan C1.1-D/C1.2/c3 ni DM-2/DM-3.

Raw PDO/conexiones externas, control SQL manual, DDL/TRUNCATE, builders/conexiones
capturados, helpers que recuperan SQL y continúan y referencias temporales de
larga vida siguen prohibidos en el caller protegido. LC-2/LC-3/LC-5/LC-6/N-L3 y
**A4 LOW/NIT** permanecen. El advisory-lock del harness y la aserción amplia HTML
1451 siguen follow-ups de fiabilidad separados e intactos, sin causa establecida.
P1/P2/N-1 A y tri-state intactos; políticas finales DE-1/DR-1/DE-2/DM-2/DM-3
PENDING, manifest protegido ADR-063. No cambios SQL/migraciones/rankings/digests,
Stage 2/writers/withdrawals/generadores, ancestros, rutas ni controllers.

Verificación, inventario exacto y logs: [testing C1.1-C](05-testing.md#g03-e6-c11-c--concurrencia-destructiva-y-diagnóstico-operacional).
No se declara E6-C1.1 completo ni desplegable. **M-1 continúa abierto** y el
bloque compartido posterior requiere definir su alcance después de esta auditoría.


### 24.7 Verificación y dictamen local

Foco E6/Stage 2/media **923 PASS / 13.627 aserciones, 163,60 s, exit 0**;
revalidación final matriz/diagnóstico/directos **169 PASS / 4.282 aserciones,
50,27 s, exit 0**. Suite backend oficial **plana: 3.763 PASS / 34.730 aserciones,
322,20 s, exit 0**, MariaDB 11.4.10, PHP 8.2.32 y **256 MB originales**.
Fuentes de producción idénticas en ambos focos y suite; los últimos cambios del
harness sólo añaden captura de evidencia/aserciones, con hashes de cada versión
conservados. Pint --test/lint de 12 PHP, UTF-8/LF/diff-check PASS. Comparación
exhaustiva de 1.579 archivos fuera de allowlist: **51/51 protegidos** y
ADR-062/063 intactos, al igual que Stage 2, helper compartido M-1, withdrawals,
generadores, SQL/migraciones y rankings/digests. Cuerpos de ancestros idénticos.

**B-L1 RESOLVED / B-L2 RESOLVED localmente; B-L3 grafo auditado, sin nuevos modelos.**
No pérdida de historia protegida ni persistencia parcial observada. M-1 sigue
**MEDIUM abierto**, reservado por el usuario para un bloque posterior a esta
auditoría. No BLOCKER/HIGH nuevo de integridad observado; A4 y LOW heredados
permanecen, así como advisory-lock/HTML 1451 aunque sus pruebas pasen esta vez.
**GO WITH CONDITIONS para auditoría independiente C1.1-C**, sujeto a revisar
implementación/evidencia y conservar esos gates. No es GO operacional de E6,
aceptación del 500 M-1 ni autorización de despliegue. **LOCAL ONLY / NOT DEPLOYABLE**.
El bloque termina en C1.1-C, con HEAD/índice sin cambios y commit del usuario.

## 25. E6-M1 — Ausencia tipada después de DELETE concurrente

Baseline verificado: `develop @ a8dd1291b6e1a026da833437938b29401839262c`,
C1.1-C commiteado, índice/árbol inicialmente limpios y todas las fases E6 en
ascendencia. Sólo M-1/C-L1, LOCAL ONLY / NOT DEPLOYABLE.

### 25.1 Cambio mínimo y auditoría previa del helper

Se inspeccionó íntegro OfficialResultLockService y sus callers antes de editarlo.
lockCategoriesAndCurrentOfficialResults devuelve un OfficialResultLock por cada
Category encontrada y bloqueada, con colección de oficiales posiblemente vacía.
No devuelve una colección de oficiales ni omite categorías sin oficial. El
wrapper singular sólo solicita un ID. Category no usa SoftDeletes ni scopes
globales; su scope público local no interviene en esta consulta. Por ello, no
encontrar el lock significa que falta esa Category, no que falte un resultado oficial. El batch y todos sus
locks permanecen sin cambios.

El único archivo protegido autorizado a cambiar es
`backend/app/Services/OfficialResultLockService.php`: el wrapper singular usa
first y emite ModelNotFoundException con Category::class y el ID solicitado si
no hay fila. Con categoría existente conserva el mismo OfficialResultLock y los
guards de oficiales posteriores. No hay mapping global de ItemNotFoundException.

Se conserva únicamente el ajuste estrecho de propagación HTTP en
`HandlesScheduleMutationErrors`: deja pasar ModelNotFoundException de Category,
pues su catch Throwable la convertiría en flash técnico. Tras la auditoría
independiente del 23/11/2026 y la opción B expresa del usuario, se retiran el
renderer global de bootstrap/app.php y sus imports: el archivo coincide byte a
byte con a8dd129. No se añade renderer de reemplazo. No se cambian callbacks de
autorización/validación, errores de otros modelos, SQL/DDL, writers, generadores,
transacción ni orden de locks.

### 25.2 Propagación comprobada y límites semánticos

Callers singulares directos: OfficialResultMutationGuard::lockAndGuard y
lockAndGuardMatch, OfficializeLeagueResultService::officialize,
OfficializeCupResultService::officialize, ReopenLeagueResultService::reopen y
ReopenCupResultService::reopen. El guard de partidos obtiene primero coordenadas
match/round/category; si faltan desde ese primer lookup, conserva su
ModelNotFoundException **de GameMatch**, sin inventar Category. Si encuentra las
coordenadas y espera al mutex de una Category que desaparece, recibe ahora la
ausencia tipada de esa Category. No cambia su orden categoría → oficiales →
round → match ni las raíces/aislamiento de los consumidores.

| Consumidor | Propagación de ausencia / comportamiento conservado |
| --- | --- |
| MatchResultReportService, MatchResultService::updateFromAdmin/reset/validateExistingResult/resolveConflict, MatchRescheduleRequestService::submitRequest/confirmRequest | CompetitionWithdrawalGuard → OfficialResultMutationGuard. MatchParticipantTransaction sólo normaliza fallos PDO/concurrencia; relanza esta ausencia sin envolverla. Los catches de duplicados SQL o InvalidArgumentException no la interceptan. |
| CategoryEntryWithdrawalService::confirm | Guard de categoría antes de persistir retirada/evidencia; preview conserva findOrFail propio. No existe endpoint de retirada en el grafo inspeccionado: se acredita contrato de servicio. |
| CategoryEntryService y controllers de entradas, inscripciones y equipos | Guard PARTICIPANTS; no catches genéricos de ausencia. API entries, Blade registration/team reciben 404. No hay nuevo contrato de reasignación de equipo. |
| OfficializeLeague/CupResultService | Primer mutex por Category; catches de QueryException/DeadlockException no convierten ModelNotFoundException. Los controllers sólo capturan errores de dominio nombrados. |
| ReopenLeague/CupResultService | Primer mutex por Category antes de buscar oficial vigente; DB::transaction propaga la ausencia. Si Category existe sin oficial vigente, siguen NoCurrentLeague/CupOfficialResultException. |
| GenerateCupService::mutate | Guard CUP_DECISIVE conserva ausencia tipada; HandlesScheduleMutationErrors la relanza en lugar de reportarla como flash técnico. Otros errores de calendario/SQL siguen su mapping previo. |
| GenerateLeagueScheduleService | Usa el helper **batch**, no el singular. Si el campeonato sobrevive sin categorías tras DELETE, conserva ScheduleGenerationException; no se cambia a Category 404. |
| ChampionshipMutationService, eliminación de participantes/identidades y ancestros | Callers batch conservan filtrado/orden y omisión de IDs ausentes; no reciben una conversión global de colecciones ni cambios de política. |

HTTP usa ModelNotFoundException/NotFoundHttpException del framework, sin nueva
jerarquía ni renderer global. La respuesta 404 JSON preexistente con debug=false
es `{message: "No query results for model [App\\Models\\Category] ID"}`;
Laravel conserva sus campos de diagnóstico cuando debug=true. HTML mantiene la
página 404 del framework, sin success/redirect técnico por la ausencia. Se
respeta expectsJson efectivo y la negociación SPA/Blade/API, sin override por
prefijo. No cambia 204, 409 E6, 422, auth ni el adaptador transaccional. El modelo
y los IDs permanecen en la excepción de servicio y en la captura de test.
Las aserciones JSON exigen el mensaje estándar exacto; HTML exige content-type
correcto y ambos conservan ausencia de SQLSTATE/QueryException/ItemNotFound.
La información de modelo del mensaje estándar es un riesgo previo separado,
no un diagnóstico SQL ni una nueva garantía de redacción.

**N-M1-L1 CLOSED:** se elimina la expansión global del cuerpo JSON 404; la
corrección de M-1 no la necesita. docs/03-api-contract.md queda sin cambios.
**N-M1-L2 LOW permanece:** Category, GameMatch, Round y Championship pueden
aparecer en los mensajes estándar de ausencia según el punto de binding/lock.
Al retirar el renderer desaparece la redacción especial de Category; el posible
hardening uniforme de esos mensajes requiere otro bloque, no se implementa aquí.
**N-M1-L3 LOW permanece:** internalDontReport de Laravel normalmente excluye
ModelNotFoundException del log. El 404 tipado ya no tiene el log automático del
antiguo 500 ItemNotFoundException; los bypasses de ancestros pendientes también
pueden generar ausencias sin trazabilidad específica. No se añade logging
global ni se cambia Stage 2 para compensarlo. La auditoría no observó pérdida
de integridad; se conserva la verificación de atomicidad de los perdedores.

No se elimina una categoría con historia oficial para fabricar una carrera de
reapertura. Para ausencia se usa categoría elegible y el servicio real; para
historia existente se mantienen las suites de ciclo de oficiales, guards y
writer-first/DENY_PROTECTED. La ruta Blade de reopen exige binding de un oficial
real y su categoría: una categoría con ese historial no puede desaparecer por
E6. No se atribuye a esa ruta una carrera de DELETE exitoso imposible bajo el
guard; sus convenciones existentes se verifican por regresión de ciclo/admin.

### 25.3 Matriz M-1 / C-L1 y observación independiente

Se mantienen las 84 carreras C1.1-C (72 servicios/HTTP DELETE, 12 FK físicas),
y la reproducción HTTP separada deja de aceptar el antiguo 500. Los **18 casos
M-1** son nueve operaciones × DELETE API/Blade: report, admin, withdraw,
request, cup-preparatory, cup-regenerate-preparatory, ensure, register y team.
Cada perdedor exige clase exacta ModelNotFoundException, Category::class e ID
solicitado, errno null, cero commits y un rollback; no basta status=exception.
League/league-regenerate exigen su ScheduleGenerationException exacta, y los
perdedores físicos FK QueryException con errno 1452/1213 conservan su naturaleza
SQL, no ausencia ni denegación deportiva.

Se añaden cuatro carreras de servicio (officialize League/Cup y reopen
League/Cup) y 18 carreras HTTP reales: report, admin update, reschedule submit,
API entry create, Blade registration/team, Cup preparatoria y officialize
League/Cup, cada una con Accept JSON y HTML. Más la reproducción original de
reporte: **107 carreras/reproducciones** en la clase. Los tests de contrato
adicionales distinguen ID/modelo previamente ligado, Category existente sin
oficial, batch con ID ausente, requisito transaccional, restricciones de
oficialización/reapertura, GameMatch ausente y respuesta JSON estándar debug true/false.

Los procesos PHP y conexiones MariaDB siguen siendo independientes; readiness,
release y cleanup en finally, límites de espera y connection IDs. La segunda
operación sólo se libera tras verificar INNODB_LOCK_WAITS/INNODB_TRX y registrar
SQL/índice/modo de lock. No se usa sleep como prueba del orden ni mocks de
negocio. El observer PDO separado comprueba estado final, cascadas, registros,
teams/team_members, revisiones, reportes, retiradas, reprogramaciones y oficiales.
El perdedor no confirma snapshot alguno ni ejecuta limpieza de media. Se
conservan los checks de cover real en disco en ambos órdenes y del superviviente
con historia íntegra. No hay replay/retry ni cambios en transacciones/Stage 2.

### 25.4 Verificación y gates

Resultados y hashes del bloque: [testing E6-M1](05-testing.md#g03-e6-m1--ausencia-tipada-tras-delete-concurrente).
La comparación de integridad identifica OfficialResultLockService.php como
**única excepción protegida autorizada**. No se declara 51/51 intactos después
de modificarlo. ADR-062/063 y todo artefacto fuera del inventario autorizado se
comparan contra el HEAD real a8dd129. No se editan writers, revisiones, SQL,
migraciones, generators, rankings, digests, policies, rutas ni ancestros.

M-1/C-L1 requieren auditoría independiente de esta corrección; la evidencia de
C1.1-C sigue histórica y no se reescribe como si hubiera probado 404. A4 y LOW
heredados LC-2/3/5/6/8/9/N-L3 siguen visibles, al igual que advisory-lock del
harness y la aserción amplia HTML 1451, sin alterar sus tests ni declararlos
resueltos por un PASS. Ancestros (deleteChampionship/deleteSeason), Cup deletion
y regeneración, C1.1-D/C1.2/c3 y gates futuros siguen separados. P1/P2/N-1 A,
tri-state y ADR-063 intactos; DE-1/DR-1/DE-2/DM-2/DM-3 PENDING. **LOCAL ONLY /
NOT DEPLOYABLE**, sin Git de escritura, remoto ni despliegue. El bloque termina
en E6-M1.

El informe anterior declaró 1.144/16.237, 118/5.150 y 3.796/36.237; sus logs
bajo /tmp se perdieron tras el reinicio y la auditoría no pudo verificarlos.
No se han recuperado ni se usan para acreditar las fuentes finales sin renderer.
La finalización regenera ejecuciones nuevas y evidencia persistente en
`/home/robert/galotxas-e6-audit/E6-M1-final/`, con comandos, stdout/stderr,
exits, versiones, hashes de fuentes antes/después, workers/esperas y manifest.
Resultados finales nuevos en doc05; M-1/C-L1 siguen resueltos en código y en
aserciones exactas, sujetos a esa ejecución y a la auditoría diferencial final.
El seguimiento de proceso/evidencia N-M1-L4 se atiende con ese registro nuevo,
sin presentar el informe previo no verificable como evidencia recuperada.
La matriz de carreras no se amplía en esta finalización: DELETE frente a
validate/resolveConflict, borrado de usuarios/jugadores y portada concurrente
siguen sin acreditarse por estas carreras; una regresión funcional no cierra
esos gates. No se modifica su implementación para ampliar cobertura aquí.


Cierre de la ejecución nueva tras retirar el renderer: foco **118 PASS / 5.160
aserciones / 55,41 s**, regresión **1.144 PASS / 16.653 / 203,49 s**, backend
completo oficial plano **3.796 PASS / 36.247 / 342,69 s**, todos exit 0.
MariaDB **11.4.10**, PHP **8.2.32**, **256M originales**. Pint --test/lint/diff/
UTF-8/LF PASS. Bootstrap idéntico a a8dd129; helper y propagación idénticos a la
versión auditada, con parche mínimo tipado. **1.587 blobs fuera del inventario
final idénticos al baseline**, incluidos ADR-062/063, doc03, Stage 2 y generadores.
Las 1.546 fuentes/configuraciones fuera de docs/ coinciden entre los tres runs y
el código final; hashes antes/después y copias en final-sources/.

Evidencia nueva verificable en E6-M1-final/manifest.json y manifest.sha256;
stdout/stderr, comandos, exits y workers/esperas/snapshots persisten fuera de
/tmp. Se conserva también el exit 1 de consulta de versión posterior al
desmontaje de test-db, seguido del éxito durante regresión; no se oculta como
si todos los comandos auxiliares hubieran pasado a la primera.
**M-1 RESOLVED / C-L1 RESOLVED; N-M1-L1 CLOSED. GO WITH CONDITIONS para auditoría
diferencial final local**, con N-M1-L2/L3 LOW y gates anteriores abiertos.
No se observó pérdida de historia ni persistencia parcial. **LOCAL ONLY /
NOT DEPLOYABLE**, sin Git de escritura, remoto, despliegue ni C1.2.

## 26. E6-C1.2-B — Borrado protegido de campeonato y temporada

**AUDITORÍA INDEPENDIENTE SUPERADA; GO WITH CONDITIONS para commit LOCAL;
commiteado posteriormente en `8ddc37404bb4c1bd9485ceaa6066778596b6be97`.
LOCAL ONLY / NOT DEPLOYABLE.** Baseline real `develop @
5e822940b87edf906bf12b04f8cb1af1c9458340`, índice y árbol inicialmente limpios,
con E6-M1 commiteado. La auditoría completa de diseño de Claude del 23/11/2026
dio GO WITH CONDITIONS. El usuario autorizó expresamente sus condiciones y los
contratos descritos aquí. La auditoría independiente de implementación de
Claude está superada, sin BLOCKER, HIGH ni MEDIUM y sin correcciones de código
requeridas; dictamen y nueve LOW en §26.7. C1.2-C es obligatorio y sigue pendiente.

### 26.1 Raíz única y conjuntos autoritativos

`OfficialResultProtectedDeletionService::deleteChampionship/deleteSeason`
delegan en su implementación ancestral dedicada, sin modificar `deleteCategory`.
Reutilizan `CompetitionDestructiveTransaction` sin cambios: raíz exclusiva,
READ COMMITTED real, mismo PDO, sin ambient, reconnect ni retry destructivo.

`LockedAncestorDeletionScope` relee la raíz con Eloquent y materializa hijos con
Query Builder: Season X → Championships X por ID → Categories X por ID global;
Championship DELETE comienza en Championship X. Bajo los padres ya bloqueados,
enumera candidatos y bloquea exclusivamente sus PRIMARY en orden ascendente,
revalidando la pertenencia de las filas devueltas. Una categoría que ya fue
eliminada no se reconstruye desde relaciones HTTP precargadas.

El guard oficial recibe IDs de **las filas efectivamente bloqueadas**, no del
pluck de candidatos. Mantiene la precedencia vigente → cualquier histórico,
incluido reopened. Después, el lector E6 emite un único scope de ancestro. Sus
conjuntos `affected.championships/categories` deben coincidir exactamente con
los bloqueados: discrepancia → `CompetitionScopeIntegrityException`, rollback
y ningún DELETE. La comparación es independiente del orden y conserva IDs
normalizados; no se acepta un subconjunto ni se salta la comprobación por ALLOW.

El evaluador completo conserva DENY_PROTECTED > DEFER_PRODUCT > ALLOW_CORE.
Sólo ALLOW permite un único `delete()` Eloquent de la raíz y sus cascadas dentro
de esa misma unidad. No hay llamadas destructivas a hijos ni persistencia parcial
de hermanos. Revisiones tras reset, reportes, autoría, retiradas incluso sin
fixtures, causalidad, observaciones, oficiales, fuentes por valor y manifests
permanecen protegidos. P1/P2 permiten preparación y calendarios intactos sin otra
evidencia; genesis sola no bloquea. No cambian ADR-062/063, DM-2 ni DM-3.

### 26.2 Unión de solicitudes y DE-2

La excepción acotada del lector sustituye los dos lotes de requests por un helper
de unión. Enumera sin locks parciales todos los IDs con
`championship_id IN H OR suggested_category_id IN C`. Una sola sentencia
`FORCE INDEX (PRIMARY) ... WHERE id IN (...) ORDER BY id FOR UPDATE` adquiere los
locks. Cada fila se revalida contra el predicado unión antes de particionarla.
No se persigue ni bloquea el campeonato de una sugerencia externa.

DE-2 sólo usa las filas cuyo `championship_id` bloqueado pertenece a H, incluso
cuando C está vacío. `pending/not_required` conocidos mantienen tratamiento
preparatorio; `paid/refunded/failed` y valores desconocidos, incluidos `PAID` y
`legacy_unknown`, producen DEFER_PRODUCT. Se leen strings crudos, sin cast enum.
Las solicitudes externas sobreviven con sugerencia NULL y no activan DE-2.
Category-only conserva su semántica anterior.

La prueba acotada `AncestorRequestUnionLockTest` usa el lector de producción en
otro proceso: retiene la PRIMARY menor de una sugerencia externa y observa su
espera en INNODB_LOCK_WAITS; una tercera conexión acredita que la request propia
de PRIMARY mayor todavía está libre mediante FOR UPDATE NOWAIT. Guarda SQL y
EXPLAIN PRIMARY sin filesort. No deduce el orden sólo de ORDER BY. Es prueba del
recorrido del lector, **no cualificación destructiva concurrente C1.2-C**.

### 26.3 Prerrequisitos y pago

`AncestorDeletionPrerequisites` conserva los checks Category/CategoryOfficialResult
y de conexión, audita retrieved/deleting/deleted/booting/booted para los cuatro
modelos de este grafo y prepara sus boots antes de E6. Rechaza callbacks no
revisados, global scopes, eventos personalizados, atributos/métodos de boot y
traits adicionales. La única closure de boot permitida es el sitio exacto de
`HasEvents::bootHasEvents` del framework, que registra su descubrimiento de
observers; los atributos de modelo no revisados se rechazan. Se comprueban de
nuevo los prerrequisitos después de preparar los modelos. No se eliminan eventos
globales ni se altera el coordinador.

`ChampionshipRegistrationPaymentService` relee por ID y Championship esperado
bajo FOR UPDATE en una transacción corta sin retry, y sólo entonces actualiza.
La fila ausente conserva ModelNotFoundException; un valor sin cambios sigue
siendo éxito, sin inferir ausencia por affected_rows. Validación y autorización
del controlador permanecen. `approve/reject/markAsPending` conservan el patrón
obsoleto previo: seguimiento LOW separado, sin refactor en este bloque.

### 26.4 Media con propietarios supervivientes

Después de ALLOW, `AncestorMediaCleanup` recoge claves gestionadas de filas
bloqueadas, deduplica y consulta mediante Query Builder todas las referencias
de ManagedMediaDomain, incluidas News eliminadas lógicamente. Sólo excluye
Season/Championship/Category definitivamente incluidos en la destrucción. Un
propietario superviviente conserva el objeto y genera warning con tipo/ID de
raíz, dominio/ID superviviente y hash de clave; no expone la key.

No hay nuevos locks externos: los writers operacionales asignan claves recién
generadas y no copian referencias existentes. La modificación concurrente de
referencias mediante SQL privilegiado está fuera de ese contrato. Una consulta
de ownership fallida no concede permiso: el error SQL se propaga al latch E6 y
aborta toda la unidad. Si ownership no se puede establecer, no hay cleanup.

Sólo se registran callbacks de claves elegibles; se ejecutan después del ACK.
No hay cleanup ante DENY, DEFER, rollback ni COMMIT incierto. Un fallo escapado
post-ACK mantiene `committed`; un fallo ordinario de storage conserva el contrato
best-effort/warning vigente. No se modifica el lifecycle/storage global ni la
media del DELETE directo de Category. No se crea outbox, replay ni reconciliación.

### 26.5 Adaptador local HTTP y compatibilidad

Los cuatro destroy usan `AncestorDeletionResponse`. Conservan 204 vacío en API
y redirects/success anteriores en Blade sólo después de éxito confirmado. Los
conflictos oficiales preservan mensajes y precedencia. Los otros DENY usan los
textos de campeonato/temporada aprobados en `03-api-contract.md`; DEFER mantiene
el texto N-1 A genérico, sin datos de inscripción/pago.

JSON de dominio: 409 `{message,data:null}`. Fallo técnico: 500 con extensión
aditiva `error` (`championship_deletion_failed` o `season_deletion_failed`, uno
solo; outcome, incident_id UUID, retryable=false). Se preservan not_started,
rolled_back, rollback_unconfirmed, commit_uncertain y committed. El log conserva
procedencia DB, fallos de operación, compensación, rollback y restauración por
separado; si falla el logger usa el fallback acotado del patrón Category. La
serialización del grafo de excepciones es el único helper extraído para ambos
adaptadores, sin cambiar el contrato de Category.

Sólo una reversión confirmada sin otros fallos permite desenvolver una ausencia
o conflicto tipado; no se convierte incertidumbre en 404/409. HTTP mantiene el
404 estándar y la negociación efectiva SPA/Accept. No hay renderer global.
Blade Championship va al listado de su Season cuando verificable; Season y el
fallback seguro van al listado de Seasons. Ambos muestran error; nunca se usa
el listado global de Championships, que no lo muestra. Flash diagnóstico
`ancestor_deletion_diagnostic` y headers X-Galotxas permiten correlación sin
success falso. La lectura de navegación no puede reclasificar el outcome.

### 26.6 Verificación y límites

Matriz, comandos exactos, intentos fallidos y resultados finales en `05-testing.md`,
apartado C1.2-B. Evidencia persistente fuera de Git y /tmp en
`/home/robert/galotxas-e6-audit/E6-C1.2-B/`; hashes iniciales/finales y manifest.
La suite completa y la regresión usan el runner oficial intacto y 256M originales.
Resultado final: foco 434 / 5.346, regresión 1.758 / 20.838 y suite completa
3.970 / 37.320, todos exit 0. Pint, lint e integridad PASS. Auditoría independiente
C1.2-B superada: GO WITH CONDITIONS para commit LOCAL; no es un cierre operacional.

Quedan OPEN: C1.2-C, carreras destructivas de ancestros con Stage 2/generadores,
altas/reasignación de Championship/Category, pago real en competición, portadas,
dos DELETE con sugerencias cruzadas, 1213/1205 ancestrales reales y sus locks
implícitos. La prueba acotada de lector no cierra esa matriz. No se modifica
OfficialResultLockService, MatchParticipantTransaction, Stage 2, generadores,
HandlesScheduleMutationErrors, bootstrap ni esquema/migraciones/rankings/digests.
El mensaje genérico del generador con Championship ausente sigue como LOW.
DM-2 continúa hard prerequisite de activar c3; políticas DE-1/DR-1/DE-2/DM-1/DM-2/DM-3
PENDING, contención temporal N-1 A vigente. Sin remoto, despliegue ni Git de escritura.

### 26.7 Cierre documental tras auditoría independiente

Cierre documental del 24/11/2026, según el dictamen de Claude comunicado por el
usuario: **auditoría independiente superada, GO WITH CONDITIONS para commit
LOCAL**. Sin BLOCKER, HIGH ni MEDIUM; no se requieren correcciones de código.
No se identificaron defectos de integridad ni resultados transaccionales
incorrectos. Los nueve hallazgos LOW quedan registrados así:

| Hallazgo | Observación y límite conservado |
| --- | --- |
| LOW-1 | Extracción interna de la serialización de excepciones desde `CategoryDeletionResponse` hacia `DeletionFailureDiagnostics`. **Excepción acotada aceptada para este bloque**, sin alteración del contrato observable de Category DELETE. |
| LOW-2 | `begin-before` conserva `rollback_unconfirmed`: clasificación conservadora ya existente, sin modificarla en este cierre. |
| LOW-3 | Hay lecturas de navegación Blade tras un rollback incierto; no modifican el outcome transaccional. |
| LOW-4 | El adaptador elimina un flash `success` previo al gestionar errores. |
| LOW-5 | Falta la prueba específica de DE-2 en una Season mixta que incluya un Championship vacío con pago `paid`. La cobertura existente no acredita ese caso exacto. |
| LOW-6 | Los wrappers ejecutados desde `/tmp` desaparecieron. Sus copias y hashes persisten, pero ya no puede comprobarse directamente la identidad de los bytes ejecutados. |
| LOW-7 | La comprobación multimedia se limita a `ManagedMediaDomain`; las referencias externas/legacy ajenas a esos dominios quedan fuera de la cobertura. |
| LOW-8 | Los prerrequisitos ancestrales dependen de detalles internos de Laravel y requieren reauditoría al actualizar el framework. |
| LOW-9 | Tras una reasignación concurrente, Blade podría redirigir hacia la temporada anterior. |

La evidencia auditada comprende 31 archivos (17 modificados y 14 nuevos), foco
434 pruebas / 5.346 aserciones, regresión 1.758 / 20.838 y suite completa
3.970 / 37.320, con 220 artefactos persistentes verificados. LOW-6 limita la
comprobación directa de los wrappers desaparecidos; no se presenta como prueba
recuperada ni se altera el manifiesto histórico, sus hashes, logs o fuentes.
El manifiesto sigue describiendo la evidencia anterior a este cierre documental.

Este cierre sólo actualiza documentación: no modifica PHP ni pruebas, no ejecuta
nuevas pruebas o implementaciones y no resuelve los LOW mediante cambios de
código. **LOCAL ONLY / NOT DEPLOYABLE** se mantiene. C1.2-C es **obligatorio y
pendiente**; no se inicia ni se considera cualificado por esta auditoría.
DE-1, DR-1, DE-2, DM-1, DM-2 y DM-3 siguen PENDING, sin política permanente
nueva ni cambio en la contención temporal N-1 A. El commit permanece bajo
control del usuario; no hay Git de escritura, remoto ni despliegue.

## 27. E6-C1.2-C — Cualificación concurrente de ancestros

**Registro histórico anterior a M1: NO-GO por C12C-H1 HIGH reproducible.
Dictamen vigente tras corrección y auditoría diferencial: §28.5. LOCAL ONLY /
NOT DEPLOYABLE.**
Baseline verificado: `develop @ 8ddc37404bb4c1bd9485ceaa6066778596b6be97`,
`feat(competition): protect championship and season deletion with E6`;
árbol e índice inicialmente limpios. Los 31 archivos de B ya están commiteados.
El alcance de C es exclusivamente tests, reproducibilidad, evidencia y documentación.
No se modifica código de producción, fixtures históricos protegidos, Stage 2,
coordinador, esquema, generadores, rankings, digests ni ADR-062/063.

### 27.1 Harness y criterio de prueba

Los nuevos tests reutilizan los fixtures de writers/oficialización/retirada y
`CompetitionWriterActions`, con `AncestorRaceWorker`, `AncestorConcurrencyPdo`,
`AncestorRaceState` y `AncestorRaceTestCase`. Cada worker arranca Laravel en un
proceso PHP distinto y usa su propio PDO a MariaDB 11.4 desechable. Se registran
PID, CONNECTION_ID, versiones, SQL y bindings, BEGIN/COMMIT/ROLLBACK, snapshots
previos al COMMIT, callbacks de media y estado físico/Laravel al salir.

Las barreras de tests se ejecutan después de sentencias PDO reales, sin listeners
SQL de aplicación. El padre no libera al primer worker hasta acreditar en
INNODB_LOCK_WAITS los IDs requester/blocker y SQL/tabla/índice/modos/clave.
Readiness, polling o salida de un proceso no cuentan como prueba de espera.
Un PDO independiente observa antes de release y después de terminar ambos.
Los workers conservan los registros del manager vacíos y el PDO fuera de transacción.
La instrumentación de cleanup usa el adaptador local real; no Storage fake ni S3.

En escritores deportivos, DELETE-first se pausa después del SELECT FOR UPDATE
de Categories, no sólo después del padre. Altas/FK, pagos y unión de solicitudes
tienen su propia frontera relevante. Para la portada de Category, Category X
primero no implica COMMIT primero: un UPDATE del índice con slug puede necesitar
el lock FK S de Championship. Se distinguen la pausa después de ese UPDATE
completado y la carrera inversa real que produce 1213.

El polling inicial de 20 ms no refrescó la fotografía de metadatos de MariaDB:
PROCESSLIST mostró al segundo worker esperando, pero el observer retenía una
vista antigua de INNODB_TRX. Se conservan los intentos fallidos. El polling de
150 ms permite acreditar la espera física; el intervalo no se usa como prueba.

Los temporales de workers se serializan íntegramente antes de limpiarlos y se
envían al registrador persistente como JSON comprimido/base64. Incluyen salida,
errores, exit, señales, SQL, snapshots y archivos. Los extractores preservan
las versiones y los intentos fallidos; no se reescribe evidencia B ni M-1.

### 27.2 Matriz y separación de resultados

La matriz C ejecuta 417 casos, con ambos ancestros, órdenes y canales donde
son significativos; los resultados finales y su inventario están en testing C.
Se distinguen expresamente:

- Escritores reales de reportes, resultado administrativo, reset, validación,
  resolución de conflicto, retirada, reprogramación enviada/confirmada,
  oficialización/reapertura League/Cup, entradas, inscripciones y equipos.
- Season con dos Championships y categoría protegida en el segundo. Un solo
  descendiente protegido bloquea toda la unidad, con DENY > DEFER > ALLOW.
  Reset, confirmación y reapertura no inventan un DELETE exitoso incompatible
  con su historia inicial. Las excepciones de perdedores se exigen por tipo,
  modelo/ID cuando su contrato los incorpora, errno y estado transaccional.
- Altas reales de Category/Championship, mutación de ancestros, entrada/salida
  de Championship entre Seasons y revalidación del conjunto tras esperar.
- Pago por su controlador HTTP, Championship vacío, Season mixta con segundo
  Championship vacío, valores crudos legacy/desconocidos y valor sin cambios.
  LOW-5 tiene una prueba específica nueva; DE-2 continúa siendo N-1 A temporal.
- Envío real de solicitudes: el INSERT que pierde conserva el 1452 físico.
  `submit()` es autocommit; el control con envío ya commiteado antes de DELETE
  se etiqueta **serial**, sin atribuirle una espera que no existe.
- Dos DELETE del mismo ancestro, Championship/Season, Category/ancestro y dos
  Championships con seis solicitudes cruzadas. La unión usa un único lote;
  una prueba adicional observa la PRIMARY externa menor bloqueada y una
  PRIMARY propia mayor todavía libre desde una tercera conexión con NOWAIT.
- Generación/regeneración League/Cup, semifinales/finales y deleteCup reales.
  P2 sin uso es eliminable; revisiones tras reset fuerzan RESTRICT 1451 y rollback
  completo de la regeneración. Los manifests son fixtures SQL permanentes,
  no writers c3: el ancestro los protege y sus filas permanecen intactas.
- Home/away/winner y causalidad de retirada mediante SQL sintético etiquetado
  como prueba física FK, sin atribuir esas aristas inválidas a un writer deportivo.
- Portadas de Season/Championship/Category, claves compartidas dentro del scope
  y con propietarios gestionados supervivientes, almacenamiento local real,
  compensación de uploads perdedores y comprobación del callback después del ACK.
- Cuatro carreras reales combinadas con pérdida de ACK **inyectada**. No se
  presentan como fallo de red real; el resultado sigue commit_uncertain y no
  hay cleanup del borrado aunque el observer vea el COMMIT físico.

### 27.3 Deadlocks, timeouts y navegación

Se reproduce 1213 entre el writer real de Category con slug legacy y el ancestro:
Category X → UPDATE del índice/FK Championship S frente a Championship X →
Category X. La víctima observada es el writer; el lifecycle aplica su reintento
no destructivo existente y luego recibe ausencia tipada. C no modifica ese
retry. El DELETE tiene una sola raíz y ningún replay. No hay persistencia parcial
del upload ni pérdida de historia competitiva en esta carrera de disponibilidad.

Otra prueba física crea un ciclo FK mediante transferencia SQL de ownership
de una solicitud; no existe ese endpoint operacional. Conserva el grafo real y
SHOW ENGINE INNODB STATUS, identifica a E6 como víctima 1213 y comprueba su rollback
completo y el COMMIT del competidor. No acredita una transferencia de producción.

El 1205 se reproduce con un reporte real reteniendo Category y el timeout local
del DELETE limitado. En el error de statement el PDO sigue en transacción;
E6 revierte la unidad completa, libera los locks ancestrales y devuelve diagnóstico
rolled_back con errno 1205, sin limpieza, sin DENY deportivo y sin retry.

La reasignación real verifica las esperas FK al entrar en Season y la revalidación
al salir. No se declara imposible un ciclo Season/Championship porque esos casos
concretos terminen sin 1213. Los tamaños grandes y otras intercalaciones no están
acreditados por una ausencia de deadlock en esta matriz.

**LOW-9 confirmado como navegación:** después de binding anterior a una
reasignación, el DELETE Blade exitoso puede volver a la temporada anterior.
Ambas Seasons siguen existiendo. El DELETE rechazado consulta la membresía
actual y usa la temporada nueva. No se observó efecto de integridad ni outcome
incorrecto, y no se cambia el controlador en C.

### 27.4 C12C-H1 — Pérdida de media compartida por el writer competidor

**HIGH OPEN, reproducible; impide declarar C completamente cerrado o desplegable.**
`AncestorMediaConcurrencyTest::test_shared_old_key_survives_real_upload_that_commits_before_ancestor_delete`
construye una Category y una Season superviviente que referencian la misma key
gestionada. La actualización real de portada retiene Category y los locks FK
necesarios después de su UPDATE; DELETE de Championship espera físicamente.
Después del release, la actualización commitea su nueva key y el cleanup de
la antigua elimina el objeto todavía referenciado por la Season superviviente.
El DELETE posterior ve la nueva key, commitea y limpia únicamente esa nueva key.
El observer confirma la referencia superviviente antigua y la ausencia del archivo.

El origen es previo: `CompetitionImageService::saveWithImage` registra la key
obsoleta sin comprobar otros propietarios y `ResponsiveMediaLifecycle` ejecuta
su cleanup tras COMMIT. La consulta de supervivientes del DELETE ancestral no
puede conservar un objeto que el otro writer ya eliminó. No se atribuye la
pérdida al guard E6 ni a una destrucción de historia competitiva.

Se conserva **la aserción fallida activa**, las condiciones, SQL, locks, snapshots
y estado del almacenamiento. No se permite que un PASS de pruebas independientes
o un cambio de expectativa oculte esta pérdida irreversible de media gestionada.
El usuario reservó expresamente un bloque correctivo independiente posterior:
estudiar el registro mínimo de cleanup, propietarios supervivientes, atomicidad
y carreras. Exige verificación y auditoría propias; **todavía no autoriza cambios
de código de producción**. C no toca CompetitionImageService ni el lifecycle.

### 27.5 Límites y gates conservados

Los resultados completos, intentos fallidos, hashes de fuentes y evidencia
persistente están en testing C1.2-C. El runner oficial y 256M permanecen intactos.
No se convierten controles seriales, inyecciones y pruebas FK sintéticas en
cobertura de un writer operacional. S3, referencias fuera de ManagedMediaDomain,
SQL privilegiado, c3 y combinaciones no enumeradas siguen sin cualificar.
La cobertura específica de LOW-5 no decide DE-2; LOW-6 de B no se presenta como
recuperado, y LOW-7/LOW-8 y los riesgos heredados siguen registrados.

No se cierra la integración E6 de Cup deletion, regeneración ni c3. DE-1, DR-1,
DE-2, DM-1, DM-2 y DM-3 continúan PENDING. No hay Git de escritura, remotos,
staging, producción ni despliegue. **C1.2-C permanece abierto por C12C-H1 HIGH.**

### 27.6 Resultados finales locales

Foco definitivo: **416 PASS / 1 fallo / 27.805 aserciones**, 310,90 s, exit 1.
Regresión previa E6/M1/B/Stage 2/media: **1.758 PASS / 20.838**, 215,55 s,
exit 0. Suite oficial completa sin filtros: **4.386 PASS / 1 fallo / 65.125**,
672,91 s, exit 1. El único fallo de foco y suite completa es C12C-H1, conservado
activo; no se presenta ninguna de esas ejecuciones como PASS global.

La matriz tiene 833 workers/PDO independientes y 412 esperas observadas. Cinco
casos son controles sin espera; cuatro de las carreras añaden inyección ACK.
Se separan 372 carreras operacionales (371 satisfactorias y el HIGH), 36 carreras
FK con SQL sintético, cuatro carreras/inyecciones ACK y cinco controles.
Se verifican 441 llamadas DELETE con un único BEGIN cada una, incluidas las
llamadas Category de la matriz enfrentada. Se conservan 30 incidentes técnicos
correlacionados; 18 contienen ScopeIntegrityException, cuatro 1205, cuatro 1213
con víctima E6 y cuatro incertidumbres ACK inyectadas. Hay otros cuatro 1213
en el writer real de Category, con rollback/reintento no destructivo y ausencia.

PHP de pruebas 8.2.32, MariaDB 11.4.10 y 256M originales. Pint --test y lint
de los doce PHP nuevos de test, UTF-8/LF y diff-check PASS. Hashes y copias de
fuentes finales permiten contrastar las tres ejecuciones. El manifiesto B y
sus 220 artefactos permanecen históricos e intactos. No hay corrección de
producción ni cambio de artefactos protegidos para obtener resultados verdes.

**NO-GO para aprobación/cierre de C1.2-C por C12C-H1 HIGH OPEN.** La revisión
independiente puede examinar estos resultados y la reproducción; no se declara
superada ni se autoriza despliegue. El bloque correctivo posterior exige su
propia autorización de implementación, verificación y auditoría.

## 28. E6-C1.2-C-M1 — Propietarios supervivientes de portadas

**LOCAL ONLY / NOT DEPLOYABLE. Auditoría diferencial independiente superada:
M1 GO; C1.2-C GO WITH CONDITIONS para cierre LOCAL. Sin commit; cierre documental
de ambos bloques en §28.5.**
Baseline `develop @ 8ddc37404bb4c1bd9485ceaa6066778596b6be97`; índice vacío,
los doce PHP nuevos y tres documentos de C pendientes, coincidentes con su
inventario sellado. La auditoría independiente completa de Claude está en
`/home/robert/galotxas-e6-audit/galotxas_E6-C1.2-C_auditoria_independiente_20261124.md`.
Su NO-GO confirmó C12C-H1 HIGH y no identificó otro defecto de integridad en
la matriz ensayada. Los resultados rojos de §27 permanecen históricos.

### 28.1 Causa y excepciones autorizadas

`CompetitionImageService::saveWithImage` registraba incondicionalmente la clave
antigua como obsoleta. El cleanup posterior al COMMIT podía destruir un objeto
con otra referencia superviviente. La causa también existe secuencialmente,
sin DELETE ancestral, y en `deleteCategory` directo. La atomicidad deportiva y
el coordinador E6 no originan el defecto.

Excepciones acotadas autorizadas: decisión de cleanup en `saveWithImage`, filtro
de portada en `OfficialResultProtectedDeletionService::deleteCategory` y
extracción de consultas desde `AncestorMediaCleanup`. Nuevo helper
`app/Services/Media/ManagedMediaOwners.php`; no modifica la BD ni hidrata modelos.
Se mantienen los seis dominios de ManagedMediaDomain: users/profile_photo_path,
news_articles/image_key, sponsors/logo_key y seasons/championships/categories
con image_path. Query Builder incluye News con soft delete y usa explícitamente
el PDO de escritura de la conexión proporcionada. Las exclusiones son IDs por
tabla de propietarios definitivamente eliminados; no son ámbitos deportivos.

Tras persistir la nueva portada o NULL, el writer consulta dentro de su misma
transacción si subsiste algún propietario de la clave antigua. Si existe,
conserva el conjunto y registra warning con tipo/ID del propietario y SHA-256
de la clave, sin clave en claro. Si no existe, mantiene el cleanup habitual
tras COMMIT. El DELETE directo de Category excluye exclusivamente su propia
fila; un propietario superviviente de cualquiera de los seis dominios impide
el cleanup de su portada. La categoría sigue siendo eliminable si E6 permite
su DELETE: conservar una portada compartida no cambia la evaluación histórica.

`AncestorMediaCleanup` usa la misma consulta con sus exclusiones ya existentes,
conservando deduplicación, warnings y comprobación de contexto activo antes de
cada SELECT. No cambian callbacks, root exclusivo, ACK, outcomes, latch SQL,
guard oficial, tri-state, evidencia ni contratos HTTP. Un error SQL no se
convierte en ausencia de propietarios: propaga para abortar la unidad. En una
subida fallida, el lifecycle existente compensa sólo el conjunto nuevo.

### 28.2 Concurrencia y límites operacionales

Los SELECT de propietarios no usan FOR UPDATE ni locks compartidos de filas.
No añaden una arista X/S al orden de locks de los writers. E6 establece READ
COMMITTED para la siguiente transacción sobre su PDO fijado; INNODB_TRX confirma
el READ COMMITTED efectivo de esa transacción. `@@tx_isolation` informa del
aislamiento de sesión y no demuestra por sí solo el aislamiento efectivo de la
transacción E6 (M1-L1). Los writers habituales conservan su configuración RR.
Las lecturas consistentes bajo RR pueden retener una referencia
antigua que otro writer ya abandonó, dejando un huérfano conservador. Dos
propietarios que abandonan simultáneamente una clave pueden retenerla ambos;
no se promete limpieza exhaustiva de huérfanos.

Hipótesis verificada en las rutas afectadas: los Form Requests admiten archivos
y retirada, no asignación de image_path arbitrario; ResponsiveMediaStorage
obtiene claves nuevas mediante MediaObjectKeyGenerator y rechaza colisiones.
Los servicios de Season/Championship/Category asignan únicamente esa clave
nueva o NULL bajo sus locks existentes. Ningún writer operacional crea un
alias nuevo de la clave antigua. Esta restricción hace conservadora una
lectura RR obsoleta; no cubre SQL privilegiado que reasigne claves antiguas,
referencias fuera de ManagedMediaDomain ni almacenamiento S3 no ensayado.

La consulta precede al registro del cleanup, sin borrado físico previo al ACK.
1213/1205 no son DENY/DEFER: se propagan; E6 no reintenta, mientras la mutación
multimedia conserva exclusivamente sus reintentos no destructivos existentes.
Los ciclos heredados Category → FK Championship siguen sujetos al manejo ya
ensayado; no se declara libertad universal de deadlocks. Los fallos inyectados
con SIGNAL se distinguen de los 1213/1205 físicos de la matriz C repetida.

### 28.3 Hallazgos LOW de la auditoría C

| ID | Tratamiento y límite conservado |
| --- | --- |
| C-L1 | Inversión real Category → Championship al cambiar slug; contención acotada aceptada, rollback/compensación y reintento no destructivo existentes. No se modifica Stage 2 ni el orden de E6. |
| C-L2 | El nombre de H1 no demuestra por sí solo dependencia de DELETE. Se añaden reproducciones secuenciales de sustitución y retirada en las tres entidades, sin borrar ancestros. El test original permanece idéntico. |
| C-L3 | Los workers inyectan usuario en web y testing omite CSRF. La matriz concurrente no acredita autenticación/CSRF; permanece la regresión HTTP auditada de B. |
| C-L4 | Writers deportivos de Stage 2 por servicio, no por todas sus rutas HTTP. Pago y generadores Blade sí recorren HTTP en C. |
| C-L5 | D07–D10, Cup directo y regeneración siguen sin integración E6; 1451 por revisiones y sustitución con manifest sintético sólo caracterizan el límite. Gate de despliegue abierto. |
| C-L6 | Creación de solicitud tras desaparición del campeonato puede devolver QueryException 1452 al participante. Sin normalización nueva a 404 ni refactor de inscripciones. |

El DELETE directo Category con clave compartida deja de ser una combinación
sin probar en M1; no se extiende la corrección a mutaciones de avatares.
Persisten LOW-9 de navegación Blade, límites de tamaño/intercalación, víctima
E6 del deadlock de slug no reproducida y pérdida real de red no ensayada.

### 28.4 Verificación y gates

Resultados definitivos y hashes se registran en testing M1 y en
`/home/robert/galotxas-e6-audit/E6-C1.2-C-M1/`. Las evidencias C originales
(43.886 artefactos, manifest y reproducción fallida) se conservan sin cambios.
No se elimina ni cambia la expectativa de C12C-H1 para obtener PASS.

Resultados definitivos con las mismas 1.575 fuentes fuera de docs: foco **522
PASS / 30.402 aserciones**, regresión ampliada **2.227 PASS / 25.729**, suite
oficial completa **4.492 PASS / 67.722**; todas exit 0. PHP 8.2.32, MariaDB
11.4.10 y 256M originales. Pint --test, lint PHP y diff-check PASS. Los doce PHP
C son idénticos. Se conservan todos los intentos intermedios fallidos en M1.

El foco y la suite completa repiten 881 workers/PDO distintos y 436 esperas
InnoDB cada uno: 396 carreras operacionales, 36 físicas sintéticas y cuatro con
ACK inyectado; aparte, 81 casos secuenciales M1 y cinco controles seriales C.
Las 24 carreras M1 compartidas se repiten también en la regresión. La clase
AncestorMediaConcurrencyTest original completa pasa sin cambios, incluidos
H1, deduplicación y ACK incierto. Los 1213/1205 reales heredados conservan sus
assertions y atribución de víctima/rollback. C12C-H1 está **corregido y validado
por la auditoría diferencial independiente**; no se reescribe el
HIGH ni el NO-GO de su evidencia histórica.

La auditoría diferencial requerida para el cierre LOCAL de C1.2-C está superada;
sus condiciones y la decisión de commit conjunto se registran en §28.5.
No se cierran D07–D10, c3 ni DE-1/DR-1/DE-2/DM-1/DM-2/DM-3. Este cierre no
ejecuta commit, Git de escritura, remotos, staging/producción ni despliegues.

### 28.5 Cierre documental C1.2-C + M1 tras auditoría diferencial

Según los dictámenes independientes de Claude comunicados por el usuario:
**E6-C1.2-C-M1 GO** y **E6-C1.2-C GO WITH CONDITIONS para cierre LOCAL**.
No quedan BLOCKER, HIGH ni MEDIUM pendientes en este bloque ni correcciones
adicionales de código obligatorias. **C12C-H1 corregido y validado** en los dos
caminos autorizados: sustitución/retirada de portada y DELETE directo Category.
La reproducción original permanece activa e idéntica. Se conservan el HIGH,
el NO-GO y las ejecuciones rojas de las evidencias históricas, sin reescribirlas.

La cualificación comprende **522 casos PASS, 881 workers/conexiones distintas
y 436 esperas InnoDB** por matriz completa; no convierte los controles
secuenciales ni las inyecciones en carreras operacionales. Suite completa
oficial: **4.492 PASS, 67.722 aserciones, exit 0**, manteniendo 256M.
Las excepciones acotadas autorizadas son las descritas en §28.1: helper
compartido, decisión de cleanup antigua en CompetitionImageService, adopción
en AncestorMediaCleanup y filtro exclusivo de media en deleteCategory. No se
extienden al coordinador, evaluación histórica, lifecycle global ni Stage 2.

Se conservan C-L1…C-L6 (§28.3) y los LOW heredados de B (§26.7). La cobertura
específica LOW-5 de B quedó acreditada en C; no resuelve DE-2. C-L2 recibe la
reproducción secuencial M1. LOW-6 de B sigue limitando la comprobación de sus
wrappers desaparecidos; las herramientas persistentes C/M1 no reconstruyen
aquella prueba histórica. Permanecen los límites de ManagedMediaDomain,
los prerrequisitos internos de Laravel y la navegación Blade LOW-9.

#### Hallazgos LOW de la auditoría diferencial M1

Los cuatro hallazgos siguientes son **LOW y no bloqueantes** para el cierre
LOCAL; no requieren correcciones adicionales de código. Se registran conforme
al detalle de la auditoría independiente de Claude facilitado por el usuario.

| ID | Hallazgo, alcance y límite conservado |
| --- | --- |
| M1-L1 | **Precisión del aislamiento.** `ownership_read_isolations: REPEATABLE-READ` mide `@@tx_isolation` de la sesión, no necesariamente el aislamiento efectivo de la transacción. E6 configura READ COMMITTED para la siguiente transacción e INNODB_TRX confirma el READ COMMITTED real de la unidad E6. Es una etiqueta imprecisa de la evidencia, no un defecto transaccional. Se precisa la documentación sin modificar la evidencia histórica. |
| M1-L2 | **Trazabilidad intermedia.** ManagedMediaOwners.php se modificó durante un intento intermedio; `h1-original-01` utilizó una versión anterior del helper. Las ejecuciones finales emplearon fuentes estables y revalidaron la corrección completa. No queda una regresión identificada por este hecho; el intento temprano no sustituye la acreditación final. |
| M1-L3 | **Documentación concurrente con las pruebas.** Durante las verificaciones finales se editaron exclusivamente documentos, sin modificar el PHP utilizado por esas pruebas. Los hashes finales de las fuentes ejecutables coinciden con las fuentes auditadas. La estabilidad acreditada de fuentes ejecutables no implica identidad de las versiones documentales durante esos runs. |
| M1-L4 | **Garantía multimedia acotada.** Depende del contrato operacional de claves nuevas. Algunas intercalaciones pueden conservar huérfanos, aceptados como retención conservadora frente a eliminar archivos aún referenciados. Los lifecycles de Avatar, News y Sponsor no incorporan esta nueva comprobación: en esos dominios compartir una clave exige SQL externo o está impedido por índices únicos, según el dominio. No acredita seguridad frente a reasignaciones mediante SQL privilegiado, referencias externas ni S3. |

Consultar propietarios en los seis ManagedMediaDomain, incluidas noticias con
soft delete, no amplía los caminos de cleanup corregidos: siguen limitados a
portadas de competición y a los DELETE autorizados. Los límites de M1-L4 se
conservan junto con los de C-L1…C-L6 y B; no se convierten en nuevas garantías
globales ni en políticas permanentes.

**Decisión de integración: un único commit local C1.2-C + M1**, por dependencia
entre la reproducción C12C-H1 y su corrección. Registrar sólo C dejaría activa
la regresión fallida; el conjunto incluye reproducción, corrección y evidencia
validada. No se ejecuta el commit en este cierre y Git sigue bajo control del
usuario. Inventario conjunto: **21 archivos, seis modificados y quince nuevos**;
índice vacío sobre `develop @ 8ddc37404bb4c1bd9485ceaa6066778596b6be97`.

**Cierre LOCAL no equivale a aptitud de despliegue.** Siguen abiertos D07–D10
(Cup directo y regeneración), DM-2 como prerrequisito de c3, c3, despliegue
previamente autorizado de c2/c2b Stage 1, políticas permanentes
DE-1/DR-1/DE-2/DM-1/DM-2/DM-3, validación del almacenamiento de producción
(incluidas semánticas S3 no ensayadas) y los demás gates ya documentados.
P1/P2 y la contención temporal N-1 A no cambian. **LOCAL ONLY / NOT DEPLOYABLE**.

## 29. E6 D07-D10-B0 — Contrato documental y decisiones ratificadas

### 29.1 Estado, fuentes e integridad

**B0 DOCUMENTAL, 2026-11-24. LOCAL ONLY / NOT DEPLOYABLE.** Baseline verificado:
`develop @ 596a5aa2e49314206d62343352ae5cd288bac3a0`, índice y árbol limpios
antes de editar. C1.2-B y C1.2-C + M1 ya están commiteados. Este registro
consolida el análisis y su auditoría; no implementa ni autoriza B1–B5.
**DP-1…DP-8: APROBADAS PARA IMPLEMENTACIÓN LOCAL** por ratificación expresa
del usuario el 2026-11-24, con las delimitaciones de §29.9. Las secciones
§§29.2–29.8 conservan su redacción de diseño; donde dicen «propuesto» describen
ahora el contrato aprobado, todavía **NO IMPLEMENTADO**. La aprobación no
autoriza B1–B5 ni resuelve políticas permanentes pendientes.
No se crean ADR ni se modifican ADR-062/063. Para D07–D10 este apartado
concreta las propuestas iniciales de §§7–12; las aprobaciones previas no se
amplían y el comportamiento ejecutable sigue siendo el anterior a B1–B5.

Informes leídos íntegramente, persistidos fuera de Git y /tmp en el paquete
`/home/robert/galotxas-e6-audit/galotxas_D07-D10_handoff_arquitectura_20261124/`:

| Informe | SHA-256 verificado contra SHA256SUMS del paquete |
| --- | --- |
| [D07-D10-analisis-codex.md](/home/robert/galotxas-e6-audit/galotxas_D07-D10_handoff_arquitectura_20261124/D07-D10-analisis-codex.md) | `6e5253fddcd540abd9e2867ec962f3d19d45136873de88412ef4584d73a1f71b` |
| [D07-D10-auditoria-claude.md](/home/robert/galotxas-e6-audit/galotxas_D07-D10_handoff_arquitectura_20261124/D07-D10-auditoria-claude.md) | `4576e6133186a210d68843ad66309aeac6a841ab7525d898e0bc42b25278f73f` |

La ruta sin subdirectorio citada en la auditoría era inexistente; el usuario
identificó después este paquete. Ambos archivos existen y `sha256sum -c
SHA256SUMS` da OK. A-M0 queda acreditado únicamente en su requisito de
persistencia e integridad; no se usa el historial privado como fuente canónica.
Los informes son antecedentes auditables; este contrato en el repositorio
registra las propuestas actuales sin reescribir los informes históricos.

La auditoría concluye **GO WITH CONDITIONS para B0**, sin BLOCKER, con A-H1 HIGH,
A-M0…A-M6 MEDIUM y A-L1…A-L5 LOW. **NO-GO para B1–B5 hasta fijar el contrato**.
Las propuestas de este apartado no equivalen a remediación ejecutable ni a una
nueva auditoría independiente. No se ejecutan tests ni SQL en B0.

Etiquetas de autoridad: **HECHO** = código/esquema o evidencia previa concreta;
**REGLA APROBADA** = ADR-062/063, P1/P2, D1/D2 y N-1 A en su alcance D01–D06;
**DP APROBADA** = decisión DP-1…DP-8 ratificada para desarrollo local, sin
implementación; **PROPUESTA** = elemento de diseño no cubierto por una DP
aprobada; **HIPÓTESIS** = garantía que exige pruebas nuevas;
**LÍMITE** = alcance no cubierto. No convertir una hipótesis en evidencia.

### 29.2 Hechos existentes y matriz por operación

**HECHOS.** D07–D10 son cuatro rutas Blade administrativas (§2.1), con sesión,
CSRF, autenticación y administrador activo. Los únicos callers operacionales
encontrados son sus dos controladores; los métodos públicos de los servicios
siguen siendo entradas internas y deberán protegerse allí. No hay borrado
individual de partido/ronda, borrado puro de Liga ni regeneración parcial
arbitraria. D10 es el reemplazo parcial fijo existente.

Actualmente los generadores usan `DB::transaction`, admiten ambient y eligen RC
sólo en raíz Laravel. El evaluador E6 expresa la historia de sus scopes de
reemplazo, pero no deniega por procedencia: `generation_manifests` sólo se cuenta
como protegido en contenedores; `geneses` y `retained_manifests` aparecen en
`preparatory`, ignorado por el evaluador. Integrar sólo `evaluate` dejaría A-H1.

En la matriz, C son categorías bloqueadas; R las rondas eliminadas; M los
partidos por `round_id IN R`; E es vacío en las cuatro operaciones. El alcance
del lector coincide con el borrador actual. Los resultados futuros son
**PROPUESTOS, NO IMPLEMENTADOS**. Se conservan los guards actuales, sin usar
`protected_category` como veto de categoría completa para fixtures retenidas.

| Operación y scope | R/M exactos | Evidencia protegida y datos conservados | Reglas deportivas existentes | Procedencia propuesta | Resultado permitido y error esperado | Pruebas que deberán adaptarse |
| --- | --- | --- | --- | --- | --- | --- |
| D07 `generate`; `league(championship_id)` / `league_replace` | C = todas las categorías del Championship; R = type=league en C; M por esas rondas. Una unidad por campeonato. | No perder señales deportivas, actores, reportes, requests, revisiones, causas ni fuentes oficiales de R/M. Conservar entradas, equipos, inscripciones y toda procedencia; cualquier protegido en M bloquea el lote. | Oficiales vigentes de Liga/Copa y cualquier histórico; rechazar Copa/estructura dependiente, estados no scheduled, reportes/requests; 2–10 aprobados por categoría, retirados excluidos según guard vigente, clasificación, ventana y ocupación. | DP-1: rechazar con cualquier genesis en C, incluso generación inicial. No interpretar payloads ni crear manifests. | Crear/reemplazar Liga intacta sin genesis si todos los guards permiten. Error deportivo existente primero cuando proceda; después rechazo histórico o de procedencia; ausencia tipada/errores según §29.4. | ResultRevisionRegenerationFailureTest (Liga); 8 revisiones y 8 manifests de Liga en AncestorGeneratorBoundaryConcurrencyTest; desaparición; workers Venue/Withdrawal. |
| D08 `generateSemifinals`; `cup(category_id)` / `cup_replace` | R = todas type=cup de Category, incluidas Final/tercer puesto previos; M por R. | Proteger evidencia afectada en toda Copa; conservar Liga y su historia, participantes y procedencia de Liga. | Guard oficial/histórico de Copa; veto de generación con retiradas, ranking top 4 (1–4 y 2–3), clasificación, ventana y capacidad; sustituibilidad de toda Copa. | DP-2: genesis/manifests de Liga ajenos no bloquean. No existe procedencia de Copa. | Dos semifinales si guards y E6 permiten; rechazo existente o E6 de sustitución; sin destrucción parcial. | ResultRevisionRegenerationFailureTest (cup); casos cup-regenerate-preparatory con revisión; preservar éxito con manifest de Liga; desaparición y workers. |
| D09 `deleteCup`; `cup(category_id)` / `cup_replace` | Mismo R/M que D08, sin INSERT de reposición. | Conservar Liga, Category, participantes y procedencia de Liga; no borrar evidencia de los partidos retirados. | Guard oficial/histórico de Copa y assertReplaceable; no exige Liga ni llama a assertCupGenerationAllowed. No importar el veto global de retirada de D08/D10. | DP-2: procedencia de Liga ajena no bloquea; no inventar lifecycle de Copa ni DM-1 para esta procedencia ajena. | Eliminar Copa intacta; con R vacío puede ser no-op exitoso con raíz viva. Rechazo E6 con texto de eliminación de Copa, sin success. | ResultRevisionRegenerationFailureTest (delete-cup); casos cup-delete con revisión; preservar éxito con manifest de Liga; nuevas ausencias y carreras D09. |
| D10 `generateFinals`; `finals(category_id)` / `finals_replace` | R = type=cup AND phase=cup AND stage IN(final,third_place); M por R. | Proteger sólo evidencia de R/M sustituidos; retener semifinales validadas con reportes/revisiones y conservar Liga/participantes/procedencia. | Guard oficial/histórico de Copa; dos partidos en la semifinal seleccionada, validados, tanteos completos sin empate; ganadores/perdedores, guard de retiradas, clasificación y pistas específicas. | DP-2: procedencia de Liga ajena no bloquea. No hay semifinales manifestadas de Copa en este esquema. | Final y tercer puesto atómicos si el conjunto sustituido es intacto. No denegar por historia coherente retenida en semifinales; sí por integridad discordante (§29.6). | ResultRevisionRegenerationFailureTest (finals); nuevas pruebas de semifinales retenidas, ausencia y carreras; VenueOccupancyRaceWorker (finals). |

Los 24 casos de revisión de AncestorGeneratorBoundaryConcurrencyTest se
distribuyen 8 Liga y 16 Copa; los 24 de manifest se distribuyen igual. D10
requiere cobertura propia, no está en esa parametrización de 48 casos.

### 29.3 DP-1, DP-2 y DP-3 — Procedencia y precedencia aprobadas

**DP-1 — APROBADA PARA IMPLEMENTACIÓN LOCAL; TEMPORAL.** Gate temporal fail-closed de Liga en el
llamador D07: tras leer/evaluar en la raíz E6, denegar si
`evidence.preparatory['geneses'] > 0` en cualquiera de C. Ausencia o valor
ilegible de esa evidencia es fallo técnico cerrado, nunca cero implícito.
No cambiar lector, evaluador ni coordinador. Manifests y observaciones exigen
genesis NOT NULL y sus FK activas; el criterio cubre también procedencia
incompleta/desconocida y manifest sin fixtures, sin analizar JSON.

**Coste funcional explícito:** puede impedir una primera generación con sólo
genesis y sin partidos. No se afirma que los datos locales/remotos estén vacíos:
que no exista writer operacional no prueba ausencia de filas. Es contención
del comando D07 hasta workflow autorizado, no reclasificación de genesis como
historia permanente. No altera el permiso aprobado de borrar un contenedor
con genesis aislada. Retener el manifest sin continuidad verificable no basta;
la futura generación instrumentada exige plan, fixtures y nueva secuencia
atómicos mediante c3. DP-1 no activa ese writer ni depende de interpretar
manifests sintéticos. No se implementa el gate en B0: A-H1 sigue OPEN.

**DP-2 — APROBADA PARA IMPLEMENTACIÓN LOCAL.** La procedencia estructurada actual es de
Liga: para D08/D09/D10 es ajena a sus fixtures de Copa y no añade veto por
genesis/manifests de la misma Category. Conservar la historia afectada y los
guards propios de cada operación; D08 y D09 difieren por negocio, no por una
procedencia de Copa inexistente. D10 no elimina semifinales. Cualquier futura
procedencia de Copa exige diseño/autorización específicos; no inferirla de
IDs en JSON. Esto concreta ADR-063 sin modificarla.

**DP-3 — APROBADA PARA IMPLEMENTACIÓN LOCAL.** Orden lógico dentro de la raíz:

1. Prefijo y guard oficial aplicable, vigente e histórico pertinente.
2. `read` histórico y `evaluate` E6 sin DML destructivo. Retener el resultado:
   evaluarlo antes no obliga a lanzar antes su mensaje. Un fallo de integridad
   del lector sí aborta inmediatamente, sin perseguir referencias discordantes.
3. Guards/validaciones existentes del generador ejecutables sin destrucción,
   en su orden y con sus mensajes: estado, resultados, requests, retirada,
   elegibilidad, estructura, clasificación y condiciones de planificación.
4. Denegar si E6 no autoriza. DENY_PROTECTED > DEFER_PRODUCT > ALLOW_CORE se
   mantiene en la evaluación, sin que siempre sustituya al mensaje deportivo.
5. Gate de procedencia DP-1 exclusivamente en D07.
6. Comparar categorías (D07), R y M de la evidencia con los IDs exactos del
   borrador; revalidar identidad/pertenencia y `assertEvidence` del mismo
   contexto. Preparar comprobaciones de persistencia; ningún permiso por
   relaciones precargadas o por un SELECT externo anterior.
7. Sólo entonces operación destructiva, asignación/persistencia y COMMIT
   únicos; verificar DELETE/altas como exige §29.6.

Venues se bloquean en el lote ordenado posterior a competición/evidencia,
sin nuevos locks de competición después. Las comprobaciones dependientes de
Venue conservan sus textos; las que requieren quitar la ocupación propia y
calcular slots tras DELETE sólo se ejecutan después de ALLOW y los gates.
Su fallo revierte el reemplazo completo. No adelantar un DELETE para dar
precedencia al mensaje de capacidad ni prometer que todo error de asignación
puede calcularse antes de autorizar. No cambiar las reglas de ocupación.

DE-1 y DR-1 ya son rechazados por los generadores. DE-2 no aplica porque no
destruyen solicitudes/pagos. No extender N-1 A (D01–D06) a calendarios ni
aprobar políticas finales. Si sobrevive un DEFER conocido, mantener su rechazo
existente; un motivo inesperado requiere diagnóstico técnico cerrado. En
ningún caso DEFER concede permiso. Textos E6 propuestos, distintos entre sí:

- D07/D08/D10: «No se puede sustituir este calendario porque alguno de sus
  partidos conserva historia protegida».
- D09: «No se puede eliminar la Copa porque alguno de sus partidos conserva
  historia protegida».
- Gate D07: «No se puede generar o regenerar la Liga: la procedencia existente
  requiere un workflow de generación compatible que todavía no está disponible».

### 29.4 DP-4, DP-5 y DP-6 — Ausencia, ocupación y diagnósticos Blade

Las tres decisiones siguientes están **APROBADAS PARA IMPLEMENTACIÓN LOCAL**. No se
introducen API/envelope nuevos, renderer global ni cambios de autorización.
Conservar los redirects/flashes de éxito de las cuatro rutas tras éxito
confirmado. El adaptador específico comprobará primero el outcome autoritativo,
antes de desenvolver dominio, ausencia o conflicto de ocupación.

**DP-4.** Ausencia tipada de Championship en D07 y de Category o su Championship
en D08–D10, con modelo/ID y HTTP estándar 404 si desaparecen tras binding o
espera y no se puede continuar. Hoy el concern sólo propaga Category ausente;
Championship ausente puede dar 302 genérico. El cambio observable requiere
pruebas nuevas. D07 con Championship vivo reenumera las categorías restantes;
no exige 404 si puede continuar ni confunde conjunto vacío con raíz ausente.
Un fallo de integridad o una finalización incierta no se convierte en ausencia.

**DP-5.** Preservar VenueOccupancyConflictException y su mensaje cuando el
1062 real corresponde al índice `game_matches_venue_occupancy_unique`.
El latch E6 conserva el fallo SQL y puede envolver la traducción de dominio;
no basta el catch actual ni el errno aislado. Sólo con `rolled_back`
confirmado, causa única identificada de ocupación y sin fallos adicionales
de rollback, compensación/restauración, se recupera el mensaje específico.
El preflight de ocupación sin error SQL mantiene igualmente su mensaje tras
rollback normal confirmado. B1 debe verificar cómo conservar la identificación
tipada de la causa real sin cambiar el coordinador ni el latch; un 1062 de
otro índice nunca se traduce por analogía. 1213/1205 son concurrencia y
1451/1452 inesperados son técnicos, no ocupación ni DENY histórico.

**DP-6.** Adaptador local con diagnósticos saneados e incidente correlacionable;
mensajes propuestos aplicables a generar, reemplazar o eliminar Copa:

| Outcome autoritativo | Mensaje Blade propuesto / tratamiento |
| --- | --- |
| `not_started` | «El cambio de calendario no se ha iniciado. No se han realizado cambios en esta operación». No afirmar rollback ejecutado. |
| `rolled_back` | «No se pudo completar el cambio de calendario. Los cambios de base de datos se han revertido». Sólo aquí puede prevalecer una causa conocida y segura de dominio, ocupación o ausencia; 1213/1205 llevan conflicto de concurrencia, sin reintento automático. |
| `rollback_unconfirmed` | «No se ha podido confirmar la reversión del cambio de calendario. Requiere revisión administrativa. No repitas la operación». |
| `commit_uncertain` | «No se ha podido confirmar si se completó el cambio de calendario. Requiere revisión administrativa. No repitas la operación». Sin afirmar éxito ni rollback. |
| `committed` con fallo posterior | «El cambio de calendario se ha confirmado, pero una tarea posterior ha fallado. Requiere revisión administrativa. No repitas la operación». No intentar deshacer ni repetir lo confirmado. |

Un rechazo ordinario de dominio/ausencia puede propagarse sin wrapper cuando
la raíz ya confirmó rollback; eso no autoriza a deducirlo de un Throwable
arbitrario. La clasificación se apoya en el contrato de la raíz y sus
diagnósticos, conservando las colecciones de fallos. Un logger fallido no
puede sustituir el outcome. Sin SQL/constraints/paths/datos personales en el
feedback; redirect a página administrativa superviviente si falta el Referer.
No recomendar retry destructivo por un mensaje genérico heredado. No se
inventan tareas post-COMMIT: cubrir esa frontera mediante inyección sin
afirmar que existe hoy un callback deportivo en los generadores.

### 29.5 DP-8 — Prerrequisitos Eloquent y raíz exclusiva

**APROBADA PARA IMPLEMENTACIÓN LOCAL.** Crear en B1 una clase específica, nombre propuesto
`ScheduleGenerationPrerequisites`, en vez de extraer/refactorizar
AncestorDeletionPrerequisites. Inventario de comportamientos que deberá
verificarse explícitamente, antes y después del boot fuera de la raíz:

| Grafo | Comportamientos propuestos permitidos dentro de E6 |
| --- | --- |
| Championship, Category, CategoryOfficialResult | Lectura/relectura y locks; casts/enums y relaciones actuales auditadas. No mutación de metadatos ni oficiales. |
| Round, GameMatch | Lectura/locks; INSERT de fixtures de reemplazo; DELETE del conjunto autorizado. Eloquent Round::delete dispara eventos; DELETE por builder/cascada no dispara callbacks de cada hijo. |
| CategoryEntry, Team, Venue | Lectura/locks y composición/planificación actuales; sin alta, baja, cambio de estado ni reasignación de participantes/pistas. |
| Ranking D08: Player, User, PublicIdentityAuthorization y relaciones Team.players/team_members | Lecturas de entradas aprobadas, resultados de Liga, identidades y pivote de equipo del ranking actual. No cambiar perfiles/autorizaciones, emitir tokens, notificar ni escribir pivotes. Las relaciones existentes no autorizan recorrer otras no utilizadas. |

Cubrir `retrieved` en todo el grafo; `creating/created/saving/saved` en las
altas de Round/GameMatch; `deleting/deleted` en Round y cualquier ampliación
del borrador. Inventariar también eventos de actualización, boot callbacks,
observers, atributos, scopes, casts/accessors ejecutables, hooks de conexión
y callbacks de transacción, rechazando extensiones desconocidas. No copiar
una lista genérica de traits: User hereda Authenticatable y usa HasFactory,
HasApiTokens y Notifiable. Deben revisarse y permitirse sólo los comportamientos
concretos utilizados en este grafo; su presencia no autoriza emitir tokens o
notificaciones ni añade modelos de esas relaciones al recorrido deportivo.
El pivote framework de team_members requiere revisión de su hidratación.

Sólo comportamientos framework de boot identificados por origen exacto, como
el descubrimiento de observers ya auditado, podrán exceptuarse; no admitir
listeners de aplicación/comodines nuevos por considerarlos «sólo lectura» sin
revisión. DB::listen no recibe bypass de test. Preparar servicios framework
que puedan retener Connection y verificar lifetime conforme a LC-8/LC-9.
Builders/relaciones se construyen dentro de la raíz en la conexión E6; el
modelo recibido transporta identidad, no evidencia precargada.

Una única llamada `run(..., reportPreflightFailure: true)`, nivel 1, un scope,
PDO fijado y RC de la raíz. Al integrar cada generador se sustituirán su
`DB::transaction` y SET TRANSACTION propios: no envolverlos en otra raíz ni
dejar el lector en nivel 2. Rechazar ambient RC/RR/PDO antes de mutar sin
revertir trabajo externo por el mero rechazo de entrada. Sin reconexión,
replay, DDL, raw PDO ni supresión de errores. No se toca ahora el núcleo E6.

### 29.6 Hallazgos de auditoría y obligaciones abiertas

Las correcciones de formulación se registran aquí; **los defectos de diseño
pendientes no se declaran RESOLVED** por escribir una propuesta. A-H1 y las
remediaciones ejecutables requieren aprobación, implementación, pruebas y
auditoría de sus bloques. A-M0 acredita persistencia; A-M6 corrige además una
contradicción documental efectiva de §11.3, no su harness todavía intacto.

| ID | Hallazgo y tratamiento documental B0 | Estado / dependencia |
| --- | --- | --- |
| A-H1 HIGH | ALLOW_CORE de D07 no expresa procedencia. DP-1 añade gate del llamador sobre preparatory.geneses, sin cambiar lector/evaluador. | OPEN — corrección ejecutable pendiente. DP-1 aprobada como diseño; el gate no existe hasta implementarlo y verificarlo en B3. |
| A-M0 MEDIUM | Informes ausentes de su ruta inicial y dependencia de historial privado. Paquete persistente leído y SHA256SUMS verificado (§29.1). | Persistencia/integridad acreditadas en B0; no equivale a aprobar el diseño. |
| A-M1 MEDIUM | Manifest solo no cubre frontera genesis/observación. DP-1 usa genesis y registra el coste de bloquear primera generación. | OPEN; DP-1 aprobada, implementación y pruebas B3 pendientes. |
| A-M2 MEDIUM | Sobreextensión a Copa. DP-2 limita procedencia a Liga y mantiene los 16 éxitos sintéticos de Copa. | OPEN; DP-2/DP-7 aprobadas, pruebas B2 pendientes. |
| A-M3 MEDIUM | Precedencia de mensajes no fijada. DP-3 separa lectura/evaluación de lanzamiento y no extiende N-1 A ni DE-2. | OPEN; DP-3 aprobada, pruebas de coexistencia de motivos pendientes. |
| A-M4 MEDIUM | El latch convierte 1062 de ocupación en fallo E6; el handler genérico pierde su texto. DP-5/DP-6 exigen outcome primero y causa identificada. | OPEN; DP-5/DP-6 aprobadas, adaptador B1 e integración B2/B3 pendientes. |
| A-M5 MEDIUM | Ranking alcanza User con traits adicionales; no copiar prerrequisitos ancestrales. DP-8 enumera grafo y conductas. | OPEN; DP-8 aprobada, preflight y pruebas B1 pendientes. |
| A-M6 MEDIUM | Workers ambient y DB::listen incompatibles. §11.3 corregido; §29.7 conserva las aserciones y propone adaptación acotada. | Contradicción documental corregida; DP-7 aprobada; harness OPEN en B2–B4. |
| A-L1 LOW | Championship ausente ya tenía diseño previo; mutate lo bloquea antes de Category y hoy puede ocultar ambas ausencias con genérico. | DP-4 aprobada; 404 tras espera no implementado ni ejecutado. |
| A-L2 LOW | assertLocalReferences valida todos los partidos de la categoría, incluidos los retenidos: Liga discordante puede bloquear D08/D10. | Sobreprotección conservadora admitida por el diseño propuesto, explícita y sin estrechar el lector protegido. No equiparar a historia eliminada. |
| A-L3 LOW | Se ignora retorno de Round::delete y conteos de DELETE. | OPEN; exigir retorno verdadero y conteos \|R\|/\|M\| en integración; alta no persistida también aborta. |
| A-L4 LOW | generateFinals selecciona first() si hay varias rondas de semifinales. | Preexistente, fuera de E6; no afirmar unicidad global ni corregirlo silenciosamente. |
| A-L5 LOW | Writers actuales no cambian Category.championship_id: CategoryMutationService no lo rellena. | Revalidación defensiva, no carrera operacional de reparenting; SQL sintético se etiqueta aparte. |

**PROPUESTA de persistencia (A-L3):** comparar categorías/R/M bloqueados con la
evidencia antes del DML; exigir que DELETE de partidos afecte exactamente |M|
y que los de rondas afecten |R|. En Copa agregar conteos por ronda y exigir
Round::delete() verdadero; un veto o una diferencia es fallo técnico con
rollback, no no-op ni ALLOW nuevo. Los conteos son de DELETE explícitos, no
sumas de cascadas. Exigir altas efectivamente persistidas con identidad y
pertenencia previstas; nada de success por un modelo no insertado. Las
comprobaciones pos-DML siguen dentro de la misma raíz y preceden al COMMIT.

**EVIDENCIA PREVIA:** C1.2-C observó 1451 y rollback con revisiones tras reset;
con manifest sintético observó sustitución por generador no instrumentado.
Esto caracteriza el límite, no acredita c3 ni justifica conservar el éxito de
Liga bajo DP-1. La inversión real Category X → Championship S (slug) frente a
Championship X → Category X está demostrada en C; víctima observada allí:
writer de Category. No se demuestra aquí la víctima del futuro generador E6.

**HIPÓTESIS pendientes:** estabilidad R/M frente a todos los writers, interacción
de FK/índices, eventos dentro de raíz, recuperación del texto 1062, ausencia
tras esperar, fallos entre DELETE/INSERT y víctimas de 1213/1205. El generador
no añade lock de Season; eso no prueba libertad universal de ciclos en la
jerarquía. No hay carreras nuevas, muestras remotas ni pruebas S3 en B0.

### 29.7 DP-7 — Adaptaciones de pruebas aprobadas, todavía no realizadas

**APROBADA PARA IMPLEMENTACIÓN LOCAL, acotada a las adaptaciones de esta tabla.**
No se ha modificado ninguna prueba en B0. Preservar datos, integridad y evidencia histórica;
no eliminar pruebas, suavizar aserciones, crear bypass ambient ni tolerar
1451 como protección funcional. Detalle de aceptación en
[testing B0](05-testing.md#e6-d07-d10-b0--plan-de-pruebas-aprobado-no-ejecutado).

| Archivo / casos exactos identificados | Cambio futuro acotado y aserciones conservadas |
| --- | --- |
| ResultRevisionRegenerationFailureTest, test_fk_rejection… (4 operaciones) | Rechazo E6 antes de cualquier DELETE; no QueryException 1451 reportada; snapshot idéntico, dos revisiones y spare intacto; semifinales conservadas en finals. Mantener fallo 1451 ajeno como técnico. Sustituir DB::listen por captura PDO sin listener de aplicación, contando DELETE intentados/ejecutados. |
| AncestorGeneratorBoundaryConcurrencyTest, revision (24) | Rechazo histórico E6 con rollback confirmado observado, cero COMMIT/DELETE y before==after. No exigir wrapper SQL 1451; conservar espera y ausencia de filas parciales. |
| Misma clase, manifest (24) | Cambiar sólo 8 league a rechazo DP-1. Conservar los 16 cup-regenerate-preparatory/cup-delete exitosos con procedencia de Liga ajena, manifests intactos y DELETE ancestral denegado. |
| Misma clase, after_ancestor_disappearance (4) | Cambiar 302 genérico a 404 si se aprueba DP-4; cero altas parciales/success. Añadir cobertura propia D09/D10 y Category ausente; no atribuirla a los cuatro casos existentes. |
| VenueOccupancyConcurrencyTest y Support/VenueOccupancyRaceWorker.php | Casos generate_league/generate_cup/generate_cup_finals ejecutados como raíz, sin DB::transaction envolvente/SET externo. Barrera PDO dentro de la raíz antes de COMMIT; conservar slots, espera, rollback y conflictos. |
| CompetitionWithdrawalWriterConcurrencyTest y Support/CompetitionWithdrawalWriterRaceWorker.php | Ramas league/cup en procesos raíz sin beginTransaction/RR previo; barreras PDO. Conservar Liga sin retirado (3 partidos del fixture), Copa rechazada por retirada y preview caducado tras generación primero. No alterar ambient de otros writers soportados. |

### 29.8 Secuencia, allowlists propuestas y gates

Estos B0–B5 son subbloques **D07–D10**, no renumeran c2/c2b/c3 ni los B3/B4
de oficialización/retiradas de G0.3. Su mera enumeración no autoriza cambios.

| Bloque | Alcance y allowlist propuesta | Cierre exigido |
| --- | --- | --- |
| B0 | Sólo docs/39, 01, 04, 05, 06 y CURRENT_STATE. Informes externos preservados; docs/07 intacto. | Contrato trazable, diff-check y revisión del usuario; sin tests/SQL ni aprobación DP implícita. |
| B1 | Tres clases nuevas, dos tests y soporte PDO enumerados abajo; actualizaciones de estos seis docs. | Prerrequisitos, mensajes/outcomes y ocupación verificados con raíz real y fallos inyectados; auditoría independiente. Sin cambiar controladores/generadores/concern, sin wiring operacional. |
| B2 — Copa | GenerateCupService, CategoryController, excepción acotada del concern compartido y pruebas/soporte enumerados abajo; estos seis docs. | D08/D09/D10 con criterios separados, filas afectadas/altas verificadas, errores sin regresión y carreras propias reales; auditoría independiente. La rama D07 del concern conserva su comportamiento hasta B3. |
| B3 — Liga | GenerateLeagueScheduleService, ChampionshipController y ramas Liga de adaptador/concern/tests, gate DP-1. Requiere allowlist detallada al autorizarlo. | Campeonato completo atómico, gate genesis inicial/regeneración y ocho manifests afectados; pruebas/carreras y auditoría propias. |
| B4 — cualificación | Cruces entre operaciones/ancestros/writers; harness C1.2-C con procesos PHP/PDO distintos y observer. | INNODB_LOCK_WAITS real, 1213/1205 con víctima/rollback, alcance y ausencia de parciales; auditoría independiente. |
| B5 — cierre local | Regresión oficial a 256M, integridad protegida, evidencias y docs. | PASS y auditoría diferencial, sin aptitud de despliegue implícita. |

Allowlist **propuesta, no autorizada todavía como permiso de implementación**, rutas relativas a `backend/`; los nombres nuevos son
de diseño y no existen por este registro. No es permiso abierto para crear
otros soportes o modificar harnesses previos:

- B1, nuevos: `app/Services/CompetitionHistory/ScheduleGenerationPrerequisites.php`,
  `app/Http/Responses/ScheduleMutationResponse.php`,
  `app/Exceptions/ScheduleMutationConflictException.php`,
  `tests/Feature/ScheduleGenerationPrerequisitesTest.php`,
  `tests/Feature/ScheduleMutationResponseTest.php`,
  `tests/Support/ScheduleMutationFaultPdo.php`.
- B2, existentes: `app/Services/GenerateCupService.php`,
  `app/Http/Controllers/Admin/CategoryController.php` (sólo delegación),
  `app/Http/Controllers/Concerns/HandlesScheduleMutationErrors.php` (excepción
  compartida acotada), `tests/Feature/GenerateCupServiceTest.php`,
  `tests/Feature/ResultRevisionRegenerationFailureTest.php`,
  `tests/Feature/AncestorGeneratorBoundaryConcurrencyTest.php`,
  `tests/Feature/VenueOccupancyConcurrencyTest.php`,
  `tests/Feature/CompetitionWithdrawalWriterConcurrencyTest.php`,
  `tests/Support/VenueOccupancyRaceWorker.php`,
  `tests/Support/CompetitionWithdrawalWriterRaceWorker.php`. Cambios de ramas
  Copa y observación común imprescindible; no cambiar expectativas Liga antes
  de B3. Las clases B1 sólo admiten ajustes de integración dentro de su contrato.
- B2, nuevos: `tests/Feature/CupProtectedMutationTest.php`,
  `tests/Feature/CupProtectedMutationHttpTest.php`,
  `tests/Feature/CupProtectedMutationConcurrencyTest.php`,
  `tests/Support/ScheduleMutationRaceWorker.php`,
  `tests/Support/ScheduleMutationConcurrencyPdo.php`,
  `tests/Support/ScheduleMutationRaceTestCase.php`.

Ambos bloques pueden actualizar los mismos seis documentos de B0, sin tocar
docs/07. Cualquier ruta adicional requiere justificar/autorizar la ampliación.
La elección de nombres no permite ampliar responsabilidades. B1 prueba por
invocación directa componentes no conectados; B2 conecta sólo Copa y mantiene
protección interna para llamadas sin controlador. La excepción sobre el concern compartido
se autoriza aparte al conectar, no anticipadamente en B1. No extraer código de
AncestorDeletionPrerequisites salvo necesidad técnica demostrada y autorización
excepcional. Ningún bloque modifica coordinador/contexto/conexión/managers,
lector/evaluador/scopes, OfficialResultLockService, writers Stage 2, modelos,
SQL/migraciones, digests, ADR, bootstrap/renderer, rutas, media, runner o 256M.
Si se necesita salir de esa frontera, presentar excepción concreta antes.

Carreras obligatorias: D07–D10 frente a resultado/reset/validación, reporte,
request/confirmación, retirada, oficializar/reabrir, DELETE Category/Championship/
Season, slug, alta de entrada/inscripción/equipo y ocupación entre campeonatos;
D07 contra D07 y D08 contra D08/D09/D10, además de D09/D10 concurrentes cuando
sean significativos. Ambos órdenes alcanzables, PID/CONNECTION_ID distintos,
espera física antes de liberar barrera, aislamiento efectivo en INNODB_TRX y
snapshot externo durante/después. Dos éxitos serializados pueden ser válidos;
no exigir conflicto universal ni idempotencia nueva. Un writer de partido
reemplazado pierde por ausencia sin recrearlo. Tamaños grandes/grafos cruzados
son complementarios; writer c3 inexistente, reapertura sin oficial y retirada
prohibida por Copa no se simulan como carreras operacionales exitosas.

**Antes de B1:** DP-1…DP-8 ya están aprobadas para implementación local
(§29.9). Falta la autorización de implementación separada de cada bloque, con
su allowlist concreta; aprobar decisiones no concede por sí solo permiso para
PHP ni pruebas. Antes de autorizar B2 deben resolverse las observaciones de
coherencia de allowlist de §29.9, sin ampliarla implícitamente.

DE-1/DR-1/DE-2 finales, DM-1/DM-2/DM-3 y E3 siguen PENDING, sin bloquear por
sí solos el núcleo propuesto con rechazos existentes y gate DP-1. **DM-2 sí
es HARD PREREQUISITE de activar c3:** decisión, lifecycle no destructivo
autorizado, implementado y verificado antes del primer manifest operacional.
No adelantar c3, no aprobar procedencia de Copa ni ocultar historia mediante
is_public. Remotos mantienen los gates de c2/c2b y autorización propia.

**Dictamen B0:** decisiones DP-1…DP-8 ratificadas; contrato documental listo
para commit local. NO-GO para B1–B5 sin su autorización de implementación
propia. La
auditoría de entrada sigue siendo GO WITH CONDITIONS; no se atribuye una
auditoría diferencial nueva a este trabajo documental.

### 29.9 Ratificación del usuario y coherencia de allowlist

**2026-11-24 — DP-1…DP-8 APROBADAS PARA IMPLEMENTACIÓN LOCAL** por
instrucción expresa del usuario, con estas delimitaciones vinculantes:

| DP | Condición aprobada |
| --- | --- |
| DP-1 | Gate **temporal** de D07 ante cualquier genesis de Liga en las categorías afectadas, incluso para generación inicial. No interpretar JSON ni extenderlo a Copa. Vigente hasta que exista un workflow de generación instrumentada (c3) autorizado; su retirada exige decisión explícita. |
| DP-2 | La procedencia actual de Liga es ajena a D08–D10. |
| DP-3 | Respetar la precedencia oficial y los mensajes deportivos existentes. La evaluación E6 puede adelantarse a los guards, pero nunca se ejecuta un DELETE o INSERT de reemplazo antes de ALLOW y de todas las verificaciones obligatorias. Las comprobaciones de planificación que necesitan liberar la ocupación propia siguen el orden de §29.3: sólo tras ALLOW y los gates, en la misma raíz y con rollback completo. |
| DP-4 | Ausencia tipada 404 cuando la raíz o el padre requerido haya desaparecido realmente. No ocultar outcomes inciertos. |
| DP-5 | Conservar el conflicto de pista específico sólo si el rollback está confirmado y la causa de ocupación está identificada. |
| DP-6 | Adaptador Blade específico que distinga los cinco outcomes E6, sin sugerir reintentos destructivos inseguros. |
| DP-7 | Autorización acotada a las adaptaciones de pruebas de §29.7. No eliminar aserciones ni modificar evidencias históricas. |
| DP-8 | Clase específica de prerrequisitos Eloquent de generación, con allowlist explícita y revisión particular del grafo de User. Sin modificar AncestorDeletionPrerequisites ni el coordinador E6. |

Estas decisiones **no autorizan implementar B1–B5** ni resuelven DE-1, DR-1,
DE-2, DM-1, DM-2, DM-3 ni E3. A-H1 permanece **OPEN** hasta que el gate DP-1
esté implementado, probado y auditado en B3: aprobar el diseño no equivale a
corregirlo. Los hallazgos A-M1…A-M6 y A-L1…A-L5 conservan sus estados de §29.6.
**LOCAL ONLY / NOT DEPLOYABLE**; todos los gates de despliegue siguen OPEN.

**Coherencia de la allowlist de §29.8 con las decisiones aprobadas.** B1 es
coherente con DP-5, DP-6 y DP-8: clases nuevas, no conectadas y sin tocar el
núcleo. La identificación de DP-5 parece alcanzable sin cambiar el coordinador
(outcome, `databaseError` 1062, `databaseErrorSource` y `operationFailures`
de la excepción de la raíz); es **HIPÓTESIS** que B1 debe verificar con un 1062
real. Observaciones abiertas, registradas **sin ampliar la allowlist**:

1. **Regresión de Copa fuera de la allowlist B2.** También ejecutan D08–D10:
   `AncestorDestructiveConcurrencyTest` + `tests/Support/AncestorRaceWorker.php`
   (cup-*), `CategoryDestructiveWriterConcurrencyTest` +
   `tests/Support/CategoryDestructiveRaceWorker.php` (cup-*),
   `CompetitionWithdrawalWritersTest` (deleteCup/generateSemifinals/
   generateFinals esperan el mensaje de retirada) y
   `OfficialResultMutationGuardTest`. Sus expectativas actuales parecen
   compatibles con DP-3/DP-4 si B2 conserva el orden Championship X → Category X
   (el perdedor por borrado ancestral sigue siendo ModelNotFoundException de
   Championship; por borrado de Category, de Category). Deben declararse
   regresión obligatoria **sin cambios** en B2. Si necesitan adaptación
   (orden de locks, barreras o precedencia de integridad del lector frente al
   mensaje de retirada), requieren ampliación expresa antes de tocarlas.
2. **DP-4 y el concern compartido.** `HandlesScheduleMutationErrors` también
   sirve a D07. El 404 de Championship ausente en D08–D10 debe implementarse
   en B2 sin cambiar el comportamiento de D07 antes de B3 (por ejemplo,
   resolviéndolo en el adaptador de `CategoryController`). §29.8 lo exige;
   la frontera exacta debe fijarse al autorizar B2.
3. **Reparto de los cuatro casos de desaparición.** De los cuatro casos de
   `AncestorGeneratorBoundaryConcurrencyTest::…after_ancestor_disappearance`,
   sólo los dos de Copa cambian en B2; los dos de Liga, en B3.
4. **B3 sin allowlist concreta.** Debe enumerarse al autorizar B3, incluidos
   los casos Liga de los archivos compartidos con B2.

## 30. E6 D07–D10-B1 — Prerrequisitos y respuestas sin conexión operacional

### 30.1 Alcance, baseline y autoridad

**2026-11-26. IMPLEMENTACIÓN LOCAL AUTORIZADA. LOCAL ONLY / NOT DEPLOYABLE.**
Baseline `develop @ f72f43753c5b60531adb3a3595c99d5d53f775bd`, índice vacío,
árbol limpio y sin archivos sin seguimiento antes de editar. El usuario
ratificó la implementación y pruebas locales de B1 dentro de la allowlist
exacta de §29.8. B0 ya está commiteado; sus prohibiciones de implementar sin
una autorización posterior conservan su contexto histórico.

Inventario B1, rutas relativas a `backend/`:

- `app/Services/CompetitionHistory/ScheduleGenerationPrerequisites.php`.
- `app/Exceptions/ScheduleMutationConflictException.php`.
- `app/Http/Responses/ScheduleMutationResponse.php`.
- `tests/Feature/ScheduleGenerationPrerequisitesTest.php`.
- `tests/Feature/ScheduleMutationResponseTest.php`.
- `tests/Support/ScheduleMutationFaultPdo.php`.

Sólo se actualizan además doc39, doc01, doc04, doc05, doc06 y CURRENT_STATE.
No hay wiring operacional, rutas nuevas, cambios de generadores/controladores,
concern, núcleo E6, lector/evaluador, modelos, esquema, Stage 2, multimedia,
rankings, digests, runner, 256M ni ADR. No se ha ejecutado Git de escritura,
operación remota o despliegue. Frontend y knowledge no necesitan cambios:
no cambia ninguna superficie pública ni fuente editorial.

### 30.2 Preflight y auditoría del grafo real

`ScheduleGenerationPrerequisites::assertSupported()` se invoca directamente
fuera de E6. Rechaza una raíz ya establecida, ambient Laravel/PDO, resolver o
conexión desconocidos y registros transaccionales pendientes/staged; no
revierte ni consume trabajo ambiental. Resuelve RateLimiter antes de la
conexión temporal, conforme al problema de lifetime LC-8/LC-9. Inspecciona
estado antes del boot, prepara cada clase y vuelve a inspeccionar modelos y
conexión después. No desactiva eventos ni altera los prerrequisitos ancestrales.

El contrato prepara conservadoramente el mismo grafo completo para Liga y
Copa. La allowlist de definiciones ejecutables se sella mediante SHA-256 de
los archivos revisados de modelos, sus ancestros/traits framework y Pivot.
Esto incluye relaciones, casts/accessors, hooks y métodos, no sólo nombres
de clases. Un cambio en esos archivos exige revisión y actualización explícita
del inventario; no se deben recalcular las huellas automáticamente para eludir
el rechazo. No es una atestación de todos los archivos transitivos de Laravel.

| Modelo / recorrido efectivamente revisado | Comportamiento admitido y observación |
| --- | --- |
| Championship | Lectura, casts nativos/enums/fechas y `categories`; no se recorre `season`, solicitudes ni visibilidad pública. |
| Category | Lectura, `championship`, `entries`, `rounds`, `teams`, `officialResults`; sin escritura de metadatos. |
| CategoryOfficialResult | Lectura/locks y scopes locales League/Cup; no se hidratan rows, snapshots, campeones ni actores oficiales para generar. |
| Round | Lectura/locks, relaciones `category`/`matches`, futura alta y baja; sin boot propio ni callbacks. |
| GameMatch | Lectura/locks, casts de estado/fecha/tanteos y entradas del ranking; futura alta; el borrado por builder no ejecuta eventos de cada hijo. Reports/requests y causalidad usados por guards/lector se consultan por query builder, sin hidratar sus modelos. |
| CategoryEntry | Lectura, player/team/category y relación `withdrawal` usada por elegibilidad. |
| CategoryEntryWithdrawal | Construcción/boot real al resolver `whereDoesntHave('withdrawal')`; la subconsulta no hidrata retiradas ni recorre actor/matches. No se importa su writer. |
| Team | Lectura/locks y `players` sobre `team_members`; sin escritura de pivotes. El lock service usa filas raw para miembros; el ranking sí hidrata Pivot. |
| Venue | Lectura/locks, cast entero y planificación; sin alta/baja ni reasignación. |
| Player | Lectura de identidad y relaciones `user`, `publicIdentityAuthorizations`; no se recorren registros School, declaraciones ni reportes. |
| User | Lectura de nombre/apellidos; sin tokens, notificaciones, verificación de email, políticas ni modificación de credenciales. |
| PublicIdentityAuthorization | Lectura de autorizaciones precargadas por el ranking, casts nativos/enums; no se recorre SchoolEnrollment ni eventos/actores de autorización. |
| Pivot de Laravel | `AsPivot::fromRawAttributes`/hidratación y conexión heredada del padre; sin custom pivot, hooks ni escritura de `team_members`. |

Se revisaron los métodos reales de GenerateLeagueScheduleService,
GenerateCupService, OfficialResultLockService, CompetitionWithdrawalGuard,
BuildCategoryRankingService, BuildCategoryLeagueTableService y elegibilidad.
El ranking usado por D08 es privado (`publicOnly=false`), pero precarga
igualmente identidades y autorizaciones de individuales y de miembros de
equipos. No llega a Season, PersonalAccessToken, DatabaseNotification,
SchoolEnrollment o ProfileDeclaration. No se amplía el recorrido por el mero
hecho de que un modelo declare esas relaciones.

User hereda `Illuminate\Foundation\Auth\User`. HasApiTokens y Notifiable
(incluidos HasDatabaseNotifications y RoutesNotifications), así como los
traits heredados Authenticatable, Authorizable, CanResetPassword y
MustVerifyEmail, no tienen boot/initialize ni registran observers al hidratar
User. `createToken`, `notify`, `notifyNow`, envío de verificaciones y demás
métodos activos exigen una llamada explícita inexistente en este recorrido.
HasFactory sólo actúa al pedir factories; no participa en la generación.
El cast `hashed` de password no se activa al leer nombre/apellidos.
La prueba de ranking hidrata ambos tipos de entrada, User, autorizaciones y
Pivot, comprueba conexiones E6 y cero tokens/notificaciones. Esto no autoriza
invocar esos métodos activos dentro de E6.

Todos los modelos se inspeccionan para `booting/booted/retrieved`,
`creating/created/saving/saved`, `updating/updated/deleting/deleted`,
replicating/restoring/restored, dispatchesEvents, observables, scopes globales,
relaciones dinámicas e inicializadores. También se rechazan macros de builders
y relaciones, callbacks globales de violaciones, colecciones alternativas,
eager loading automático y hooks/listeners de conexión/transacción. Las
propiedades connection, with y touches del grafo están vacías.
La única closure de boot admitida es el sitio exacto del framework
`bootHasEvents`, ligado a la clase concreta: descubre atributos de observers,
ausentes en toda la jerarquía revisada. `bootHasGlobalScopes` descubre atributos
ScopedBy, también ausentes. `initializeHasAttributes` sólo compone los casts
nativos/enums auditados. La excepción del renderer de diagnóstico QueryExecuted
es la misma conducta framework acotada ya revisada por E6; ningún listener de
aplicación ni wildcard recibe permiso.

**Garantías demostradas:** rechazo antes de BEGIN de extensiones registradas,
boot/callbacks inspeccionados sin ejecutarlos, ejecución positiva del grafo
real en la conexión E6, cero tokens/notificaciones y conservación de trabajo
ambiental. **Límites:** no hay aislamiento frente a código PHP arbitrario que
registre un callback después del preflight. B2/B3 deberán ejecutar preflight e
inmediatamente una sola raíz exclusiva, sin intercalar nuevos hooks, sin
reutilizar builders/relaciones precargados como evidencia.

**Reauditoría obligatoria al actualizar Laravel/Sanctum/PHP:** acceso a
bootedCallbacks, traitInitializers, relationResolvers, resolvedCollectionClasses,
macros, callbacks globales, listas privadas de hooks de Connection, origen de la
closure de HasEvents, hidratación de Pivot, flags de save/delete y manager de
callbacks son detalles internos. Las huellas rechazan cambios en los archivos
sellados, pero no cubren todas las dependencias transitivas del framework.
Versiones verificadas: Laravel 12.69.0, Sanctum 4.3.1; ejecución Docker PHP
8.2.32/MariaDB 11.4.10; lint local PHP 8.3.6.

### 30.3 Contratos de persistencia todavía no usados por los generadores

La clase ofrece aserciones sin ejecutar DML: `assertAffectedRows` exige conteo
real igual a la cardinalidad del conjunto autorizado y sin IDs duplicados;
`assertRoundDeleted` exige retorno `true`, `exists=false` y una fila realmente
afectada; `assertInserted` exige Round/GameMatch concretos, contexto E6 activo,
misma Connection, clave positiva, exists/wasRecentlyCreated y fila real en la
unidad fijada. Se prueban veto, alta no persistida, conteo discordante y rollback
real tras DELETE parcial. Son contratos de componentes, no protecciones ya
presentes en D07–D10.

**Obligación pendiente B2/B3:** acreditar identidad/pertenencia/atributos previstos,
igualdad exacta C/R/M con la evidencia y conteos reales de todos los DELETE.
Eloquent `Round::delete()` no devuelve rowCount: las pruebas B1 lo observan
mediante PDOStatement real del soporte, sin listener de aplicación. La futura
integración debe resolver cómo obtener/acreditar el conteo real sin sustituirlo
por un `true`, una bandera de modelo o el tamaño supuesto de una cascada.
B1 no cambia el método de borrado de los generadores ni promete que éstos
consuman ya las aserciones. Los fallos de eventos inyectados después del
preflight son pruebas negativas deliberadas, no excepciones al preflight.

### 30.4 Adaptador Blade, ausencias y precedencia

`ScheduleMutationResponse::fromRootFailure` sólo admite fallos en la frontera
inmediata de `run(..., reportPreflightFailure: true)`. Lee primero el outcome
exterior autoritativo y las colecciones de fallos; no busca una causa anidada
para mejorar el mensaje. La raíz sólo propaga sin wrapper causas ordinarias
tras rollback limpio confirmado; el adaptador reconoce tipos/textos de dominio
exactos bajo ese contrato. Un Throwable arbitrario conserva estado `unknown`
y texto técnico prudente, sin inventar rollback. `technical()` existe para
fallos fuera de esa frontera. El futuro caller debe envolver un rechazo de
preflight conocido con `CompetitionTransactionFailureException::beforeStart`,
sin ejecutar preflight dentro del callback E6.

| Outcome | Tratamiento comprobado |
| --- | --- |
| not_started | Informa operación no iniciada; no afirma rollback ni toca la transacción ambiental. |
| rolled_back | Texto de rollback confirmado; sólo recupera causa única revisada sin fallos de rollback, compensación o restauración. 1213/1205 atribuidos a E6 llevan concurrencia; 1451/1452 y otros SQL siguen técnicos. |
| rollback_unconfirmed | Reversión sin confirmar, revisión administrativa y prohibición de repetir. |
| commit_uncertain | COMMIT sin confirmar; no afirma rollback, éxito ni recomienda repetir. |
| committed con fallo | Informa cambio confirmado y fallo posterior; nunca flash de éxito ni presentación como reversión. |

Los textos nuevos distinguen protección de calendario, eliminación de Copa y
procedencia de Liga. El catálogo cerrado conserva los mensajes deportivos
actuales, incluidos parámetros numéricos de categoría/pista/jornada; SQL en
la cadena, textos desconocidos o excepciones de relaciones reciben texto
técnico. La presentación no decide guard order ni invoca el lector, evaluador,
gate DP-1 o generadores: los tests de precedencia son contratos aislados del
mensaje que el futuro caller seleccione. El flujo completo DP-3/DP-6 y los
casos con motivos coexistentes siguen siendo B2/B3.

`ScheduleMutationConflictException::missingRoot` sólo representa una ausencia
confirmada en el lookup exacto de Championship/Category. El adaptador exige
además modelo/ID de las raíces requeridas por ese comando y convierte esa
causa en ModelNotFoundException estándar: renderer Laravel 404, sin renderer
nuevo. Un ModelNotFoundException genérico, una relación ajena/inconsistente,
un ID discordante o cualquier outcome incierto no se transforma en 404.
B1 no modifica binding ni las respuestas de las rutas reales.

Respuesta Blade directa: redirect administrativo, flash `error`, eliminación
de un success obsoleto, diagnóstico de sesión `schedule_mutation_diagnostic`,
`retryable=false`, UUID correlacionado y cabeceras
`X-Galotxas-Schedule-Outcome`/`X-Galotxas-Incident-Id`. Referer del mismo origen
y prefijo `/admin/`; sin él o con destino externo, `admin.seasons.index`.
No hay negociación API ni cambio de autenticación, sesión, CSRF o rol.
Los callers conservarán su success actual sólo por retorno normal confirmado.

El logger conserva outcome, databaseError/source, operationFailures,
compensationFailures, rollbackFailure y cleanupFailures. Si falla, el fallback
mantiene su estructura y correlación, serializando tipos y cadenas de previous
con profundidad limitada, sin mensajes, SQL, stack traces, paths ni PII.
Nada de ese detalle interno llega al flash o al diagnóstico público de sesión.
El fallo del logger no cambia el outcome.

### 30.5 DP-5 — Impedimento físico: prueba de ocupación perdida

**Estado histórico, superado por la corrección autorizada de §30.7.** Se
conserva como registro del defecto y de su reproducción física.

**NO-GO para completar DP-5 con la información actual.** La prueba positiva
inicial parecía acreditar la recuperación tipada; una contraprueba física
posterior la refuta. No se modifica el núcleo E6 ni el traductor protegido por
la allowlist. El adaptador final falla en cerrado para un 1062 traducido que
ya no conserva prueba del índice. El PASS de sus tests finales acredita ese
tratamiento conservador, **no** el cumplimiento de DP-5.

En MariaDB 11.4.10/PHP 8.2.32/256M se reprodujeron, bajo raíces E6 reales:

1. INSERT duplicado en `game_matches_venue_occupancy_unique`, sin traducción:
   operationFailures conserva UniqueConstraintViolationException/QueryException
   y errorInfo[2] del driver con el índice exacto. El adaptador recupera el texto
   de pista sólo tras rollback limpio, source=e6_connection y causa única.
2. El mismo conflicto físico pasando por
   `VenueOccupancyService::withConflictTranslation` dentro de E6: el traductor
   crea VenueOccupancyConflictException sin previous, borrando la QueryException.
3. INSERT duplicado en `categories_championship_id_slug_unique`, con el slug
   literal `game_matches_venue_occupancy_unique`, pasando por ese mismo traductor.
   La ocupación de pista no interviene, pero `conflictFrom()` busca el nombre
   del índice en `QueryException::getMessage()`, que incluye SQL/bindings: produce
   también VenueOccupancyConflictException sin previous.

Los casos 2 y 3 producen la misma firma disponible para el adaptador:
`outcome=rolled_back`, `databaseError=1062`, `databaseErrorSource=e6_connection`,
una sola operationFailure de tipo VenueOccupancyConflictException,
previous=null, cleanupFailures=[], compensationFailures=[] y rollbackFailure=null.
El mensaje constante del tipo también es idéntico. La prueba PDO independiente
conserva los índices físicos diferentes, pero esa instrumentación **no es
información operacional disponible** al adaptador: no se usa como permiso.
No es legítimo inventar un índice, inferirlo de errno/tipo ni consultar una
conexión ya cerrada. El stack tampoco constituye acreditación del índice.

Cada conflicto normal observado hizo BEGIN=1/COMMIT=0/rollback ACK=1; PDO=false
y nivel Laravel=0 al salir. El observer independiente conserva el partido
original sin alta parcial. Un cuarto caso físico combina ocupación con fallo
de rollback inyectado y conserva rollback_unconfirmed. El 1062 ajeno sin
traducción también permanece técnico, aunque el nombre del índice esté en un
binding. 1213/1205/1451/1452 no se reclasifican como ocupación.

`physical-ambiguity-probe` conserva la reproducción **fallida** de la primera
implementación B1: mostró indebidamente el texto de pista para el índice de
categories (1 fallo / 3 aserciones / 0,70 s / exit 1). La corrección dentro de
la allowlist elimina la confianza en el tipo sin prueba: los casos 2 y 3 reciben
ahora el texto técnico de rollback confirmado. El conflicto de preflight sin
fallo SQL conserva su mensaje por la propagación ordinaria limpia de E6.
Las pruebas finales mantienen ambos casos físicos y distinguen expresamente
la limitación del caso 2; no lo presentan como DP-5 resuelto.

**Ampliación concreta pendiente de autorización:** conservar la QueryException
real al traducir, acreditar el índice en errorInfo[2] del driver y permitir
al adaptador verificar esa prueba. La propuesta revisable externa
`DP5-proposed-v3-NOT-APPLIED.patch` afecta a
`backend/app/Services/VenueOccupancyService.php` y
`backend/app/Exceptions/VenueOccupancyConflictException.php`, ambos **fuera de
la allowlist B1**, además del adaptador y test B1 ya permitidos. La causa SQL se propone como
propiedad tipada para conservar el recorrido legacy de previous y evitar que
otros handlers cambien silenciosamente de mensaje. La propuesta es sólo un
parche textual, validado con `patch --dry-run`; **no está aplicada ni validada
funcionalmente**. Sus versiones anteriores se conservan como antecedentes: v1 con previous
es obsoleta por el impacto en handlers legacy; v2 contiene sólo el cambio de
producción; v3 añade los ajustes de pruebas B1 y es la propuesta para revisión. No se amplía alcance ni
se toca E6. Se solicita permiso específico antes de implementar esa solución
y sus regresiones. La reproducción ajena es una contraprueba de clasificación,
no una afirmación de que D07–D10 inserten categorías.

### 30.6 Validación, evidencias y estado de auditoría

**Registro histórico anterior a DP-5, M1 y H-1; estado vigente en §30.9.**

Foco B1 final conservador: **112 tests / 404 aserciones / 4,18 s / exit 0**.
DP-5 permanece bloqueado: estos tests no acreditan su cumplimiento completo.
Regresión final focal de E6/oficiales/Stage 2/generación: **904 tests / 6.972
aserciones / 72,80 s / exit 0**. La primera regresión amplia conservó dos
timeouts de barrera de AncestorDestructiveConcurrencyTest (2.847 PASS / dos
fallos); su repetición focal pasó sin cambiar el harness. Suite completa y
detalle de ejecuciones en doc05. **Suite oficial completa: 4.604 tests /
68.127 aserciones / 719,80 s / exit 0, con 256M originales.** Pint y lint de los seis PHP nuevos, y diff-check,
en PASS; memoria del runner intacta. Los casos de errno 1213/1205/1451/1452
propios de B1 usan SIGNAL controlado dentro de una raíz real; no se describen
como deadlocks/timeouts físicos. La regresión E6 mantiene además sus carreras
InnoDB existentes, sin modificar fuentes ni expectativas.

Evidencias propias, sin sobrescribir bloques anteriores:
`/home/robert/galotxas-e6-audit/D07-D10-B1/`. Contienen comandos, stdout/stderr,
exits, versiones, inventarios Git, fuentes y SHA-256 antes/después, observaciones
SQL/estados de transacción, diagnósticos, intentos intermedios y manifiesto final.
El primer foco falló una aserción sobre la envoltura del fallo inyectado tras
DELETE: Laravel lo envuelve como QueryException y E6 como fallo transaccional;
se corrigió la expectativa del test, sin tocar E6. Se conserva también la
corrección del soporte de inventario externo: el primer nombre de snapshot
colisionaba con el JSON temporal del registrador; los sellos definitivos usan
`.sources.json` independiente y se contrastan antes/después de pruebas finales.

**NO-GO para cerrar B1: DP-5 bloqueado y ampliación pendiente de autorización.**
*(Estado histórico; véase §30.7 para la corrección DP-5 autorizada.)*
Auditoría independiente PENDIENTE; los componentes parciales son revisables. A-H1 sigue OPEN/PENDING de
implementación en B3; no se cierra por este preflight. A-M4/A-M5 tienen ahora
componentes y pruebas locales, sin remediación operacional declarada; A-M4
conserva además el impedimento de clasificación demostrado en §30.5. B2–B5,
DP-1, integración de ausencias, conteos en generadores y precedencia completa
siguen pendientes. No se extiende N-1 A, no se importa DE-2 y no se resuelven
E3 ni DM-1/DM-2/DM-3. LOCAL ONLY / NOT DEPLOYABLE.

### 30.7 DP-5 — Corrección autorizada con ampliación de allowlist

**2026-11-27. AUTORIZACIÓN CORRECTIVA DP-5. LOCAL ONLY / NOT DEPLOYABLE.**
El usuario amplió excepcionalmente la allowlist B1 a dos archivos existentes:
`backend/app/Services/VenueOccupancyService.php` y
`backend/app/Exceptions/VenueOccupancyConflictException.php`, más los ajustes
estrictamente necesarios del adaptador y las pruebas B1 ya permitidos y la
documentación B1. No se tocan coordinador E6, latch, lectores históricos,
generadores, controladores, concern, modelos, esquema ni runner.

**Defecto (§30.5).** `conflictFrom()` buscaba el nombre del índice en
`QueryException::getMessage()`, que incluye SQL y bindings interpolados, y
creaba la excepción de dominio sin conservar la causa. Un 1062 de
`categories_championship_id_slug_unique` con el nombre del índice en el slug
se convertía en conflicto de pista, y el conflicto real perdía la prueba del
driver al atravesar E6. Ambos eran indistinguibles para el adaptador.

**Solución aplicada.**

- `VenueOccupancyConflictException` acepta una `QueryException` opcional en la
  propiedad tipada de sólo lectura `databaseCause`. Mensaje, tipo, constructor
  sin argumentos y `getPrevious() === null` no cambian. La causa conserva su
  propia cadena (QueryException → PDOException del driver). No se usa
  `previous` porque `HandlesScheduleMutationErrors`, `MatchParticipantTransaction`
  y otros consumidores recorren la cadena y tratarían cualquier PDOException
  como fallo técnico, sustituyendo hoy el mensaje de pista.
- `VenueOccupancyService::isOccupancyViolation()` exige prueba del driver:
  PDOException original como previous, errorInfo idéntico en el wrapper y en
  el driver, SQLSTATE `23000`, errno `1062` y texto ER_DUP_ENTRY de MariaDB
  anclado completo, `Duplicate entry '…' for key '<índice>'`, con el índice como
  clave final, sin prefijo de tabla (corrección M1 de §30.8). Nunca inspecciona SQL,
  bindings ni el valor duplicado: un valor que imite el sufijo no altera la
  clave real que el driver escribe al final.
- `conflictFrom()` usa esa prueba y adjunta la causa. Cualquier otro 1062,
  errno, SQLSTATE o texto incompleto se relanza intacto como la QueryException
  original. El preflight `assertAvailable()` sigue lanzando el tipo sin causa.
- `installedIndexIsUnambiguous()` acredita el esquema instalado mediante
  `information_schema.STATISTICS` de `DATABASE()`: el nombre debe designar
  exactamente la UNIQUE de `game_matches` sobre `venue_id`, `scheduled_date`,
  `occupancy_guard`, en ese orden, y ningún otro índice de ninguna tabla.
  En MariaDB 11.4.10 verificada no se califica la clave con su tabla, por lo
  que la prueba del driver por sí sola no basta; idioma/versión, en §30.8 M2.
- El adaptador recupera el mensaje de pista sólo si se cumplen a la vez:
  outcome `rolled_back`, sin cleanup/compensación/rollbackFailure, una única
  operationFailure, `databaseError=1062`, `databaseErrorSource=e6_connection`,
  prueba del driver en la QueryException cruda o en `databaseCause` de la
  excepción exacta y verificación positiva del esquema. La consulta de esquema
  se hace tras la raíz, en autocommit, por la conexión nombrada en la causa;
  con transacción ambiental, conexión desconocida o cualquier fallo de la
  consulta falla en cerrado con el texto genérico de rollback confirmado.
- Un conflicto con `databaseCause` no se acepta por la propagación ordinaria
  ni con errno no atribuido o ausente: sólo por la rama 1062 atribuida.
- El log del servidor añade `occupancyClassification` con vocabulario cerrado
  (`occupancy_confirmed`, `other_constraint`, `driver_cause_missing`,
  `schema_mismatch`, `schema_unverified`). El fallback de logger serializa
  sólo tipos, incluido el de `databaseCause`. Nada llega a flash, sesión ni
  cabeceras: sin SQL, bindings, índice, valores ni trazas.

**Compatibilidad.** Los consumidores actuales (generadores Liga/Copa,
reprogramación, resultados, controladores Blade/API y concern) reciben el
mismo tipo y mensaje para el conflicto real. El único cambio observable es la
corrección pretendida: un 1062 ajeno cuyo texto interpolado contenía el nombre
del índice deja de presentarse como pista ocupada y llega como la QueryException
original, que esos consumidores ya tratan como fallo técnico. Los cinco
outcomes, la semántica transaccional, el latch y la ausencia de reintentos no
cambian.

**Límites.** (1) El traductor legacy sólo dispone de prueba del driver: no
puede consultar el esquema dentro de una unidad E6 envenenada ni añadir I/O a
las transacciones legacy. Con un índice homónimo en otra tabla seguiría
traduciendo a pista; el adaptador B1 lo rechaza en tiempo de ejecución y una
prueba física acredita que el esquema que instalan las migraciones no contiene
ese homónimo. Otros entornos no se han inspeccionado. (2) La identidad entre
`databaseCause` y el latch E6 se acredita por errno, fuente `e6_connection`,
causa única y envenenamiento de la unidad tras el primer fallo SQL, no por
identidad de objeto, que E6 no expone. (3) La verificación de esquema es
puntual y posterior al rollback; un DDL concurrente entre ambos momentos no se
cubre. (4) El análisis del texto depende del formato ER_DUP_ENTRY de MariaDB
11.4.10; un cambio de formato falla en cerrado y exige reauditoría.
(5) `commit_uncertain`/`committed` con un 1062 de ocupación no son alcanzables
físicamente (la unidad envenenada no confirma); se prueban con la causa física
genuina dentro de un wrapper aislado. D07–D10 siguen sin conectar con E6.

**Verificación.** Pruebas B1 y regresiones en doc05 (registro DP-5). Evidencias
propias, sin sobrescribir B1: `/home/robert/galotxas-e6-audit/D07-D10-B1/DP5-correction/`,
incluida la fase roja previa a la corrección. Auditoría independiente B1:
**GO WITH CONDITIONS para commit LOCAL** inicial; M1 obtuvo GO diferencial.
Condiciones conservadas en §30.8 y cierre tras H-1 en §30.9.
B2–B5 siguen sin autorizar.


### 30.8 B1 — Auditoría independiente, corrección M1 y condiciones de cierre

**Registro M1 de 2026-11-27, actualizado documentalmente el 2026-11-28.
LOCAL ONLY / NOT DEPLOYABLE.** La auditoría independiente inicial de
Claude concluyó **GO WITH CONDITIONS para el commit LOCAL de B1**, sin BLOCKER
ni HIGH nuevo; A-H1 sigue OPEN hasta B3. Informe leído íntegramente antes de
modificar fuentes, en la carpeta de evidencias B1, con nombre real
`galotxas_D07-D10_B1_auditoria_independiente_20261127.md` y SHA-256
`6a5215f84d902cba72d55827390f8d4b48adab47292ba7f1cbcf797388df4bab`.
La ruta inicialmente indicada con otro nombre no existía; se comprobó y
registró el archivo aportado después, sin sustituirlo por un resumen.
La copia íntegra y su huella quedan en la evidencia diferencial M1.

Baseline de la corrección M1: `develop @ f72f43753c5b60531adb3a3595c99d5d53f775bd`, índice sin
cambios preparados. El árbol de entrada contiene B1 y la corrección DP-5 ya
auditados: no se presenta como un árbol limpio. Aquel bloque sólo modificó
`VenueOccupancyService::isOccupancyViolation`, pruebas B1 y los seis
documentos. No se modifican generadores, controladores, concern, coordinador
E6, lector/evaluador, modelos, esquema versionado, Stage 2 ni harness antiguo.
No hay conexión operacional nueva, Git de escritura ni acceso remoto.
Frontend y knowledge no requieren cambios: no cambia contrato público ni
contenido editorial.

**M1 — corrección aplicada.** Se elimina exclusivamente el grupo opcional
`(?:game_matches\.)?` de la expresión ER_DUP_ENTRY. Ahora sólo se acepta la
clave final literal `game_matches_venue_occupancy_unique`, sin prefijo, con
anclaje de principio/fin, PDOException original, errorInfo idéntico, SQLSTATE
`23000` y errno entero `1062`. No se amplía el parser a otro formato. La
comprobación de esquema, `databaseCause`, compatibilidad legacy, adaptador y
cinco outcomes E6 permanecen iguales.

La nueva prueba crea, sólo en MariaDB aislada y con DROP en finally, una tabla
ajena con una UNIQUE cuyo nombre literal contiene el punto:
`game_matches.game_matches_venue_occupancy_unique`. El esquema exacto de
ocupación sigue dando positivo, porque esa otra clave tiene un nombre
*diferente*. Antes de M1 se traduce erróneamente a pista: el hueco de la
auditoría, inicialmente deducido sin ejecución, queda ahora reproducido
físicamente. Después de M1 permanece la QueryException/PDOException original,
el adaptador clasifica `other_constraint` y no filtra detalles al cliente.
Se añade también el caso sintético del prefijo; se conservan todas las
aserciones previas. Los conflictos físicos legítimos crudos/traducidos añaden
aserciones del sufijo exacto sin prefijo y de `@@lc_messages = en_US`.

**Estado vigente de los hallazgos y límites.** La auditoría diferencial
M1/M3 validó M1 y demostró el mecanismo de M3; la auditoría H-1 validó su
corrección ancestral. Informes, hashes y commit en §30.9. La actualización
documental no subsana M2, R1, N1–N3 ni cierra los LOW conservados.

| ID | Estado y condición conservada |
| --- | --- |
| M1 | CORREGIDO / GO por auditoría diferencial independiente. Regex y contraprueba física/sintética validadas; no queda pendiente esa comprobación. |
| M2 | OPEN: parser dependiente del texto ER_DUP_ENTRY en inglés y de `lc_messages=en_US`, verificado únicamente para MariaDB **11.4.10**. Otros idiomas/versiones no están acreditados; un cambio puede convertir un conflicto real en error técnico, de forma cerrada. No se fija configuración de servidor ni se amplía el parser aquí. Requisito de integración/despliegue y reauditoría pendientes. |
| M3 | CORREGIDO para el harness ancestral mediante reloj monotónico, H-1 auditado GO y cerrado en `b324d00`. Plazos funcionales 8/2/18 s y pruebas físicas conservados. Los otros archivos con reloj de pared pertenecen a N1. |
| R1 | OPEN / LOW: un nombre de índice deliberadamente anómalo, con comillas y sufijo que imite la clave de ocupación, puede eludir la búsqueda de nombre exacto del esquema. No se ha reproducido físicamente; es razonamiento SQL de la auditoría diferencial. No hay esa vía con el esquema aprobado. No se amplía DP-5 en este cierre. |
| N1 | OPEN / MEDIUM: otros **24 archivos** (16 tests y 8 workers) siguen usando plazos de pared. H-2 pendiente, con alcance a revisar antes de B4. La fiabilidad de futuras cualificaciones globales conserva este límite; el PASS conjunto actual fue aceptado por la auditoría H-1. |
| N2 | OPEN / LOW: timeout de Symfony Process y `stop(1)` dependen de pared; riesgo no reproducido, sin cambios en H-1. |
| N3 | OPEN / LOW para H-1, pendiente para B4: comportamiento de `innodb_lock_wait_timeout` ante saltos sin caracterizar. No se atribuye a este riesgo el fallo de arranque MariaDB. |
| L1 | Pendiente: correlación entre databaseCause y E6 por errno/origen/causa única, sin identidad de objeto con databaseFailure. Exige conservar las invariantes: no tragar el primer fallo ni usar un Connection propietario obsoleto. Revisión específica para B2; E6 no se amplía aquí. |
| L2 | Pendiente: lectura de information_schema posterior al rollback sin timeout de sentencia; posible espera MDL por DDL es inferencia no reproducida. Sigue el límite de DDL concurrente/TOCTOU. |
| L3 | Pendiente: una excepción en la verificación de esquema produce schema_unverified sin conservar el Throwable de esa lectura en el log. En el camino traducido Monolog no normaliza la propiedad pública databaseCause como cadena de excepción; el fallback sólo serializa tipos. La evidencia física de test no sustituye ese diagnóstico operacional. |
| L4 | Se conserva el hallazgo histórico documental. M-A se corrige en §30.9 y en doc05/CURRENT_STATE dentro de esta fase autorizada; no se declara por ello un cierre global de los LOW. Docs 01/04/06 conservan sus registros fechados anteriores, sin cambios autorizados en este bloque. |
| L5 | Pendiente histórico: no quedó sellada la fuente exacta del test de la fase roja DP-5; sólo se acota entre tree-before/tree-mid. La fase roja M1 sí tiene copia y hash previos a ejecución, lo que no reconstruye ni subsana aquella carencia. |
| L6 | Pendiente: un wrapper rolled_back con errno nulo puede corresponder a integridad E6; el adaptador no dispone de un diagnóstico diferenciado para separarlo de las demás causas. No se añade información al coordinador. |
| L7 | El informe no enumera L7; no se inventa un hallazgo ni un estado de resolución. |
| L8 | Pendiente: outcome rolled_back de excepciones ordinarias sin wrapper depende de invocar el adaptador en la frontera inmediata correcta de E6; fuera de ella debe usarse el tratamiento técnico. Contrato de integración B2/B3. |

**M3 — hechos conservados de DP5-correction/full-01.** Se declaró expirada
la barrera con plazo configurado de **8 segundos** `InnoDB wait 1490 -> 1489`.
El volcado muestra el writer cup-delete-history 1490 en LOCK WAIT sobre la
PK de championships, id=1, bloqueado por el delete 1489 detenido después de
bloquear categories. La espera InnoDB esperada **se observó**. Después,
worker-0 devolvió 409 con rollback y worker-1 hizo COMMIT, sin efectos
parciales indebidos. El diagnóstico inicial no pudo atribuir la expiración.
La auditoría diferencial M1/M3 demostró después el mecanismo común de las
cinco expiraciones: `microtime(true)` usaba un reloj de pared discontinuo en
WSL2. Las duraciones monotónicas reconstruidas fueron **0,41–0,76 s**, de
modo que no habían transcurrido ocho segundos monotónicos. No fue una espera
real de ocho segundos ni se cierra por un PASS posterior sin corrección.
El origen específico de los saltos, incluida la hipótesis Hyper-V, sigue
sin demostrarse. H-1 corrige el mecanismo ancestral y está auditado/commiteado.

`race-repeat-01` ejecutó **16 datasets distintos, una vez cada uno**, incluidos
cup-delete y cup-delete-history. **No son 16 repeticiones del dataset que
falló**: ese dataset se ejecutó una vez en esa tanda. El cierre de M3 se apoya
en H-1 y su auditoría, no en esa repetición. N1/H-2 permanece separado.

**Ejecuciones históricas de la corrección M1, anteriores a H-1.** Fuentes de entrada, fase roja y PHP final
copiados/sellados antes de cada ejecución. Fase roja: 2 fallos / 9 aserciones /
exit 1, físico y sintético; foco B1: **124 PASS / 674 aserciones / 4,30 s /
exit 0**. Regresión de consumidores/E6/generadores: **1.089 PASS / 8.458
aserciones / exit 0**. Las dos suites oficiales completas terminan cada una
con **4.614 PASS y 2 fallos**, respectivamente 68.337 y 68.338 aserciones,
exit 1. Resultados completos en doc05. Runner original, MariaDB
Docker aislada y 256M sin cambios. Cualquier fallo de sincronización se
conserva con su diagnóstico, sin presuponer causa ni cambiar expectativas.

M1/full registra dos nuevas expiraciones del harness antiguo:
`production lock boundary` en
`cup-regenerate-preparatory-manifest-season-writer-api` y `worker ready` en
`test_real_blade_generator_after_ancestor_disappearance_has_no_partial_rows_or_false_success#0`.
Sus volcados no muestran espera InnoDB y las aserciones finales de carrera no
se alcanzan. La auditoría diferencial atribuyó después estas expiraciones
al mismo mecanismo M3 de reloj de pared. Se conservan los dos fallos,
diagnósticos y repeticiones individuales en doc05 y la evidencia diferencial.
M1/full-02 añade dos expiraciones `InnoDB wait 898 -> 897` y
`InnoDB wait 1661 -> 1660`, en `confirm-season-writer-blade` y
`cup-regenerate-preparatory-manifest-season-delete-api`. En ambos volcados
sí consta la espera. La auditoría diferencial demostró que comparten el
mecanismo M3 con el caso DP-5 y las dos expiraciones de M1/full. Los cinco
registros se conservan individualmente. Las dos repeticiones de M1/full pasan, una
vez cada uno; no se repiten los de full-02 ni se ejecuta una tercera suite.
**Aquellas suites M1 no quedaron validadas.** La posterior suite combinada
B1+H-1 sí está validada (§30.9). Pint, lint PHP y diff --check pasaron.

Evidencia diferencial propia:
`/home/robert/galotxas-e6-audit/D07-D10-B1/M1-20261127/`. No se sobrescriben
B1 ni DP5-correction. Se contrastan todos los PHP finales con el sello usado
por las pruebas y se conservan comandos, logs, exit codes, versiones,
inventario Git, fuentes, diff M1 y manifiesto SHA-256. Los CRLF preexistentes
en docs/00 y docs/08 no se modifican ni se atribuyen a M1.
El sello final contrasta 2.643 PHP con el sello previo a las pruebas. Los
manifiestos originales B1 (1.260 entradas) y DP5-correction (1.135) verifican
al cierre, sin sobrescrituras.

**M1: GO diferencial independiente. M3 ancestral: corregido por H-1.** El
cierre documental y la preparación del commit local exclusivamente B1 se
registran en §30.9. B2–B5 no implementados ni autorizados; D07–D10 aún sin
integrar E6. A-H1 permanece OPEN de implementación en B3.

### 30.9 B1 — Cierre documental tras H-1 monotónico

**2026-11-28. M-A corregido documentalmente. GO para commit local
exclusivamente de B1. LOCAL ONLY / NOT DEPLOYABLE.** H-1 está cerrado en
`b324d008654048b0183416c8a7ee73d34075b7a3`,
`test(competition): use monotonic deadlines in E6 ancestor race harness`.
Se verifican `develop`, SHA completo, índice vacío y contenido exclusivo del
commit: `backend/tests/Support/AncestorRaceTestCase.php`,
`backend/tests/Support/AncestorRaceWorker.php` y
`backend/tests/Unit/AncestorRaceClockTest.php`. Sus bytes coinciden con
`H-1-monotonic-clock/H-1-source-hashes.json`. B1 conserva ocho PHP y seis
documentos pendientes, disjuntos de ese commit. El usuario realizará su commit;
este árbol todavía no es un checkpoint limpio de traspaso.

**Fuentes independientes verificadas.** Los siguientes archivos existen en
`/home/robert/galotxas-e6-audit/D07-D10-B1/`; se contrastaron sus contenidos y
SHA-256 completos, sin sustituir la auditoría por el informe de implementación.

| Informe existente | SHA-256 | Dictamen y alcance |
| --- | --- | --- |
| `galotxas_D07-D10_B1_auditoria_independiente_20261127.md` | `6a5215f84d902cba72d55827390f8d4b48adab47292ba7f1cbcf797388df4bab` | GO WITH CONDITIONS inicial de B1/DP-5. |
| `galotxas_D07-D10_B1_auditoria_M1_M3_20261127.md` | `aedb6a22fa6c54be7614ecfe34d0f569cbacd555152e7a9496e65fbffad60e02` | M1 GO; mecanismo M3 demostrado para las cinco expiraciones. |
| `galotxas_D07-D10_H1_auditoria_independiente_20261128.md` | `84971b44d99666d1225e796487121ce3704c513bb3cc58178338977dcbace177` | GO para commit local de H-1; acepta la cualificación conjunta y exige este cierre documental M-A. |

**H-1 reloj monotónico**, distinto del gate de dominio **A-H1**, cambia sólo
infraestructura de tests. `hrtime(true)` decide los deadlines de 8, 2 y 18 s;
pared queda como diagnóstico. Se conservan sondeos, SQL de `INNODB_LOCK_WAITS`,
procesos/conexiones distintos, locks, aislamiento, lock_wait_timeout,
rollback/COMMIT y aserciones deportivas. El diagnóstico no permite superar
un predicado incumplido. Las señales array añaden `signal_clock` y un archivo
`wait_timings`, manteniendo los consumidores anteriores.

**Cualificación aceptada del árbol combinado B1+H-1.** Suite oficial:
**4.637 PASS / 68.506 aserciones / exit 0 / 688,45 s / 256M**, una sola
ejecución completa tras la corrección. No es una ejecución independiente de
B1 ni del estado intermedio sin B1. Los ocho PHP B1 coinciden con
`M1-20261127/source-hashes.json` y los tres H-1 con sus hashes auditados y con
el commit. Los 2.644 PHP sellados coinciden antes/después en 21 ejecuciones
finales. Esta fase sólo cambia documentación y no repite tests, SQL ni migraciones.

Doc05 conserva el detalle: **21 pruebas H-1 / 109 aserciones**;
cinco escenarios históricos con tres ejecuciones correctas cada uno;
**522 casos ancestrales / 30.402 aserciones** en dos tandas y nuevamente
522 casos en la suite completa; **436 esperas InnoDB observadas**. El conjunto
incluye 81 casos secuenciales de ownership. La suite registra 3.959 mediciones,
todas `satisfied` con predicado verdadero; **22 mediciones** señalan
`clock_discontinuity`. Un salto puede afectar a varias mediciones; el muestreo
también puede omitir saltos transitorios si no cae entre salto y reversión.
No se presentan como 22 saltos independientes ni como detección exhaustiva.
La agrupación en episodios de la auditoría es inferencia; no se atribuye
causalidad específica a Hyper-V ni exactitud absoluta a uno de los relojes.

**Incidencia de infraestructura conservada.** `historical-F3-03` terminó
con exit 1 durante el arranque de MariaDB, antes de crear el contenedor de
tests y ejecutar PHPUnit. Sus eventos se conservan; el runner eliminó el
contenedor y no quedó su log interno, por lo que la causa sigue desconocida.
No se atribuye al reloj ni a N3. Se completaron sólo las ejecuciones pendientes:
15 ejecuciones históricas correctas en 16 intentos de runner. No hubo una
repetición indiscriminada de la suite para obtener verde.

**Límites H-1 conservados por la auditoría.** La escritura de `wait_timings`
en finally puede sustituir el resultado por una excepción de E/S visible;
no fabrica una espera InnoDB. Las pruebas unitarias de 2/18 s ejercitan el
mecanismo; los valores de los callers se acreditan por código y mediciones
reales. La fase roja es un programa aislado equivalente, sobre una copia del
helper anterior; su repetición sellada no reconstruye el sello de la primera.
El worker depende del testcase como utilidad; cualquier extracción queda para
H-2. Estos LOW no se declaran corregidos por documentarlos.

**Riesgos vigentes:** M2, R1, N1–N3 y L1–L6/L8 se conservan en §30.8;
no existe L7 en estos informes. **M3 ancestral está corregido**. **N1 afecta
a otros 24 archivos**, con H-2 pendiente antes de B4 y límites para futuras
cualificaciones globales. No se extiende a ellos el cierre H-1. El PASS
conjunto actual se acepta con esos límites explícitos. A-H1 sigue OPEN para
B3; D07–D10 todavía sin integración E6. B2–B5 no implementados ni autorizados.

**Evidencia preservada:** directorio base B1, `DP5-correction/`,
`M1-20261127/` y `/home/robert/galotxas-e6-audit/H-1-monotonic-clock/`.
Sus SHA256SUMS verifican respectivamente 1.260, 1.135, 1.267 y 1.503 entradas.
El manifiesto H-1 tiene SHA-256
`74e918df93730969a67577df79fb2d43d05442f7fa68024128a89b54e790892f`.
Los logs históricos fallidos permanecen íntegros. Inventario, hashes y
verificaciones del cierre documental en doc05. Sólo se actualizan doc39,
doc05 y CURRENT_STATE; docs 01/04/06 conservan sus bytes y registros fechados
anteriores. El estado vigente es esta sección, enlazada desde §30.8.

## 31. P-1 — Privacidad de evidencias y control previo a W2

### 31.1 Registro, origen y alcance

**P-1, 2026-11-29 — política adoptada; controles de extracción pendientes.
LOCAL ONLY / NOT DEPLOYABLE.** Baseline verificado: `develop` en
`bf0a9ec0f8f4ce57b07e4991d5e1a710d563f4b0`, índice vacío y árbol limpio
antes de editar. Este bloque es documental y de análisis local: no cambia
emisores, harnesses, herramientas ni evidencias; no ejecuta tests ni SQL.

Origen: L-4 de la auditoría H2-1 y M-1/§11/§15 de H2-1a. Referencias externas
inmutables consultadas, fuera del repositorio:

- `/home/robert/galotxas-e6-audit/H-2-monotonic-clock/H2-1/H2-1-auditoria-independiente-20261128.md`;
  SHA-256 `531ede0b94f7d9e37f12e7eaaf38576143c27f999c319711c968b7e1141bb7f9`.
- `/home/robert/galotxas-e6-audit/H-2-monotonic-clock/H2-1a/H2-1a-auditoria-independiente-20261128.md`;
  SHA-256 `1207cc27474732206159042087f0c91e03448e84776e71a7a6ed3c6695d21f43`.

El informe y verificaciones P-1 se conservan exclusivamente en
`/home/robert/galotxas-e6-audit/H-2-monotonic-clock/P-1/`:
`P-1-informe.md`, inventarios agregados, identidades y `SHA256SUMS`.
El repositorio conserva la política y el gate; el informe externo aporta su
evidencia, sin convertirse en otra fuente editorial de la política.
No se modifican las conclusiones históricas de H-1, B1 ni H2-1a.

**P-1C, corrección documental local de C-1/C-2/C-3 (2026-11-29).** Se conserva
el trabajo P-1. Auditoría independiente inicial:
`/home/robert/galotxas-e6-audit/H-2-monotonic-clock/P-1/P-1-auditoria-independiente-20261129.md`,
SHA-256 `0db794cf5514617740a90fa8c8a26ef66aed4a0cc2fcd5b2c2515211fbd4f651`.
Dictamen original: **GO WITH CONDITIONS para commit local P-1**, condicionado
a C-1/C-2/C-3; **W2 BLOQUEADO**. P-1C corrige esas condiciones documentalmente,
sin sustituir el dictamen independiente ni implementar P-2. Informe, diff
diferencial, hashes y verificaciones correctivas sólo en `P-1/P-1C/` bajo
el directorio externo anterior; los informes y sellos P-1 no se regeneran.

**C-4 cumplida (2026-11-29):** revisión independiente diferencial P-1C completada:
`/home/robert/galotxas-e6-audit/H-2-monotonic-clock/P-1/P-1C/P-1C-auditoria-independiente-20261129.md`,
SHA-256 `ad4551984b09104e5614feb5c88eee6424d355ac45a5b89500aa4fd2c6af7a86`.
Dictamen: **GO WITH CONDITIONS para commit local P-1**; C-1/C-2/C-3 resueltos
documentalmente, sin BLOCKER ni HIGH. La única condición C-4 se cumple mediante
esta actualización; no requiere otra auditoría. Cierre documental P-1 aceptado,
pendiente exclusivamente del **commit local del usuario**, todavía no realizado.
P-2 sigue sin implementar ni autorizar, con M-2/M-4 pendientes; W2 BLOQUEADO.

### 31.2 Exposición acreditada y riesgos potenciales

**Acreditado:** F02 (`CategoryDestructiveWriterConcurrencyTest`) emite
snapshots completos y outcomes por `C1.1-C`/`E6-M1`; `AncestorRaceTestCase`
emite `E6-C1.2-C evidence` comprimido con gzip/base64, que no cifra ni sanea.
Incluye payloads, argv, streams y archivos de workers, snapshots, SQL y
parámetros. `AncestorRaceState` y los PDO de pruebas capturan tablas enteras,
incluidas `users` y `players`. Los extractores H2 decodifican y escriben esos
objetos completos en `physical/{full,ancestral}/ancestral/*.json`.
La emisión ya existía en E6/H-1; la copia decodificada es una exposición
adicional de la herramienta H2, no un nuevo emisor PHP.

Se contrastan en H-1 y H2-1a `full.stdout`: 1.939 apariciones bcrypt,
1.939 claves `remember_token` y 54 claves `_token` en texto plano.
En H2-1a hay 522 casos/436 esperas ancestrales por ejecución; los derivados
`full` y `ancestral` contienen 20 valores distintos `gmrs1` cada uno y 36 en
su unión. No se suman las copias como incidentes distintos. En el recorrido
decodificado también se acreditan cabeceras `set-cookie` y campos de nombre,
apellidos, email, nacimiento, DNI, alias y slug; pueden reaparecer en JSON
embebido en `files[].bytes`, respuestas, sesiones y parámetros.

| Datos | Procedencia y riesgo | Tratamiento |
| --- | --- | --- |
| Conexión, PID, transacción, tabla/índice/modo y aislamiento | Metadatos técnicos necesarios; correlacionables dentro de la ejecución. | Conservar los necesarios, con roles y ámbito de ejecución. |
| Estados competitivos, digests y `gmrs1` | Evidencia técnica de integridad competitiva. `MatchWritePrecondition` deriva `gmrs1` del estado canónico mediante SHA-256 sin clave; es determinista, correlacionable y no es credencial de autenticación. | Conservar el literal cuando sea necesario para demostrar igualdad/desigualdad entre procesos y precondición obsoleta; conservar representación, algoritmo y correlación. No copiar el payload completo ni atribuir anonimato al digest (C-2). |
| CSRF, `remember_token`, cookies/sesión | Emisión acreditada; `UserFactory` genera `remember_token` aleatorio y los workers capturan sesiones/cabeceras. Su carácter efímero es inferencia contextual, no prueba de revocación de cada valor. | Excluir valores en derivados e informes. |
| Bearer | Recorrido actual de exposición condicionado a fallo: `CategoryEntryConcurrencyTest` pasa Sanctum por argv al worker con timeout Symfony Process de 40 s; su excepción puede incluir el comando y llegar a stdout del runner y a las colas de `record.py`. La auditoría no encontró filtración en las 112 colas examinadas, procedentes de ejecuciones correctas. | Prohibir propagación de argv, excepciones con secretos y colas a consola/derivados; control técnico pendiente de P-2 (C-3). |
| Contraseñas de fixtures | Según la auditoría P-1, los dos hashes bcrypt distintos corresponden a ejecuciones distintas (uno por run, coste 04), con la contraseña por defecto pública de la factory cacheada en cada proceso. | Excluir contraseñas y hashes; ser fixture no los hace publicables. |
| argv, SQL, parámetros, outcomes JSON y cuerpos HTTP | Copia íntegra acreditada; SQL interpolado, errores y parámetros pueden incluir identidad o secretos. F02 también puede imprimir outcome al fallar. | Lista permitida estructural, SQL normalizado y parámetros mínimos tipados. |
| Campos de identidad | Factories Faker y creación de participantes trazadas en los fixtures revisados; incluye DNI y nacimientos con forma personal. | Excluir identidad; no certificar que todo archivo histórico o futuro carece de datos reales. |

En las 158 líneas H2 de la suite H2-1a no se detectan los patrones sensibles
contrastados. F15 ya elimina su argv, `trx_query`, `lock_data` y el sufijo
outcome del diagnóstico normal; el error primario puede seguir mostrando el
outcome. F16 conserva `H2-WORKER` con comando completo y stderr: en la muestra
su payload sólo tiene IDs/estado/fecha de fixture. Ese patrón no es conforme
para nuevos diagnósticos ni debe propagarse a W2–W6.

**Clasificación P-1: MEDIUM heredado**, exposición local acreditada y
reproducción adicional por extracción; impacto acotado por origen de fixtures,
sin indicio encontrado de credenciales reales ni prueba de difusión externa.
No se acredita ausencia global de secretos con una búsqueda de patrones.
La vía Bearer por timeout ya existe; su materialización no se observó en la
muestra auditada. Futuros harnesses o fallos pueden añadir otras exposiciones
por argv, errores, payloads o sesiones sin cambiar el extractor.

**C-1 — perímetro histórico ampliado (H-1 HIGH de la auditoría P-1).** La
custodia incluye los cinco conjuntos anteriores a H-1/H2 y el material de
traspaso D07–D10. Rutas relativas a `/home/robert/galotxas-e6-audit/`, todas
las carpetas siguientes comprobadas accesibles en lectura:

| Identificador / ubicación relativa | Archivos observados | Tipo conservado: originales y derivados | Integridad histórica comprobada |
| --- | --- | --- | --- |
| `E6-C1.2-B/` | 222 | Logs/streams, comandos, fuentes selladas, outcomes y pruebas FK/HTTP derivadas. | 220 entradas de `manifest.json` y su `manifest.sha256`, sin discrepancias. |
| `E6-M1-final/` | 800 | Logs originales y fuentes; JSON decodificados en `focused-races/`, `full-races/`, `regression-races/`. | 798 entradas de `manifest.json` y su sello, sin discrepancias. |
| `E6-C1.2-C/` | 43.888 | Streams con blobs E6, fuentes; derivados en `races/`, diagnósticos y resúmenes. | 43.886 entradas de `manifest.json` y su sello, sin discrepancias. |
| `E6-C1.2-C-M1/` | 22.985 | Logs/blobs originales y fuentes; `races/`, diagnósticos de media y resúmenes derivados. | 22.983 entradas de `manifest.json` y su sello, sin discrepancias. |
| `D07-D10-B1/` | 3.671 | Logs/blobs y fuentes B1/DP5/M1; `races-*`, resultados e informes derivados, incluidas las subcarpetas correctivas. | `SHA256SUMS` raíz, `DP5-correction/` y `M1-20261127/`: 1.260/1.135/1.267 entradas, sin discrepancias; no sumar como archivos únicos. |
| `H-1-monotonic-clock/` | 1.504 | Logs originales/blobs y fuentes; 20 conjuntos `races-*`, índices y timings derivados. | 1.503 entradas de `SHA256SUMS`, sin discrepancias. |
| `H-2-monotonic-clock/` sin `P-1/` | 4.318 | Logs/matrices, fuentes, blobs originales; `physical/`, informes y cualificaciones derivados. | `H2-0/`, `H2-1/`, `H2-1a/`: 103/1.960/2.244 entradas de `SHA256SUMS`, sin discrepancias. |
| `galotxas_D07-D10_handoff_arquitectura_20261124/` | 6 | Dos informes de análisis/auditoría y metadatos de traspaso; no se presume que sean copias completas de los logs. | Dos entradas de `SHA256SUMS`, sin discrepancias; metadatos restantes inventariados por P-1C. |

La auditoría estimó aproximadamente 71.600 archivos y 1,2 GB adicionales.
P-1C cuenta 71.566 archivos en los cinco conjuntos: 970.581.794 bytes lógicos
y 1.190.793.216 bytes de bloques asignados a archivos regulares. Son métricas
distintas; no representan hechos únicos ni incluyen necesariamente todo el
overhead de directorios. La estimación de auditoría sigue siendo aproximada.

El ZIP `galotxas_D07-D10_handoff_arquitectura_20261124.zip` no está accesible
en la ruta esperada de ese directorio base; sí existe su `:Zone.Identifier`.
No se ha leído ni verificado contenido/hash del ZIP ni se infiere su borrado
o la ausencia de copias externas. Forma parte del perímetro de custodia si se
localiza; la limitación permanece abierta antes de acreditar custodia completa.

Categorías potencialmente sensibles de los conjuntos de ejecución: bcrypt,
`remember_token`, CSRF, cookies/sesiones, identidad sintética, payloads,
argv, SQL/parámetros y outcomes; la auditoría acredita la misma emisión
heredada en los cinco conjuntos. Las carpetas de traspaso y sus copias pueden
contener referencias o extractos y quedan sujetas al mismo control, sin
atribuir a cada archivo categorías no comprobadas. Los derivados históricos
no conformes se custodian como **nivel 1**, junto con originales: no sanear,
sobrescribir, eliminar ni redistribuir sin autorización; acceso por necesidad,
revisión de retención y minimización obligatoria de toda nueva derivación.

P-1 no había inventariado esos conjuntos archivo por archivo. P-1C aporta un
inventario sellado de metadatos, SHA-256, tamaño y modo de los archivos locales
accesibles y cotejo antes/después; no copia payloads. Distinguir este control
actual de continuidad del cotejo con los sellos históricos de la tabla, que
cubre sólo sus entradas declaradas. No acredita permisos efectivos adecuados,
contenido del ZIP inaccesible ni custodia de todas las copias externas.

### 31.3 Política de dos niveles

**Nivel 1 — originales sellados.** Mantener íntegros logs, blobs, fuentes y
manifiestos históricos, fuera de Git. No sanearlos, sobrescribirlos ni
borrarlos. Acceso por necesidad de auditoría al custodio del proyecto y a
revisores expresamente autorizados; no publicar, adjuntar ni reutilizar su
contenido en informes públicos. Conservar hashes, procedencia, sellos de
fuente, ejecución y relación con cada derivado. Un hash prueba integridad,
no confidencialidad. El sellado lógico no acredita almacenamiento inmutable.

La retención se vincula a la auditoría y a la cualificación local pendiente:
revisar acceso y necesidad al cerrar P-1, cada ola y H-2/B4, registrando
responsable, finalidad y siguiente revisión. No fijar una caducidad ficticia
ni una purga automática: cualquier eliminación o traslado de originales
requiere decisión expresa posterior del usuario y preservación de trazabilidad.

**Nivel 2 — derivados y nuevos diagnósticos.** Excluir tokens de autenticación
o sesión, CSRF, cookies,
contraseñas y sus hashes; nunca registrar argv completo. No copiar payloads,
resultados JSON, cuerpos, sesiones, headers ni streams completos por defecto.
Aplicar lista de campos permitidos por tipo de registro, también a estructuras
anidadas, JSON en strings y diagnósticos de fallo; una lista negra no basta.
Conservar estado deportivo mínimo, conteos y relaciones de entidades necesarias
para contrastar el resultado, con un digest de esa proyección versionada cuando
proceda. No publicar hashes de campos sensibles ni del snapshot completo como
sustituto de su eliminación; SHA-256 ordinario no garantiza anonimización.

Conservar requester/blocker/observer y su correspondencia con el worker,
conexiones/transacciones distintas, secuencia de sentencias y eventos,
aislamiento, tabla/índice/modo, tiempos monotónicos y cadencias, estado físico
y nivel transaccional, COMMIT/rollback/ACK/desconocido y códigos reales
1205/1213. Minimizar SQL a operación, objetos y plantilla sin literales;
retener sólo parámetros tipados imprescindibles para demostrar el lock o las
relaciones. Si no se puede normalizar sin perder el predicado, bloquear el
derivado y permitir contraste autorizado con el original; no inventar SQL.

Etiquetar por separado **P0** (marker/discovery), **P1** (PROCESSLIST por
conexión y doble observación cuando corresponda), **P2** (fila InnoDB),
**P3** (MDL) y **P4** (error transaccional real/atomicidad). Un marker no
acredita espera física; un timeout del harness no acredita 1205; un probe no
acredita una carrera real. No elevar la categoría por sanear el registro.

Si se necesitan seudónimos, asignar por ejecución y tipo un alias opaco
estable mediante mapa privado o HMAC con clave aleatoria exclusiva de esa
ejecución. Usar el mismo mapa para roles y referencias repetidas: el mismo
connection ID debe resolver al mismo alias en requester/blocker/observer y
worker. Separar dominios de conexiones, procesos, transacciones y entidades;
conservar igualdad, desigualdad y enlaces, sin reordenar IDs cuando el orden
sea parte de la prueba. Custodiar mapa/clave sólo en nivel 1, fuera del
derivado; no compartir una clave entre ejecuciones ni presentar HMAC como
anonimización absoluta. Credenciales, tokens de autenticación/sesión, CSRF,
cookies y contraseñas se excluyen, no se seudonimizan.

**C-2 — excepción probatoria para resúmenes competitivos.** `gmrs1` es un
digest de estado y se distingue expresamente de las exclusiones anteriores,
incluidos los hashes de contraseñas. Permitir su valor literal cuando la
prueba necesite comparar el aportado antes de la carrera con el vigente bajo
lock, dentro de un proceso o entre workers. Conservar el prefijo/formato,
SHA-256 sin clave sobre el estado canónico y la correlación de cada valor con
proceso, rol y momento; no recalcularlo sobre una proyección distinta ni
redactarlo de forma que impida demostrar igualdad o desigualdad exacta.
Un alias por run sólo es admisible si preserva esa relación de manera
verificable y mantiene representación/algoritmo/procedencia documentados;
no sustituye el literal cuando éste sea necesario para auditar la comparación.
Otras huellas técnicas exigen valoración funcional específica de necesidad e
información inferible. Esta excepción no autoriza publicar indiscriminadamente
digests ni acredita anonimato o ausencia de información inferible.

Los informes pueden incluir categorías, recuentos, rutas de campo, esquema,
hashes de archivos y conclusiones con límites. No valores completos sensibles,
extractos crudos, argv ni blobs comprimidos. Incluso un derivado se comparte
sólo tras verificación y autorización de su destinatario/finalidad.

### 31.4 Acceso observado y controles pendientes

Todo el perímetro de C-1 está bajo `/home/robert/galotxas-e6-audit/`, con la
limitación del ZIP indicada. En la muestra P-1 observada,
home es 0750, directorios de evidencia 0755 y logs 0644, propietario/grupo
1000/1000. Home limita el recorrido para otros usuarios; el grupo puede leer.
No se ha verificado la composición del grupo, ACL efectivas, acceso root,
montajes/copias Windows ni difusión histórica. No equivale a acceso exclusivo
del custodio. P-1 no altera permisos históricos por estar fuera de allowlist.

Antes de nuevas capturas, acreditar acceso restringido efectivo: directorio
privado 0700/archivos 0600 o ACL equivalente, sin ruta de acceso más permisiva,
y destinatarios autorizados. Resolver la protección de originales existentes
mediante autorización separada si requiere cambiar permisos o ubicación.
Los artefactos nuevos de P-1 se crean en 0700/0600. No se declara hecha una
contención histórica ni una verificación de copias externas.

La revisión de acceso/retención comprende **cada conjunto C-1**, originales
y derivados históricos, y las copias de traspaso. P-1C observa carpetas de
conjunto 0755, archivos 0644 y cinco cachés Pint H2 en 0666; los modos
concretos están en su inventario, sin haberlos cambiado. La auditoría acredita
pertenencia a grupos `docker`/`sudo` y `umask 0022`; señala `\\wsl$` como posible
vía de acceso desde Windows con el mismo UID, sin comprobación directa de su
habilitación o uso. No se afirma acceso habilitado, deshabilitado ni utilizado.
0700/0600 no protege frente a procesos privilegiados o del propio UID.
Ese residual y la identificación de custodio/finalidad/siguiente
revisión son condiciones de custodia antes de W2, no mitigaciones implementadas.

**C-3 — exposición Bearer por fallo actual.** La lectura estática confirma
`CategoryEntryConcurrencyTest` → argv Sanctum → `Process(timeout: 40)` →
`ProcessTimedOutException` con `getCommandLine()` → posible stdout de PHPUnit/
runner → `record.py` imprime las últimas 16 líneas de cada stream en consola
del agente. `ProcessFailedException` también incorpora comando y streams;
no se presupone que se lance en toda salida no cero. **No observado:** la
auditoría no encontró Bearer en las 112 colas examinadas, de runs correctos.
**Riesgo:** una ejecución fallida futura puede materializar esta vía existente
en logs y salidas derivadas, sin replicar el logger F16. **Control pendiente
P-2:** impedir propagación de argv/secretos en excepciones, stderr y colas;
cualquier material accidental sólo puede conservarse en nivel 1 restringido,
nunca en consola ni en derivados. No se reproduce un timeout ni se recoge
ningún token en P-1C. Corregir el paso del token por argv en origen requeriría
otro bloque PHP autorizado; no se ha modificado ningún emisor ni Symfony.

### 31.5 Extractores y corrección propuesta, no implementada

`H-1-monotonic-clock/extract-final.py` escribe el objeto decodificado completo
en `races-*`. Las dos copias `H2-1/extract-physical.py` y
`H2-1a/extract-physical.py` son idénticas (SHA-256
`e862bbae882d0a37ec1f54b6fe2f813da5a048a8edaf8d86d3e307884bcf0b44`):
escriben todo el blob ancestral, copian registros H2 completos y preservan
`command`/`stderr` en `workers.json`; no minimizan parámetros, payloads ni
outcomes. Tampoco producen una proyección segura de los registros F02.
`record.py` captura streams originales y vuelca sus últimas líneas a consola;
graba argv de la invocación del host (distinto del argv de workers). No hay
garantía de minimización ni de permisos privados por defecto.

**Propuesta P-2, pendiente de autorización:** crear sucesores fuera de los
paquetes históricos; no editar esas copias selladas ni sus derivados.

| Archivo propuesto bajo `H-2-monotonic-clock/P-2/` | Cambio mínimo y prueba futura |
| --- | --- |
| `minimize-physical.py` | Leer formatos históricos; proyectar antes de escribir; parsear blobs y prefijos F02/H2 en memoria, incluidos JSON embebidos. Emitir esquema derivado v2 con versión de política, run/scenario, hash y localizador del original, campos permitidos, omisiones y categoría P0–P4. Aplicar rechazo del derivado completo y conservación de resultados según M-2; no descartar y continuar. |
| `record-private.py` | Captura íntegra sólo al nivel 1 en destino nuevo privado, sin tail crudo a consola. Metadatos de invocación simbólicos permitidos y hashes de fuentes; no copiar argv arbitrario. No cambia runner ni streams originales. |
| `test-minimization.py` | Casos sintéticos con secretos centinela en payload, argv, SQL interpolado/params, headers, sesiones, mensajes de error y JSON anidado/comprimido; asegurar cero escapes y rechazo cerrado de formatos desconocidos. |
| `fixtures/` | Sólo fixtures sintéticos y centinelas reconocibles, sin derivarlos de secretos reales; requisito propuesto por la auditoría P-1, no creado en P-1C. |
| `qualification.json`, `P-2-informe.md`, `SHA256SUMS`, subdirectorios nuevos `originals/` y `derived/` | Sellos antes/después; comparar lectura de logs existentes H-1/H2 y familias W2 sin repetir carreras. Probar permisos, ausencia de secretos, trazabilidad y conservación de hechos físicos/transaccionales. |

Allowlist propuesta: exclusivamente esos archivos y salidas nuevas bajo P-2,
y los cuatro documentos autorizados en P-1 para registrar resultado/gates.
No incluye PHP, harnesses, Docker, runner ni herramientas/artefactos antiguos.
Todo ello requiere autorización propia, incluidas las pruebas del extractor;
P-1 no crea P-2 ni ejecuta sus pruebas.

Compatibilidad: entrada histórica sin cambios; conservar nombres de colecciones
útiles y summary/index cuando tengan la misma semántica. Marcar explícitamente
v2, campos omitidos y consumidores adaptados; no prometer compatibilidad de
consumidores que esperan snapshots/argv completos. Riesgo: una proyección
excesiva puede ocultar orden SQL, víctima de deadlock, cascadas parciales o
resultado de COMMIT. Validar igualdad de escenarios, categorías de prueba,
522 casos/436 esperas ancestrales, 11 dobles PROCESSLIST, 21 observaciones/
24 filas InnoDB en el piloto, enlaces por rol, 1205/1213 y outcomes donde
existan. No exigir 1205/1213 al piloto donde no intervienen. Las familias W2
requieren su propio cotejo, no heredar suficiencia de los conteos del piloto.

**M-2 — condición pendiente de aceptación de P-2.** Cualquier registro
desconocido, incompatible, malformado o error de parseo abortará **el derivado
completo**, con salida no cero y sin publicar evidencia parcial como válida.
Preparar sólo contenido minimizado en temporal privado 0700/0600 y publicar
atómicamente tras validar todo; si falla, eliminar el temporal nuevo. Destino
exclusivo (`O_EXCL` o equivalente), ninguna sobrescritura y contraprueba de
segunda ejecución sobre el mismo destino sin alterarlo. No volcar registros,
argv, excepciones con secretos ni variables locales: diagnóstico mínimo por
tipo, prefijo, línea y hash del original, también en stderr.

Transportar y cotejar el exit code original, resumen PHPUnit (tests,
assertions, failures, errors, skipped), estado de ejecución y `phpunit_status`
por escenario; conservar desconocido si falta información, nunca inferir PASS.
El resultado del extractor no sustituye al de la prueba: una extracción válida
de un run fallido debe seguir representándolo como fallido. Contabilizar por
prefijo: líneas originales = registros proyectados + rechazados, con cero
rechazados para aceptar; no silenciar fallos mediante minimización. Exigir
centinelas de excepciones con argv/colas y equivalencia de comparaciones
`gmrs1`, `classification.*`, commits, víctima/ganador, errno y P0–P4.

**M-4 — inventario de herramientas pendiente de evaluación P-2.** Además de
extractores/recorders, se comprueban las rutas reales de `finalize.py`,
`review-privacy.py`, `evidence-final.py`, `monitor-final.py`,
`historical-final.py` y `run-probes*.py` en
[doc05](05-testing.md#inventario-m-4-para-evaluación-p-2).
La lectura confirma escrituras sin comprobación de existencia en finalize y
review-privacy; monitores actualizan logs/progreso y los drivers de probes
pueden imprimir stderr íntegro al fallar. No se ha ejecutado ni modificado
ninguna herramienta. P-2 determinará por consumidor qué necesita corrección,
sustitución o sólo custodia/prohibición de reejecución; no se presume corregir
todas. Sellar herramientas sucesoras y registrar intérprete/versión; la
trazabilidad externa depende de manifiestos, sin versionado Git propio.

### 31.6 Gate W2 y riesgos residuales

**W2 BLOQUEADO / NO-GO de ejecución.** Los extractores actuales incumplen
nivel 2. Registrar la política no corrige ese comportamiento. Antes de W2:

1. Autorizar, implementar y auditar P-2 o un bloque equivalente con allowlist
   explícita; demostrar minimización y conservación de evidencia sin alterar
   originales, cumplir M-2/M-4 y obtener **GO independiente**. Aprobar
   compatibilidad de sus consumidores; grabador privado sin colas, permisos
   explícitos y controles de excepciones/argv probados.
2. Acreditar custodia/acceso y plan de revisión de todo el perímetro C-1,
   incluidos derivados históricos y limitaciones/copias de traspaso. La emisión
   heredada de fixtures sólo se admite como original de nivel 1 en capturas
   autorizadas; no se acepta su copia íntegra a derivados o consola. Eliminar
   esa emisión exigiría otro bloque expresamente autorizado para F02/H-1.
3. Definir nuevos diagnósticos sin argv/payloads crudos, campos permitidos y
   revisión de vías de fallo. W2 comprende F01/F02/F05/F07/F17/F18:
   `AncestorRequestUnionLockTest`, `CategoryDestructiveWriterConcurrencyTest`,
   `CategoryProtectedDeletionConcurrencyTest`, `CompetitiveHistoryConcurrencyTest`,
   `CategoryDeletionWorker` y `CategoryDestructiveRaceWorker`. Sus consumidores
   incluyen extracción física, revisión de P2/P4 y la futura cualificación B4.
   Cotejar también 1452 en F05 donde interviene; tratar SQL crudo de PROCESSLIST
   en la allowlist. No basta con heredar los conteos del piloto.
4. Mantener las condiciones independientes de H2-1a: allowlist/autorización
   por ola, matrices y runner en serie, SQL observacional nuevo aprobado por
   ola; D-3 antes de inline, anclaje del listener antes de W4 y D12b/D12c en W5.
   Tras revisión/aceptación, Git y el checkpoint limpio dependen del usuario.
   P-1 tiene el cierre documental aceptado y C-4 cumplida; sólo falta el commit
   local del usuario. Ni ese estado ni la auditoría P-1C autorizan W2.

Permanecen riesgos de copias externas desconocidas, permisos históricos no
endurecidos, secretos en fallos no muestreados, correlación de IDs/digests,
deriva de esquemas y pérdida de prueba por redacción excesiva. N1, N2 y N3
siguen OPEN; P-1 no los resuelve, no autoriza W2–W6/B2–B5 ni despliegues.
Impacto coordinado: no cambia dominio/API/backend, frontend ni conocimiento
canónico de `knowledge/`; sí cambia el procedimiento local de evidencia.
Procedimiento operativo: [doc05](05-testing.md#p-1--custodia-y-generación-de-evidencias-derivadas).


## 32. E6 D07–D10-B2 — Integración Copa estática / NOT VALIDATED

**Estado tras SAN-3C.** B2 y E6 siguen **NOT_VALIDATED**. El perfil B2 del
host se ha retirado. Su [custodia histórica](13-docker-environment-isolation.md#custodia-histórica-del-perfil-b2-del-host)
conserva los resultados auxiliares con su alcance original. Permanecen
vigentes D08–D10, la cobertura pendiente y los requisitos de aislamiento
HIGH-1 y de evidencias W2/P-2 de §31.6.

**B2-TEST-P2-DOC-CLOSE (2026-12-07): P2-C-REVIEW — GO STATIC.** Dictamen
independiente de Claude aportado por el usuario; informe íntegro no localizado,
sin SHA atribuido. **P2-A, P2-B, P2-C, N1 y N2 CLOSED estático; P2 preparado
para checkpoint local NOT VALIDATED.** Fuente, inventario y observaciones no
bloqueantes, con las limitaciones anteriores de custodia conservadas, en
[doc13 §29 cierre P2](13-docker-environment-isolation.md#b2-test-p2-doc-close--go-static-para-checkpoint-local-not-validated).
**41 sintéticos NOT_RUN; preflight operacional y PHPUnit/MariaDB NOT_RUN;
HIGH-1 pendiente de cualificación operacional.** Código/pruebas intactos;
solo cuatro documentos actualizados, mismos siete modificados e índice vacío.
**GO para checkpoint local NOT VALIDATED; NO-GO operacional / LOCAL ONLY /
NOT DEPLOYABLE.** No acredita aislamiento probado operacionalmente ni valida B2
funcional. A0-R, W2/P-2 y B3–B5 mantienen sus restricciones; no se autorizan
merge ni despliegues. Sin commit, checkpoint a cargo del usuario. Antecedentes
siguientes históricos.

**B2-TEST-P2-C (2026-12-07): corregida estáticamente, pendiente de auditoría
diferencial limitada a P2-C.** Dictamen P2-FIX-REVIEW aportado: **GO STATIC;
P2-A/P2-B/N1/N2 CLOSED estático**; informe íntegro no localizado. Se conserva
el código observado y se permiten logs únicamente de IDs admitidos y
revalidados, separando incertidumbre de aplicación de auxiliares pendientes,
sin habilitar disposición/retirada ni perder clasificación original/79.
Análisis de seguridad previo y cobertura en
[doc13 §29 P2-C](13-docker-environment-isolation.md#b2-test-p2-c--evidencia-ante-terminación-anómala-sin-retirada).
**41 sintéticos preparados, todos NOT_RUN**; preflight operacional y
PHPUnit/MariaDB **NOT_RUN**. HIGH-1 sin cualificación; B2 funcional **NOT VALIDATED**.
Runner, gate/guard/helper/Compose/Dockerfile y código deportivo/pruebas de Copa
intactos respecto a la entrada; frontend y `knowledge/` sin impacto. Sin
Composer/vendor, índice cambiado ni commits. **GO para revisión diferencial de
P2-C; NO-GO operacional / LOCAL ONLY / NOT DEPLOYABLE**. Persisten A0-R, W2/P-2,
B3–B5 y restricciones de ejecución, merge y despliegues. Antecedentes siguientes históricos.

**B2-TEST-P2-FIX (2026-12-07): P2-A/P2-B corregidos estáticamente, pendientes
de auditoría diferencial final.** P2-REVIEW de Claude según hallazgos aportados
por el usuario, sin informe íntegro localizado: **N2 CLOSED estático; N1 PARTIAL
hasta revisión de P2-B**. Rechazo conservador de todo exit host/app superior a
128, sin retirada por recibo previo y sin nuevas consultas tras incertidumbre;
P2-A discrimina los argumentos exactos de `finish`. Fuente y contrato en
[doc13 §29 P2-FIX](13-docker-environment-isolation.md#b2-test-p2-fix--p2-a-y-p2-b-corregidos-pendientes-de-auditoría-diferencial).
**40 sintéticos preparados, todos NOT_RUN**; preflight operacional y
PHPUnit/MariaDB **NOT_RUN**. HIGH-1 sin cualificación operacional; B2 funcional
**NOT VALIDATED**. Gate/guard/helper/Compose/Dockerfile y código deportivo y
pruebas funcionales de Copa intactos; sin cambios en frontend o `knowledge/`.
Sin provisionar vendor, sin commit ni modificación del índice. **GO para
auditoría diferencial final; NO-GO operacional / LOCAL ONLY / NOT DEPLOYABLE.**
Persisten A0-R, W2/P-2 y B3–B5 y las restricciones de ejecución, merge y
despliegues. Los registros siguientes conservan el estado histórico del perfil.

**B2-TEST-P2 (2026-12-07): N1/N2 del perfil B2 corregidos estáticamente;
pendientes de auditoría diferencial de Claude.** El runner omite disposición y
retirada para exits host 129/130/137/143 aun con recibo terminal, comunicando
cleanup no cero. El diagnóstico protege write/flush de stderr sin perder
`IntegrityUnknown`/79. Contrato y límites de señales en
[doc13 §29 P2](13-docker-environment-isolation.md#b2-test-p2--n1-y-n2-corregidos-estáticamente).
38 sintéticos preparados (cuatro nuevos), **todos NOT_RUN**, sobre copias y
stubs, sin gate ni Docker reales. Preflight operacional y PHPUnit/MariaDB
**NOT_RUN**; HIGH-1 sigue sin cualificación operacional. Sin cambios en código
deportivo ni pruebas funcionales de Copa, frontend o `knowledge/`.
Gate/guard/helper/Compose/Dockerfile intactos; sin provisionar vendor, sin
commit ni modificación del índice. **GO para auditoría diferencial; NO-GO
operacional / LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** No habilita A0-R,
W2/P-2, B3–B5, PHPUnit/MariaDB, merge ni despliegues. P2 sustituye los estados
OPEN de N1/N2 del perfil B2 en los antecedentes siguientes; las incidencias
homónimas de otros bloques conservan sus estados.

**B2-TEST-P1-CHECKPOINT-DOC (2026-12-07): FIX2-REVIEW — GO STATIC para
checkpoint local NOT VALIDATED.** **F1/F2/F3 y M2 CLOSED estático; N1/N2
OPEN; NO-GO operacional**, según dictamen y hallazgos facilitados por el usuario.
Registro, condiciones y hashes N3 íntegros en
[doc13 §29 cierre documental](13-docker-environment-isolation.md#b2-test-p1-checkpoint-doc--go-static-para-checkpoint-local).
N1 exige interrupción conservadora sin retirada automática para señales
recibidas solo por Python; N2 protege la semántica de `IntegrityUnknown`
frente al doble fallo de persistencia y stderr. Ambos deben corregirse antes
de cualificación operacional, no necesariamente antes de sintéticos aislados
y expresamente autorizados; no se cambia código ni se ejecutan pruebas aquí.
**34 sintéticos NOT_RUN; preflight operacional NOT_RUN; PHPUnit y MariaDB
NOT_RUN. HIGH-1 pendiente de cualificación operacional.** Persisten los bloqueos
A0-R/HIGH-1, W2/P-2, B3–B5, PHPUnit/MariaDB, merge y despliegues. **NOT
VALIDATED / LOCAL ONLY / NOT DEPLOYABLE**; no acredita validación funcional.

**B2-TEST-P1-FIX2 (2026-12-07): F1/F2/F3 corregidos estáticamente.** Auditoría
FIX-REVIEW, SHA y correcciones en
[doc13 §29 FIX2](13-docker-environment-isolation.md#b2-test-p1-fix2--f1-f2-y-f3-corregidos-estáticamente).
Propagación de incertidumbre y rechazo de recibos pendientes, con los límites
N1/N2 registrados arriba. Negativos de entorno
con categoría exacta y positivo de fixture. IDs de imágenes registrados antes
y contrastados después de crear; Compose conserva referencias mutables y la
quiescencia del daemon es precondición. **M2 CLOSED estático según FIX2-REVIEW**.
34 sintéticos preparados **NOT_RUN**; preflight operacional y PHPUnit/MariaDB
**NOT_RUN**. **GO STATIC para checkpoint local / NO-GO operacional / NOT
VALIDATED / LOCAL ONLY / NOT DEPLOYABLE**. No cualifica el perfil ni lo declara
listo para ejecutar; HIGH-1 sin cierre operacional, sin habilitar A0-R, W2/P-2
o B3–B5. Código deportivo, gate y cuerpos ordinarios intactos.

**B2-TEST-P1-FIX (2026-12-06): corrección estática del perfil.** Admisión
local anterior al gate, mountpoint vacío, imágenes comprobadas antes de create,
result/cleanup separados y plazo app específico. Sintéticos sobre copias y
stubs, con guard real y retirada por IDs. Correspondencia completa en
[doc13 §29](13-docker-environment-isolation.md#29-b2-test-p1-fix--admisión-resultado-y-retirada-separados).
Informe íntegro P1-CODE-REVIEW leído y SHA facilitado verificado. No se toca
código deportivo, gate ni recorrido ordinario. 31 sintéticos preparados,
**NOT_RUN**. **GO para auditoría diferencial / NO-GO operacional / NOT VALIDATED
/ LOCAL ONLY / NOT DEPLOYABLE**; no habilita W2/P-2, HIGH-1, A0-R ni B3–B5.

**B2-TEST-P1 — continuación autorizada (2026-12-06).** Perfil cerrado preparado
estáticamente tras ampliación específica a guard/helper, sin modificar gate
ni el código deportivo. Par Compose fijo, preflights y dos modos limitados a
cualificación sin PHPUnit o al primer método exacto; cleanup por IDs admitidos.
Contrato y desviaciones en [doc13 §28](13-docker-environment-isolation.md#28-b2-test-p1--perfil-cerrado-implementado-estáticamente).
Todos los sintéticos y operacionales **NOT_RUN**; vendor ausente. **GO para
auditoría independiente del diff / NO-GO operacional / NOT VALIDATED / LOCAL
ONLY / NOT DEPLOYABLE.** No habilita W2/P-2, HIGH-1, A0-R ni B3–B5.

**Diagnóstico previo B2-TEST-P1, conservado como antecedente.** El perfil seguro
de pruebas no se ha implementado: guard y cleanup no admiten el contexto
base+override común requerido. Se detiene la integración sin alterar runner,
gate, guard, cleanup ni pruebas deportivas. Compatibilidad de worktrees,
vendor ausente, fuentes del perfil pendientes y condición de autorización
específica en [doc13 §27](13-docker-environment-isolation.md#27-b2-test-p1--diagnóstico-estático-previo-bloqueado).
No se crean preflights ni sintéticos; todas las ejecuciones permanecen
**NOT_RUN**. Este diagnóstico no cambia el cierre estático de Copa ni
desbloquea W2/P-2, A0-R/HIGH-1 o B3–B5. **LOCAL ONLY / NOT DEPLOYABLE.**

**LOCAL ONLY / NOT DEPLOYABLE. IMPLEMENTACIÓN ESTÁTICA AUTORIZADA; NOT VALIDATED.**
Baseline comprobado: `feature/withdrawals-e6-cup-b2 @
f224ee8b69f9c47f2e9b00e7a780ddf028632c66`, árbol e índice inicialmente limpios.
La autorización B2-IMPLEMENT conecta exclusivamente D08/D09/D10. No levanta
W2/P-2, HIGH-1/A0-R ni los gates operacionales; no autoriza PHPUnit, MariaDB,
Docker, Compose, gate, runner, reconcile, cleanup, Git de escritura o despliegue.
Los registros anteriores de falta de autorización de B2 conservan su contexto
histórico. Esta sección concreta el contrato B2 vigente y prevalece sobre las
propuestas de conteo anteriores, sin modificar D07 ni las políticas pendientes.

### 32.1 Fuentes y decisiones H1/H2

Diseño original de Codex conservado íntegramente como texto UTF-8/LF, separado
del informe de Claude, en el directorio privado persistente externo
`/home/robert/galotxas-e6-design-20261206-B2-DESIGN-FIX/` (0700; copias 0600):

| Fuente | Archivo y SHA-256 verificado |
| --- | --- |
| Diseño original, anterior a DESIGN-FIX | `B2-diseno-original-codex.txt`: `f3d5a75dfd14c1c6f8d1a446d7cc8f491f950572c6407856f3426bec6c1ee889` |
| Auditoría B2-REVIEW de Claude, leída íntegramente | `galotxas_B2_auditoria_diseno_claude_20261206.md`: `557467854016ac47e0d8b9e08e036831b41b8af0a79d24487c1d1edfd9031518` |

El original de Claude facilitado por el usuario bajo `galotxas-e6-audit/`
coincide con ese hash; se conserva intacto y la copia es binaria. Los archivos
de procedencia nuevos describen las representaciones/copias; no se modifican
manifiestos ni evidencias históricas. La auditoría original no disponía del
texto íntegro de Codex: no se le atribuye un cotejo que no realizó. Las
condiciones de DESIGN-FIX y B2-IMPLEMENT son la autorización posterior aplicada.

**H1 — Builder.** Se sustituye expresamente para B2 la propuesta de §29.6 de
exigir `Round::delete() === true` y la captura posterior `ROW_COUNT()`.
No se usa ninguno de esos mecanismos. El DELETE Eloquent Builder devuelve su
conteo de filas; se restringe a las claves autorizadas y a su pertenencia,
con predicados de categoría/type/phase/stage en rondas y de ronda/IDs en
partidos. Los DELETE explícitos de partidos preceden al DELETE de su ronda;
se exige cardinalidad exacta por lote y total, ausencia de hijos residuales
antes de eliminar la ronda y ausencia posterior de todos los IDs antiguos.

La equivalencia depende de la definición auditada de Round y del preflight
B1, incluidos hashes, ausencia de scopes globales, hooks y listeners no
revisados. No se modifican modelos, observers, eventos, scopes ni preflight;
no se silencian eventos. No se exige `exists=false` a un modelo borrado por
Builder. `assertRoundDeleted` permanece como contrato B1 previo sin uso en B2.
Equivalencia física y conteos: **NOT_RUN**, pendientes de MariaDB aislada.

**H2 — Procedencia comprobable, excepción B1 acotada.** No basta una coincidencia
de clase/modelo/ID. El servicio captura el objeto nativo exacto únicamente en
los dos lookups requeridos del prefijo. Confirma la ausencia mediante lectura
actual raw del ID de esa misma raíz bajo lock, sin hidratar otro modelo: una
excepción lanzada por un callback de hidratación con IDs coincidentes no
acredita ausencia si la fila existe. Solo si `run(..., true)` propaga ese
mismo objeto sin wrapper se registra una acreditación de un solo uso, ligada
al objeto y a ambas raíces esperadas. El contrato intacto del coordinador
solo permite esa propagación tras rollback limpio y restauración sin fallos.

La acreditación se limpia antes de cada operación y se consume una sola vez.
El servicio relanza el mismo objeto; no crea `missingRoot` ni sustituye la
excepción para callers internos. `fromCupRootFailure`, utilizado solo por las
tres acciones Copa, exige esa acreditación, clase exacta, previous nulo y
modelo/lista de IDs exactos; relanza también el objeto original para el 404
estándar. Una ausencia desde ranking, una subclase, otra instancia, otro ID o
un wrapper no reciben ese permiso. `fromRootFailure` general no cambia su
regla de rechazo del ModelNotFoundException genérico. La delegación técnica
Copa pasa un mapa de raíces vacío: un missingRoot de B1 lanzado desde ranking
u otra relación tampoco puede eludir la acreditación, ni siquiera coincidiendo
con el modelo/ID requerido. Ninguna incertidumbre se convierte en 404. La comprobación de identidad y de procedencia tiene
pruebas preparadas, incluidas inyecciones negativas posteriores al preflight;
no son listeners permitidos del recorrido operacional. **Todas NOT_RUN.**

### 32.2 M1–M5, alcance y persistencia

- **M1:** preflight fuera de la raíz, seguido de una sola raíz exclusiva E6;
  Championship X → Category X → comprobación de pertenencia → guards oficiales
  y deportivos en su precedencia → lectura/evaluación E6 → contraste del R/M
  bloqueado → decisión y `assertEvidence` → DML y verificaciones → COMMIT.
  El lector no emite su hint antes del prefijo propio. Los guards conservan
  los locks auxiliares necesarios de la estructura existente; la evidencia
  se obtiene una sola vez, en esa misma raíz. Una pertenencia discordante
  aborta por integridad, sin perseguir otro Championship.
- **M2:** las regresiones W2 son obligatorias para el cierre integrado, pero
  continúan **BLOQUEADAS / NOT_RUN** hasta autorización y precondiciones
  W2/P-2 de §31.6. No se ejecutan indirectamente mediante una suite general.
  Preparación y revisión estática no son ejecución ni cualificación. Esta
  autorización solo se refiere a D07–D10/B2 Copa, no a otras etapas llamadas B2.
- **M3:** se reutilizan AncestorRaceTestCase, AncestorConcurrencyPdo, el worker
  ancestral existente, ScheduleMutationFaultPdo y MonotonicDeadline. No se
  crean ScheduleMutationRaceTestCase, ScheduleMutationConcurrencyPdo ni otro
  worker. Heredar el harness no acredita sus capturas ni minimización; su
  ejecución y cualquier evidencia derivada requieren autorización y §31.
- **M4:** HandlesScheduleMutationErrors, su import y su uso en CategoryController
  permanecen intactos. Solo las tres acciones Copa delegan en el adaptador B1.
- **M5:** withConflictTranslation se ejecuta dentro del callback E6. Preflight
  rechazado se envuelve con beforeStart. SQL, 1062, 1205/1213 y finalización
  conservan wrappers/outcomes autoritativos, sin replay destructivo. Solo se
  adaptan ramas y expectativas Copa; las expectativas Liga no se relajan.

| Operación | R/M autorizados y resultado |
| --- | --- |
| D08 generateSemifinals | Todas las rondas type=cup de la categoría, incluidas legacy con phase/stage NULL, y todos sus partidos. Reemplazo por una ronda y dos semifinales, mismo ranking y cruces 1–4/2–3. |
| D09 deleteCup | El mismo conjunto R/M, sin INSERT. Copa pura y conjunto vacío con raíz viva soportados. No llama al veto global assertCupGenerationAllowed; sí conserva evidencia causal de M y assertReplaceable. |
| D10 generateFinals | Solo type=cup AND phase=cup AND stage IN(final,third_place) y sus partidos. Conserva semifinales con reportes/revisiones y Liga; crea Final y tercer puesto atómicamente. No cambia first() ni la selección legacy. |

La evidencia y el borrador deben tener exactamente las mismas categorías,
Championship, R y M, con conjuntos de entradas/equipos destruidos vacíos;
se revalida el conjunto vivo antes del primer DELETE. Cada INSERT pasa
assertInserted y una consulta de atributos persistidos (pertenencia, firma,
entradas, tanteo/autoría nulos, estado, fecha y pista según corresponda).
El conjunto final de rondas/partidos del scope debe ser exactamente el de las
altas. Ninguna bandera Eloquent por sí sola concede éxito.

Venues se bloquean en batch después del recorrido competitivo/evidencia;
ningún lock competitivo nuevo se adquiere después. Las comprobaciones de
pista conservan sus textos; la pista obligatoria de Final se comprueba antes
de lanzar el rechazo E6 retenido, una vez completados los locks de evidencia
y adquirido el batch de Venues, sin adelantar DML. Slots que necesitan liberar ocupación se calculan
solo tras ALLOW y DELETE, con rollback completo ante cualquier fallo. Un
partido protegido bloquea toda la sustitución. DEFER inesperado es fallo
técnico cerrado; no se amplían N-1 A, DE-2 ni DP-1 a Copa. Procedencia de Liga
ajena se conserva sin veto, conforme a DP-2. No se cambian reglas deportivas.

### 32.3 L1 y límites conservados

**L1:** D08 → BuildCategoryRankingService::build →
BuildCategoryLeagueTableService::build → ResolveMatchBasePointsService::resolve
puede alcanzar `InvalidArgumentException` con el texto exacto «No se pueden
repartir puntos para un partido empatado.» para un resultado legacy validado
empatado. Es distinto del error de empate de semifinales. Se incorpora solo
ese literal al catálogo y se preparan cobertura de catálogo y recorrido D08
HTTP sin mutación. El seguimiento previo de DESIGN-FIX que solo comprobaba
el empate de semifinales no cerraba esta ruta: queda corregido aquí.

Inventario de DomainException: el guard oficial de este recorrido puede
lanzar OfficialResultMutationBlockedException, ya admitida por clase/texto
exactos. OfficialResultHistoryDeletionBlockedException también figura en el
catálogo B1, aunque mutate conserva su ScheduleGenerationException histórica.
Las excepciones de oficializar/reabrir, borrado de participantes/ancestros,
integridad de entradas/fuentes y concurrencia oficial pertenecen a otros
comandos; D08–D10 no los invocan. No se habilita DomainException arbitraria ni
se copia la aceptación amplia del concern a la respuesta nueva.

Se conservan los LOW del informe: integridad cruda puede producir outcome
unknown prudente aunque la raíz haya revertido; el lector D09 bloquea también
participantes/equipos/evidencia; assertLocalReferences puede rechazar una Liga
retenida discordante. Las carreras de esos locks siguen pendientes. A-L4,
legacy finales con phase NULL y restantes riesgos B1/P-1 siguen abiertos.
No se reabre M-1 de C1.1-C ni se modifica su corrección.

### 32.4 Allowlist, pruebas y aceptación

Producción: GenerateCupService, Admin/CategoryController y ScheduleMutationResponse.
Pruebas existentes: GenerateCupServiceTest, ScheduleMutationResponseTest,
ResultRevisionRegenerationFailureTest, AncestorGeneratorBoundaryConcurrencyTest,
VenueOccupancyConcurrencyTest y CompetitionWithdrawalWriterConcurrencyTest.
Workers modificados: VenueOccupancyRaceWorker y CompetitionWithdrawalWriterRaceWorker,
solo ramas Copa y observación imprescindible. Nuevos: CupProtectedMutationTest,
CupProtectedMutationHttpTest y CupProtectedMutationConcurrencyTest. Todos bajo
backend/ en sus ubicaciones convencionales. En B2-IMPLEMENT el único documento
modificado fue este doc39; B2-DOC-FIX amplía expresamente la allowlist documental
a CURRENT_STATE, doc13 y doc06 para B2CR-M1 (§32.6), sin ampliar código ni pruebas. No cambia frontend ni knowledge: no hay nueva fuente editorial ni
reglas de negocio en React. No se tocan Liga, rutas, modelos, esquema, núcleo
E6, lector/evaluador, preflight, Stage 2, multimedia o infraestructura.

Se preparan casos de revisiones tras reset por stage, historial retenido en
semifinales/Liga, procedencia ajena, Copa pura/vacía, firmas legacy, conteos,
rollback tras DELETE, discrepancia de conteos y alta no persistida; L1,
autorización, procedencia/identidad/consumo único de ausencias, callback ajeno
y rollback fallido, cinco outcomes HTTP. La concurrencia preparada se limita
a los casos siguientes; no representa la matriz completa D08/D09/D10:

| Carreras preparadas en código | Alcance / fuente |
| --- | --- |
| D08→D08, D08→D09, D09→D08 y D09→D09 sobre una misma Copa | `CupProtectedMutationConcurrencyTest::cupPairs`, fixtures intactas. |
| D10→D09 y D09→D10 sobre una misma Copa | `test_finals_and_cup_delete_keep_validated_semifinals_and_their_revisions`; la Copa conserva semifinales validadas e historial. |
| Cada D08/D09/D10 frente a report/admin/reset/validate/conflict/request/confirm, en ambos órdenes | `matchWriters`; los resultados esperados dependen del historial inicial, sin exigir dos éxitos universales. |
| Cada D08/D09/D10 frente a oficializar/reabrir Copa, en ambos órdenes | `officialWriters`; conservación de fuentes oficiales. |
| D09 frente a altas ensure/register/team, en ambos órdenes | `participantWriters`; no se atribuye esa matriz a D08 o D10. |
| D09/D10 tras borrado de Championship o Season | `disappearingRoutes`, borrado ancestral primero; no cubre el recorrido HTTP real de Category ausente. |
| Reporte frente a D08, en ambos órdenes | Prueba específica adicional en CupProtectedMutationConcurrencyTest. |
| Ocupación por D08 o D10 entre campeonatos distintos; retirada frente a D08 en ambos órdenes | Pruebas/workers existentes de VenueOccupancyConcurrencyTest y CompetitionWithdrawalWriterConcurrencyTest, adaptados a raíz propia y barreras PDO. |

**Pendientes de preparar: D08↔D10 y D10↔D10 sobre una misma Copa.** El caso de
ocupación con dos D10 en categorías/campeonatos distintos no cubre la
regeneración concurrente del mismo scope. Todas las carreras preparadas y las
regresiones siguen **NOT_RUN**. El cierre operacional de D07–D10/B2 requiere
completar y ejecutar la cobertura autorizada, incluidos esos pares y la matriz
pendiente, una vez satisfechas las precondiciones operacionales y W2/P-2.
No se presentan inyecciones como fallos físicos espontáneos ni fixtures SQL como writers c3.

**NOT_RUN:** todo PHPUnit, HTTP integrado, preflight en ejecución, equivalencia
Builder/modelo, conteos/FK/1062 reales, aislamiento, rollback/ACK, esperas
InnoDB, 1205/1213, carreras y regresiones. W2 sigue obligatoria y bloqueada;
las suites generales tampoco se ejecutan. La matriz B4 completa y los gates
B5 no se dan por cubiertos por preparar estos casos. Solo se autorizan lint,
Pint --test sin corrección y comprobaciones estáticas de diff/allowlist,
compatibilidad PHP 8.2, contratos, locks y precedencia. Un PASS estático no
constituye PASS funcional ni cierre operacional. **NOT VALIDATED.**

Regresión obligatoria sin cambios: AncestorDestructiveConcurrencyTest y su
worker, CategoryDestructiveWriterConcurrencyTest y su worker (W2),
CompetitionWithdrawalWritersTest, OfficialResultMutationGuardTest,
AdminCategoryOfficialResultTest, MatchParticipantConcurrencyTest,
CompetitionWriterActions, B1 y las suites Liga/E6. No se elimina ninguna
aserción para ocultar el endurecimiento transaccional.

Para cierre integrado se requiere autorización de ejecución con MariaDB
realmente aislada y captura conforme a §31, foco B2/B1 y regresiones, W2 tras
sus gates, matriz de concurrencia pendiente y auditoría independiente. Este
bloque solo entrega código para auditoría estática; no crea commit ni modifica
el índice. **LOCAL ONLY / NOT DEPLOYABLE.**


### 32.5 Resultado estático del bloque

Lint `php -l`: **PASS en los 14 PHP modificados/nuevos**, host PHP 8.3.6.
No hay binario PHP 8.2 local; se revisó compatibilidad de sintaxis con 8.2,
sin atribuirle ejecución ni validación con esa versión. Pint `--test` sobre
esos 14 archivos: **PASS**, sin corrección automática y con caché temporal
fuera del repositorio. El intento de caché en `/dev/null` no fue utilizable
por requerir seek; no constituye un resultado de estilo ni de pruebas.
`git diff --check`, UTF-8/LF, ausencia de espacios finales y allowlist de
15 archivos: **PASS**. Índice sin cambios preparados; HEAD y rama esperados.
Los 37 archivos de modelos, generador/controlador Liga y concern compartido
coinciden byte a byte con HEAD. Los hashes de ambos informes archivados
coinciden con §32.1; no se modificaron sus originales.

Al entregar B2-IMPLEMENT el código quedó disponible para auditoría independiente
estática, todavía no realizada en ese momento. La revisión posterior y su
GO WITH CONDITIONS se registran en §32.6. Todas las pruebas siguen **NOT_RUN**
y el bloque **NOT VALIDATED / LOCAL ONLY / NOT DEPLOYABLE**.


### 32.6 B2-DOC-FIX — Auditoría independiente y condiciones documentales

**2026-12-06. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** Auditoría estática
independiente de Claude: **GO WITH CONDITIONS**, sin defectos de código
bloqueantes conocidos. Informe leído íntegramente y conservado sin cambios:
`/home/robert/galotxas-e6-b2-code-review-20261206/galotxas_B2_code_review_claude_20261206.md`.
SHA-256 verificado contra el facilitado por el usuario:
`987c823000de80b7d9724acb9dd5261bc57f6ae8336018aae69f7cc539ca7156`.
No se le atribuye validación funcional, nueva ejecución Pint ni auditoría de
estas correcciones documentales posteriores.

Baseline de DOC-FIX: `feature/withdrawals-e6-cup-b2 @
f224ee8b69f9c47f2e9b00e7a780ddf028632c66`, con los 12 archivos modificados y
tres nuevos de B2-IMPLEMENT, sin cambios preparados. El lote auditado comprende
**14 archivos PHP y doc39**.

| Incidencia | Resolución documental / límite |
| --- | --- |
| B2CR-M1 MEDIUM | RESUELTA DOCUMENTALMENTE: ampliación expresa a docs/CURRENT_STATE.md, docs/13-docker-environment-isolation.md y docs/06-roadmap.md, además de este doc39. Los tres apuntan a §32 y distinguen la implementación estática D07–D10/B2 Copa de la ejecución bloqueada y de B3–B5 no desbloqueados. Se conservan las advertencias históricas con su alcance temporal. |
| B2CR-L1 LOW | RESUELTA DOCUMENTALMENTE: §32.4 enumera los pares preparados y registra D08↔D10 y D10↔D10 sobre una misma Copa pendientes de preparar. No se crean tests ni se declara cerrada la cobertura. Todo NOT_RUN; el cierre operacional requiere completar y ejecutar la cobertura autorizada. |

D08/D09/D10 ya están conectados en esta rama a código **NOT VALIDATED**.
Pendiente de checkpoint local; el commit corresponde exclusivamente al usuario.
El dictamen para ese checkpoint estático es **GO**, con etiqueta explícita
NOT VALIDATED / LOCAL ONLY / NOT DEPLOYABLE. No es un checkpoint de traspaso
limpio hasta que el usuario haga el commit y el árbol completo quede limpio,
sin preparados, sin cambios sin preparar ni archivos sin seguimiento.

D07–D10/B3–B5 y demás bloques posteriores conservan sus estados canónicos;
este trabajo no los implementa ni autoriza y no cambia otros bloques llamados B2.
A0-R/HIGH-1 y W2/P-2 mantienen sus restricciones. El PASS limitado de
exclusion/docker no cualifica el runner ni autoriza PHPUnit o MariaDB; W2 no
se ejecuta indirectamente mediante suites generales. Todas las pruebas,
regresiones y cualificaciones operacionales permanecen **NOT_RUN**.

Observaciones no bloqueantes de Claude conservadas **pendientes**, sin corrección
de código ni ampliación de tests en DOC-FIX:

| ID del informe | Observación para revisión posterior |
| --- | --- |
| L-a | Defensa adicional del conjunto vacío: comprobar `suggestions_set_null = []`; hoy está vacío por construcción del scope no contenedor. |
| L-b | Rama muerta SET TRANSACTION para generate_cup* y señal acted duplicada en VenueOccupancyRaceWorker. |
| L-c | Aserciones PHPUnit dentro del hook PDO de retirada; los wrappers pueden enmascarar el diagnóstico aunque el test falle. |
| L-d | Falta cobertura HTTP real de Category ausente; la adaptación se prueba directamente con Request sintético. |
| L-e | Faltan administrador inactivo en las tres rutas, DENY solo por official_sources, fallo tras primer/segundo INSERT con restauración y D08 conservando Liga jugada. |
| L-f | Dependencia Responses → GenerateCupService y método de consumo de acreditación con semántica HTTP; alternativa opcional fuera del bloque. |
| L-g | Captura heredada de SQL/params y payload por argv en el harness; ejecución sujeta a minimización de §31, sin subsanarla por documentación. |

Verificación de DOC-FIX exclusivamente documental: cotejo SHA-256 de los 14 PHP
contra el estado de entrada auditado, inventario de los tres nuevos sin cambios,
índice vacío y cambios nuevos limitados a estos cuatro documentos. Del lote
original de 15 archivos, solo doc39 recibe modificaciones documentales en este
encargo; los otros 14 permanecen byte a byte idénticos. No se alteran HEAD,
rama, código, pruebas, gate, state.json, bases de datos ni evidencias. No se
repiten lint/Pint ni pruebas: se conserva el resultado estático histórico de
§32.5 sin presentarlo como ejecución nueva. `git diff --check`, UTF-8/LF y
comprobación de allowlist documental forman la validación de este cierre.
