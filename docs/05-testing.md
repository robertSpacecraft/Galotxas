# Testing — Galotxas

## Propósito

Este documento describe la estrategia de pruebas del proyecto Galotxas.

Su objetivo es garantizar que la evolución del sistema no comprometa el comportamiento funcional, la seguridad ni el contrato de la API.

---

# 1. Principios

- Las pruebas forman parte del desarrollo.
- Todo cambio relevante debe valorar la incorporación de tests.
- Las pruebas deben ser repetibles y aisladas.
- Nunca deben ejecutarse pruebas destructivas sobre la base de desarrollo.

---

# 2. Entornos

## Desarrollo

Utiliza la base MariaDB principal del proyecto.

No debe emplearse para ejecutar `RefreshDatabase` ni `migrate:fresh`.

## Pruebas

Las pruebas de integración usan MariaDB desechable y fixtures sintéticos
mediante Docker. El [procedimiento de aislamiento](13-docker-environment-isolation.md#recuperación-del-entorno-local)
delimita el runner ordinario, HIGH-1 y W2/P-2 o equivalente.

### Regresión backend completa por particiones

Decisión del usuario del 2026-12-20, tomada en G0.5a. La suite backend ya no
cabe en un único proceso PHPUnit con el límite oficial de 256 MB. Por eso la
regresión completa oficial se ejecuta por particiones y no cambian el runner,
el límite de memoria, el gate ni las comprobaciones del runtime
(`MonotonicDeadlineTest`).

- **Particiones base.** Las dos suites de `backend/phpunit.xml`:
  `--testsuite Unit` (`tests/Unit`) y `--testsuite Feature` (`tests/Feature`).
  Cada una se ejecuta con el runner ordinario y los criterios estrictos
  (`--without-tty --fail-on-warning --fail-on-empty-test-suite
  --fail-on-skipped`), y debe terminar con `result=0 cleanup=0 gate=0`. Una
  partición solo cuenta si termina así.
- **Cobertura obligatoria.** Cada regresión particionada demuestra que la
  unión de las clases ejecutadas coincide exactamente con los archivos
  `*Test.php` de `tests/Unit` y `tests/Feature`, sin omisiones ni duplicidades.
  Sirve la lista de clases `PASS`/`FAIL` de cada log comparada con `find`.
  `tests/TestCase.php` y `tests/Support/AncestorRaceTestCase.php` son clases
  abstractas, y `tests/Unit/Media/ResponsiveImageFixtures.php` es un trait, así
  que no contienen pruebas propias.
- **Particiones adicionales.** Si `Feature` sigue acercándose al límite, se
  admiten más particiones siempre que sean deterministas, es decir, rutas o
  listas de archivos fijas y ordenadas, nunca filtros por nombre. También hay
  que registrar las particiones exactas y verificar la cobertura completa con
  el mismo método. Hacerlo no exige cambiar la infraestructura de testing.
- **Evidencia que no vale.** Ninguna ejecución monoproceso que agote la
  memoria, ni ninguna ejecución con otro `memory_limit`, acredita la
  aceptación. Una ejecución así solo sirve como diagnóstico.
- **Deuda técnica no bloqueante.** Reducir la huella de memoria de la suite
  ([roadmap](06-roadmap.md#calidad)). En G0.5a, `Feature` alcanzó un pico de
  242,5 MB.

### Retiradas: estado de validación

**E6 integrada: VALIDATED desde el 2026-12-25**, con el
[alcance acreditado en G0.5f](#alcance-de-e6-validated). Las menciones
**NOT_VALIDATED** de esta tabla y de los registros anteriores describen el estado en
su fecha.

| Alcance | Resultado registrado | Límite |
| --- | --- | --- |
| [G0.1](#g01--protección-local-del-histórico-frente-a-borrados-de-participantes) y [G0.2a–b](#g02a--persistencia-e-integridad-de-retiradas) | Pruebas locales de protección, persistencia, preview/confirmación, idempotencia, integridad, rollback y carreras. | Resultados de los estados ejecutados. El motor sigue sin recorrido administrativo. |
| [G0.2c](#g02c--corrección-final-m2-y-observación-n1) | **2.585 pruebas / 23.012 aserciones PASS**, MariaDB aislada, exit 0. | No acredita automáticamente los cambios posteriores. |
| [Rankings](#g03-b1--elegibilidad-de-rankings-competitivos-tras-retirada), [Liga v1](#g03-b2a--cierre-fail-closed-de-liga-v1-y-vector-fijo-de-digest) y [clasificador](#g03-b2b--clasificador-interno-read-only-de-liga) | Validación focal histórica. Rankings: **190 / 1.795 PASS**. Clasificador y regresiones dirigidas: **149 / 1.670 PASS** al cierre inicial. | Liga v2 y activación quedan pendientes. |
| [Procedencia c2](#g03-b2c2--implementación-local-del-esquema-de-procedencia) y [revisiones c2b](#g03-b2c2b-stage-2--corrección-final-n-1) | Esquemas y writers verificados localmente. Stage 2 final: **3.399 / 27.832 PASS** en backend y cobertura frontend focal documentada. Bootstrap E2E c2/c2b PASS histórico. | El bootstrap terminó antes de seed y Playwright. La intermitencia de una carrera Stage 2 observada en otro intento sigue registrada. |
| [E6 D01–D06](39-competitive-history-deletion-guards.md#estado-por-operación) | Validación local previa de borrado directo y ancestral. C1.2-C-M1: **4.492 / 67.722 PASS** en suite completa, incluida la corrección de portadas compartidas. Regresión posterior de B1+H-1: **4.637 / 68.506 PASS**. | Esos resultados son anteriores a la integración de Copa y Liga. |
| [E6 D08–D10](39-competitive-history-deletion-guards.md#estado-por-operación) | **Copa B2 validada localmente.** Servicio, Blade, rollback, 234 carreras sobre MariaDB aislada y regresión dirigida. | Cerrada localmente. Las ejecuciones de D07 la repiten como regresión. |
| [E6 D07](39-competitive-history-deletion-guards.md#33-e6-d07--integración-del-generador-de-liga-y-dp-1) | **Liga validada localmente con DP-1.** Servicio, Blade, rollback, 89 casos concurrentes y regresión dirigida de **2.270 pruebas**. | E6 sigue **NOT_VALIDATED** hasta la aceptación integrada y la auditoría global. |
| [G0.3 B3–B5](#g03-b5--cierre-integrado-de-la-lógica-competitiva) | Liga v2, Copa v2 y recorrido integrado retirada de Liga → Liga v2 → Copa con renuncia y retirada. Última regresión completa en B4.3c: **5.393 / 107.553 PASS**. B5: **1 / 38 PASS** focal. | Nivel 1 sintético. E6 integrada **NOT_VALIDATED**. |
| [G0.4](#g04--incidencias-de-liga-retirada-administrativa-y-presentación) | Consolidado en `12f7937`. Validación selectiva y carreras del writer de incidencias: **12 / 840 PASS**. | Sin regresión completa propia. La cubre G0.5a. |
| [G0.5a](#g05a--validación-técnica-integral-local) | Atomicidad del writer, matriz E6 y regresión integral: **730 + 4.698 pruebas / 108.739 aserciones PASS** en dos particiones bajo el runtime oficial, frontend **836**, Playwright **5 / 5**. Regresión particionada [aceptada](#regresión-backend-completa-por-particiones) con cobertura verificada. | La suite no cabe en un único proceso de 256 MB; la huella de memoria queda como deuda no bloqueante. Nivel 1. E6 **NOT_VALIDATED** hasta la auditoría global y la aceptación con datos representativos. |
| [G0.5b-FINAL](#g05b-final--regresión-integral-definitiva) | **GO técnico local hacia G0.5c** en `4d6f048`. Backend **5.464 pruebas / 109.886 aserciones** en tres particiones exhaustivas. Vitest **848**, ESLint y build PASS, Playwright **10 / 10**. HIGH-1, W2/P-2 y diez vectores verificados. | Nivel 1 con datos sintéticos. E6 integrada **NOT_VALIDATED** hasta completar la aceptación con datos representativos y la validación por entorno. |
| [G0.5c.1](#g05c1--recuperación-verificada-del-backup-de-producción) | **Completado** el 2026-12-23. Dump y manifiesto de un snapshot de producción recuperados en local, con procedencia, tamaños y SHA-256 verificados. | Sin importación en MariaDB ni comprobación global del repositorio Restic. No acredita el nivel 2. E6 integrada **NOT_VALIDATED**. |
| [G0.5c.2b, ensayo](#g05c2b--preparación-y-ensayo-sintético-del-entorno-aislado) | Entorno aislado implementado y probado con datos sintéticos: **65 comprobaciones PASS**. | Ensayo previo a la restauración real. |
| [G0.5c.2](#g05c2--restauración-real-y-validación-del-estado-inicial) | **Completado** el 2026-12-23. Copia de producción restaurada y neutralizada; 49 tablas, 54 migraciones, 74 claves foráneas y 25 `CHECK` conformes; Liga y Copa oficiales en las nueve categorías. | Estado previo a las migraciones, sin aplicación. No acredita el nivel 2. E6 integrada **NOT_VALIDATED**. |
| [G0.5c.3a, ensayo](#g05c3a--preparación-y-ensayo-sintético-de-las-migraciones) | Diez migraciones pendientes aplicadas y validadas con datos sintéticos: **196 comprobaciones PASS** en cinco partes. | Ensayo previo a la migración real. |
| [G0.5c.3](#g05c3--migración-real-en-el-entorno-aislado) | **Completado** el 2026-12-23. Diez migraciones aplicadas a la copia real aislada; 49 tablas previas preservadas, 121 claves foráneas y 99 `CHECK` conformes, 18 digests v1 y diez rankings intactos. | Solo migración local, sin aceptación funcional ni ejecución remota. E6 integrada **NOT_VALIDATED**. |
| [G0.5c.4a, ensayo](#g05c4a--habilitación-de-la-aplicación-y-ensayo-sintético) | Laravel, Nginx y React en el entorno aislado, con datos sintéticos: **125 comprobaciones nuevas** y 200 previas PASS. | Sin habilitar sobre la copia real. G0.5c.4 abierto. E6 integrada **NOT_VALIDATED**. |
| [G0.5c.4b, real](#g05c4b--aplicación-real-aislada-y-convivencia-con-el-histórico) | Aplicación sobre la copia real y revisión visual del histórico por Roberto: **GO**. | Sin recorridos v2. |
| [G0.5c.4c](#g05c4c--aceptación-funcional-v2) | **GO** el 2026-12-24. Recorridos v2, guion HTTP y comparación final en la copia real, con las correcciones de presentación consolidadas. | Solo local. |
| [G0.5d.2](#g05d2--procedimiento-de-migración-remota) | Admisión, comando supervisado, interrupciones, redespliegue en mantenimiento y generador de staging, con datos sintéticos: **285 pruebas** focalizadas y ensayos **PASS**. | Solo local. Sin regresión integral. Pendientes en G0.5d.3 y G0.5d.4. |
| [G0.5d.3](#g05d3--compatibilidad-del-procedimiento-remoto) | MariaDB 11.4.12, metadata locks de c2b, permisos, backup y restauración con triggers, reanudación y código anterior: **330 pruebas** por parche y ensayo de 37 comprobaciones **PASS**. | Solo local. Sin regresión integral. |
| [G0.5d.4](#g05d4--validación-definitiva-y-candidato) | Regresión integral única en MariaDB 11.4.12: backend **5.549 pruebas y 110.574 aserciones**, frontend **850 pruebas**, ESLint y build **PASS**. | Nivel 1, con datos sintéticos. E6 integrada **NOT_VALIDATED**. |
| [G0.5e](#g05e--migración-y-aceptación-en-staging) | **GO de nivel 3** el 2026-12-25. Diez migraciones aplicadas en staging con el histórico conservado, recorridos manuales de Roberto, `deletions` **9/9** y `evidence` **18/18**. | Solo staging, con datos sintéticos. E6 integrada **NOT_VALIDATED** hasta producción. |
| [G0.5f, ranking](#g05f--estabilidad-del-ranking-de-campeonato) | Corrección focalizada del orden de acumulación: **273 pruebas, 2.913 aserciones PASS** en MariaDB 11.4.12. | Huella original recuperada en producción. |
| [G0.5f, cierre](#g05f--despliegue-y-cierre-en-producción) | **GO de nivel 4** el 2026-12-25. Diez migraciones en producción, 18 resultados oficiales y diez rankings idénticos, y smoke confirmado por Roberto. **E6 integrada VALIDATED.** | Producción solo se ha verificado en lectura. Las operaciones destructivas se acreditan en los niveles 1 a 3. |
| [G0.5c, cierre](#g05c--cierre) | **Completado.** Aceptación funcional local de nivel 2 acreditada. | No se extrapola a staging ni producción. E6 integrada **NOT_VALIDATED**. |

#### Niveles de validación de retiradas

Aprobados por el usuario el 2026-12-14. Cada nivel tiene su propia evidencia y
ninguno sustituye al anterior.

| Nivel | Datos | Alcance |
| --- | --- | --- |
| 1. PHPUnit y concurrencia | MariaDB desechable y datos sintéticos. Nunca datos reales. | Contratos de servicio, HTTP, rollback y carreras. |
| 2. Aceptación funcional local | Copia anonimizada de producción y escenarios sintéticos complementarios. | Recorridos administrativos y de jugador sobre relaciones reales. |
| 3. Aceptación de staging | Datos sintéticos persistentes, con histórico oficial v1 anterior a la migración y escenarios v2 creados por los recorridos reales. Sin datos de producción. | Migraciones, permisos, recorridos y rollback operativo. La compatibilidad con datos reales se acredita en el nivel 2. |
| 4. Producción | Despliegue controlado. | Tras los niveles anteriores y la auditoría global. |

Reglas de las copias de producción:

- La única excepción a la anonimización es la
  [aprobada para G0.5c](07-decisions.md#g05c--excepción-puntual-a-la-anonimización),
  limitada a un snapshot y a un entorno local.
- Preservan relaciones deportivas y evidencias relevantes sin exponer datos
  personales innecesarios. No se incorporan al repositorio.
- Correos y notificaciones dirigidos a usuarios reales quedan deshabilitados.
- Los menores procedentes de producción no participan en los recorridos
  manuales de autorización de identidad pública. Se conservan
  preferentemente sus registros anonimizados y relaciones deportivas, sin
  eliminaciones que alteren la representatividad de la competición.
- No se repiten flujos de autorización de representantes ni de conformidad de
  menores para mostrar nombres públicos. La regresión automatizada de
  privacidad existente se mantiene.

El nivel 3 está [acreditado](#g05e--migración-y-aceptación-en-staging) desde el
2026-12-25 y el nivel 4, [también](#g05f--despliegue-y-cierre-en-producción). Las migraciones c2 y c2b solo se admiten en
remoto mediante el [procedimiento supervisado](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate).

#### Primer caso de Copa

`CupProtectedMutationTest::test_pure_cup_builder_deletes_have_exact_physical_counts`
comprueba D09 en Copa pura, con recuentos físicos de 2 partidos y 1 ronda,
un commit y la conservación de la categoría y sus cuatro entradas. En la
ejecución definitiva del usuario el 14 de diciembre de 2026 pasó **1 prueba /
7 aserciones / 0 advertencias de PHPUnit**. La prueba duró 0,63 s y PHPUnit
0,99 s. Se verificó la identidad de Laravel y `ScheduleMutationFaultPdo` en
MariaDB 11.4.10 y se ejecutaron las migraciones c2 y c2b sobre el esquema
desechable. `COPA_FOCAL_EXIT=0`, `result=0 cleanup=0 gate=0` y ausencia de
recursos de testing verificada por el usuario. Las ejecuciones con
advertencia de Dotenv son antecedentes.

#### Validación no concurrente de Copa

Sobre la base comunicada `148567f`, el runner ordinario confirmó MariaDB
11.4.10 para Laravel y el PDO de Copa y ejecutó c2 y c2b. La salida se
capturó en un archivo privado con permisos 0600. Se aplicaron
`--without-tty --fail-on-warning --fail-on-empty-test-suite --fail-on-skipped`.

| Selección | Casos PASS |
| --- | ---: |
| `CupProtectedMutationTest`, `CupProtectedMutationHttpTest`, `GenerateCupServiceTest` | 30 + 25 + 42 |
| `ScheduleMutationResponseTest` | 51 |
| `ResultRevisionRegenerationFailureTest`, datasets de Copa | 7 |
| `CompetitionWithdrawalWritersTest` y `OfficialResultMutationGuardTest`, casos relacionados con Copa | 4 + 2 |
| **Total** | **161** |

Resultado final de **1.065 aserciones**, 0 errores, 0 advertencias de PHPUnit
y 0 omisiones. `result=0 cleanup=0 gate=0`, con inventario de recursos vacío
al cierre. MariaDB informó del uso de libaio tras fallar la inicialización de
io_uring. En el primer lote, 14 de 84 casos fallaron al comparar la identidad
de objetos de consultas independientes. Los snapshots ordenan las filas por
ID y comparan de forma estricta el valor y tipo de cada columna.

La [cobertura por operación y las carreras que faltan](39-competitive-history-deletion-guards.md#estado-por-operación)
delimitan este resultado. Los fallos inyectados acreditan el comportamiento
ante esas causas. Quedan por acreditar las esperas, fallos y órdenes de
transacciones concurrentes, W2/P-2 o equivalente y el cierre global de
HIGH-1, B2 y E6. Ese estado corresponde al lote no concurrente.

#### Validación concurrente de Copa

Base comunicada por el usuario `feature/withdrawals @ 6c2676c`. El caso
focal D08→D10 pasó **1 prueba / 68 aserciones** con MariaDB
11.4.10-MariaDB-ubu2404, Docker Engine 29.10.1 y el runner ordinario.
La salida contiene los recibos de PHPUnit y `result=0 cleanup=0 gate=0`.
Las tres conexiones tenían el mismo servidor y esquema. InnoDB vinculó
los IDs de ambas transacciones en READ COMMITTED a la fila esperada de
`championships` en PRIMARY, con el bloqueo X del primer participante y su
COMMIT previo a la relectura. D10 vio las semifinales recién creadas y
revirtió porque seguían sin validar. Los dos workers terminaron con exit 0.

El foco de pistas terminó con **2 pruebas / 167 aserciones**. En cada caso
se observaron dos esperas físicas. El primer generador esperó al titular
de la fila de `venues` y el segundo esperó en PRIMARY de
`category_entries`, sobre una entrada del primer campeonato. Se contrastó
cada espera con los ACK y el estado de ambos calendarios. D08 asignó cuatro
slots distintos. En D10 hubo un COMMIT y un rollback por capacidad, con un
solo partido en el slot reglamentario y ninguna alta parcial del perdedor.

| Selección concurrente | Casos PASS |
| --- | ---: |
| `CupProtectedMutationConcurrencyTest` | 105 |
| `AncestorDestructiveConcurrencyTest`, datasets de Copa | 56 |
| `AncestorGeneratorBoundaryConcurrencyTest`, límites y rutas de Copa | 34 |
| `CategoryDestructiveWriterConcurrencyTest`, servicio y desaparición Blade de Copa | 30 |
| `VenueOccupancyConcurrencyTest`, semifinales y finales | 2 |
| **Matriz** | **227 / 17.841 aserciones** |

El registro de eventos de PHPUnit 11.5.55 confirma **0 errores, 0
advertencias y 0 omisiones**. Se observaron **229 esperas** de InnoDB en
PRIMARY, 103 de campeonato, 122 de categoría, dos de pista y dos de entrada
de categoría. Los tres 1205 fueron físicos, con rollback de Copa y un solo
BEGIN. En las tres carreras naturales con slug, MariaDB eligió al escritor
de categoría como víctima del 1213. Se completó su reintento no destructivo.

El lote complementario de **3 pruebas / 207 aserciones** acreditó D08, D09 y
D10 como víctimas físicas del 1213. Se aumentó el peso de la transacción
del escritor de slug mediante actualizaciones de filas sintéticas de otro
campeonato. El ciclo se produjo con los servicios reales. El diagnóstico de
InnoDB contiene los IDs de ambos PDO y los locks de Category y Championship.
Cada raíz destructiva empezó una vez, terminó `rolled_back`, hizo cero
COMMIT y conservó el calendario previo. Matriz y complemento cerraron con
`result=0 cleanup=0 gate=0`.

La regresión dirigida terminó con **950 pruebas / 28.529 aserciones**.
Incluyó los recuentos restaurados de Copa, servicio y Blade, prerrequisitos
y adaptador B1, W2, ancestros, escritores y revisiones, retirada, Liga,
oficialización, ocupación y los consumidores del PDO instrumental.
PHPUnit 11.5.55 contabilizó cero errores, advertencias y omisiones.
El estado de salida fue `result=0 cleanup=0 gate=0`.

El lote final W2/C12 terminó con **36 pruebas / 505 aserciones** y
`result=0 cleanup=0 gate=0`, con cero errores, advertencias y omisiones.
Incluyó 32 regresiones de W2 tras trasladar sus plazos de espera a
`MonotonicDeadline` y cuatro carreras nuevas de D08/D10 con confirmación
de reprogramación en otro campeonato. En el orden Copa→confirmación se
observó la espera sobre Venue. En el inverso ocurrió sobre la entrada
bloqueada del partido reprogramado. D08 adaptó sus dos horarios al commit
que liberó la pista. D10 sólo ocupó la hora reglamentaria cuando la
confirmación había liberado la pista y revirtió sin altas en el otro orden.

Los originales, los comandos, los manifiestos SHA-256, los recibos y los
casos exactos de PHPUnit quedan en la custodia local privada
`tmp/galotxas-copa-concurrente.eKbMf7/`. La regresión de 950 casos y el
refuerzo W2 comparten 32 casos. Los focos anteriores repiten parte de
la matriz.

Los intentos previos quedan en la custodia privada con sus códigos de
salida. El primer lote detectó 36 fallos de aserción en 112 casos
(7.044 aserciones). La prueba esperaba el ID en un parámetro PDO aunque
algunas consultas lo incorporaban al SQL y comparaba objetos de fila
distintos. El lote técnico detectó dos fixtures de dobles con el tanteo de
individuales (36 casos, 2.232 aserciones). El primer lote completo detectó
diez expectativas de ausencia del modelo `GameMatch` cuando el writer
real falla al bloquear primero la ronda eliminada, y dos esperas que
ocurrían en `category_entries` antes de llegar a pistas (227 casos,
17.598 aserciones). El foco de ausencia y pistas pasó los once casos de
ausencia y falló los dos de pista (807 aserciones). Añadir entradas al
fixture aún dejaba la espera en el mismo sitio (dos casos, 34 aserciones).
El worker de ocupación aportó la prueba física de Venue y la corrección
de ausencia verifica el ID exacto de la ronda que intenta bloquear el
writer, rollback y ausencia de escrituras.

| Requisito de W2/P-2 (§31.6) | Control aplicado |
| --- | --- |
| Custodia y minimización (M-2/M-4) | Originales en directorios 0700 y archivos 0600 creados por intento. Workers y logs Laravel en tmpfs privado, logger Docker `none` y fixtures sintéticos. Se conservan SQL, respuestas y snapshots sólo en el original restringido. Los resúmenes verifican el formato y el cierre del intento antes de publicar recuentos. |
| Identidad y espera física | `CONNECTION_ID()`, esquema, cuenta, puerto, hostname y versión contrastados con el servidor admitido. Observer separado. `INNODB_LOCK_WAITS`, `INNODB_TRX` y `INNODB_LOCKS` vinculan requester, blocker, transacciones, aislamiento, tabla, índice, modos y clave. |
| Orden y durabilidad | Barrera posterior a SQL real y snapshot externo durante la espera. Se contrasta el envío de COMMIT o ROLLBACK con la consulta que se reanuda, los ACK del PDO y las filas visibles después. Los escenarios con `gmrs1` mantienen la comprobación exacta de precondiciones dentro del test. |
| Fallos físicos y plazos | Esperas con reloj monotónico en las carreras de Copa. Se distinguen errno físicos 1205/1213 de los errores inyectados. DP-5 conserva su prueba del índice real y de la causa original. Supervisión de Symfony Process y demás rutas históricas N1–N3 conservan su propio alcance. |
| Terminación e aislamiento | Exit de participantes, estado PDO/Laravel, callbacks y persistencia al finalizar. El gate registra por separado el resultado PHPUnit, cleanup y su propio resultado. El alcance HIGH-1 de estos ensayos está descrito en [aislamiento](13-docker-environment-isolation.md#aislamiento-y-custodia-de-las-carreras-de-copa). |

El equivalente se aplica a las ejecuciones consignadas aquí. La
cualificación histórica del gate y el cierre de E6 global tienen criterios
propios. **GO para cerrar Copa y comenzar D07.**

#### Validación de Liga D07

Base comunicada `feature/withdrawals @ 16256d9`, árbol con los cambios de
D07 sin commit. Runner ordinario con MariaDB 11.4.10 desechable y las opciones
`--without-tty --fail-on-warning --fail-on-empty-test-suite --fail-on-skipped`.
Cada intento guardó comando, salida y código en un directorio privado 0700
con archivos 0600 bajo `tmp/galotxas-liga-d07.ksTnZq/`, fuera de Git.
Todas las ejecuciones cerraron con `cleanup=0 gate=0` y sin advertencias,
omisiones ni pruebas vacías de PHPUnit.

| Selección | Resultado |
| --- | ---: |
| `GenerateLeagueScheduleServiceTest` (regresión previa del generador) | 34 / 198 |
| `LeagueProtectedMutationTest`: generación, regeneración, precedencias, DP-1, rollback e inserciones fallidas | 28 / 239 |
| `LeagueProtectedMutationHttpTest`: Blade, outcomes, 404 acreditado y autorización | 16 / 136 |
| DP-7: `ResultRevisionRegenerationFailureTest`, `VenueOccupancyConcurrencyTest` y retirada de Liga | 32 / 539 |
| Matriz concurrente D07 | 89 / 6.949 |
| Regresión dirigida, 56 clases | **2.270 / 69.958** |

La matriz suma 42 casos de `LeagueProtectedMutationConcurrencyTest`, 18 de
`AncestorGeneratorBoundaryConcurrencyTest`, 16 de
`AncestorDestructiveConcurrencyTest`, 8 de
`CategoryDestructiveWriterConcurrencyTest`, 3 de ocupación y 2 de retirada.
Las 76 carreras con evidencia del harness ancestral registraron tres
conexiones distintas con la misma identidad de servidor y 76 esperas InnoDB
en PRIMARY: 39 de Championship, 36 de Category y una de Venue. El
participante D07 estaba en READ COMMITTED en todas. Hubo dos 1213 físicos,
uno natural con víctima de slug y otro con D07 como víctima, y un 1205
físico de D07. D07 terminó `rolled_back` con un solo BEGIN y cero COMMIT.
El estado final coincidió con el último commit en cada carrera.

La regresión incluyó Liga, Copa D08–D10, ancestros D01–D06, retirada,
escritores, revisiones, oficialización, ocupación, adaptador Blade,
prerrequisitos y los consumidores del PDO instrumental. Terminó con
`result=0 cleanup=0 gate=0` en 594,6 s.

Tres intentos previos fallaron por expectativas de prueba, sin cambio de
contrato. Una fuente oficial de otro campeonato es integridad fail-closed, no
DENY (1 de 27). La rama D09 de revisiones mantiene el mensaje de Copa
(8 de 52). La instantánea inicial de la prueba de timeout se tomaba antes de
crear el jugador del escritor (1 de 42).

HIGH-1: los tres contenedores de desarrollo conservaron ID, arranque y
contador de reinicios. Al cierre no quedaban contenedores, redes ni
volúmenes de testing de Galotxas. **GO para consolidar D07.**

Los resultados sintéticos, de readiness y del smoke limitado del gate están
resumidos en [aislamiento](13-docker-environment-isolation.md#custodia-histórica-del-perfil-b2-del-host).
Los nombres de logs, manifests y herramientas en los apartados fechados
identifican registros de su momento. La retirada de originales auxiliares
limita la revisión retrospectiva al resumen documentado. Un nuevo resultado debe
vincularse al código, dependencias, destino y casos efectivamente ejecutados.


## DM-2 — Archivo administrativo de categorías

Validación local del 2026-12-15 mediante el runner ordinario
`backend/scripts/run-tests.sh` y MariaDB 11.4.10 desechable. El contrato de
aceptación sigue en el [documento 40](40-category-administrative-archive.md).
Las ejecuciones usaron `--without-tty --fail-on-warning --fail-on-empty-test-suite --fail-on-skipped`.
La regresión se limita a las superficies afectadas.

### Cobertura de aceptación

- **Lifecycle e integridad.** Archivo y reactivación, actor y motivo, huella
  caducada, repetición, proyección discordante, impedimentos simultáneos e
  inmutabilidad SQL de eventos y partidos liberados. Preservación exacta de
  manifests sintéticos, retiradas, resultados y snapshots de Liga y Copa. Las
  clasificaciones no oficializadas permanecen sin oficializar.
- **Ocupación y atomicidad.** Aplazamiento, fecha y pista previas, enlace de
  revisión con su evento, y nueva ocupación en otro campeonato. La
  reactivación conserva la evidencia aunque la pista esté reservada. Se
  inyectó un fallo después de cada escritura, incluido el segundo
  aplazamiento de un lote. Se comparó el estado completo anterior y posterior.
- **E6 y DP-1.** Borrados Blade y API de categoría, campeonato y temporada
  rechazan la historia del archivo después de reactivar. D07 genera las
  hermanas sin tocar la evidencia excluida, rechaza referencias transversales
  discordantes y responde de forma controlada cuando todas están archivadas.
  A-M1 usa una retirada sintética coherente con genesis y observación
  `before_first_generation`, sin manifest. D07 devuelve `LEAGUE_PROVENANCE`,
  hace cero DML y conserva la instantánea completa.
- **Lectores y guardas.** Blade activo/histórico, Resources públicos y
  privados, workflows de jugador, calendario de participación y React.
  Se contrastaron la visibilidad efectiva, la clasificación y la identidad
  pública de un menor antes y después. Los recorridos de escritura sobre
  categorías archivadas quedan bloqueados en backend.
- **Concurrencia.** Workers existentes de las carreras ancestrales,
  instrumentación PDO y observador independiente. Matriz de archivo con
  reportes, correcciones administrativas, retirada, reprogramación, alta de
  entrada y sugerencia de inscripción. Ambos órdenes con D07, Copa
  D08–D10, borrado directo y ancestral y la operación inversa de archivo.
  La liberación y la adquisición administrativa prueban espera física sobre
  la misma pista en ambos órdenes. El primero que obtiene el lock decide con
  la ocupación que puede ver. Las capturas contrastan el índice de ocupación
  vigente y la relectura tras el COMMIT o el rollback anterior.

### Resultados locales

| Ejecución | PHPUnit / Vitest | Limpieza y gate |
| --- | --- | --- |
| Regresión dirigida de D01–D10, retirada, participantes, resultados y revisiones, oficialización, ocupación, rankings, Resources y privacidad | 2.161 de 2.163 casos, 58.390 aserciones. Se corrigieron la lista de campos del contrato público y la espera de pista de otro campeonato. | `result=1 cleanup=0 gate=0` |
| Repetición dirigida de las superficies afectadas, incluida la carrera de ocupación con los nuevos locks | 809 de 811 casos, 11.058 aserciones. Los dos fallos restantes fueron expectativas de fixture de Copa: el tercer puesto programado podía ser futuro. Se fijó la fecha y se verificó su aplazamiento aislado con los snapshots oficiales intactos. | `result=1 cleanup=0 gate=0` |
| Aceptación final de DM-2, D07/A-M1 y contrato de categoría | **107 pruebas y 3.122 aserciones**, 32,06 s. 22 casos funcionales, HTTP y rollback de DM-2, 32 carreras, 29 casos D07 y 24 de contrato de categoría. | **`result=0 cleanup=0 gate=0`** |
| React | **69 pruebas en 9 archivos**. ESLint dirigido PASS. | Sin E2E. |

Las 32 carreras de aceptación observaron esperas reales de InnoDB en
`PRIMARY`: 18 de Championship, 12 de Category y dos de Venue. Dos workers
y un observador con conexiones independientes identificaron cada bloqueo
y contrastaron estados antes, durante y después. Se verificaron 36 commits
y 28 rollbacks de participantes, incluidas las dos precedencias de pista:
archivo primero, la adquisición ve el horario liberado; adquisición primero,
encuentra la ocupación anterior y revierte antes de que el archivo libere.
Las raíces E6 estuvieron en READ COMMITTED. Cuatro participantes de los
writers existentes conservaron REPEATABLE READ.

La evidencia final de W2/P-2 equivalente está en un archivo privado 0600
(`galotxas-dm2-acceptance.XMqDqp`, SHA-256
`b8f2356f47445c4e1f065bc6a7f6b0bce845c2386bad7d5f810573bb44cd219c`).
Se usaron fixtures sintéticos, tmpfs del runner, identificación de conexiones,
plazos monotónicos y recibos de transacciones. El inventario independiente
de HIGH-1 confirmó los mismos ID, arranques y contadores de reinicio de los
tres contenedores de desarrollo. Al cierre quedaron cero contenedores, redes
y volúmenes de testing y E2E.

**PASS local de DM-2 y A-M1.** Gate H-1 cuenta con evidencia de implementación
y validación local. E6 global sigue pendiente de aceptación integrada y
auditoría. El despliegue y la recuperación remota del DDL conservan su propio
procedimiento. No se ejecutó la suite general ni E2E completo.

### Inventario del bloque

| Capa | Archivos |
| --- | --- |
| Persistencia | `backend/database/migrations/2026_12_15_000000_add_category_administrative_archive.php`, `Support/Migrations/CategoryArchiveMigration.php`. |
| Servicios y excepciones | `CategoryArchiveService`, `CategoryArchiveProjection`, `CategoryArchivedException`, `CompetitiveHistoryEvidenceReader`, `GenerateLeagueScheduleService`, `OfficialResultMutationGuard`, los dos servicios `Officialize*ResultService` y los dos `Reopen*ResultService`, `GameMatchResultRevisionWriter`, `CategoryEntryWithdrawalService`, `CategoryMutationService` y `ChampionshipRegistrationRequestService`. |
| HTTP | `Admin/CategoryArchiveController`, `Admin/CategoryController`, `Admin/CategoryOfficialResultController`, los controladores API `ChampionshipRegistrationController`, `MatchController`, `MyDashboardController`, `ConfirmCategoryArchiveRequest`, `ScheduleMutationResponse`, `AdminCategoryResource`, `CategoryPublicResource`, `ChampionshipPublicResource`, `ParticipantMatchResource`, `PublicMatchResource`, excepciones de `bootstrap/app.php` y rutas Blade de `routes/web.php`. |
| Blade | `admin/categories/` aporta `archive`, `_archive-history` y `_archived-match-row`, con cambios en `index`, `show`, `_official-results` y `official-results/show`. |
| React | `CategoryDetail`, `TournamentDetail`, `MatchDetails` y `MatchWorkflow`, con pruebas de `CategoryDetail`, `MatchDetails` y `MatchWorkflow`. |
| Pruebas backend | `CategoryArchiveTest`, `CategoryArchiveConcurrencyTest`, A-M1 en `LeagueProtectedMutationTest`, contrato en `AdminCategoryTest` y adaptaciones aditivas en `AncestorRaceState`, `AncestorRaceTestCase`, `AncestorRaceWorker` y `ScheduleMutationFaultPdo`. |
| Documentación | `CURRENT_STATE` y documentos 01, 02, 03, 05, 06, 07, 36, 38, 39 y 40. |


---

# 3. Tecnologías

Backend:
- PHPUnit
- Laravel Testing
- RefreshDatabase cuando proceda
- Docker

Frontend:
- Vitest
- React Testing Library
- `@testing-library/jest-dom`
- `@testing-library/user-event`
- jsdom
- Playwright con Chromium para el smoke E2E

---

# 4. Tipos de pruebas

## Unitarias

Verifican lógica aislada.

Ejemplos:
- algoritmos;
- utilidades;
- Services con dependencias simuladas.

## Integración

Comprueban la interacción entre:
- rutas;
- middleware;
- controllers;
- Services;
- modelos;
- base de datos.

## Funcionales

Validan flujos completos desde el punto de vista del usuario.

Incluyen tanto pruebas automáticas como verificaciones manuales.

## Fuente y páginas legales

`VERSIONED-LEGAL-PAGES-1` cubre el pipeline independiente de `legal/`, su
artefacto y el consumidor React. Las pruebas rechazan documentos fuera de la
allowlist, metadatos incompletos, slug duplicado, estado no válido, cuerpo o H1
ausentes, marcadores internos, datos con forma telefónica y salida no
sincronizada. También comprueban la exclusión de README, borradores y
Knowledge.

Vitest/RTL cubre repositorio fail-closed, tres rutas exactas, lazy loading,
metadatos, versión, fecha, navegación, footer, enlaces seguros, tablas y 404.
Playwright recorre los tres textos, Contacto desactivado, ausencia de banner y
recursos remotos y viewport de 320 px. `npm run build` ejecuta
`legal:check` antes de Vite y la validación construye en un directorio temporal
para no escribir `frontend/dist`.

Validación de 7D.2C1, 2026-08-06: 418 tests Vitest en 63 archivos, ESLint sin
salida, proyección legal de tres documentos sincronizada, build temporal de
214 módulos sin warnings y 47/47 escenarios Playwright. Knowledge conserva 40
documentos y cuatro colecciones, sus dos hashes no cambian y `EST-REF-001`
mantiene su hash histórico.

---

# 5. Prioridades

Alta prioridad:
- autenticación;
- autorización;
- usuarios activos;
- inscripción;
- área privada “Mi Panel”;
- resultados;
- rankings;
- Resources;
- contrato API.

Prioridad media:
- panel administrativo;
- filtros;
- búsquedas.

Prioridad baja:
- vistas simples sin lógica.

---

# 6. Flujo recomendado

1. Implementar.
2. Ejecutar tests afectados.
3. Ejecutar la suite completa cuando el cambio sea relevante.
4. Revisar `git diff --check`.
5. Actualizar documentación si cambia el comportamiento.

---

# 7. Comandos habituales

Suite backend desde la raíz:

`backend/scripts/run-tests.sh`

Suite backend dirigida:

`backend/scripts/run-tests.sh --filter=School`

Comprobación de sintaxis:

`php -l`

Comprobación de espacios y conflictos:

`git diff --check`

Auditoría frontend completa y de producción:

`cd frontend && npm audit`

`cd frontend && npm audit --omit=dev`

Validación y auditoría backend dentro del contenedor oficial:

`docker compose --project-name galotxas -f backend/docker/docker-compose.yml exec app composer validate --strict`

`docker compose --project-name galotxas -f backend/docker/docker-compose.yml exec app composer audit`

`docker compose --project-name galotxas -f backend/docker/docker-compose.yml exec app composer audit --no-dev`

Suite frontend no interactiva:

`cd frontend && npm run test:run`

Modo watch frontend:

`cd frontend && npm run test:watch`

Smoke E2E completo:

`cd frontend && npm run e2e`

Descarga inicial del runtime oficial de Playwright con Chromium:

`cd frontend && npm run e2e:install`

Chromium se ejecuta dentro de la imagen oficial de Playwright fijada a la misma versión que `@playwright/test`. Así el host WSL no necesita una instalación global del navegador ni librerías Linux adicionales.

La configuración de los scripts fija `/tmp` para Vitest porque WSL puede heredar `TMP` y `TEMP` de Windows; así los workers no dependen de directorios temporales externos al entorno Linux.

Los tests unitarios y de componentes frontend se ejecutan en jsdom y verifican funciones, renderizado e interacción aislada. No arrancan un navegador real ni recorren conjuntamente frontend, API y MariaDB. Esos recorridos los cubre la suite separada E2E-1.

## Entorno Playwright E2E

`npm run e2e` orquesta un entorno desechable e independiente:

- usa el proyecto Compose `galotxas-e2e` y el archivo `backend/docker/docker-compose.e2e.yml`;
- publica el backend en `127.0.0.1:8081` y levanta Vite dentro del runner en el puerto `5174` por defecto;
- crea exclusivamente la base MariaDB `galotxas_e2e` sobre `tmpfs`;
- ejecuta migraciones y el seeder explícito `E2ESmokeSeeder`;
- lanza una suite serial Chromium desde el runner oficial de Playwright contra frontend, API y MariaDB reales;
- desmonta contenedores, red y volúmenes al terminar, también cuando falla la suite.

Antes de levantar y antes de desmontar, el runner valida con `docker compose config` el nombre exacto del proyecto y archivo, `APP_ENV=e2e`, la base E2E, el almacenamiento `tmpfs` y la ausencia de referencias o nombres de desarrollo. La limpieza sólo se ejecuta a través de `safe-compose-down.sh`, que vuelve a comprobar esas condiciones y exige proyecto y archivo explícitos. Los tests backend aplican la misma defensa mediante el proyecto separado `galotxas-test` y `docker-compose.test.yml`.

Los puertos pueden cambiarse con `E2E_BACKEND_PORT` y `E2E_FRONTEND_PORT`. Playwright también admite `E2E_BASE_URL`, `E2E_BACKEND_URL` y `E2E_SKIP_WEBSERVER` para ejecuciones controladas contra un stack E2E ya levantado. Ninguna de estas variables debe apuntar a la base o al backend habitual de desarrollo.

El seeder aborta salvo que coincidan simultáneamente `APP_ENV=e2e` y `DB_DATABASE=galotxas_e2e`. No está registrado en `DatabaseSeeder`. Sus credenciales, válidas solo mientras vive el stack temporal, son:

- `admin.e2e@example.test`;
- `player1.e2e@example.test`;
- `player2.e2e@example.test`;
- contraseña común: `E2E-password-123!`.

La suite es serial de forma deliberada: representa un único smoke narrativo sobre dos partidos sembrados, primero valida un resultado coincidente, después provoca una discrepancia y finalmente la resuelve desde el panel Blade. El estado inicial siempre procede de una base temporal nueva y se destruye al finalizar; nunca depende de IDs manuales ni de datos de desarrollo.

E2E-1 cubre navegación pública y móvil, CTA principal, calendario público con jornadas y partidos, CMS, login real, bloques y acciones de Mi Panel, confirmación coincidente, discrepancia no editable, acceso real del administrador al panel Blade, revisión y resolución del conflicto, resultado validado actualizado y ranking histórico vivo. Dobles queda fuera del smoke porque dispone de cobertura Feature específica.

## DEPS-1 — Auditoría y actualización controlada

La auditoría inicial de npm detectó 11 vulnerabilidades: 6 altas, 4 moderadas y 1 baja. Cinco pertenecían al árbol de producción —4 altas y 1 moderada— y afectaban a Axios, React Router y dependencias transitivas. Composer detectó 20 advisories en 11 paquetes: 17 correspondían al árbol de producción y los 3 restantes a `symfony/yaml` en desarrollo. Los paquetes afectados eran Laravel Framework, Guzzle, PSR-7, CommonMark y componentes HTTP, routing, mail, MIME, IDN y YAML de Symfony.

Las actualizaciones directas compatibles fueron:

- Axios `1.13.6` → `1.18.1`;
- React Router DOM `7.13.1` → `7.18.1`;
- Vite `8.0.1` → `8.1.4`;
- Laravel Framework `12.54.1` → `12.63.0`.

Los gestores actualizaron también las dependencias transitivas vulnerables dentro de sus rangos compatibles: Babel, `brace-expansion`, `follow-redirects`, `form-data`, `js-yaml`, Picomatch, PostCSS, Guzzle, PSR-7, CommonMark, componentes Symfony 7.4 y polyfills. No se incorporaron nuevas dependencias funcionales ni se cambiaron versiones principales de la plataforma.

El resultado final es 0 vulnerabilidades tanto en `npm audit` como en `npm audit --omit=dev`, y 0 advisories en `composer audit`. La regresión posterior comprende ESLint, 35 tests Vitest, build Vite, 6 smokes Playwright y 167 tests Laravel con 1.082 aserciones sobre MariaDB aislada.

## Instantánea de validación tras QA-FIX-1

Las cifras siguientes son una instantánea verificada el 13 de julio de 2026, no un número fijo que deban conservar futuras ampliaciones de la suite:

- backend: 167 tests y 1.082 aserciones sobre MariaDB aislada;
- frontend: 9 archivos y 45 tests Vitest;
- E2E: 9 escenarios Playwright Chromium en `frontend/e2e/mvp-smoke.spec.js`;
- calidad frontend: ESLint y build Vite correctos;
- auditorías: 0 vulnerabilidades npm completas y de producción, y 0 advisories Composer.

QA-FIX-1 añadió 10 regresiones Vitest/RTL: cinco para carga, error, vacío, colección real y fallbacks del calendario; cuatro para semántica, apertura/cierre y sesión del navbar; y una para el enlace interactivo del Hero. El smoke existente creció con tres escenarios para CTA, calendario real y navegación móvil a 390 × 844. La revalidación dirigida y la regresión completa repitieron frontend, E2E, backend y auditorías antes de habilitar el paso a MVP-RC-1.

## Instantánea de validación tras RC-HARDEN-1

La instantánea verificada el 14 de julio de 2026 amplía la anterior sin modificar los contratos de API ni las reglas deportivas:

- backend: 168 tests y 1.088 aserciones sobre MariaDB aislada;
- frontend: 18 archivos y 65 tests Vitest;
- E2E: los mismos 9 escenarios Playwright Chromium, ampliados con comprobaciones de formularios accesibles, ruta real de torneos y navegación Blade móvil;
- calidad frontend: ESLint y build Vite correctos;
- artefactos E2E: una ejecución correcta elimina `test-results`, `playwright-report` y `blob-report`; una ejecución fallida o interrumpida los conserva para diagnóstico.

RC-HARDEN-1 añade regresiones para el formateo seguro de fechas ausentes o inválidas, asociaciones de etiquetas y control de teclado en registro y recuperación, jerarquía de encabezados, invalidación de sesión sin ruido duplicado, ruta única de torneos y control móvil accesible del panel. También impide volver a versionar metadatos `Zone.Identifier` sin eliminar el SVG real.

---

# 8. Pruebas manuales

Antes de cerrar funcionalidades importantes se recomienda ejecutar flujos completos de usuario y administración para validar la experiencia de uso.

Las pruebas manuales complementan, pero no sustituyen, las pruebas automáticas.

## Validación manual de auth/token frontend

Para cambios en la autenticación de React deben validarse al menos estos flujos:

- login correcto y almacenamiento de `token` y `user`;
- acceso a `/player` con sesión válida;
- logout correcto, incluyendo llamada a backend cuando existe token;
- acceso a `/player` tras logout, que debe redirigir a login;
- comportamiento con token ausente o inválido, limpiando `token` y `user`;
- consola del navegador sin errores relevantes.

Estas comprobaciones deben acompañarse de `npm run lint`, `npm run build` y `git diff --check` cuando el cambio afecte al frontend.

## Validación de la URL API del frontend

Cuando cambie la configuración del cliente HTTP deben comprobarse al menos estos escenarios:

- desarrollo sin `VITE_API_BASE_URL`: usa `http://localhost:8080/api/v1`;
- build de producción sin variable: usa `/api/v1` y no incorpora localhost como base efectiva;
- build con `VITE_API_BASE_URL` explícita: incorpora el valor configurado tras eliminar espacios exteriores;
- los interceptores de autenticación y la instancia Axios única se mantienen activos;
- `npm run lint`, `npm run build` y `git diff --check` finalizan correctamente.

## Validación manual de CMS público React

Para cambios en el renderizado público de páginas CMS deben validarse al menos estos flujos:

- carga correcta de `/contenidos` con el índice de páginas publicadas;
- carga correcta de `/contenidos/{slug}` para una página publicada;
- navegación desde el navbar hacia `/contenidos/prensa-media`, `/contenidos/nosotros`, `/contenidos/federaciones`, `/contenidos/academy` y `/contenidos`;
- exclusión en el índice de páginas borrador y páginas con `published_at` futuro;
- renderizado de bloques `heading`, `text`, `list`, `button` y `document_link` cuando existan;
- estado de carga;
- estado vacío del índice cuando no existan páginas publicadas;
- estado de página inexistente o no publicada;
- consola del navegador sin errores relevantes.

Estas comprobaciones deben acompañarse de `npm run lint`, `npm run build` y `git diff --check`.

## Validación manual de resultados de partidos React

Para cambios en `/matches/{id}` y el workflow de resultados deben validarse al menos estos flujos:

- carga del detalle público de partido sin sesión;
- acceso autenticado al workflow del participante;
- envío de resultado con mensaje de éxito o error backend visible;
- confirmación de resultado rival cuando exista `opposite_report`;
- visualización clara de partido validado;
- visualización clara de partido `under_review`;
- navegación desde Mi Panel o calendario hacia `/matches/{id}`;
- consola del navegador sin errores relevantes.

Estas comprobaciones deben acompañarse de `npm run lint`, `npm run build` y `git diff --check`.

---

# 9. Cobertura Feature actual

El backend dispone de cobertura automatizada Feature para componentes críticos del dominio:

## Panel Administrativo
- acceso seguro y protección de sesiones activas;
- contadores de solicitudes pendientes y aprobadas sin categoría en el dashboard;
- enlace desde el dashboard a la sección específica de solicitudes e inscripciones;
- ausencia de formularios operativos de aprobación o asignación en el dashboard;
- acceso administrativo y protección frente a usuarios no administradores en la nueva sección;
- visualización de solicitudes pendientes y aprobadas sin categoría en sus bloques correspondientes;
- exclusión de solicitudes rechazadas y aprobadas ya asignadas;
- aprobación y rechazo desde la sección reutilizando las rutas existentes;
- formulario de asignación rápida con las categorías del campeonato correspondiente;
- preselección de la categoría sugerida cuando pertenece al campeonato;
- asignación desde la sección reutilizando `CategoryRegistrationController@store`;
- desaparición de la solicitud del bloque pendiente tras crear `CategoryRegistration`;
- rechazo de asignaciones a categorías de otro campeonato;
- ausencia del formulario cuando el campeonato no tiene categorías disponibles;

## Competición
- regresión de finales de copa: semifinales validadas con GameMatch.status casteado a enum generan final y tercer puesto;
- protección frente a generación de finales con semifinales no validadas;
- regeneración de finales de copa sin duplicados;
- cobertura de generación normal de semifinales de copa.

### CUP-FLOW-1 — Flujo completo de Copa

La caracterización previa a cualquier corrección demostró que los tres caminos
de resultados de Copa ya compartían persistencia con Liga:

- validación directa desde el formulario de Categoría;
- reportes coincidentes entre participantes;
- reportes discrepantes y resolución administrativa.

La única incoherencia reproducida era el descarte silencioso de tanteos enviados
con `status=scheduled`; la regresión exige ahora error de validación para Copa y
Liga. La cobertura del bloque incluye además:

- ausencia o número distinto de dos semifinales, estados no validados y empate;
- fases `cup` y stages `semifinal`, `final` y `third_place`;
- top 4 y cruces 1.º-4.º / 2.º-3.º;
- emparejamientos de ganadores y perdedores, fechas inicialmente ausentes,
  programación manual posterior e idempotencia;
- API ordenada, sin N+1 mediante relaciones precargadas, tanteos oficiales,
  `winner_entry` allowlisted y ausencia de trazabilidad privada;
- contrato frontend cerrado ante stages desconocidos, estados pendientes,
  cuadro semántico, ganador oficial, accesibilidad y 320 px;
- E2E aislado Liga → semifinal coincidente → semifinal conflictiva → resolución
  Blade → Final/3.º-4.º → campeón, con cleanup.

La regresión de rankings conserva por separado categoría limitada a Liga y
agregados de campeonato, temporada e histórico con todas las rondas validadas,
incluida Copa.

Validación local final de CUP-FLOW-1, 2026-08-22:

- backend dirigido de workflow, generación, API y rankings: 26 tests y 211
  aserciones;
- backend completo sobre MariaDB aislada: 554 tests y 4.259 aserciones;
- frontend dirigido de contrato, cuadro y composición: 18 tests en 3 archivos;
- frontend completo: 644 tests en 91 archivos;
- E2E dirigido de Copa, smoke MVP y patrocinadores: 21 escenarios Chromium;
- E2E completo: 68 escenarios Chromium en 3,1 minutos;
- Composer estricto, Pint dirigido, `php -l`, ESLint, Legal, Knowledge, SEO,
  build Vite e imagen Docker de producción: correctos.

El primer E2E completo detectó que el fixture de Copa reutilizaba dos jugadores
del smoke narrativo y alteraba su contador de acciones pendientes. Las cuatro
identidades quedaron aisladas en el seeder E2E; la repetición dirigida y la
suite completa posterior finalizaron sin fallos. Los recursos temporales se
eliminaron al terminar.

### CUP-PUBLIC-VIEW-1 — Vista dedicada y alcance de rankings

El refinamiento posterior separa la presentación sin cambiar el endpoint de
schedule ni las reglas deportivas:

- navegación de categoría en orden Resumen, Clasificación, Calendario y
  resultados, Copa, con un único `aria-current="page"`;
- helper, ruta diferida y montaje de `/categories/{id}/cup`;
- loading, error/retry, vacío, semifinales parciales o completas,
  Final/3.º-4.º y campeón oficial en `CupPage`;
- selección exacta por `type`, `phase` y `stage`, sin inferencias por nombre u
  orden para datos legados ambiguos;
- regresión de Schedule limitada a rondas `type=league`, conservando contexto,
  `MatchCard` y estados remotos;
- categoría y Mi Panel congelados sobre Liga; campeonato, temporada e
  histórico incluyen Copa validada con los puntos y multiplicador comunes,
  sin bonus por fase o título;
- E2E Liga → Copa por teclado, navegación activa, cuadro completo, enlace al
  detalle de partido y reflow a 320 px con cleanup.

Validación local final de CUP-PUBLIC-VIEW-1, 2026-08-23:

- ranking backend dirigido: 15 tests y 178 aserciones;
- backend completo sobre MariaDB aislada: 557 tests y 4.314 aserciones;
- frontend dirigido de ruta, navegación, CupPage, Schedule, cuadro y SEO: 128
  tests en 9 archivos;
- frontend completo: 659 tests en 93 archivos;
- E2E dirigido de Copa: 1 escenario Chromium;
- E2E completo: 68 escenarios Chromium en 3,1 minutos;
- Composer estricto, Pint dirigido, `php -l`, ESLint, Legal, Knowledge, SEO,
  build Vite y `git diff --check`: correctos.

La aceptación manual en staging permanece pendiente.

## Rankings deterministas

RANK-1 incorpora cobertura Feature para:

- cálculo básico de puntos, estadísticas y posiciones;
- enfrentamiento directo cuando exactamente dos entradas empatan a puntos;
- empate triple con ciclo A vence a B, B vence a C y C vence a A;
- omisión del enfrentamiento directo por parejas en grupos de tres o más;
- igualdad total resuelta de forma reproducible mediante `entry_id`;
- participantes aprobados sin partidos y estadísticas a cero;
- equipos de dobles identificados y ordenados correctamente;
- `win_rate` histórico en escala `0–100`, incluido el caso 1/2 = `50`;
- coherencia entre categoría, campeonato y temporada;
- conservación del contrato privado de Mi Panel.

RANK-POINTS-FIX-1 amplía esa cobertura con:

- resolvedor unitario único para los casos individuales `10-7`, `10-8`, `10-9`, los equivalentes de dobles `12-7`, `12-8`, `12-11` y todos sus resultados simétricos como visitante;
- invariancia de tres puntos base totales y rechazo explícito de `8-8`;
- aplicación exacta de `3-0` y `2-1` en categoría, campeonato, temporada, histórico y Mi Panel;
- cálculo de `raw_points`, `weighted_points`, puntos ponderados por partido y posiciones sin alterar multiplicadores ni desempates;
- reparto de dobles `12-8` por roles: ganador `0,50/1,50`, perdedor `0,25/0,75`, con multiplicador de nivel aplicado después;
- conservación deliberada de categoría limitada a liga frente a agregados que incluyen todas las rondas validadas;
- resolución administrativa de un `10-8` con efecto `2-1` en la clasificación;
- cambio de orden comprobado antes de generar semifinales y siembra posterior `1.º-4.º` y `2.º-3.º`;
- ausencia de una segunda fórmula productiva y eliminación de `StandingsCalculatorService`, que no tenía consumidores.

La validación final de RANK-POINTS-FIX-1 completa 437 tests backend y 3.485 aserciones sobre MariaDB aislado. El E2E oficial completa 63 escenarios Chromium en 2,7 minutos, incluido el resultado validado y su reflejo posterior en rankings. Pint, `php -l` y `git diff --check` no encuentran incidencias.

`formatPercentage` dispone de cobertura unitaria para números, strings numéricos, límites `0–100` y valores ausentes, infinitos o fuera de rango.

## Workflow seguro de resultados
- mantenimiento del contrato público anónimo sin trazabilidad interna;
- respuesta limitada y sin datos privados para usuarios autenticados sin perfil de jugador;
- respuesta limitada y sin reportes para jugadores ajenos al partido;
- contrato específico de participante con reportes mínimos sin emails ni identificadores internos;
- envío de resultado permitido únicamente a participantes;
- confirmación de resultado permitida únicamente al participante rival;
- respuestas seguras de `submit-result` y `confirm-result`;
- comportamiento de dobles cuando la pareja ya ha enviado el reporte del lado.

## MATCH-2 — Flujo integral de resultados

La cobertura Feature del workflow incluye:

- primer envío desde cualquiera de los lados y transición `scheduled` → `submitted`;
- validación de tipos, valores negativos, empates, objetivo de 10 en individuales y 12 en dobles, y límite del comentario;
- rechazo de usuarios sin jugador, jugadores ajenos, mismo lado, compañero que ya reportó y reenvío del propio jugador;
- inmutabilidad del primer reporte y ausencia de sobrescritura;
- confirmación coincidente con validación de ambos reportes, tanteo oficial, ganador y responsables;
- segundo reporte discrepante con ambos reportes `conflict`, partido `under_review` y ausencia de tanteo oficial;
- bloqueo de nuevos reportes y confirmaciones en estados cerrados;
- resolución administrativa del conflicto, conservación íntegra de la trazabilidad y efecto posterior en rankings;
- protección de la resolución frente a usuarios no administradores;
- flujo de dobles con cualquiera de los miembros, representación única del lado y ganador de equipo;
- reversión transaccional del segundo reporte y de todos los cambios de estado si falla la resolución del resultado;
- regresión de los Resources seguros para anónimos, usuarios ajenos y participantes.

Las pruebas de integración se ejecutan exclusivamente sobre la instancia MariaDB aislada del proyecto `galotxas-test`.

## ADMIN-CONFLICT-1 — Resolución Blade de conflictos

`AdminMatchConflictResolutionTest` cubre además:

- listado vacío y listado limitado a partidos `under_review`;
- contexto competitivo, participantes, fecha, pista y ambos reportes en listado y detalle;
- ausencia de correos electrónicos en las vistas;
- autorización de administrador activo y rechazo de usuarios normales o administradores inactivos;
- resolución válida de individuales y dobles reutilizando las reglas deportivas del backend;
- conservación exacta de tanteos, comentarios, autores y estado `conflict` de los reportes;
- registro de `validated_by`, cálculo de ganador y efecto posterior en rankings;
- rechazo sin cambios de negativos, empates, objetivos inválidos, estados no revisables y segundos intentos;
- rollback completo ante un fallo de persistencia provocado después de actualizar el partido dentro de la transacción.

`AdminDashboardTest` verifica el contador y el acceso a la sección desde el dashboard. El smoke Playwright valida el recorrido real desde la discrepancia comunicada por los jugadores hasta su resolución administrativa y la publicación del resultado validado del partido; no crea historia oficial de categoría.

## Área Privada "Mi Panel"
- datos del usuario autenticado;
- consulta, creación y actualización del perfil de jugador;
- solicitudes de inscripción propias;
- partidos propios;
- calendario;
- rankings;
- comportamiento de usuarios sin perfil de jugador;
- rechazo de acceso no autenticado.

## PROFILE-SELF-SERVICE-1 — Perfil editable e integridad (CLOSED / PASS)

La cobertura focal sobre MariaDB verifica la unicidad nullable de apodos, la
collation real y las colisiones tras normalizar, el fallo cerrado de la
migración sin reparar datos y la traducción controlada de carreras de apodo y
licencia. Incluye create/update administrativo y propio, múltiples `NULL`, NFC,
espacios, factory/seeder y estabilidad del `slug` tras su creación.

La matriz DOB cubre `NULL` a adulto o menor, adulto a adulto, rechazo de adulto
a menor, cualquier cambio de menor conocido, borrado de una fecha conocida y
el bypass menor → `NULL` → adulto. También cubre bloqueos con autorizaciones
pendientes o aprobadas, edición de campos no identitarios, ausencia de
acoplamiento a DNI, evaluación pública fail-closed y conservación de snapshots
oficiales ya persistidos.

Las pruebas de declaraciones exigen ausencia, `false`, versión incorrecta y
reutilización de evidencia reconocida. Toda creación propia de Player exige DOB,
confirmación y aviso vigente; admite fechas adultas o menores, mantiene la
identidad menor cerrada y usa nivel `1` cuando el nivel opcional se omite. El
PATCH conserva la confirmación condicional sólo ante fecha aportada o realmente
cambiada, incluidas las filas heredadas con DOB nulo. También se verifican el
esquema mínimo allowlisted y la ausencia de filas históricas fabricadas. Los
seis estados del diagnóstico propio se comprueban sin filtrar datos de
autorización o representante.

Vitest/RTL cubre registro, aviso versionado, editor prefill, cuatro controles
permitidos, helper de apodo, Guardar/Cancelar, restauración y foco, doble envío,
errores `422` de apodo/licencia/DOB sin perder valores, declaraciones
condicionales, refresco de `AuthContext` y presentación del diagnóstico. La
regresión del editor elimina realmente los errores corregidos, no muestra un
resumen al editar un formulario limpio y conserva sólo los mensajes genuinos
restantes, sin filas vacías. Registro y creación posterior desde Mi Panel
presentan DOB obligatorio, confirmación específica y nivel opcional sin
fabricarlo en el payload. El cierre canónico acredita revisión humana completada, aceptación de staging
completada, despliegue productivo y aplicación de migraciones productivas
requeridas.

## PANEL-1 — Acciones pendientes de partidos

La cobertura Feature verifica:

- autenticación obligatoria y colección vacía segura para usuarios sin perfil;
- colección vacía para jugadores sin partidos pendientes;
- `submit_result` para partidos `scheduled` sin reportes;
- `confirm_result` únicamente para el lado rival de un reporte existente;
- ausencia de segunda acción para el jugador o compañero cuyo lado ya reportó;
- exclusión de partidos `validated`, `cancelled` y `postponed`;
- inclusión de `under_review` exclusivamente como aviso informativo;
- representación compartida del lado en dobles, sin duplicados y con confirmación solo para la pareja rival;
- aislamiento frente a terceros ajenos al partido;
- ausencia de emails, reportes, comentarios, responsables e identificadores de trazabilidad en el contrato.

En frontend, `PendingMatchActions` dispone de pruebas de loading, error, empty y content, incluidos los tres tipos de acción y sus enlaces al workflow.

## FE-TEST-1 — Base de pruebas frontend

FE-TEST-1 incorpora seis suites colocadas junto al código cubierto:

- `formatPercentage`: contrato de formato y rechazo de valores inválidos;
- `PendingMatchActions`: estados remotos, contador, participantes, fecha, enlaces y aviso no editable `under_review`;
- `MatchWorkflow`: carga, error, permisos, estados cerrados, envío numérico, validación local, confirmación y comentario opcional;
- `CmsPage`: carga, error, 404, contenido válido y omisión de bloques desconocidos;
- `Schedule`: carga, error, vacío, colección de jornadas, partidos, enlaces y fallbacks;
- `Navbar`: enlaces públicos, estado accesible del menú, cierre y variantes de sesión;
- `Hero`: destino e interacción del CTA de torneos;
- `authSession`: lectura y limpieza de almacenamiento y evento de sesión invalidada;
- `resolveApiBaseUrl`: URL configurada y fallbacks de desarrollo y producción.

RC-HARDEN-1 amplía esta base con pruebas de `formatDate`, detalle de torneo sin fechas válidas, formularios de registro y recuperación, encabezados únicos en autenticación y partido, coordinación de `AuthContext` ante respuestas 401/500 y resolución de la ruta pública `/torneos`. El test Feature del dashboard verifica además el contrato accesible del control móvil de Blade.

La utilidad `renderWithProviders` ofrece únicamente `MemoryRouter`, rutas de prueba y `AuthContext` opcional. Los tests priorizan roles y nombres accesibles; las comprobaciones dirigidas de Navbar verifican además la clase visual activa y el estado abierto, sin snapshots masivos ni peticiones reales.

Limitaciones deliberadas:

- no existe cobertura global ni se fija un porcentaje objetivo;
- no se prueban estilos pixel a pixel;
- no se inicia Laravel ni MariaDB desde Vitest;
- Vitest no sustituye los tests Feature ni el smoke E2E;
- el navegador real se cubre en una suite Playwright separada.

## E2E-1 — Smoke del MVP

La suite ampliada a 15 escenarios cubre:

- navegación pública progresiva en escritorio, landing dinámica de Competición e índice/detalle CMS;
- CTA del Hero hacia el listado real de torneos;
- recorrido Inicio → Competición → Campeonato → Categoría → Clasificación → Calendario → Partido, con dos jornadas y retorno contextual;
- menú público móvil, cierre al navegar y con Escape, foco recuperado y enlaces cerrados no visibles;
- estado activo de Competición en `/competicion`, `/torneos` y `/rankings`;
- sistema común de `/competicion` con jerarquía pública real de temporada y campeonato, headings `h1`–`h4`, enlace al detalle, título y descripción por ruta, tarjetas legibles, foco visible, Tab y Enter;
- matriz responsive a 320, 375, 768, 1024, 1280 y 1440 px sobre Navbar y toda la rama deportiva, más foco y zoom, sin overflow documental ni solapamientos;
- fallback 404 React y recuperación hacia Inicio;
- login real y acciones pendientes de Mi Panel;
- envío y confirmación coincidente de un resultado;
- discrepancia visible y bloqueada para los jugadores;
- resolución del conflicto desde el panel Blade;
- resultado oficial y ranking histórico sin porcentaje incorrecto ni `NaN`.

Las comprobaciones incorporadas por RC-HARDEN-1 reutilizan esta suite y verifican también la expansión del perfil de jugador, las etiquetas del formulario de recuperación, el listado real de `/torneos` y el estado accesible del control móvil del panel. El script de ejecución conserva los artefactos de Playwright cuando el resultado no es correcto y los limpia tras un cierre satisfactorio.

Limitaciones deliberadas del smoke:

- sólo Chromium; la matriz de tamaños no sustituye pruebas multibrowser ni una revisión visual completa;
- ejecución serial sobre un único relato y datos sembrados;
- no cubre dobles, porque ese flujo permanece en tests Feature;
- no valida apariencia pixel a pixel, accesibilidad completa ni todos los formularios administrativos;
- no sustituye la QA funcional, visual y responsive de QA-MVP-1.

## PUBLIC-NAVIGATION-1 — Navegación pública funcional

La cobertura de Fase 3B valida:

- una configuración editorial única con exactamente Inicio y Competición, sin destinos futuros, deportivos secundarios ni CMS en el primer nivel;
- Navbar anónimo y autenticado con logo, cuenta nombrada y separada, saludo, Mi Panel y logout conservado;
- matcher exacto de Inicio y de toda la rama de Competición, una sola selección, clase visual y `aria-current="page"` o `location` según corresponda;
- apertura y cierre móvil, `aria-expanded`, `aria-controls`, selección, cambio de ruta, Escape y retorno de foco;
- landing `/competicion` con un `h1` y enlaces accesibles a `/torneos` y `/rankings`, sin datos simulados ni placeholders;
- wildcard 404 sin redirect, enlaces de recuperación y prioridad correcta de rutas dinámicas válidas;
- un único landmark `<main>` en Home y el índice CMS;
- regresión representativa de auth, `/player`, Torneos, Rankings, Nosotros y CMS;
- E2E real de navegación desktop/móvil, cuenta, estado activo, 404 y matriz responsive, además de los workflows previos.

Instantánea verificada de PUBLIC-NAVIGATION-1, 2026-07-19:

- frontend: 23 archivos y 105 tests Vitest;
- calidad: ESLint y build Vite correctos;
- E2E: 13 escenarios Playwright Chromium sobre el stack MariaDB temporal;
- responsive: 320, 375, 768, 1024, 1280 y 1440 px sin overflow horizontal ni solapamiento de los grupos del Navbar;
- artefactos: el cierre correcto desmonta el stack y elimina los informes Playwright.

Vitest comprueba estructura e interacción, pero no puede acreditar por sí solo que `display: none` retire enlaces del foco. El E2E móvil verifica que el menú cerrado no expone esos enlaces como visibles o alcanzables y que Escape devuelve el foco al botón.

## PUBLIC-LANDING-SYSTEM-1 — Sistema común de landings públicas

La cobertura de Fase 3C valida:

- contenedor `<article>` sin `<main>`, headings implícitos ni Layout paralelo;
- cabecera con un único `h1`, introducción asociada y acciones opcionales;
- secciones con `h2`, ID explícito estable, `aria-labelledby`, introducción opcional y contenido hijo;
- acciones, rejilla y tarjetas basadas en `Link`, sin controles anidados, con nombre accesible, Tab y activación mediante Enter;
- metadatos sin dependencias: actualización y restauración de `document.title`, una única meta description y `noindex` local reversible para 404;
- `/competicion` sobre componentes compartidos, sin llamadas API ni datos deportivos simulados, con los destinos y copy funcional de 3B preservados;
- 404 con identidad propia, acciones de recuperación y metadatos específicos, sin redirección;
- ausencia de rutas placeholder para Aprende a jugar, Escuela y Club y regresión de Navbar, router, rutas deportivas, cuenta y CMS;
- Playwright a 320, 375, 768, 1024, 1280 y 1440 px sin overflow, con tarjetas legibles y foco verificable por teclado.

En 3C no se creó un componente común para `loading`, error, vacío o reintento. Los consumidores tenían contratos heterogéneos y no existía una adopción segura en dos ubicaciones sin modificar comportamiento. Fase 4A conecta la landing con datos reales mediante estados específicos de Competición y mantiene aplazada la abstracción global.

Instantánea verificada de PUBLIC-LANDING-SYSTEM-1, 2026-07-19:

- frontend: 25 archivos y 118 tests Vitest;
- calidad: ESLint y build Vite correctos;
- E2E: 14 escenarios Playwright Chromium sobre el stack MariaDB temporal;
- responsive: landing y Navbar validados a 320, 375, 768, 1024, 1280 y 1440 px sin overflow horizontal;
- teclado: los destinos de Competición reciben foco visible mediante Tab y navegan con Enter;
- artefactos: el cierre correcto desmonta el stack y elimina los informes Playwright.

## COMPETITION-LANDING-DATA-1 — Landing dinámica de Competición

La cobertura de Fase 4A valida:

- servicio: una única llamada a `GET /seasons`, extracción del envelope `{ message, data }`, propagación del error y ausencia de peticiones alternativas;
- hook: loading inicial, éxito, vacío, error seguro, reintento real, ausencia de duplicados al rerenderizar y descarte de respuestas posteriores al desmontaje;
- composición: un solo `h1`, sección dinámica mediante `PublicLanding`, temporadas con `h3`, campeonatos con `h4`, IDs derivados de identificadores reales y destinos generales conservados;
- contrato deportivo: etiquetas comprensibles para estados y modalidad, fechas sólo cuando existen, recuento de categorías cuando está disponible y enlace `/torneos/{id}`;
- privacidad de presentación: ausencia de `is_public`, slugs, timestamps y otros campos técnicos; React no aplica filtrado editorial;
- estados específicos: loading anunciado, error anunciado con retry, vacío global y temporada visible sin campeonatos;
- nullables: fechas nulas, descripción nula, recuento de categorías ausente y colección de campeonatos nula no rompen el renderizado;
- regresión: `PublicLanding`, Navbar, router, 404, Torneos, Rankings, CMS, cuenta y Mi Panel conservan sus contratos;
- E2E real: temporada y campeonato de `E2ESmokeSeeder`, estado y fechas, enlace de detalle, ausencia de `is_public`, destinos secundarios, teclado y matriz responsive 320–1440 px.

Instantánea verificada de COMPETITION-LANDING-DATA-1, 2026-07-19:

- frontend: 28 archivos y 134 tests Vitest;
- calidad: ESLint y build Vite correctos;
- E2E: 14 escenarios Playwright Chromium sobre el stack MariaDB temporal;
- responsive: temporada, campeonato y destinos generales legibles a 320, 375, 768, 1024, 1280 y 1440 px sin overflow horizontal;
- teclado: el enlace contextual de campeonato recibe foco visible mediante Tab y navega al detalle con Enter;
- artefactos: el cierre correcto desmonta el stack, la red y los volúmenes temporales y elimina los informes Playwright.

## COMPETITION-RANKING-NAVIGATION-1 — Ranking y rutas contextuales

La cobertura de Fase 4B valida:

- servicio: una única llamada a `GET /rankings/all-time`, extracción del envelope `{ message, data }`, propagación del error y ausencia de fallbacks;
- hook: loading inicial, contenido, vacío, error seguro, retry específico, ausencia de duplicados al rerenderizar, descarte tras desmontaje y protección frente a una respuesta anterior que resuelva después del retry;
- preview: orden exacto de la respuesta, máximo de cinco filas, posición nula sin numeración inventada, puntos y categorías opcionales y ausencia de `player_id` en la interfaz;
- independencia: fallo del resumen de temporadas con ranking utilizable y fallo del ranking con temporadas utilizables; cada retry conserva una única petición al recurso correspondiente;
- navegación: enlace permanente a `/rankings`, detalle de campeonato y categoría con destinos reales de detalle, standings y schedule, y helpers defensivos ante identificadores ausentes;
- regresión: la tabla histórica completa presenta más de cinco filas y conserva su servicio; `App.jsx`, rutas, Navbar, Home, metadatos y contratos API permanecen intactos;
- E2E real: vacío histórico inicial del seeder sin resultados validados, preview real tras los workflows de validación, navegación al ranking completo y recorrido contextual de categoría hasta standings y schedule;
- responsive y accesibilidad: lista semántica, regiones y navegación etiquetadas, targets de al menos 44 px, foco visible y ausencia de overflow en la matriz 320–1440 px.

Instantánea verificada de COMPETITION-RANKING-NAVIGATION-1, 2026-07-19:

- frontend: 33 archivos y 151 tests Vitest;
- calidad: ESLint y build Vite correctos;
- E2E: 14 escenarios Playwright Chromium sobre el stack MariaDB temporal;
- backend: no modificado y sin suite backend necesaria para este bloque frontend;
- artefactos: el cierre correcto desmonta el stack, la red y los volúmenes temporales y elimina los informes Playwright.

## COMPETITION-UX-CLOSURE-1 — Cierre de la experiencia pública de Competición

La cobertura de Fase 4C valida:

- composición: acceso principal a Torneos antes de la jerarquía, ranking histórico como único enlace de la landing a `/rankings` y ausencia de acciones duplicadas en las tarjetas de campeonato;
- estados remotos: loading anunciado, error diferenciado del vacío y reintento acotado en Torneos, campeonato, categoría, clasificación, calendario y rankings; el fallo del ranking no oculta el campeonato y el fallo del contexto no borra una colección disponible;
- jerarquía: Temporada → Campeonato → Categoría visible, retornos deterministas y navegación común de resumen, clasificación y calendario con `aria-current`;
- dominio: enums traducidos con fallback neutral, fechas parciales sin separadores vacíos, valores ausentes seguros y posiciones de standings y rankings tomadas del backend sin renumeración React;
- estructura: el detalle de categoría ya no solicita ni duplica standings o schedule; las tablas conservan semántica y scroll horizontal acotado; el partido vuelve al calendario real;
- regresión: rutas, Navbar, Home, 404, CMS, cuenta, inscripciones, workflow de resultados y contratos API permanecen funcionales;
- E2E real: Inicio → Competición → Campeonato → Categoría → Clasificación → Calendario → Partido, ranking completo, vacío filtrado, foco visible, zoom y matriz 320–1440 px en toda la rama deportiva.

Instantánea verificada de COMPETITION-UX-CLOSURE-1, 2026-07-19:

- frontend: 36 archivos de test y 166 tests Vitest;
- calidad: ESLint y build Vite correctos;
- E2E: 15 escenarios Playwright Chromium sobre MariaDB temporal, todos correctos;
- backend: inspeccionado como fuente de contrato, no modificado y sin suite backend necesaria para este bloque frontend;
- artefactos: el cierre correcto desmontó contenedores y red temporal; `dist` e informes generados se eliminan antes de la entrega.

## KNOWLEDGE-COMPILER-1 — Contrato y compilador build-time

La cobertura de Fase 5A valida:

- descubrimiento de las cuatro colecciones aprobadas, exclusión explícita de AGENTS, README y metodología, orden previo al procesamiento e ignorado de archivos no Markdown;
- front matter escalar válido, campos obligatorios, delimitadores, duplicados, valores complejos, SemVer, fechas ISO reales, estados y slugs;
- ID único global, slug único por namespace, ruta lógica y orden únicos;
- rechazo de scripts, iframes, eventos HTML, esquemas peligrosos, imports/exports MDX, JSX, expresiones ejecutables, imágenes y traversal, sin confundir llaves descriptivas con código;
- enlaces relativos, anchors e IDs válidos, y errores explícitos para destinos rotos;
- igualdad byte a byte con distinto orden de creación, sin timestamp ni rutas absolutas;
- corpus real con 40 documentos, cuatro colecciones, IDs esperados y ausencia de los documentos excluidos;
- sincronía exacta entre el corpus y `frontend/src/generated/knowledge/knowledge.json`;
- creación del directorio de salida, escritura completa y conservación de una salida anterior cuando la validación falla.

Los 32 casos del compilador usan únicamente directorios temporales bajo el entorno del runner, no modifican el corpus real y limpian sus fixtures. `knowledge:check` y `knowledge:build` no requieren backend, MariaDB o red. La regresión completa de frontend confirma que el artefacto no se importa todavía en páginas y que el build Vite conserva su comportamiento.

Instantánea verificada de KNOWLEDGE-COMPILER-1, 2026-07-20:

- corpus: 40 documentos compilables y cuatro exclusiones explícitas;
- compilador: 32 tests Vitest dirigidos;
- frontend: 37 archivos de test y 198 tests Vitest;
- calidad: `knowledge:check`, `knowledge:build`, ESLint y build Vite correctos;
- determinismo: dos compilaciones consecutivas producen el mismo SHA-256;
- backend y E2E: no ejecutados porque no cambian aplicación pública, API o base de datos.

## KNOWLEDGE-PUBLICATION-READINESS-1 — Preparación editorial del corpus

La cobertura de Fase 5A.1 amplía el compilador para validar:

- un único H1 por documento, situado como primer heading y coincidente con `titulo`;
- secciones y subsecciones H2/H3 coherentes, rechazo de niveles fuera de H1–H6 y de saltos como H2 → H4;
- referencias `Vigente → Vigente` válidas y rechazo diagnosticado de `Vigente → Borrador` o destinos inexistentes;
- referencias desde un borrador hacia borradores o vigentes permitidas mientras el grafo canónico sea válido;
- corpus real con 40 documentos `Vigente`, cero borradores, los ocho Reglamentos aprobados, un H1 exacto por documento y la tabla de REG-006 preservada;
- validación en memoria sin escritura, regeneración segura, sincronía byte a byte y determinismo independiente del orden del filesystem.

Los diagnósticos de headings y referencias incluyen `sourcePath`, ID de origen y el heading o destino responsable. La normalización modifica sólo estado, fecha de revisión y marcadores de headings: no altera texto, títulos, IDs, slugs, versiones ni referencias.

Instantánea verificada de KNOWLEDGE-PUBLICATION-READINESS-1, 2026-07-20:

- corpus: 40 documentos vigentes, cuatro colecciones y cero referencias a contenido no publicable;
- compilador: 44 tests Vitest dirigidos;
- frontend: 37 archivos de test y 210 tests Vitest;
- calidad: `knowledge:check`, `knowledge:build`, ESLint y build Vite correctos;
- determinismo: dos compilaciones consecutivas producen el mismo SHA-256;
- backend y E2E: no ejecutados porque no cambian React público, API, base de datos ni navegación.

## KNOWLEDGE-PUBLIC-CONSUMER-1 — Proyección y consumo público seguro

La cobertura de Fase 5B valida:

- separación entre el artefacto canónico completo y `public-knowledge.json`, inclusión exclusiva de `Vigente`, omisión de colecciones vacías y fallo cuando no queda contenido público;
- ausencia total de ID, slug, título, cuerpo, ruta, estado o referencias de un borrador mediante fixtures temporales que no modifican el corpus real;
- bloqueo de referencias públicas hacia borradores o destinos inexistentes y resolución de referencias explícitas a rutas públicas, sin convertir menciones de ID no explícitas;
- parser build-time limitado para H2–H6, párrafos, negrita, énfasis, listas, tabla, separadores, UTF-8 y anchors deterministas, con exclusión del H1 canónico;
- rechazo de HTML, imágenes, blockquotes, código, listas anidadas, tablas inconsistentes, inline incompleto, URLs peligrosas y nesting ambiguo;
- determinismo de ambos JSON, sincronía byte a byte, escritura coordinada y rollback de las dos salidas si falla la segunda promoción;
- repositorio frontend de esquema v1, orden, grupos, resolución por ID/slug y ausencia de campos editoriales;
- renderer semántico sin HTML inyectado, rutas de landing, Manual y documentos, metadatos, referencias, tabla y 404 sin filtración;
- Navbar con Inicio, Competición y Aprende a jugar, `aria-current` en toda la rama, menú móvil, cuenta separada y regresión de rutas existentes;
- recorrido Playwright, teclado, foco, un H1, tabla localmente desplazable, zoom al 200 %, matriz responsive 320–1440 px y 404 para slug o grupo inválido.

Instantánea verificada de KNOWLEDGE-PUBLIC-CONSUMER-1, 2026-07-20:

- corpus público: 40 documentos, cuatro colecciones, 117 enlaces inline resueltos y una tabla en REG-006;
- compilador: 61 tests dirigidos entre contrato canónico y proyección pública;
- frontend: 42 archivos de test y 261 tests Vitest;
- E2E: 16 escenarios Playwright sobre stack temporal aislado, incluido el recorrido de Aprende a jugar;
- calidad: `knowledge:check`, doble `knowledge:build`, ESLint y build Vite correctos;
- artefactos: 199.120 bytes canónicos y 622.547 bytes públicos; ambos hashes permanecen estables entre regeneraciones consecutivas;
- bundle: 697,04 kB JavaScript (154,83 kB gzip) en la compilación de producción;
- backend: suite no ejecutada porque Fase 5B no modifica backend, API, base de datos o seeders.

## KNOWLEDGE-EXPERIENCE-CLOSURE-1 — Cierre de Aprende a jugar y el Manual

La cobertura de Fase 5C valida:

- repositorio: orden de colecciones y documentos, posición, anterior/siguiente, límites primero/medio/último, colección de un documento, ausencia de wrap o cruces y copias de arrays que no permiten mutar el estado interno;
- tabla de contenidos: exclusión de H1, inclusión de H2–H6 en orden, IDs compilados y colisiones preservados, caracteres valencianos, nombre accesible y criterio explícito de mostrar también un único heading y omitir cero headings;
- composición: contexto local Aprende → Manual → colección, un H1, metadata, contenido seguro, tabla REG-006 y navegación documental sin retornos duplicados;
- fragmentos: navegación SPA con foco solicitado desde el índice, carga directa y recarga sin cambiar metadatos ni volver a parsear contenido;
- lazy loading: sólo las tres páginas de Aprende se importan mediante `React.lazy`, el fallback `Suspense` usa `role=status` sin añadir `<main>`, H1 o 404 y ninguna ruta ajena importa el repositorio o el artefacto;
- regresión: Navbar conserva tres entradas y su estado activo, 404 conserva URL y `noindex`, rutas deportivas, cuenta, CMS, renderer, referencias, listas y tabla mantienen sus contratos;
- Playwright: estado diferido observable sin sleep, recorrido landing → Manual → documento, índice y deep link, recarga directa, vecinos primero/medio/último, referencias, tabla, responsive 320–1440 px, zoom 200 %, teclado y 404.

Instantánea verificada de KNOWLEDGE-EXPERIENCE-CLOSURE-1, 2026-07-21:

- frontend: 43 archivos y 271 tests Vitest;
- E2E: 16 escenarios Playwright Chromium sobre el stack temporal aislado;
- build anterior: un único JS inicial de 697.044 bytes y 153.194 bytes gzip medidos localmente, con aviso Vite por superar 500 kB;
- build 5C: JS inicial de 412.506 bytes y 121.161 bytes gzip; chunk compartido de Knowledge de 282.957 bytes y 32.083 bytes gzip, más entradas diferidas de 885, 1.308 y 5.358 bytes;
- privacidad del bundle: la frase de control «La cancha de Galotxas constituye el espacio donde se desarrolla el juego.» desaparece del JS referenciado por `dist/index.html` y aparece exclusivamente en el chunk diferido de Knowledge;
- calidad: `knowledge:check`, doble `knowledge:build`, suite Vitest, ESLint, build Vite y E2E correctos; el build final no emite el aviso de chunk superior a 500 kB;
- backend: no modificado y sin suite backend necesaria para este bloque frontend.

## Flujo de Inscripción y Administración (Fase 3 Core)
- prevención de inscripciones si el campeonato está cerrado;
- prevención de inscripciones duplicadas;
- creación exitosa de inscripciones en estado pendiente;
- rechazo de usuarios sin perfil de jugador al intentar inscribirse;
- acciones administrativas (aprobar/rechazar/devolver a pendiente);
- asignación de categoría exclusiva para jugadores con solicitudes aprobadas;
- prevención de asignaciones duplicadas a la misma categoría;
- protección de accesos administrativos frente a usuarios normales.

## CMS público
- listado público de páginas publicadas en `GET /api/v1/cms/pages`;
- publicación inmediata de páginas `published` con `published_at = null`;
- publicación de páginas con fecha pasada o igual al momento actual;
- exclusión de borradores y páginas futuras del listado público;
- aplicación del mismo criterio de fecha y estado al listado y al detalle por `slug`;
- ausencia de bloques y campos internos en el listado público;
- orden estable del listado por `published_at` descendente e `id` descendente;
- lectura pública de una página publicada por `slug`;
- respuesta `404` para páginas inexistentes;
- respuesta `404` para páginas en borrador;
- respuesta `404` para páginas publicadas con fecha futura;
- serialización de bloques ordenados;
- ocultación de campos internos del CMS en el Resource público.

## CMS administrativo
- acceso del administrador al listado de páginas CMS;
- creación de página CMS siempre como borrador y orientación del flujo desde el formulario;
- rechazo de peticiones manipuladas que intenten crear directamente una página publicada;
- edición de página CMS desde panel admin;
- rechazo de publicación de una página sin bloques y publicación válida cuando existe contenido;
- conservación de `published_at = null` como publicación inmediata;
- presentación diferenciada de Borrador, Programada y Publicada;
- explicación de `config('app.timezone')` en el formulario de edición;
- validación de unicidad de `slug`;
- conservación del propio `slug` durante edición;
- protección de acceso frente a usuarios no administradores.
- visualización de bloques CMS de una página;
- creación, edición y eliminación de bloques CMS con feedback visible o flash comprobado;
- eliminación normal del último bloque en borradores y de un bloque publicado cuando permanece otro;
- rechazo y conservación del último bloque de una página `published`;
- ordenación de bloques por `sort_order`;
- validación de tipo de bloque;
- validación de datos mínimos según tipo de bloque;
- protección frente a edición de bloques desde una página ajena;
- comprobación de que los bloques creados desde admin salen por el endpoint público.

## CMS-EDITORIAL-1 — Endurecimiento editorial

La Fase 2A añade regresiones dirigidas para:

- el flujo crear borrador → añadir bloques → publicar;
- la defensa backend frente a altas publicadas manipuladas;
- la invariancia que impide publicar páginas vacías;
- publicación inmediata con fecha nula y programación con fecha futura;
- estado derivado correcto en el índice y detalle Blade;
- zona horaria configurada comunicada en el formulario;
- protección del último bloque de páginas `published`, incluida la conservación de sus datos;
- feedback de creación, actualización, borrado y rechazo de bloques;
- pertenencia del bloque a la página también durante el borrado;
- igualdad de criterio entre listado y detalle públicos para borrador, fecha nula, pasada y futura;
- orden de bloques de una página pública válida;
- continuidad de las pruebas de sesión para administradores activos e inactivos.

Las fechas sensibles se fijan con Carbon y se restablecen en cada prueba. Toda la cobertura Feature usa factories y el MariaDB aislado de `galotxas-test`; no depende de datos locales.

## SEASON-ADMIN-1 — Integridad administrativa de temporadas

`AdminSeasonTest` cubre el contrato Blade de Temporadas:

- acceso al formulario para administradores activos y rechazo de usuarios normales o administradores inactivos;
- creación y persistencia explícita de nombre, estado, fecha de inicio y fecha de fin;
- conservación de la nulabilidad real de ambas fechas tanto en el alta como al limpiarlas durante la edición;
- obligatoriedad del nombre, pertenencia del estado a `SeasonStatus` y validación individual de las fechas;
- rechazo de una fecha de fin anterior al inicio sin persistir datos inválidos;
- selección correcta del enum casteado, incluida la regresión que impide mostrar `planned` para una temporada `active`;
- prioridad de `old()` sobre los valores persistidos después de un error de validación;
- actualización completa e inmutabilidad de los datos previos ante una actualización inválida;
- regresión de listado y borrado, y continuidad del envelope y los campos de `SeasonResource` en el endpoint público existente.

La suite dirigida se ejecuta junto con `AdminActiveSessionTest` sobre el MariaDB aislado de `galotxas-test`. Este bloque no modifica rutas, controladores o Resources de la API ni añade cobertura frontend o E2E.

## CHAMPIONSHIP-ADMIN-1 — Integridad administrativa de campeonatos

`AdminChampionshipTest` cubre el contrato Blade de Campeonatos:

- acceso de administradores activos y rechazo de usuarios normales, administradores inactivos y sesiones anónimas;
- opciones reales y recuperación de valores en alta y edición para temporada, tipo, estado del campeonato y estado de inscripciones;
- creación y actualización explícitas de todos los campos no multimedia, incluido el cambio a una temporada existente;
- nulabilidad y limpieza de descripción, fechas del campeonato y fechas de inscripción;
- obligatoriedad, longitudes, existencia de temporada, enums, formato de fechas y cronología independiente de cada intervalo;
- prioridad de `old()` sobre los valores persistidos tras un error de validación;
- inmutabilidad ante actualizaciones inválidas y regresión específica contra pérdidas silenciosas de datos;
- ausencia de entrada `image_path`, rechazo de datos manipulados en el alta y conservación del valor persistido en la edición;
- continuidad de listado, detalle, categorías, solicitudes de inscripción, relaciones y borrado existente;
- invariancia de campos, envelope y visibilidad por estado de los endpoints públicos actuales.

La suite dirigida se ejecuta sobre el MariaDB aislado de `galotxas-test` junto con `AdminActiveSessionTest`, las pruebas administrativas de solicitudes y categorías y `ChampionshipRegistrationTest`. No se añade cobertura frontend o E2E porque este bloque no modifica React ni la API pública.

## CATEGORY-ADMIN-1 — Integridad administrativa de categorías

`AdminCategoryTest` cubre el contrato Blade de Categorías:

- acceso de administradores activos y rechazo de usuarios normales, administradores inactivos y sesiones anónimas;
- creación anidada bajo un campeonato existente y rechazo por route model binding de campeonatos inexistentes;
- ausencia de selector o payload administrable para mover una categoría a otro campeonato;
- creación y actualización explícitas de nombre, descripción, nivel, género y estado;
- nulabilidad y limpieza de descripción y nivel;
- obligatoriedad y límites del nombre, límite de descripción, rango de nivel y pertenencia de género y estado a sus valores reales;
- recuperación correcta de valores y prioridad de `old()` tras un error de validación;
- inmutabilidad ante actualizaciones inválidas y regresión específica contra pérdidas silenciosas de descripción y estado;
- ausencia de entrada `image_path`, rechazo de datos manipulados en el alta y conservación del valor persistido en la edición;
- conservación de campeonato, inscripciones, participantes competitivos y rondas durante la actualización;
- continuidad de listado, detalle y borrado existentes;
- invariancia del contrato y la visibilidad pública actual de categorías, incluida la ausencia de descripción e imagen en `CategoryPublicResource`;
- continuidad de standings, schedule, partidos, inscripciones, generación de liga y copa y rankings relacionados.

La suite dirigida se ejecuta sobre el MariaDB aislado de `galotxas-test` junto con las pruebas de sesión administrativa, inscripciones, rankings, calendario, copa y contrato público de partidos. No se añade cobertura frontend o E2E porque este bloque no modifica React ni la API pública.

## COMPETITION-VISIBILITY-FOUNDATION-1 — Base administrativa de visibilidad

La Fase 2B.4A incorpora cobertura Feature para:

- columnas booleanas, default privado y casts de `is_public` en `Season`, `Championship` y `Category`;
- factories privadas por defecto y estados expresivos `publiclyVisible()` y `privatelyVisible()`;
- checkbox accesible, valor oculto, recuperación del valor persistido y prioridad de `old()` en los tres formularios;
- creación y actualización públicas o privadas de temporadas sin alterar su estado operativo;
- creación y actualización de campeonatos públicos únicamente bajo temporadas públicas;
- creación y actualización de categorías públicas únicamente bajo campeonatos y temporadas públicos;
- aceptación normal de registros privados bajo cualquier combinación de padres;
- rechazo de booleanos manipulados y mensajes comprensibles para las violaciones jerárquicas;
- ocultación de temporadas o campeonatos sin cascada sobre los flags de sus descendientes;
- conservación de todos los campos completados en 2B.1, 2B.2 y 2B.3, incluidas relaciones e imágenes no administrables;
- continuidad de permisos para administrador activo, inactivo, usuario normal y anónimo;
- regresión pública temporal: las consultas aún entregan registros privados, los Resources no incluyen `is_public` y permanecen intactos rutas, campos y envelopes.
- aislamiento histórico del CRUD API administrativo durante 2B.4A: sus respuestas no serializaban `is_public` y sus escrituras masivas no podían modificarlo antes de 2B.5.

La migración se valida mediante `migrate:fresh` sobre el MariaDB aislado. Su backfill se revisa explícitamente: primero crea las columnas con default `false`, después marca como públicos todos los registros preexistentes y conserva `false` como default para altas futuras. No se ejecuta contra desarrollo.

## COMPETITION-VISIBILITY-PUBLIC-1 — Aplicación pública de visibilidad

La Fase 2B.4B incorpora cobertura Feature para:

- scopes locales y métodos de instancia coincidentes para temporada, campeonato, categoría y partido, sin global scopes ni dependencia de estados operativos;
- filtrado de listados, detalles y relaciones anidadas, preservando campos, envelopes y ausencia de `is_public` en Resources;
- respuesta `404` en accesos directos a campeonatos, categorías, standings, schedules, rankings y partidos de ramas privadas;
- exclusión de resultados privados en rankings públicos de campeonato, temporada e histórico, conservando los cálculos internos completos;
- inicio de inscripciones únicamente en campeonatos públicos y conservación de solicitudes propias existentes;
- continuidad de partidos, calendario y rankings privados relacionados en Mi Panel, así como workflows de participantes;
- acceso administrativo a entidades privadas y aislamiento respecto a los scopes públicos;
- ocultación y restauración de padres sin modificar flags descendientes;
- factories privadas por defecto y seeders de desarrollo y E2E con jerarquías públicas explícitas.

La regresión incluye tests administrativos y públicos dirigidos, suite backend completa en MariaDB, tests unitarios de React, lint, build y batería E2E completa. Las pruebas frontend verifican el mismo contrato: el filtrado es responsabilidad del backend y no se reproduce en React.

## COMPETITION-ADMIN-API-1 — Endurecimiento de la API administrativa

La Fase 2B.5 incorpora cobertura Feature para los 15 endpoints CRUD de temporadas, campeonatos y categorías:

- rechazo de anónimos, usuarios normales y administradores inactivos, y acceso completo del administrador activo;
- Form Requests compartidos con Blade cuando las reglas coinciden y Request API específico para el padre requerido al crear una categoría por la ruta plana;
- whitelists y persistencia explícitas, sin `$request->all()`, con enums, booleanos, fechas nullable y cronología validados;
- altas y actualizaciones completas, limpieza de campos nullable y ausencia de mutación tras una petición inválida;
- gestión de `is_public` con jerarquía idéntica a Blade, sin scopes públicos ni cascada sobre flags descendientes;
- conservación de `image_path`, derivación de slugs e inmunidad frente a `id`, timestamps, campos desconocidos y relaciones manipuladas;
- asociación de categoría en creación e imposibilidad de trasladarla mediante el payload de actualización;
- contratos exactos de `AdminSeasonResource`, `AdminChampionshipResource` y `AdminCategoryResource`, envelopes y códigos HTTP;
- consulta administrativa de entidades privadas y regresión de filtros, `404`, campos y envelopes de la API pública.

Las rutas CRUD son planas, por lo que no existen desajustes de route model binding anidado que probar. La regresión se ejecuta sobre MariaDB aislado e incluye además los tests Blade de las fases 2B.1–2B.4, sesiones administrativas activas y contratos públicos relacionados.

## CMS público React
- consumo del endpoint `GET /api/v1/cms/pages` desde el cliente API existente;
- ruta pública `/contenidos`;
- consumo del endpoint `GET /api/v1/cms/pages/{slug}` desde el cliente API existente;
- ruta pública `/contenidos/:slug`;
- enlaces institucionales del navbar apuntando a rutas CMS;
- índice público con estados de carga, error, vacío y contenido;
- renderizado controlado de bloques sin HTML libre;
- estados de carga y no encontrado.

## CMS seeders
- creación no destructiva de páginas institucionales base;
- slugs institucionales `prensa-media`, `nosotros`, `federaciones`, `academy`, `documentos` y `federarse`;
- creación de bloques mínimos `heading` y `text` para páginas nuevas;
- preservación de páginas CMS existentes con el mismo slug.

## Pistas administrativas y seeder

VENUE-1 incorpora cobertura Feature para:

- listado, creación y edición de pistas por un administrador;
- denegación de acceso a usuarios no administradores;
- obligatoriedad y unicidad del nombre, conservación del nombre propio en edición y longitudes máximas;
- eliminación de una pista sin relaciones;
- bloqueo de eliminación de una pista utilizada por un partido;
- creación de `Pista 1` a `Pista 5` mediante `DefaultVenueSeeder`;
- idempotencia del seeder y preservación de datos existentes.

El modelo no dispone de `active`, por lo que no existe un scope de activas que probar en este bloque. Las pruebas se ejecutan sobre el MariaDB aislado de Docker, igual que el resto de pruebas Feature.

## Generación reproducible de liga

SCHEDULE-1 incorporó originalmente la cobertura Feature siguiente. Es evidencia
histórica del generador por categoría, no el contrato vigente: 5.7-F4 lo
sustituye por planificación global de campeonato (véase la sección 5.7-F).

- fallo sin pistas, mensaje administrativo accionable y ausencia de jornadas o partidos parciales;
- pistas con IDs no consecutivos y nombres personalizados;
- selección de todas las pistas existentes en orden determinista por ID;
- reutilización segura de una única pista solo en fechas u horas distintas;
- fallo atómico cuando una jornada supera los siete huecos por pista;
- mantenimiento del round-robin y los descansos en individuales impares;
- mantenimiento del round-robin de dobles, incluido el nivel 1;
- protección frente a regeneración duplicada;
- regresión de copa y finales mediante la suite competitiva existente.

La cobertura original de SCHEDULE-1 validaba colisiones dentro de cada categoría
generada; la coordinación entre categorías quedó fuera de aquel bloque y está
implementada en 5.7-F.


# 10. Pruebas de gobernanza y publicación

## Cobertura actual

La base CMS dispone de pruebas Feature para administración de páginas y bloques, autorización administrativa, unicidad de `slug`, creación obligatoria en borrador, contenido mínimo publicable, publicación inmediata, programación, protección del último bloque, feedback, exclusión de borradores y fechas futuras, acceso público por `slug` y Resources. React dispone de pruebas para los estados y el renderizado controlado de páginas CMS, y el smoke E2E recorre el índice y el detalle bajo `/contenidos`.

Esta cobertura confirma el módulo básico actual. No demuestra todavía que las futuras áreas de Club, Escuela, noticias, archivos o formularios estén implementadas ni que sus requisitos específicos estén resueltos.

## Requisitos para futuras secciones administrables

Cada ampliación debe seleccionar pruebas proporcionales a su riesgo e incluir, cuando corresponda:

- autorización de lectura y escritura administrativa;
- validación mediante Form Requests;
- unicidad y estabilidad de slugs;
- transiciones de borrador, publicación, despublicación y programación;
- exclusión de borradores y publicaciones futuras en listados públicos;
- respuesta segura ante acceso directo a contenido inexistente o no publicable;
- contrato de Resources y ausencia de campos administrativos;
- renderizado frontend en estados `loading`, `error`, `empty` y `content`;
- tipos de bloque o contenido desconocidos sin ejecución de HTML arbitrario;
- integración de rutas y servicios;
- E2E del recorrido administrativo y público cuando sea crítico;
- accesibilidad, navegación por teclado y responsive.

El backend debe probar el filtro de publicación. Una prueba que solo comprueba que React oculta un borrador no satisface la seguridad editorial.

## Validación de `knowledge/`

KNOWLEDGE-COMPILER-1 cubre en 5A estructura, campos obligatorios, IDs, slugs, namespaces, rutas lógicas, referencias, seguridad y generación determinista. Los consumidores React del Manual deberán probar datos generados válidos, ausentes e inválidos en 5B; esa cobertura no se atribuye al compilador ni se considera publicada en 5A.

## SCHOOL-CORE-ADMIN-1 — Núcleo operativo de Escuela

Fase 6B.1 incorpora 28 tests Feature dirigidos sobre MariaDB para:

- las cuatro migraciones, defaults seguros, casts, relaciones, factories y estados expresivos de `SchoolProgram`, `SchoolLevel`, `SchoolLocation` y `SchoolSchedule`;
- un único programa público garantizado por servicio y restricción de MariaDB, con error administrativo comprensible;
- `SchoolLevel` como clasificación formativa propia, sin slug y sin reutilizar `Category`;
- `SchoolLocation` separada de `Venue`, con localidad obligatoria y notas exclusivamente administrativas;
- día semanal ISO 1–7, hora inicial anterior a final, ubicación y nivel activos al activar, duplicado exacto rechazado y solapamientos parciales permitidos;
- visibilidad efectiva de programa, nivel y horario, incluida la ubicación activa, sin cascadas de flags al ocultar un padre;
- borrado restrictivo y feedback para programa, nivel y ubicación en uso;
- persistencia explícita, filtros, recuperación de valores, estados vacíos y navegación de las cuatro áreas Blade;
- permisos de administrador activo y rechazo de administrador inactivo, usuario normal y anónimo;
- ausencia de rutas públicas web o API de Escuela.

La ejecución dirigida `--filter=School` finaliza con 28 tests y 182 aserciones. La suite backend completa finaliza con 283 tests y 2158 aserciones. Estos tests no atribuyen cobertura a inscripciones, centros, actividades, API o React.

## SCHOOL-ENROLLMENT-ADMIN-1 — Inscripciones de Escuela

Fase 6B.2 incorpora 38 tests Feature dirigidos y 283 aserciones sobre MariaDB para:

- tabla, defaults, enum casteado, fechas inmutables, relaciones, estados de factory, scopes y orden estable;
- claves foráneas restrictivas, `user_id` con `nullOnDelete` y restricción compuesta programa–nivel;
- edad en `requested_at`, cumpleaños exacto de 18 años, día anterior, fecha futura, consulta histórica y nacimiento en año bisiesto;
- menores con representante obligatorio, adultos con representante normalizado a `null`, teléfono y correo siempre obligatorios;
- solicitud anónima y vinculación opcional desde Sanctum, sin aceptar cuenta, estado, fechas o notas desde el payload;
- programa público abierto resuelto en backend y respuesta `409` idéntica para ausencia, privacidad o cierre;
- nivel público opcional y rechazo de nivel privado, inactivo, inexistente o de otro programa;
- creación siempre pendiente, aprobación con nivel, rechazo, baja histórica, reasignación e imposibilidad de repetir o revertir transiciones;
- `POST /api/v1/school/enrollments` con `201` genérico sin identificador ni datos personales, ausencia de GET y payload cerrado;
- limitador `school-enrollments` de cinco intentos por minuto por IP y hash del correo, sin afectar rutas públicas ajenas;
- listado, filtros, contadores, alta manual, detalle, edición limitada, acciones por estado, estados vacíos, `old()` y ausencia de `destroy`;
- autorización para administrador activo y rechazo de administrador inactivo, usuario normal y anónimo;
- ausencia de `Player`, seeders, colegios, actividades, API de lectura, Resources y frontend.

La regresión dirigida del núcleo escolar, sesión administrativa y limitadores añade 38 tests y 233 aserciones. La suite backend completa finaliza con 321 tests y 2441 aserciones. `migrate:fresh` y el rollback de la migración más reciente se verifican en el entorno Docker aislado de test; no se utiliza SQLite ni la base de desarrollo.

## SCHOOL-EDUCATIONAL-ACTIVITIES-1 — Centros y actividades

Fase 6B.3 incorpora 27 tests Feature dirigidos y 213 aserciones sobre MariaDB para:

- las dos migraciones, defaults, casts, relaciones, claves foráneas restrictivas y factories de `EducationalCenter` y `EducationalActivity`;
- centros homónimos, orden estable por localidad/nombre/ID, contacto nullable, notas privadas y activación;
- actividades de nombre libre, fecha obligatoria, horas ambas presentes o ausentes y hora inicial anterior a la final;
- `expected_students` nullable al planificar, positivo cuando se informa y obligatorio al completar;
- creación siempre `planned` aunque el payload intente asignar estado;
- transiciones exclusivas `planned → completed` y `planned → cancelled`, sin repetición, reversión o reactivación;
- conservación de centro y ubicación históricos al desactivarlos, con rechazo de asociaciones nuevas inactivas;
- borrado permitido sólo para actividades planificadas y protección de centros y ubicaciones con histórico;
- listados, filtros, detalle, formularios, `old()`, acciones contextuales, estados vacíos y navegación Blade;
- autorización para administrador activo y rechazo de administrador inactivo, usuario normal y anónimo;
- ausencia de alumnos nominales, campos extra persistidos, rutas web públicas, API pública y API administrativa.

La regresión dirigida del conjunto escolar finaliza con 93 tests y 678 aserciones. La suite backend completa finaliza con 348 tests y 2654 aserciones. `migrate:fresh`, rollback de las dos migraciones de 6B.3 y reaplicación se verifican en el entorno Docker aislado de test; no se utiliza SQLite ni la base de desarrollo.

## SCHOOL-PUBLIC-READ-API-1 — Lectura pública de Escuela

Fase 6B.4 incorpora 8 tests Feature y 52 aserciones dirigidas sobre MariaDB para:

- `GET /api/v1/school` anónimo, de sólo lectura y con envelope exacto;
- respuesta `200` con `data: null` idéntica ante ausencia o privacidad del programa;
- contrato mínimo, completo y parcial con contacto nullable, ubicación habitual activa y apertura efectiva;
- niveles activos y públicos en orden `sort_order`, ID, incluidos niveles sin horarios;
- horarios efectivos en orden día ISO, hora inicial, `sort_order`, ID y horas `HH:MM`;
- exclusión de niveles privados o inactivos, horarios inactivos y ubicaciones inactivas;
- allowlists recursivas sin flags, órdenes, claves foráneas, notas, timestamps, inscripciones, usuarios, centros o actividades;
- ausencia de mutación y número de consultas constante y no superior a cinco al crecer niveles, horarios y ubicaciones.

La regresión conjunta del nuevo GET y el POST existente completa 19 tests y 134 aserciones. `--filter=School` completa 80 tests y 557 aserciones. La regresión explícita de Escuela, centros, actividades, inscripciones, permisos y rate limiting completa 111 tests y 783 aserciones; la suite backend completa, 356 tests y 2708 aserciones. El limitador `school-enrollments`, payload, `201`, `409` y privacidad del POST permanecen intactos. No se atribuye cobertura a React, `/escuela`, Navbar o E2E.

## SCHOOL-PUBLIC-EXPERIENCE-1 — Experiencia pública de Escuela

Fase 6C completa la cobertura React de:

- normalización y servicios `GET /school` y `POST /school/enrollments`;
- hook de lectura con loading, contenido, `data: null`, error, retry y descarte tras desmontaje;
- cálculo local de minoría, cumpleaños 18, fecha futura, fecha inválida y 29 de febrero sin desplazamiento UTC;
- labels ISO de días y rangos de edad sin reordenar datos;
- landing, datos completos y parciales, niveles sin horarios, contacto/ubicación opcionales, cierre y metadatos;
- formulario de menor y adulto, representante condicional, nivel opcional numérico, validación local, foco, `aria-describedby`, envío único, `201`, `409`, `422`, `429` y error general;
- ruta diferida, fallback, Navbar en cuarta posición, Home sin “Academy”, descendientes no registrados y 404.

La suite frontend finaliza con 51 archivos y 312 tests. ESLint y build completan sin errores. El build genera School como chunk diferido de 15,37 kB (4,84 kB gzip); el inicial queda en 413,09 kB (122,54 kB gzip), Knowledge permanece separado y Vite no emite aviso de tamaño.

Playwright completa 21 escenarios en Chromium sobre el stack desechable: los 16 previos y cinco de Escuela. El recorrido escolar usa backend y MariaDB reales para lectura y solicitudes de menor y adulto; también cubre carga diferida, Navbar/Home, tamaños 320–1440 px, zoom 200 %, validación/foco, cierre concurrente `409`, `data: null`, lectura cerrada, error recuperable y descendiente 404. `E2ESmokeSeeder` sólo puede ejecutarse con `APP_ENV=e2e` y `galotxas_e2e`; contenedores, red, volumen temporal e informes se eliminan al finalizar correctamente.

La regresión backend no cambia: `--filter=School` completa 80 tests y 557 aserciones, y la suite completa 356 tests y 2708 aserciones sobre MariaDB. La cobertura de inscripciones deportivas no se usa como sustituto de `SchoolEnrollment`.

`SCHOOL-CONTRACT-AUDIT-1` queda cerrado. La compatibilidad y eventual migración de `academy` continúan como deuda editorial independiente.

## DOCKER-ENVIRONMENT-ISOLATION-1 — Separación y revalidación de entornos

La validación inicial de 6C terminó con un incidente operativo: un `docker compose down --volumes --remove-orphans` sin proyecto explícito se ejecutó sobre el antiguo archivo que reunía desarrollo y tests. Compose resolvió el proyecto `docker` desde el directorio del archivo, incluyó los servicios fijos de desarrollo y eliminó `docker_galotxas_db_data`. `APP_ENV` no intervino en la propiedad de esos recursos.

6C.1 separa:

- desarrollo en `galotxas` y `docker-compose.yml`;
- PHPUnit en `galotxas-test` y `docker-compose.test.yml`;
- Playwright en `galotxas-e2e` y `docker-compose.e2e.yml`.

Tests backend y E2E usan redes propias, base propia y `tmpfs`, sin volumen Docker. Ninguna configuración conserva `container_name`. `compose-isolation-guard.sh` valida la configuración resuelta y los recursos etiquetados; `safe-compose-down.sh` es la única ruta automática de limpieza; los runners pasan siempre proyecto y archivo explícitos.

La versión de baseline anterior a A0-RG contiene **17 comprobaciones**
(2 positivas, 13 negativas y 2 estáticas). A0-RG conserva esas 17, exige código
y diagnóstico exactos en las negativas y añade dos negativas del modo `test`
ya existente: **19 comprobaciones** en la versión actual. No se implementa
un modo cualificado del guard. La regresión:

- acepta las configuraciones resueltas de backend test y E2E;
- rechaza el proyecto `galotxas` durante E2E;
- rechaza referencias al volumen de desarrollo;
- rechaza base o `APP_ENV` incorrectos;
- rechaza nombres fijos locales;
- rechaza archivo Compose inesperado;
- rechaza limpiar sin proyecto explícito;
- verifica que los runners no llaman a `down` directamente.

La prueba de no destrucción creó sólo una red centinela temporal, sin volumen ni base. Durante E2E coexistió con `galotxas-e2e`; después del cleanup seguía presente y se retiró de forma explícita. El stack E2E mostró cuatro contenedores prefijados, una red propia, cero volúmenes y `/var/lib/mysql` en `tmpfs`. Después de backend y E2E no quedó ningún contenedor, red o volumen de `galotxas-test` o `galotxas-e2e`.

Instantánea verificada de DOCKER-ENVIRONMENT-ISOLATION-1, 2026-07-30:

- guardas: 11 comprobaciones correctas y rechazo adicional de los runners reales al forzar el proyecto `galotxas`;
- backend dirigido: 80 tests School y 557 aserciones;
- backend completo: 356 tests y 2.708 aserciones;
- rutas: GET `/api/v1/school` y POST `/api/v1/school/enrollments` presentes;
- frontend: 51 archivos y 312 tests;
- calidad: `knowledge:check`, ESLint, build, `php -l` y Pint correctos;
- E2E: 21 escenarios Chromium correctos;
- build: chunk School de 15,37 kB, inicial de 413,09 kB y Knowledge separado, sin advertencia de tamaño;
- Knowledge: hashes canónico `66dfba8b620539b148539a8181e7f196b1abcc1a77e86efc737714983035d182` y público `4e5f28fd21d29291cddba2fede70ef7e057e45dbc5bb7583399186133911517e`;
- residuos: ningún recurso Docker de test ni informe Playwright;
- desarrollo: no se levantó, migró, sembró, restauró ni reconstruyó.

El análisis completo del incidente, la matriz de propiedad y los comandos seguros están en `13-docker-environment-isolation.md`.

---

## MVP-PARITY-AUDIT-1 — Auditoría documental de paridad

Fase 7A inspecciona estáticamente modelos, rutas, administración Blade, API,
router React, servicios, hooks y pruebas. `php artisan route:list
--except-vendor --json` confirma 185 rutas de aplicación, 58 bajo `/api/v1`;
la clasificación funcional separa lectura pública, autenticación, `/me`,
workflows de participante y API administrativa.

El bloque registra matrices de backend/frontend, rutas, CMS y autogestión en
`14-mvp-parity-audit.md`. También identifica los gates de pruebas aún ausentes:
Club/Contacto/footer, navegación agrupada, inscripción deportiva E2E, correo de
reset y despliegue real. No atribuye cobertura a esas funciones.

No se ejecutaron suites, migraciones, seeders ni Docker. La última instantánea
validada sigue siendo DOCKER-ENVIRONMENT-ISOLATION-1: 356 tests backend y 2.708
aserciones, 51 archivos y 312 tests frontend, y 21 escenarios Chromium. Fase 7A
exige únicamente inspección de sólo lectura y `git diff --check`.

---

## MVP-EDITORIAL-NAVIGATION-CONTRACT-1 — Contrato documental del MVP

Fase 7B reaudita de forma estática router, navegación, Home, Nosotros, CMS,
Escuela y Resources públicos deportivos. Registra en
`15-mvp-editorial-and-navigation-contract.md`:

- una única topología final con Inicio, Competición, Aprende, Club y Cuenta;
- interacción desktop/móvil, foco, Escape, estado activo y atributos ARIA;
- rutas canónicas, legado, aliases temporales y redirects futuros separados;
- fuentes CMS, Knowledge, Laravel y React;
- plantillas de Quiénes somos, Contacto, Federarse, Documentos, Escuela y Home;
- matriz legal y alternativas de identidad pública sin seleccionar política;
- gates humanos y criterios de prueba para 7C–7G.

Este marcador acredita coherencia documental, no comportamiento implementado.
No se atribuyen tests a submenús, rutas Club, footer, páginas legales, aliases,
redirects, cambios de identidad, datos School o despliegue todavía ausentes.

La validación de 7B se limita a revisión estática, búsquedas de coherencia,
`git diff --check`, `git diff --stat`, `git diff --name-only` y estado Git. No
ejecuta Docker, suites, migraciones, seeders, frontend, build o E2E.

---

## CLUB-VERTICAL-READINESS-AUDIT-1 — Preparación documental de Club

La subfase 7C.0 inspecciona estáticamente Knowledge, CMS, API, React,
`/nosotros`, rutas, cobertura y recursos y contrasta cada dato editorial
aportado. `16-club-vertical-readiness-audit.md` registra capacidades, límites,
grafías, duplicidades, imágenes, readiness, preguntas y gates sin implementar
la vertical.

Este marcador no acredita rutas Club, contenido CMS, aliases, paridad ni
publicación. La estrategia recomendada divide el trabajo futuro entre cierre y
carga editorial privada (7C.1) e implementación/validación pública (7C.2).

La validación de 7C.0 se limita a inspección estática, búsquedas con `rg`,
`git diff --check`, `git diff --stat`, `git diff --name-only` y estado Git. No
se ejecutan Docker, migraciones, seeders, suites, frontend, build ni E2E; las
últimas instantáneas funcionales documentadas permanecen sin cambios.

---

## CLUB-CONTACT-TECHNICAL-FOUNDATION-1 — Base técnica de Club y contacto

7C.1 añade cobertura Feature sobre MariaDB para migración, enum, casts,
factory, scopes, validación y límites; consentimiento, honeypot, HMAC y
ausencia de IP en claro; flags, 201/422/429/503, persistencia y notificación
posterior no bloqueante; configuración pública allowlisted; y administración,
filtros, transiciones y permisos. `AdminCmsBlockTest` cubre `mailto:` válido
sólo en enlaces y el rechazo de variantes malformadas o peligrosas.

Vitest cubre el servicio aislado de contacto para configuración, envío,
errores 422/429/503, red y respuestas inesperadas. El renderer mantiene la
allowlist separada de enlaces y media, y el router conserva `/club` y sus
cuatro rutas futuras en el fallback 404.

La validación de cierre exige runner backend aislado completo, suite frontend,
lint, build a un directorio temporal, Pint, `knowledge:check`, hashes
canónicos y `git diff --check`. No se ejecuta E2E porque no se crea una ruta o
interfaz pública.

## CLUB-PUBLIC-FACADES-1 — Fachadas públicas de Club

7C.2 añade Vitest para el mapa ruta/slug cerrado, carga diferida, estados CMS,
metadatos, respuestas inválidas y vacías, 404 y reintento. Contacto cubre
configuración independiente false/error/true y el formulario cubre validación,
consentimiento, honeypot, 201, 422, 429, 503, red, respuesta inesperada, foco,
doble envío y ausencia de storage.

Playwright utiliza sólo páginas CMS ficticias creadas por `E2ESmokeSeeder` bajo
su guard `e2e`: recorre las cuatro fachadas y rutas legadas, simula página
ausente y config false, valida el formulario real habilitado en E2E con 201 y
422, teclado, matriz 320/768/1280, descendientes 404 y Navbar sin Club. La
regresión backend mantiene publicación CMS y privacidad/configuración de
Contacto. El build se dirige a un directorio temporal y debe conservar Club,
School y Knowledge en chunks diferidos sin warnings.

## PUBLIC-NAVIGATION-HOME-FOOTER-1 — Navegación y layout global

7D.1 amplía Vitest/RTL sobre la configuración exacta del árbol, tipos,
visibilidad, audiencia, padres sin ruta, prefijos y `aria-current` exacto. El
Navbar cubre disclosure por click/Enter/Space, exclusión mutua, Escape y retorno
de foco, click exterior, cierre al navegar, dos niveles de menú móvil, Cuenta
anónima/autenticada y ramas activas. Home cubre copy, CTAs, cuatro bloques sin
destinos vacíos y metadatos; Footer cubre montaje global, rutas Club, redes
seguras, año calculado y ausencia deliberada de legal, Prensa y Federaciones.

Playwright añade recorridos desktop a Manual y Quiénes somos, un único grupo
abierto, Escape/foco, navegación móvil a Escuela con cierre total, Cuenta en
ambos estados, CTAs, footer, redes y 320 px sin overflow. Las suites existentes
continúan verificando las cargas diferidas de Club, School y Knowledge con
fixtures del stack temporal. La validación usa `frontend/scripts/run-e2e.sh` y
no toca la base de desarrollo.

El cierre exige suite frontend completa, lint, build a `outDir` temporal sin
warnings, `knowledge:check`, hashes canónicos, E2E completo y
`git diff --check`. Backend y PHP no se ejecutan porque 7D.1 no los modifica.

Validación de 7D.1, 2026-08-04: 371 tests Vitest en 57 archivos, lint,
`knowledge:check` con 40 documentos y cuatro colecciones, build temporal sin
warnings y 37/37 escenarios Chromium correctos. Los hashes de ambos artefactos
Knowledge coinciden con `HEAD`; el runner E2E elimina sus recursos aislados.

## LEGAL-PRIVACY-READINESS-1 — Auditoría documental de 7D.2A

7D.2A no modifica contratos runtime. Añade únicamente la exclusión exacta de la
referencia histórica al compilador y amplía su test de descubrimiento. Su
validación dirigida comprueba:

- `knowledge:check` y estabilidad de los hashes canónico/público;
- exclusión de `EST-REF-001` de ambos artefactos;
- ausencia de imports runtime desde `docs/legal-drafts/`;
- ausencia de rutas legales y enlaces nuevos;
- `CONTACT_FORM_ENABLED=false` por defecto;
- búsqueda controlada de denominaciones conflictivas y del teléfono privado
  sin reproducir su valor;
- `git diff --check` y ausencia de cambios en `frontend/dist`.

El cierre posterior de 7D.2B añade cobertura de identidad pública,
almacenamiento de sesión y recursos externos. Las rutas legales se implementan
después en 7D.2C1; primera capa, activación y mecanismos verificables quedan
para 7D.2C2.

Validación de 7D.2A: 45/45 tests de `compiler.test.js`, ESLint dirigido sin
salida y `knowledge:check` correcto con 40 documentos, cuatro colecciones y
cinco exclusiones explícitas.

## PRIVACY-HARDENING-PUBLIC-IDENTITY-1 — Privacidad técnica e identidad pública

7D.2B añade Feature tests sobre MariaDB para la proyección adulta con alias o
inicial, normalización de espacios, nombres y apellidos compuestos, menores,
fecha ausente y datos incompletos fail-closed; allowlists de clasificación,
calendario, partido y rankings; equipos; prevención de lazy loading; y
conservación de `/me` y Blade. También verifica que bienvenida y layout admin
no cargan fuentes, scripts, hojas o iframes remotos conocidos. La ejecución
dirigida completa 29 tests y 360 aserciones; la suite backend completa, 386
tests y 2.966 aserciones.

Vitest cubre el helper que sólo acepta `public_display_name`, consumidores de
Competición, login, recarga mediante `/me`, `401`/`419`, dato legado, logout y
ausencia de perfil persistido. El ajuste final distingue además el `403`
ordinario del `403` de usuario inactivo, conserva Cuenta, comprueba el Bearer
en la petición posterior y evita registrar payloads privados. Sus pruebas
focalizadas completan 26 casos; la suite completa finaliza con 389 tests en 59
archivos y ESLint sin errores.

Playwright completa 41 escenarios sobre el stack aislado. Además de la
regresión anterior, comprueba clasificación, partido y equipo con identidad
minimizada y respuestas sin campos privados; login real, recarga, ausencia de
`localStorage.user`, logout, `401`, `403` ordinario con Cuenta y Bearer
conservados; Club y Contacto oculto; 404 legal; y ausencia de peticiones a
Google Fonts, Bunny Fonts o jsDelivr. El runner elimina red, contenedores e
informes al terminar.

El build temporal transforma 207 módulos sin warnings, mantiene Club en 11,39
kB, School en 15,33 kB y Knowledge en 282,13 kB como chunks separados; el
inicial queda en torno a 420,3 kB. No modifica `frontend/dist`. Pint, `php -l`,
`knowledge:check`, hashes y `git diff --check` forman parte del cierre.

---

## VERIFIABLE-MINOR-PUBLIC-IDENTITY-1 — Autorización verificable de menores

7D.2C2A añade cobertura Feature sobre MariaDB para constraints, máquina de
estados, unicidad efectiva, hash y uso único del token, expiración, reenvío y
rate limits. Verifica por separado confirmación o rechazo del representante,
revisión administrativa, conformidad de 14–17 años, vínculo inequívoco con
`Player`, fallo de correo no bloqueante, historial sanitizado y revocación
inmediata. La proyección pública se comprueba en partidos, calendarios,
clasificaciones y rankings con `alias`, `name_initial`, ausencia de alias,
datos insuficientes y transición a mayoría de edad, sin ampliar las allowlists.

Vitest cubre la separación entre privacidad, inscripción e identidad, opción
anónima inicial, modos, versión del aviso, validación accesible, confirmación y
rechazo, token inválido, error remoto, foco, doble envío y ausencia de
persistencia local. El pipeline legal prueba por separado las tres páginas
públicas y el único aviso de formulario permitido, con descubrimiento cerrado,
validación de metadatos y artefactos deterministas.

Playwright usa únicamente datos ficticios de `E2ESmokeSeeder` bajo su guard
`e2e`: cubre inscripción independiente, fallo controlado de correo,
confirmación de representante, revisión de menor de 14, conformidad de 14–17,
alias, inicial, denegación, caducidad, uso único y revocación. También comprueba
privacidad recursiva de la API, Contacto oculto con configuración desactivada,
Legal y Manual, `noindex`, 320 px y ausencia de recursos remotos. La fixture de
identidad usa participantes deportivos propios para no alterar `Mi Panel` ni
los rankings del smoke histórico.

Validación final de 7D.2C2A, 2026-08-06:

- backend focalizado: 39 tests y 376 aserciones;
- backend completo: 401 tests y 3.126 aserciones;
- frontend focalizado: 60 tests en tres archivos;
- frontend completo: 429 tests en 64 archivos;
- E2E completo: 52 escenarios Chromium;
- calidad: ESLint, Pint y `php -l` correctos;
- legal: tres páginas, un aviso, 49.772 bytes públicos y 8.482 bytes de avisos;
- Knowledge: 40 documentos, cuatro colecciones y hashes sin cambios
  (`66dfba8b620539b148539a8181e7f196b1abcc1a77e86efc737714983035d182`
  canónico y
  `4e5f28fd21d29291cddba2fede70ef7e057e45dbc5bb7583399186133911517e`
  público);
- estatutos históricos: hash sin cambios
  `17314902d717fa94a3b4016dcd5d6bed7ee6a94a233a314b58fb7ce83d56eadc`;
- build temporal: 221 módulos, chunk de confirmación de 4,78 kB, School de
  25,39 kB, Knowledge de 282,13 kB e inicial de 413,63 kB, sin warnings;
- residuos: el `outDir` temporal y la pila Docker aislada se eliminan; no se
  modifica `frontend/dist` ni se ejecuta contra la base de desarrollo.

La retención de tres años para evidencia y la purga técnica a treinta días se
documentan y no se automatizan en este bloque. Los jobs productivos permanecen
como gate posterior.

### MINOR-PUBLIC-IDENTITY-DIRECT-1 — Solicitud desde Player existente

La regresión específica usa `DirectPublicIdentityAuthorizationTest` sobre
MariaDB. Cubre creación directa para `alias` y `name_initial`, rechazo cerrado
de `anonymous`, actor admin en `REQUESTED`, declaración previa del
representante registrada por el Club, DOB desconocida, mayoría de edad, modo o
aviso inválidos, evidencia incompleta y proyecciones imposibles; bloqueo por
`pending`/`approved` y reapertura tras `denied`/`revoked`/`expired`; hash y no
persistencia del token en claro; flags, correo fake, referencia privada mínima
del menor y fallo de envío recuperable.

La cobertura administrativa comprueba sesión admin, ficha de menor, ausencia
de formulario para adulto o DOB desconocida, estado actual, payload cerrado sin
`player_id`, filtros, detalle directo sin candidatos y rechazo explícito de
relink. La API pública se recorre con lookup, confirmación, rechazo, uso único y
caducidad sin PII ni origen. La aprobación prueba por separado menores de 14 y
de 14–17, conformidad, modos exactos, rechazo a `Participante`, flag
fail-closed y revocación inmediata. Vitest exige que la versión devuelta por
lookup coincida con la compilada, muestra el aviso específico completo antes de
decidir y mantiene el cierre sin acciones ante cualquier discrepancia.

La regresión `PublicIdentityAuthorizationTest` sigue siendo obligatoria para
demostrar que el origen Escuela conserva candidatos, vinculación y corrección
previas a evidencia. La validación focal del bloque se ejecuta con:

```bash
bash backend/scripts/run-tests.sh --filter='(DirectPublicIdentityAuthorization|PublicIdentityAuthorization|PublicCompetitionIdentity|AdminPlayer|ProfileSelfService)Test'
```

Resultado tras el microfix pre-stage: selección focal completa, 62 tests y
674 aserciones, PASS; suite backend oficial sobre MariaDB, 1.816 tests y 18.390
aserciones, PASS. El test React focal ejecutó 8 casos, PASS; lint y build
frontend finalizaron sin errores. La proyección legal permaneció determinista:
3 documentos y 4 avisos, incluido `NOTICE-PUBLIC-IDENTITY-MINORS` `1.0.0` sin
cambios.

El copy React se valida con su test focal, lint y build. `legal:build` y
`legal:check` deben permanecer deterministas aunque el aviso
`NOTICE-PUBLIC-IDENTITY-MINORS` `1.0.0` no cambie. El walkthrough humano seguro,
sin backdoor ni lectura de tokens desde base de datos o logs, está documentado
en `23-verifiable-minor-public-identity.md`.

## CONTACT-OPERATION-PRIVACY-LAYER-1 — Operación de Contacto

7D.2C2B añade Feature tests sobre MariaDB para migración incremental, casts,
legado sin versión inventada, aviso compilado, configuración fail-closed,
consentimiento exacto, HMAC, honeypot, rate limit y respuestas 201/422/429/503.
La notificación cubre persistencia previa, estados, From controlado, Reply-To,
CRLF, fallo sanitizado, reintento manual, actor e intentos limitados.

La administración cubre permisos, filtros, lectura, cierre con 12 meses,
historial, hold y liberación, confirmación de anonimización y ausencia de
edición/reapertura. Los comandos se prueban en modo `--dry-run`, ejecución e
idempotencia, excluyendo solicitudes abiertas y holds, eliminando PII y HMAC a
30 días sin afectar otras verticales.

Vitest prueba los dos avisos allowlisted, determinismo, config exacta, primera
capa, versión, enlace de Privacidad, casilla no premarcada, 201/422/429/503/red,
foco, doble envío, valores corregibles, CMS independiente y ausencia de
storage. Playwright usa sólo el stack E2E aislado con mailer y direcciones
ficticias y conserva las regresiones de Legal, Manual, 320 px y recursos
remotos.

Validación final de 7D.2C2B, 2026-08-07:

- backend focalizado: 34 tests y 212 aserciones;
- backend completo: 415 tests y 3.256 aserciones;
- frontend focalizado: 46 tests en cuatro archivos;
- frontend completo: 434 tests en 64 archivos;
- E2E completo: 53 escenarios Chromium, incluido el recorrido Contacto →
  persistencia → Blade → cierre;
- legal: tres páginas, dos avisos, 49.772 bytes públicos y 13.209 bytes de
  avisos;
- Knowledge: 40 documentos y cuatro colecciones, con hashes canónico y público
  sin cambios;
- estatutos históricos: hash sin cambios;
- build temporal: 221 módulos, sin warnings y sin escribir `frontend/dist`;
- calidad: ESLint, Pint, `php -l`, `legal:check`, `knowledge:check` y
  `git diff --check` correctos.

---

## PUBLIC-SEO-ACCESSIBILITY-1 — SEO e interacción transversal

Fase 7D.3 añade tests unitarios para configuración fail-closed, normalización
de URL, seis clases de ruta, aliases y targets, metadata, limpieza de tags,
canonical, robots, Open Graph, JSON-LD, sitemap y representación exacta de
Knowledge, Legal y Club. `npm run seo:check` repite las invariantes críticas
sin navegador ni red y forma parte del build.

Playwright levanta dos servidores Vite dentro del runner aislado: uno usa el
origen reservado `https://example.test` con indexación activa y otro conserva
el modo noindex. La cobertura recorre rutas canónicas, aliases, CMS genérico,
deporte dinámico, auth, token y 404; verifica un main/H1/canonical, privacidad
de metadata, robots/sitemap, skip link, foco SPA, announcer, disclosures,
teclado, formularios, tablas, recursos remotos, viewports 320–1600 y reflow al
200 %. `/glosario` se prueba como 404 porque no existe en el router real.

No se incorpora axe ni se modifica el lock: la auditoría automática integral,
contraste perceptual y matriz multibrowser siguen como mejora y gate humano.
El backend no cambia en este bloque; la regresión E2E sobre MariaDB cubre su
integración pública sin justificar otra suite Laravel completa.

Validación final de 7D.3, 2026-08-09:

- focalizados SEO/accesibilidad: 94 tests en 6 archivos;
- frontend completo: 481 tests en 68 archivos;
- ESLint, `seo:check`, `legal:check` y `knowledge:check`: correctos;
- builds temporales fail-closed e indexable: 228 módulos, sin warnings;
- E2E completo: 61 tests en 7 archivos, incluidos 8 nuevos de 7D.3, ejecutados
  sobre el stack Docker/MariaDB aislado en 2,5 minutos;
- cleanup: contenedores y red E2E eliminados por el runner.

Con este gate, 7D.3 y 7D quedan cerradas. No se ejecutó una suite backend
separada porque no cambian PHP, API o contrato backend.

---

## SCHOOL-OPERATIONAL-READINESS-1 — Preparación operativa de Escuela

7E añade cobertura MariaDB para apertura `open|closed|unavailable`, flag
desactivada por defecto, configuración completa, bloqueo administrativo,
contenido administrable y ausencia de contacto privado en el agregado. El POST
cubre aviso exacto, teléfono, payload cerrado, honeypot, rate limit, menor,
adulto, nivel, cierre concurrente y persistencia previa a cualquier flujo
opcional de identidad.

La administración prueba actores y fechas de corrección, aprobación, rechazo y
baja; seis meses para pendientes/rechazadas, dos años tras baja; holds,
`--dry-run`, anonimización e idempotencia. Centros y actividades mantienen una
relación centro–múltiples actividades sin identidades individuales. La lectura
pública conserva allowlists, orden y número constante de consultas.

Vitest/RTL cubre estados, contenido, aviso, menor/adulto, validación, doble
envío, foco, ausencia de storage y contratos HTTP. Playwright añade dos
escenarios de Escuela y recorre cierre, apertura E2E, privacidad, identidad
opcional, trazabilidad, colegios, 320 px, zoom/reflow, teclado, Legal,
Knowledge, SEO y ausencia de recursos remotos.

Validación final de 7E, 2026-08-09:

- backend focalizado: 78 tests y 549 aserciones;
- backend completo mediante runner oficial: 421 tests y 3.309 aserciones;
- frontend focalizado: 24 tests en tres archivos;
- frontend completo: 484 tests en 68 archivos;
- E2E de Escuela: 7 escenarios; E2E completo: 63 escenarios Chromium en 2,6
  minutos sobre el stack aislado;
- lint, Pint, `php -l`, `legal:check`, `knowledge:check`, `seo:check` y
  `git diff --check`: correctos;
- Legal: tres páginas, tres avisos, 49.772 bytes públicos y 19.140 bytes de
  avisos;
- Knowledge: 40 documentos y cuatro colecciones; hashes canónico
  `66dfba8b620539b148539a8181e7f196b1abcc1a77e86efc737714983035d182`
  y público
  `4e5f28fd21d29291cddba2fede70ef7e057e45dbc5bb7583399186133911517e`;
- estatutos: hash
  `17314902d717fa94a3b4016dcd5d6bed7ee6a94a233a314b58fb7ce83d56eadc`;
- build temporal: 228 módulos, School 21,87 kB (6,63 kB gzip), chunk inicial
  380,78 kB (110,77 kB gzip), sin escribir `frontend/dist`;
- cleanup: directorio de build, informes E2E, contenedores y red eliminados.

La revisión humana no se afirma realizada. Los datos y horarios reales,
activación, correo, scheduler, backups, restore, staging y rollback permanecen
en 7F; Fase 7 y el MVP siguen abiertos.

---

## PRODUCTION-READINESS-1 — Preparación productiva sin despliegue

7F.1 añade pruebas MariaDB del health público mínimo, CORS exacto para el
frontend Bearer, preflight backend válido e inválido, configuración de correo
condicionada y bootstrap administrativo seguro, robusto e idempotente. El
contrato de plataforma comprueba Railway, ausencia de migraciones durante el
arranque, cachés, endurecimiento PHP y buffers FastCGI compatibles con los
redirects de validación Blade.

Vitest valida URLs HTTPS, dominio/API canónicos, separación de staging,
indexación inicial cerrada, rechazo de localhost/placeholders y la estructura
Vercel —build, `dist`, fallback SPA, redirect `www`, headers y ausencia de
HSTS prematuro—. E2E revalida el stack con su origen CORS explícito y conserva
los 63 recorridos funcionales.

Validación final de 7F.1, 2026-08-10:

- backend focalizado: 10 tests y 70 aserciones;
- backend completo mediante runner oficial: 431 tests y 3.379 aserciones;
- frontend focalizado de despliegue: 9 tests en dos archivos;
- frontend completo: 493 tests en 70 archivos;
- E2E completo: 63 escenarios Chromium en 2,6 minutos sobre el stack aislado;
- lint, Pint, `php -l`, cachés de configuración/rutas/vistas, `legal:check`,
  `knowledge:check`, `seo:check` y preflights frontend: correctos;
- builds normal y production-like noindex: 228 módulos, sólo `robots.txt`
  bloqueante y sin escribir `frontend/dist`;
- imagen Railway: build correcto, puerto dinámico, caches de arranque y `/up`
  `200` mínimo sin DB ni `X-Powered-By`;
- Knowledge: 40 documentos y cuatro colecciones; hashes canónico
  `66dfba8b620539b148539a8181e7f196b1abcc1a77e86efc737714983035d182`
  y público
  `4e5f28fd21d29291cddba2fede70ef7e057e45dbc5bb7583399186133911517e`;
- estatutos: hash
  `17314902d717fa94a3b4016dcd5d6bed7ee6a94a233a314b58fb7ce83d56eadc`;
- cleanup: builds, informes E2E, contenedores, redes e imagen de verificación
  eliminados.

La primera ejecución E2E detectó el origen temporal ausente de la nueva
allowlist CORS; tras declararlo, los logs de una segunda ejecución aislaron un
`upstream sent too big header` al devolver validación Blade con sesión-cookie.
El buffer FastCGI se fijó en 16 KiB y la ejecución completa posterior pasó
63/63. No se desplegó ni se conectó ningún servicio. 7F, 7G, Fase 7 y el MVP
siguen abiertos.

## MEDIA-PERSISTENT-CORE-LOCAL-1 — Núcleo multimedia local

7F.2B.1 cubre el núcleo sin consumidores mediante imágenes pequeñas generadas
durante los tests, sin incorporar binarios al repositorio. La normalización
prueba JPEG, PNG y WebP; rechaza texto renombrado, contenido que afirma ser
JPEG pero no decodifica, SVG, GIF animado y AVIF; aplica límites de bytes,
dimensiones y píxeles, conserva ratio, evita upscale, corrige orientación EXIF,
elimina metadata y produce una salida redecodificable cuya extensión procede
del encoder.

Los tests de filesystem usan `Storage::fake('media_local')` o adapters
controlados. Cubren escritura privada, existencia, metadata, borrado, URL
temporal simulada sin presentarla como prueba S3, keys UUID con prefijos
cerrados, rechazo de path traversal y propagación saneada de fallos. El probe
acredita éxito y cleanup local, error genérico sin secrets y separación de la
capacidad de URL temporal.

Validación de 7F.2B.1, 2026-08-15:

- suite dirigida: 22 tests y 89 aserciones;
- backend completo mediante el runner MariaDB aislado: 459 tests y 3.574
  aserciones;
- `composer validate`, Pint, `php -l` y `git diff --check`: correctos;
- imagen de test y Dockerfile Railway construidos con GD y EXIF; `gd_info()`
  acredita JPEG, PNG y WebP en ambos;
- límites comprobados dentro de los contenedores: `upload_max_filesize=10M`,
  `post_max_size=12M` y `memory_limit=256M`;
- ningún bucket, endpoint, feature upload, frontend o base de desarrollo
  intervino en las pruebas.

Esta evidencia valida únicamente `media_local` y dobles de Flysystem. No
acredita `media_s3`, persistencia Railway, credenciales, presigned GET ni el
gate remoto: 7F.2B continúa abierta.

## SPONSORS-INSTITUTIONAL-PUBLIC-1 — Colaboradores administrables

7F.2C prueba casts, factory, estados y límites exactos de la ventana efectiva,
orden estable, permisos Blade, create/update/replace/destroy, compensación ante
fallo de MariaDB, cleanup fallido, imágenes inválidas, dimensiones, URL HTTPS y
fechas. La API verifica allowlist, vacío, exclusión temporal, 404 fail-closed,
503 saneado, `X-Accel-Redirect` local y redirect S3 simulado.

Vitest cubre contrato cerrado, colección inválida, estados remotos sin ruido,
varios logos, orden recibido, dimensiones, alt, enlace `sponsored`, ausencia
total de franja y exclusión en cuenta/token/404. Playwright genera PNG pequeños
en memoria y recorre dos altas, orden, desactivación, reactivación, reemplazo,
atributos del enlace, 320 px, borrado y 404 del objeto eliminado. El volumen
multimedia E2E es efímero, compartido sólo entre PHP-FPM y Nginx y se elimina
con `safe-compose-down`; no interviene staging.

Validación dirigida inicial de 7F.2C, 2026-08-16:

- backend MariaDB dirigido: 23 tests y 163 aserciones;
- backend completo: 476 tests y 3.700 aserciones;
- frontend: 65 tests en cuatro archivos;
- frontend completo: 529 tests en 76 archivos;
- E2E Chromium: un recorrido integral verde;
- E2E completo: 64 escenarios Chromium en 2,7 minutos;
- lint y Pint: correctos.

Esta evidencia no sustituye la creación, reemplazo, redeploy y cleanup reales
con `media-staging`. 7F.2C permanece abierta hasta esa aceptación manual.

Seguimiento manual real de 7F.2C en staging, 2026-08-16:

- validados migración, alta administrativa, objeto real, render frontend,
  múltiples colaboradores, orden, reemplazo con cleanup y
  desactivación/reactivación;
- posteriormente (2026-08-23) ejecutados con éxito: ventanas temporales (automáticas, starts inclusivo, ends exclusivo), persistencia tras redeploy, borrado físico verificado y revisión responsive 320 px / accesible.

7F.2C queda completamente aceptada en staging y cerrada.

## PRIVATE-USER-PROFILE-PHOTO-1 — Foto privada de Usuario

7F.2D cubre la eliminación de la exposición latente en login, `/me`, perfil
propio y Resources deportivos; `profile_photo_path`, `avatars/` y las keys no
aparecen en respuestas. Las pruebas API verifican usuario anónimo/inactivo,
cuenta sin `Player`, upload, sustitución, borrado idempotente, `/me`, lectura
local y streaming S3 simulado, keys legacy, objeto ausente, fallos saneados,
validación y rate limit sin penalizar el GET.

Las pruebas de lifecycle fuerzan fallo de DB, cleanup nuevo/anterior, warning
post-commit, referencias obsoletas replace/replace y replace/delete, borrado
administrativo de `User` y conservación al borrar sólo `Player`, sin `sleep`.
La normalización JPEG/PNG/WebP, ratio, orientación, metadata y límites se
reutiliza de `MEDIA-PERSISTENT-CORE-LOCAL-1`.

Vitest cubre contrato cerrado, FormData sin boundary manual, blob autenticado,
fallback/iniciales, preview, upload/replace/delete, revocación de object URLs,
errores 422/429/503, imagen rota, actualización de contexto y ausencia de
persistencia del blob. Playwright recorre login, fallback, upload, reemplazo,
borrado, 320 px, consola y ausencia de keys en `/me` y APIs públicas sobre el
storage E2E efímero.

Validación local de 7F.2D, 2026-08-16:

- regresión previa de exposición: 24 tests y 263 aserciones;
- lifecycle/API dirigido: 18 tests y 151 aserciones;
- backend completo MariaDB: 496 tests y 3.885 aserciones;
- frontend dirigido inicial: 32 tests en cinco archivos;
- frontend completo: 550 tests en 79 archivos;
- E2E dirigido: un escenario Chromium verde;
- E2E completo: 65 escenarios Chromium en 2,7 minutos.

El hotfix de serving privado posterior añade cobertura de `readStream`, cierre
del recurso, `200` binario S3 sin `Location` ni llamada a `temporaryUrl`, fallos
de metadata/lectura saneados y regresiones que mantienen los redirects S3 de
Sponsor público y de su preview Blade. Resultados locales del hotfix:

- backend dirigido: 69 tests y 630 aserciones;
- backend completo sobre MariaDB aislada: 501 tests y 3.942 aserciones;
- frontend dirigido: 20 tests en tres archivos;
- frontend completo: 550 tests en 79 archivos;
- E2E dirigido: un escenario Chromium verde;
- E2E completo: 65 escenarios Chromium en 2,9 minutos;
- Composer estricto, Pint dirigido, `php -l`, ESLint, build Vite e imagen
  Docker de producción: correctos.

La ejecución local no acreditaba referencias legacy reales, serving S3 tras el
nuevo despliegue, persistencia tras redeploy ni cleanup remoto. El CORS exacto
GET/HEAD del bucket ya fue comprobado, pero la lectura del avatar deja de
depender de él porque el navegador recibe el binario desde la API. El
seguimiento posterior completó esos gates en staging; 7F.2D está aceptada y
cerrada. Su evidencia específica se reutiliza en 7G y no sustituye la regresión
integrada final.

## NEWS-EDITORIAL-PUBLIC-1 — Fase 7F.2E

La cobertura backend comprueba modelo, factory, estados derivados, scope
efectivo, orden, reserva del slug tras soft delete, administración y permisos,
validación de texto/imagen/derechos, publicación inmediata y programada,
inmutabilidad histórica, locks, compensación y cleanup. La API cubre paginación
de 12, páginas fuera de rango, allowlists, 404 indistinguible, serving local/S3
y regresiones de Sponsor, avatar y CMS.

Vitest cubre contrato estricto, URLs seguras, Axios/AbortSignal, protección
frente a respuestas obsoletas, append/dedupe, estados y retry, noticia
destacada cronológica, detalle escapado, fallbacks, Navbar, metadata article,
canonical, Open Graph, JSON-LD, cleanup y noindex. Playwright crea contenido
sólo en el entorno efímero: borrador invisible, dos publicaciones ordenadas,
programación, detalle, reemplazo/cleanup, eliminación/404, 320 px, teclado,
privacidad y SEO.

Validación local final de 7F.2E, 2026-08-21:

- backend dirigido de dominio/administración/lifecycle: 30 tests y 106
  aserciones;
- backend dirigido API/media/regresiones: 34 tests y 318 aserciones;
- backend completo sobre MariaDB aislada: 526 tests y 4.103 aserciones;
- frontend dirigido de Noticias/navegación/SEO: 147 tests en 14 archivos;
- frontend completo: 601 tests en 86 archivos;
- E2E dirigido de Noticias: un escenario Chromium verde;
- E2E completo: 66 escenarios Chromium en 2,8 minutos;
- Composer estricto, Pint dirigido, 30 comprobaciones `php -l`, ESLint,
  Legal, Knowledge, SEO, build Vite e imagen Docker de producción: correctos.

La ejecución local no acreditaba migración, object storage S3, persistencia tras
redeploy, cleanup remoto, metadata sobre dominio real ni aprobación editorial
de imágenes. Posteriormente, la migración y el flujo técnico/funcional principal
se aceptaron completamente en staging y la fase está cerrada.

## CMS-NAVIGATION-CONTROLLED-SLOT-1 — Fase 7F.2F

La cobertura backend valida relación, casts, enum, defaults fail-closed,
factory, orden estable, constraint página/slot y cascade; administración de
administrador activo, inactivo, usuario y anónimo; altas activas/inactivas,
edición, borrado sin borrar página, selector, payloads no escalares, etiquetas,
orden, slot, páginas reservadas y duplicados. La API comprueba publicación
efectiva, borrador/futuro/inactivo, republicación, defensa reservada, etiqueta
inválida, URL derivada, allowlist, vacío, orden y dos consultas constantes con
eager loading.

Vitest cubre contrato cerrado y omisión fail-closed, URLs internas, slugs
reservados, duplicados, servicio Axios con AbortSignal, hook sin retries,
composición inmutable structural-first y Navbar desktop/móvil, activo y
`aria-current`. El E2E desechable crea una página y bloque desde Blade,
publica, asigna y activa, recorre la URL, alterna placement y estado editorial,
rechaza un reserved manipulado, prueba 320 px/Escape/foco, elimina el placement
y devuelve la página temporal a borrador. No usa seeder editorial permanente.

Validación local final de 7F.2F, 2026-08-22:

- backend dirigido de modelo, administración, API y regresiones CMS/Club/News:
  45 tests y 245 aserciones;
- backend completo sobre MariaDB aislada: 545 tests y 4.188 aserciones;
- frontend dirigido de contrato, servicio, hook, composición y Navbar: 83
  tests;
- frontend completo: 632 tests en 89 archivos;
- E2E dirigido CMS Navigation: un escenario Chromium verde;
- regresión E2E legal ajustada al nuevo endpoint propio: 6 escenarios verdes;
- E2E completo: 67 escenarios Chromium en 2,9 minutos;
- Composer estricto, Pint sobre 21 PHP modificados, 21 comprobaciones `php -l`,
  ESLint, Legal, Knowledge, SEO, build Vite e imagen Docker de producción:
  correctos.

El seguimiento posterior aplicó la migración y aceptó manualmente en staging el
recorrido completo; 7F.2F está cerrada. La regresión global final debe comprobar
su integración sin repetir innecesariamente las escrituras ya acreditadas.

## MVP-FINAL-GATE-READINESS-1 — Preparación de la aceptación final

7G.0 es un bloque documental y no añade ejecución funcional. El contrato de
`29-mvp-final-acceptance-and-production-gate.md` distingue:

- aceptación específica vigente de 7F.2A–7F.2F;
- aceptación humana de Copa superada; regresión global 7F.2 todavía pendiente;
- suites completas que deben repetirse sobre el hash candidato;
- smoke integrado de staging y smoke productivo no destructivo;
- evidencias propias de configuración, migraciones, media, correo,
  backup/restore y rollback que staging no puede acreditar por producción;
- QA manual responsive, accesible y multibrowser priorizada;
- cero P0, Go/No-Go humano y tag/release sólo tras aceptación.

No se ejecutan suites, Docker, migraciones o datos durante 7G.0. Las cifras de
tests previas conservan valor histórico, pero no se presentan como resultado
del candidato final.

## PASSWORD-RESET-RESEND-LOCAL-1 — Integración local de Resend

7G.1B añade el SDK oficial de Resend y cobertura MariaDB del contrato completo
de recuperación: respuesta no enumerable, URL frontend exacta, token válido,
ausencia de token para cuentas desconocidas, eliminación tras reset,
expiración, reutilización, throttle del broker y rate limiting HTTP. El fallo
forzado del transporte devuelve el mismo contrato público, elimina el token
emitido y registra sólo `failure_code`, sin correo, token, API key o mensaje
del proveedor.

`ProductionReadinessTest` carga el transport real sin enviar, acepta `array`
sólo como baseline seguro de staging, rechaza `log`, exige key y remitente para
un gate Resend, y rechaza `array` en producción aunque Contacto, Escuela,
identidad de menores y scheduler continúen cerrados.

Validación local de 7G.1B, 2026-08-24:

- password reset, preflight y rate limiting dirigidos: 26 tests y 147
  aserciones;
- backend completo mediante el runner MariaDB aislado: 566 tests y 4.350
  aserciones;
- Composer estricto y auditoría: correctos, sin advisories tras actualizar
  los parches transitivos de Guzzle y CommonMark;
- Pint y cinco comprobaciones `php -l`: correctos;
- no se ejecutó frontend porque no cambió su contrato ni su código;
- no hubo llamada real a Resend, secret, DNS, Railway, staging, producción ni
  base de desarrollo.

Esta evidencia acreditaba la integración local. Posteriormente, la validación
extremo a extremo en staging se cerró operativamente con éxito (dominio,
entrega, reset y logs verificados sin filtraciones). El baseline seguro
`array` de staging quedó restaurado. El P0 de correo queda pendiente únicamente
de su configuración y llaves para el entorno de producción.

## BACKUP-RECOVERY-AUDIT-1 — Reconciliación documental 7G.1C

7G.1C no modifica runtime ni acredita una recuperación. La auditoría, fechada
el 2026-08-24, contrasta la documentación oficial actual de Railway con el
runbook y comprueba por inspección:

- MariaDB como persistencia de dominio, CMS, operación, sesiones y caché;
- referencias de media en MariaDB frente a objetos privados en el bucket;
- ausencia de `mariadb-dump` en la imagen productiva Laravel y necesidad de un
  cliente MariaDB 11.4 controlado para el futuro dump;
- limitación efectiva comprobada en este workspace: Railway restringe backups nativos y PITR al plan Pro (`maxBackupsCount = 0`);
- ausencia actual de snapshots, backups, versionado y lifecycle en Railway
  Buckets.

La validación de este bloque se limita a revisión del diff documental,
`git diff --check` y estado Git. No se ejecutan suites, Docker, backup, restore,
DB, bucket, staging o producción. El test que podrá cerrar el P0 es operativo:
restore de un dump con checksum hacia una MariaDB temporal aislada, comparación
de migraciones y conteos, smoke controlado, RTO observado y rollback rehearsal.
Hasta entonces el estado es **estrategia corregida forward-only y lista para ensayo
controlado**, no “backup probado”.

## BACKUP-RECOVERY-DRILL-1 — Restore lógico aislado 7G.1D

Ejecutado y validado el 2026-08-24 como prueba operativa sin alterar el entorno productivo o de staging activo.

**Evidencia validada (PASS):**
- **Origen:** MariaDB de staging (`galotxas_staging`, 40 tablas, 125 constraints, ~2.3 MB) exportada usando `mariadb-dump` (`--single-transaction --quick --skip-lock-tables`).
- **Destino:** Instancia Docker MariaDB temporal (aislada, puerto loopback).
- **Proceso:** Dump lógico comprimido (gzip 31 KB) y con SHA-256 (`84243b3be0efdc557fb93ecf1bc4565331492c3470f57269767ca33e1a314f5a`).
- **Comparación:** Migraciones, conteos, foreign keys y checksum de tablas idénticos.
- **RTO observado:** 5 minutos 27 segundos hasta la validación aplicativa (cumple objetivo read-only de 4h).
- **Aislamiento:** Railway no se modificó, los secrets no se expusieron, y los recursos temporales fueron destruidos.

## GLOBAL-REGRESSION-AUDIT-1 — Regresión global final 7G.2 (CERRADA / PASS)

Ejecutada operativamente sobre el candidato `develop` (HEAD: `e2b299cfd7e6d9fa1d59d15d09d177605bcb35ba`) desplegado en Vercel Staging (deployment `dpl_Dq9f93bjpQvMMZD9CfLaChrXVLZz`) y en Railway Staging.

**Evidencia validada (PASS):**
- **Backend:** Laravel 566 tests / 4.350 aserciones (PASS). PHP lint 0 errores. Composer audit 0 advisories (`--no-dev` inclusive).
- **Frontend:** Vitest 93 archivos / 660 tests (PASS), `npm audit` 0 vulnerabilidades. E2E: 68/68 PASS. Checks de Knowledge, SEO y Legal (PASS).
- **Noticias:** Falso positivo histórico descartado. Listing, transporte programático de slugs y detail validado en staging con status 200 y renderizado correcto.
- **Sitemap / SEO:** Hallazgo `7G.2-SITEMAP-HTTP` CERRADO / REMEDIADO. `/sitemap.xml` devuelve HTTP 404 estricto sin caer en fallback SPA. `/robots.txt` devuelve HTTP 200 con `Disallow: /`. Rutas sin extensión mantienen el fallback a SPA.
- **Railway Provider:** Evidencia pendiente por CLI cerrada externamente en modo read-only. Despliegue exitoso con ID `73f12e56...` del commit `dfa5f34...`. El healthcheck `/up` fue exitoso y el HTTP access log no registra 5xx ni `upstreamErrors`. (Los posteriores commits son puramente frontend/docs por lo que Railway hizo SKIPPED).
- **Flags/Privacidad:** Todo cerrado fail-safe. Escuela, contactos y avatares protegidos y/o requeridos bajo token.
- **Copa:** Navegación en semi, finales, etc validado (sin regresión). UX de resumen y presentación del campeón permanecen como P1 post-MVP (no bloqueantes).

- **Resultado:** PASS / CERRADO. No existen P0 abiertos. El gate se considera cerrado sobre el candidato actual. El bit de ejecución en `backend/scripts/run-tests.sh` ha sido registrado como P1 técnico.

## PRE-PRODUCTION-AUDIT-2 — Auditoría preparatoria de configuración 7G.3

Ejecutada operativamente y documentada el 2026-08-24.

**Evidencia validada:**
- **Railway Production:** Proyecto `Galotxas Production` existe. `mariadb-production` (11.4) pre-provisionada exitosamente. `backend-production` existe, pero con 0 deployments.
- **Vercel Production:** Proyecto `galotxas` PENDIENTE ESPERADO / NO CREADO.
- **APP_KEY:** Corregida operativamente en Railway a una clave Laravel válida (formato base64, adecuada para AES-256) sin efectuar deployment. Pendiente de validación runtime mediante preflight tras el primer deployment.
- **Variables productivas:**
  - `APP_FAKER_LOCALE` ausente (no bloqueante, dev-only).
  - `SESSION_DOMAIN` ausente (fallback host-only válido para admin bajo api).
  - `CONTACT_NOTIFICATION_MAILER` ausente (fallback al mailer global válido).
  - `MEDIA_*` configuradas en Railway pero faltan en `.env.production.example` (P1).

**Resultado:** SIGUIENTE GATE. La auditoría 7G.3 se considera preparatoria y permanece **abierta**, ya que faltan deployments reales, DNS y domains. 7G.2 ha concluido con PASS.


El P0 de capacidad de recuperación MariaDB queda **cerrado para staging**. Producción sigue pendiente de su propio gate predeploy, y la recuperación de media (Bucket) requiere verificación independiente.

## HOME-HERO-6B-1 — Cierre local, staging y producción (CLOSED / PASS)

Ejecutado el 2026-08-29 sobre el candidato funcional
`c9fd7bda8f4128420ae94a282bc2c8755cb90db2`:

- frontend unit/integration: 92 archivos y 659 tests, todos PASS;
- ESLint y build Vite: PASS, incluidos los checks Legal y SEO;
- E2E dirigido sobre navegación/Home, smoke MVP, SEO/accesibilidad y Legal:
  39/39 escenarios Chromium PASS;
- E2E completo mediante el runner Docker aislado del repositorio: 68/68
  escenarios Chromium PASS, con contenedores, red y volumen temporal retirados;
- aceptación humana local: PASS;
- Vercel staging: deployment
  `dpl_Hzj9wgfY6g7fhMffFbFwd27NKJPs`, rama `develop`, SHA candidato,
  `READY`, con aceptación humana explícita desktop y mobile;
- Vercel producción: deployment
  `dpl_DqsQ7suVVNRmLYY3quJosqZ3irnJ`, rama `main`, SHA candidato, `READY`;
- Railway producción: deployment
  `58e021d0-bcbd-4dbd-aee3-40d44df6d81c` `SKIPPED`, conforme al filtro por
  ausencia de cambios en `backend/**`;
- smoke productivo read-only en 1440 × 900 y 390 × 844: HTTP 200, H1 exacto,
  variante WebP propia de cada breakpoint, overlay y CTA correctos, navegación
  a `/competicion` y `/aprende-a-jugar`, sin overflow, errores JS/consola,
  requests a los assets PNG retirados ni descarga cruzada desktop/mobile;
- SEO básico productivo: canonical de Home, `index, follow`, título y meta
  presentes, `robots.txt` y sitemap HTTP 200 sin regresión.

El bloque 6.B queda CLOSED/PASS. Esta instantánea no modifica ni reinterpreta
las evidencias históricas de 7G o de `v0.1.0`.

## ADMIN-CMS-MENU-6A-1 — Cierre local, staging y producción (CLOSED / PASS)

Ejecutado sobre el candidato funcional
`a46a406e03741e08f3d3931a5fc552063efe8c4e`:

- `AdminCmsMenuTest` verifica el grupo desplegable `CMS`, sus hijos `Páginas`
  y `Navegación`, el estado activo de todas sus rutas descendientes,
  `aria-expanded`, `aria-current="page"` y la ausencia de activación desde
  otras secciones del admin;
- suite backend segura: 571 tests y 4.524 assertions, todos PASS;
- `git diff --check`: PASS;
- aceptación humana local, staging y producción: PASS, con comportamiento
  estable y correcto.

Durante la validación local, `/admin/cms-navigation` falló inicialmente porque
la MariaDB local conservaba tres migraciones históricas pendientes. La ruta
funcionó tras aplicar esas migraciones existentes. La incidencia no procedía
de 6.A y no requirió crear una migración nueva.

El bloque sólo reorganiza el menú Blade y añade su cobertura de regresión. No
crea rutas, modelos, controladores, API, lógica de dominio ni migraciones.

## COMPETITION-HIERARCHY-6F2-1 — Jerarquía de `/competicion` (CLOSED / PASS)

Ejecutado sobre el commit funcional
`1cf5e687e482b31c7bfedd3e6f97ae2e87c2ccd4`:

- frontend completo: 93 archivos y 676 tests;
- ESLint y build Vite, incluidos Legal y SEO: correctos;
- smoke público focalizado: 19/19;
- responsive, navegación con `season_id`, recarga, limpieza de parámetros
  inválidos y preservación de parámetros ajenos: validados;
- staging: deployment Vercel `dpl_EMW8HiK8JZpKbUM4BS9vgjorYUMb` del SHA
  exacto, CI correcto, recorrido con datos reales, navegación
  campeonato/categoría y aceptación humana completados;
- producción: deployment Vercel `dpl_EnbVBGwXNXnh71taXu3EB2HUydKA`
  `READY`, rutas `/competicion` y `/torneos` HTTP 200, estados vacíos,
  responsive y consola/runtime verificados; `/competicion` conserva
  `index, follow` y canonical, mientras `/torneos` aplica `noindex, follow`
  sin canonical conforme al manifiesto.

La regresión E2E global observada durante aquel ciclo quedó en la instantánea
histórica **67/68**. El
único fallo corresponde al dropdown Blade del CMS administrativo, que puede
interceptar la acción `Crear bloque`; 6.F.2 no modificó administración y el
hallazgo continúa como deuda independiente abierta. Esa cifra no describe la
colección ni el resultado actuales y no se reescribe como 68/68.

El dataset productivo devolvía colecciones vacías en `/seasons`,
`/championships` y `/rankings/all-time`. Por ello no se repitieron allí los
recorridos dependientes de temporada, campeonato, categoría, clasificación,
calendario y Copa que sí fueron acreditados automática y humanamente en
staging. Cuando existan datos deportivos productivos reales deberá ejecutarse
un smoke operativo diferido de `/competicion`, `/torneos?season_id=...`,
campeonato, categoría, clasificación, calendario y Copa. La ausencia actual
de dataset es una limitación operativa, no un defecto conocido ni una reapertura
automática de 6.F.2.

## DASHBOARD-MOBILE-NAVIGATION-P1-1 — Navegación responsive de Mi Panel (CLOSED / PASS)

Ejecutado sobre el commit funcional
`09dc4b51f2eecd8155f31b1bbd3e8d880af285a7`:

- Dashboard dirigido: 5/5;
- E2E focalizado: 1/1;
- frontend completo: 93 archivos y 680 tests;
- ESLint, build Vite y `git diff --check`: correctos;
- matriz responsive: 320, 360, 390, 430, 600, 768, 1024 y 1440 px;
- reflow equivalente al 200 %, ausencia de overflow y pestaña activa visible;
- teclado: flechas, Home y End mueven sólo el foco; Enter, espacio y clic
  activan; mover el foco no dispara endpoints.

Staging (`dpl_9MzJFtGvyDWMWcNGUgQ8DsW4Rntq`) y producción
(`dpl_GupeKTTu5FXbcnYiKDyQnNu49NeN`) desplegaron el SHA exacto con Vercel
`READY` y checks de Railway correctos. Los smokes Chromium focalizados pasaron
1/1 en cada entorno usando fixtures y APIs privadas interceptadas, sin
escrituras reales ni errores de consola o runtime. Foto, datos de usuario,
perfil de jugador y los cinco paneles se mantuvieron presentes; las mutaciones
reales de formularios, foto y datos no se ejecutaron deliberadamente. Esta
limitación no destructiva del smoke no es un defecto conocido del microbloque.

## SEASON-ACTIVE-LIFECYCLE-6F3A-1 — Temporada activa única (CLOSED / PASS)

Ejecutado sobre el commit funcional
`dc517f1635817ad63c60dd9ab8e0e1b493ff1624`:

- regresión dirigida: 36 tests y 260 aserciones;
- suite backend completa: 585 tests y 4.582 aserciones;
- Pint sobre el scope modificado, `php -l` y `git diff --check`: PASS;
- cero o una temporada `active`, default `planned`, liberación del slot y rechazo de una segunda activa cubiertos en servicio, Blade, API administrativa y constraint MariaDB;
- la traducción de la violación unique se prueba de forma controlada; no se ejecutó ni se acredita una carrera temporal real entre peticiones.

En staging, el preflight encontró dos temporadas —una `active`, una `planned` y ninguna inválida— con la migración pendiente. Se tomó un dump lógico consistente, se verificó su SHA-256 y se restauró completamente sobre MariaDB 11.4. La migración se aplicó manualmente una sola vez en el batch 5; confirmó default `planned`, `active_slot` generado e índice único, sin cambios silenciosos en los datos de negocio. El smoke permitió editar la temporada activa sin cambiar su estado, rechazó una segunda activa también por API administrativa con `422`, mantuvo correctos `/up` y `/api/v1/seasons` y no expuso `active_slot`. La validación humana fue PASS.

En producción, el preflight real fue cero temporadas, cero activas y cero estados inválidos; la migración quedó pendiente tras desplegar el código sobre el esquema anterior coherente. Antes de aplicarla se creó el snapshot restic `b4043cb7823e23727e581dcb3732aceac5e8897995433323870d92a3550e282b`, se completó `restic check` y el dump se restauró aisladamente sobre MariaDB 11.4 con integridad verificada. La única ejecución efectiva y manual quedó en el batch 2, con default, columna generada e índice correctos y datos de negocio idénticos antes y después. `/up` y `/api/v1/seasons` respondieron `200`, el payload vacío fue correcto, `active_slot` no se serializó y no aparecieron `SQLSTATE` ni respuestas `5xx`. La validación humana fue PASS.

El dataset productivo continúa con cero temporadas. Por ello no se fabricaron registros para editar una activa, intentar una segunda o liberar su slot en producción. Esta limitación de datos no bloquea 6.F.3A: los flujos se validaron localmente y en staging, y la integridad del esquema se verificó también en producción. El dump lógico de staging y el snapshot productivo permanecen retenidos conforme al gate de migración.

## CATEGORY-OFFICIAL-RESULT-PERSISTENCE-6F3B-1 — Persistencia versionada (CLOSED / PASS)

Ejecutado sobre el commit funcional
`bf698708712a6682fa4a7faf6b8ce22defa1fd98`:

- dominio y persistencia de 6.F.3B: 28 tests y 173 aserciones;
- migración focalizada: 4 tests y 92 aserciones;
- regresión backend dirigida: 129 tests y 1.245 aserciones;
- suite backend completa: 613 tests y 4.755 aserciones;
- Pint sobre el scope modificado, `php -l` y `git diff --check`: PASS.

La cobertura verifica el lifecycle `official`/`reopened`, secuencias de versión,
convivencia de una versión vigente de Liga y otra de Copa, unicidad del slot por
parte, clasificación completa con diferencia negativa, campeón único, snapshots
de partido inmutables, minimización de identidad y ausencia de campos sensibles.
También acredita `RESTRICT` para la categoría y sus ancestros, `SET NULL` de
actores conservando nombres snapshot, independencia de las fuentes vivas y
`CASCADE` limitado a los hijos técnicos de una versión.

La migración se prueba explícitamente ante tabla preexistente y fallo parcial:
una colisión aborta sin alterar ni borrar la tabla encontrada; la limpieza sólo
alcanza tablas iniciadas en esa ejecución que conservan el marcador
`galotxas:6f3b:official-results`. No se atribuye transaccionalidad al DDL de
MariaDB.

En staging, el preflight registró 2 categorías, 10 entradas, 49 partidos, 40
tablas, 43 migraciones y 59 claves foráneas, con cero filas en las cuatro tablas
objetivo porque todavía no existían. Se generó el dump lógico consistente
`galotxas-staging-pre-6f3b-20260903T051039Z.sql.gz`, se verificó y se restauró
aisladamente sobre MariaDB 11.4.10 con checksum correcto. La migración se aplicó
manualmente una única vez en el batch 6: el esquema pasó a 44 tablas y 65 claves
foráneas, y las cuatro tablas nuevas quedaron a cero. El smoke confirmó que la
API y `CategoryPublicResource` seguían sin cambios, sin `current_slot`,
`officialResults` ni interfaz de oficialización. La aceptación humana fue PASS.

En producción, el preflight real registró 0 categorías, 0 entradas, 0 partidos,
40 tablas, 43 migraciones y 59 claves foráneas, también con cero filas objetivo.
Antes de migrar se creó el snapshot restic
`f79338f9b5b1be2118ce775cbb494eab2fd8b7ac6ecd6bc9a3dd58ee9b970c9a`, con tag
`galotxas-pre-6f3b`; `restic check` y la restauración aislada sobre MariaDB
11.4.10 validaron su integridad. La única ejecución manual quedó en el batch 3,
con 44 tablas, 65 claves foráneas y backfill cero. `/up` respondió `200`; las
rutas públicas reales respondieron `200` o `404` según el dataset vacío, sin
endpoint de resultados oficiales, serialización accidental, `SQLSTATE` ni
respuestas `5xx`. `deploy:check` y la aceptación humana fueron PASS.

El dataset productivo vacío impidió verificar allí mediante datos reales los
snapshots, mutaciones de fuentes o el bloqueo `RESTRICT`; no se insertaron,
alteraron ni borraron registros artificiales. La limitación no bloquea 6.F.3B:
las constraints y relaciones se probaron en MariaDB aislada, el staging con
datos no se mutó, ambos esquemas quedaron verificados y el backfill fue cero.
El dump de staging y el snapshot productivo permanecen retenidos conforme al
gate; su revisión futura seguirá la política normal de retención.

Quedaron fuera del cierre de 6.F.3B los servicios de oficialización y
reapertura, los mutation guards y locks comunes, el cálculo de `source_digest`,
readiness, integración efectiva con `PublicPlayerIdentityService`, acción de
anonimización, administración Blade, API y presentación React. La sección
siguiente registra los guards incorporados posteriormente por 6.F.3C.

## OFFICIAL-RESULT-MUTATION-GUARDS-6F3C-1 — Locking común y protección (CLOSED / PASS)

Ejecutado sobre el commit funcional
`82d5c35b3c1b20fe6595c4d25f775298b765a154`:

- suite focal de 6.F.3C: 39 tests y 218 aserciones;
- regresión backend dirigida: 168 tests y 1.265 aserciones;
- suite backend completa: 641 tests y 4.844 aserciones;
- Pint sobre el diff funcional, `php -l` de los archivos afectados y
  `git diff --check`: PASS.

La cobertura valida el mutex por categoría, el orden estable Liga antes que
Copa y la secuencia posterior de rondas, partidos, entradas y equipos dentro
de la misma transacción. Verifica la matriz Liga/Copa/participantes, el tercer
puesto inequívoco, el fallo cerrado de partidos ambiguos, los writers de
resultado y calendario, la generación de Liga y Copa, la composición de
participantes, los borrados y el cambio de tipo de campeonato. También prueba
que una historia `reopened` no bloquea mutaciones ordinarias pero conserva
`RESTRICT` para el borrado, que Blade presenta el mensaje de dominio, que la
API devuelve `409` con `{message, data:null}` y que el dato no cambia tras el
rechazo.

La aceptación humana local fue PASS para el funcionamiento normal sin oficial,
el bloqueo de partido y participantes, la dependencia del oficial de Copa
respecto de Liga, la protección de generación/regeneración de Copa, los cambios
administrativos permitidos y el feedback Blade. Staging completó despliegue,
smoke y aceptación humana con datos antes/después intactos y sin crear fixtures
oficiales. Producción completó despliegue Railway, healthcheck `/up`, smoke HTTP,
ausencia de nuevos `5xx`, invariante de datos y aceptación humana; Vercel quedó
`READY` con Legal, SEO y build correctos.

El dataset productivo real registró cero filas en `seasons`, `championships`,
`categories`, `category_entries`, `game_matches`, `category_official_results`,
`category_official_league_rows`, `category_official_cup_winners` y
`category_official_result_match_snapshots`. No se fabricaron datos para probar
allí un bloqueo condicionado; la matriz queda acreditada localmente sobre
MariaDB aislada y el smoke remoto no destructivo no invalida el cierre. En el
cierre de 6.F.3C aún no se acreditaba una carrera E2E writer frente a
officialize/reopen; 6.F.3D incorporó después esa cobertura para Liga y 6.F.3E
incorpora la equivalente de Copa sobre el mismo mutex común.

Pint global no fue PASS: permanecen 23 incidencias preexistentes fuera del
scope, aunque el diff funcional sí pasó. Chromium no arrancó en el host de
automatización productivo por ausencia de `libnspr4`; el smoke HTTP y la
validación humana productiva sí fueron PASS. Los avisos npm de Vercel —uno
moderado y uno alto— son preexistentes e independientes de este cambio
backend-only.

## LEAGUE-OFFICIAL-RESULT-LIFECYCLE-6F3D-1 — Oficialización y reapertura de Liga (CLOSED / PASS)

Ejecutado sobre el commit funcional
`04231bd1368c10303476efd4b76f4edddf1bb437`:

- focales de readiness, lifecycle, identidad, digest y concurrencia: PASS;
- regresión backend dirigida: 126 tests y 1.067 aserciones;
- suite backend completa: 675 tests y 5.160 aserciones;
- siete carreras E2E con procesos y conexiones independientes sobre MariaDB
  real: PASS;
- `php -l`, `git diff --check` y Pint del diff funcional: PASS.

La cobertura valida round robin simple normalizado y legacy, participantes
individuales y dobles, composición de equipos, estados, tanteos y ganadores
incluso ante escrituras directas, desempates deportivos y rechazo
`unsupported_ranking_tie`. También verifica que el ranking vivo y el oficial
comparten cálculo sin convertir `name` o `entry_id` en criterio oficial, las
cuatro proyecciones de identidad a fecha `officialized_at`, el digest canónico
`league-source-v1`, actor y motivo normalizados, rollback atómico, historia
contigua y el lifecycle `v1 official → v1 reopened → v2 official`.

El race harness acredita writer antes/después de officialize, reapertura con y
sin Copa vigente, officialize/officialize y reopen/reopen. Las carreras
garantizan un único slot corriente, preservación de evidencia y uso efectivo
del mutex común por `Category`. Una Copa vigente no bloquea officialize/reopen
de Liga, pero conserva el guard sobre writers de Liga tras reabrirla.

La validación humana local sobre una categoría controlada pasó las fases de
readiness incompleta, readiness completa, oficial v1, guard, reapertura,
rectificación y oficial v2. Se conservaron las filas y snapshots de v1, el
digest cambió al cambiar la fuente deportiva y no se fijan aquí nombres de
fixture ni datos personales innecesarios.

Staging desplegó el SHA exacto en Railway
`2c69d018-d5dc-4016-bb7f-0d7ce6bb4735` y Vercel
`dpl_6uTzEqsqqnrbCZ53q5diTSd7KSBJ`; migraciones, `deploy:check`, smoke y
aceptación humana fueron PASS. No hubo muestra PRE porque el autodeploy ya
había terminado: dos muestras POST conservaron 2 categorías, 10 entradas, 12
rondas, 49 partidos y cero filas oficiales. No se ejecutó lifecycle remoto.

Producción desplegó Railway
`76a08be9-ae72-4596-86f6-7f600d96148c` con imagen
`sha256:1f604b56b3f5f067a91ca2c3207a3c093f8ba87482d9ccee93e85fd2046a96e2`
y Vercel `dpl_4GEckUK8MmjVChdRFaPF49Qjiu7e`, ambos para el SHA funcional
exacto. Migraciones, `deploy:check`, smoke frontend/backend/API/admin, logs y
aceptación humana fueron PASS. Tampoco hubo muestra PRE; dos muestras POST
iguales conservaron a cero temporadas, campeonatos, categorías, entradas,
rondas, partidos y las cuatro tablas oficiales. No se ejecutaron migraciones,
seeders, fixtures, officialize o reopen.

La ausencia de dataset deportivo productivo y de prueba lifecycle remota es
una limitación de evidencia, no un defecto: el comportamiento queda acreditado
por MariaDB aislada, las siete carreras y el recorrido humano local. No se
afirma un delta PRE/POST en staging o producción. Pint global no fue PASS:
permanecen 23 incidencias preexistentes fuera del scope. Vercel informó dos
avisos `npm audit` del frontend, independientes de este commit backend-only sin
cambios de frontend o lockfile.

## CATEGORY-COMPETITION-PDF-6F3D1-1 — Exportación PDF administrativa (CLOSED / PASS)

Ejecutado sobre el commit funcional
`903eefce4d573f2447a0891dde914bf2a43ff6a9`:

- suite focal: 14 tests y 106 aserciones;
- regresión backend dirigida: 177 tests y 1.384 aserciones;
- suite backend completa: 689 tests y 5.266 aserciones sobre MariaDB canónica;
- `composer validate --strict`, `composer audit --locked`,
  `composer check-platform-reqs`, `php -l`, Pint del diff y
  `git diff --check`: PASS.

El fixture de referencia contiene 10 participantes, 45 partidos de Liga y 4 de
Copa —49 en total— y produce exactamente una página A4 portrait con el preset
`compact`. Poppler y pypdf verificaron de forma independiente una página de
595,28 × 841,89 puntos, rotación cero y ausencia de JavaScript.

Tres renders del fixture emplearon aproximadamente 0,20 segundos, 76,5 MiB de
pico y 29 KiB por PDF, dentro de los gates de 5 segundos, 128 MiB y 2 MiB. La
cobertura incluye autenticación y autorización, descarga y headers, estados,
resultados incoherentes, estructuras de Liga/Copa, identidad pública, ausencia
de PII, nombres de archivo, los tres presets, conteo de páginas, overflow
fail-closed, aislamiento y limpieza de temporales.

La validación humana local pasó con un PDF real de 4 participantes y con el
fixture 10/45+4: contenido completo, Liga y Copa visibles, legibilidad aceptada
y una única A4. Staging acreditó descarga real desde administración, PDF
correcto, smoke general y aceptación humana. Producción completó promoción,
despliegue técnico, validación funcional del usuario y aceptación humana.

### Deuda E2E global independiente: admin CMS (abierta)

La instantánea histórica 67/68 del ciclo de 6.F.2 identificó el fallo del
dropdown Blade que puede interceptar `Crear bloque`. El defecto continúa
abierto e independiente tanto de 6.F.2 como de Mi Panel, pero 67/68 no se
presenta como recuento o ejecución actual.

## AUDITORÍA CURRENT-STATE 5.7 — Diagnóstico de calidad (2026-09-14)

La auditoría read-only que precede a 5.7 no ejecutó suites de aplicación,
navegadores, migraciones, seeders ni Docker. Sus cifras son diagnósticos de
descubrimiento/check, no resultados PASS:

- `playwright test --list`, con el webserver omitido, descubrió **69 tests en
  13 archivos**; no ejecutó ninguno de ellos y no acredita una suite 69/69;
- `pint --test` informó **23 archivos no conformes**; se usó exclusivamente el
  modo check y no modificó archivos;
- el fallo de dropdown CMS conserva como evidencia histórica la ejecución
  67/68 de 6.F.2 y queda asignado a 5.7-Q1, pero no fue reproducido mediante una
  ejecución E2E en esta auditoría;
- los totales completos documentados para bloques anteriores, incluidos 820
  tests backend y 708 tests frontend, son instantáneas históricas de esos
  bloques, no el tamaño ni el resultado actual de las suites.

5.7 no adopta un porcentaje global de cobertura ni una ampliación genérica del
smoke como objetivo. La matriz de navegadores y los nuevos escenarios se
ampliarán únicamente ante un riesgo de compatibilidad o flujo concreto.

## 5.7-A — Validación estricta de fecha en administración de partidos (CLOSED / PASS, 2026-09-18)

Los commits funcionales `1436c1d671b91640e8d78b03874aac8257b43e70` y
`bc37983664220c7ddb2c43e69bb3954d14f9137f` cerraron la validación estricta y
la ventana funcional de fechas del editor administrativo de partidos. Estas
cifras son la instantánea final de 5.7-A, no totales fijos de la suite:

- `AdminGameMatchUpdateTest`: 14 tests y 132 aserciones, PASS;
- regresión dirigida admin/partidos: 54 tests y 286 aserciones, PASS;
- suite backend oficial: 1.709 tests y 17.331 aserciones, PASS;
- ejecución mediante el runner aislado MariaDB, exit 0;
- `php -l`, Pint sobre archivos afectados y `git diff --check`: PASS.

La cobertura congela el tiempo y prueba fecha requerida, años de cinco
dígitos, fecha inexistente, representación no canónica, mínimo técnico, fecha
histórica válida, límite superior dinámico y su primer día inválido. También
comprueba mensajes explícitos en castellano, ausencia de claves
`validation.*`, ausencia de mutación de fecha/pista/estado/tanteos ante rechazo
y los límites y hooks del aviso histórico en los formularios repetidos de Liga
y Copa. El guard de resultados oficiales conservó su regresión.

La aceptación manual de staging fue PASS para `0008-01-01`, `2001-01-01`, una
fecha normal, el límite exacto `today() + 2` años, su primer día posterior,
`2135-01-01` y la desaparición dinámica del aviso al volver de una fecha
histórica a una normal. El código fue promovido a `main`.

Producción no contiene datos de competición representativos para repetir el
smoke manual dependiente del editor de partidos. Por decisión humana explícita
no se fabricaron datos y no se atribuye una aceptación productiva de esos
casos. La evidencia automatizada y de staging se acepta como suficiente para
cerrar 5.7-A; esta limitación no lo reabre.

## 5.7-B — Privacidad del recurso de partidos de participante (CLOSED / PASS, 2026-09-19)

El commit funcional `1a628f2120e911daaea6f36bbc9003471c600271` cerró la
minimización de `GET /api/v1/me/matches` y de los partidos de
`GET /api/v1/me/calendar`, que pasan a serializarse con
`ParticipantMatchResource`. Estas cifras son una instantánea fechada de 5.7-B,
no totales fijos de la suite:

- `ParticipantMatchPrivacyTest`: 10 tests; 152 aserciones en la primera
  ejecución focal y **155** aserciones tras el endurecimiento final de tests;
- regresión backend dirigida: 115 tests y 1.269 aserciones, PASS;
- suite backend oficial: 1.719 tests y 17.482 aserciones, PASS, ejecutada
  **antes** del endurecimiento final de tests y no repetida después;
- frontend dirigido: 4 archivos y 21 tests, PASS;
- ejecución backend mediante el runner aislado MariaDB, exit 0;
- `php -l`, Pint sobre archivos afectados y `git diff --check`: PASS; la deuda
  global de Pint no se reparó.

Cronología: las ejecuciones dirigida y completa son anteriores al
endurecimiento final. Éste fue exclusivamente de tests: añadió
`round.category.championship.season.status` a las rutas prohibidas y sustituyó
`assertSame` sobre `array_keys` por `assertEqualsCanonicalizing`, de modo que el
contrato exige el conjunto exacto de claves sin fijar el orden de propiedades
JSON. No cambió código de producción y la suite completa no se repitió por ese
motivo. No existe un total completo posterior al endurecimiento.

La cobertura Feature sobre MariaDB aislada verifica:

- allowlist exacta de claves de `/me/matches` —en el partido y en la entrada
  local— y de los partidos de `/me/calendar`, que no incluyen `winner_entry`
  porque el controlador no carga esa relación;
- ausencia recursiva de emails: reportante rival, propietario y validador, más
  una comprobación general sobre el dominio de los datos de prueba;
- ausencia de `result_reports`, comentarios y cualquier identificador o
  timestamp de reporte, con un reporte real de comentario y email distintivos
  creado en base de datos;
- ausencia de `submitted_by`, `validated_by`, `submitted_by_user` y
  `validated_by_user` aunque existan en base de datos;
- ausencia de claves foráneas internas, timestamps y metadatos exclusivos del
  Resource heredado, incluidos `round.order`, `slug`, `level`, `gender` y
  `status` de categoría, `slug` y `type` de campeonato y `season.status`;
- un tanteo almacenado en un partido `submitted` queda oculto en ambos
  endpoints (`home_score`, `away_score` y, en `/me/matches`, `winner_entry`
  nulos);
- un partido `validated` publica sus tanteos y, en `/me/matches`, su
  `winner_entry`, sin `winner_entry_id`;
- dobles conservados: entrada de equipo y miembros, sin comentarios ni emails
  de la pareja o del rival;
- aislamiento de un jugador ajeno, que recibe una colección vacía;
- agrupación por día del calendario, identidad y contexto de categoría que
  consume `MatchCard`; `MyPanelTest` sólo retiró la aserción de
  `home_entry_id`, campo eliminado por diseño.

La regresión sin modificar cubre `PendingMatchActionsTest`, el workflow de
resultados, dobles y Copa, la visibilidad pública/privada relevante para Mi
Panel y workflow, el usuario activo y el rate limiting de resultados. Incluye
`PublicMatchResourceTest`, con
`test_admin_conflict_endpoint_keeps_internal_traceability` —el contrato
administrativo conserva `submitted_by`, `validated_by` y el email del
reportante—, `PublicCompetitionIdentityTest` y `AdminMatchConflictResolutionTest`.
Los resultados públicos validados permanecen sin cambios. El frontend dirigido
fue `Dashboard`, `PendingMatchActions`, `MatchWorkflow` y `MatchDetails`; no
existe test de `MatchCard` y no cambió código React. En 5.7-B las
reprogramaciones no se tocaron; su hardening se cerró posteriormente en 5.7-C.

Aceptación registrada, sin atribuir capturas de payload ni escenarios
adicionales a los observados:

- **Staging:** el SHA exacto se desplegó correctamente en Railway
  (`backend-staging`) con healthcheck superado, y la aceptación humana fue PASS:
  las superficies de Mi Panel y del flujo de resultados revisadas manualmente
  se mostraron correctas y no se reportó ninguna anomalía. El caso de un
  partido `submitted` con tanteos almacenados por la administración está
  cubierto por los tests automatizados y no se atribuye a esa revisión manual.
- **Producción:** el SHA exacto se desplegó con estado SUCCESS en Railway
  (`backend-production`), con arranque y readiness correctos y tráfico HTTP de
  salud con `200`. La evidencia es exclusivamente de despliegue y salud.
  Producción no contiene datos de competición representativos para un smoke
  funcional de privacidad de partidos de participante; no se fabricaron datos y
  no se atribuye una comprobación funcional no realizada. Esa limitación no
  reabre 5.7-B.

## 5.7-C — Hardening de la API de reprogramaciones (CLOSED / PASS, 2026-09-20)

El commit funcional `2df9da1263fa4b12e98a4f15b1a761d607046f3d`
(`fix(api): endurecer reprogramaciones de partidos`) cerró el hardening de los
endpoints autenticados `GET /api/v1/matches/{gameMatch}/reschedule-workflow`,
`POST /api/v1/matches/{gameMatch}/request-reschedule` y
`POST /api/v1/matches/{gameMatch}/confirm-reschedule`. Añadió Form Requests
dedicados, fecha estricta `Y-m-d` entre `1000-01-01` y el máximo dinámico de hoy
más dos años mediante `addYearsNoOverflow`, hora estricta `H:i`, pista
existente, comentario opcional de hasta 2.000 caracteres y mensajes explícitos
en castellano. Las fechas históricas válidas permanecen admitidas; no existe
una regla de «hoy o posterior».

El contrato de partido de `GET reschedule-workflow` y de la respuesta de
`POST confirm-reschedule` usa `ParticipantMatchResource`. Las solicitudes se
limitan exactamente a `side`, `requested_scheduled_date`, `status`, `comment` y
`requested_venue {id, name}`, sin IDs internos, timestamps, usuario, jugador,
email ni trazabilidad del actor. Los eager loads de actor se retiraron y el
workflow autoriza la participación antes de cargar identidad serializable. El
autor de una propuesta propia `submitted` sin propuesta rival conserva
`can_submit=true`, `can_confirm=false` y `blocked_reason=null`, de acuerdo con la
actualización que el servicio ya permitía; el flujo validado no se reabre.

La evidencia automatizada registrada es:

- focal `MatchReschedule` final, repetida después de la corrección estilística
  de Pint: **44 tests y 443 aserciones**, PASS;
- `ApiRateLimitingTest`: **7 tests y 57 aserciones**, PASS;
- `OfficialResultMutationGuardTest`: **27 tests y 87 aserciones**, PASS;
- regresión backend dirigida: **116 tests y 1.091 aserciones**, PASS;
- suite backend completa: **1.764 tests y 17.946 aserciones**, PASS, duración
  reportada de 134,14 segundos;
- todas las suites backend anteriores se ejecutaron mediante el runner oficial
  sobre MariaDB aislada;
- `php -l` sobre los diez PHP afectados, Pint focal, `git diff --check`,
  `git diff --cached --check` previo al commit y auditoría humana exacta del
  diff: PASS.

Cronología: la regresión dirigida y la suite completa se ejecutaron antes de
la corrección final de Pint. Pint sólo ordenó imports y sustituyó un tipo
plenamente cualificado en un test nuevo; no cambió producción. Después se
repitió la focal `MatchReschedule`, que mantuvo 44 tests y 443 aserciones PASS,
y los checks de diff quedaron limpios. No se afirma que la suite completa se
repitiera después de ese ajuste. Tampoco se realizó cleanup global de Pint; la
deuda histórica permanece fuera de alcance.

La cobertura nueva o ampliada verifica:

- autenticación de los tres endpoints, usuario inactivo, ausencia de perfil de
  jugador y jugador ajeno sin fuga de payload privado;
- workflow singles, ambos lados, actualización de propuesta propia y
  alineación de `can_submit`;
- representación de lado en dobles, bloqueo del compañero y confirmación del
  lado rival;
- rechazo sin mutación de estados cerrados y del guard de resultado oficial;
- colisión exacta de pista/fecha/hora dentro del mismo campeonato al solicitar
  y recheck de ocupación al confirmar, sin canonizar el comportamiento entre
  campeonatos;
- límites estrictos de fecha y hora, formas no canónicas o inexistentes, pista
  inválida/inexistente y comentario no válido o superior a 2.000 caracteres;
- ausencia de mutación ante rechazos de validación o dominio;
- conjuntos exactos de claves del partido y la solicitud, sin email ni actor;
- cuota compartida de diez intentos/minuto por usuario/IP entre ambos `POST`,
  `Retry-After`, envelope `429` estable con el mensaje «Demasiados intentos.
  Inténtalo de nuevo más tarde.» y `data: null`, y exclusión del `GET` de la
  cuota de escritura.

El dominio existente quedó preservado: perfil requerido, resolución de lados
singles/doubles, locks y transacciones, una solicitud por partido/lado,
actualización propia pendiente, bloqueo de compañero, confirmación rival,
ocupación exacta dentro del mismo campeonato, recheck al confirmar,
`OfficialResultMutationGuard` y estados existentes. No se añadieron pruebas que
fijen como política deseada la independencia de ocupación entre campeonatos;
esa frontera y su protección concurrente pertenecen a 5.7-F.

Railway `backend-staging` desplegó automáticamente el SHA funcional exacto con
estado SUCCESS, arranque/readiness correctos, caches de rutas/configuración y
Blade completadas, healthcheck superado y respuesta HTTP `200`. El usuario
aceptó staging como correcto y autorizó la promoción. Esa aceptación se apoya
en el build desplegado y la evidencia validada: **no se ejecutó ni se atribuye
un walkthrough manual paso a paso de la API de reprogramaciones**.

El commit fue promovido a `main` por fast-forward, sin merge commit; `HEAD`,
`main`, `develop`, `origin/main` y `origin/develop` se verificaron en el SHA
funcional exacto. Railway `backend-production` desplegó el mismo SHA con estado
SUCCESS, build/push de imagen, caches de rutas y Blade, PHP-FPM ready, `/up`
correcto y evidencia HTTP `200`. La evidencia productiva es exclusivamente
despliegue, startup/readiness y salud:
**no se ejecutó un smoke funcional de reprogramaciones y no se fabricaron
datos**. Esta limitación no reabre 5.7-C por la cobertura local extensa, la
aceptación humana explícita de staging y el despliegue saludable del SHA exacto
en producción.

No hubo migración ni cambio de código frontend, por lo que no correspondía
ejecutar suites frontend. Tampoco cambiaron resultados públicos,
`MatchResource` administrativo, `ParticipantMatchResource`, política de
ocupación compartida entre campeonatos, estados de reprogramación,
autenticación/sesión ni estructura genérica de `MatchController`.

## 5.7-E — Integridad de `CategoryEntry` (CLOSED / PASS, 2026-09-25)

Estado: **CLOSED**. La evidencia inicial en `develop` (local, MariaDB 11.4 aislada)
incluyó:
`bash backend/scripts/run-tests.sh` porque el archivo no tiene el bit
ejecutable):

- focales por clase, en la ejecución previa a la corrección de revisión 1:
  `AdminCategoryEntryApiTest` 20 tests; `Admin/CategoryParticipantFlowsTest`
  15 tests/61 aserciones; `ChampionshipTypeChangeIntegrityTest` 11/50;
  `CategoryEntryIdentityMigrationTest` 18/77; `CategoryEntryServiceTest` 14/40;
  `CategoryEntryConcurrencyTest` 4/43; `CupOfficializationReadinessTest` 11 tests;
- suite backend completa, ejecutada después de Pint y **antes de la corrección de
  revisión 1**: 1.898 tests y 18.773 aserciones en 145,06 segundos, PASS. No es la
  evidencia final del bloque;
- `php -l`, Pint limitado a los archivos afectados y `git diff --check` de esa
  ejecución: PASS. No se limpió la deuda global de Pint;
- corrección de revisión 1 (la inscripción de individuales falla cerrada ante una
  entrada previa no `approved` o incoherente): la suite focal directamente
  afectada —`CategoryEntryServiceTest`, `Admin/CategoryParticipantFlowsTest`,
  `AdminCategoryEntryApiTest`, `CategoryRegistrationAdminTest` y
  `AdminRegistrationRequestTest`— pasó 78 tests y 305 aserciones. Los recuentos por
  clase anteriores de `CategoryEntryServiceTest` y `Admin/CategoryParticipantFlowsTest`
  ya no son vigentes. `php -l`, Pint sobre los cuatro PHP tocados y
  `git diff --check` también pasaron tras esa corrección;
- la suite backend completa posterior a la corrección de revisión 1: PASS;
- staging: preflight P0-P21 en PASS; 11 filas (todas player/approved); probes P1-P21 en 0. Migración aplicada sin cambios en el recuento. Aceptación humana PASS;
- producción: preflight P0-P21 en PASS; 78 filas (todas player/approved); probes P1-P21 en 0. Migración completada y cierre autorizado.

La cobertura verifica el contrato de la API administrativa (`201` con
`status: approved`; `422` para identidad ambos/ninguno, tipo y origen
incoherentes, modalidad, equipo ajeno, composición inválida, inscripción
ausente y duplicados; `409` de resultado oficial que precede al `422`), el
servicio por separado (XOR y tipo sin pasar por el FormRequest), los flujos
Blade (una sola entrada `approved`; la inscripción reutiliza sólo una entrada previa
exactamente coherente y `approved` y falla cerrada, revirtiendo la inscripción y sin
modificar la fila, ante `pending`, `rejected`, otro estado o una identidad incoherente;
equipo con sus miembros, altas y bajas,
retirada de una inscripción de dobles bloqueada por su equipo, guard de
resultados oficiales también en dobles y borrado de un jugador sólo inscrito en
dobles), el bloqueo del cambio de tipo con inscripciones, entradas o equipos y
su permisividad sin ellos, la migración y las carreras.

La migración se prueba sin transacción envolvente, como `SeasonActiveMigrationTest`:
esquema con `CHECK` y `UNIQUE` con nombre, acciones `CASCADE` intactas, clave
foránea de categoría indexada y aplicada, rechazo `4025`/`1062` traducibles,
NULL repetibles y misma identidad en otra categoría sin colisión de índice (la
unicidad de base de datos es por categoría; la exclusividad por campeonato es una
regla funcional de inscripción que el índice no impone), aborto previo a
cualquier cambio de esquema —sin reparar filas— para las cuatro formas
malformadas y los duplicados de jugador y de equipo, diagnóstico agregado y
`down()` forward-only. Se conserva su estado restaurando las garantías en cada
`tearDown`.

Las carreras usan procesos reales con barreras (`tests/Support/CategoryEntryRaceWorker.php`):
dos peticiones administrativas idénticas producen exactamente una entrada y un
`422` controlado sin SQL, y un escritor que omite las comprobaciones de
aplicación y el mutex de categoría es detenido por el `UNIQUE` con el error
traducido. Dos comprobaciones de mutación desechables —desactivar los prechecks
de duplicado y, además, romper la traducción— confirmaron que la primera cae
sobre el respaldo DB con el mismo `422` y que la segunda hace fallar los seis
tests relevantes; el código se restauró íntegro.

Fixtures cambiados por imposibilidad de persistir filas malformadas: en
`CupOfficializationReadinessTest`, los tres casos que dejaban una entrada sin
origen o con tipo incoherente mediante `update()` pasan a evaluarse con entradas
en memoria sin guardar a través de `evaluateLocked()`, de modo que el respaldo
fail-closed de la readiness para datos heredados o escritos por SQL conserva su
cobertura.

Hallazgo del experimento DDL local: MariaDB 11.4.10 acepta el `CHECK` sobre
columnas con claves foráneas `ON DELETE CASCADE`; un único `ALTER` es atómico
ante datos sucios; y InnoDB sustituye el índice implícito de la clave foránea
de `category_id` por el `UNIQUE` compuesto, que pasa a servirla. Por eso los
tests de migración crean un índice auxiliar antes de retirar las garantías.

Riesgos y seguimiento que este bloque no cierra: la regla funcional de
`CategoryRegistration` —un jugador no puede estar asignado a dos categorías del
mismo campeonato— sigue vigente y se comprueba sólo en la aplicación, sin
serialización concurrente entre las categorías del campeonato; las cascadas
`ON DELETE` y sus consecuencias (equipo con un miembro tras borrar un jugador)
pertenecen a la gate de borrado.

# 11. Evolución

La cobertura de pruebas debe crecer junto con el proyecto.

Las nuevas funcionalidades relevantes deberían incorporar pruebas desde su primera implementación.

La evolución prevista incluye extender la cobertura funcional del módulo CMS conforme crezca, validando:
- gestión administrativa de contenidos;
- validaciones de seguridad de archivos adjuntos;
- prevención de spam en formularios públicos.

También quedan como evolución posterior una métrica porcentual de cobertura frontend y una matriz E2E con navegadores adicionales. Ninguna de las dos bloquea el candidato MVP actual.

---

## Mantenimiento

Cuando cambie la estrategia de pruebas, el entorno Docker o el proceso de validación, este documento deberá actualizarse.

---

## CUP-OFFICIAL-RESULT-LIFECYCLE-6F3E-1 — Oficialización y reapertura de Copa (CLOSED / PASS)

Ejecutado sobre el commit funcional
`cb38f43b7b968e8df936b93a9412ed997b78fd23`:

- focales de readiness, lifecycle, digest y concurrencia: 38 tests y 358
  aserciones, PASS;
- carreras Cup con procesos/conexiones independientes y barreras deterministas
  sobre MariaDB real: 8 tests y 76 aserciones, PASS;
- regresión backend dirigida: 167 tests y 1.086 aserciones, PASS;
- suite backend completa: 727 tests y 5.624 aserciones, PASS;
- revalidación final previa al commit: 90 tests y 657 aserciones, PASS;
- `php -l`, Pint de los 19 archivos afectados y `git diff --check`: PASS.

La validación humana local recorrió el lifecycle completo con writers y
generadores reales: NOT READY sin cuadro, generación 1.º–4.º y 2.º–3.º,
semifinales validadas, Final pendiente, READY con Final validada,
oficialización v1, bloqueo de Final, tercer puesto editable, reapertura con
evidencia inmutable, rectificación de Final y oficialización v2 con digest
distinto. Durante el recorrido permaneció vigente una versión oficial de Liga,
acreditando la interacción independiente entre ambos lifecycles.

Los snapshots Cup v1 incluyeron exactamente dos semifinales y la Final, nunca
el tercer puesto. La reapertura conservó digest, campeón y snapshots; v1 quedó
`reopened/current_slot=NULL` y v2 `official/current_slot=1`.

Staging desplegó el commit exacto en Railway
`beb128eb-40d1-46d9-a055-5d1d17212b2d` y Vercel
`dpl_9sCKMkMQ5bs2cSsFJftbgPu2wU9M`. Los recuentos PRE/POST permanecieron
estables —2 temporadas, 2 campeonatos, 2 categorías, 10 entradas, 12 rondas y
49 partidos; tablas oficiales a cero—, sin fixtures ni operaciones lifecycle
remotas. Smoke y aceptación humana: PASS.

Producción desplegó el mismo commit en Railway
`2c290145-1deb-466e-9a18-6bd1b456c714` con estado SUCCESS y en Vercel
`dpl_F9xzGC7Micie7qMuLvp1MhqHUPAc` con estado READY. `/`, `/competicion` y
`/torneos` respondieron 200, el healthcheck backend permaneció operativo y la
aceptación humana de producción fue PASS. No se fabricaron datos deportivos en
staging o producción.

Pint global no se declara PASS: permanecen 23 incidencias preexistentes fuera
del scope. 6.F.3E es backend/service-only y no incorpora migración, UI, API
pública ni presentación React.

## ADMIN-OFFICIAL-RESULT-HISTORY-6F3F-1 — Administración Blade e histórico (CLOSED / PASS)

Ejecutado sobre el commit funcional
`a3c4cae6b0f07e08d9afd0f8900169a763a8d918`:

- focal 6.F.3F tras la corrección visual NOT READY: 21 tests y 320
  aserciones, PASS;
- suite backend completa final: PASS;
- `php -l`, Pint del scope afectado y `git diff --check`: PASS.

La cobertura Feature acredita los estados independientes de Liga y Copa:
current official sin una nueva acción de oficialización; READY con formulario
POST y confirmación; NOT READY con `disabled`, `aria-disabled="true"`,
apariencia inactiva y ausencia de formulario POST accionable. También verifica
autenticación y autorización, ownership categoría/resultado, detalle
persistido, historial mixto estable, reapertura sólo de la versión vigente,
motivo obligatorio de hasta 2.000 caracteres y feedback seguro ante cambios de
readiness o conflictos concurrentes.

La validación humana local recorrió el ciclo completo de Copa: NOT READY,
semifinales y Final válidas, READY, official v1, bloqueo de Final, tercer puesto
editable, detalle histórico, reopen v1, rectificación válida de Final y
official v2. Liga v2 permaneció oficial durante el recorrido; Cup v1 conservó
la Final original, Cup v2 la corregida y el tercer puesto no apareció en el
resultado oficial ni en sus snapshots.

En staging se oficializaron correctamente Liga y Copa de un campeonato ya
finalizado mediante la nueva UI. Producción completó validación técnica y
humana sin modificar datos reales. El bloque sólo añade administración Blade e
histórico sobre el dominio existente: no incorpora migración, API pública o
React.

### Deuda independiente en el cierre de 6.F.3F: validación de fecha admin (entonces abierta)

El formulario administrativo de partidos debía validar estrictamente la fecha
y devolver un error de formulario en lugar de un `500`. Una fecha con un año
inválido, por ejemplo `20226`, podía superar la regla genérica `date` y
provocar después `Carbon\InvalidFormatException` cuando el controlador
consumía `Y-m-d H:i`. No se corrigió en 6.F.3F para no mezclar scopes.

En aquel cierre permanecían vigentes y separadas la mejora visual del PDF de
competición, el defecto del dropdown CMS identificado en la instantánea
histórica 67/68 y las 23 incidencias Pint globales preexistentes.

## PUBLIC-OFFICIAL-RESULT-API-6F3G-1 — API pública de resultados oficiales (CLOSED / PASS)

Ejecutado sobre el commit funcional
`527cc4873fbd3565c000ce4dd5967801c7f9768f`:

- focal del endpoint: 9 tests y 84 aserciones, PASS;
- regresión backend dirigida: 205 tests y 2.048 aserciones, PASS;
- suite backend completa: 757 tests y 6.028 aserciones, PASS;
- `php -l` y Pint sobre el scope afectado: PASS;
- `git diff --check`: PASS;
- Pint global no ejecutado; permanecen las 23 incidencias preexistentes fuera
  del scope.

La cobertura valida el envelope exacto, acceso público sin autenticación,
visibilidad efectiva de categoría/campeonato/temporada y separación respecto
de los estados operativos. Acredita Liga y Copa independientes, ausencia de
resultados, exclusión de versiones `reopened`, secuencia v1 reabierta/v2
vigente, orden y estadísticas persistidos, identidad pública congelada,
anonimización fail-closed, ausencia de consultas a fuentes vivas y allowlists
sin identificadores ni metadatos internos. También verifica que una Liga sin
filas, una Copa sin campeón o evidencia tipada cruzada producen un `500`
genérico para todo el agregado sin fallback vivo.

La aceptación humana local fue PASS sobre una categoría con Liga v2 y Copa v2.
Staging desplegó el SHA funcional exacto en Railway
`97cad0f2-d37e-4adc-ac57-01b8982488f8`, estado SUCCESS. La aceptación humana
comprobó la categoría 2 con Liga v1 y Copa v1 y la categoría 3 con
`league=null` y `cup=null`, sin filtraciones internas.

Producción desplegó el mismo SHA en Railway
`0e04d8b8-6e52-4162-9103-f20b309fa30f`, estado SUCCESS, con healthcheck `/up`
PASS, y en Vercel `dpl_6qGwJCwf1ATH4PyjDDLz6dofJtUs`, estado READY. Las rutas
frontend `/`, `/competicion` y `/torneos` respondieron `200`. No existían
categorías públicas productivas, por lo que no se fabricaron datos ni se
atribuyó un smoke dependiente de contenido al endpoint. La aceptación humana
de producción fue PASS con esa limitación explícita, apoyada en la validación
funcional local y de staging y en el despliegue técnico del SHA exacto.

6.F.3G no incorpora migraciones. En aquel cierre permanecían abiertas e
independientes la validación estricta de fecha de partidos, la mejora visual
del PDF por jornadas/fases manteniendo una A4, el E2E histórico 67/68 del
dropdown CMS, las 23 incidencias Pint globales, el pipeline P1 de optimización
automática de imágenes y el rollback rehearsal histórico no ejecutado. P1.D
cerró después la implementación y maquinaria de backfill; un APPLY productivo
futuro es operación separada.

## REACT-OFFICIAL-RESULTS-6F4-1 — Presentación React del resultado oficial (CLOSED / PASS)

Ejecutado y desplegado con el commit funcional
`2897a547dc564367891cfbe7a447a9360d5e96a8`.

La implementación inicial acreditó:

- 33/33 tests focales;
- 54/54 tests de integración de rutas;
- 690/690 tests frontend en 93 archivos tras completar el mock global
  detectado por el primer pase;
- ESLint, build Vite y `git diff --check`: PASS;
- E2E dirigido de Copa: 1/1 PASS, incluida la comprobación responsive a
  320 px.

El ajuste humano final de Top 3 de Liga y etiqueta «Ganador» de Copa acreditó:

- 13/13 tests focales;
- 692/692 tests frontend en 93 archivos;
- ESLint, build Vite y `git diff --check`: PASS;
- E2E dirigido de Copa: 1/1 PASS.

La cobertura verifica que `official-results` es la única fuente de oficialidad
en React, que la Liga usa el ranking snapshot completo en Clasificación y sus
tres primeras filas recibidas en el resumen, y que Copa usa exclusivamente el
champion snapshot. También acredita estados `null`, fallo fail-soft sin
fallback oficial, ausencia de metadatos administrativos y la regresión crítica
en la que la Final viva muestra «Ganador: Jugador A» mientras el bloque oficial
presenta como campeón a «Jugador B». `CupBracket` no proclama campeón a partir
de una Final validada.

La aceptación humana local fue PASS. Staging desplegó en Vercel el SHA exacto
con estado READY; Railway marcó correctamente el commit frontend-only como
SKIPPED y mantuvo el último backend SUCCESS. La categoría 2 validó Liga y Copa
oficiales y la categoría 3 acreditó `league=null` y `cup=null`. El gate humano
de staging fue PASS.

Producción promovió por fast-forward limpio el mismo SHA. Vercel Production
`dpl_HtutX6DydF261YfAwiyvBEKqToGo` quedó READY sobre `main`; Railway marcó el
commit como SKIPPED por ser exclusivamente frontend y conservó el backend
productivo SUCCESS. `/`, `/competicion` y `/torneos` respondieron `200`. No
existían categorías públicas productivas, por lo que no se fabricaron datos y
no se atribuye un smoke dependiente de `/categories/{id}`. El gate humano de
producción fue PASS sobre navegación pública/general con esa limitación
explícita.

En el cierre de 6.F.4 no se declaró PASS para la suite E2E global: la incidencia
histórica 67/68 del dropdown CMS permanecía abierta. También permanecían
independientes las 23 incidencias Pint globales, el pipeline P1 de
optimización/compresión de imágenes, la validación estricta de fechas de
partidos ante valores como `20226`, la mejora visual del PDF por jornadas/fases,
las superficies oscuras de Clasificación/Calendario/Copa y el rollback
rehearsal histórico no ejecutado. P1.D cerró después la implementación y
maquinaria de backfill; las superficies oscuras pertenecen a 5.6 y la fecha
estricta abrió entonces 5.7-A.

## COMPETITION-COVERS-6C — Portadas opcionales de competición (CLOSED / PASS)

El backend y la administración del commit funcional
`744b10eb98cf13098f1e68706b372fe52526a866` acreditaron:

- suite backend completa: 820 tests y 6.698 aserciones, PASS;
- selección focal: 127 tests y 1.337 aserciones, PASS;
- Pint de los archivos afectados, `php -l` sobre PHP/Blade afectados y
  `git diff --check`: PASS;
- validación humana local de subida, preview, sustitución y retirada en
  Temporada, Campeonato y Categoría: PASS;
- validación funcional en staging: PASS;
- despliegue, migración y aceptación funcional en producción: PASS.

La cobertura verifica el descriptor público URL/null, las rutas estables, la
visibilidad efectiva, el preview privado, la ausencia de filtración de keys y
el lifecycle de almacenamiento: compensación ante fallo de dominio, cleanup
posterior al commit, retirada, borrado y tratamiento seguro de referencias
legadas inválidas. La migración nullable de `seasons.image_path` no hizo
backfill.

La presentación React del commit funcional
`97d11a52acc9aa5143d706d2acae9c0af4c8d4f8` acreditó:

- tests focales: 76/76 en 8 archivos, PASS;
- suite frontend completa: 708/708 en 94 archivos, PASS;
- ESLint, build Vite, `git diff --check` y auditoría exacta del diff de 19
  archivos: PASS;
- validación visual humana local y validación visual/funcional en staging:
  PASS;
- aceptación funcional humana en producción: PASS.

Los tests cubren URL nula o inválida, error de carga fail-soft, reset del fallo
al cambiar la URL, carga lazy por defecto y prioridad sólo en cabeceras de
detalle. También fijan las superficies incluidas y la ausencia de portada en
Clasificación, Calendario y resultados y Copa.

No se ejecutó la suite E2E global para 6.C.2 y no se reevalúa aquí su incidencia
CMS histórica 67/68. El dataset productivo real no contiene suficientes datos
oficiales y de competición para recorrer todos los casos dependientes de datos;
esa limitación de aceptación no se convierte en un PASS inventado. Tampoco se
acredita un ensayo histórico de rollback ni una prueba de persistencia de media
tras redeploy en staging.

## 5.7-F — Ocupación global y planificación (producción PASS / CLOSED)

Estado: **CLOSED / PASS**. Se conservan separadamente la regresión automatizada
local, la aceptación sintética de staging y la verificación operacional/de datos
y aceptación humana de producción comunicadas por el usuario. No se ejecutó
una nueva suite automatizada durante el rollout productivo ni en este cierre
documental; los probes DB son verificaciones operacionales.

### Checkpoint y regresión local final

| Pieza | Commit exacto |
| --- | --- |
| F1 — ocupación global | `ace03f4d4e864543f374456b1733f7efd86c1150` |
| Aislamiento de tests de pistas | `50bca1e090b84e54d82d5c43f63ed207069f0329` |
| F2 — identidad de pista | `343ee8f2a49dce2f04853a8b65f3c063bd7c8f1e` |
| F3 — clasificación de categoría | `0d4e36767150552c2bf25347d539d70dea593ec7` |
| F4 — Liga global | `a8e0f371a16776cd57006da0d2ee958ac124873b` |
| F5 — Copa programada | `276636b9b10f1340c32f244672a70486407d9bc0` |
| Reparación exclusiva de fixtures | `c8e4c2643aba636ad7e8dcc871e078e0d21f8a1b` |

Suite backend completa final: **2047 passed / 19457 assertions / 159,86 s**.
`git diff --check`: PASS; árbol limpio tras commitear la reparación de fixtures.
El run anterior con 27 fallos/2020 PASS no era la aceptación final: faltaba el
`age_group` explícito en helpers de Category de `CompetitionImageTest` y
`ResponsiveUploadLifecycleTest`. `c8e4c26` sólo añadió
`CategoryAgeGroup::OPEN->value` e imports en esos dos tests; no hizo opcional
la validación, no añadió default productivo y no modificó migraciones.

La cobertura relevante está en `GameMatchVenueOccupancyMigrationTest`,
`AdminGameMatchUpdateTest`,
`MatchRescheduleWorkflowTest`, `AdminVenueTest`, `VenueOccupancyConcurrencyTest`,
`VenueCourtNumberMigrationTest`, `CategoryAgeGroupMigrationTest`,
`AdminCategoryTest`, `GenerateLeagueScheduleServiceTest`,
`GenerateCupServiceTest` y `OfficialResultMutationGuardTest`.
No se atribuye una ejecución frontend/E2E nueva para este bloque backend/Blade.

### Rollout y garantía DB aceptados en staging

1. Se aplicó selectivamente F2
   `2026_09_27_000001_add_court_number_to_venues_table`.
2. Se aplicó selectivamente F3
   `2026_09_27_000002_add_age_group_to_categories_table`.
3. Una persona asignó explícitamente los números a pistas reales, sin inferencia:

   | `court_number` | Venue ID |
   | --- | --- |
   | 1 | 2 |
   | 2 | 3 |
   | 3 | 4 |
   | 4 | 1 |
   | 5 | 5 |
   | 6 | 6 |

   Venue 1 conserva el nombre `Galotxa 4 Antonio Marhuenda "Caragol"`.
   Esta tabla es evidencia operacional puntual de staging, no una regla ID → pista.
4. F1 permaneció pendiente durante la aceptación del planificador.
5. El preflight read-only posterior dio `duplicate_slot_groups=0`,
   `overlap_pairs=0`, `noncanonical_occupying_starts=0`,
   `partial_occupying_slots=0`.
6. F1 `2026_09_27_000000_enforce_game_match_venue_occupancy` se aplicó
   correctamente en **batch 14**: columna generada STORED `occupancy_guard`,
   índice `game_matches_venue_occupancy_unique`
   `(venue_id, scheduled_date, occupancy_guard)`.
7. Una prueba directa de colisión DB, sin Laravel, fue rechazada por MariaDB:
   SQLSTATE `23000`, driver `1062`, constraint nombrado detectado;
   filas antes/después **459/459**, `database unchanged=true`.

El preflight bloquea duplicados exactos y solapamientos físicos ocupantes; un
legacy no canónico aislado sólo es diagnóstico y no se repara. La aplicación
detecta intervalos de una hora (adyacencia permitida); la DB protege igualdad
exacta de slot, no implementa un constraint de solapamiento ni CHECK de HH:00.

### Escenario A — saturación global singles

- Dataset privado sintético `STAGING-F57`, no datos de negocio productivos:
  8 categorías × 10 jugadores aprobados; 9 rondas/fines de semana,
  **72 Round / 360 GameMatch**, exactamente 40 partidos por fin de semana.
- Liga desde **2028-01-07 hasta 2028-03-03**; anclajes **2028-03-10 y
  2028-03-17** reservados para Copa. Colisiones físicas=0, inicios inválidos=0,
  partidos en pista 1=0.
- Primera masculina abierta nivel 1: 45 partidos, pista incorrecta=0.
  Pista 6: **72** partidos, juvenil=45, abierta masculina nivel 6=27.
- Regeneración: partidos 360/360, rondas 72/72; IDs antiguos de partidos y
  rondas sobrevivientes=0; hashes del plan determinista idénticos,
  colisiones=0.

### Escenario B — Copa singles

- Liga validada **18/18**. Seis semifinales el primer viernes reservado,
  ninguna en pista 1; colisiones=0.
- Generar Final antes de validar semifinales falló correctamente.
- En el segundo viernes, **2028-05-05**: Final juvenil 18:00/pista 2;
  femenina 19:00/pista 2; abierta masculina nivel 1 20:00/pista 4.
  Todos los terceros puestos a las 17:00, ninguno en pista 1;
  colisiones=0.

### Escenario C — doubles

- Liga: **12 partidos**, 6 primera masculina abierta nivel 1, todos en pista 1;
  6 femeninos, ninguno en pista 1. Colisiones físicas=0; validados **12/12**.
- Cuatro semifinales el primer viernes reservado, ninguna en pista 1.
- Finales del **2028-06-30**: primera masculina abierta nivel 1
  20:00/pista 1; femenina 19:00/pista 2. Terceros puestos a las 17:00,
  nunca en pista 1; colisiones=0.

### Cleanup y frontera de aceptación

El dataset privado sintético `STAGING-F57` fue eliminado completamente después
de aceptar los escenarios: `qa_seasons=0`, `qa_championships=0`,
`qa_categories=0`, `qa_teams=0`, `qa_users=0`. Las asignaciones de
`court_number` de pistas reales se retuvieron deliberadamente. La QA usó
clasificaciones explícitas; no acredita clasificación de todas las categorías
legacy de staging.

La aceptación sintética de staging fue **PASS**. No se confunde con la
verificación operacional sobre datos reales de producción que sigue. El orden
de timestamps F1/F2/F3 exige evitar `migrate` general a ciegas en legacy:
F2/F3 selectivos, clasificación humana, decisión explícita ante historia,
preflight limpio y F1, sin reparación automática.

### Producción — rollout operacional y aceptación humana PASS

Se mantuvo una congelación continua de writers mediante mantenimiento Laravel
persistido con `APP_MAINTENANCE_DRIVER=cache` y
`APP_MAINTENANCE_STORE=database`. La nueva release conservó mantenimiento tras
redeploy. No había queue worker, schedule worker ni otro proceso writer en el
contenedor backend.

F2 y F3 se aplicaron deliberadamente antes de F1, por paths exactos:
`database/migrations/2026_09_27_000001_add_court_number_to_venues_table.php` y
`database/migrations/2026_09_27_000002_add_age_group_to_categories_table.php`.
Los seis Venues reales fueron clasificados por una persona: Venue IDs
1, 2, 3, 4, 5, 6 → `court_number` 1, 2, 3, 4, 5, 6 respectivamente.
Para Championship 1, la clasificación humana aprobada fue categorías
1, 2, 3, 4, 5, 6, 8, 9 → `open`; categoría 7 → `youth`.
Es evidencia puntual de producción, sin inferencia ni backfill automático.

Antes de regenerar, el único bloqueo restante de reemplazo eran exactamente
dos informes de resultado legacy validados de un único partido ya restablecido
a `scheduled`. El usuario decidió expresamente descartarlos para reintroducir
el mismo resultado real por el workflow normal tras generar el calendario.
El borrado guardado eliminó exactamente esas dos filas. La precondición
posterior fue `non_scheduled=0`, `matches_with_history_fields=0`,
`result_reports=0`, `reschedules=0`, `official_results=0`.
Esta decisión puntual no cambia los guards de regeneración ni autoriza futuros
borrados de historia.

`GenerateLeagueScheduleService` regeneró el campeonato real. Auditoría posterior:

| Métrica | Valor |
| --- | --- |
| Rondas de Liga | 69 |
| Partidos / scheduled | 311 / 311 |
| Grupos de slot duplicado / pares solapados | 0 / 0 |
| Inicios generados inválidos | 0 |
| Partidos singles en pista 1 | 0 |
| Primera abierta masculina nivel 1 en pistas inválidas | 0 |
| Informes / reprogramaciones / resultados oficiales | 0 / 0 / 0 |

Estos conteos describen el punto de auditoría previo a reintroducir el resultado.

| Anclaje viernes | Partidos del fin de semana |
| --- | --- |
| 2026-10-02 | 39 |
| 2026-10-09 | 39 |
| 2026-10-16 | 39 |
| 2026-10-23 | 39 |
| 2026-10-30 | 39 |
| 2026-11-06 | 33 |
| 2026-11-13 | 33 |
| 2026-11-20 | 25 |
| 2026-11-27 | 25 |

No se programó Liga desde 2026-12-04, preservando los dos últimos anclajes
viernes para Copa.

| Pista | Partidos |
| --- | --- |
| 2 | 70 |
| 3 | 68 |
| 4 | 68 |
| 5 | 68 |
| 6 | 37 |

La pista 6 sólo se usó por la categoría juvenil (22) y abierta masculina
nivel 6 (15).

Bajo la misma congelación, el preflight final de F1 dio
`duplicate_slot_groups=0`, `overlap_pairs=0`,
`noncanonical_occupying_starts=0`, `partial_occupying_slots=0`.
Se aplicó por path exacto
`database/migrations/2026_09_27_000000_enforce_game_match_venue_occupancy.php`.
Estado final: F1 **Ran / batch 11**, F2 **Ran / batch 9**,
F3 **Ran / batch 10**.

Se verificó `game_matches.occupancy_guard`: `TINYINT` nullable, STORED GENERATED,
1 para `scheduled/submitted/under_review/validated`, NULL en los demás estados.
Se verificó el índice UNIQUE `game_matches_venue_occupancy_unique` sobre
`(venue_id, scheduled_date, occupancy_guard)`.
Una inserción directa de ocupación duplicada en una transacción revertida fue
rechazada por MariaDB con **SQLSTATE 23000 / driver 1062**, detectando
correctamente la constraint nombrada. Filas antes/después **311/311**;
`database unchanged=true`. Este probe acredita la garantía DB operacional,
no una ejecución de la suite automatizada ni ausencia de otras mutaciones
expresamente autorizadas durante el rollout.

Después se levantó mantenimiento. El usuario confirmó comportamiento correcto
en producción y reintrodujo el resultado real por el workflow normal tras la
regeneración. **Aceptación productiva PASS; 5.7-F CLOSED / PASS.**

## MINOR-PUBLIC-IDENTITY-MODE-HIERARCHY-1 — Semántica jerárquica de identidad pública de menores

Este bloque establece la semántica jerárquica de autorizaciones de menores sin introducir un nuevo modo `both` y sin requerir un segundo flujo de autorización.

El modelo de capacidades centralizado en `PublicIdentityAuthorizationMode` garantiza:
- `alias`: `allowsAlias() === true`, `allowsNameInitial() === false`. Proyección pública por defecto: alias deportivo.
- `name_initial`: `allowsAlias() === true`, `allowsNameInitial() === true`. Proyección pública por defecto: nombre e inicial (sin formato combinado `Nombre I. (Alias)`).
- `anonymous`: `allowsAlias() === false`, `allowsNameInitial() === false`. Proyección pública: `Participante`.

El aviso legal `NOTICE-PUBLIC-IDENTITY-MINORS` se actualiza de la versión `1.0.0` a la `1.1.0` y sus artefactos se regeneran de forma determinista con `legal:build`.

Cobertura y verificación:
- Unit: `Tests\Unit\PublicIdentityAuthorizationModeTest` verifica el contrato de capacidades `allowsAlias()` y `allowsNameInitial()`, así como los labels y valores canónicos del enum.
- Feature (origen directo): `DirectPublicIdentityAuthorizationTest` cubre la creación, confirmación y aprobación de `name_initial` en un único ciclo de vida confiriendo ambas capacidades, preservando la proyección pública por defecto intacta (`Nombre I.`), el comportamiento exclusivo de `alias`, y el rechazo estricto de versiones de aviso desactualizadas (`1.0.0`, `0.9.0`).
- Feature (origen Escuela): `PublicIdentityAuthorizationTest` cubre la solicitud de Escuela con el aviso `1.1.0`, la verificación de capacidades y el rechazo estricto de versiones obsoletas (`1.0.0`).
- Frontend Unit: `PublicIdentityConfirmationPage.test.jsx` y `SchoolEnrollmentForm.test.jsx` se actualizan a la versión `1.1.0` del aviso de identidad pública, validando la visualización, textos informativos y el fail-closed ante versiones no coincidentes.
- E2E: `frontend/e2e/public-identity.spec.js` y `E2ESmokeSeeder` sincronizan la versión esperada `1.1.0`.

## 5.7-J J1 — Fundación de revocación

Este bloque establece la semántica de revocación de credenciales en base de datos.
Un restablecimiento de contraseña exitoso, un cambio de contraseña por un administrador o la desactivación de una cuenta (`active=false`) revocan ahora de forma inmediata todos los personal access tokens (Sanctum) y todas las sesiones duraderas de base de datos del usuario afectado.
El middleware `EnsureUserIsActive` opera como ruta defensiva de revocación total, no únicamente del token actual. El logout normal de la API mantiene su comportamiento de revocar sólo el token actual.

**Evidencia de validación:**
- Focal: 31 tests pasados / 213 aserciones.
- Regresión backend proporcional: 17 clases / 221 tests pasados / 2265 aserciones.
- La suite backend completa no se ejecutó.
- No se requirieron pruebas frontend porque J1 no modificó código frontend.

**Estado:** J1 CLOSED / PASS localmente. A la espera de aceptación en staging/producción. 5.7-J permanece ACTIVE (estado de J2 más abajo). Orden posterior conserva J → G → H → D → Q1.

## 5.7-J J2 — Backend de sesión SPA de doble modo

Capacidad de backend desactivada por defecto (`SPA_SESSION_AUTH_ENABLED=false`) que añade `GET /auth/csrf` y `POST /auth/session/login|register|logout`, cookie SPA aislada de Blade y CSRF por JSON, manteniendo el Bearer intacto (ADR-059). No hay migración ni operación de datos.

**Evidencia de validación (local):**
- `SpaSessionAuthenticationTest`: 15 tests / 163 aserciones (flag, discriminación de modo y origen, bootstrap CSRF y atributos de cookie, login/registro sin PAT, CSRF 419, logout acotado, aislamiento Blade, usuario inactivo con sesión, tráfico público sin estado, preflight CORS).
- `ProductionReadinessTest`: 23 tests / 87 aserciones (configuraciones válidas de staging/producción, diez configuraciones inseguras bloqueadas, checks omitidos con el flag apagado).
- Suite backend completa: 2115 tests / 20192 aserciones / 163 s (MariaDB aislada).
- Vitest frontend: 757 pasados y 5 fallos ajenos a autenticación, causados por el `knowledge/CLAUDE.md` versionado que el compilador de Knowledge rechaza. La suite frontend **no** está en verde.
- Playwright completo inicial: 46 pasados, 5 fallos por specs obsoletos ajenos a J2 (selector del dropdown CMS, `age_group` ausente en la PATCH de categoría de `cup`, payload de foto con `width`/`height`, tipo `image/webp` de Sponsors y un locator duplicado en `mvp-smoke`) y 18 no ejecutados porque el bloque serial abortó. Esa ejecución **no** está en verde y los specs no se modificaron.

**Gate de compatibilidad legacy:** una sonda Playwright temporal y dirigida, con la app React sin modificar, pasó con `SPA_SESSION_AUTH_ENABLED` apagado y encendido: login, recarga con bootstrap Bearer por `/me`, logout, registro con perfil de jugador y recarga completa, un `403` ordinario que conserva el Bearer y el `403` de usuario inactivo como invalidación intencionada; sin cookie SPA, CSRF ni `419`. La sonda y sus artefactos se eliminaron y no cambió código frontend. Matiz: la ejecución con el flag encendido usó el driver de sesión `cookie` del stack E2E; el comportamiento con sesiones persistentes en base de datos lo cubren los tests backend de J2 y recibirá aceptación integrada en staging.

**Estado:** implementación local y gates de compatibilidad legacy PASS; posteriormente aceptada en staging con `SESSION_DRIVER=database` (CSRF 200, login 200, `/me` sólo con cookie 200, CSRF erróneo 419 sin perder la sesión, logout 200, `/me` posterior 401, flujo Bearer legacy y Blade intactos). La capacidad permanece apagada por defecto. J2: CLOSED / PASS. 5.7-J permanece ACTIVE.

## 5.7-J J3 — Migración de React a sesión por cookie HttpOnly

React usa la cookie de sesión SPA HttpOnly, `X-Galotxas-Auth-Mode: session`, CSRF en memoria y `/me` como verdad del servidor (ADR-060). No hay migración ni operación de datos. Estado: funcional/local PASS; despliegue y aceptación manual real en staging PASS (commit `526cf7f`); producción PASS (ver abajo).

**Cambio de infraestructura E2E (intencionado):** el stack E2E ejecuta con `SPA_SESSION_AUTH_ENABLED=true` y `SESSION_DRIVER=database`; el healthcheck de `web` usa `/up` porque `/` necesita la tabla `sessions` antes de migrar; el runner comparte la red de `web` (`network_mode: service:web`) y navegador, Vite y API quedan en `127.0.0.1`. Es infraestructura de pruebas necesaria para que la semántica de sitio y origen de la cookie (host-only, `SameSite=Lax`) coincida con la arquitectura real; con el runner en una red distinta (`http://web`) la cookie nunca se enviaría.

**Evidencia — frontend (Vitest):**
- Pasada de correcciones (público inmediato, `ProtectedRoute`, Navbar, Login, logout): Vitest focal 191 pasados (`authSession`, `client`, `AuthContext`, `ProtectedRoute`, `Navbar`, `Login`, `MatchDetails` y estados de restauración).
- Última ejecución completa: 813 pasados y 5 fallidos. Los 5 son los mismos fallos ajenos del compilador de Knowledge por el `knowledge/CLAUDE.md` versionado. La suite frontend **no** está en verde.
- Cubren: credenciales y cabeceras del cliente, CSRF sólo en peticiones mutantes, un único refresh/reintento ante `419` (concurrente compartido, sin bucle ni reintento de `/auth/csrf`), `401`/`403` inactivo/`403` ordinario, limpieza del token heredado, arranque anónimo sin `/auth/csrf`, login/registro/logout, fallo de logout, `BroadcastChannel` (logout, re-bootstrap, sin bucles, cierre del canal), contenido público con `/me` pendiente, reintento hacia autenticado o anónimo confirmado, y los estados `restoring`/`anonymous`/`authenticated`/`failed` de `ProtectedRoute`, Navbar y Login.
- Las expectativas de versión/fecha de LEG-003 en `LegalPage.test.jsx` y `scripts/legal/compiler.test.js` se actualizaron a 1.1.0 / 2026-10-03.

**Evidencia — Playwright:**
- Pasada de correcciones: 39/39 pasados en `auth-session`, `seo-accessibility`, `school`, `legal`, `dashboard-navigation` y `navigation-home-footer`, más los tres casos tocados de `mvp-smoke`.
- Flujo de `auth-session.spec.js`: arranque anónimo sin cookie ni `/auth/csrf`; contenido público pintado mientras `/me` está pendiente; `/login` con cookie válida sin mostrar el formulario; login real, recarga y `/player`; sin credencial en `localStorage`/`sessionStorage` y cookie HttpOnly; logout y redirección; registro con perfil y recarga completa; `403` de usuario inactivo; un refresh/reintento por `419`; logout y cambio de cuenta entre dos pestañas; API de administración con la cookie; inscripción de Escuela anónima y autenticada.
- Ejecución completa previa a las correcciones: 53 pasados, 7 fallidos y 18 no ejecutados. Cinco fallos son los specs obsoletos ajenos (dropdown CMS, `age_group` de Copa, `width`/`height` de la foto, `image/webp` de Sponsors y el locator duplicado de `mvp-smoke`, que aborta el bloque serial) y no se repararon; los otros dos (`legal`, `seo-accessibility`) eran de J3 y se resolvieron y verificaron después. La suite Playwright completa **no** está en verde.

**Evidencia — backend (focal; no se ejecutó una suite completa nueva):**
- Primera pasada de J3: `SpaSession*`, `SchoolEnrollmentApi` y `ProductionReadiness`, 57 tests.
- Tras las correcciones: `SpaSession*` y `SchoolEnrollmentApi`, 35 tests / 282 aserciones, incluido `SpaSessionSchoolEnrollmentTest` (anónimo y Bearer con el flag apagado, cabecera de sesión con el flag apagado → `403` sin guardar, sesión ausente/anónima/revocada/origen ajeno → no se guarda anónima, sesión válida → vincula al usuario, CSRF requerido). Pint y `php -l` en PASS.

**Legal:** `legal/cookies.md` (LEG-003) 1.1.0; `legal:build` regeneró únicamente `frontend/src/generated/legal/public-legal.json` y `legal:check` quedó en PASS.

**Aceptación manual real en staging — PASS** (commit `526cf7f369eabbc11e0c1b4cbbbda6ca8fec98c4`, `feat(auth): migrate SPA to cookie sessions`; sin incidencias observadas): navegación pública anónima; login por sesión SPA; estado autenticado tras Ctrl+F5/recarga; acceso a la zona protegida; mutación autenticada con CSRF; inscripción de Escuela autenticada; logout y rechazo posterior de la ruta protegida; inscripción de Escuela anónima; registro y flujo de perfil de jugador; sesión mantenida tras la recarga del registro; restablecimiento de contraseña que exige un nuevo login.

**Aceptación en producción — rollout y aceptación manual PASS, sin incidencias. Commit final `f7408d56c5f03b497dfe8179a06da846f0ad6655` (`docs(auth): record J3 staging acceptance`), que contiene el commit funcional `526cf7f369eabbc11e0c1b4cbbbda6ca8fec98c4`. Secuencia: (1) el backend J2 (`84f8b5099d3603eb69096c4293e463b4f71e72ef`) se promovió antes de forma independiente; (2) variables `SPA_SESSION_COOKIE=galotxas-spa-session` y `SPA_SESSION_AUTH_ENABLED=false`; (3) frontend Bearer anterior verificado; (4) `SPA_SESSION_AUTH_ENABLED=true`; (5) contrato SPA verificado: `GET /api/v1/auth/csrf` 200, `Access-Control-Allow-Origin: https://galotxesmonover.es` exacto, `Access-Control-Allow-Credentials: true`, cookie `galotxas-spa-session` `Secure`, `HttpOnly`, `SameSite=Lax`, `Path=/`, sin `Domain` (host-only), `Max-Age=7200` y `csrf_token` devuelto; (6) frontend Bearer verificado de nuevo con el flag activo; (7) promoción de J3; (8) Railway producción SUCCESS y (9) Vercel producción READY sobre `f7408d56c5f03b497dfe8179a06da846f0ad6655`; (10) smoke manual real: navegación pública, login por sesión SPA, estado autenticado tras Ctrl+F5, zona protegida, mutación reversible autenticada, `localStorage.token` y `localStorage.user` ausentes, logout, `/player` rechaza el acceso anónimo y redirige a login, y nuevo login correcto. `SCHOOL_ENROLLMENT_ENABLED` sigue en `false` en producción, por lo que no se realizó ninguna mutación de inscripción de Escuela allí (intencionado; el comportamiento autenticado y anónimo ya se aceptó en staging).**

**Estado:** J3 CLOSED / PASS (local, staging y producción). 5.7-J permanece ACTIVE; J4 es la siguiente subfase pendiente. Orden posterior conserva J → G → H → D → Q1.

## 5.7-J J4 — Retirada y limpieza de PAT Bearer legacy

**Secuencia de implementación y commits:**
- J4.1 `ee6331fe81b0771e69fc91b92f6c6c2be2fbe1c0` — `feat(auth): add legacy PAT usage report` (`auth:legacy-pat-report`, sólo lectura).
- J4.2/J4.3 `4f81553b1e25d42d703d179709b8886dccad43a5` — `feat(auth): gate legacy Bearer credentials` (gate de emisión y de aceptación, invariante de `deploy:check`).
- J4.4 `59a4cac078f04fa926ca61a37bba1c17840980e2` — `test(auth): remove first-party Bearer dependencies` (E2E de Copa a sesión SPA, eliminación de `test_api.js`, mantenimiento de `cup.spec.js`).
- J4.6 `5a72a602210fcae1caf959515383a1407dc1dba8` — `feat(auth): add safe legacy PAT purge` (`auth:purge-legacy-pats`, incluido el filtro defensivo de `tokenable_type` en el DELETE).
- J4.7 `bfeac1f0959cf395a17ae5b9f95e89b24cfa0574` — `feat(auth): finalize legacy Bearer retirement` (defaults `false/false`, ejemplos de entorno, limpieza de `localStorage` sólo de borrado).
- `main` y `develop` están en `bfeac1f` tras la promoción a producción. No hubo migración de esquema.

**Evidencia automatizada:**
- J4.1: comando de informe, 14 tests / 95 aserciones PASS.
- Gates Bearer: conjunto backend dirigido en el punto de implementación, 168 tests / 1106 aserciones PASS.
- Regresión backend previa al corte: suite completa 2164 passed / 20434 aserciones.
- J4.6, validación focal final tras el filtro defensivo del DELETE: 86 passed / 382 aserciones; `php -l`, Pint `--test` y `git diff --check` PASS.
- J4.7: la primera ejecución backend tras cambiar los defaults expuso 38 tests que dependían del default implícito anterior y ejercitan Bearer a propósito; se corrigieron habilitando explícitamente la compatibilidad en esos tests. No es una regresión de producto. Suite backend completa final: 2187 passed / 20529 aserciones / 0 failed. Subconjunto afectado tras Pint: 142 passed / 789 aserciones.
- Frontend: `authSession` 22 passed; `authSession` + `AuthContext` + `client` 72 passed; ESLint `e2e` + `src` PASS; `php -l` y Pint `--test` sobre los ficheros backend afectados PASS; `git diff --check` PASS; E2E dirigido `mvp-smoke` de limpieza de almacenamiento heredado PASS.
- **Limitación — Vitest completo:** 815 passed, 5 failed. Los 5 fallos son los mismos fallos previos conocidos del compilador de Knowledge por el `knowledge/CLAUDE.md` versionado. No se afirma Vitest completo en verde.
- **Limitación — E2E completo (observación de J4.4):** 57 passed, 5 failed, 19 not run. Los fallos eran problemas E2E obsoletos y previos fuera del alcance de la migración de autenticación. No se afirma E2E completo en verde; los flujos dirigidos `cup.spec` y `auth-session` pasaron tras su mantenimiento.

**Evidencia operativa — staging:**
- Línea base inicial de J4.1: 11 PAT de usuario, 0 creados y 0 usados desde el corte, todos históricos/legacy.
- Se creó y usó deliberadamente un PAT legacy de prueba del rollout: 12 PAT, 1 creado y 1 usado desde el corte.
- Transición controlada ejercitada: `true/true` → `false/true` → `false/false`. En `false/true`: login legacy 403, registro legacy 403 y el PAT existente seguía aceptado, como se esperaba. En `false/false`: `deploy:check` PASS, el mismo PAT rechazado con 401, emisión rechazada y la SPA operativa.
- Purga J4.6: dry-run con 12 PAT de usuario y 0 de otro `tokenable_type`; purga confirmada con 12 eliminados en un lote; informe posterior 0 PAT; nuevo dry-run 0 candidatos; smoke SPA final bajo `false/false` PASS.
- J4.7: Railway SUCCESS y Vercel READY sobre `bfeac1f`; smoke SPA PASS; comprobación manual de compatibilidad: con `localStorage.token`/`user` obsoletos insertados y recarga, ambos se eliminaron y la aplicación siguió operativa.

**Evidencia operativa — producción:**
- Línea base inicial: 63 PAT de usuario, 0 creados desde el corte de J3 (2026-10-03T14:54:46Z), 5 usados desde ese corte y 5 con `last_used_at` ≤ 24 h; 62 de usuarios activos y 1 sin usuario; los 63 con nombre `api-token`. El código J4 previo al endurecimiento final se promovió con la compatibilidad inicialmente abierta.
- Observación temporal del 2026-10-04 (usados desde): 00:00Z 2; 06:00Z 2; 12:00Z 2; 14:00Z 1; 15:00Z 0. No se creó ningún PAT en esas ventanas.
- `false/true`: `deploy:check --allow-live-features` PASS; login legacy 403; registro legacy 403; flujo de login SPA PASS; informe desde 2026-10-04T15:14:16Z con 0 creados y 0 usados.
- `false/false` (estado final): `deploy:check --allow-live-features` PASS; `/me` con Bearer 401; login/registro legacy 403/403; smoke SPA PASS; dry-run 63 PAT de usuario y 0 de otro `tokenable_type`; purga confirmada con 63 PAT de usuario eliminados en un lote, 0 restantes y 0 de otro tipo; informe posterior 0 PAT, 0 creados, 0 usados; nuevo dry-run 0 candidatos. No se afirma que una copia de seguridad se reverificara específicamente justo antes de esta purga: esa confirmación no forma parte de la evidencia registrada de J4.
- J4.7 en producción: `main` y `develop` en `bfeac1f0959cf395a17ae5b9f95e89b24cfa0574`; Railway producción SUCCESS y Vercel producción READY sobre `bfeac1f`; `deploy:check --allow-live-features` PASS; informe de PAT legacy 0; dry-run de purga 0; smoke de navegador final PASS (login → Mi Panel → Ctrl+F5 → logout → `/player` redirige a login → nuevo login); `localStorage` sin `token` ni `user`. No se requieren más cambios de flags de autenticación.

**Sin migración de esquema** en J4. `HasApiTokens`, `personal_access_tokens` y las rutas legacy permanecen intencionadamente.

**Estado final:** J4 CLOSED / PASS. 5.7-J CLOSED / PASS. NEXT 5.7-G. Orden restante G → H → D → Q1.

## 5.7-G — G1–G2: contrato y writer de Liga (validación local)

`GenerateLeagueScheduleServiceTest` consulta directamente las filas de `rounds`
persistidas por el servicio, sin filtrar por clasificación y sin depender de
`RoundFactory` para probar el writer. Comprueba:

- generación inicial de nueve jornadas con `league/league/matchday`;
- generación y regeneración de dos categorías con tres y cinco jornadas,
  clasificación canónica en todas y eliminación de las rondas anteriores;
- reemplazo temporal de `league/NULL/NULL` sin historia por tres rondas
  canónicas, conservando el caso de horarios legacy solapados;
- rechazo de regeneración ante cada stage de Copa (`semifinal`, `final`,
  `third_place`), con snapshots completos de rondas y partidos sin cambios.

Se ampliaron tres tests existentes y se añadió uno parametrizado con tres
escenarios. No se encontró dependencia accidental de NULL en las rondas nuevas
del servicio; los NULL del fixture legacy son deliberados y se conservan.

Comandos desde la raíz, con el runner Docker/MariaDB aislado del proyecto:

```bash
bash backend/scripts/run-tests.sh --filter='GenerateLeagueScheduleServiceTest'
bash backend/scripts/run-tests.sh --filter='(LeagueOfficializationReadiness|GenerateCupService|Cup.*|PublicCupScheduleApi|OfficialResultMutationGuard)Test'
bash backend/scripts/run-tests.sh
backend/vendor/bin/pint --test backend/app/Services/GenerateLeagueScheduleService.php backend/tests/Feature/GenerateLeagueScheduleServiceTest.php
php -l backend/app/Services/GenerateLeagueScheduleService.php
php -l backend/tests/Feature/GenerateLeagueScheduleServiceTest.php
git diff --check
```

Resultados:

- Prueba previa al arreglo: 6 fallos y 28 PASS, 98 aserciones. Los seis fallos
  detectaron exactamente `league/NULL/NULL` frente al valor canónico esperado.
- Foco del writer tras el arreglo y Pint: **34 PASS / 198 aserciones**.
- Readiness de Liga, Copa y guards: **140 PASS / 878 aserciones**. El filtro
  también incluyó regresiones de ocupación y concurrencia de Liga/Copa.
- Suite backend completa tras Pint: **2192 PASS / 20621 aserciones / 164,27 s**.
- Pint limitado a los dos PHP afectados, `php -l` y `git diff --check`: **PASS**.

El runner prepara el esquema de su MariaDB efímera de pruebas. No se ejecutaron
migraciones operativas sobre desarrollo, staging ni producción, ni se
auditaron o modificaron datos remotos. Esta evidencia corresponde sólo a G1–G2;
no acredita la normalización de datos legacy ni cierra el resto de 5.7-G.

## 5.7-G — G3 read-only y G4: migración de metadatos legacy

**G3 acreditado en staging:** MariaDB **11.4.12**, **12 rondas totales**,
**9 Liga legacy exactas `league/NULL/NULL`**, **0 Liga canónica**,
**3 Copa canónicas** y **0 formas ambiguas/desconocidas**. Las nueve legacy
están en una sola categoría (`category_id=2`), jornadas 1–9. Los conteos e IDs
son evidencia del entorno auditado; no se hardcodean como condición de G4.
Durante la implementación local de G4 no se repitió esa auditoría ni se
accedió a bases remotas. La ejecución posterior en staging se documenta abajo.

`RoundMetadataNormalizationMigrationTest` inserta las formas de ronda
directamente en MariaDB y ejecuta manualmente `up()` de la nueva migración.
Usa snapshots de todos los atributos para acreditar:

- normalización del legacy exacto en distintas categorías, sin inferir desde
  nombre u orden, y preservación de Liga canónica y los tres stages de Copa;
- dataset canónico sin legacy idempotente y tabla vacía válida;
- rechazo de 19 formas ambiguas, incluidas las parciales con NULL, un tipo
  desconocido, strings vacíos, mayúsculas y espacios finales. Cada dataset
  contiene también legacy normalizable y rondas canónicas: no se ejecuta
  ningún UPDATE y el snapshot completo se conserva;
- diagnóstico con conteo total y muestra ordenada limitada a diez IDs;
- rollback real en MariaDB ante discordancia entre legacy detectadas y
  actualizadas, o ante legacy/ambigüedad introducida después del UPDATE;
- rechazo explícito de `down()` con `forward-only`, preservando los datos.

La migración sólo modifica `phase/stage` del legacy exacto dentro de una
transacción y verifica cero legacy y cero ambiguas antes de confirmar. No
añade DDL, CHECK ni NOT NULL, ni modifica las migraciones históricas,
readiness, regeneración, modelos, API o frontend. El conocimiento canónico
de `knowledge/` no es fuente de esta clasificación deportiva.

**G4 staging: CLOSED / PASS. G4 production: CLOSED / PASS.
G4 global: CLOSED / PASS.** Las ejecuciones independientes de ambos entornos
se documentan abajo. **G5: PENDING; 5.7-G completo: EN CURSO / OPEN.** La
tolerancia legacy sigue presente en código; su retirada controlada corresponde
a G5, con la normalización de ambos entornos ya acreditada.

Validación local con el runner habitual y MariaDB efímera aislada:

```bash
bash backend/scripts/run-tests.sh --filter='RoundMetadataNormalizationMigrationTest'
bash backend/scripts/run-tests.sh --filter='(GenerateLeagueScheduleService|LeagueOfficializationReadiness|CupOfficializationReadiness|GenerateCupService|OfficialResultMutationGuard|VenueOccupancyConcurrency)Test'
bash backend/scripts/run-tests.sh
backend/vendor/bin/pint --test backend/database/migrations/2026_11_05_000000_normalize_league_round_metadata.php backend/tests/Feature/RoundMetadataNormalizationMigrationTest.php
php -l backend/database/migrations/2026_11_05_000000_normalize_league_round_metadata.php
php -l backend/tests/Feature/RoundMetadataNormalizationMigrationTest.php
git diff --check
```

- Suite focal nueva: **27 PASS / 160 aserciones / 1,42 s**.
- Focos relacionados de Liga/Copa, readiness, guards y concurrencia de
  regeneración: **133 PASS / 801 aserciones / 15,15 s**.
- Suite backend completa: **2219 PASS / 20781 aserciones / 166,63 s**.
  Ejecutada antes del ajuste exclusivamente de formato de Pint en el test
  nuevo (espacios de negación y cuerpo de una arrow function).
- Pint `--test` final sobre los dos PHP afectados: **PASS**. La primera
  comprobación detectó esos ajustes de formato y se corrigieron con Pint
  limitado a los mismos archivos.
- Repetición focal tras Pint: **27 PASS / 160 aserciones / 1,31 s**.
- `php -l` de ambos PHP y `git diff --check`: **PASS**.

La inicialización interna de los traits de Laravel sobre la base efímera del
runner está autorizada. La validación incremental de G4 se realiza con los
datasets insertados y la llamada manual a `up()`; no se sustituye por recrear
el esquema. No se invocan comandos destructivos manuales ni rollbacks de
migraciones sobre bases persistentes o remotas.

### G4 — Ejecución y validación en staging (CLOSED / PASS, 2026-11-06)

Staging desplegó el commit
`221688fa628983f52be727e2a7f392a8588063fe`
(`fix(competition): normalize legacy league round metadata`). La migración
`2026_11_05_000000_normalize_league_round_metadata` estaba en estado
`Pending` antes de ejecutarla y quedó registrada como **`[15] Ran`**.

Se activó maintenance mode antes de la mutación para congelar writers y se
mantuvo hasta validar el postflight. La aplicación volvió a estar live después
de esa validación. Estado final de Laravel: Environment `staging`, Database
`mariadb`, Queue `sync` y Maintenance Mode **`OFF`**.

**Preflight final y postflight:**

| Clasificación | Antes | Después |
| --- | ---: | ---: |
| `total` | 12 | 12 |
| `canonical_league` | 0 | 9 |
| `legacy_league` | 9 | 0 |
| `canonical_cup` | 3 | 3 |
| `ambiguous_or_unknown` | 0 | 0 |

Las nueve legacy exactas eran los IDs **10–18**, `category_id=2`, nombres
`Jornada 1` a `Jornada 9`, con `type=league`, `phase=NULL` y `stage=NULL`.
Tras la migración esos mismos IDs quedaron en **`league/league/matchday`**.
Las tres rondas de Copa se preservaron sin cambios:
`cup/cup/semifinal`, `cup/cup/final` y `cup/cup/third_place`. No quedó ninguna
fila `league/NULL/NULL` ni apareció ninguna forma ambigua o desconocida.

**Backup previo a la mutación:** se creó un dump lógico comprimido de MariaDB
antes de ejecutar la migración y se cifró mediante GPG simétrico AES-256.

- Dump original:
  `galotxas-staging-pre-5.7-G4-20261106T051623Z.sql.gz`.
  SHA-256 del dump comprimido:
  `aeeaa91102bf547eeba6ea3b9d6be570b062406c294f4c2e1bd791589588affb`.
- Copia cifrada externa:
  `galotxas-staging-db-backup-2026-11-06T05-16-23Z-pre-5.7-G4.sql.gz.gpg`,
  **46632 bytes**. SHA-256 del archivo cifrado:
  `2fae26cbc10f76897e37e930acefb04f7b2c16d4c3b71a739458ede1460e5ce4`.
  Se verificó contra la copia cifrada local: ambos SHA-256 coincidieron
  exactamente. Existe una copia cifrada externa verificada por checksum.

**Aplicación selectiva**, con mantenimiento activo y backup previo:

```bash
php artisan migrate --path=database/migrations/2026_11_05_000000_normalize_league_round_metadata.php --force
```

Esta ejecución acredita **5.7-G4 en staging: CLOSED / PASS**. La ejecución
independiente de producción se registra a continuación; la tolerancia legacy
de readiness/regeneración sigue presente hasta su retirada controlada en G5.

### G4 — Ejecución y validación en producción (CLOSED / PASS, 2026-11-07)

**Auditoría previa independiente, read-only:** producción tenía **69 rondas**,
**0 Liga canónica**, **69 Liga legacy exactas `league/NULL/NULL`**,
**0 Copa canónicas** y **0 formas ambiguas/desconocidas**. Las 69 filas se
repartían entre nueve categorías; no había formas no soportadas.

**Freeze continuo de writers:** la configuración productiva era
`app.maintenance.driver=cache`, `app.maintenance.store=database`,
`cache.default=database`, `queue.default=sync` y scheduler desactivado.
Se ejecutó `php artisan down` y se verificó Maintenance Mode `ENABLED`.
Se identificó dinámicamente el master PHP-FPM y se le envió `SIGQUIT` para
parada graceful; se comprobó la desaparición completa de master y workers,
con Nginx todavía activo. Tras el drenaje, el preflight FINAL bajo freeze
confirmó `active_innodb_transactions=0`, `other_connections=0` y
`event_scheduler=OFF`. Los conteos y las nueve categorías coincidieron con
la auditoría previa: 69 legacy exactas y cero canónicas o ambiguas.

**Backup previo a la promoción:** se creó un dump lógico consistente de
MariaDB, validado como no vacío, con cabecera legible de `mariadb-dump`,
cliente MariaDB **11.4.12** y base `galotxas`. `gzip -t`: **PASS**.

- Dump comprimido:
  `galotxas-production-pre-5.7-G4-20261107T155036Z.sql.gz`, aproximadamente
  **93 KiB**. SHA-256:
  `e91d5764ad9eafcf2127063ada4efdff5491cd222ef4068391fe39454b9a6bb6`.
- Cifrado mediante GPG simétrico AES-256. Copia cifrada externa:
  `galotxas-production-db-backup-2026-11-07T15-50-36Z-pre-5.7-G4.sql.gz.gpg`,
  **94563 bytes**. SHA-256:
  `f45cddd2277b9dbb51477eecaf39e722df6e485f06123080ad32690917f428a1`.
  La comprobación `gpg --decrypt ... | gzip -t` terminó con **exit 0**.
  El SHA-256 de la copia externa almacenada coincidió exactamente con el
  archivo cifrado local; existe una copia cifrada externa verificada por checksum.

**Promoción y mantenimiento compartido:** sólo después del freeze, preflight
final, backup, cifrado, copia externa y checksums se publicó el candidato
`3e41e1beef0db5bad7c7ef029b134add21838e68`
(`merge(competition): promote league round metadata normalization`), con padres
`cbab28cc97adabac3301e1fcfbd2af32eb098d47` y
`922a5189d8d98c70491f995a20e9bd82526adad6`.
El deployment Railway `e48376ba-1204-4b16-b8e5-8023adbe1105` terminó
**SUCCESS** y el anterior quedó retirado después de activar el nuevo.

Tras reemplazar el contenedor se verificó Environment `production`,
`RUNTIME_SHA=3e41e1beef0db5bad7c7ef029b134add21838e68`, Maintenance Mode
**`ENABLED`** y la migración G4 todavía `Pending`. El mantenimiento almacenado
en MariaDB sobrevivió al deployment: no hubo ventana con writers abiertos
entre deployment y migración.

**Migración selectiva**, con mantenimiento activo:

```bash
php artisan migrate --path=database/migrations/2026_11_05_000000_normalize_league_round_metadata.php --force
```

Resultado **`DONE`**; estado posterior **`[12] Ran`**. No se ejecutaron otras
migraciones.

**Preflight final y postflight antes de reabrir writers:**

| Clasificación | Antes | Después |
| --- | ---: | ---: |
| `total` | 69 | 69 |
| `canonical_league` | 0 | 69 |
| `legacy_league` | 69 | 0 |
| `canonical_cup` | 0 | 0 |
| `ambiguous_or_unknown` | 0 | 0 |

Distribución coincidente en auditoría previa, preflight final y postflight:

| `category_id` | Antes (legacy exactas) | Después (Liga canónicas) |
| --- | ---: | ---: |
| 1 | 9 | 9 |
| 2 | 7 | 7 |
| 3 | 9 | 9 |
| 4 | 9 | 9 |
| 5 | 9 | 9 |
| 6 | 5 | 5 |
| 7 | 7 | 7 |
| 8 | 9 | 9 |
| 9 | 5 | 5 |

Se verificaron las mismas **69 filas**, todas con `type=league`, `phase=league`
y `stage=matchday`. Se conservaron IDs, categorías, nombres, `order`,
`created_at` y `updated_at`; ambos timestamps permanecieron en
`2026-09-28 14:35:34`. El postflight confirmó de nuevo
`active_innodb_transactions=0` y `other_connections=0`.

**Readiness y reapertura:** con el SHA runtime exacto, G4 **`[12] Ran`** y
Maintenance Mode **`ENABLED`**, se ejecutó
`php artisan deploy:check --allow-live-features`: **PASS**, todas las
comprobaciones `OK` (environment, debug, application key, URLs, MariaDB,
conexión DB, migraciones, CORS, sesión SPA, Bearer legacy, cookies, cache,
queue, logs, proxy, filesystem, identidad de menores, scheduler y correo).
Después se ejecutó `php artisan up`: Environment `production`, Maintenance
Mode **`OFF`** y G4 **`[12] Ran`**. Smoke externo:
`GET https://api.galotxesmonover.es/up` → **HTTP/2 200, OK**.

Estado externo final de Railway: `backend-production` **Online**, deployment
**SUCCESS**, **1/1 réplica running**, **0 warnings**, **0 criticals**,
**0 deployments fallidos recientes** y **0 pending work**.

**5.7-G4 production: CLOSED / PASS. 5.7-G4 global: CLOSED / PASS**, junto al
cierre previo de staging. Staging y producción tienen **0 legacy y 0 ambiguas**;
se cumplen las condiciones de datos para abordar G5. **G5: PENDING**: falta
implementar la retirada controlada de la tolerancia legacy `league/NULL/NULL`.
**5.7-G completo: EN CURSO / OPEN** hasta cerrar G5.

## G0.1 — Protección local del histórico frente a borrados de participantes

Implementación local pendiente de revisión; sin despliegue de staging ni
producción. Contrato: `01-domain.md`, «Borrado administrativo de participantes
con historia (G0.1)».

`CompetitiveParticipantDeletionTest` y
`CompetitiveParticipantDeletionConcurrencyTest` añaden 76 casos de regresión:

- borrado de inscripción individual, equipo, jugador individual o miembro de
  dobles y entradas mediante el servicio, en los seis estados de partido;
- referencias como visitante o sólo como ganador; conservación exacta de
  partidos, reportes, reprogramaciones, miembros e identidad competitiva;
- autoría de reportes y reprogramaciones sin participación actual, también por
  el borrado de un usuario cuyo jugador fue revinculado;
- precedencia del guard oficial de Liga/Copa y conservación de referencias
  históricas reabiertas, incluso sin entradas vivas;
- referencias legacy de un equipo desde otra categoría, permisos, rechazo JSON
  controlado y eliminaciones seguras de registros sin uso;
- referencias de partido sin autoría en el mismo fixture, para inscripción,
  equipo, jugador, miembro, compañero que no reportó y entradas, con partidos
  `scheduled` intactos y `validated`, incluido un 10-0 legítimo de individuales
  que se conserva exacto;
- rechazo del borrado de miembros de un equipo sin uso, con y sin entrada,
  hasta eliminar antes el equipo; equipo huérfano sin categoría ni entradas que
  no bloquea; precedencia del guard oficial sobre ese aviso;
- autoría `submitted_by` y `validated_by` de partidos, por separado, que impide
  borrar un usuario sin jugador, reportes ni reprogramaciones, y que deja de
  bloquear al retirarse la referencia;
- tres carreras reales entre procesos sobre MariaDB: partido nuevo en categoría
  conocida, participación en categoría nueva y reporte sin membresía, todos
  confirmados después de la consulta inicial del borrado. El borrado conserva
  la historia y aborta sin adquirir locks de categorías en orden inverso.

Validación del candidato con la remediación de la revisión independiente,
mediante `bash backend/scripts/run-tests.sh` y el runner Docker/MariaDB aislado:
**2.295 tests / 21.160 aserciones, PASS, exit 0, 171,69 s**. Una ejecución
completa anterior falló sólo en
`BackfillReconciliationCoordinatorTest::test_resolved_terminal_run_retry_is_a_no_op_without_a_new_attempt`
con `LockBusy`. Ese test no comparte código con G0.1. La causa sospechada, no
demostrada, es que `AdvisoryLockHandle::close()` libera `GET_LOCK` sólo
desconectando y que, si MariaDB cierra la sesión de forma asíncrona, un
`GET_LOCK(…, 0)` inmediato puede devolver `0`. La clase aislada (33 tests) y la
repetición completa pasaron sin cambios; queda como inestabilidad intermitente
conocida, pendiente de diagnóstico y fuera de G0.1. Las suites de participantes, integridad de entradas, protección
oficial, avatares y borrado de la jerarquía pasan. Pint dirigido (`--test`),
`php -l` sobre los PHP afectados y `git diff --check`: PASS.

`PlayerController::destroy()` sólo fija READ COMMITTED cuando abre la
transacción raíz. Rechazar una transacción ambiental, como hace
`VenueDeletionService`, rompería los tests HTTP que usan `RefreshDatabase`, de
modo que la limitación queda documentada: un llamador con transacción propia
debe garantizar esa visibilidad. Sólo las carreras entre procesos
(`DatabaseTruncation`) ejercitan READ COMMITTED real; cubren commits previos a
la adquisición de locks, mientras que la exclusión posterior descansa en los
locks de fila y en los locks compartidos de las claves foráneas sobre el
jugador bloqueado.

No se ejecutaron migraciones fuera de testing ni operaciones sobre datos de
desarrollo, staging o producción. No cambian las FK: el SQL directo y los
borrados que omiten los servicios siguen fuera de la garantía de G0.1.

## G0.2a — Persistencia e integridad de retiradas

Implementación local pendiente de revisión; sin despliegue de staging ni
producción y sin ningún flujo que cree retiradas. Contrato: ADR-062 y
`01-domain.md`, «Retirada competitiva de participantes: persistencia (G0.2a)».

`CategoryEntryWithdrawalPersistenceTest` (44 casos) y
`CategoryEntryWithdrawalMigrationTest` (16 casos, `DatabaseTruncation`) cubren
sobre MariaDB:

- reglas `ON DELETE` exactas, índices `UNIQUE` y `CHECK` con nombre; ninguna
  fecha de retirada en `category_entries` ni columna nueva en `game_matches`;
- preflight que aborta, sin crear tablas ni modificar filas, ante entradas
  `withdrawn` sin evidencia; conservación exacta de entradas `approved` y
  `pending` al crear las tablas; segunda ejecución rechazada y `down()`
  forward-only;
- unicidad de una retirada por entrada y de una fila de evidencia por partido
  (`1062`); motivo en blanco, incluido sólo con tabuladores, y huella corta,
  mayúscula o no hexadecimal (`4025`); once combinaciones incoherentes de
  acción y estado previo (`4025`); `postponed` y actores reales válidos;
- claves foráneas desconocidas (`1452`) y `RESTRICT` del actor, de los actores
  de resultado preservados y del miembro afectado (`1451`);
- entrada retirada sin partidos, con estado y retirada, sólo estado o sólo
  retirada, protegida en los borrados de inscripción, equipo, jugador y entrada
  de individuales y dobles (18 casos) sin alterar ninguna tabla;
- ganador previo legacy incoherente, miembro afectado incoherente rechazado por
  el guard antes que la FK, y usuarios actor, `previous_submitted_by` y
  `previous_validated_by` rechazados con flash y `409` JSON;
- el flujo de inscripción no reutiliza ni duplica una entrada retirada, y el
  borrado de categoría conserva su cascada también con evidencia
  `legacy_annulled` y `not_played`.

Evidencia inicial registrada antes de la remediación de la revisión independiente,
con el runner Docker/MariaDB aislado: suites dirigidas de
retiradas, G0.1, integridad de entradas y borrados protegidos, **162 tests / 812
aserciones, PASS**; suite completa, **2.343 tests / 21.319 aserciones, PASS,
exit 0, 184,30 s**. Pint dirigido (`--test`), `php -l` sobre los PHP afectados y
`git diff --check`: PASS. El intermitente `LockBusy` documentado en G0.1 no se
reprodujo en esta ejecución y sigue pendiente de diagnóstico.

No se ejecutaron migraciones fuera de testing ni operaciones sobre datos de
desarrollo, staging o producción. El invariante entre la entrada `withdrawn` y
su única retirada no tiene garantía de base de datos; su prueba corresponde al
servicio de G0.2b.

### Remediación de la revisión independiente — 2026-11-09

Se corrigió la ventana entre `CREATE TABLE` y `ALTER TABLE ... COMMENT`: cada
tabla nace con el marcador y un token aleatorio propio de la ejecución en el
mismo `CREATE`. La limpieza exige la coincidencia exacta de ese token y conserva
las tablas ajenas, sin marcador o de otro intento. Si también falla la limpieza,
la excepción informa de recuperación manual y conserva el fallo original como
causa. Procedimiento autorizado y límites: `01-domain.md`, «Recuperación de una
migración G0.2a interrumpida».

Los doce casos nuevos se ejecutan contra MariaDB aislada, sin transacción
envolvente para el DDL:

- integración real: el evento de cada `CREATE` comprueba que el comentario ya
  está persistido antes de cualquier `ALTER`; una colisión real de nombre de FK
  produce `1005`, limpia las dos tablas propias y permite el reintento con los
  índices, FK y `CHECK` esperados;
- fallos simulados mediante `beforeExecuting`, con DDL y limpieza reales:
  excepción antes del primer `CREATE`, en la primera FK con la primera tabla
  creada, y en cada `CHECK` con ambas tablas creadas. Se comprueban ausencia de
  restos, conservación de entradas y reintento completo, también usando la
  misma instancia de migración;
- concurrencia simulada mediante un hook: otra tabla aparece entre preflight
  y `CREATE`, para cada nombre, sin marcador o con token ajeno. La colisión
  `1050` es real de MariaDB; las filas y el comentario ajenos se conservan y
  sólo se limpian tablas propias;
- tabla sin marcador ya presente antes del preflight: esquema y filas
  conservados; fallo de `CHECK` y de `DROP` simulados: tablas parciales
  conservadas y reintento rechazado para exigir recuperación manual.

Estas inyecciones no simulan una caída real de MariaDB, pérdida de red ni
terminación del proceso. No acreditan recuperación automática ante esos casos.
ADR-062 también se corrigió: la readiness actual puede aceptar un retirado sin
partidos si los restantes `approved` forman una competición válida. G0.3
definirá la política definitiva; no cambió código de readiness.

Ejecuciones de esta remediación mediante `backend/scripts/run-tests.sh`, con
Docker y MariaDB 11.4 aislada:

- `--filter='CategoryEntryWithdrawal(Migration|Persistence)Test'`: **60 tests /
  261 aserciones, PASS, exit 0, 2,72 s**;
- `--filter='(CategoryEntryWithdrawal(Migration|Persistence)|CompetitiveParticipantDeletion(Concurrency)?|CategoryEntry(Service|IdentityMigration|Concurrency))Test'`:
  **183 tests / 822 aserciones, PASS, exit 0, 8,48 s**;
- suite completa, sin filtro: **2.355 tests / 21.421 aserciones, PASS, exit 0,
  169,61 s**.

Pint dirigido a los ocho PHP de G0.2a (`--test`) y `php -l` sobre esos ocho
archivos, `git diff --check` y revisión UTF-8/LF, nueva línea final y ausencia de
espacios finales en los once archivos G0.2a, incluidos los no seguidos:
**PASS**. La ejecución inicial sin acceso al socket Docker fue
rechazada por permisos antes de arrancar las pruebas; las ejecuciones anteriores
se realizaron después con acceso autorizado al runner aislado.

No se ejecutaron migraciones sobre bases de desarrollo, staging o producción,
ni se hicieron operaciones Git de escritura o despliegues. Los cambios de la
remediación se limitan a la migración, su suite y `01-domain.md`, `05-testing.md`
y ADR-062 en `07-decisions.md`; se conserva el resto del árbol G0.2a previo.

## G0.2b — Servicio interno de retirada transaccional

Implementación local pendiente de revisión independiente, sin despliegue ni
llamador operacional. Contrato: ADR-062 y `01-domain.md`, «Servicio interno
transaccional (G0.2b)». No se ha activado la funcionalidad de retiradas.

Pruebas focales en MariaDB 11.4 aislada:

- `CategoryEntryWithdrawalServiceTest`: individuales y dobles, ambos miembros
  posibles y miembro desconocido; retirada sin fixtures; confirmación única de
  varios `scheduled`/`postponed`; conservación de cancelaciones previas sin
  evidencia inventada, incluso al retirarse después el rival; conservación de
  entradas, inscripciones, equipos, miembros, reportes y reprogramaciones.
- Propuestas futuras, pasadas y sin fecha para ambos estados, con declaración
  colectiva obligatoria y acreditación adicional de verificación especial
  para pasados/sin fecha. Una propuesta mixta se confirma de una vez, con el
  conjunto completo derivado en backend; se rechazan omisiones y declaraciones
  incompletas o contradictorias.
- Conservación íntegra de resultados genuinos, incluidos 10-0, y reportes
  históricos de conflictos resueltos por validación; anulación legacy sólo
  seleccionada explícitamente, con estado/tanteos/ganador/actores previos
  tipados, incluidos actores nulos, sin inferir valores ausentes.
- Bloqueo de `submitted`, `under_review`, resultados parciales, ganadores y
  coordenadas incoherentes y autoría residual de resultado,
  reportes sin resolver o con autoría ajena al lado y solicitudes pendientes o
  inconsistentes; Copa aun sin partidos; guard oficial de Liga y Copa.
- Hora civil Madrid con `app.timezone = UTC`: invierno/verano, medianoche con
  fecha UTC distinta, justo antes/en/después del inicio y fechas válidas junto
  a los cambios CET/CEST. Se comprueban hora ISO/offset, clasificación y valor
  crudo de base de datos sin alterar el almacenamiento. El cambio de futuro a
  pasado invalida el digest, incluso sin escrituras entre preview y confirm.
- Preview sin escrituras: dos lecturas idénticas con futuros/pasados/sin fecha,
  selección legacy y una solicitud bloqueante; snapshot de 14 tablas idéntico,
  sin DML, DDL ni `FOR UPDATE` en las consultas observadas.
- Identidad/categoría/modalidad, estado de entrada e inscripción, pertenencia
  del miembro y composición de pareja; equipo legacy con categoría ajena;
  discrepancias entre `withdrawn` y existencia de retirada; administrador
  activo, motivo y confirmación obligatorios, conjuntos incompletos/adicionales/
  duplicados, digest caducado y selección legacy distinta de la previsualizada.
- Estabilidad del digest y rechazo tras cambiar tanteos, ganador, actores,
  reportes, solicitudes, rondas, fixtures, entradas, equipo o miembros;
  reintento exacto sin duplicar retirada/evidencia y reintentos incompatibles.
- Fallo inyectado en la **segunda** escritura de evidencia: revierte la primera
  evidencia, el partido ya cancelado y la retirada, sin alterar el resto de la
  historia ni el estado original de la entrada, también tras acreditar una
  propuesta mixta pasada/sin fecha.
- `CategoryEntryWithdrawalConcurrencyTest` y su worker dedicado: cinco carreras
  reales con procesos PHP distintos y espera observada en el `FOR UPDATE` de
  categoría de MariaDB. Un primer writer mantiene su transacción abierta;
  el segundo establece además un snapshot externo anterior al commit. Tras
  liberar el primero, el segundo observa el resultado validado, reporte u
  oficialización nuevos y rechaza la confirmación, devuelve la retirada ya
  creada en un reintento idéntico o rechaza el reintento de motivo distinto.

Comando focal oficial:

```bash
bash backend/scripts/run-tests.sh --filter='CategoryEntryWithdrawal(Service|Concurrency)Test|CompetitionScheduleDateTimeContractTest'
```

Evidencia de la implementación inicial, **anterior a la revisión independiente
y a esta remediación**: focal 70 tests / 322 aserciones / 3,43 s y suite backend
completa 2.425 tests / 21.743 aserciones / 168,38 s, ambas PASS. Esta evidencia
no acreditaba la interpretación local de fechas ni el contrato aprobado para
pasados/sin fecha, corregidos en la remediación.
Las primeras ejecuciones detectaron fixtures con estado aleatorio de la factory
y comparaciones entre modelos recién insertados y recargados; se corrigieron
los datos/comparaciones de prueba antes del resultado final.

Validación focal final de la remediación de revisión independiente:
**99 tests / 756 aserciones / 5,09 s — PASS**, incluyendo los siete tests del
contrato de fechas de competición y las cinco carreras G0.2b originales sin
modificar. Cubre seis combinaciones de estado/fecha, trece límites temporales,
confirmación mixta, caducidad por paso del tiempo, preview sin escrituras,
rollback tras la acreditación especial y persistencia de bloqueos aun con ambas
declaraciones afirmadas. Los reintentos de propuestas originalmente futuras
siguen siendo idempotentes cuando se convierten en pasadas; los que requirieron
acreditación especial no la omiten en el reintento.

Suite backend completa posterior a la remediación mediante
`bash backend/scripts/run-tests.sh`, sobre MariaDB aislada y con salida 0:
**2.447 tests / 22.034 aserciones / 192,76 s — PASS**, sin fallos ni advertencias
del runner.

Pint dirigido (`--test`) y `php -l` de los cinco PHP afectados: PASS.
`git diff --check` y comprobación explícita de UTF-8, LF, ausencia de BOM y
espacios finales, incluidos archivos nuevos sin seguimiento: PASS.

**Límite de G0.2b (cubierto por G0.2c más abajo):** sus locks serializan esta
operación, pero por sí solos no impiden escrituras futuras tras su commit.
G0.2c debe añadir guards de retirada
a todos los writers de resultados/reportes/reprogramaciones y probar el orden
inverso de las carreras (retirada confirma primero, writer intenta escribir
después). La prueba de snapshot externo acredita lecturas actuales de filas
mutables, no renueva el snapshot de modalidad/campeonato de una transacción
ambiental `REPEATABLE READ`; el requisito del llamador está documentado en
`01-domain.md`. G0.3 y G0.4 siguen pendientes; no se han cambiado rankings,
oficialización, rutas, comandos ni presentación.

**Dependencia obligatoria G0.4:** las solicitudes de reprogramación pendientes
y los reportes huérfanos que persisten fuera de un partido resuelto pueden
impedir la retirada sin que exista hoy una vía administrativa segura para
cerrar esas incidencias. Las pruebas preservan el bloqueo y toda su evidencia,
incluso cuando ambas declaraciones de confirmación son verdaderas. G0.4 debe
aportar su resolución administrativa auditada, sin resultados inventados ni
destrucción de reportes o trazabilidad. G0.2b no implementa ese mecanismo.


## G0.2c — Protección de writers tras retirada

Implementación local pendiente de revisión independiente; sin despliegue ni
activación operacional. Contrato y auditoría completa de llamadores:
`01-domain.md`, «Protección de writers tras la retirada (G0.2c)» y ADR-062.
No modifica el digest, la semántica ni las pruebas originales de G0.2b.

Pruebas añadidas:

- `CompetitionWithdrawalWritersTest`: matriz de seis operaciones de servicio
  (edición admin, validación, conflicto, reporte, propuesta y confirmación de
  reprogramación) con individuales/dobles y tres clases de historia
  (`not_played`, resultado genuino preservado y `legacy_annulled`). Compara
  snapshots completos de nueve tablas antes/después del rechazo, incluidos
  autores, reportes, solicitudes, equipos/miembros y evidencia tipada. Los
  resultados genuinos se crean mediante los dos reportes reales del servicio
  (10-0 individual / 12-0 dobles) y se conservan íntegros.
- Lado retirado visitante, ambos lados y ambos miembros de la pareja;
  cancelaciones por retirada imposibles de reabrir y cancelación ordinaria
  todavía editable. Registros de retirada y evidencia por partido protegen
  independientemente del estado vivo deliberadamente incoherente.
- Liga genera sólo con los aprobados restantes tras retirada sin fixtures,
  tanto en individuales como en dobles; sus reemplazos no destruyen evidencia.
  Copa bloquea semifinales y finales con retiradas; el borrado conserva la
  evidencia incluso con coordenadas/estado vivos manipulados en la fixture.
- Solicitud pendiente anterior sigue bloqueando retirada y no se elimina;
  propuestas/confirmaciones posteriores tampoco sobrescriben esa evidencia en
  un estado legacy incoherente. Las dos solicitudes validadas por servicios
  reales sobreviven a la retirada. No implementa la resolución de G0.4.
- Entrada retirada sin partidos no reutilizable ni borrable; miembros de
  dobles no reasignables mediante el alta administrativa existente ni mediante
  `CategoryEntryService::createForTeam` sin comprobaciones del controlador.
  La creación fallida revierte también el nuevo equipo y sus miembros. Fallos de
  FK 1452 en reportes y solicitudes se propagan y revierten, sin convertirse
  en un supuesto conflicto de duplicado ni dejar escrituras parciales.
- `CompetitionWithdrawalWriterConcurrencyTest`: 38 carreras con procesos PHP
  independientes y métodos de servicio reales. Se verifica que el segundo
  proceso alcanza el `FOR UPDATE` de categoría mientras el primero conserva
  abierta su transacción; no se usan sleeps como única evidencia de carrera.
  El segundo abre además un snapshot externo MariaDB `REPEATABLE READ` previo
  al commit/rollback del primero.
- Doce carreras retirada → writer y doce writer → retirada (seis operaciones,
  individuales/dobles). En el primer orden el writer relee estado actual y
  rechaza sin alterar nada; en el segundo la confirmación detecta el digest
  caducado. Hay cuatro carreras adicionales de generación Liga/Copa en ambos
  órdenes, tres de reutilización/borrado de participantes sin fixtures y cuatro
  de rollback: admin/reporte/solicitud revertidos dejan confirmar retirada;
  retirada revertida permite el reporte y no deja evidencia. La carrera
  adicional comprueba que una propuesta propia espera y actualiza la fila
  actual, aun cuando no existiera en su snapshot externo. Otra crea y retira
  una pareja dentro de la primera transacción: el alta competidora no puede
  reutilizar sus miembros, aunque la pareja no exista en su snapshot. La última
  intenta borrar al autor de un resultado creado y preservado por la primera
  transacción; espera en categoría y conserva el usuario y la autoría. El actor
  de retirada es distinto para no enmascarar la protección mediante su FK
  `RESTRICT`. El borrado de usuario toma todas las categorías antes de User;
  su coste de contención global queda explícito en el contrato de dominio.

Validación focal final sobre MariaDB 11.4 aislada, mediante el runner oficial:

```bash
bash backend/scripts/run-tests.sh --filter='CompetitionWithdrawal|CategoryEntryWithdrawal|MatchParticipantConcurrency|MatchResultWorkflow|MatchReschedule|MatchConflict|OfficialResultMutationGuard|GenerateLeagueScheduleService|GenerateCup|Cup.*|VenueOccupancyConcurrency|CategoryEntryIntegrity|CompetitiveHistory|ProductionReadiness|SpaSessionAuthentication|ProfilePhotoLifecycle'
```

Evidencia anterior a M1: **582 tests / 3.694 aserciones / 41,55 s — PASS**,
salida 0 y sin advertencias (sin las nuevas carreras entre categorías).
Incluye las 88 pruebas nuevas (50 funcionales y 38 carreras), la regresión
G0.2a/G0.2b, writers ordinarios, generación, guards oficiales, concurrencia de
ocupación, lifecycle de fotos y sesión/readiness.

Aislamiento de configuración reproducible: se requiere
`SPA_SESSION_AUTH_ENABLED=false` como valor base de tests. El servicio `test`
de `backend/docker/docker-compose.test.yml` lo fija antes de arrancar Artisan,
y `backend/phpunit.xml` lo fuerza también para PHPUnit, con bootstrap estándar
`vendor/autoload.php`. No hay archivos temporales necesarios ni pasos manuales
de edición de `.env`. Las pruebas SPA que necesitan activarlo lo hacen con su
configuración propia. El override es exclusivamente de tests: no cambia
`config/spa_session.php`, CORS ni la autenticación en ejecución.
Las variables DB se fuerzan hacia MariaDB desechable; el runner aplica el guard
de aislamiento, tmpfs y limpieza del proyecto de pruebas. Esto elimina la
dependencia conocida del flag SPA del `.env` del desarrollador, sin prometer
hermeticidad de todas las demás variables locales de configuración.
Históricamente, sin override, se observaron ocho fallos de SPA/readiness; las
ejecuciones finales anteriores a M1 usaron un bootstrap temporal ya eliminado.
Los comandos de esta sección describen la invocación actual reproducible.

Una primera ejecución de pruebas nuevas detectó fixtures de dobles con tanteo
individual y reutilización del mismo número de pista en un test compuesto;
se corrigieron los datos antes de la validación. El primer foco nuevo corregido
dio 81 tests / 376 aserciones. Antes del último endurecimiento de parejas y
borrado de autor, el foco combinado dio 526 tests / 3.368 aserciones / 42,24 s;
la evidencia final es la de 582 tests anterior.

Suite backend completa final:

```bash
bash backend/scripts/run-tests.sh
```

Evidencia anterior a M1: **2.535 tests / 22.444 aserciones / 181,97 s — PASS**,
salida 0, sin fallos ni advertencias. Incluye las regresiones de borrado de
participantes y usuarios, además de todos los writers ordinarios.

Pint dirigido (`--test`) y `php -l` de los 16 PHP afectados: PASS.
`git diff --check` y comprobación explícita de UTF-8, LF, ausencia de BOM y
espacios finales, incluidos los seis archivos nuevos sin seguimiento: PASS.
No se realizaron operaciones de escritura en Git ni despliegues.

La auditoría independiente posterior reprodujo M1: las carreras anteriores
sólo serializaban operaciones por una misma categoría y no cubrían los gap
locks de categorías distintas. Su PASS histórico no acredita esa propiedad.
La remediación y las carreras entre categorías se describen a continuación.
Los llamadores deben respetar categoría antes de
partido/evidencia. Las lecturas actuales no renuevan la modalidad/campeonato
que G0.2b lee sin lock en una transacción externa, ni cambian las restricciones
de aislamiento de ocupación ya documentadas. Las bajas de categoría y
ancestros mantienen su cascada histórica; el seeder E2E permanece limitado a
su base/entorno desechables. G0.3 y G0.4 siguen siendo gates obligatorias.

### G0.2c — Remediación de auditoría independiente M1

La regresión estaba en las lecturas `FOR UPDATE` por `(game_match_id, side)`
ausente, antes de INSERT, en reportes, propuestas y confirmaciones. Los índices
únicos son `match_result_reports_game_match_id_side_unique` y
`match_reschedule_requests_match_side_unique`; sus claves ordenan por partido,
no por categoría. Bajo REPEATABLE READ, dos mutexes de categorías distintas no
impiden que ambos lectores adquieran gap locks compatibles sobre un hueco
compartido y luego se bloqueen mutuamente al insertar. No se ha cambiado el
esquema ni eliminado las lecturas actuales. La corrección preventiva y el
tratamiento de transacciones externas están en `01-domain.md`, G0.2c.

M1 añadió 40 casos en `MatchParticipantConcurrencyTest`, sobre MariaDB real.
La lista siguiente refleja el contrato actual tras M2; los resultados de M1
se conservan más abajo como evidencia histórica:

- Diez carreras independientes con IDs de partido A1/B1/A2/B2 intercalados,
  mediante dos procesos y servicios de producción: reporte/reporte,
  propuesta/propuesta, confirmación/confirmación, propuesta/confirmación y
  reporte/propuesta; cada par se ejecuta como raíz y bajo transacciones externas
  READ COMMITTED. Ambos procesos alcanzan la barrera antes del INSERT, después
  de sus lecturas bloqueantes. Se termina A mientras B conserva esos locks;
  después termina B. Se verifican filas, estados, calendario y evidencia vacía.
- Dos carreras externas REPEATABLE READ reproducen **1213 real** en reportes y
  propuestas: ambos INSERT se liberan tras la barrera. Un servicio completa;
  el otro propaga el fatal de invalidación externa, con causa SQL conservada,
  nivel de transacción cero y rollback de la escritura previa del llamador.
- Tres rollbacks externos de servicios exitosos (reporte, propuesta y
  confirmación) restauran el snapshot completo, incluidas las dos solicitudes
  y el calendario de confirmación; no hay commit interno de la unidad externa.
- Tres carreras de la misma categoría comprueban mediante el processlist que
  el segundo servicio espera en categoría. Tras el commit del primero rechaza
  el reporte repetido, la propuesta rival o la confirmación repetida con su
  error de dominio, conservando el estado final correcto.
- Seis timeouts **1205 reales**, con una segunda conexión que conserva el lock
  de categoría durante toda la petición HTTP. Los tres endpoints devuelven
  422 y `data: null` en raíz; con unidad externa dejan salir el fatal, sin
  convertirlo en un error de dominio. No queda trabajo previo confirmable.
- Doce fallos SQL deterministas 1213/1205 en la frontera de escritura de los
  tres servicios, con/sin transacción externa. Reportes y confirmaciones fallan
  después de escribir filas subordinadas: se comprueba HTTP 422 en raíz,
  propagación fatal al anidar y rollback íntegro. Se usa `SIGNAL`,
  complementario a los deadlocks/timeouts InnoDB
  reales anteriores, para asegurar esa posición exacta del fallo.
- Tres errores 1452 distintos de concurrencia se propagan como `QueryException`
  y revierten las escrituras parciales. Un caso adicional comprueba que SET
  READ COMMITTED sólo se ejecuta en raíz, no cambia el valor de sesión y no se
  intenta dentro de una transacción externa.

Las barreras usan stdout/stdin de procesos y callbacks de consulta previos al
INSERT; no hay sleeps como criterio de ordenación. Los sondeos sólo esperan
marcadores explícitos o consultas visibles. No se añaden hooks de producción.
Los procesos y conexiones de bloqueo se cierran también si falla una aserción.

Comando focal de los casos nuevos y workflows de resultado:

```bash
bash backend/scripts/run-tests.sh --filter='MatchParticipantConcurrencyTest|MatchResultWorkflowTest'
```

Evidencia histórica M1: el foco combinado se ejecutó sin
bootstrap temporal: **622 tests / 4.151 aserciones / 48,21 s — PASS**, salida 0,
sin fallos ni advertencias. Incluye los 40 casos nuevos y conserva la evidencia
de regresión G0.2a/G0.2b y de writers de la misma categoría.

Suite backend completa con `bash backend/scripts/run-tests.sh`, MariaDB 11.4
aislada: **2.575 tests / 22.901 aserciones / 192,89 s — PASS**, salida 0, sin
fallos ni advertencias. No se modificó `.env` ni configuración de autenticación
en ejecución. Pint dirigido (`--test`) y `php -l` de los 19 PHP del árbol G0.2c:
PASS; `git diff --check` e higiene UTF-8/LF/sin BOM/sin espacios finales de los
25 archivos modificados o nuevos: PASS. Sin operaciones de escritura Git,
despliegues ni cambios en frontend/knowledge. M1 queda remediado localmente,
pendiente de revisión independiente.

Límites conservados: una transacción externa REPEATABLE READ puede recibir un
fatal de invalidación y debe abandonar su unidad completa; no se garantiza que
ambas operaciones externas completen bajo ese aislamiento. Las pruebas no
abarcan todos los intercalados ni writers SQL que ignoren los mutexes. La
revisión de otros writers y la observación N1 sobre altas de participantes se
documentan en `01-domain.md`. No cambia G0.2b ni se habilita retirada operacional,
G0.3 o G0.4.
La tabla LOW de `01-domain.md`, G0.2c, conserva L1/L2/L4/L6/L7 como deuda o
información heredada, delimita L3 tras gestionar 1213/1205 y cierra L5. En
particular, las nuevas barreras no acreditan ni cierran el hallazgo L6 de las
carreras originales. No se reclasifica como LOW nuevo la limitación de
modalidad/campeonato de G0.2b.

### G0.2c — Corrección final M2 y observación N1

M2 conserva el rollback total y nivel Laravel cero tras 1205/1213, pero
distingue la unidad externa ya invalidada mediante
`MatchParticipantTransactionInvalidatedException`, basada en `RuntimeException`.
Los controladores existentes siguen capturando sólo `InvalidArgumentException`:
en raíz mantienen HTTP 422; al anidar, el fatal sale hasta el propietario de
la operación. No se añade un renderer que lo absorba como error recuperable.
La causa SQL se conserva. Contrato y responsabilidad del llamador:
`01-domain.md`, G0.2c, y ADR-062.

Se añaden diez casos a `MatchParticipantConcurrencyTest` (50 en total):

- Tres rechazos de dominio reales (reporte repetido, propuesta rival y
  confirmación repetida) dentro de `DB::transaction`: el llamador captura
  `InvalidArgumentException`, conserva nivel 1/PDO activo y confirma trabajo
  anterior y posterior, sin cambiar los hechos del partido rechazado.
- Dos fallos tras escrituras previas y creación del reporte, uno por cada
  código 1205/1213. El catch ordinario de dominio no los absorbe; salen de
  `DB::transaction` y el propietario captura el fatal fuera de esa unidad.
  Se verifica rollback de servicio y llamador, causa SQL y nivel/PDO sin
  transacción; la escritura posterior al catch ordinario no llega a ejecutarse.
- Dos capturas deliberadamente incorrectas del fatal: tras comprobar la
  invalidación completa, el llamador continúa escribiendo. Una segunda
  conexión acredita que esa escritura se autoconfirmó. Estos tests documentan
  el límite, **no** avalan ese uso: el tipo no es una barrera de autocommit y
  el llamador debe abortar explícitamente.
- Dos carreras N1 llaman a `CategoryRegistrationController::store` real, en
  raíz y con unidad externa READ COMMITTED. Categorías distintas y entradas
  inicialmente ausentes; ambos procesos esperan antes del INSERT de entrada,
  tras el lookup bloqueante de `ensureForPlayer`. Se completa el primero
  mientras el segundo retiene sus locks, luego el segundo. Se verifican ambas
  inscripciones y entradas aprobadas. Un tercer caso conserva una unidad
  externa REPEATABLE READ y revierte inscripción, entrada y trabajo previo
  mediante rollback del propietario.

Los 18 casos HTTP de fallos de M1 y las dos carreras InnoDB 1213 se ajustan al
contrato diferenciado de M2: 422 sólo en raíz, fatal al anidar. Se conservan los
timeouts 1205 reales, los errores 1452 sin traducción y el SET raíz de una sola
transacción. No se cambia la autenticación ni el entorno aislado documentado.

N1: la consulta `FOR UPDATE` de `ensureForPlayer` sí fue introducida por
G0.2c; el rango previo de `lockEntriesAndTeams` no justifica atribuirle otro
origen. El ajuste estrecho fija READ COMMITTED sólo al abrir la raíz de
`CategoryRegistrationController::store`, dejando inscripción y entrada en una
sola transacción y sin modificar el servicio, los guards ni las transacciones
externas. No se rediseña el alta ni el tratamiento de sus errores SQL.

N2/N3 y límites: se conserva íntegra la clasificación de los LOW L1–L7 en
`01-domain.md`, separada de las limitaciones heredadas de G0.2b. El SET previo
a BEGIN depende de la conexión física: una reconexión de Laravel entre ambos
puede perder el aislamiento elegido. Las carreras prueban conexiones estables;
no cubren esa ventana ni se añaden hooks/reintentos para cerrarla. No se
presenta la excepción fatal como protección frente a un llamador que la ignore.

Validación focal M2/N1, mediante el comando combinado G0.2c de arriba:
**632 tests / 4.262 aserciones / 49,85 s — PASS**, salida 0, sin advertencias.
La regresión de los flujos administrativos existentes y del servicio de
entradas se ejecutó además con:

```bash
bash backend/scripts/run-tests.sh --filter='CategoryRegistrationAdmin|CategoryParticipantFlows|CategoryEntryServiceTest|CategoryEntryConcurrencyTest'
```

**52 tests / 196 aserciones / 3,96 s — PASS**, salida 0, sin advertencias.

Suite completa, con `bash backend/scripts/run-tests.sh` y MariaDB 11.4 aislada:
**2.585 tests / 23.012 aserciones / 194,53 s — PASS**, salida 0, sin fallos ni
advertencias. Pint dirigido (`--test`), sintaxis de los 21 PHP del árbol G0.2c,
`git diff --check` e higiene UTF-8/LF/sin BOM/sin espacios finales de sus 27
archivos modificados/nuevos: PASS. Se conserva el entorno SPA de pruebas ya
fijado; no hay cambios de autenticación runtime, migraciones, G0.3/G0.4 ni
acceso operacional a retiradas. Sin operaciones de escritura Git ni despliegue;
pendiente de revisión independiente.

## G0.3-B1 — Elegibilidad de rankings competitivos tras retirada

Implementación local pendiente de revisión independiente; sin despliegue ni
activación operacional. Contrato: `01-domain.md`, «Elegibilidad competitiva tras
retirada (G0.3-B1)», `03-api-contract.md` y ADR-062.

`RankingServicesTest` añade 26 casos sobre las pruebas previas de puntuación:

- retirada real mediante el servicio interno tras dos reportes genuinos:
  local/visitante, individuales/dobles y perdedor con 7/8 juegos;
- comparación de todas las estadísticas y posiciones competitivas con la
  clasificación sin ese partido, manteniendo otro partido y participantes
  activos; conservación exacta de temporada e histórico para ambos rivales;
- igualdad de la fila genuina de `game_matches` antes/después de retirada,
  incluidos ganador y actores; snapshots de nueve tablas antes/después de las
  lecturas, con reportes, reprogramaciones, participantes y evidencia;
- estado `withdrawn` sin registro y registro con estado `approved`, en ambos
  lados/modalidades: exclusión conservadora sin reparación ni pérdida del
  resultado individual;
- cancelaciones `not_played` y anulaciones legacy explícitas: sin aportación
  en los cuatro rankings y sin reutilizar los tanteos previos de su evidencia;
- categoría conserva `approved`; campeonato conserva su comportamiento previo
  con entradas `pending`/`rejected` sin retirada;
- fallback de dobles `0.50` y multiplicadores de nivel `1.60/1.35/1.15/1.00`
  en campeonato, temporada e histórico con una retirada ajena;
- contratos de API de campeonato (envelope, allowlist exacta, estadísticas y
  posiciones), standings, Mi Panel y consumidor Blade; categorías y
  campeonatos ajenos preservados.

La matriz compara los rankings individuales completos antes/después de una
retirada, incluidos puntos ponderados, juegos, pesos y métricas históricas.
La prueba numérica previa de dobles `0.75/0.25` y el resolvedor unitario de
3-0/2-1 siguen siendo la cobertura de sus fórmulas, sin duplicarlas.

Validación final con Docker y MariaDB 11.4 aislada:

```bash
bash backend/scripts/run-tests.sh --filter='(RankingServices|ResolveMatchBasePointsService|CompetitionPublicVisibility|PublicCompetitionIdentity|GenerateCupService|CategoryEntryWithdrawalService)Test'
```

**190 tests / 1.795 aserciones / 8,25 s — PASS**, salida 0. Incluye lectores de
ranking, privacidad/visibilidad, retirada y generación de Copa como consumidor
del ranking de categoría. No se ejecuta la suite backend completa: el cambio
productivo se limita a dos lectores y un predicado compartido de consultas,
sin modificar modelos globales, fórmulas, writers, esquema ni workflows. La
suite completa queda reservada al cierre integrado de G0.3 o a un cambio que
justifique ampliar la regresión.

Pint dirigido (`--test`), `php -l` de los cuatro PHP afectados y
`git diff --check`: PASS. El intento inicial desde sandbox fue rechazado por
acceso al socket Docker antes de arrancar pruebas; las ejecuciones focales
usaron el runner aislado con acceso autorizado. No hubo pruebas ni migraciones
sobre desarrollo, staging o producción, ni operaciones de escritura Git.

Límites: B1 no modifica snapshots oficiales ni readiness. B2/B3 deben detectar
la discordancia estado/evidencia y resolver completitud y persistencia oficial;
B4 mantiene pendiente la política de elegibilidad de Copa y B5 el cierre
integrado. No se ha cambiado frontend ni conocimiento normativo: sus reglas y
contratos se conservan. No existe acceso operacional nuevo a retiradas.

## G0.3-B2.a — Cierre fail-closed de Liga v1 y vector fijo de digest

Contrato: `01-domain.md`, «Cierre de la vía insegura de oficialización v1»,
y ADR-062. B2.a sólo cierra la vía insegura v1; B2.b implementa el
clasificador interno read-only. B2.c conserva pendiente el diseño de
persistencia/esquema v2 y B3 su implementación y validación independiente.
Writer y activación v2 siguen pendientes; la subdivisión vigente precisa L-4.

`LeagueOfficializationWithdrawalTest` comprueba, en individuales y dobles:

- Estado `withdrawn` sin registro, registro con estado `approved`, retirada
  antes de programar y entrada retirada sin fixtures con otros tres
  participantes que sí forman una Liga completa.
- Evidencia de retirada con propietario de otra categoría sobre partidos
  programados, cancelados o restaurados a validados y sobre fixtures de Copa;
  también un ganador previo local en evidencia de un partido extranjero.
- Readiness sin fuente y llamada directa rechazada con
  `withdrawals_require_v2`, sin calcular digest ni insertar historia; mínimo
  de tres aprobados conservado y evidencia viva idéntica antes/después.
- Ligas ordinarias de ambas modalidades que siguen oficializándose como v1
  con retiradas ajenas; POST real que revalida tras presentar una página lista.
- Reapertura seguida de rechazo: digest, filas y partidos de la versión
  original conservados sin sobrescritura ni versión adicional.

`LeagueOfficializationWithdrawalConcurrencyTest` usa procesos/conexiones
reales y observa la espera del mutex de categoría en MariaDB. Un llamador
externo establece REPEATABLE READ y lee entradas, partidos y ambas tablas de
evidencia antes del commit concurrente. Tras esperar, la llamada real a
`officialize` rechaza estado nuevo, registro nuevo, evidencia nueva sobre
partido local y evidencia con ganador previo local. Otra conexión mantiene
bloqueada una categoría ajena, su retirada y su evidencia: esa prueba sólo
comprueba locks sobre filas existentes. **No comprobaba inserciones en rangos
vacíos y no acredita aislamiento entre categorías.** Aunque se fuerzan los
índices existentes, las lecturas negativas bajo REPEATABLE READ pueden retener
gap/next-key locks y formar M-1 con identidades compartidas. La remediación y
su cobertura real se detallan a continuación. Los locks preexistentes de
`lockEntriesAndTeams` y los demás límites de writers siguen documentados.

`OfficialResultSourceDigestTest` añade un vector fijo de dobles con categoría
42, tres entradas/equipos, seis miembros con roles, tres fixtures y ranking
completo. Incluye tanteos 12-8, 12-3 y 9-12, reglas de reparto 3-0/2-1,
desempates y diferencias negativas. El JSON canónico UTF-8 se conserva en
`backend/tests/Fixtures/official-results/league-source-v1.json`; su SHA-256,
excluido el LF final, se calculó independientemente con Python `hashlib` y
se fija literalmente en el test:

```text
a1f19c80c674b815dcf0ad8c7099bbfd134783132d4f83dc72ea8431a12e77ca
```

El test invierte entradas, miembros, fixtures y ranking al construir la fuente
y exige los bytes canónicos exactos y ese hash. Detecta cambios de campos,
tipos, orden canónico o serialización, sin generar el esperado mediante el
servicio probado. `OfficialResultSourceDigestService` y el constructor del
payload v1 permanecen sin cambios.

**L-1:** el vector se construye desde el fixture, no desde la fuente completa
generada por readiness. Su garantía es la serialización/payload del digest;
una regresión focal de esa generación completa queda a considerar antes del
refactor B3, sin ampliarla en M-1. Los demás LOW no se dan por cerrados por
esta remediación.

Validación focal con Docker y MariaDB 11.4 aislada:

```bash
bash backend/scripts/run-tests.sh --filter='(LeagueOfficialization(Readiness|Withdrawal(Concurrency)?)|LeagueOfficialResultLifecycle|OfficialResult(SourceDigest|Concurrency|MutationGuard|LockService|ReadinessIssueFormatter)|AdminCategoryOfficialResult)Test'
```

**Validación inicial, anterior a la auditoría M-1: 123 tests / 1.191
aserciones / 9,80 s — PASS**, salida 0. Incluye lifecycle,
orden de locks, mutaciones protegidas y administración existentes. Pint
dirigido (`--test`), `php -l` de los siete PHP afectados y
`git diff --check`: PASS. No se ejecutó la suite backend completa; el alcance
productivo son la readiness de Liga y su mensaje administrativo. El primer
intento sandbox no pudo acceder al socket Docker; las pruebas usaron después
el runner aislado con acceso autorizado. Sin migraciones nuevas ni ejecución
operacional de migraciones, cambios frontend/knowledge, escrituras Git o
despliegues. Pendiente de revisión independiente.

### Remediación M-1 — Transacción raíz READ COMMITTED

La auditoría independiente confirmó H-1 y M-4 y reprodujo M-1 en MariaDB
11.4: una lectura negativa `FOR UPDATE` bajo REPEATABLE READ puede retener
gap/next-key locks de evidencia ajena. La retirada B conserva una identidad
compartida y espera insertar en ese rango; la oficialización A conserva el
rango y espera esa identidad. El índice explícito no evita el ciclo.

`OfficializeLeagueResultService` establece READ COMMITTED únicamente antes de
abrir su transacción raíz. Conserva locks y atomicidad; no altera el default
de sesión ni una transacción externa. Traduce exclusivamente 1213/1205 a la
excepción de concurrencia oficial recuperable en raíz, conservando la causa;
el controlador devuelve su redirect/mensaje existente. Ante esos códigos en
externa, incluso envueltos por Laravel, ejecuta `rollBack(0)` y propaga
`OfficialResultTransactionInvalidatedException` como fatal para el propietario.
No reintenta ni continúa el trabajo. 1062 sólo se traduce para los dos índices
oficiales conocidos; otros SQL fallan con su excepción original.

`LeagueOfficializationWithdrawalInterleavingTest` ejecuta ambos servicios
reales en procesos separados, con barreras de archivo atómicas antes del
lock de identidad de oficialización y antes del insert de retirada. Las
esperas se confirman con `SHOW FULL PROCESSLIST`; no se sincroniza sólo por
tiempo. Comprueba:

- Ambos órdenes entre categorías, con administrador compartido o jugador
  compartido y administradores diferentes. B confirma una retirada antes de
  tener calendario. Si A llega primero, B debe terminar mientras A conserva
  sus lecturas negativas; si B llega primero, A puede esperar la identidad
  compartida y después completar. Ambas operaciones persisten completas.
- Ambos órdenes en la misma categoría: el mutex serializa; oficializar
  primero bloquea la retirada sin dejar evidencia, y retirar primero impide
  v1 con `withdrawals_require_v2` sin agregado oficial parcial.
- Externa REPEATABLE READ: reproduce el ciclo y un 1213 **real**. Se da más
  peso de undo a B con escrituras auxiliares por clave primaria para que
  InnoDB elija A como víctima. A propaga invalidación fatal, su trabajo previo
  se revierte, Laravel queda en nivel 0 y PDO sin transacción; B termina con
  su única retirada íntegra.

Para aislar el índice de evidencia se usa una categoría intermedia con 40
participantes y 1.000 fixtures auxiliares y se actualizan estadísticas con
`ANALYZE TABLE` dentro de la base aislada, antes de iniciar las carreras.
B no tiene fixtures: así no se confunde M-1 con los scans/locks legacy de
participantes y la selección OR de partidos ya documentados en G0.2c. La
prueba no extiende su garantía a esos scans ni los modifica. La evidencia
por partido y el rollback de retirada siguen cubiertos por los tests
existentes del servicio de retirada incluidos en el foco.

`LeagueOfficializationTransactionTest` comprueba el SET antes de BEGIN sólo
en raíz, ausencia del SET en externa y default de sesión intacto; timeouts
1205 reales; y señales MariaDB 1213/1205 después de insertar cabecera y filas
oficiales. Verifica rollback completo, trabajo previo externo revertido,
redirect controlado en raíz y fatal sin conversión recuperable en externa.
Un SQL 1452 cuyo texto menciona el índice oficial se propaga sin ocultarlo y
sin conservar un agregado parcial.

Garantía acotada: READ COMMITTED raíz elimina los locks de hueco de las
consultas negativas introducidas por el guard; no elimina esperas legítimas
por identidades compartidas, FK u otros writers. Una externa conserva su
aislamiento y puede seguir formando el ciclo. La invalidación explícita exige
abortar la unidad externa; ignorar el fatal permite escrituras posteriores
en autocommit. Los savepoints por sí solos no acreditan rollback completo.
Contrato: `01-domain.md`. L-1 permanece como cobertura focal previa a B3;
B2.a (cierre v1), B2.b (clasificador) y B2.c (persistencia pendiente) quedan
diferenciados. No se cierran otros LOW por inferencia.

Verificación final focal, Docker/MariaDB aislada:

```bash
bash backend/scripts/run-tests.sh --filter='(LeagueOfficialization(Readiness|Transaction|Withdrawal(Concurrency|Interleaving)?)|LeagueOfficialResultLifecycle|OfficialResult(SourceDigest|Concurrency|MutationGuard|LockService|ReadinessIssueFormatter)|AdminCategoryOfficialResult|CategoryEntryWithdrawal(Service|Concurrency))Test'
```

**231 tests / 1.963 aserciones / 18,08 s — PASS**, salida 0. Pint dirigido
(`--test`), sintaxis de los 13 PHP del árbol B2.a y `git diff --check`: PASS.
El digest, su serialización, su vector fijo y los snapshots históricos se
preservan. Sin suite completa, nuevas migraciones, cambios en Copa, activación
de retiradas, escrituras Git ni despliegue. M-1 queda remediado localmente,
pendiente de nueva revisión independiente.

## G0.3-B2.b — Clasificador interno read-only de Liga

Contrato: `01-domain.md`, «Clasificador interno de Liga (G0.3-B2.b)» y ADR-062.

Validación focal sobre Docker/MariaDB aislada:

```bash
bash backend/scripts/run-tests.sh --filter='(LeagueCompetitionClassifier|RankingServices|LeagueOfficializationWithdrawal|LeagueOfficializationReadiness)Test'
```

Resultado local: **149 tests / 1.670 aserciones, PASS**. Pint limitado a los
siete PHP afectados, `php -l` sobre los siete y `git diff --check`: PASS.

`LeagueCompetitionClassifierTest` construye el calendario base y las identidades
reales en MariaDB y entrega filas escalares explícitas al clasificador. Las
variantes de retirada/evidencia y corrupción se construyen en memoria: permiten
ensayar contradicciones que los CHECK/FK actuales impedirían persistir, sin
deshabilitarlos ni fabricar remediaciones. Cubre ambas modalidades, lados y
frontera 7/8, tanteos genuinos 10-0/12-0, retiradas simples/múltiples/de ambos
lados, `not_played`, legacy explícito, evidencia previa incompleta o discordante,
resultados restaurados, campos vivos residuales, identidad/roles/equipos,
jugadores compartidos, cruces ausentes/duplicados, jornadas inválidas o
incompletas, lados ajenos/ausentes, cancelaciones ordinarias, reportes históricos
y sin resolver, autoría y reprogramaciones pendientes/validadas.

Comprueba exclusividad por fixture, conservación del snapshot y de los resultados
históricos, suma de puntos/partidos sólo desde `rankingMatches` por los servicios
existentes, dependencia efectiva de `MatchScoreRulesService` y cero SQL durante
la clasificación (tampoco hay lecturas). El caso de una entrada retirada sin
fixtures deja completo el calendario observado de los demás y exige aun así
`original_cohort_unproven`; nunca acredita retirada anterior al calendario.
Una jornada incompleta bloquea estructura, sin convertir los otros resultados
genuinos en incoherentes.

El foco de rankings protege pesos/roles, multiplicadores, desempates y semántica
histórica B1; readiness y retirada protegen la vía v1 y el guard B2.a. No se
repiten carreras porque no cambia ningún writer, lock ni loader. No se ejecuta
la suite completa: no hay migración, API, frontend ni cambio de Copa. Estos tests
no acreditan un futuro loader bloqueado, procedencia histórica ni persistencia
oficial v2; B2.c/B3 deben definir y verificar esas fronteras por separado.


### Remediación de revisión independiente G0.3-B2.b — M-1/M-2/M-3

Foco final sobre Docker/MariaDB aislada:

```bash
bash backend/scripts/run-tests.sh --filter='(LeagueCompetition(Classifier|Snapshot)|RankingServices|LeagueOfficializationWithdrawal)Test'
```

Resultado: **305 tests / 2.428 aserciones, PASS**. No se ejecutó la suite completa.

- M-1: `LeagueCompetitionSnapshotTest` es puro y recorre cada columna de las
  diez proyecciones, eliminándola y sustituyéndola por un tipo inválido. Verifica
  errores estructurados deterministas, claves anulables requeridas, conservación
  de valores legacy y `null`, IDs duplicados, listas/filas mal formadas,
  strings numéricos, fechas objeto y columnas adicionales no escalares.
  El test Feature comprueba que omitir `validated_by` de un calendario válido
  impide llegar a la validación deportiva y devolver fixtures aceptables. Los
  antiguos casos de columnas ausentes pasan a esta frontera de entrada.
- M-2: metadata de todas las rondas antes del filtrado, firmas de Copa exactas
  (semifinal/final/tercer puesto), firmas parciales y ronda desconocida vacía.
  Una ambigüedad bloquea aunque no tenga fixtures; Copa reconocida no contamina
  la completitud de Liga. No se implementa loader: su consulta real debe probarse
  en B2.c mediante el criterio obligatorio de `01-domain.md`.
- M-3: individuales y dobles con cuatro entradas, calendario completo, cruce
  ausente, jornada ausente y dos retiradas. Con cuatro entradas/dos retiradas
  conserva un partido genuino competitivo y bloquea el mínimo de tres elegibles;
  con seis/dos conserva seis partidos entre cuatro elegibles. Todos los partidos
  genuinos contra retirados se excluyen para ambos lados y se conservan íntegros.
  En ambos casos la procedencia sigue `original_cohort_unproven`.

El helper compartido incrementa el tanteo perdedor para desempates y, con seis
entradas, supera el objetivo deportivo; los nuevos fixtures pares se ajustan
localmente a tanteos genuinos válidos antes de construir el snapshot, usando
`MatchScoreRulesService` para el objetivo. No se cambia el helper compartido ni
se introduce una fórmula de puntos.

Pint dirigido, sintaxis PHP de los nueve archivos del bloque y
`git diff --check`: PASS. Sin cambios de esquema, loader, writers, oficialización,
Copa ni frontend/knowledge. Los cinco LOW conservados y dependencias de B2.c
quedan explícitos en `01-domain.md`; no se dan por resueltos por estos tests.

## G0.3-B2.c1 — Consistencia documental y aceptación futura

**Registro histórico de c1/E6.** C1 fue revisado independientemente y
commiteado en `a2af5d9`. La autorización e implementación local posteriores
de c2 tienen su evidencia separada al final de este documento; los estados de
autorización que siguen describen el momento de aquella aprobación documental.

Contrato:
[36-league-provenance-and-official-evidence.md](36-league-provenance-and-official-evidence.md),
referenciado desde dominio, arquitectura, decisiones, roadmap, índice y estado
actual. B2.c1 sólo documentó la dirección propuesta. Posteriormente ADR-063
registra **E6 APPROVED** (2026-11-14), pendiente de implementación; E1–E5
siguen pendientes y **B2.c2 NO AUTORIZADO**. La aprobación no acredita pruebas
funcionales ni MariaDB; la siguiente actividad es revisión independiente del
DDL propuesto y del plan, sin ejecución.

La validación de c1 se limita a enlaces locales y referencias cruzadas,
distinción entre invariantes/esquema propuesto/aprobaciones pendientes,
coherencia de E1–E6 y fronteras c2/c2b/c3–c6/B3/B4/G0.4, UTF-8/LF y
`git diff --check`. También se contrasta que los cambios sean sólo Markdown
y que el fixture v1 y la implementación permanezcan intactos. No se ejecutan
suites, Docker, migraciones ni checks de frontend/Knowledge; no se atribuye
PASS funcional a tablas, servicios o evidencia que aún no existen.

Resultado documental histórico de c1, anterior a la aprobación de E6:
**PASS local; pendiente de cierre independiente
tras incorporar la revisión final**. Ocho archivos Markdown en UTF-8/LF,
17 enlaces locales añadidos resueltos, referencias desde los siete documentos
existentes; E1–E5 conservan numeración/significado y E6 se añade como pendiente
y requisito previo de c2. El diff documental acumulado se revisa completo,
incluido el documento nuevo sin seguimiento. El índice mantiene su alcance,
sin limpieza adicional. Las reglas aceptadas de ADR-062 no cambian; c1 queda
identificado como anexo arquitectónico no normativo.
Fixture v1 idéntico al baseline `a931e08`, SHA-256
`b2fccae208d9aa669410e226c56b12f92efd6a4edf5f1f6116cc8f690075d452`.
`git diff --check` sin incidencias; el documento nuevo sin seguimiento también
se comprueba con `--no-index --check` contra `/dev/null`. Sin suites ni DDL.

**Secuencia y matriz de aceptación reservadas a implementaciones futuras:**

| Bloque | Alcance | Evidencia que deberá aportar, tras autorización propia |
| --- | --- | --- |
| B2.c1 | Arquitectura y contrato de producto. | Sólo verificación documental local, sin atribuir cierre independiente. E6 aprobada posteriormente por ADR-063; E1–E5 pendientes; no DDL final aprobado. |
| B2.c2 | Esquema de persistencia de procedencia. | Sólo tres tablas vacías, sin revisiones, oficial v2, guards ni writers; E6 APPROVED no autoriza el bloque. Revisión independiente DDL/plan, verificación MariaDB 11.4 antes de cerrar FK, SHOW CREATE TABLE, matriz SQL sintética genesis/manifest/observación y rutas alternativas, regresión Blade/API con tablas nuevas vacías, actores, metadata locks, preservación de datos/digests y recuperación forward-only. Criterios exactos: documento 36, apartado B2.c2 (1–12). Sin ejecución ni despliegue por esta aprobación. |
| B2.c2b | Revisiones, writer, protección de regeneración e implementación de guards administrativos básicos E6 de historia legacy y revisiones. | Cerrar clasificación M-1 antes de implementar guards; núcleo legacy independiente de aprobar E3, que sigue pendiente. Writer real validado → programado sin reportes conserva antes/después; correcciones sucesivas y rollback atómicos. Guard real en todos los puntos Blade/API de categoría/ancestros, rechazo íntegro, concurrencia y auditoría de writers/borrados antes de c3. Copa rechaza borrar/reemplazar partidos revisados; E6 no aprueba la política amplia E3. Ausencia de revisiones legacy no prueba ausencia histórica. |
| B2.c3 | Writers de procedencia: genesis de categoría, generación de calendario, observaciones de retirada y preview de retirada v3. | Inventario de todas las altas operacionales; categoría/genesis en la misma transacción, rollback y retry atómicos; frontera legacy con origen explícito, sin genesis retroactiva ni falsa continuidad de binarios mixtos. Secuencia/run por campeonato y rollback de lote. Observación/retirada/revisiones atómicas y causalidad de ambas retiradas. Snapshot de retirada con columnas explícitas, v3 con procedencia/generación/digest, confirmación exacta del estado bloqueado, invalidación de preview obsoleta, evidencia previa y retries v2/v3 exactos sin reinterpretar confirmed_digest ni duplicar hechos. Extender protección E6 y pruebas de concurrencia para manifests/observaciones cuando sus writers sean operacionales. Depende de guards básicos y revisiones implementados/verificados en c2b. |
| B2.c4 | Loader de snapshot bloqueado, validación de procedencia e integración del clasificador. | Consulta real entrega todas las rondas, incluidas vacías ambiguas y firmas parciales Liga/Copa; sólo excluye Copa reconocida. Normalización PDO, validación de manifests/observaciones/revisiones, cohorte/identidad/digest y bloqueo de discordancias. Adopción no equivale a historia original; respeta E1/E2/E4, sin modificar preview. |
| B2.c5 | Esquema de persistencia oficial v2, payload canónico de fuente y evidencia relacional de participantes. | Formato y decisiones de producto relevantes aprobados antes de persistir; migración propia, tablas vacías y DDL revisado, sin backfill v1. Payload único canónico/vectores/digest y participantes relacionales; usar filas/snapshots existentes según contrato. Integrar oficial v2 en la protección histórica de borrado existente, con pruebas directas/ancestrales. No oficializa operacionalmente. |
| B2.c6 | Reconstrucción histórica, integridad del agregado y verificación de compatibilidad. | Reconstrucción/verificación sin fuentes vivas; P completo, filas exactamente E y snapshots de todos los genuinos, incluidos retirados; cancelaciones sin snapshots artificiales; igualdad digest raíz/fuente/proyecciones; rechazo de agregados parciales y mutaciones tras reapertura. Vector v1 byte por byte y cobertura readiness→fuente pendiente L-1 antes de B3. |
| B3 | Oficialización operacional de Liga compatible con retiradas. | Integración independiente officialize/reopen/nueva versión, guards y gates de producto; lecturas v1/v2, carreras, rollback completo y fatal externo 1213/1205; despliegue mixto/freeze verificados antes de levantar B2.a. |
| B4 | Política de Copa. | Decisiones y pruebas propias, sin reinterpretar cup-source-v1 desde c1. |
| G0.4 | Activación administrativa de retirada y adopción legacy auditada. | Aceptación administrativa/pública, resolución auditada de solicitudes/reportes y procedimiento de adopción sólo tras aprobación aplicable; no inventar evidencia histórica. |

Estos criterios no son resultados de pruebas de c1. B4 conserva pruebas de
Copa y G0.4 la aceptación administrativa/pública y del procedimiento de adopción
si se aprueba. No se declaran cerrados LOW de B2.b ni decisiones E1–E5;
E6 sí está aprobada, sin implementación ni autorización de c2.

## E6 — Expectativas de borrado aprobadas, implementación pendiente

Registro del diseño previo a la integración. Para el estado de cada operación
y la evidencia posterior, consultar el [inventario vigente](39-competitive-history-deletion-guards.md#estado-por-operación).

ADR-063 conserva sus protecciones y sustituye sólo la consecuencia de borrado
de ADR-062. **P1/P2 están APPROVED** por el [registro E6-A](07-decisions.md#g03-e6--p1p2-aprobadas-y-condiciones-de-diseño-e6-a):
inscripciones, equipos, entradas y fixtures generados sin uso no impiden por sí
solos el borrado; sí lo impide la evidencia protegida. La fuente vigente del
plan es [E6-A, PROPOSED / NOT IMPLEMENTED](39-competitive-history-deletion-guards.md),
§11 (T01–T51/C01–C23) y §12 (gates). Los resultados ejecutados de B2.c2/c2b y
Stage 2 que se documentan más abajo son evidencia histórica de aquellos bloques,
no de implementación E6. Aquí no se crean ni ejecutan tests, código ni DDL.

E6-B puede implementar independientemente el evaluador interno
ALLOW_CORE / DENY_PROTECTED / DEFER_PRODUCT, bajo autorización propia; no decide
la respuesta operacional a DEFER_PRODUCT. **E6-A N-1: opción A APPROVED** por el
usuario: contención temporal ante DE-1/DR-1/DE-2, incluidos estados de pago no
reconocidos, sin borrar ni modificar registros; HTTP 409 administrativo JSON y
conflicto/error visible Blade, con mensaje estable y no revelador. **E6-C1 no
puede activar D01–D06 antes de implementar y verificar ese contrato.** T51 debe
probar el rechazo y cero cambios/evidencia descartada, sin reclasificar
DEFER_PRODUCT como historia protegida permanente. Las políticas finales DE-1,
DR-1, DE-2, DM-2 y DM-3 siguen PENDING. No se deduce HTTP del resultado interno
en E6-B ni se autoriza implementación o ejecución de tests en este bloque.

**Expectativas existentes a revisar en el bloque de implementación autorizado:**

| Prueba actual | Expectativa futura |
| --- | --- |
| `CategoryEntryWithdrawalPersistenceTest::test_category_deletion_keeps_its_cascading_policy_for_withdrawal_evidence` | Cambiar éxito/borrado por rechazo controlado y conservación íntegra de categoría, retirada, evidencia, partidos y media. Extender a campeonato/temporada y Blade/API. No cambiar ahora el test para fingir protección implementada. |
| `AdminCategoryTest::test_admin_can_delete_an_empty_category`, `AdminChampionshipTest::test_admin_can_delete_an_empty_championship`, `AdminSeasonTest::test_active_admin_can_delete_an_existing_season` | Mantener éxito para estructura vacía y ampliar con sólo genesis y descendientes vacíos. |
| `AdminCompetitionApiTest` | Ampliar DELETE de categoría/campeonato/temporada: permisos, éxito P1/P2 y rechazo atómico por evidencia cierta, sin bajas parciales ni limpieza de media. T33/T45 preservan negociación existente: SpaSessionMode ya añade Accept JSON cuando selecciona modo sesión; fuera de ese modo no imponer formato JSON global a requests sin Accept. El 404/409 específico E6 se define en doc39 §10; T51 verifica la contención temporal A ya aprobada para DEFER_PRODUCT. |
| `OfficialResultMutationGuardTest` y `CategoryOfficialResultPersistenceTest` | Mantener rechazo directo/ancestral por oficiales y `reopened`, con precheck y defensa FK; no alterar fuentes/digests v1. |
| `CompetitionImageTest::test_delete_cleans_managed_images_including_deleted_descendants` y `test_official_result_blocks_deletion_without_cleaning_any_images` | Mantener limpieza sólo tras borrado permitido; añadir todo motivo E6 y probar cero limpieza/baja parcial ante rechazo ancestral. |
| `GenerateLeagueScheduleServiceTest` | Mantener regeneración legítima y rollback de lote; procedencia anterior inmutable, secuencias nuevas y protección de revisiones conforme a E3 cuando se apruebe. |
| `GenerateCupServiceTest` y `CompetitionWithdrawalWritersTest` | Rechazar la operación que borre/reemplace partidos con revisiones append-only, incluso `scheduled`. No bloquear fixtures ajenos; mantener finales que retienen semifinales, sustitución sin historia y bloqueo por retirada vigente. Esta preservación deriva de E6, sin aprobar E3 ni decidir elegibilidad de retirados, seeding o B4. |
| `CompetitiveParticipantDeletionTest`, persistencia y concurrencia de retirada | Mantener guards existentes de participantes/actores, incluidos retirados sin partidos. Probar las nuevas referencias sin perder autoría ni imponer retención innecesaria de cuentas. |

**Matriz integrada obligatoria**, en c2b/c3/c5 según sus tablas/writers y con
autorización propia, antes de declarar E6 implementada:

- P1/P2 ya resuelven en diseño los casos positivos preparatorios: categoría con
  entradas/inscripciones/equipos o calendario Liga/Copa nunca usado y sin
  evidencia protegida, incluso abandono/fusión. No equiparar inscripción con
  historia jugada ni ausencia de manifest con ausencia de historia. Genesis sola
  sigue siendo eliminable. Las políticas finales DE-1/DR-1/DE-2 siguen pendientes;
  su contención temporal A está aprobada y requiere pruebas antes de activación.
  No convertir recomendaciones de política final en decisiones aprobadas.
- Categoría vacía con/sin genesis: borrado permitido directo y ancestral.
- Manifest generado/adoptado sin partidos jugados: borrado prohibido; varias
  generaciones conservadas sin reescribir manifests ni reutilizar IDs.
- Legacy sin genesis/manifest: validado, reporte relevante, reprogramación
  validated, autoría, retirada con/sin partidos, estado/registro discordantes y
  oficial vigente/reabierto protegen. Submitted espera DR-1; postponed/cancelled
  sin revisión ni otras señales espera DE-1. Ausencia de procedencia no habilita
  borrado si existe otra evidencia protegida.
- Revisión sin manifest y validado → programado sin reportes: la historia
  persiste; volver a programado no habilita borrado. Corrección auditada y
  rechazo de regeneración se validan según sus decisiones propias, sin aprobar E3.
- Revisión sólo de estado scheduled → postponed/cancelled → scheduled: protege
  aun sin tanteos. D2 sólo mueve fecha/pista sin revisión nueva y no borra historia
  previa. Incluir T40/T41, pagos/desconocidos condicionados a DE-2 y T51.
- Campeonato/temporada con categoría protegida y hermanas eliminables: rechazo
  completo en Blade/API, `409`/flash y cero cambios en filas, digests y media.
- Referencias cruzadas y cascadas por rondas, entradas, equipos/jugadores y
  retiradas: rechazar incoherencias sin locks inversos ni eliminación colateral.
- Copa: rechazar la operación si borraría/reemplazaría un partido con revisiones
  append-only, incluso si hoy está programado. No bloquear operaciones sólo
  sobre fixtures ajenos; crear finales conserva las semifinales existentes,
  también revisadas. Probar este rechazo por E6 sin esperar ni aprobar E3,
  ni decidir elegibilidad de retirados, seeding o B4. No cambiar `cup-source-v1`.
- Carreras de borrado frente a generación, retirada, revisión y oficialización:
  lecturas actuales bajo mutex, orden de ancestros/categorías y rollback completo;
  incluir snapshot externo antiguo y fallos FK, sin limpieza anticipada.
- Atribución histórica conservada tras el ciclo permitido del actor, sin
  inventar autoría ni modificar por este registro guards/FK existentes.

**Aceptación exacta de B2.c2:** los doce criterios del
[contrato dedicado](36-league-provenance-and-official-evidence.md#b2c2--aceptación-de-la-implementación-local)
son obligatorios. C2 prueba el esquema real de tres tablas y sus constraints con
fixtures sintéticos en MariaDB 11.4 aislada, además de las rutas reales con
tablas nuevas vacías. No activa writers ni incluye revisiones/oficial v2/guards;
la matriz integrada anterior no se declara cubierta por esas pruebas de esquema.
El plan debe asignar implementación de guards legacy/revisiones a c2b (núcleo
legacy sin dependencia de E3), extensión de protección/concurrencia de
manifests/observaciones a c3 e integración de evidencia oficial v2 a c5.
Las FK finales se cierran tras la verificación, no por este registro normativo.

**Gate de despliegue:** la aprobación de ADR-063 y el código desplegado están
separados por una brecha de implementación. C2 no la cierra creando tablas
vacías. No declarar un despliegue de producción conforme con E6 hasta que
esté implementada y verificada toda la protección requerida por la evidencia
que efectivamente escribe, incluidos todos los puntos operacionales Blade/API
y rechazo atómico de ancestros. C2b verifica núcleo legacy/revisiones, c3
protección de procedencia operacional y c5 integración oficial v2 antes de
activar sus respectivos writers. No se renumeran c1–c6 ni se autoriza desplegar.

**Estado vigente:** B2.c2 y B2.c2b Stage 1 ya se implementaron/verificaron sólo
localmente, con evidencia histórica en las secciones siguientes; no están
desplegados en remotos. Su despliegue previo validado es requisito de activación
remota E6, bajo el gate revisado y autorizado propio, sin migrate remoto ordinario
ni bypass. E6-A no autoriza despliegue. DM-2 aprobado, implementado y verificado
es HARD PREREQUISITE de activar manifests c3; su lifecycle final sigue PENDING.
E1–E5 siguen pendientes; purga excepcional y anulación administrativa no autorizadas.
La verificación de este registro se limita a consistencia documental, enlaces,
UTF-8/LF, alcance sólo Markdown y `git diff --check`; no acredita PASS funcional.


## G0.3-B2.c2 — Implementación local del esquema de procedencia

Baseline `develop @ 3a3669381f17f6d270736b5c3b07800a1592cf1f`. Autorización
expresa limitada a local y MariaDB 11.4 aislada, sin operaciones Git de escritura,
Railway, staging, producción ni despliegues. C1 estaba revisado y commiteado en
`a2af5d9`; no se reabre su cierre. Diseño, auditoría y handoff leídos completos,
con hashes originales verificados y registrados en
[documento 36](36-league-provenance-and-official-evidence.md#implementación-local-b2c2--fuente-revisada-y-seguridad-de-ejecución).
El GO WITH CONDITIONS de diseño no se confunde con aceptación SQL. La
verificación anterior a la auditoría de implementación queda como histórica:
**no acredita los bytes finales**. La evidencia renovada, vinculada a los seis
hashes finales, está en el apartado de remediación al final de este documento.

La única migración nueva crea, vacías y sin ALTER posterior, genesis, manifests
y observaciones, con los tres CREATE literales revisados. No cambia tablas ni
migraciones históricas, servicios deportivos, contratos API, código de producto
frontend o knowledge. La remediación adapta sólo el harness E2E del frontend.
Los fixtures poblados pertenecen exclusivamente a las pruebas; no hay writers,
loaders, revisiones, fuente v2, backfill ni adopción operacional.

| Verificación | Evidencia y resultado |
| --- | --- |
| Baseline focal previo | 254 tests / 2.003 aserciones / 8,18 s, PASS. Migraciones/persistencia, digests v1, administración, imágenes y guards oficiales. |
| Baseline backend completo | 2.897 tests / 25.447 aserciones / 209,09 s, PASS. |
| Histórico previo a remediación: foco de c2 e histórico | 281 tests / 1.460 aserciones / 24,79 s, PASS. |
| Histórico previo a remediación: backend completo con c2 | 3.090 tests / 26.473 aserciones / 228,44 s, PASS. |
| Histórico previo a remediación: foco en orden inverso | 281 tests / 1.460 aserciones / 25,34 s, PASS. |
| Lint, formato y consistencia | PASS: PHP lint en 14 archivos, Pint, 28 archivos UTF-8/LF/sin espacios finales, 38 enlaces locales añadidos/modificados, migración registrada una vez, migrate:status y git diff --check (incluidos archivos nuevos). |

Comandos reproducibles desde la raíz:

```bash
bash backend/scripts/run-tests.sh --filter='(LeagueProvenance(Migration|Persistence)|CategoryEntryWithdrawalMigration|CategoryEntryWithdrawalPersistence|CategoryOfficialResultMigration|CategoryOfficialResultPersistence)Test'
bash backend/scripts/run-tests.sh
bash backend/scripts/run-tests.sh --filter='(LeagueProvenance(Migration|Persistence)|CategoryEntryWithdrawalMigration|CategoryEntryWithdrawalPersistence|CategoryOfficialResultMigration|CategoryOfficialResultPersistence)Test' --order-by=reverse
```

Logs locales de verificación: `/tmp/galotxas-b2c2-focused-pass.log`,
`/tmp/galotxas-b2c2-full.log` y `/tmp/galotxas-b2c2-reverse.log`. El runner
verifica aislamiento, usa `mariadb:11.4` con datos en tmpfs y elimina sólo el
stack de pruebas al terminar. Servidor observado: **11.4.10-MariaDB-ubu2404**;
no se ejecutaron pruebas ni RefreshDatabase contra bases persistentes.

### Matriz SQL y de fallos ejecutada

- SHOW CREATE TABLE completo de las tres tablas, comparado con `*.effective.sql`
  revisados; columnas/nulos/collations/engine/row format, índices, ocho FK y
  acciones UPDATE/DELETE. FK autorreferente y claves triples de genesis,
  predecesor y manifest observado, con orden exacto de columnas. Los rechazos
  reales de FK en línea después de preflight no dejan una tabla parcial en
  ninguno de los tres CREATE. DROP de manifest autorreferente vacío funciona
  con FK activas durante compensación.
- CHECK y semántica NULL: actores user/system (incluidas mezclas, unknown,
  mayúsculas y nulos inválidos), frontera/origen, writer no vacío, hashes
  minúsculos, JSON válido, UUIDv4, secuencia y predecesor contiguos, unicidad de
  run por categoría y de retirada observada, contextos con ambas referencias
  manifestadas o ambas nulas, origen y versión positiva/nula. Payload Unicode,
  escapes y más de 100 KB conservan bytes/digest y microsegundos.
- Genesis sola permite DELETE directo y ancestral. Manifest generado/adoptado
  y observaciones con/sin manifest rechazan DELETE SQL, de modelo y masivo en
  categoría/campeonato/temporada. Las pruebas comparan todas las filas antes y
  después del error 1451: se conservan hermanas, equipos, inscripciones y
  solicitudes, incluidas ramas SET NULL. Retirada, entrada, jugador/usuario y
  equipo observados encuentran la barrera FK; genesis y manifest referenciados
  no pueden eliminarse ni cambiar su digest consumido.
- Límites históricos expresamente probados: partido, ronda, lado o ganador
  previo pueden destruir evidencia hija sin borrar retirada/observación; IDs
  por valor del manifest no retienen fixtures reemplazables. La cola sin
  consumidores y observación hija no reciben append-only universal por FK.
  Membresía de dobles y autoría viva siguen necesitando guards existentes y
  futuros. No se cambia el test histórico que espera cascada de retirada sin
  observación al borrar categoría: c2 no implementa E6 legacy.
- Autoría histórica nueva conservada por valor tras eliminar cuenta; no se
  añaden FK a usuarios. Oficiales vigentes y reabiertos, snapshots y actores
  históricos conservan sus constraints y regresión anteriores.
- Seis llamadas directas a runner->up(), tres con KILL antes de enviar CREATE
  y tres con KILL **después de que PDO::exec(CREATE) haya retornado éxito**:
  en estas últimas falla SELECT 1 dentro del wrapper de inyección antes de
  retornar al runner. No hay replay, se conserva outcome_unknown y los objetos
  creados, sin DROP; se bloquea otro intento aun sin tablas visibles. La
  incertidumbre se inyecta en la frontera del wrapper: **no hay pérdida real
  del ACK ni fallo durante un CREATE en curso**, y estos seis casos no pasan
  por Laravel Migrator. La descripción anterior que afirmaba pérdida de ACK
  era imprecisa y queda corregida. El Migrator se ejercita por separado en
  bootstrap normal y en rechazo remoto, sin atribuirle estos seis fallos.
- Fallo antes/después de cada CREATE (seis fronteras), colisión de tabla/vista
  y carrera posterior al preflight; nunca se adopta o elimina la tabla ajena.
  Marcador ajeno, tabla poblada, consumidor inesperado y fallo de DROP detienen
  cleanup y exigen recuperación. El lock WRITE de compensación bloquea una
  inserción entre comprobar vacío y DROP; no se desactivan FK.
- Fallo de ruta y de escritura/fsync del token prepared: cero CREATE. Fallo de
  journal tras CREATE: conservar tabla e intención durable, sin compensación.
  Journal parcial y no terminal bloquea reintentos. Sesiones sin integridad o
  SQL estricto y migrador cooperante simultáneo se rechazan antes del DDL.
- Proceso hijo interrumpido realmente después de CREATE 3 y antes del registro
  Laravel, con la fila de migración ausente en el fixture: siguiente up()
  rechaza adoptar. Se ensayan A (log explícito mediante repositorio Laravel)
  y B (retirar sólo objetos propios verificados y nuevo token) como
  intervenciones sintéticas manuales distintas, sin exponer API operacional.
  down() y --pretend se rechazan sin modificar datos; migrate:status funciona.
- Preflight y sesión PDO fijan y verifican lock_wait_timeout=5, también partiendo
  de un valor heredado de 600. Sobre ambos padres se observaron locks
  MDL_SHARED_READ, MDL_SHARED_WRITE y MDL_SHARED_NO_READ_WRITE compatibles con
  los CREATE ensayados. Un bloqueo global deliberadamente incompatible produjo
  Waiting for backup lock y SQL 1205 a aproximadamente 5,00–5,02 s, sin replay ni
  tabla parcial; lectores posteriores del padre siguieron siendo compatibles.
  Se liberó el lock antes de compensar. METADATA_LOCK_INFO se instaló sólo en
  la instancia desechable, sin nuevos privilegios ni cambios remotos.

### Harness histórico, v1 y límites conservados

`CategoryEntryWithdrawalMigrationTest` conserva sus dos TABLES históricas,
providers, expectativas y todas las inyecciones originales. Antes de retirarlas
suspende las tres dependencias c2 vacías en orden inverso, con comprobación del
esquema y conexión aislada. Restaura retirada y después c2 mediante sus up(),
valida tres tablas vacías y la FK entrante, limpia la caché del trait y trunca
fixtures. Un fallo de restauración lanza error y marca necesario reconstruir
el schema antes de reutilizar el worker. No se edita la migración histórica.

La prueba de preservación prepara una Liga v1 real, oficializa, reabre y crea
segunda versión antes de ejecutar c2: compara **todas las filas**, incluidas
fuentes/digests, filas oficiales y snapshots, y SHOW CREATE TABLE de todas las
tablas históricas antes/después. El registro migrations sólo lo añade Laravel
en ejecución normal. Fixture v1 y servicios de digest/generación/borrado
protegido permanecen idénticos al baseline; SHA-256 del fixture:
`b2fccae208d9aa669410e226c56b12f92efd6a4edf5f1f6116cc8f690075d452`.
La suite completa incluye regresión administrativa Blade/API, borrados de
contenedores/imágenes, competiciones, Copa, retiradas y oficialización v1.

**Alcance de aceptación:** sólo implementación local c2. No acredita guards E6
operacionales ni protección universal de historia legacy. Un error SQL 1451 es
una barrera FK; no es el rechazo HTTP 409/flash que pertenece a c2b/c3/c5.
El último estado normal del journal es schema_verified_awaiting_laravel_record,
sin atribuirle un log Laravel todavía no ejecutado. La recuperación humana y
la conservación fuera de un filesystem efímero siguen siendo necesarias ante
incertidumbre; los journals temporales de tests son fixtures eliminables.

E1–E5 y P1/P2 siguen pendientes; E6 está aprobada por ADR-063. Observabilidad,
backup, freeze/drain, supervisión externa y retención remotas siguen siendo
requisitos documentales sin procedimiento remoto ejecutable. No se inicia c2b
ni se activa retirada, adopción, loaders, writers o fuente oficial v2. Frontend
y knowledge revisados por impacto: ningún contrato ni contenido cambia.

### Archivos del bloque B2.c2

Creados (19):

- [backend/app/Support/Migrations/ExecutionJournal.php](../backend/app/Support/Migrations/ExecutionJournal.php)
- [backend/app/Support/Migrations/ExecutionJournalException.php](../backend/app/Support/Migrations/ExecutionJournalException.php)
- [backend/app/Support/Migrations/LeagueProvenanceMigration.php](../backend/app/Support/Migrations/LeagueProvenanceMigration.php)
- [backend/config/league_provenance_migration.php](../backend/config/league_provenance_migration.php)
- [backend/database/migrations/2026_11_14_000000_create_league_provenance_tables.php](../backend/database/migrations/2026_11_14_000000_create_league_provenance_tables.php)
- [backend/database/schema/league-provenance/category_entry_withdrawal_observations.effective.sql](../backend/database/schema/league-provenance/category_entry_withdrawal_observations.effective.sql)
- [backend/database/schema/league-provenance/category_entry_withdrawal_observations.sql](../backend/database/schema/league-provenance/category_entry_withdrawal_observations.sql)
- [backend/database/schema/league-provenance/league_category_geneses.effective.sql](../backend/database/schema/league-provenance/league_category_geneses.effective.sql)
- [backend/database/schema/league-provenance/league_category_geneses.sql](../backend/database/schema/league-provenance/league_category_geneses.sql)
- [backend/database/schema/league-provenance/league_generation_manifests.effective.sql](../backend/database/schema/league-provenance/league_generation_manifests.effective.sql)
- [backend/database/schema/league-provenance/league_generation_manifests.sql](../backend/database/schema/league-provenance/league_generation_manifests.sql)
- [backend/tests/Concerns/CreatesLeagueProvenanceFixtures.php](../backend/tests/Concerns/CreatesLeagueProvenanceFixtures.php)
- [backend/tests/Concerns/ManagesLeagueProvenanceSchema.php](../backend/tests/Concerns/ManagesLeagueProvenanceSchema.php)
- [backend/tests/Feature/LeagueProvenanceMigrationTest.php](../backend/tests/Feature/LeagueProvenanceMigrationTest.php)
- [backend/tests/Feature/LeagueProvenancePersistenceTest.php](../backend/tests/Feature/LeagueProvenancePersistenceTest.php)
- [backend/tests/Support/LeagueProvenanceFaultRunner.php](../backend/tests/Support/LeagueProvenanceFaultRunner.php)
- [backend/tests/Support/LeagueProvenanceInterruptionWorker.php](../backend/tests/Support/LeagueProvenanceInterruptionWorker.php)
- [backend/tests/Support/LeagueProvenanceMetadataWorker.php](../backend/tests/Support/LeagueProvenanceMetadataWorker.php)
- [backend/tests/bootstrap.php](../backend/tests/bootstrap.php)

Modificados (9):

- [backend/phpunit.xml](../backend/phpunit.xml)
- [backend/tests/Feature/CategoryEntryWithdrawalMigrationTest.php](../backend/tests/Feature/CategoryEntryWithdrawalMigrationTest.php)
- [docs/01-domain.md](../docs/01-domain.md)
- [docs/02-architecture.md](../docs/02-architecture.md)
- [docs/05-testing.md](../docs/05-testing.md)
- [docs/06-roadmap.md](../docs/06-roadmap.md)
- [docs/07-decisions.md](../docs/07-decisions.md)
- [docs/36-league-provenance-and-official-evidence.md](../docs/36-league-provenance-and-official-evidence.md)
- [docs/CURRENT_STATE.md](../docs/CURRENT_STATE.md)


## G0.3-B2.c2 — Remediación de auditoría H-1 / M-1–M-4

Autorización del usuario limitada al bloque local existente sobre `develop @
3a36693`, sin escrituras Git, remotos, snapshots persistentes ni fases
posteriores. Esta evidencia sustituye la aceptación anterior para los archivos
finales. No se modifica ningún CREATE ni su representación efectiva en esta
remediación; se recalculan y fijan sus seis hashes y se repiten las pruebas.

### Identidad exacta de los SQL finales

Directorio: `backend/database/schema/league-provenance/`.

| Archivo | SHA-256 |
| --- | --- |
| league_category_geneses.sql | `cd3c8de4bf3a922d19f9e65c78ba9d455dcb1bb621e6966348ea53f0d50fd68a` |
| league_category_geneses.effective.sql | `6d243c16905a79b5ee8ad9f32c40eebe592561ffdcaa281006e72e7782db38c1` |
| league_generation_manifests.sql | `f7ea570504726050a08ea314825b6e6f0a3de836351969692856646c0efb2714` |
| league_generation_manifests.effective.sql | `ee516d4089ab2d77b255d3785de23a99f34c72f30ad5f98f9c6ae058efb689d3` |
| category_entry_withdrawal_observations.sql | `ab14df5b745f2640a041139dd6764030186789986a555b427a2a2e966052e1ea` |
| category_entry_withdrawal_observations.effective.sql | `db4965cfe696d79466b6eed00fa91de156c8024c2c5928423455f0be322b9210` |

Los seis valores se comprueban antes de CREATE y se registran en prepared.
Se capturó `/tmp/galotxas-b2c2-remediation/final-sql.sha256` antes de las nuevas
pruebas y se contrasta al terminar. El bootstrap E2E imprime los mismos seis
hashes leídos durante su ejecución y verifica el journal, esquema y fila del
Migrator. Se conserva `mariadb:11.4`; patch real de PHPUnit y E2E:
**11.4.10-MariaDB-ubu2404**. Las pruebas de divergencia de representación con
11.4.99 son simuladas, no verificaciones de ese patch. Se mantiene la comparación
estricta anterior y el diagnóstico incluye versión y hashes esperado/observado.

### Compatibilidad y seguridad

- H-1: E2E sólo admite driver MariaDB, host db, puerto 3306, base/usuario
  galotxas_e2e, sin prefijo, URL, socket ni topologías alternativas; el PDO debe
  corresponder realmente a la base/usuario esperados. Las conexiones locales
  se limitan al Compose conocido o loopback:3307. PHPUnit usa test-db y sus
  propias credenciales/base. Casos positivos y rechazos de entornos desconocidos,
  remotos, base persistente de desarrollo y overrides se prueban sin abrir
  conexiones externas.
- El journal E2E se configura explícitamente en tmpfs de app. La guarda Docker
  exige por separado /var/lib/mysql tmpfs en el servicio de MariaDB, sin volumen
  persistente; no acepta el tmpfs de app como evidencia de aislamiento de DB.
  backend/.env.example y backend/README.md documentan la creación del directorio
  persistente local para composer setup y artisan migrate, sin fallback ni
  creación automática. Esos workflows sobre la base persistente de desarrollo
  se documentan; no se ejecutan en esta remediación.
- M-2: c2 y las migraciones posteriores están bloqueadas en Railway
  staging/producción, incluso con migrate --force. Se requiere procedimiento
  remoto independientemente revisado y específicamente autorizado; sin bypass,
  fallback ni autorización derivada de local. Dos tests del Migrator con etiquetas
  remotas sobre la única DB PHPUnit comprueban rechazo, cero tablas/journal y
  que una migración posterior sintética no se ejecuta. No son conexiones remotas.
- M-4: los seis tests conservan KILL real pero sólo antes del envío o después
  de CREATE reconocido y antes del retorno del wrapper al runner. Ninguno mata
  un CREATE en curso ni pierde realmente su ACK. El camino incierto es una
  inyección del wrapper; el spy del reconnector de la conexión Laravel por
  defecto no se invoca. La exclusión estructural de replay proviene del PDO
  directo, fuera de Connection::run/statement. Éxito del Migrator y registro
  normal se verifican aparte en bootstrap; los seis fallos llaman al runner
  directamente. Tampoco se atribuye al Migrator el crash de su proceso hijo.
- Mantenimiento: se retiran PROCESSLIST sin consumo del resultado y flock por
  archivo aleatorio exclusivo de un writer. Se conservan GET_LOCK por schema,
  fopen x+b exclusivo, permisos 0600, comprobación de escritura, fflush, fsync,
  barrera de journal, sesión PDO sin retry y recuperación conservadora. Las
  consultas PROCESSLIST de los ensayos MDL permanecen porque sí evalúan locks.

### Resultados renovados

| Verificación sobre los hashes finales | Resultado |
| --- | --- |
| Guardas Compose | 17 checks PASS: incluye rechazo de host/usuario/URL/socket antes de cualquier migración, tmpfs sólo en app y volumen persistente arbitrario de DB. |
| Foco de migración/persistencia e histórico en orden normal, incluida conexión | 309 tests / 1.541 aserciones / 25,35 s, PASS. |
| Mismo foco en orden inverso | 309 tests / 1.541 aserciones / 23,71 s, PASS. |
| Suite backend completa | 3.118 tests / 26.554 aserciones / 250,26 s, PASS con todas las guardas finales. |
| Bootstrap E2E con migrate --force real | PASS: migración registrada exactamente una vez, tres tablas vacías, SHOW CREATE TABLE exacto y journal con los seis hashes finales. |
| Playwright Chromium: mvp-smoke, auth-session, cup, dashboard-navigation | 33 passed / 1,5 min con todas las guardas finales; sin retries. |
| Lint, formato, consistencia y diff | PASS: PHP lint (16 archivos), Pint, ESLint del smoke, bash -n de guardas/runner, migrate:status/registro único, enlaces locales, UTF-8/LF y git diff --check (también archivos nuevos). |

El primer intento Playwright pasó el bootstrap y 15 escenarios, falló en un
selector antiguo del registro que exigía asterisco en Nivel de juego y dejó
17 sin ejecutar por la suite serial. El contrato y los tests actuales de Register
ya declaran el nivel opcional. Se actualiza sólo ese selector al spinbutton
con su nombre real, sin cambio de producto, se reinicia el stack y se ejecutan
los 33 escenarios completos con éxito. No se omite ningún caso para conseguir
el PASS.

Comandos ejecutados desde la raíz:

```bash
bash backend/docker/test-compose-isolation-guard.sh
bash backend/scripts/run-tests.sh --filter='(LeagueProvenance|CategoryEntryWithdrawalMigration|CategoryEntryWithdrawalPersistence|CategoryOfficialResultMigration|CategoryOfficialResultPersistence)'
bash backend/scripts/run-tests.sh
bash backend/scripts/run-tests.sh --filter='(LeagueProvenance|CategoryEntryWithdrawalMigration|CategoryEntryWithdrawalPersistence|CategoryOfficialResultMigration|CategoryOfficialResultPersistence)' --order-by=reverse
bash frontend/scripts/run-e2e.sh mvp-smoke.spec.js auth-session.spec.js cup.spec.js dashboard-navigation.spec.js
```

Logs y manifiesto de verificación en `/tmp/galotxas-b2c2-remediation/`:
`targeted.log`, `full.log`, `reverse.log`, `e2e.log` (fallo inicial),
`e2e-final.log`, `full-final.log`, `e2e-verified.log`, `isolation-final.log`
y `final-sql.sha256`. Los directorios de journal
son fixtures separados de cada proceso/stack; el journal persistente local
no se usa en estas pruebas. Datos/SQL sólo se ejecutan en las bases desechables
MariaDB de tests/E2E. No se accede a Railway, staging, producción ni snapshots.

El PASS local no elimina el bloqueo remoto ni acredita conformidad operacional
E6. E1–E5 y P1/P2 siguen pendientes; no hay writers, guards de c2b, loaders,
adopción, activación de retirada ni fuente oficial v2 nuevos.

### Archivos de la remediación

- [backend/.env.example](../backend/.env.example)
- [backend/README.md](../backend/README.md)
- [backend/app/Support/Migrations/LeagueProvenanceMigration.php](../backend/app/Support/Migrations/LeagueProvenanceMigration.php)
- [backend/app/Support/Migrations/ExecutionJournal.php](../backend/app/Support/Migrations/ExecutionJournal.php)
- [backend/docker/docker-compose.e2e.yml](../backend/docker/docker-compose.e2e.yml)
- [backend/docker/compose-isolation-guard.sh](../backend/docker/compose-isolation-guard.sh)
- [backend/docker/test-compose-isolation-guard.sh](../backend/docker/test-compose-isolation-guard.sh)
- [backend/tests/Feature/LeagueProvenanceMigrationTest.php](../backend/tests/Feature/LeagueProvenanceMigrationTest.php)
- [backend/tests/Feature/LeagueProvenancePersistenceTest.php](../backend/tests/Feature/LeagueProvenancePersistenceTest.php)
- [backend/tests/Unit/LeagueProvenanceConnectionGateTest.php](../backend/tests/Unit/LeagueProvenanceConnectionGateTest.php)
- [backend/tests/Support/VerifyLeagueProvenanceE2EBootstrap.php](../backend/tests/Support/VerifyLeagueProvenanceE2EBootstrap.php)
- [frontend/scripts/run-e2e.sh](../frontend/scripts/run-e2e.sh)
- [frontend/e2e/mvp-smoke.spec.js](../frontend/e2e/mvp-smoke.spec.js)
- [docs/05-testing.md](../docs/05-testing.md)
- [docs/07-decisions.md](../docs/07-decisions.md)
- [docs/13-docker-environment-isolation.md](../docs/13-docker-environment-isolation.md)
- [docs/36-league-provenance-and-official-evidence.md](../docs/36-league-provenance-and-official-evidence.md)
- [docs/CURRENT_STATE.md](../docs/CURRENT_STATE.md)


## G0.3-B2.c2b — Etapa 1 CREATE-only de revisiones de resultado

Autorización exclusiva de implementación de esta etapa sobre `develop @ d62626d`.
Contrato, recuperación y límites: [documento 37](37-result-revision-persistence.md).
No hay writer operacional, modelo, backfill, guard E6 ni política P1/P2 activados.
No se modifica c2 ni sus artefactos protegidos.

Entorno real: runner `backend/scripts/run-tests.sh`, proyecto `galotxas-test`,
base `galotxas_testing` en `test-db`, `/var/lib/mysql` tmpfs y sin mounts
persistentes; comprobación de Docker inspect: `{"/var/lib/mysql":""}` y mounts
vacíos. Único servidor SQL utilizado: **11.4.10-MariaDB-ubu2404**. No se ejecutó
migración sobre desarrollo persistente, Railway, snapshots ni otros destinos.

### Artefactos finales y aceptación SQL

| Archivo | SHA-256 |
| --- | --- |
| `result-revisions/game_match_result_revisions.sql` | `b04827db884619602e1b8b8872c91317af36572f62af06d7c173d3e8ee4624a2` |
| `result-revisions/game_match_result_revisions.effective.sql` | `8a479328068426b2e9fb371f57cd4a67e5c4043d196da2a5e0d826a2d1938e0d` |
| `league-provenance/league_category_geneses.sql` — intacto | `cd3c8de4bf3a922d19f9e65c78ba9d455dcb1bb621e6966348ea53f0d50fd68a` |
| `league-provenance/league_category_geneses.effective.sql` — intacto | `6d243c16905a79b5ee8ad9f32c40eebe592561ffdcaa281006e72e7782db38c1` |
| `league-provenance/league_generation_manifests.sql` — intacto | `f7ea570504726050a08ea314825b6e6f0a3de836351969692856646c0efb2714` |
| `league-provenance/league_generation_manifests.effective.sql` — intacto | `ee516d4089ab2d77b255d3785de23a99f34c72f30ad5f98f9c6ae058efb689d3` |
| `league-provenance/category_entry_withdrawal_observations.sql` — intacto | `ab14df5b745f2640a041139dd6764030186789986a555b427a2a2e966052e1ea` |
| `league-provenance/category_entry_withdrawal_observations.effective.sql` — intacto | `db4965cfe696d79466b6eed00fa91de156c8024c2c5928423455f0be322b9210` |

CREATE real y SHOW CREATE íntegro en PASS: 26 columnas, 9 índices incluyendo
PRIMARY, 6 FK DELETE/UPDATE RESTRICT y 13 CHECK. MariaDB omite RESTRICT por
defecto, hereda utf8mb4_bin y representa BINARY mediante cast, sin alterar la
semántica. Se comprueban acciones FK por information_schema además del texto.
El ejecutor verifica la clave UNIQUE histórica de game_match_id y la clave
triple del manifest sin alterar ninguno de sus padres.

Cobertura SQL: todas las clases de evento permitidas, discriminantes inválidos,
NULL y NOT NULL, secuencia inicial/sucesiva, predecesor inmediato/digest/categoría,
unicidad, UUID/hash inválidos, JSON inválido, contexto parcial, actor y motivo,
UTC con microsegundos y bytes UTF-8; FK categoría/partido/manifest/retirada y
causa del mismo partido. Cascadas bloqueadas desde partido, ronda, entradas,
jugador, usuario, equipo y categoría/campeonato/temporada; también la ruta
alternativa por previous_winner_entry_id hacia evidencia causal. Genesis sola
sigue permitiendo borrar categoría. Se prueba expresamente que SQL no garantiza
coherencia retirada/categoría/participante, hash correcto, esquema JSON deportivo
ni inmutabilidad universal de la hija.

### Comandos y resultados

```bash
bash backend/scripts/run-tests.sh --filter='GameMatchResultRevision|LeagueProvenance|CategoryEntryWithdrawalMigrationTest'
bash backend/scripts/run-tests.sh --order-by=reverse --filter='GameMatchResultRevision|LeagueProvenance|CategoryEntryWithdrawalMigrationTest'
bash backend/scripts/run-tests.sh
```

| Ejecución | Resultado |
| --- | --- |
| Foco final normal, artefactos finales | PASS: 364 tests / 1.709 aserciones / 28,81 s |
| Foco final inverso, artefactos finales | PASS: 364 tests / 1.709 aserciones / 29,64 s |
| Suite backend completa, artefactos finales | PASS: 3.245 tests / 27.034 aserciones / 233,03 s |

El primer foco combinado tuvo dos fallos en expectativas nuevas del test de
sesión: FK/CHECK desactivados se rechazan en verifySession antes del preflight
esperado. Se corrigieron únicamente las expectativas; ambos focos finales
renuevan esa evidencia en PASS. No queda aprobado ignorar fallos de seguridad. `php -l` de los 13 PHP afectados y `git diff --check`: PASS. Pint en modo comprobación sobre los 13 PHP afectados: PASS. Guardas Compose test/E2E: PASS (sólo configuración). Comparación byte a byte contra d62626d de los seis SQL y otros cinco artefactos c2 protegidos: PASS. El cleanup final retiró los recursos de galotxas-test; los tres contenedores de desarrollo permanecieron activos e intactos.

### Seguridad de migración y harness

- Journal preparado/intención durable antes de un único CREATE; sesión física
  distinta de Laravel, timeout 5 comprobado y sin cambio de timeout de la conexión
  normal. Gate por destino/entorno y verificación del usuario/base reales.
- Pérdida real de conexión mediante KILL antes de CREATE y tras CREATE reconocido:
  un intento, cero reconnector Laravel, journal incierto, sin DROP/replay.
- Fallos inyectados de prepared, create_intent, create_confirmed y cierre del
  journal; directorio ausente; colisión de tabla ajena poblada y FK tardía real;
  población después de CREATE. Nunca adoptar ni eliminar evidencia o tabla ajena.
- Interrupción real de proceso antes de retornar al Migrator conserva tabla y
  ausencia de registro. Up posterior rechaza adopción; Migrator exitoso se prueba
  por separado y registra una vez. Down/pretend/ambient rechazan sin mutar.
- Etiquetas staging/production se prueban sobre la única conexión PHPUnit
  desechable; rechazo antes de conectar PDO DDL, cero CREATE/journal y posterior
  migración de prueba sin ejecutar. No son conexiones a entornos remotos.
- Harnesses históricos de c2 y retirada pasan en ambos órdenes. El helper propio
  c2b rechaza revisión poblada y restaura después de padres y registro c2. Las
  fixtures deliberadamente dañadas se eliminan sólo en teardown aislado explícito,
  nunca por el ejecutor ni como procedimiento operacional.

Límites de la verificación inicial: KILL después de ACK no reproduce pérdida
del ACK real en red; no se interrumpe CREATE en curso ni se acredita fallo físico
de fsync/disco. En esa primera verificación E2E sólo se comprobó como configuración;
el bootstrap real posterior se acredita en la remediación siguiente. No se ejecuta
Playwright ni se acredita una matriz nueva completa de MDL c2b o compatibilidad
con otro patch MariaDB. No hay recuperación operacional, cambios de servicio o
despliegue remoto. La auditoría independiente posterior no encontró BLOCKER/HIGH;
su condición obligatoria era el bootstrap E2E real, satisfecho a continuación.

### Remediación final de auditoría: bootstrap E2E real — PASS

Ejecutado el **2026-11-15**, sobre `develop @ d62626d`, conservando los 23
archivos de etapa 1 sin cambios de implementación. Se utiliza el Compose E2E
existente, sólo servicios `db` y `app`, con migración Laravel real desde una base
vacía. No se ejecutan seeders, servicio web ni Playwright. No hubo defecto
funcional que corregir ni motivo para repetir la suite backend completa.

#### Aislamiento comprobado antes de migrar

- Guarda existente `compose-isolation-guard.sh verify e2e`: PASS. No había
  contenedores, redes ni volúmenes del proyecto `galotxas-e2e` antes del arranque.
- Configuración resuelta y runtime: `APP_ENV=e2e`, driver `mariadb`,
  `db:3306/galotxas_e2e`, usuario `galotxas_e2e`, URL/socket vacíos. Ambos
  ejecutores aceptan exclusivamente esa conexión E2E antes de abrir PDO.
- El DNS `db` coincide con la IP inspeccionada del nuevo contenedor desechable;
  SQL confirma `DATABASE()=galotxas_e2e`, `CURRENT_USER()=galotxas_e2e@%` y
  **`VERSION()=11.4.10-MariaDB-ubu2404`**. Antes de migrar hay cero tablas.
- MariaDB: `HostConfig.Tmpfs={"/var/lib/mysql":""}`, `Mounts=[]`; `/proc/mounts`
  confirma `/var/lib/mysql tmpfs`. No se reutiliza almacenamiento ni snapshots.
- Journals independientes en tmpfs, verificados también en `/proc/mounts`,
  directorios inicialmente vacíos y escribibles:
  `/var/lib/galotxas-migration-journal` y
  `/var/lib/galotxas-result-revision-journal`, uid/gid 1000 y modo 0700.
- Ambos contenedores pertenecen únicamente a `galotxas-e2e_e2e`. No se conecta
  a desarrollo persistente, Railway, staging o producción. Los IDs, tiempos de
  arranque y estado de los tres contenedores de desarrollo son idénticos antes
  y después; sólo se inspecciona su metadata Docker.

#### Comandos ejecutados y evidencia

Desde la raíz, la secuencia completa queda en
`/tmp/galotxas-c2b-e2e-audit/bootstrap.sh`; se ejecutó con:

```bash
bash /tmp/galotxas-c2b-e2e-audit/bootstrap.sh > /tmp/galotxas-c2b-e2e-audit/bootstrap.log 2>&1
```

Comandos principales del script, incluidos los verificadores temporales de
sólo lectura y el teardown obligatorio mediante trap:

```bash
bash backend/docker/compose-isolation-guard.sh verify e2e galotxas-e2e backend/docker/docker-compose.e2e.yml
COMPOSE=(docker compose --project-name galotxas-e2e --file backend/docker/docker-compose.e2e.yml)
AUDIT=/tmp/galotxas-c2b-e2e-audit
"${COMPOSE[@]}" config --format json > "$AUDIT/compose-config.json"
"${COMPOSE[@]}" up --detach --build --wait db app
app_id=$("${COMPOSE[@]}" ps --quiet app)
db_id=$("${COMPOSE[@]}" ps --quiet db)
docker inspect "$app_id" "$db_id" > "$AUDIT/runtime-inspect.json"
"${COMPOSE[@]}" exec --no-TTY db sh -c 'awk '\''$2=="/var/lib/mysql" {print "DATABASE MOUNT",$2,$3; found=($3=="tmpfs")} END {exit !found}'\'' /proc/mounts'
db_ip=$(docker inspect "$db_id" --format '{{(index .NetworkSettings.Networks "galotxas-e2e_e2e").IPAddress}}')
"${COMPOSE[@]}" exec --no-TTY -e "C2B_EXPECTED_DATABASE_IP=$db_ip" app php < "$AUDIT/preflight.php"
"${COMPOSE[@]}" exec --no-TTY app php artisan migrate --force
"${COMPOSE[@]}" exec --no-TTY app php tests/Support/VerifyLeagueProvenanceE2EBootstrap.php
"${COMPOSE[@]}" exec --no-TTY app php < "$AUDIT/verify.php"
docker cp "$app_id:/tmp/c2b-e2e-show-create.sql" "$AUDIT/show-create.sql"
docker exec -i "$app_id" php < "$AUDIT/export-journals.php" > "$AUDIT/journal-export.json"
bash backend/docker/safe-compose-down.sh e2e galotxas-e2e backend/docker/docker-compose.e2e.yml
```

`preflight.php` valida entorno, allowlists, identidad SQL, DNS, mounts y base
vacía antes del Migrator. `verify.php` invoca el verificador efectivo del ejecutor
c2b y contrasta además SHOW CREATE completo, comentario/token, secuencia y
metadata de journal, permisos, cero filas, registros Laravel y los seis hashes
protegidos de c2. Son verificadores efímeros de esta revisión, no nueva
infraestructura del repositorio. El exportador lee los journals desde el
contenedor aún activo y conserva sus bytes antes de retirar los tmpfs.

#### Resultados observados

| Comprobación real | Resultado |
| --- | --- |
| Migrator Laravel, incluyendo B2.c2 y B2.c2b | PASS; ambas migraciones `DONE`, salida global 0. |
| `game_match_result_revisions` | Existe, **0 filas**. |
| SHOW CREATE TABLE completo | Coincidencia exacta con el SQL efectivo; sólo se normaliza el token del comentario. Incluye columnas, índices, collations, FK y CHECK. |
| DDL c2b SHA-256 | `b04827db884619602e1b8b8872c91317af36572f62af06d7c173d3e8ee4624a2` |
| SQL efectivo c2b SHA-256 | `8a479328068426b2e9fb371f57cd4a67e5c4043d196da2a5e0d826a2d1938e0d` |
| Comentario de tabla = marcador del journal | `galotxas:g03-b2c2b:fde44157432f9ce4cbe3afcecc312065`, PASS. |
| Journal c2b | `fde44157432f9ce4cbe3afcecc312065.jsonl`, modo 0600; secuencias 1, 2, 3, 4. |
| Estados durables c2b, en orden | `prepared` → `create_intent` → `create_confirmed` → `schema_verified_awaiting_laravel_record`. |
| Metadata de los cuatro eventos | Mismo token, destino E2E, versión, baseline, hashes DDL/efectivo/migración/ejecutor y `lock_wait_timeout=5`, PASS. |
| Registro Laravel c2b | Exactamente **1**, migración `2026_11_15_000000_create_game_match_result_revisions_table`, batch 1. |
| Verificador E2E existente de B2.c2 | `B2.c2 E2E bootstrap PASS`: 3 tablas vacías, 1 registro Laravel y los 6 hashes originales intactos. |
| Journal c2 | `6be2a2c3af98fc11f23da96a7c864030.jsonl`, 8 eventos, final `schema_verified_awaiting_laravel_record`. |
| Teardown seguro | Salida 0; ningún contenedor, red o volumen del proyecto E2E permanece. Desarrollo intacto. |

Extracto de salida final:

```text
DATABASE MOUNT /var/lib/mysql tmpfs
B2.c2 E2E bootstrap PASS
B2.c2b E2E bootstrap PASS
E2E BOOTSTRAP VERIFICATION PASS; no seed, web or Playwright executed
JOURNAL ARCHIVE PASS c2 6be2a2c3af98fc11f23da96a7c864030.jsonl events=8 sha256=f80fc6e52549d60613d8377c08ab2768e4decc5765a0c65ab1ece7e3b70dc286
JOURNAL ARCHIVE PASS c2b fde44157432f9ce4cbe3afcecc312065.jsonl events=4 sha256=dab242ccf6e7e9b6aaa9606738356bc190c7c545b8c940dd245b730e72041645
E2E CLEANUP status=0; disposable containers/network/volumes absent; development IDs/start times unchanged
```

Evidencia temporal en `/tmp/galotxas-c2b-e2e-audit/`: `bootstrap.log` contiene
comandos expandidos y salidas completas; `show-create.sql`, `compose-config.json`,
`runtime-inspect.json`, `development-before.txt`, `development-after.txt`,
`journal-export.json`, `c2-journal/` y `c2b-journal/` conservan los resultados.
Estos archivos son efímeros; este apartado conserva la evidencia canónica.

El primer bootstrap también pasó y se retiró correctamente; su exportación
con `docker cp` de directorios tmpfs quedó vacía. Se repitió desde
cero con exportación desde PHP antes del teardown, obteniendo los journals
íntegros anteriores. `bootstrap-first.log` conserva ese primer intento. No hubo
fallo de migración, cambio de código ni relajación de verificaciones.

Los seis hashes c2 de la tabla anterior se verificaron otra vez contra los
archivos y el baseline `d62626d`, sin diferencias. La revisión final sólo cambia
`05-testing.md`, `37-result-revision-persistence.md`, `CURRENT_STATE.md` y
`docs/README.md`: evidencia E2E, gate MDL remoto obligatorio, estado junto a los
hitos c2 y enlace al documento 37. El inventario pasa de 23 a 24 archivos.
Se comprueban enlaces, UTF-8/LF, espacios finales, inventario y
`git diff --check`. No se repite backend/Pint por cambios exclusivamente
documentales; siguen vigentes los resultados previos de etapa 1.

**GO para commit de etapa 1 por el usuario.** La condición obligatoria de la
auditoría queda satisfecha. No se activa comportamiento operacional, Stage 2,
P1/P2 ni migración remota. La matriz MDL c2b sobre padres sigue siendo un gate
obligatorio para cualquier futuro procedimiento remoto, como exige el documento
37; no es una verificación ejecutada en esta remediación.


## G0.3-B2.c2b — Etapa 2: writers y precondiciones administrativas

Autorización exclusiva para implementación local y MariaDB 11.4 aislada desde
`develop @ 25eaa15`. Los tres documentos D1/D2 anteriores se conservan y
actualizan. Fuentes y SHA-256, contratos, cobertura y límites:
[38-result-revision-writers.md](38-result-revision-writers.md).
La auditoría diferencial del diseño previo no se presenta como auditoría de la
adenda final ni de esta implementación.

### Entorno y resultados

Runner oficial `bash backend/scripts/run-tests.sh`, proyecto `galotxas-test`,
MariaDB **11.4.10-MariaDB-ubu2404**, base `galotxas_testing` en `test-db`, tmpfs
`/var/lib/mysql` conforme al Compose protegido por las guardas del repositorio.
No se ha migrado ni modificado ninguna base persistente ni entorno remoto.
Las tablas de Stage 1 se crean sólo mediante su harness existente en la base
sintética desechable; no se recrean sus artefactos de implementación.

| Verificación | Resultado |
| --- | --- |
| SHA-256 de los cinco Markdown recibidos | PASS, todos OK. |
| Fase A, writer/canonicalización/clasificación inicial | 47 tests / 54 aserciones, PASS. |
| Foco de integración/concurrencia previo al cierre | 55 tests / 281 aserciones, PASS. |
| KILL CONNECTION real raíz/ambient, vectores/predicados y dos casos históricos de migración | 50 tests / 91 aserciones, PASS. |
| Primera suite completa con 512 MB | 3.369 tests / 27.414 aserciones, 253,68 s, exit 0. |
| Suite completa sobre el estado final | **3.373 tests / 27.442 aserciones, 255,70 s, exit 0; PASS.** |
| Frontend, hook useConflicts con Node 22.23.0 | 1 archivo / 2 tests, PASS. |
| ESLint de los dos archivos frontend afectados | PASS. |
| Build frontend, incluidos checks legal y SEO | PASS. |
| Pint acotado y php -l | 53 archivos PHP, PASS. |
| git diff --check, UTF-8/LF y ausencia de espacios finales nuevos | PASS; 65 archivos del cambio revisados. |

Comandos reproducibles:

```bash
bash backend/scripts/run-tests.sh -d memory_limit=512M
# Desde frontend, con Node 22:
npm run test:run -- src/hooks/useConflicts.test.jsx
npm exec -- eslint src/hooks/useConflicts.js src/hooks/useConflicts.test.jsx
npm run build
```

**Limitación del runner completo:** dos intentos con el límite predeterminado
256 MB agotaron memoria en `Intervention/Image/Drivers/Gd/Cloner.php`, después
crecieron los diagnósticos del proceso fallido. No constituyen suites completas
PASS. Se amplió a 512 MB exclusivamente mediante `-d` en el proceso de pruebas;
no se cambió php.ini, Docker, configuración de producción ni código de imágenes.
Ese presupuesto de 512 MB fue la condición inicial. La remediación M-3
posterior, documentada abajo, investiga y sustituye esa condición con limpieza
de memoria entre casos y conserva el límite oficial de 256 MB.

### Cobertura y rollback

- Predicados administrativos excluyentes: creación, corrección, validación,
  reset con eliminación efectiva, estado, atribución y no-op. Null y cero se
  distinguen; vacíos submitted/under_review y cambios combinados cubiertos.
- D2 conserva actores al cambiar calendario y no añade revisión. La validación
  explícita ya validada modifica atribución cuando procede, no duplica validación.
- D1: tokens ausentes/malformados 422, obsoletos 409/flash, dos administradores
  con la misma precondición y ABA deportivo mediante cabeza distinta.
- Reportes: primer reporte, coincidencia y discrepancia, confirmación rival
  leída dentro del servicio y dos lados concurrentes sin token administrativo.
- Retirada: cancelación y anulación legacy, resultados genuinos conservados,
  cancelaciones anteriores, retry exacto, retry histórico sin revisiones y
  rechazo de instrumentación parcial o corrupta sin duplicación/reparación.
- Cadenas: versiones, forma canónica, digest, predecesor inmediato, categoría,
  entradas y correspondencia con el estado vivo. Manifest de categoría sin
  pertenencia acreditada de fixture permanece legacy_unproven.
- Fallo después de cada escritura: administración 2 fronteras; primer reporte
  3; acuerdo 5; discrepancia 5; retirada de un partido 5; retirada de dos
  partidos 8. Se comparan filas de partido, reportes, retirada/evidencia,
  entrada y revisiones con su snapshot previo. No hay jobs post-commit.
- Errores SQL sintéticos 1213/1205 emitidos por SIGNAL en el INSERT de revisión:
  no ejecutan por sí mismos un deadlock real de InnoDB. Raíz sin
  cambios y fatal externo con rollback también del trabajo previo del llamador.
  La suite existente conserva los ensayos de deadlock y timeout reales.
- KILL CONNECTION real justo antes de insertar la revisión, tras escrituras
  deportivas intermedias: raíz y ambient. Un observador independiente acredita
  rollback de partido/reportes/journal y del marcador externo; no hay replay.
- Sustitución de PDO en BEGIN: rechazo antes de mutar. Error inyectado tras
  commit real: la excepción se propaga y las filas confirmadas permanecen una
  sola vez. No se simula una pérdida real del ACK en red ni se afirma rollback
  para ese caso incierto.

### Concurrencia y compatibilidad

C26 usa procesos y conexiones independientes, barreras con publicación atómica,
connection IDs y `INNODB_LOCK_WAITS`/`INNODB_TRX`, sin inferir espera por sleep o
PROCESSLIST. Doce variantes cubren acuerdos/discrepancias y propuestas/
confirmaciones de reprogramación; tokens viejos/nuevos, raíz RC y RR externa
donde está soportada. Se comparan filas, eventos y cadena sin discontinuidad
falsa. El polling deja renovar la caché de information_schema; el avance exige
una fila real de espera.

También se prueban dos administradores concurrentes con un token, reportes
opuestos simultáneos, GET RR coherente mientras confirma un reporte sin lock X
del lector, y una ocupación solapada de otra categoría confirmada después del
lookup inicial. Las carreras de modalidad preservan singles frente al intento
de cambiar a doubles mientras reportes/retirada trabajan bajo el mutex de
categoría, sin shared locks de campeonato nuevos.

Los tests que requieren éxito de updateFromAdmin o formularios raíz se adaptan
a DatabaseTruncation. La limpieza posterior impide contaminar las clases que
conservan RefreshDatabase. Los workers administrativos usan las raíces reales
y barreras de observación SQL, sin una transacción envolvente ni bypass de
producción para testing. El caso anterior de rollback externo de edición
administrativa se sustituye por rechazo de ambient y fault injection en raíz,
porque ese contrato externo ya no está soportado.

La suite completa incluye oficialización Liga/Copa, ranking, retirada v2,
fuente v1, ocupación/reprogramaciones y los harnesses c2/c2b en el orden normal.
No se alteran sus payloads, reglas ni migraciones. Las pruebas históricas de
Stage 1 siguen verificando sus límites de SQL, cascadas y restauración.

### Integridad y dictamen

Se comparan contra `25eaa15` los SQL literales/efectivos, migraciones, ejecutores,
journal genérico y configuración protegida, además de la fixture v1 y los
servicios de rankings y snapshots/digests oficiales. Sin modificación de esos
artefactos: **51 archivos comparados byte a byte con el baseline, ninguno cambiado**.
La fixture league-source-v1 conserva SHA-256
`b2fccae208d9aa669410e226c56b12f92efd6a4edf5f1f6116cc8f690075d452`.
La función analyse/digest de retirada v2 también coincide descontando formato.
El inventario inicial era de 65 archivos; tras M-1–M-5 abarcaba 78. La
corrección final N-1 lo amplía a 81; el inventario vigente está en el documento 38.

P1/P2 y E6 de contenedores siguen PENDING. No hay c3, preview v3, backfill,
reconstrucción, purga, reparación automática ni autorización remota. La historia
previa no observada no se inventa. Subsisten los límites de ABA puro de calendario,
desaparición total del journal sin testigo, retención de IDs y SQL privilegiado
explicados en el documento 38. Pendiente de auditoría independiente del cambio
completo sin commit por el usuario.

**Dictamen inicial previo a la remediación: GO WITH CONDITIONS para auditoría independiente de Stage 2.**
La suite ampliada se verifica con 512 MB; el runner predeterminado de 256 MB
no completó aquella regresión. El resultado vigente tras M-3 se registra abajo.
No hay aceptación de implementación remota
ni auditoría independiente de implementación realizada en este bloque.


## G0.3-B2.c2b Stage 2 — Remediación focal de auditoría M-1 a M-5

Auditoría de implementación comunicada por el usuario: GO WITH CONDITIONS,
sin BLOCKER/HIGH; cinco MEDIUM previos al commit. M-1 a M-5 quedan **RESOLVED**
en el alcance local autorizado. Contrato, límite interino E6 e inventarios:
[documento 38](38-result-revision-writers.md#remediación-focal-de-auditoría-independiente--m-1-a-m-5).
No se ha ejecutado ninguna operación Git de escritura, acceso a base persistente,
Railway, migración remota ni despliegue.

### Resultado final y logs brutos

| Verificación | Resultado | Evidencia local completa |
| --- | --- | --- |
| Foco HTML/FK/writers/generación/ocupación | **160 passed / 933 aserciones, 18,65 s, exit 0** | `/tmp/galotxas-stage2-remediation-focused-final.log` y `.exit` |
| Backend completo, MariaDB 11.4.10 desechable, límite oficial 256 MB | **3.386 passed / 27.677 aserciones, 273,27 s, exit 0** | `/tmp/galotxas-stage2-remediation-backend-final.log` y `.exit` |
| React useConflicts | **1 archivo / 3 tests, PASS**, Node 22.23.0 | `/tmp/galotxas-stage2-remediation-frontend.log` |
| ESLint de hook y tests | PASS, exit 0 | `/tmp/galotxas-stage2-remediation-eslint.log` |
| Build de producción frontend, checks legal y SEO | PASS, exit 0 | `/tmp/galotxas-stage2-remediation-build.log` |
| Pint --test / php -l, alcance Stage 2 completo | **62 archivos PHP / 65 archivos PHP y Blade, PASS** | `/tmp/galotxas-stage2-remediation-pint-check.log` y `/tmp/galotxas-stage2-remediation-lint.log` |
| git diff --check / UTF-8 / LF | PASS al cierre | Inventario del documento 38 |
| SQL/migraciones/ejecutores protegidos y oficiales/rankings | **51 archivos idénticos byte a byte a 25eaa15** | `/tmp/galotxas-stage2-remediation-integrity.json` |

El log final conserva stdout/stderr completos y el resumen sin filtrado; el
archivo `.exit` contiene el returncode bruto del runner. El stack test se retiró
por su cleanup oficial. Todos los ensayos usaron las guardas y el tmpfs del
Compose de tests, nunca el desarrollo persistente.

Comandos del estado final:

```bash
# Runner oficial, sin -d memory_limit ni cambio de php.ini:
bash backend/scripts/run-tests.sh --bootstrap tests/Support/MemoryProfileBootstrap.php
# La instrumentación incluye el bootstrap original de tests y no fuerza GC.
# La limpieza entre casos reside en Tests\TestCase, también sin instrumentación.
bash backend/scripts/run-tests.sh
# Desde frontend con Node 22:
npm run test:run -- src/hooks/useConflicts.test.jsx
npm exec -- eslint src/hooks/useConflicts.js src/hooks/useConflicts.test.jsx
npm run build
```

El primer comando es el ejecutado para el resultado completo final y sus
mediciones; el segundo es la entrada normal equivalente sin métricas adicionales.
El runner y su configuración siguen en 256 MB. No se afirma haber medido RSS:
los valores siguientes son heap PHP asignado mediante memory_get_peak_usage(true),
tomando el máximo de todas las muestras, porque PHPUnit reinicia el pico por caso.

### M-3 — Investigación de memoria y comparación controlada

| Ensayo a 256 MB | Estado / salida bruta | Máximo PHP asignado observado |
| --- | --- | --- |
| Stage 1 @25eaa15, exportación temporal con el mismo vendor/composer.lock | **3.245 passed / 27.034 aserciones, 228,32 s, exit 0** | **266.219.520 bytes / 253,89 MiB** |
| Stage 2 antes de la limpieza de memoria | OOM en Cloner.php, sin resumen completo, **exit 255** | **268.316.672 bytes / 255,89 MiB**; al abortar: 265.289.728 bytes asignados e intento adicional de 5.120.001 bytes |
| Ensayo diagnóstico GC después de cada caso | Imágenes completadas, 3.377 passed / 2 aserciones de tipo fallidas, exit 1 | **264.122.368 bytes / 251,89 MiB** |
| Remediación final: GC y caché del asignador tras teardown Laravel | **3.386 passed / 27.677 aserciones, exit 0** | **215.887.872 bytes / 205,89 MiB** |

Stage 1 se exportó desde Git de sólo lectura a `/tmp`, sin cambiar la rama ni
el árbol compartido. Se copiaron las dependencias ya instaladas y se comprobó
igualdad de composer.lock. Se usó una clave pública sintética en .env.testing;
no se copió configuración privada. Un primer control sin esa clave produjo
MissingAppKeyException, exit 2, y se excluye de la comparación válida. Su log
se conserva también. El control válido reproduce exactamente los 3.245 tests /
27.034 aserciones del cierre Stage 1 ya documentado.

La instrumentación de tests preparados/finalizados registra memoria usada,
asignada, pico y gc_status. La rama diagnóstica de GC mostró hasta
**20.661.984 bytes recuperados entre casos** en
CategoryCompetitionPdfRendererTest::test_renderer_escalates_presets_and_still_returns_exactly_one_page.
En el caso donde abortó Stage 2, el heap usado al comenzar era 189.272.536 bytes;
en el control Stage 1 válido, 183.307.288; con GC diagnóstico, 184.826.184.
El número de roots y la fase del GC automático también difieren entre suites.
El buffer de imagen fue el punto de fallo, no una prueba de que las imágenes
hubieran introducido la regresión.

Se revisaron las retenciones: el writer no mantiene cachés estáticas ni arrays
de cadenas entre operaciones; DTOs y snapshots son locales. DatabaseTruncation
conserva metadatos tabulares por clase, no resultados deportivos. Los workers
ya terminan procesos y eliminan sus barreras; sus tests se ejecutan después del
punto original de OOM y no explican ese fallo. La ampliación de clases/casos y
el uso de fixtures/teardown cambian el margen y el momento de GC. La retención
cíclica recuperable y la caché del asignador son demostrables; no se atribuye
sin heap dump una fuga permanente específica a un servicio.

La corrección recoge ciclos y libera la caché del asignador en Tests\TestCase,
**después** de parent::tearDown(), incluso si éste falla. No vacía caches
semánticas de migraciones ni relaja escrituras, locks, snapshots o verificaciones
de cadena. Mantiene el límite oficial de **256 MB** y deja unos **50,11 MiB de
margen observado** en la suite final. No se modifica la configuración de
producción ni se impone 512 MB como requisito del runner.

Logs de la investigación:

- `/tmp/galotxas-stage1-memory-control-keyed.log` y `.exit`: control válido Stage 1.
- `/tmp/galotxas-stage1-memory-control.log` y `.exit`: control inicial inválido sin clave; excluido.
- `/tmp/galotxas-stage2-remediation-memory-before.log` y `.exit`: OOM reproducido.
- `/tmp/galotxas-stage2-remediation-memory-gc.log` y `.exit`: diagnóstico A/B; las dos aserciones esperaban RuntimeException exacta y se adaptaron a ScheduleGenerationException antes del foco y suite finales.
- `/tmp/galotxas-stage2-remediation-memory-summary.json`: picos, resúmenes, SHA-256 y salidas brutas de los cuatro ensayos comparados.

Los intentos focales anteriores se conservan en
`/tmp/galotxas-stage2-remediation-focused.log` y `.exit`; sus tres fallos de
harness (verbo HTTP DELETE e importación de clase) están corregidos en el foco
final. No se presentan como resultados PASS.

### M-1, M-2, M-4 y M-5 — Regresiones comprobadas

- Flash de conflicto obsoleto visible en el GET posterior, con role=alert.
  Token ausente/malformado: error write_precondition visible. Rechazos sin
  cambios de partido/reportes/revisiones; API conserva 422/409.
- Token extraído del HTML real, por action y asociación form=id, para Liga y
  Copa; éxito autorizado y revisión correspondiente. El token de otro partido
  se rechaza; calendario puro conserva autores y no crea revisión. Conflicto:
  resolución con token real y rechazo de token viejo o ausente, sin sustitución
  silenciosa del POST.
- FK real fk_gmrr_match: Liga, regeneración de semifinales, finales y borrado
  puro. Revisión conservada tras reset; la eliminación de una fixture anterior
  no revisada también se revierte. Snapshot relacional íntegro e idéntico tras
  el rechazo, transactionLevel=0, excepción reportada sólo en servidor y HTML
  sin SQLSTATE, 1451, nombre de constraint ni stack trace.
- Error 1451 ajeno, RuntimeException inesperada y SQL envuelto: mensaje técnico
  genérico, sin atribución automática de una causa deportiva ni preflight E6.
- GET/HEAD HTML con Referer autorreferente y cadena dañada: 409 sin Location ni
  token. Detalle/colección API: 409 con data:null. Otra categoría sigue accesible;
  no hay reparación ni ocultación parcial de la cadena dañada.
- Tres tests React: token exacto, 409 sin reenvío automático y cambio de selección
  usando el token del detalle actualmente mostrado.
- Reporte duplicado del mismo lado: sin nueva revisión ni alteración de evidencia.
  Retirada causal reasignada a otra retirada existente: rechazo de integridad,
  sin modificación ni reparación de la evidencia alterada sintéticamente.

SIGNAL con errno 1213/1205 es una **inyección SQL sintética**; no ejecuta por sí
solo un deadlock InnoDB. Los ensayos de deadlock y lock timeout reales siguen
siendo los de MatchParticipantConcurrencyTest y las suites de concurrencia
existentes, que también pasan dentro de la regresión completa final.

**Dictamen: GO para auditoría diferencial final y commit gestionado por el
usuario tras su aceptación.** No implica autorización ni conformidad completa
E6 para desplegar. El rechazo preventivo específico de borrado/regeneración
sigue diferido expresamente: sólo FK y error técnico controlado en esta etapa;
P1/P2 y c3 permanecen PENDING.


## G0.3-B2.c2b Stage 2 — Corrección final N-1

Claude confirma por auditoría diferencial M-1–M-5 RESOLVED, sin BLOCKER/HIGH.
N-1 restaura las instrucciones esperadas de calendario mediante
ScheduleGenerationException en las dos políticas y el asignador; el wrapper
«Jornada N» captura sólo ese tipo. No se amplía el handler a RuntimeException
arbitraria ni se cambia la unidad de rollback. Contrato e inventario:
[documento 38](38-result-revision-writers.md#corrección-final-n-1--mensajes-de-calendario-y-frontera-técnica).

### Ejecuciones y evidencia bruta

| Verificación | Resultado | Registro íntegro |
| --- | --- | --- |
| Foco controladores/calendario/FK/HTML/writers/ocupación | **219 passed / 1.482 aserciones, 21,03 s, exit 0** | `/tmp/galotxas-stage2-n1-focused-final.log`, `.exit` y `.command.json` |
| Backend completo, runner plano, 256 MB, MariaDB 11.4.10 desechable | **3.399 passed / 27.832 aserciones, 264,81 s, exit 0** | `/tmp/galotxas-stage2-n1-backend-plain-final.log`, `.exit`, `.command.txt` y `.command.json` |
| Pint --test de todo el alcance PHP Stage 2 | **65 archivos, PASS** | `/tmp/galotxas-stage2-n1-pint.log` |
| php -l, incluidos Blade modificados | **68 archivos, PASS** | `/tmp/galotxas-stage2-n1-php-lint.log` |
| 51 artefactos protegidos contra hashes y git show 25eaa15 | **Idénticos byte a byte** | `/tmp/galotxas-stage2-n1-integrity.json` |

El foco incluye 13 casos nuevos en ResultRevisionRegenerationFailureTest:
siete rechazos de validación, cuatro errores del asignador (uno esperado y tres
técnicos) y dos casos de autorización. Comprueba los flashes renderizados, no
sólo el valor de sesión; snapshots sin escrituras parciales, sin nueva revisión,
rollback de fixtures eliminadas antes del fallo y transactionLevel=0. La FK
real de revisiones sigue rechazando regeneración/borrado y conserva la historia.
La columna gender es NOT NULL: la falta de género se entrega a la política real
en su frontera durante la petición HTTP; no se altera el esquema ni se inserta
una fila inválida. Los demás casos usan filas persistidas reales.

El primer foco se conserva en `/tmp/galotxas-stage2-n1-focused.log`, `.exit`
y `.command.json`: 215 passed / 4 failed, exit 2. Fue un fallo de harness:
se intentó un gender NULL incompatible con el esquema y se pasó un objeto a
assertReported, que espera clase o closure. Ambos se corrigieron antes del foco
final y de la suite completa; no se presenta ese ensayo como PASS.

La ejecución completa final usa exactamente:

```bash
bash backend/scripts/run-tests.sh
```

No incluye --bootstrap diagnóstico ni -d memory_limit. El límite original de
php.ini y el límite efectivo de un proceso PHP del contenedor de tests son
**256M**. Se comprobó la versión **11.4.10-MariaDB-ubu2404** en el contenedor
test-db desechable. Evidencia: `/tmp/galotxas-stage2-n1-environment.log`.
Comando exacto, stdout/stderr completos y returncode bruto del runner:
`/tmp/galotxas-stage2-n1-backend-plain.command.txt`, `.command.json`, `.log`
y `.exit`. No se cambia el runner, bootstrap, configuración ni infraestructura.

M-1–M-5 conservan su implementación; los tests HTML, cadenas, FK y memoria se
incluyen en la regresión. Sin cambios frontend adicionales: la evidencia React,
ESLint y build del cierre M-1–M-5 permanece vigente. No se repite como si fuera
una nueva ejecución N-1.

L-1 queda documentado: contenedores de partidos protegidos pueden responder
500 por FK hasta los guards E6; la activación futura exige verificar
APP_DEBUG=false. L-2: los errores técnicos de Liga se reportan en servidor y
reciben un mensaje genérico. Ningún E6, P1/P2, c3, backfill, purga, migración
remota o despliegue se implementa en esta corrección. Git sigue bajo control
exclusivo del usuario.


### Incidencia observada en el runner plano

La primera ejecución completa sin bootstrap diagnóstico terminó con
**1 failed / 3.398 passed / 27.825 aserciones, 265,24 s, exit 1**, sin OOM.
CompetitionWithdrawalWriterConcurrencyTest::test_writer_first_invalidates_withdrawal_preview_using_real_services
falló en la observación «No category-first wait observed», línea 280 de su
helper race; el log no aporta salida del worker ni una causa SQL. No se afirma
que sea un fallo deportivo ni se declara demostrada una causa de scheduling.
El archivo de esta prueba no se modifica en N-1.

Su repetición aislada pasó **37 tests / 241 aserciones, 7,62 s, exit 0**, sin
cambios de código. Logs íntegros: `/tmp/galotxas-stage2-n1-withdrawal-concurrency.log`,
`.exit` y `.command.json`. La ejecución inicial completa se conserva en
`/tmp/galotxas-stage2-n1-backend-plain.log`, `.exit`, `.command.txt` y
`.command.json`. Una segunda ejecución completa usa el mismo comando plano,
con registros separados `/tmp/galotxas-stage2-n1-backend-plain-final.*`.
La intermitencia de observación queda explícita para la revisión final; no se
relaja ninguna aserción, se salta un caso ni se reintenta una escritura de dominio.

La repetición completa final pasa **3.399 tests / 27.832 aserciones, 264,81 s,
exit 0** con el runner plano y 256 MB. N-1 queda RESOLVED. No se afirma resuelta
la intermitencia del observador: dictamen **GO WITH CONDITIONS para commit local
de Stage 2**, manteniendo su seguimiento. El runner, php.ini, bootstrap original,
phpunit.xml y Compose de tests también coinciden byte a byte con 25eaa15;
evidencia: `/tmp/galotxas-stage2-n1-runner-integrity.json`. Registros y hashes
del conjunto: `/tmp/galotxas-stage2-n1-verification.json`.

## G0.3 E6-B — Núcleo transaccional y evaluación interna

Implementación autorizada sólo de E6-B sobre árbol limpio `develop @ 409eb22`.
No activa guards, controllers, Blade/API ni generadores. La matriz E6-A sigue
siendo el plan de integración C1/C2/D/E: T51 HTTP/Blade no está implementado.
Contrato y límites precisos: [documento 39 §16](39-competitive-history-deletion-guards.md#16-e6-b--núcleo-interno-implementado-localmente).

Suites: `CompetitionTransactionTest`, `CompetitiveHistoryEvidenceTest`,
`CompetitiveHistoryConcurrencyTest`, `CompetitionAfterCommitTest` y
`CompetitiveHistoryEvaluationLifetimeTest` (DatabaseTruncation + limpieza
explícita). El antiguo test unitario que fabricaba evidencia fue sustituido por
pruebas de vida/contexto con lectura real: no hay helper que evite el contrato.
El worker `tests/Support/CompetitionHistoryWorker.php` exige testing y destino
`test-db/galotxas_testing`; corre en proceso/conexión independientes, sin una
entrada operacional. Señales por rename y comprobación de INNODB_LOCK_WAITS
filtrada por IDs de ambas conexiones; teardown detiene procesos pendientes y
elimina sus directorios. El runner elimina MariaDB/tmpfs/red de pruebas.

Cobertura: los tres resultados y precedencia protegida; P1/P2, genesis sola y
manifest sin fixtures, score cero/parcial, reportes, reset/revisión de estado,
oficiales y proyecciones por valor, retiradas reales/sintéticas, observaciones,
rescheduling y pagos desconocidos crudos; pertenencias externas, ausencia del
recurso solicitado, esquema requerido ausente y un único ámbito por raíz.
No hay snapshots de nombres/actores/payloads en el resultado del lector.

Pruebas físicas: RC real frente a commit intermedio en otra conexión, PDO/ID y
nivel de facade/modelos compartidos, rechazo ambient sin tocar trabajo ajeno,
restauración de manager/resolver/callbacks, FK padres (UPDATE e INSERT), pagos en ambos órdenes,
reporte mientras espera Category y desaparición de raíz. Deadlock InnoDB y
lock timeout reales revierten toda la unidad sin replay. SIGNAL 1213/1205 se
identifica sólo como inyección; KILL CONNECTION y pérdida de ACK inyectada no
se presentan como rollback confirmado. El fallo de callback tras ACK conserva
el resultado `committed`. Se verifica también KILL con modelo precargado: el
manager acotado resuelve default y nombre al mismo PDO/nivel, evitando replay
por la Connection original. No se admiten otros nombres/build/reconnect dentro
de la unidad; managers/resolvers originales se restauran sin aliases ni cambios
de configuración.

Investigación conservada: `@@tx_isolation` no refleja SET de siguiente
transacción; PRIMARY de genesis por sí sola no bloqueó su FK compuesta y el
lector bloquea además su clave referenciada; consultas de hijos ahora enumeran
IDs y bloquean PK explícitas para evitar escaneos de categorías ajenas. Polling
I_S a 25 ms produjo timeouts de observación; se permite refresco de caché con
150 ms y sigue exigiéndose una espera del motor, sin aceptar elapsed time como
barrera. No se afirma eliminada toda intermitencia del observador histórico de
Stage 2 ni se alteran sus tests. Los fallos de observación incluyen diagnósticos.

| Ejecución histórica anterior al endurecimiento M-1/M-2 | Tests / aserciones | Duración | Exit / memoria |
| --- | --- | --- | --- |
| Foco E6-B + Stage 2 + harness de procedencia | 208 / 1.358 | 38,88 s | 0 / 256 MB |
| Backend completo, runner oficial plano | 3.491 / 28.187 | 272,01 s | 0 / 256 MB |

Comandos/salidas crudos: `/tmp/galotxas-e6-b-final-focused.command` y `.log`/`.exit`;
`/tmp/galotxas-e6-b-final-full-256.command` y `.log`/`.exit`/`.timing`.
El comando completo es literalmente `bash backend/scripts/run-tests.sh`, sin
flags ni bootstrap diagnóstico. MariaDB 11.4.10 desechable; runner, php.ini,
Dockerfile, Compose, bootstrap y phpunit.xml sin cambios frente a 409eb22.
Pint --test y php -l sobre 18 PHP, enlaces/UTF-8/LF/diff check PASS; 51 artefactos
protegidos y ADR-062/063 idénticos. Inventario/hash/logs de calidad:
`/tmp/galotxas-e6-b-verification.json`, `galotxas-e6-b-pint-check.log` y
`galotxas-e6-b-php-lint.log` en `/tmp`.

Observación no resuelta por atribución: la ejecución intermedia
`/tmp/galotxas-e6-b-resolver-full-256.log` tuvo exit 1 (2 fallos / 3.488 PASS)
en LeagueProvenanceMigrationTest sin modificar: lock consultivo ocupado antes
del caso de recuperación manual y elapsed MDL 14,33 s excediendo <8 s. El foco
ampliado y la suite final pasaron posteriormente. No se relajaron tests ni se
modificaron artefactos protegidos; causa no establecida, no afirmar por ello
regresión nueva ni defecto preexistente demostrado. Las otras dos ejecuciones
completas intermedias PASS se conservan en `galotxas-e6-b-full-256.log` y
`galotxas-e6-b-full-acceptance-256.log` en `/tmp`.

**GO WITH CONDITIONS para auditoría E6-B**, manteniendo seguimiento de esas dos
observaciones. Sin pruebas operacionales nuevas E6-C1/C2 ni endpoint protegido
por integración. C1/C2/D/E requieren autorización futura; no hay c3, migración
remota, cambio de Git ni activación.

## G0.3 E6-B — Endurecimiento M-1/M-2

Auditoría de implementación independiente de Claude de 2026-11-21, identificador
y SHA-256 en doc39 §17. **M-1/M-2 corregidos en E6-B**, sin activar operaciones
C1/C2. Primitiva/lector/evaluador permanecen internos; endpoints y generadores
no se modifican. Inventario exacto acumulado y delta de remediación: doc39
§16.5/§17.2. Son 24 archivos (20 PHP + 4 Markdown).

Pruebas nuevas:

- `CompetitionAfterCommitTest`: siete casos, usando cola Laravel sync con
  after_commit y listener ShouldHandleEventsAfterCommit reales, ambos resueltos
  antes de entrar en la unidad. DB::afterCommit/job/listener: cero llamadas
  durante la transacción, una por callback después del ACK. Rollback, fallo
  interno de media, fallo después de registrar callbacks y observador de
  rollback que lanza excepción no publican efectos de éxito. El lifecycle real
  de media, con storage fake, elimina la antigua sólo tras commit, compensa
  la nueva una vez tras rollback y conserva ambas ante ACK incierto.
  ACK se registra antes de callbacks. Un caso adicional abre otra transacción
  desde afterCommit, modifica una fila y falla: rollback de ese trabajo parcial,
  cambio raíz durable y outcome committed, sin repetir el callback. La
  compensación del trabajo nuevo se ejecuta una vez; no se ejecutan las
  compensaciones de la raíz confirmada. Un contador
  Laravel alterado por el callback no oculta el ACK original.
  El manager original, registros/callbacks ajenos y una transacción posterior
  quedan intactos. La conexión fijada y el global usan el mismo manager temporal.
- `CompetitiveHistoryEvaluationLifetimeTest`: nueve casos. Sólo evidencia
  registrada por la lectura bloqueada en el contexto raíz activo; rechazo al
  evaluar tras commit/rollback, desde otra unidad o PDO, con DTO fabricado,
  clonado/deserializado, ámbito distinto o lectura interna no autorizada.
  Lectura fallida no publica evidencia. El lease se cierra antes de commit/rollback,
  no en el finally posterior a callbacks. Otros tres casos cubren callbacks de
  commit/rollback que abren una transacción nueva en el mismo PDO y un commit/begin
  manual Laravel dentro de una unidad de sólo lectura. Se verifica el registro
  raíz pendiente real, además de nivel/PDO/ID. No se admite manipular raw PDO fuera
  del contrato. El cierre libera referencias al manager/record. Sustituye al antiguo test unitario que
  construía DTO sin locks; no existe bypass para tests.
- `CompetitiveHistoryEvidenceTest` y el worker pasan contexto/evidencia/ámbito
  al evaluador dentro de la unidad. Todas las clasificaciones P1/P2 y
  DENY_PROTECTED > DEFER_PRODUCT > ALLOW_CORE conservan su cobertura real.
  Un DTO devuelto sólo sirve para diagnóstico fuera de la unidad.

La primera ejecución focal de desarrollo dio **5 fallos / 170 PASS / 1.621
aserciones, exit 2**: el hook previo a BEGIN también se invocaba al abrir el
savepoint del lifecycle de media. Se corrigió para preparar RC sólo en la raíz
y comprobar PDO en savepoints, sin cambiar MatchParticipantTransaction ni
ReadCommittedSession respecto del E6-B auditado. Evidencia conservada:
`/tmp/galotxas-e6-b-hardening-focused-1.command`, `.log` y `.exit`.

El foco corregido incluye las cinco suites E6-B, ResultRevisionStage2Test,
ResponsiveMediaTransactionTest y LeagueProvenanceMigrationTest: **229 tests /
2.516 aserciones, 42,99 s, exit 0**, a 256 MB. Comando/salida/exit íntegros:
`/tmp/galotxas-e6-b-hardening-focused-2.command`, `.log` y `.exit`.

**Precisión de concurrencia L-1/L-4:** el recorrido PRIMARY con FORCE INDEX e IN
no está ordenado por ORDER BY de resultados. La mayoría de las barreras FK se
prueban reteniendo el padre manualmente; la de genesis fuerza su UNIQUE desde
el test. Con el lector real sí se prueban pagos en ambos órdenes, reporte
confirmado durante espera Category, categoría desaparecida y referencia externa
rechazada sin esperar Entry ajeno. No se acredita cada referenceIndexes por
ese resultado. Deriva hint Copa/finales y reasignación Season del lector siguen
como gates antes de C1/C2. Los tests de deadlock/1205/KILL reales y los workers
independientes se conservan. Se exigen IDs/INNODB_LOCK_WAITS, sin usar sleeps
como prueba de orden. ACK incierto está **inyectado** (COMMIT durable y excepción
en committing), sin prueba de pérdida de red real durante COMMIT.

**Análisis atribuido del harness histórico, sin alterar artefactos protegidos:**
la auditoría §9 considera inferencias fuertes, no demostraciones experimentales,
el salto del reloj de pared (microtime 14,33 s frente a 2,48 s monotónicos,
1205 y avisos del sistema) y una carrera de liberación asíncrona del advisory
lock al cerrar PDO tras un resultado incierto. E6 no usa ese lock consultivo.
Los logs previos y sus fallos se conservan; no se presenta el PASS posterior
como prueba suficiente de causalidad ni se modifica el harness. Diagnóstico
hrtime/propietario del lock sugerido por el auditor queda fuera de este foco.

L-2/L-3/L-5/L-6 permanecen documentados en doc39 §17: etiquetas conservadoras,
propagación obligatoria de fallos fatales, premisa de oficiales no reparentados,
driver mariadb y prohibición de referencias Connection/Builder previas a run().
Integración destructiva, CASCADE/SET NULL, media de borrado real y T51 permanecen
pendientes de C1/C2/D y autorización propia, sin políticas finales nuevas.

Primera suite completa tras el endurecimiento, runner oficial plano **256 MB**:
**1 fallo / 3.498 PASS / 28.349 aserciones, 263,51 s, exit 1**. Falló sólo
LeagueProvenanceMigrationTest.php:545: «No se alcanzó la barrera MDL», sin stderr
del worker. No es el mismo síntoma exacto que las observaciones anteriores;
causalidad **no determinada**, sin atribuirlo automáticamente al reloj, al
baseline o a E6-B. Se conserva toda la salida en
`/tmp/galotxas-e6-b-hardening-full-256.command`, `.log`, `.exit` y `.timing`.
Ningún test, timeout ni artefacto protegido se cambia para repetir la suite.

Calidad posterior al endurecimiento: Pint --test y PHP lint **PASS sobre los
20 PHP**; 22 enlaces locales nuevos, UTF-8/LF y git diff --check PASS. Comandos
íntegros: `/tmp/galotxas-e6-b-hardening-quality.command`; salidas
`galotxas-e6-b-hardening-pint-check.log` y `galotxas-e6-b-hardening-php-lint.log`
en `/tmp`. Los 51 artefactos protegidos, ADR-062/063 y los seis archivos del
runner/configuración siguen idénticos a 409eb22; límite oficial **256M**, sin
bootstrap diagnóstico. No hay cambios en controllers, generadores, endpoints,
fuente oficial v1, digest de retirada v2, revisiones, ranking ni reglas.

Segunda suite plana sin cambios, a 256 MB: **1 fallo / 3.498 PASS / 28.356
aserciones, 263,73 s, exit 1**. LeagueProvenanceMigrationTest pasó; falló
CompetitionImageMigrationTest.php:49. El diff íntegro muestra únicamente
`updated_at`: 12:34:09 frente a 12:34:10. Ese test guarda `$before`, hace luego
`$season->update(...)` y exige de nuevo todos los atributos anteriores; presupone
que ambas escrituras ocurren en el mismo segundo. No se ha modificado ese test
ni su migración. Evidencia: `/tmp/galotxas-e6-b-hardening-full-final-256.command`,
`.log`, `.exit` y `.timing`. El sufijo final identifica esta segunda candidata,
no un PASS. No ocultar este resultado al auditar la última ejecución.

Tercera candidata plana, anterior al último sellado de contexto: **1 fallo /
3.498 PASS / 28.352 aserciones, 280,39 s, exit 1**. Sólo elapsed MDL 14,6747 s
frente al umbral <8 s en LeagueProvenanceMigrationTest.php:614. Se conserva
`/tmp/galotxas-e6-b-hardening-full-acceptance-256.command`, `.log`, `.exit` y
`.timing`. No se cambia el test/worker/migración protegidos ni se asume demostrada
la hipótesis de reloj del auditor. Todas las suites E6-B y Stage 2 pasaron en
las tres candidatas. La última verificación debe cubrir también los tres casos
nuevos del sellado de contexto, sin reutilizar estos resultados como prueba de
código posterior.

Verificación del sellado de contexto: **232 / 2.537, 42,16 s, exit 0** en el
foco y **3.502 / 28.379, 263,35 s, exit 0** en suite plana a 256 MB. Logs
`/tmp/galotxas-e6-b-hardening-sealed-focused.command`/`.log`/`.exit` y
`/tmp/galotxas-e6-b-hardening-sealed-full-256.command`/`.log`/`.exit`/`.timing`.
La suite acabó y se limpió sola antes del intento de detenerla: no quedó
interrumpida. La verificación posterior debe incluir también el último ajuste
ACK y su prueba de callback que abre otra transacción y falla.

Foco del código final (registro del ACK anterior a callbacks incluido): **233
tests / 2.546 aserciones, 42,44 s, exit 0**, 256 MB. Comando y log completos:
`/tmp/galotxas-e6-b-hardening-ack-focused.command`, `.log` y `.exit`. Se conservan
24 esperas E6 verificadas por conexión. El test adicional comprueba commit raíz
durable, callback una vez y rollback sólo del trabajo nuevo del callback;
ninguna evidencia antigua recupera autorización por reabrir la conexión.

Registro ACK antes del último ajuste de compensación: suite completa **3.503 /
28.388, 266,74 s, exit 0**, runner plano 256 MB. Evidencia
`/tmp/galotxas-e6-b-hardening-ack-full-256.command`, `.log`, `.exit` y `.timing`.
La comprobación adicional posterior exige compensar una vez también la
transacción nueva del callback que falla, manteniendo committed para la raíz;
los registros originales ya desprendidos no se compensan. Su foco/suite son
los logs `galotxas-e6-b-hardening-verified-*`, no este resultado anterior.

**Verificación del código final con compensaciones completas: PASS.**

| Ejecución | Tests / aserciones | Duración PHPUnit | Exit | Límite oficial |
| --- | --- | --- | --- | --- |
| Foco E6-B + Stage 2 + media + harness | 233 / 2.547 | 42,65 s | 0 | 256 MB |
| Backend completo, runner oficial plano | 3.503 / 28.389 | 266,26 s | 0 | 256 MB |

Comandos/salidas/status exactos:
`/tmp/galotxas-e6-b-hardening-verified-focused.command`, `.log`, `.exit` y
`/tmp/galotxas-e6-b-hardening-verified-full-256.command`, `.log`, `.exit`, `.timing`.
El comando completo es **bash backend/scripts/run-tests.sh**, sin argumentos,
overrides de memoria ni bootstrap diagnóstico. El wrapper time sólo mide el
runner Docker; su maximum_rss no es una medida de heap/peak PHP. MariaDB real
**11.4.10**, tmpfs aislado. El foco y la suite completa registran 24 esperas E6
verificadas por CONNECTION_ID. Workers y stack de test retirados al terminar.

Pint --test / PHP lint (20 archivos), enlaces nuevos, UTF-8/LF y diff check se
verifican en `/tmp/galotxas-e6-b-hardening-verify.py`. Salida reproducible con
inventario exacto, delta de los 14 paths de remediación, hashes de fuentes y
logs, los 51 artefactos protegidos y ADR-062/063, configuración original e
historial completo de ejecuciones:
`/tmp/galotxas-e6-b-hardening-verification.json`. Se genera íntegramente por el
script, sin ampliaciones manuales posteriores. Inventario legible adicional:
`/tmp/galotxas-e6-b-hardening-inventory.md` y doc39 §16.5/§17.2.

**M-1/M-2 RESOLVED; GO WITH CONDITIONS para auditoría diferencial final E6-B.**
Las condiciones son los LOW/gates de integración expresos y el seguimiento de
los tres fallos intermedios sin ocultarlos, no una reparación demostrada del
harness. No se activan C1/C2/D/E; sus tests de DELETE y T51 siguen pendientes.
No hay cambio de endpoints/generadores, políticas finales, schema, artefactos
protegidos, c3 ni operaciones Git de escritura/remotas.

### Cierre documental de la auditoría diferencial E6-B

Dictamen final comunicado por el usuario: **M-1/M-2 RESOLVED**, sin nuevos
BLOCKER/HIGH/MEDIUM y sin más correcciones de código E6-B requeridas antes del
commit. Las condiciones documentales quedan registradas en
[doc39 §17.4](39-competitive-history-deletion-guards.md#174-cierre-documental-de-la-auditoría-diferencial-final-e6-b).
Se conservan íntegros los resultados y logs anteriores. Este pase **no ejecuta
pruebas ni modifica PHP, fixtures, harness, schema o configuración**; comprueba
sólo documentación e integridad. El manifiesto de hardening anterior es una
instantánea histórica: los tres Markdown actualizados en este cierre tienen
hashes nuevos; los hashes de aplicación/pruebas permanecen iguales.

Gates de prueba pendientes antes de activar C1/C2:

- **N-L1:** los savepoints ya están soportados para compatibilidad Laravel/media.
  Eso no demuestra atomicidad si un deadlock anidado se captura y el caller
  continúa. Establecer y probar el fallo seguro, incluida ausencia de SQL
  destructivo posterior y de success, antes de cualquier activación. **No está
  resuelto** por el soporte de savepoints ni por el assert final de la raíz.
- **N-L2:** probar servicios resueltos por primera vez dentro de la unidad
  (QueueManager/drivers y otros consumidores de Connection), su caché y trabajo
  posterior en procesos persistentes. Pueden retener la Connection temporal
  desconectada; la reconexión sigue prohibida. C1/C2 deben establecer lifecycle
  seguro y verificarlo. Las pruebas con servicios resueltos antes de entrar no
  sustituyen esa cobertura.
- **N-L3:** verificar el rechazo sin mutación si un fallo ajeno dejó registros
  globales obsoletos para la conexión. Riesgo de disponibilidad fail-closed en
  procesos largos, sin limpieza automática ni recuperación silenciosa.
- Conservar L-2/L-3/L-5/L-6 y la cobertura pendiente L-4 según doc39 §17.
  DELETE/reemplazo real, CASCADE/SET NULL, writers cruzados y T51 siguen
  pendientes de la integración autorizada; no son garantías ya probadas.

La evidencia sigue separada en MariaDB real, inyecciones controladas,
propiedades respaldadas por estructura de código e integración destructiva
pendiente. **No se ha ensayado pérdida real de red durante COMMIT**; se conservan
las pruebas de KILL en las fases indicadas y la inyección de ACK perdido sin
atribuirles esa garantía adicional.

La deuda de pruebas también queda separada: (1) defecto original del hook de
savepoint, identificado y corregido; (2) inestabilidad MDL/barrera con explicación
ambiental plausible pero no probada experimentalmente; (3) fixture preexistente
CompetitionImageMigrationTest sensible al cambio de segundo de updated_at.
Seguimiento independiente: hrtime/tiempo monotónico y comparación con reloj de
pared para diagnósticos MDL, más estado/propietario de advisory locks y estado,
salidas y barreras de workers; corregir por separado la expectativa temporal de
la fixture. No se modifica ninguno de esos tests/harness en este pase ni se
presenta el PASS final como demostración de la causa ambiental.

**GO para commit E6-B del usuario**, con los gates posteriores expresos: E6-B
local y auditado; E6-C1/C2/D/E no implementados, N-1 A aprobado sin activación,
políticas finales DE-1/DR-1/DE-2/DM-2/DM-3 pendientes y DM-2 requisito duro de c3.

## G0.3 E6-C1.0 — Endurecimiento previo a integración

Baseline real limpio `develop @ 85956a7d7e0d44ba5d57215fff3650aaf4e6100d`,
E6-B commiteado; E6-A en su padre `409eb22`. Alcance autorizado sólo C1.0.
Contrato y gates: [doc39 §18](39-competitive-history-deletion-guards.md#18-e6-c10--endurecimiento-transaccional-previo-a-integración).
E6-C1 operacional no está implementado ni activo; N-1/HTTP 409/Blade y T51
permanecen para la integración autorizada posterior.

La inspección usa Laravel 12.69.0 instalado, sin cambiar vendor ni configuración.
Docker oficial con MariaDB **11.4.10**, tmpfs desechable, configuración original
**256M**. No se usa bootstrap diagnóstico en aceptación.

| Prueba | Propiedad / tipo de evidencia |
| --- | --- |
| CompetitionNestedTransactionTest | Savepoint normal, rollback al savepoint por excepción de aplicación, identidad PDO y callbacks tras ACK. Dos deadlocks InnoDB reales entre procesos, con víctima E6 forzada por menor peso, espera real observada y captura dentro/fuera del callback anidado. Sin retries aun solicitando varios intentos; DELETE posterior rechazado y ninguna mutación parcial de la víctima. |
| La misma suite | 1205 real con bloqueo de fila, 1054 real, captura dentro/fuera del anidado y rollback completo. No confundir con SIGNAL. La prueba deadlock comprueba el rechazo de continuación antes de leer el diagnóstico raw. |
| CompetitionServiceLifetimeTest | Primeras resoluciones dentro; posterior enqueue database, validator/exists, presence verifier, failed jobs, batch repository, caché de datos/locks, media y listener en el mismo proceso. Commit, rollback, callback tras ACK que falla y callback de rollback que falla. Conservación de managers y driver ajeno, renovación selectiva de handles temporales, rechazo de referencias caducadas (incluidos afterCommit/afterRollBack y manager transaccional) y resolver retenido que sigue otra unidad. |
| La misma suite / N-L3 | Registros pending y staged/committed sin transacción física: E6 rechaza sin limpiar registros, consumir callbacks ni entrar al callback de trabajo. El cleanup de fixture pertenece exclusivamente al test. |
| CompetitionIntegrationPrerequisitesTest | Error SQL raíz capturado: no se permite borrar ni confirmar. SIGNAL 1213 antes de BEGIN no se etiqueta como rollback confirmado. Driver mysql rechazado aunque apunte a MariaDB. Oficial que cambia categoría entre enumeración y lock: SQL real por hook controlado, rechazo de integridad y rollback. Ese hook no es una carrera de un writer operacional. |
| Regresión E6-B / media / Stage 2 | RC real, ambiente rechazado, Connection/PDO/nombre/modelo, KILL CONNECTION sin reconexión/replay, ACK perdido inyectado, callbacks y compensación media, lease del evaluador, evidencia y concurrencia. ResultRevisionStage2Test y ResponsiveMediaTransactionTest se ejecutan íntegros sin modificar sus contratos. |

**Observación física nueva:** tras el 1213 real, PDO informa todavía
`inTransaction=true`; MariaDB devuelve `@@in_transaction=0`. El SELECT
read-only raw del test actualiza después el estado PDO a false. El latch E6
impide la continuación antes de esa lectura. Los logs incluyen clase de error,
nivel Laravel 2/1 y ambas observaciones. No se permite raw PDO como vía de
continuación del código operacional.

**Límites:** permanecen sin prueba pérdida real de red durante COMMIT, runtime
remoto, corutinas y operaciones destructivas integradas. SIGNAL, pérdida de ACK
y reparent mediante hook son inyecciones identificadas; 1213/1205 anidados son
reales. Sesión/middleware y wrappers persistentes/custom que capturen handles
requieren examen específico del caller C1.1; no hay purga global ni recuperación
automática de registros ajenos. Las etiquetas de outcome conservan sus límites
conservadores de doc39 §18.3. No se atribuyen cascadas/SET NULL reales de
controllers ni T51 a estas pruebas internas.

Logs brutos y exit codes se conservan con prefijo `/tmp/galotxas-e6-c10-`:

- `initial.log/.exit`: primer foco, **29 fallos / 3 PASS, exit 2**, error del nuevo helper: se intentó usar getInstances(), API inexistente del contenedor. Corregido mediante lectura acotada de las instancias ya existentes, sin resolver servicios nuevos al cerrar.
- `focused-v1.log/.exit`: **7 fallos / 38 PASS, exit 2**. Expectativas iniciales del harness: PDO seguía informando transacción tras 1213; pushRaw no usa after_commit; el nuevo rechazo temprano del BEGIN tras COMMIT manual cambia la expectativa del test interno. Corregidas y registradas explícitamente, sin alterar artefactos protegidos.
- `focused-v2.log/.exit`: **45 / 510, 5,40 s, exit 0**.
- `focused-final.log/.exit`: **249 / 2.771, 48,74 s, exit 0**, antes de ampliar asserts de validator/failed jobs/batches/caché.
- `focused-acceptance.log/.exit`: **249 / 2.799, 47,23 s, exit 0**, antes del cierre adicional de callbacks sobre referencias caducadas.
- `focused-sealed.command/.log/.exit`: **250 / 2.830, 46,79 s, exit 0**, foco final ampliado sobre el sello de callbacks y error previo a BEGIN.
- `full-256.command/.log/.exit`: **3.519 / 28.641, 285,84 s, exit 0**, suite oficial plana a 256 MB antes de ese sello. Se conserva y se repite sobre el código final; no se presenta como aceptación de código posterior.

El inventario exacto, hashes SHA-256 de los 51 protegidos y configuración y la
comparación byte a byte de ADR-062/063 contra el E6-B real están en
`/tmp/galotxas-e6-c10-verification.json`, producido por
`/tmp/galotxas-e6-c10-verify.py`. El runner y sus seis archivos de configuración
permanecen idénticos al baseline; no se usa límite de 512 MB ni bootstrap
alternativo. Ningún resultado autoriza remotos ni activa C1/C2.

Pint `--test` sobre los 12 PHP afectados, `php -l` para cada uno y
`git diff --check`: **PASS / exit 0**. Logs separados:
`/tmp/galotxas-e6-c10-pint-check.log/.exit`,
`/tmp/galotxas-e6-c10-php-lint.log/.exit` y
`/tmp/galotxas-e6-c10-diff-check.log/.exit`.

**Aceptación anterior a la remediación M-C1 sobre el código sellado:** `bash backend/scripts/run-tests.sh`
plano, sin argumentos ni bootstrap diagnóstico: **3.520 tests / 28.672
aserciones, 287,08 s, exit 0**, MariaDB 11.4.10 desechable, límite original
256 MB. Incluye `ResultRevisionConcurrencyTest`, Stage 2 completo, guards
oficiales, reportes, retirada, generación y borrados existentes. Log/comando/exit:
`/tmp/galotxas-e6-c10-full-sealed-256.command`, `.log` y `.exit`.
El runner retiró contenedor y red de prueba al terminar.

Integridad final: **51/51 protegidos idénticos al E6-B real `85956a7`**, ADR-062/063
(documento 07 completo), seis archivos runner/configuración y ocho archivos
Stage 2/media contrastados byte a byte sin cambios. Inventario **15 archivos**
(9 modificados y 6 nuevos), índice limpio y HEAD invariable. Manifiesto en
`/tmp/galotxas-e6-c10-verification.json`; salida/exit de integridad en
`/tmp/galotxas-e6-c10-integrity.log/.exit`. UTF-8/LF, enlaces nuevos y whitespace
verificados. No se realizaron escrituras Git ni cambios remotos.

**GO WITH CONDITIONS para auditoría independiente C1.0.** La implementación
local y su evidencia están listas para revisión. Antes de C1.1 permanecen la
autorización propia, auditoría del caller y referencias/sesión/wrappers reales,
prerrequisitos de proceso ante registros obsoletos, configuración y esquema
runtime/remoto cuando corresponda, N-1 A/HTTP/Blade/T51 y pruebas de la futura
operación destructiva. E6-C1 operacional no está implementado ni activo.

## G0.3 E6-C1.0 — Remediación focal M-C1

Auditoría independiente comunicada por el usuario: GO WITH CONDITIONS, N-L1 y
N-L2 RESOLVED en el alcance C1.0, N-L3 fail-closed correctamente documentado y
único nuevo MEDIUM M-C1. Baseline Git invariable `develop @ 85956a7`; los 15
archivos C1.0 sin commit coinciden al inicio con su manifiesto previo. Snapshot
y hashes anteriores: `/tmp/galotxas-e6-c10-mc1-before.json` y directorio homónimo.
Contrato corregido y LOW que siguen abiertos:
[doc39 §19](39-competitive-history-deletion-guards.md#19-remediación-focal-m-c1--finalización-de-la-raíz-reservada-al-coordinador).

CompetitionRootBoundaryTest acredita el bloqueo **previo a PDO** del COMMIT raíz
y rollback que alcance nivel 0, incluidos destino implícito/0/"0"/false,
invocación desde savepoint, consumo del savepoint que promovería el COMMIT
inline de transaction(), y transición con identidad falsa. Cada intento se
prueba propagando y capturando el rechazo. Una segunda conexión observa el
estado confirmado antes/después; la lectura interna conserva el trabajo parcial
hasta el rollback del coordinador. No se considera la etiqueta de resultado
como prueba de rollback. Se comprueban cero callbacks de éxito, compensación
una vez, rechazo de escritura/COMMIT posteriores y dos unidades válidas en el
mismo proceso/PDO. El caso válido conserva commits/rollbacks de savepoint y el
orden real de callbacks hijo→raíz. Cuatro casos prueban referencia DB y bytes
completos de media anterior/nueva en Storage fake; no equivalen a un test S3.

**MariaDB real:** 11.4.10-MariaDB-ubu2404, Docker oficial sobre tmpfs desechable.
Primer foco: `bash backend/scripts/run-tests.sh --filter='CompetitionRootBoundaryTest|CompetitiveHistoryEvaluationLifetimeTest'`:
**30 pruebas / 564 aserciones, 2,27 s, exit 0**. Comando/log/exit íntegros:
`/tmp/galotxas-e6-c10-mc1-initial.command`, `.log`, `.exit`.
No hay inyección de fallo PDO en los escenarios M-C1. Las inyecciones de SIGNAL,
ACK perdido y reparent del foco histórico siguen diferenciadas de los fallos
InnoDB reales. El diagnóstico de deadlock puede alterar el indicador PDO y la
rama de limpieza observada (LC-3); no se atribuye cobertura adicional por ese
SELECT. createOrFirst y helpers que capturan SQL siguen invalidando la raíz
(LC-2). El posible enmascaramiento del outcome por cleanup desde finally sigue
**sin corregir ni inyectar/probar** (LC-4). LC-5/LC-6 y N-L3 mantienen sus gates
de integración y disponibilidad; no hay limpieza de registros ajenos.

Aceptación M-C1 sobre código final, PHP y configuración originales:

| Verificación | Resultado | Evidencia bruta bajo /tmp/galotxas-e6-c10-mc1- |
| --- | --- | --- |
| Foco C1.0/M-C1, media, Stage 2 y concurrencia, harness protegido | **290 pruebas / 3.464 aserciones, 52,93 s, exit 0** | focused.command, .log, .exit |
| Suite oficial completa plana a 256 MB | **3.541 / 29.191, 288,11 s, exit 0** | full-256.command, .log, .exit |
| Pint --test / lint de los 13 PHP / git diff --check | **PASS, exit 0** | pint-check, php-lint, diff-check: .log/.exit |
| Integridad contra 85956a7 y delta contra C1.0 auditado | **51/51 protegidos intactos**, ADR-062/063 y configuración originales | verification.json, integrity.log/.exit, remediation.diff |

Comando de suite completa exacto: `bash backend/scripts/run-tests.sh`, sin
argumentos, bootstrap diagnóstico, override de memoria ni cambios del runner.
MariaDB **11.4.10-MariaDB-ubu2404**, tmpfs desechable. Stage 2, sus pruebas de
concurrencia y transacciones de media conservan código/contratos. Docker retiró
contenedor/red al terminar. No hay una regresión corregida fuera de M-C1.
Inventario acumulado: 16 archivos (9 modificados, 7 nuevos), índice limpio y
HEAD invariable; la remediación sólo altera siete respecto al snapshot auditado.
Script reproducible de integridad:
`/tmp/galotxas-e6-c10-mc1-verify.py`. Mantiene byte a byte también los seis
archivos de runner/configuración y ocho fuentes/tests Stage 2/media.

**M-C1 RESOLVED localmente; GO WITH CONDITIONS para auditoría diferencial y
commit C1.0 por el usuario.** LC-4 sigue abierto aunque la suite pase; LC-2,
LC-3, LC-5/LC-6 y N-L3 conservan sus límites y gates en doc39 §19. No se da por
probada una operación destructiva integrada, el runtime remoto o una pérdida
real de red durante COMMIT. C1.1 y la activación C1/C2 permanecen pendientes.

## G0.3 E6-C1.1-A — Prerrequisitos y auditoría de integración

Baseline real: `develop @ a2298ea5e2b3db9b9db3bf609743b56f1cb9f5e0`
(E6-C1.0/M-C1), inicialmente índice/árbol limpios; E6-B/E6-A ancestros.
Alcance **C1.1-A exclusivamente**, sin integración de DELETE ni HTTP nuevo.
Contrato, auditoría read-only del grafo D01/D02 y gates futuros:
[doc39 §20](39-competitive-history-deletion-guards.md#20-e6-c11-a--prerrequisitos-finales-y-auditoría-del-caller-de-categoría).
Los resultados LC-4 abierto de C1.0/M-C1 son históricos; quedan supersedidos en
este aspecto por la resolución C1.1-A, sin reescribir aquella evidencia.

### Matriz del bloque

| Suite/caso | Evidencia y límite |
| --- | --- |
| CompetitionCleanupOutcomeTest (7 variantes) | Dos errores de getStore durante release, con rechazo antes de COMMIT, ACK confirmado, rollback confirmado, ACK incierto, callback post-ACK fallido, compensación fallida y SQL 1054. Dos ciclos fallidos/sanos por caso en el mismo proceso; Connection/DB/Eloquent/manager restaurados, caducidad, liberación independiente cache/batch, causas y outcome tipados. PDO observador independiente verifica filas. La inyección se desactiva antes de la siguiente unidad sana. |
| CompetitionExternalConcurrencyTest (4 variantes + auditoría listeners) | QueryException externa construida y DomainException con texto reconocido por Laravel, con/sin callback rollback fallido. Se observa que Laravel decrementa nivel sin revertir trans2; latch antes de callbacks, rechazo de escritura/COMMIT/contexto aunque se capture, callbacks una sola vez, rollback completo y unidad siguiente sana observados independientemente. No son deadlocks InnoDB reales. Dispatcher arrancado: cero listeners en los cuatro eventos transaccionales. |
| CompetitionNestedTransactionTest ampliada | Deadlock 1213 real en dos procesos, captura interior/exterior; savepoint desaparecido (1305), raíz del servidor inactiva, comparación del indicador PDO. Timeout 1205 real por bloqueo, con raíz física y savepoint supervivientes en la rama exterior. Conteo de compensaciones y persistencia independiente. Conserva excepción ordinaria y éxito anidado. Raw PDO sólo como diagnóstico del harness. |
| E6 existente / Stage 2 / media / procedencia | CompetitionTransaction/RootBoundary/AfterCommit/ServiceLifetime/IntegrationPrerequisites, CompetitiveHistory*, ResultRevisionStage2/Concurrency, ResponsiveMediaTransaction y LeagueProvenanceMigration sin cambios de contratos. ACK perdido inyectado, KILL real, lifetime, media, RC y errores SQL según sus tests existentes. |

Servidor ensayado: **11.4.10-MariaDB-ubu2404**, imagen `mariadb:11.4`, DB test
desechable sobre tmpfs y red aislada del Compose oficial. Memoria original
**256 MB**, sin `-d memory_limit`, sin bootstrap diagnóstico y sin modificar
runner/phpunit/Docker. La versión y los eventos reales quedan en los logs.
La suite completa conserva sus pruebas destructivas históricas en esa DB
temporal; no se ejecuta categoría DELETE ad hoc ni se añade un caller destructivo.

### Comandos, logs brutos y fallos de desarrollo

Evidencia local en `/tmp/galotxas-e6-c11a/`. Cada runner conserva `.command`,
`.log` (stdout/stderr íntegros) y `.exit`; los recursos test se retiran al salir.
Estos archivos efímeros son evidencia de esta ejecución, no contexto canónico
para el siguiente agente ni sustituto de los resultados registrados aquí.

```bash
bash backend/scripts/run-tests.sh --filter='Competition(CleanupOutcome|ExternalConcurrency|NestedTransaction|RootBoundary|IntegrationPrerequisites|ServiceLifetime|Transaction|AfterCommit)Test|CompetitiveHistory|ResultRevision(Stage2|Concurrency)Test|ResponsiveMediaTransactionTest|LeagueProvenanceMigrationTest'
bash backend/scripts/run-tests.sh
python3 /tmp/galotxas-e6-c11a/verify.py
git diff --check
```

- `focused-dev.log/.exit`: **9 fallos / 9 PASS, exit 1**. Siete expectativas de
  harness por repositorio batch ya resuelto sobre owner en el segundo ciclo;
  dos reproducciones de compensación anidada duplicada cuando lanza un callback.
  Corregidos el setup explícito de cada ciclo y el manager temporal E6.
- `focused-dev2.log/.exit`: **7 fallos / 11 PASS, exit 1**. Se había olvidado
  sólo el binding interfaz batch, sin su singleton concreto; corregidos ambos.
  No se cambió el contrato de identidad de servicios preexistentes.
- `focused-dev3.log/.exit`: **18 / 473 aserciones, 3,52 s, exit 0**, antes de
  ampliar diagnósticos reales y añadir auditoría de listeners.
- `focused.command/.log/.exit`: **302 / 3.897 aserciones, 52,29 s, exit 0**,
  código final, incluye E6, Stage 2, media y harness protegido.

La inyección de ACK incierto confirma físicamente mediante PDO en un listener
y lanza antes del retorno normal de COMMIT. Acredita la etiqueta conservadora
`commit_uncertain` frente a una fila realmente durable; **no prueba pérdida de
red**. 1213/1205 de CompetitionNestedTransactionTest sí proceden de locks InnoDB,
no de SIGNAL ni de excepciones construidas. El diagnóstico raw tras 1213 puede
refrescar PDO::inTransaction: no adjudicar a esta ejecución la rama sin ese
refresco descrita en LC-3. E6-D y DELETE/CASCADE/SET NULL concurrentes no quedan
acreditados por estas pruebas de UPDATE del núcleo.

### Calidad e integridad

Pint `--test` y `php -l` sobre los **9 PHP** afectados: PASS/exit 0;
`pint.command/.log/.exit` y `lint.command/.log/.exit`. `git diff --check`:
PASS/exit 0, `diff-check.command/.log/.exit`. Pint previo de formato queda en
`pint-fix*.log/.exit`. UTF-8/LF y enlaces locales nuevos revisados.

`integrity.command/.log/.exit` y `verification.json` comparan bytes y SHA-256
contra el HEAD real: **1.566 archivos fuera de la allowlist de nueve modificados
permanecen idénticos**; sólo hay además tres archivos nuevos autorizados. Esta
comprobación exhaustiva incluye los **51 artefactos protegidos**, todo schema/
migraciones, SQL literal/efectivo, ejecutores/journal/configuración, rankings,
snapshot/digest/fixture v1, ADR-062/063 (doc07 íntegro), Stage 2/media, controllers,
rutas, servicio de borrado y generadores. No se reduce la garantía a una lista
reconstruida de nombres de aquellos 51. Hash doc07:
`c2456dc8031b9a1cd97b2ba7ba480d77728c7ed873e49f2342c64d98d9a72953`.
El verificador incluye el inventario exacto de los doce archivos y sus hashes,
ascendencia E6-A/E6-B, rama y ausencia de cambios en índice.

### Resultado final

| Verificación | Resultado final | Log/exit en el directorio de evidencia |
| --- | --- | --- |
| Foco C1.1-A + E6 + Stage 2/concurrencia + media + harness | **302 PASS / 3.897 aserciones, 52,29 s, exit 0** | focused.log/.exit |
| Backend completo, runner oficial plano | **3.553 PASS / 29.624 aserciones, 288,88 s, exit 0**, 256 MB | full.command/.log/.exit |
| Pint, lint, diff-check e integridad | **PASS, exit 0** | pint, lint, diff-check, integrity; verification.json |
| Límite PHP de la imagen local usada por Compose | **256M, exit 0**, lectura sin red ni volúmenes | runtime-image.command/.log/.exit |

El intento auxiliar `runtime.command/.log/.exit` dio exit 1 porque el runner ya
había retirado el contenedor efímero; no es un fallo de la suite ni una lectura
del límite. La lectura posterior de la misma imagen confirmó 256M. El Compose
retiró DB/contenedores/red test; no se alteró infraestructura de desarrollo.

**LC-4 y LC-7 RESOLVED en el núcleo local; GO WITH CONDITIONS para auditoría
independiente C1.1-A.** Stage 2/media mantienen su regresión sin modificaciones.
LC-8/LC-9 son restricciones auditadas para el callback futuro, no soporte de
PDO/DDL/conexiones previas. N-1 A/409/Blade y T51 siguen sin integración;
C1.1-B/C/D y E6-C1 operacional no están completos ni activos. Pendientes los
ensayos destructivos reales/concurrentes, lifecycle HTTP de sesión, configuración
runtime/remota y las limitaciones LC-2/LC-3/LC-5/LC-6/N-L3 de doc39. Las políticas
P1/P2/N-1 aprobadas y DE-1/DR-1/DE-2/DM-2/DM-3 pendientes permanecen iguales.
No hubo operaciones Git de escritura, cambio remoto ni despliegue.

## G0.3 E6-C1.1-B0 — Remediación focal A1/A2

Baseline real: **`develop @ 577c02cf7f07e30259fcf3fb6d274ac3fcff6c87`**, árbol e
índice limpios; E6-C1.1-A commiteado, con C1.0 y E6-B en la ascendencia.
Sólo A1/A2, pruebas focales/regresión y documentación. Contrato e interacciones
A3/A4: [doc39 §21](39-competitive-history-deletion-guards.md#21-e6-c11-b0--diagnóstico-de-compensación-y-atribución-del-rollback).
C1.1-B operacional, controllers/servicio de borrado/rutas y N-1 HTTP/Blade no se
conectan en este bloque. Se revisa impacto frontend/knowledge: ninguno porque
no cambia API, presentación, contenido ni reglas deportivas.

### Casos y separación de evidencias

| Cobertura | Evidencia |
| --- | --- |
| CompetitionRollbackDiagnosticsTest, matriz raíz | Tres callbacks ordenados: todos correctos, uno fallido o dos fallidos, cada caso con excepción ordinaria o SQL 1054 real. Lista completa, ubicación de callbacks, Throwable original y causa, outcome rolled_back, sin confundir fallo de compensación con rollback físico. Observador MariaDB independiente y Storage fake comprobados por separado. Unidad posterior sana sin replay. |
| Compensación anidada/A3 | Dos callbacks hijo fallidos y uno raíz fallido, orden hijo→raíz; índices repetidos 0/1/0 en niveles 2/2/1 sin sobrescritura. Savepoint realmente revertido antes del fallo de compensación; la raíz se invalida y revierte. Causa de aplicación recuperada en la salida raíz sin alterar Laravel globalmente. |
| Media/post-ACK | Lifecycle, preparación y storage real en disco fake; deleteSet real o fallo inyectado al nivel del servicio. Referencia DB revertida en ambos casos; set nuevo eliminado o conservado según compensación. Otra unidad no vuelve a compensar. Trabajo nuevo iniciado por callback post-COMMIT falla junto con su compensación: el COMMIT original conserva committed y su persistencia independiente. |
| CompetitionRollbackAttributionTest, 10 variantes | QueryException construida con errorInfo 1213 y nombre mariadb, o DomainException con texto concurrente, frente a raíz activa, rollback raw, COMMIT raw, KILL y fallo en TransactionCommitting. LC-7 sigue invalidando; errno externo no prueba rollback. Root callbacks sólo después de rollback reconocido; no replay/reconexión. |
| Hooks de consulta, 2 variantes | QueryException externa antes de ejecutar o en QueryExecuted después de escribir. Ambas quedan unattributed, aunque el nombre lógico sea mariadb; rollback real del coordinador y persistencia independiente. |
| 1213/1205 reales | CompetitionNestedTransactionTest conserva dos procesos y barrera INNODB_LOCK_WAITS para 1213, lock externo/timeout para 1205; añade assert e6_connection. Excepción ordinaria y savepoints sanos conservados. |
| Regresión | E6/LC-4, callbacks, lifetime, tri-state/evidencia, límites raíz; Stage 2, concurrencia, reports/withdrawals y media; harness de procedencia. Sin modificar los contratos Stage 2/media ni sus artefactos protegidos. |

Servidor: **11.4.10-MariaDB-ubu2404**, imagen MariaDB 11.4 con tmpfs/red aislados
del runner oficial. Límite original **256 MB**. No se usa bootstrap diagnóstico,
argumento de memoria ni cambio de configuración. El runner completo ejecuta sus
regresiones destructivas históricas exclusivamente en DB desechable; no se
introduce ningún DELETE operacional/ad hoc.

Los 1213/1205 de locks son fallos InnoDB reales. La matriz externa usa errores
**construidos**: un errorInfo 1213 no demuestra un deadlock del servidor. KILL
es SQL real del harness, pero la excepción externa asociada sigue siendo una
inyección. COMMIT/ROLLBACK raw son inyecciones del estado físico, prohibidas al
caller; no son pérdida de ACK por red. El diagnóstico raw tras 1213 real sigue
refrescando el indicador PDO, conservando la limitación LC-3 sin atribuir cobertura
nueva de su rama sin diagnóstico. No se prueba S3 ni atomicidad DB/storage.

### Comandos y logs brutos

Directorio efímero de esta ejecución: `/tmp/galotxas-e6-c11b0/`. Cada prueba
conserva comando exacto, stdout/stderr íntegros y returncode en
`.command/.log/.exit`. La documentación del repositorio registra los resultados
canónicos; esos logs no sustituyen el contexto para un siguiente agente.

```bash
bash backend/scripts/run-tests.sh --filter='Competition(RollbackDiagnostics|RollbackAttribution|CleanupOutcome|ExternalConcurrency|NestedTransaction|RootBoundary|IntegrationPrerequisites|ServiceLifetime|Transaction|AfterCommit)Test|CompetitiveHistory|ResultRevision(Stage2|Concurrency)Test|ResponsiveMediaTransactionTest|LeagueProvenanceMigrationTest'
bash backend/scripts/run-tests.sh
python3 /tmp/galotxas-e6-c11b0/verify.py
git diff --check
```

`focused-dev.command/.log/.exit`: **54 PASS / 1.267 aserciones, 4,66 s, exit 0**,
antes de ampliar el caso anidado con fallo raíz e índices repetidos. No hubo
fallos de pruebas en ese primer foco. El foco final incluye la ampliación y las
suites completas de compatibilidad indicadas en el comando.

`focused.command/.log/.exit`: **324 PASS / 4.289 aserciones, 50,50 s, exit 0**,
sobre el PHP final. Incluye E6 y ResultRevisionStage2/Concurrency,
ResponsiveMediaTransaction y LeagueProvenanceMigration completas sin cambios de
sus contratos. Los tests existentes de CompetitionAfterCommit/ServiceLifetime
sólo adaptan la salida de callback rollback fallido al contrato tipado A1, y
CompetitionNestedTransaction añade la atribución explícita de los errores reales.

Pint `--test` y lint sobre los **9 PHP** afectados, `git diff --check` e
integridad: **PASS / exit 0**, logs `pint`, `lint`, `diff-check`, `integrity`, con
sus comandos/exit. Pint de formato en `pint-fix*.log/.exit`.

`verification.json` registra comparación byte a byte y SHA-256 contra
`577c02cf7f07e30259fcf3fb6d274ac3fcff6c87`: **1.568 archivos fuera de la lista
autorizada permanecen idénticos**, incluidos los **51 protegidos**, todo SQL,
schema, migraciones/ejecutores/journal/config, oficiales/digests/snapshots/rankings,
fixture v1, Stage 2/media, controllers, servicio de borrado, rutas y generadores.
La comparación exhaustiva cubre los 51 sin reconstruir ni reducir su lista
histórica. Doc07 completo conserva SHA-256
`c2456dc8031b9a1cd97b2ba7ba480d77728c7ed873e49f2342c64d98d9a72953`:
ADR-062/063 intactos. El verificador también comprueba HEAD/índice/rama,
ascendencia, dos nuevos y lista exacta de diez modificados. UTF-8/LF, ausencia
de espacios finales y enlaces locales nuevos: PASS.

### Resultado final B0

| Verificación | Resultado | Evidencia local |
| --- | --- | --- |
| Foco final E6/A1/A2 + Stage 2/concurrencia + media/harness | **324 PASS / 4.289 aserciones, 50,50 s, exit 0** | focused.command/.log/.exit |
| Suite backend completa, runner plano | **3.575 PASS / 30.016 aserciones, 276,82 s, exit 0**, 256 MB | full.command/.log/.exit |
| Runtime de la misma imagen, sin red ni volúmenes | **PHP 8.2.32, memory_limit=256M, exit 0** | runtime.command/.log/.exit |
| Pint, lint nueve PHP, diff-check e integridad | **PASS / exit 0** | pint, lint, diff-check, integrity; verification.json |

Los 12 archivos exactos se enumeran en doc39 §21.4; diez modificados y dos nuevos.
`php-under-test-sha256.json` conserva los nueve PHP ensayados. El stack de pruebas
se retiró al finalizar, sin cambiar infraestructura de desarrollo. HEAD e índice
permanecen intactos, sin Git de escritura ni operaciones remotas.

**A1 RESOLVED y A2 RESOLVED localmente; GO WITH CONDITIONS para auditoría
independiente focal B0.** A3 se atiende sólo en la conservación local de causa
necesaria para A1; A4 permanece LOW/NIT. No se cierran LC-2/LC-3/LC-5/LC-6/N-L3
ni los gates HTTP/sesión, de concurrencia destructiva y runtime remoto. No hay
promesa contra PDO/DDL prohibidos, corutinas ni pérdida real de ACK. Stage 2,
writers, reportes, retiradas y media mantienen sus contratos y regresión PASS.
C1.1-B operacional y N-1/409/Blade/T51 siguen pendientes, sin autorización de
activación, c3, DM-2/DM-3, backfill, reparación, purga ni despliegue.

## G0.3 E6-C1.1-B0.1 — Procedencia y diagnóstico final

Baseline Git real **`develop @ 3520f51b61eb504ea7a0745e75edcfe44f7c2256`**, índice
y árbol limpios, B0 commiteado; E6-A/E6-B/C1.0/C1.1-A en su ascendencia.
Autorización sólo B0-1/B0-2. El usuario facilitó durante el bloque el informe
final completo, leído íntegramente; origen/hash y correspondencia con el árbol
B0 ahora commiteado se registran en doc39 §22. Las recomendaciones adicionales
permanecen como gates, sin ampliar la implementación.
Contrato/limitaciones e inventario de ocho archivos:
[doc39 §22](39-competitive-history-deletion-guards.md#22-e6-c11-b01--procedencia-en-statementprepared-y-excepciones-distintas).

Pruebas nuevas:

| Suite | Evidencia |
| --- | --- |
| CompetitionStatementPreparedAttributionTest | Dispatcher real arrancado: cero listeners StatementPrepared. Doce variantes de listener que lanza QueryException construida, PDOException directo o QueryException de otra conexión (SIGNAL 1213 controlado), con raíz activa/COMMIT raw/rollback raw/KILL. Laravel envuelve y copia errno, pero E6 conserva unattributed; latch y rechazo de continuación; rollback sólo reconocido con ACK; causas, callbacks, persistencia independiente y limpieza por dispatcher clonado/finally, seguida de otra unidad sana. |
| SELECT con listener correcto y bloqueo real | 1205 real de InnoDB después de StatementPrepared exitoso; e6_connection, rollback reconocido, observador independiente sin parcial. Listener retirado y sesión timeout restaurada al terminar. |
| CompetitionOperationExceptionsTest | Cinco variantes tras compensación anidada fallida: excepción posterior distinta, cleanup adicional, KILL + cleanup, envoltorio de la primera y relanzamiento del mismo objeto. Identidades/cadenas, orden y deduplicación de operationFailures; canales compensationFailures/rollbackFailure/cleanupFailures intactos, sin ciclos ni replay y con DB observada independientemente. |
| Regresión E6/Stage 2/media | 1213 reales de dos procesos y 1205 reales existentes, origen propio/externo, RC, límites raíz, lifetime/evidencia/tri-state, callbacks/compensación/ACK, Stage 2/concurrencia y harness de procedencia. No se modifican sus contratos ni archivos. |

Los errores de listeners y las fronteras raw son **inyecciones**, no deadlocks
InnoDB. El error SIGNAL viene de otro PDO real, pero es sintético y no acredita
rollback de E6. KILL es SQL real de fallo del harness; la retirada/purga posterior
es teardown fuera de la unidad, no reconexión automática. MariaDB **11.4.10**
desechable, imagen 11.4 con tmpfs/red aislados. Memoria original **256 MB**,
runner plano sin bootstrap ni argumentos de memoria. Los 1213 existentes siguen
usando diagnóstico que refresca PDO: LC-3 permanece, sin afirmar cobertura nueva
de pérdida de ACK por red, de S3 ni de runtime remoto.

Logs/comandos/returncodes íntegros en `/tmp/galotxas-e6-c11b01/`, con parejas
`.command/.log/.exit`. El repositorio registra los resultados canónicos; los
logs efímeros no sustituyen el contexto de traspaso.

```bash
bash backend/scripts/run-tests.sh --filter='Competition(StatementPreparedAttribution|OperationExceptions|RollbackDiagnostics|RollbackAttribution|CleanupOutcome|ExternalConcurrency|NestedTransaction|RootBoundary|IntegrationPrerequisites|ServiceLifetime|Transaction|AfterCommit)Test|CompetitiveHistory|ResultRevision(Stage2|Concurrency)Test|ResponsiveMediaTransactionTest|LeagueProvenanceMigrationTest'
bash backend/scripts/run-tests.sh
python3 /tmp/galotxas-e6-c11b01/verify.py
git diff --check
```

Primer foco `focused-dev.command/.log/.exit`: **48 PASS / 942 aserciones,
5,41 s, exit 0**. Incluye ambas suites nuevas y la regresión B0/nested. Sin fallos
en ese primer ensayo. No se introducen operaciones destructivas nuevas; la
suite completa sí conserva sus regresiones históricas en DB desechable.

Foco final `focused.command/.log/.exit`: **343 PASS / 4.763 aserciones,
53,33 s, exit 0**, incluidos E6, ResultRevisionStage2/Concurrency,
ResponsiveMediaTransaction y LeagueProvenanceMigration sin modificar sus contratos.
Pint `--test` y lint sobre **5 PHP**: PASS/exit 0 (`pint`/`lint` con command/log/exit).
Diff-check e integridad también PASS/exit 0. `pint-fix.log/.exit` registra sólo
formato de los archivos de alcance. `php-under-test-sha256.json` fija los cinco
PHP ensayados.

`verification.json` compara bytes y SHA-256 contra el baseline real
`3520f51b61eb504ea7a0745e75edcfe44f7c2256`: **1.574 archivos fuera de la lista
autorizada permanecen idénticos**, incluidos los **51 protegidos**, doc07 íntegro
(ADR-062/063), SQL/schema/migraciones/ejecutores/journal/configuración,
digests/snapshots/rankings/fixture v1, Stage 2/media, manager, release, controllers,
rutas, servicio de borrado y generadores. Se comprueba todo ese árbol sin
reconstruir ni reducir la lista histórica de 51. Doc07 conserva SHA-256
`c2456dc8031b9a1cd97b2ba7ba480d77728c7ed873e49f2342c64d98d9a72953`.
El verificador incluye HEAD/rama/índice/ascendencia e inventario exacto de seis
modificados y dos nuevos. UTF-8/LF, espacios finales y enlaces locales: PASS.

### Fallo conservado del harness protegido

Primera suite completa `full.command/.log/.exit`: **1 fallo / 3.593 PASS,
30.486 aserciones, 271,88 s, exit 2**. Fallo en tearDown de
`LeagueProvenanceMigrationTest::test_runner_stops_without_replay_when_killed_before_create_or_after_acknowledged_create`,
tras KILL en la variante de CREATE reconocido: RuntimeException «Worker no
reutilizable: ; restauración: Otro migrador mantiene el lock B2.c2.», desde línea
78 del test y línea 97 del ejecutor (GET_LOCK con wait 0).

Observación acreditada: el lock consultivo no se pudo adquirir al restaurar el
harness. **No se observó su propietario en ese instante ni se estableció la causa
raíz**. La hipótesis de liberación asíncrona tras KILL es compatible con el
seguimiento histórico de doc39 §17.4, pero no está demostrada por este log.
No se atribuye automáticamente al entorno, al baseline ni a B0.1.
Test, ejecutor, workers y configuración permanecen idénticos byte a byte al
baseline; ese ejecutor usa PDO directo y no invoca la raíz/Connection E6 nueva.
No se modifica ni relaja ninguno de sus checks.

Revalidación aislada, con infraestructura nueva:

```bash
bash backend/scripts/run-tests.sh --filter='LeagueProvenanceMigrationTest::test_runner_stops_without_replay_when_killed_before_create_or_after_acknowledged_create'
```

`harness-recheck.command/.log/.exit`: **6 PASS / 126 aserciones, 1,79 s, exit 0**,
sin cambios de fuente/configuración. Un PASS posterior no demuestra la causa
ni elimina el fallo anterior. La suite plana se repite íntegra sobre otra
instancia desechable, con logs separados `full-repeat.command/.log/.exit`.

### Segunda incidencia de verificación conservada

`full-repeat.command/.log/.exit`: **1 fallo / 3.593 PASS, 30.489 aserciones,
272,11 s, exit 1**. El harness de migración pasó esta vez. El fallo fue
`ResultRevisionRegenerationFailureTest::test_fk_rejection_is_not_disclosed_and_rolls_back_regeneration_or_deletion`,
variante delete-cup, línea 98: el HTML contenía la secuencia `1451`. Las
comprobaciones anteriores de feedback, QueryException reportada, rollback,
snapshot y ausencia de SQLSTATE/fk_gmrr_match habían pasado.

La salida abreviada de PHPUnit no incluye la ubicación de `1451` en aquel HTML.
**No se establece su causa**: una coincidencia en tokens/datos HTML es una
hipótesis, no evidencia suficiente para descartar una fuga. El test y todos los
controllers/generadores implicados siguen idénticos al baseline; no se modifica
la aserción ni se declara corregido un problema de presentación ajeno al alcance.

Para diagnóstico exclusivamente se añadió temporalmente
`tests/Support/B01HtmlDiagnosticBootstrap.php`, que incluye el bootstrap original
y registra un subscriber Prepared/RequestHandled de pruebas para leer contextos
`1451` y SHA-256 de respuestas, sin alterar contenido ni dominio. Copia/hash del
script y comando/salida/exit conservados fuera del repo. **Se retiró al terminar**;
no forma parte del diff ni se usa en ninguna suite completa.

```bash
bash backend/scripts/run-tests.sh --bootstrap tests/Support/B01HtmlDiagnosticBootstrap.php --filter='ResultRevisionRegenerationFailureTest::test_fk_rejection_is_not_disclosed_and_rolls_back_regeneration_or_deletion'
```

`html-recheck.command/.log/.exit`: **4 PASS / 63 aserciones, 1,18 s, exit 0**;
los ocho contextos de respuesta capturados no contenían `1451`. No reproduce ni
explica el HTML de la ejecución fallida. Conserva el flujo y expectativas reales
de las cuatro operaciones en DB temporal, sin cambios funcionales. Una última
comprobación completa usa de nuevo el runner plano y logs separados
`full-final.command/.log/.exit`, sin instrumentación ni cambios de fuente.

### Resultado final B0.1

| Ejecución/verificación | Resultado | Evidencia local |
| --- | --- | --- |
| Foco final E6/B0.1 + Stage 2/concurrencia + media/harness | **343 PASS / 4.763 aserciones, 53,33 s, exit 0** | focused.command/.log/.exit |
| Primera suite completa plana | **1 fallo / 3.593 PASS / 30.486 aserciones, 271,88 s, exit 2** | full.command/.log/.exit |
| Segunda suite completa plana | **1 fallo distinto / 3.593 PASS / 30.489 aserciones, 272,11 s, exit 1** | full-repeat.command/.log/.exit |
| Suite completa final plana | **3.594 PASS / 30.490 aserciones, 276,53 s, exit 0**, 256 MB | full-final.command/.log/.exit |
| Revalidación harness y diagnóstico HTML | **6 / 126, exit 0** y **4 / 63, exit 0**, respectivamente | harness-recheck y html-recheck |
| Imagen del runner sin red/volúmenes | **PHP 8.2.32, memory_limit=256M, exit 0** | runtime.command/.log/.exit |
| Pint/lint de cinco PHP, diff-check e integridad | **PASS / exit 0** | pint, lint, diff-check, integrity; verification.json |

Todos los intentos completos ensayan los mismos cinco PHP, contrastados con
`php-under-test-sha256.json`; no hay cambio entre intentos, bootstrap auxiliar,
argumento de memoria ni selección parcial en las suites completas. En la última,
LeagueProvenanceMigrationTest y ResultRevisionRegenerationFailureTest pasan.
Las dos observaciones anteriores **no se declaran corregidas ni explicadas**
por los PASS. Los logs originales se conservan íntegros y sus seguimientos
quedan separados de los cambios B0-1/B0-2. El helper temporal se retiró; el
inventario final vuelve a seis modificados y dos nuevos. DB/contenedores/red
test retirados por el runner, sin cambios de desarrollo/remotos/Git de escritura.

**B0-1 RESOLVED / B0-2 RESOLVED localmente; GO WITH CONDITIONS para auditoría
independiente focal B0.1.** Condiciones: revisar ambos cambios y las dos
observaciones de verificación sin causa establecida; conservar A4 y los gates
heredados de LC-2/LC-3/LC-5/LC-6/LC-8/LC-9/N-L3, sesión/RateLimiter y runtime.
La lectura íntegra del informe original B0 y su hash quedan registrados en
`audit-source.sha256` y doc39 §22. No se amplía el alcance a A4, ancestros ni
generadores. C1.1-B operativo, N-1/409/Blade/T51, DELETE con snapshots/carreras
y bypass por ancestros permanecen fuera de este bloque. Sin cambios de políticas,
c3, backfill, reparación, purga, despliegue ni operación remota.

## G0.3 E6-C1.1-B — Borrado directo de categoría

Baseline real **`develop @ 7bfaaa84f4b6c1a7015d34b077c7d4e8ff2139b0`**, B0.1
commiteado, índice/árbol inicialmente limpios; ascendencia E6-A/B/C1.0/C1.1-A/B0
comprobada con Git. **Sólo integración D01/D02, LOCAL ONLY / NOT DEPLOYABLE**;
contrato y límites en [doc39 §23](39-competitive-history-deletion-guards.md#23-e6-c11-b--integración-local-del-borrado-directo-de-categoría).
No se declara completo E6-C1.1 ni se avanza a C1.1-C.

### Cobertura nueva y adaptación estrecha

- `CategoryProtectedDeletionTest`: servicio público real, P1 y P2 con DELETE
  físico de fixtures League/Cup sin uso; genesis sola; manifest sin ningún
  partido; resultados/revisiones/reset/reports/oficial vigente/reopened,
  retiradas/causas/observaciones, DE-1 y DR-1 y precedencia DENY. Snapshots de
  todas las tablas vía PDO independiente y objetos media idénticos tras rechazo.
  Writers reales Stage 2 (reporte y resultado/reset), retirada y petición real
  alimentan ensayos de borrado. No se sustituyen por mocks del evaluador.
- FK observadas: CASCADE de entries/registrations/rounds/matches/genesis;
  SET NULL de teams y suggestions (también de otro campeonato), conservando
  miembros, jugadores, usuarios, solicitud y pago. Incoming home/away/winner
  ajenos producen fallo técnico y snapshot íntegro. RESTRICT históricos intactos
  y revalidados por las pruebas SQL existentes. Siete strings de pago se conservan
  en HTTP; **DE-2 no se inventa para categoría**, pues no elimina solicitudes.
- `CategoryProtectedDeletionHttpTest`: endpoints reales, 204 y redirect/success;
  DENY y N-1 provisional 409 `{message,data:null}`, flash/error HTML realmente
  visible tras redirect, sin success ni SQL. Sesión SPA database real, cookies y
  CSRF, admin, modo seleccionado/no seleccionado; Accept ausente (HTTP_ACCEPT
  null en el harness), */*, HTML, JSON y AJAX. Cache database y RateLimiter
  inicializado antes; segunda unidad/petición y alternancia SPA/web. Ausencia
  posterior al binding 404; ningún borrado ajeno.
- La matriz **del adaptador** inyecta CompetitionTransactionFailureException en
  el límite del servicio, exclusivamente para comprobar los campos independientes
  y messages/status, incluido operationFailures con causa posterior distinta.
  No acredita un DELETE por sí misma. Otros tests HTTP sí usan servicio/DELETE
  reales con faults PDO o callback media; observador separado confirma filas.
- `CategoryProtectedDeletionConcurrencyTest`: workers independientes, barreras e
  INNODB_LOCK_WAITS real. Writer SQL confirmado antes de adquirir mutex se lee y
  bloquea; desaparición tras binding es ModelNotFound; DELETE retiene el lock
  hasta COMMIT e INSERT FK tardío recibe 1452. **No acredita la matriz C1.1-C**
  D01/D02 de reports/withdrawals/rescheduling/officialization/generation con sus
  servicios reales y ambos órdenes.
- `CategoryDeletionFaultPdo` / `CategoryDeletionWorker`: sólo soporte de test
  contra test-db/galotxas_testing. DELETE/COMMIT son MariaDB reales; afterDelete,
  before/afterCommit y rollback fallido son **inyecciones controladas**. No se
  presentan como pérdidas reales de ACK de red o fallos espontáneos del servidor.
  1205 de mutex es InnoDB real; 1213/1205 genuinos y procedencia externa/listener
  se revalidan en los tests E6 heredados. Observación independiente separa estado
  durable y estado reportado, sin basarse en Storage fake.
- Media: callback sólo tras ACK, no tras rollback/ACK incierto, sin replay.
  Callback que lanza después del ACK conserva committed. El storage real conserva
  best-effort/warnings; no se promete atomicidad DB/storage ni que todo objeto
  haya sido retirado. Un logger que lanza no sustituye el outcome: fallback PHP
  estructurado con causas/referencias por identidad, sin recorrer objetos de la
  aplicación; comprobación de tamaño del diagnóstico y ausencia de secreto HTTP.

Los tests que requerían raíz propia pasan de RefreshDatabase a
DatabaseTruncation + CleansTruncatedDatabase: AdminCompetitionApiTest,
CompetitionImageTest y CategoryEntryWithdrawalPersistenceTest. Sólo la expectativa
operacional de borrado de categoría con retirada cambia a rechazo íntegro; sus
ensayos SQL del esquema conservan su política física. ResponsiveUploadLifecycleTest
ya truncaba: categoría rechaza raíz ambient y hooks de modelo no auditados,
conserva objetos y luego admite raíz propia. Los casos season/championship
mantienen su flujo. No se modifican los tests protegidos del harness advisory-lock
ni de HTML 1451, ni Stage 2, writers, generadores o contratos de media.

### Inventario exacto del bloque

Modificados (10):

1. `backend/app/Http/Controllers/Admin/CategoryController.php`
2. `backend/app/Http/Controllers/Api/V1/Admin/CategoryController.php`
3. `backend/app/Services/OfficialResultProtectedDeletionService.php`
4. `backend/tests/Feature/AdminCompetitionApiTest.php`
5. `backend/tests/Feature/CategoryEntryWithdrawalPersistenceTest.php`
6. `backend/tests/Feature/CompetitionImageTest.php`
7. `backend/tests/Feature/ResponsiveUploadLifecycleTest.php`
8. `docs/39-competitive-history-deletion-guards.md`
9. `docs/05-testing.md`
10. `docs/CURRENT_STATE.md`

Nuevos (8):

1. `backend/app/Exceptions/CategoryDeletionConflictException.php`
2. `backend/app/Http/Responses/CategoryDeletionResponse.php`
3. `backend/app/Services/CompetitionHistory/CategoryDeletionPrerequisites.php`
4. `backend/tests/Feature/CategoryProtectedDeletionTest.php`
5. `backend/tests/Feature/CategoryProtectedDeletionHttpTest.php`
6. `backend/tests/Feature/CategoryProtectedDeletionConcurrencyTest.php`
7. `backend/tests/Support/CategoryDeletionFaultPdo.php`
8. `backend/tests/Support/CategoryDeletionWorker.php`

### Ejecución y trazabilidad

Logs/comandos/exits/hashes locales bajo **`/tmp/galotxas-e6-c11b/`**. Runner
oficial, MariaDB **11.4.10-MariaDB-ubu2404** tmpfs desechable, PHP **8.2.32**,
`memory_limit=256M` original. No argumentos de memoria ni bootstrap auxiliar.
`.command/.log/.exit` para cada ejecución; `baseline.json`,
`php-under-test-sha256.json`, `framework-source-sha256.json` y
`verification.json` conservan identidad y hashes. `verify.py` compara cada blob
Git del baseline con el árbol; fuera de la allowlist explícita no permite ningún
cambio. Compara además byte a byte los cuerpos de deleteChampionship/deleteSeason.

Comandos de aceptación:

```bash
# Selección exacta completa en focused.command; patrón de clases reales E6,
# writers/Stage 2, categoría, HTTP, concurrencia y media.
bash /tmp/galotxas-e6-c11b/focused.command
bash backend/scripts/run-tests.sh
python3 /tmp/galotxas-e6-c11b/verify.py
git diff --check
```

Ejecuciones de desarrollo conservadas, sin ocultar fallos: service-first y
hooks-diagnostic detectaron el listener QueryExecuted del renderer debug Laravel;
se auditó y sólo su método exacto quedó permitido. direct-second detectó errores
del nuevo harness de RateLimiter/cookies/Accept y aserciones de identidad que no
seguían el wrapping QueryException. integration-first detectó CSRF de cookies
mal preparadas, Store de flash cacheada tras alternar SPA/web y otro caso de
media ambient; harness corregido, respuesta local ligada a sesión actual y tests
de raíz actualizados. **direct-third: 122 PASS / 2.984 aserciones, 63,73 s, exit 0.**
Primer foco: **1 fallo / 644 PASS / 8.636 aserciones, 103,06 s, exit 2**: la prueba
nueva usaba @@tx_isolation como si representara el aislamiento de la transacción.
Se corrigió sólo la prueba: dos lecturas ven un COMMIT externo bajo RC; no se
alteró ReadCommittedSession. Foco intermedio: **645 PASS / 8.646 aserciones,
103,56 s, exit 0**. Conserva el cambio posterior de reporting por separado.
`focused-logging-failure.log`, exit 1: el primer fallback print_r recorría
objetos/trace args y agotó los 256 MB en la nueva prueba del logger. Sustituido
por diagnóstico explícito Throwable/causas y referencias por identidad, sin
recorrer objetos arbitrarios; **no se amplió la memoria**. Los hashes anteriores
se mantienen en php-focused-first/intermediate y php-logging-failure-sha256.json.

Aceptación final de foco y calidad (fuentes PHP congeladas):

| Verificación | Resultado | Logs locales |
| --- | --- | --- |
| HTTP final real + matriz del adaptador + logger | **29 PASS / 300 aserciones, 2,55 s, exit 0** | http-final.command/.log/.exit |
| Foco final E6/savepoints/procedencia/cleanup/compensación + integración D01/D02 + Stage 2/writers/concurrencia/media/admin | **822 PASS / 9.865 aserciones, 119,05 s, exit 0** | focused.command/.log/.exit |
| Suite backend completa plana | **3.662 PASS / 30.927 aserciones, 275,36 s, exit 0**, 256 MB | full.command/.log/.exit; php-full-sha256.json |
| Pint --test de los 15 PHP | **PASS, exit 0** | pint-check.command/.log/.exit |
| PHP lint de los 15 PHP + versión/memoria | **PASS, PHP 8.2.32 / 256M, exit 0** | lint.command/.log/.exit |

Los seguimientos de B0.1 **advisory-lock del harness** y **HTML 1451** siguen
abiertos, con causa no establecida y tests intactos. Un PASS en este bloque no
los cierra ni convierte el 1451 observado antes en coincidencia inocua probada.
A4 LOW/NIT y LC-2/LC-3/LC-5/LC-6/LC-8/LC-9/N-L3 permanecen declarados.

Los RESTRICT se ejercitan con SQL real en los tests existentes e intactos:
`LeagueProvenancePersistenceTest::test_new_evidence_rejects_sql_model_and_mass_ancestor_deletion_atomically`,
`GameMatchResultRevisionPersistenceTest::test_parent_cascades_cannot_destroy_revisions_or_siblings`
y `CategoryOfficialResultPersistenceTest::test_category_and_ancestors_cannot_delete_official_history`.
No se sustituye esa evidencia por una lectura de migraciones ni por un 1451
fabricado en el test del adaptador HTTP.

La integridad no es sólo una selección inferida de 51 nombres: comparación
exhaustiva de **1.572 archivos fuera de allowlist**, incluidos los **51 protegidos**,
todo SQL/schema/migración, digests/rankings, Stage 2, generadores y doc07 íntegro.
ADR-062/063 conservan doc07 SHA-256
`c2456dc8031b9a1cd97b2ba7ba480d77728c7ed873e49f2342c64d98d9a72953`.
Ningún cambio de frontend/knowledge, rutas, bootstrap/configuración/runner o
framework. La revisión de consumidores no encontró borrado administrativo React.
No Git de escritura ni remotos/despliegue.

**Gates conservados:** auditoría independiente C1.1-B; C1.1-C y matriz destructiva
completa; bypass de ancestros y gates separados de Cup/League regeneration;
C1.1-D/C1.2 y C2/D/E fuera de alcance. P1/P2/N-1 A APPROVED; políticas finales
DE-1/DR-1/DE-2 y DM-2/DM-3 PENDING, manifest protegido ADR-063, DM-2 requisito
de c3. **LOCAL ONLY / NOT DEPLOYABLE**, sin reparación/backfill/purga/archivo.

**Resultado final C1.1-B: GO WITH CONDITIONS para auditoría independiente de
implementación directa.** Foco 822 / 9.865 y suite completa plana 3.662 / 30.927,
exit 0, fuentes PHP idénticas entre ambas; sin bootstrap auxiliar ni cambio de
memoria. Pint/lint/diff-check, UTF-8/LF e integridad exhaustiva PASS. 51/51
protegidos y ADR-062/063 intactos; cuerpos de ancestros y generadores intactos.
LeagueProvenanceMigrationTest y ResultRevisionRegenerationFailureTest pasan en
esta suite, **sin cerrar** los seguimientos advisory-lock/HTML 1451. Stack test
retirado por el runner. Condiciones: revisar el diff y los diagnósticos/HTTP,
conservar estos seguimientos, completar C1.1-C y cerrar bypasses de ancestros
antes de cualquier habilitación remota autorizada. No es GO de despliegue.
El bloque termina en C1.1-B, con 10 modificados/8 nuevos, índice sin cambios y
HEAD en el baseline; commit exclusivamente del usuario.

## G0.3 E6-C1.1-C — Concurrencia destructiva y diagnóstico operacional

Baseline real `develop @ 1c4fdd5908386f2df05952aca2a69c9cd42bbdf7`, C1.1-B
commiteado; preflight de árbol/índice limpios y ascendencia E6-A/B/C1.0/C1.1-A/
B0/B0.1 PASS. **Sólo C1.1-C, LOCAL ONLY / NOT DEPLOYABLE**. Contratos, matriz y
M-1 abierto en [doc39 §24](39-competitive-history-deletion-guards.md#24-e6-c11-c--concurrencia-destructiva-directa-y-diagnóstico-operacional).

### Pruebas nuevas y límites de evidencia

`CategoryDeletionDiagnosticsTest` separa siete fallos: prerequisitos, ambient,
registros obsoletos, capacidad, conexión, fallo antes del BEGIN físico dentro del
establecimiento y fallo después de BEGIN. Los primeros cinco acreditan
not_started sin tocar trabajo/registros del llamador; los dos restantes conservan
rollback_unconfirmed/rolled_back según ACK. Observador PDO independiente confirma
filas. Un hook inyectado autocommitea y lanza antes del BEGIN: outcome incierto,
no not_started. Ese hook está prohibido y el servicio de categoría lo rechaza.
Se comprueba API anterior sin opt-in, los cinco estados operacionales, UUID/
correlación con logs, campos JSON exactos del contrato técnico aditivo y Blade,
prerrequisito HTTP real y grafo de hidratación E6 real (Category y
CategoryOfficialResult solamente). No se amplía el check a modelos especulativos.

`CategoryDestructiveWriterConcurrencyTest` ejecuta **84 carreras**: 18 operaciones
reales × 2 órdenes × API/Blade (72), más las tres FK home/away/winner × 2 órdenes
× API/Blade (12). Además conserva **una reproducción HTTP separada del M-1
conocido**, que registra 500 como defecto abierto, no como respuesta aprobada.
La tabla completa de métodos/casos está en doc39 §24.3. Incluye report,
updateFromAdmin, reset, retirada, solicitud y confirmación real de reprogramación,
oficialización League/Cup, generación y regeneración League, semifinales Cup con
liga jugada y preparatoria, regeneración de ambas y finales Cup, ensureForPlayer,
registro real y alta de equipo real desde sus controllers/servicios existentes.

No se cambia el ranking: el generador actual de semifinales admite una tabla a
cero con cuatro entradas. Por eso se ensayan separadamente esas fixtures sin
historia y las que ya contienen Liga jugada. P2 permite borrar las primeras;
las segundas bloquean por historia independientemente del nuevo trabajo Cup.
Manifest sigue protegido y se revalida en los tests B; c3 carece de writer
operacional y sus carreras no se acreditan aquí.

`CategoryConcurrencyPdo` y `CategoryDestructiveRaceWorker` son instrumentación
exclusiva de test sobre test-db/galotxas_testing. Ejecutan PDO/servicios reales,
pausan después de locks físicos, usan readiness/start/holding/release y plazos
acotados, y hacen cleanup en finally. No registran listeners SQL/transaccionales
en producción para sincronizar. INNODB_LOCK_WAITS captura thread IDs, query,
tabla, índice, modo y registro. Los polls no constituyen prueba de orden.
Cada resultado incluye SQL en orden, BEGIN/COMMIT/ROLLBACK, estado PDO y nivel,
registros pending/committed del manager, snapshot antes del COMMIT y llamadas a
media. MessageLogged de test sólo captura diagnósticos después de la unidad;
no escribe dominio. Filas iniciales/finales y resultados completos de workers
quedan en el log crudo, con datos exclusivamente de fixtures desechables.

Observador separado confirma invariantes tras ambos finales; en denegaciones
compara íntegros los snapshots comprometidos del writer, incluidos agregados
oficiales y sus hijos. En P1/P2 verifica hijos eliminados, teams SET NULL,
supervivencia de miembros/jugadores/usuarios y solicitud/pago salvo suggestion.
Media usa disco local real compartido entre procesos; exactamente un cleanup de
la portada tras COMMIT de DELETE, cero tras DENY/DEFER/rollback. Se comprueba una
sola raíz destructiva, ningún replay y cero registros transaccionales filtrados.
Los tests C1.1-B conservan error después de DELETE, rollback fallido, ACK perdido,
fallo post-ACK y Storage/diagnóstico independientes.

Los 12 casos de FK usan UPDATE SQL transaccional verdadero como prueba física;
no simulan un endpoint que permita cambiar un partido a entradas ajenas.
Con referencia comprometida antes: scope inconsistente, técnico rolled_back,
500 JSON/flash y todas las filas conservadas, databaseError/source NULL.
Con E6 primero: **1452 real**, sin cambio parcial del partido ajeno. No hubo
1213 en esas carreras. El ciclo sugerido match → category no existe en los
writers actuales de resultado: coordenadas sin lock, Category → Round → Match.
Se acredita el orden y la espera; no se altera el writer ni se fabrica un ciclo.
Los 1213/1205 genuinos del núcleo heredado siguen en el foco y suite completa;
no equivalen a un deadlock DELETE observado. LC-3 conserva su limitación de
refresco diagnóstico de PDO.

**M-1 MEDIUM abierto y reservado por el usuario para otro bloque posterior a
la auditoría C1.1-C.** Writer perdedor: ItemNotFoundException del helper común;
reproducción real POST submit-result tras DELETE API 204: **HTTP 500**, categoría
ausente y cero reportes/revisiones parciales. Se conserva la excepción realmente
reportada y su trace en el resultado de worker. Debe ser ausencia tipada/404.
No se modifica OfficialResultLockService, el renderer global, writers ni sus
consumidores para hacerlo pasar. La aserción del 500 registra la deuda y no la
cierra ni rebaja pérdida de integridad a LOW: no se observó tal pérdida.
Doc39 §24.5 identifica los writers afectados y la diferencia entre contratos
DB y consumidores. React useMatchWorkflow devuelve false, conserva su estado y
muestra error genérico; no reintenta 500. Corregir el status por sí solo no
implementa una transición de UI por recurso desaparecido. No hay frontend nuevo.

### Inventario exacto

Modificados (11):

1. `backend/app/Exceptions/CompetitionTransactionFailureException.php`
2. `backend/app/Http/Responses/CategoryDeletionResponse.php`
3. `backend/app/Services/CompetitionHistory/CompetitionDestructiveTransaction.php`
4. `backend/app/Services/OfficialResultProtectedDeletionService.php`
5. `backend/tests/Feature/CategoryProtectedDeletionHttpTest.php`
6. `backend/tests/Feature/CategoryProtectedDeletionTest.php`
7. `backend/tests/Feature/CompetitionImageTest.php`
8. `backend/tests/Feature/ResponsiveUploadLifecycleTest.php`
9. `docs/39-competitive-history-deletion-guards.md`
10. `docs/05-testing.md`
11. `docs/CURRENT_STATE.md`

Nuevos (4):

1. `backend/tests/Feature/CategoryDeletionDiagnosticsTest.php`
2. `backend/tests/Feature/CategoryDestructiveWriterConcurrencyTest.php`
3. `backend/tests/Support/CategoryConcurrencyPdo.php`
4. `backend/tests/Support/CategoryDestructiveRaceWorker.php`

Los cuatro tests anteriores sólo adaptan expectativas de preflight a not_started
y permiten el campo técnico aditivo; los 409 conservan assertExactJson y se
comprueba por separado la estructura exacta de los cinco errores técnicos.
Sin modificar controllers/rutas, Stage 2, helpers compartidos, withdrawals,
generadores, schema/migraciones, rankings/digests ni los tests protegidos de
advisory-lock/1451. deleteChampionship/deleteSeason se comparan byte a byte.

### Ejecuciones, logs y hashes

Directorio local **`/tmp/galotxas-e6-c11c/`**: comandos exactos, stdout/stderr
íntegros y exit por intento en `.command/.log/.exit`; baseline.json, manifiestos
SHA-256 de PHP, verificación exhaustiva y metadatos del framework. MariaDB
**11.4.10-MariaDB-ubu2404**, PHP **8.2.32**, **256M originales**, tmpfs desechable;
runner oficial sin bootstrap auxiliar ni opciones de memoria.

Se conservan intentos intermedios:

| Intento | Resultado | Interpretación |
| --- | --- | --- |
| matrix-first | 4 fallos / 112 PASS / 1.571 aserciones, 30,60 s, exit 1 | Dos tests contaban como mutación el COMMIT read-only del formulario obtenido dentro del worker; dos usaban preview de retirada anterior al cambio de portada y el digest caducaba. No fue destrucción de retirada comprometida. |
| withdraw-diagnostic | 2 fallos / 14 PASS / 156 aserciones, 2,52 s, exit 1 | Conserva diagnóstico anterior a corregir la preparación de tokens; B-L1/B-L2 pasan. |
| matrix-second | 74 PASS / 1.576 aserciones, 31,31 s, exit 0 | Token administrativo real y preview válidos antes de competir; FK en ambos órdenes. |
| matrix-final | 155 PASS / 2.375 aserciones, 43,23 s, exit 0 | Ampliación a regeneración/finales y C1.1-B; anterior a últimos casos preparatorios/M-1. |
| focused-intermediate | 914 PASS / 12.165 aserciones, 158,59 s, exit 0 | Foco E6/Stage 2/media, anterior a ampliación final del harness. |
| focused-stage2 | 923 PASS / 13.627 aserciones, 163,60 s, exit 0 | Matriz completa + B-L1/B-L2 + E6/Stage 2/media; fuentes de producción finales. |
| focused | 169 PASS / 4.282 aserciones, 50,27 s, exit 0 | Revalidación final de los últimos registros/aserciones del harness y contratos directos, mismas fuentes de producción. |

**Suite completa final oficial plana: 3.763 PASS / 34.730 aserciones,
322,20 s, exit 0**, mismo límite 256 MB, sin filtros ni bootstrap auxiliar.
Pint --test y lint de **12 PHP**, UTF-8/LF y diff-check PASS. Foco final y suite
completa usan los mismos hashes PHP. El foco Stage 2 anterior difiere sólo en
instrumentación/aserciones de los dos archivos de harness finales, sin cambio
de producción. Logs full.command/.log/.exit, pint-check y lint; inventario final
en final-inventory.json y comprobación en verification.json.

Los **170 resultados de workers** de la matriz final incluyen 84 pares y el par
M-1. Entre perdedores de servicios: 18 ItemNotFoundException, cuatro
ScheduleGenerationException de League sin categorías y seis QueryException
1452 de FK; se distinguen del reporte HTTP 500 con ItemNotFoundException real
capturada por MessageLogged. No hubo 1213 en la nueva matriz. Los 1213 genuinos
heredados sí pasan y conservan su límite LC-3; no se atribuyen al DELETE nuevo.
No BLOCKER/HIGH nuevo observado en integridad; M-1 permanece **MEDIUM abierto**,
no arreglado por estar documentado. Los tests del advisory-lock y HTML 1451
pasan esta suite, sin cerrar sus seguimientos de fiabilidad ni modificar fuentes.

No se modificaron writers ni se relajaron aserciones de conservación para
resolver los primeros fallos. Se movieron tokens a su momento real anterior a
la operación; luego se añadieron aserciones y trazabilidad. El foco Stage 2
precede únicamente a cambios de instrumentación/aserciones de dos archivos de
test; sus hashes se conservan en php-stage2-sha256.json. El foco final y suite
plana usan php-under-test-sha256.json / php-full-sha256.json, comprobados otra vez
al terminar. No se suman focos como si fueran tests distintos de la suite.

Comandos de aceptación:

```bash
bash /tmp/galotxas-e6-c11c/focused-stage2.command
bash /tmp/galotxas-e6-c11c/focused.command
bash backend/scripts/run-tests.sh
python3 /tmp/galotxas-e6-c11c/verify.py
git diff --check
```

Integridad: comparación exhaustiva contra el HEAD real de **1.579 archivos fuera
de allowlist**, incluyendo **51/51 protegidos**, todos los SQL/migraciones,
Stage 2/writers/withdrawals/generadores, helper OfficialResultLockService,
rankings/digests y doc07 íntegro. ADR-062/063 conservan SHA-256 de doc07
`c2456dc8031b9a1cd97b2ba7ba480d77728c7ed873e49f2342c64d98d9a72953`.
Índice/HEAD sin cambios. Sin Git de escritura ni remotos/despliegue.

**Gates:** M-1 sigue MEDIUM sin resolver; bloque compartido posterior reservado,
alcance exacto después de auditoría C1.1-C. A4 LOW/NIT y LC-2/LC-3/LC-5/LC-6/
LC-8/LC-9/N-L3 permanecen. Advisory-lock del harness y aserción HTML 1451 quedan
como seguimientos separados sin modificar ni declarar resuelta su fiabilidad.
No se acredita traslado de equipos ni nombramientos arbitrales inexistentes,
writes c3 de manifests/observations ni todas las combinaciones multicategoría.
Ancestros/Cup deletion y gates propios de regeneración siguen separados;
C1.1-D/C1.2/c3/DM-2/DM-3 fuera de alcance. **LOCAL ONLY / NOT DEPLOYABLE**.

**GO WITH CONDITIONS para auditoría independiente C1.1-C local**: revisar B-L1/
B-L2, evidencia/cobertura real y los casos expresamente no acreditados, conservar
M-1 MEDIUM para el bloque posterior reservado por el usuario y mantener los LOW
y follow-ups anteriores. No es aprobación de los 500 de M-1 ni autorización de
despliegue. B-L1/B-L2 RESOLVED localmente; B-L3 grafo auditado sin nuevos modelos.
E6-C1.1 no se declara completo. El bloque termina en C1.1-C; HEAD/índice intactos,
11 modificados/4 nuevos sin preparar, commit del usuario. DB/contenedores/red
test retirados por el runner; sin Git de escritura ni operación remota.

## G0.3 E6-M1 — Ausencia tipada tras DELETE concurrente

Baseline real `develop @ a8dd1291b6e1a026da833437938b29401839262c` (C1.1-C
commiteado), índice/árbol limpios al inicio del bloque original; ascendencia E6-A/B/C1.0/C1.1-A/B0/
B0.1/C1.1-B verificada. Sólo M-1 y C-L1, LOCAL ONLY / NOT DEPLOYABLE.
Finalización posterior a auditoría: mismo HEAD, índice vacío y los nueve cambios
M-1 esperados al entrar; no se exigió un árbol limpio. Opción B autorizada:
renderer retirado, ocho archivos finales con diff y bootstrap idéntico al baseline.
Contrato y grafo auditado: [doc39 §25](39-competitive-history-deletion-guards.md#25-e6-m1--ausencia-tipada-después-de-delete-concurrente).

### Inventario exacto y justificación

| Archivo | Cambio |
| --- | --- |
| `backend/app/Services/OfficialResultLockService.php` | Única excepción protegida autorizada: ausencia del lock singular → ModelNotFoundException(Category::class, ID). Batch/orden de locks/transacción intactos. |
| `backend/app/Http/Controllers/Concerns/HandlesScheduleMutationErrors.php` | Propaga exclusivamente esa ausencia de Category, para que el catch de calendario no la convierta en flash técnico. |
| `backend/tests/Feature/CategoryDestructiveWriterConcurrencyTest.php` | Exige clase/modelo/ID de los 18 perdedores M-1, clase exacta para League/FK, 404 HTTP real; añade carreras lifecycle/HTTP y estado final independiente. |
| `backend/tests/Support/CategoryDestructiveRaceWorker.php` | Captura identidad tipada/handler sin cambiar respuesta; usa rutas reales y servicios reopen, conserva barreras PDO/InnoDB. |
| `backend/tests/Feature/OfficialResultTypedAbsenceTest.php` | Nuevo: ID/modelo ligado, batch, existencia sin oficiales, requisito transaccional, constraints oficiales, otro modelo ausente y respuesta JSON estándar. |
| `docs/39-competitive-history-deletion-guards.md` | §25: semántica, consumidores, límites y evidencia. |
| `docs/05-testing.md` | Esta verificación e inventario. |
| `docs/CURRENT_STATE.md` | Punteros y estado local del bloque. |

El único ajuste HTTP de producción que permanece es la propagación específica
en HandlesScheduleMutationErrors. bootstrap/app.php se restaura quitando sólo
el renderer/imports E6-M1, sin Git de escritura; no tiene diff final. N-M1-L1
queda cerrado. No hay nuevo contrato ni renderer de reemplazo, ni modificación
de docs/03-api-contract.md. No cambia ningún otro
archivo de producción, rutas, migraciones, SQL protegido, generadores, rankings,
digests ni ancestros.

### Matriz y criterios

- 72 carreras originales: 18 operaciones × dos órdenes × DELETE API/Blade.
  Los nueve writers afectados producen 18 ausencias tipadas tras DELETE:
  report/admin/withdraw/request/cup-preparatory/cup-regenerate-preparatory/
  ensure/register/team. Exigen ModelNotFoundException **exacta**, Category::class,
  ID pedido, cero commits, un rollback y errno null.
- 12 carreras FK home/away/winner conservadas, con QueryException exacta en
  perdedores y sin convertir SQL en ausencia/denegación deportiva.
- Reproducción HTTP de reporte original: ahora 404 real, JSON exacto
  `{message: "No query results for model [App\\Models\\Category] ID"}`
  e identidad Category/ID comprobada por el test.
- Cuatro carreras de servicios officialize/reopen League/Cup con categoría
  elegible; no se elimina historia oficial para fabricar ausencia.
- 18 carreras HTTP adicionales: report/admin/request/entries/registration/team/
  Cup preparatoria/officialize League/Cup × Accept JSON/HTML. Verifican 404,
  identidad tipada, negociación, no success, sin SQL expuesto y ausencia
  de trabajo parcial. Reopen HTTP requiere un oficial real que E6 protege;
  no se atribuye una carrera de DELETE exitoso a ese caso incompatible.
- Contratos locales: Category existente sin oficiales sigue dando lock válido;
  batch omite ID ausente; fuera de transacción sigue LogicException;
  oficialización/reapertura conservan NotReady/NoCurrent; ausencia de GameMatch
  sigue identificando GameMatch, no Category; respuesta estándar de Laravel con debug true/false.

Sincronización original intacta: procesos PHP y conexiones MariaDB independientes,
señales ready/start/release/finally, timeouts acotados y espera **real** acreditada
en INNODB_LOCK_WAITS/INNODB_TRX con IDs, SQL, índice y modo. No sleeps como prueba
del orden. Observer root separado y snapshots verifican cascadas/SET NULL,
players/users/team_members conservados y ausencia de revisiones/reportes/
retiradas/reprogramaciones/oficiales nuevos. Sin callbacks media del perdedor;
cover real se limpia sólo en COMMIT del DELETE. Writer-first con historia
confirma íntegramente y bloquea DELETE; DEFER_PRODUCT permanece nondestructivo.
League sin categorías conserva ScheduleGenerationException, no Category 404.

### Ejecuciones nuevas y evidencia persistente

El informe previo declaró 1.144/16.237 (regresión), 118/5.150 (foco) y
3.796/36.237 (suite). La auditoría del 23/11/2026 no pudo verificarlos porque
`/tmp/galotxas-e6-m1/` desapareció tras un reinicio. **Esos logs no se han
recuperado** ni acreditan las fuentes finales. Las siguientes ejecuciones son
nuevas, posteriores a retirar el renderer.

Registro histórico de las tres ejecuciones, con memoria 256 MB y MariaDB
11.4 desechable. Se cotejaron las fuentes antes y después de las tres
ejecuciones. El foco ejercitó ausencia tipada y concurrencia destructiva, la
regresión cubrió E6, Stage 2, oficiales, generación y HTTP, y la suite final
usó el runner ordinario sin filtro.

| Nueva ejecución / check | Resultado | Evidencia persistente |
| --- | --- | --- |
| Foco M-1 y concurrencia, sin renderer | 118 PASS / 5.160 aserciones / 55,41 s / exit 0 | focused.command, focused.log, focused.result.json, focused.sources-before/after.json |
| Regresión E6/Stage 2/oficiales/generación/HTTP | 1.144 PASS / 16.653 aserciones / 203,49 s / exit 0 | regression.* |
| Backend completo plano | 3.796 PASS / 36.247 aserciones / 342,69 s / exit 0 | full.* |
| PHP lint / versión / memoria | PASS, PHP 8.2.32 / 256M | php-lint.* |
| Pint --test | PASS, seis PHP (incluido bootstrap restaurado) | pint-check.* |
| MariaDB activa | 11.4.10-MariaDB-ubu2404, exit 0 | mariadb-version-retry.* |

El primer comando de metadatos mariadb-version terminó exit 1 porque el runner
del foco ya había desmontado test-db; se conserva completo, sin sobrescribirlo.
La consulta posterior durante regresión confirma la versión real. No es un
fallo de test ni se presenta como una ejecución SQL sobre otra base.

focused-races/ conserva los 214 workers, 107 pares de espera y detalles de lock,
y 106 snapshots finales; la reproducción de reporte conserva sus consultas
independientes en el log. focused-race-summary.json verifica 22 ausencias
Category de servicio (18 originales + cuatro lifecycle), 19 HTTP 404 y cero
commits/un rollback/sin media cleanup en todos esos perdedores. La clasificación
exacta de los otros perdedores se mantiene: cuatro ScheduleGenerationException
League y seis QueryException FK, sin reinterpretarlos como ausencia deportiva.

### Integridad y límites

No se declara 51/51 sin cambios: OfficialResultLockService.php es la **única
excepción protegida autorizada**. Todos los demás artefactos protegidos y
ADR-062/063 se comparan contra a8dd129; la verificación exhaustiva abarca todo el
árbol fuera del inventario anterior, incluidos writers/Stage 2, generadores,
esquema, rankings, digests y ancestros. Se conservan SHA-256 antes/después.
Se verifican **1.587 blobs sin cambios fuera del inventario** frente a a8dd129.
El listado histórico de 51 archivos se perdió con /tmp y no se fabrica: la
comparación exhaustiva del resto del árbol contra el commit cubre los otros
artefactos protegidos, además de bootstrap y docs/03 intactos.

La evidencia C1.1-C del 500 original permanece histórica. M-1/C-L1 permanecen resueltos y se someten a
una auditoría diferencial final; no es autorización de despliegue ni de C1.2. A4 y LOW
heredados permanecen visibles. Los follow-ups de fiabilidad advisory-lock y
aserción amplia HTML 1451 siguen **abiertos**, con tests intactos aunque pasen
este bloque. Bypasses de championship/season/Cup y gates futuros siguen
pendientes. P1/P2/N-1 A y tri-state intactos, manifest protegido ADR-063,
DE-1/DR-1/DE-2/DM-2/DM-3 PENDING. Sin Git de escritura, remoto ni despliegue.

N-M1-L1 CLOSED al retirar el renderer global. N-M1-L2 LOW conserva como riesgo
separado los mensajes estándar con modelo/ID (Category/GameMatch/Round/
Championship); no se promete redacción uniforme. N-M1-L3 LOW conserva la menor
observabilidad de ModelNotFoundException excluida por internalDontReport,
especialmente mientras existen bypasses de ancestros. No se añade logging global.
N-M1-L4 se atiende regenerando evidencia persistente nueva, sin afirmar que se
recuperaron logs perdidos. Las tres ejecuciones de tests terminan exit 0; la
única consulta auxiliar fallida es la de versión tras desmontaje, conservada y
repetida con éxito durante la siguiente ejecución.

Los tres runs ejecutan las mismas **1.546 fuentes/configuraciones fuera de docs/**,
idénticas antes/después y a los archivos finales, incluidos tests y bootstrap
restaurado. source-code-consistency.json conserva esa prueba; no se confunde
la edición documental de resultados con cambios del código ejecutado. full-races/
y regression-races/ reproducen la evidencia del foco: 214 workers, 107 esperas,
22 ausencias Category de servicio y 19 HTTP 404 por run. El manifest histórico registró comandos, versiones, resultados y hashes.
Las tres ejecuciones conservaron las mismas fuentes.

**M-1 RESOLVED / C-L1 RESOLVED / N-M1-L1 CLOSED localmente. GO WITH CONDITIONS
para auditoría diferencial final**, manteniendo N-M1-L2/L3 y todos los gates
operacionales anteriores. Pint --test, seis PHP lint, UTF-8/LF y git diff --check
PASS; sin Git de escritura ni avance a C1.2.

SHA-256 verificados en esta finalización:

| Fuente | SHA-256 |
| --- | --- |
| Helper baseline | `24ef9827ca77d0610637193dcd9982b7fac2d9d384cd6ee909f156f4859a94a2` |
| Helper final autorizado | `7dc9d4792d249631772d879a5721718a4b32840e3ceb1761da8de792939300a8` |
| bootstrap baseline = final | `84f00f573ef9f044406ca492c3f16bb02eeda1c16d818f2bad69c0211f5f694b` |
| doc07 íntegro (ADR-062/063) | `c2456dc8031b9a1cd97b2ba7ba480d77728c7ed873e49f2342c64d98d9a72953` |

## G0.3 E6-C1.2-B — Integración local de borrado ancestral

Baseline real: `develop @ 5e822940b87edf906bf12b04f8cb1af1c9458340`, índice y
árbol inicialmente limpios, E6-M1 commiteado. Implementación LOCAL ONLY / NOT
DEPLOYABLE. Auditoría independiente superada: GO WITH CONDITIONS para commit
LOCAL, todavía pendiente. C1.2-C es obligatorio y permanece OPEN.

### Cobertura nueva

- `AncestorProtectedDeletionTest`: DELETE real de Championship/Season con varias
  categorías/campeonatos, una raíz/DELETE/COMMIT, RC observado por dos lecturas
  consistentes alrededor de un commit externo, CASCADE/SET NULL, equipos/miembros
  supervivientes, genesis/P2, manifest sin fixtures, retirada sin partidos,
  catálogo histórico, writers Stage 2 reales y precedencia DENY/DEFER/oficial.
- DE-2 de siete strings crudos, con Championship sin categorías y Season con
  Championship vacío; sugerencia externa `paid` conservada sin DEFER.
  Falta el caso específico de Season mixta con Championship vacío y pago
  `paid` (LOW-5); no se atribuye cobertura a esa combinación.
- Comparación de conjuntos de Championship y Category, con cambio imposible
  inyectado en el mismo PDO entre materialización y lector; rollback observado
  independientemente, ningún DELETE. Relaciones HTTP obsoletas no son autoridad.
- `AncestorDeletionBoundaryTest`: cinco outcomes, ambient conservado, fallos
  antes/después de BEGIN/DELETE, rollback fallido, ACK perdido y fallo de cleanup
  post-ACK; sin replay. Eventos y callbacks de boot rechazados antes de ejecutar;
  claves compartidas en seis dominios, News soft-deleted, deduplicación post-ACK
  y SQL real SIGNAL inyectado en ownership que aborta por el latch.
- `AncestorProtectedDeletionHttpTest`: cuatro endpoints reales con autorización,
  éxito/ausencia, desaparición tras binding inyectada antes del primer lock,
  conflictos oficiales y no oficiales, los cinco diagnósticos, logger fallido,
  Accept ausente/HTML/JSON y SPA seleccionada con CSRF, error Blade renderizado
  y fallback cuando desaparece el padre. Sin renderer nuevo.
- `ChampionshipRegistrationPaymentRecheckTest`: fila ligada obsoleta → ausencia
  tipada sin success, propiedad por campeonato, validación/permisos conservados
  y actualización repetida del mismo valor/instante sin 404 falso.
- `AncestorRequestUnionLockTest`: dos pruebas de lector. Una prueba acotada con
  proceso separado acredita espera real en PRIMARY menor, PRIMARY mayor libre
  mediante NOWAIT desde tercera conexión y EXPLAIN PRIMARY sin filesort. La otra
  inyecta pérdida del predicado unión para verificar revalidación y rollback.

**No son nuevas carreras destructivas C1.2-C:** la mayoría son integración de
un proceso o inyección controlada; la prueba multiproceso nueva sólo evalúa el
lector. Las carreras Category heredadas se ejecutan como regresión y no se
atribuyen a ancestros. Las comprobaciones de media usan `media_local` y
`Storage::fake`/spies del callback; no validan un object-store remoto ni su
concurrencia. No se extrapolan sus semánticas de fallo a S3.

### Evidencia e intentos de desarrollo

Registro histórico de intentos, con cotejo de hashes de fuentes antes y después.

| Intento | Resultado / explicación |
| --- | --- |
| `focused-first` | 58 fallos / 5 aserciones, exit 2. Prerrequisito inicialmente demasiado restrictivo para callbacks de boot del framework. |
| `focused-diagnostic` | 2 fallos, exit 2. Identificada la closure retenida por Laravel `HasEvents::bootHasEvents`; se permite sólo su sitio de origen exacto y se rechazan callbacks de aplicación. |
| `focused-boundary-first` | 87 PASS / 6 fallos / 447 aserciones, exit 2. Fixtures corregidas: retirada con entrada de jugador, metadata reopened, fuente oficial de jugador y prueba de aislamiento empírica en lugar de columna I_S inexistente. |
| `focused-integration-http` | 162 PASS / 1 fallo / 1.097 aserciones, exit 2. El request artificial del test de pago recibió SessionManager en vez de Store; corregido a `session()->driver()`. |
| `focused-union-http` | 174 PASS / 1.159 aserciones / 10,72 s, exit 0. Incluye prueba acotada del orden físico de requests. |
| `regression-first` | 1.710 PASS / 10 fallos / 20.413 aserciones, exit 2. Expectativas antiguas de media para Championship/Season bajo transacción ambiente o listener: adaptadas a rechazo E6 antes de BEGIN. No se cambia el lifecycle. |
| `focused-final` | 396 PASS / 5.047 aserciones / 82,13 s, exit 0; anterior a adaptar el aislamiento de dos clases administrativas antiguas. |
| `regression-final` | 1.720 PASS / 20.539 aserciones / 217,88 s, exit 0; anterior a esa adaptación de tests. |
| `fk-observation` | exit 1: consulta auxiliar solicitada después del desmontaje del contenedor. Repetida durante la suite con éxito, sin ocultar el intento. |
| `full-final` | 3.968 PASS / 2 fallos / 37.318 aserciones / 357,90 s, exit 1. Los dos DELETE de AdminChampionshipTest/AdminSeasonTest usaban RefreshDatabase y, por tanto, transacción ambiente incompatible con la raíz exclusiva. Ambas clases pasan a DatabaseTruncation + CleansTruncatedDatabase, igual que AdminCategoryTest, conservando sus aserciones. |
| `focused-final-rerun` | 434 PASS / 5.346 aserciones / 83,34 s, exit 0, con todas las fuentes PHP finales. |
| `regression-final-rerun` | 1.758 PASS / 20.838 aserciones / 220,85 s, exit 0, incluidas las dos clases administrativas adaptadas. |
| `full-final-rerun` | 3.970 PASS / 37.320 aserciones / 356,96 s, exit 0. Suite oficial completa, sin filtros, con captura FK instalada durante su ejecución. |

**Verificación final PASS:** foco 434 / 5.346; regresión 1.758 / 20.838; suite
completa 3.970 / 37.320. Todos exit 0. Las tres ejecuciones usan las mismas
fuentes PHP finales, idénticas antes/después; la edición posterior sólo completa
los registros documentales. Pint --test y lint de los 26 PHP cambiados PASS.
El lint local usa PHP 8.3.6; el runtime de tests es PHP 8.2.32, 256M. MariaDB
observada: 11.4.10-MariaDB-ubu2404. No se altera `backend/scripts/run-tests.sh`,
Compose aislado ni `memory_limit=256M`. No se ejecutan pruebas sobre desarrollo, staging
o producción. Las inyecciones PDO son de tests; no se registran listeners de
fallo en producción ni se debilitan FK/CHECK para preparar los casos.

El cierre conserva `file-inventory.json`, `verification.json`,
`installed-fk-observation.tsv`, `request-union-physical-proof.json` y
`controlled-failure-outcomes.json` (14 observaciones reales de inyección).
`verification.json` compara exhaustivamente todos los archivos del baseline
fuera del inventario autorizado, conserva íntegro doc07 (ADR-062/063), verifica
los cuerpos originales de deleteCategory/deleteAndCleanup/guard oficial y de
los otros workflows de pago, y contrasta los hashes PHP de los tres runs con
las fuentes finales. No reconstruye el manifest histórico perdido de 51 archivos.
`final-sources/` copia los 31 archivos cambiados; `manifest.json` y
`manifest.sha256` sellan la evidencia, incluidos todos los intentos fallidos.
Git diff --check y UTF-8/LF/sin espacios finales PASS. No hay cambios preparados,
commit, Git de escritura, remoto ni despliegue. **Auditoría independiente
C1.2-B superada: GO WITH CONDITIONS para commit LOCAL**, todavía pendiente.
C1.2-C es obligatorio y, junto con los gates operacionales, permanece OPEN;
este resultado no lo cualifica.

### Cierre documental tras auditoría independiente — 24/11/2026

Claude comunicó GO WITH CONDITIONS para commit LOCAL, sin BLOCKER, HIGH ni
MEDIUM y sin necesidad de corregir código. Evidencia auditada: 31 archivos
(17 modificados / 14 nuevos), foco 434 / 5.346, regresión 1.758 / 20.838,
suite completa 3.970 / 37.320 y 220 artefactos persistentes verificados. No se
identificaron defectos de integridad ni resultados transaccionales incorrectos.
Los nueve LOW están registrados en [doc39 §26.7](39-competitive-history-deletion-guards.md#267-cierre-documental-tras-auditoría-independiente).
LOW-1 se acepta como excepción acotada de extracción de la serialización de
excepciones hacia `DeletionFailureDiagnostics`, sin cambiar el contrato
observable de `CategoryDeletionResponse`.

Los wrappers originales de `/tmp` desaparecieron (LOW-6). Persisten sus copias
y hashes, pero no es posible comprobar directamente la identidad de los bytes
ejecutados. Esa limitación no se confunde con los hashes de las fuentes PHP y
pruebas auditadas. El manifiesto histórico y sus 220 artefactos no se reescriben
ni se eliminan; preservan el estado anterior a estas ediciones documentales.

No se añaden ni ejecutan pruebas en este cierre. Permanecen la falta específica
de cobertura LOW-5, los demás límites LOW y la cualificación C1.2-C obligatoria
y pendiente. **LOCAL ONLY / NOT DEPLOYABLE**; políticas DE-1/DR-1/DE-2/DM-1/DM-2/DM-3
PENDING. No hay corrección PHP, commit, remoto ni despliegue.

## G0.3 E6-C1.2-C — Cualificación concurrente real de ancestros

**LOCAL ONLY / NOT DEPLOYABLE. NO cerrado: C12C-H1 HIGH permanece reproducible.**
Baseline real limpio: `develop @ 8ddc37404bb4c1bd9485ceaa6066778596b6be97`,
commit `feat(competition): protect championship and season deletion with E6`.
B, sus 31 archivos y el cierre documental independiente están commiteados.
C sólo añade infraestructura/tests y estos registros; no modifica producción.

### Cobertura y tipos de evidencia

| Clase nueva | Casos configurados | Qué acredita |
| --- | --- | --- |
| `AncestorDestructiveConcurrencyTest` | 192 | 24 operaciones × Championship/Season × ambos órdenes × API/Blade. Report/admin/reset/validate/conflict/withdraw/request/confirm, oficialización y reapertura League/Cup, entradas/inscripción/equipo, generación y regeneración de League/Cup, finales y deleteCup. |
| `AncestorMembershipConcurrencyTest` | 34 | Altas Category/Championship, mutaciones ancestrales, reasignaciones de Season hacia dentro/fuera y dos casos de navegación LOW-9 con binding previo. |
| `AncestorPaymentConcurrencyTest` | 41 | 32 carreras de pago por controlador HTTP; cuatro INSERT/FK perdedores reales; cuatro controles seriales con solicitud ya commiteada; una prueba específica LOW-5 en Season mixta con Championship vacío y paid. |
| `AncestorMediaConcurrencyTest` | 33 | 20 carreras de portada con archivos locales reales, cuatro claves compartidas, el HIGH activo, cuatro 1213 de writer real y cuatro carreras con ACK incierto inyectado. |
| `AncestorCompetingDeletionTest` | 16 | DELETE del mismo Championship/Season, Championship/Season padre y Category/ancestro, con ambos órdenes significativos y ambos canales. |
| `AncestorCrossSuggestionConcurrencyTest` | 9 | Ocho pares DELETE con seis solicitudes cruzadas pending/paid; una prueba física adicional de PRIMARY menor esperando y PRIMARY mayor libre, con pago real competidor. |
| `AncestorPhysicalConcurrencyTest` | 40 | 32 carreras FK sintéticas home/away/winner/causalidad; cuatro timeouts 1205 contra report real y cuatro ciclos FK 1213 de transferencia SQL sin endpoint operacional. |
| `AncestorGeneratorBoundaryConcurrencyTest` | 52 | 48 límites de generador/deleteCup frente a revisiones o manifest permanente y cuatro rutas Blade reales que pierden el Championship. |

Total configurado: **417 casos**. No se suman indiscriminadamente como carreras
operacionales: cinco son controles sin espera (cuatro seriales y LOW-5), cuatro
combinan carrera real e inyección de ACK, y las FK/transferencias sintéticas se
identifican por separado. El HIGH no se cuenta como cualificación satisfactoria.
Los resultados y recuentos observados finales se conservan por identidad de caso.

El harness registra cada worker, CONNECTION_ID/PID, comandos/payloads, SQL y
bindings, estado PDO/Laravel, snapshots y callbacks. INNODB_LOCK_WAITS acredita
cada espera antes del release. Las barreras son posteriores al statement real;
se distingue Category X de poseer solamente Season/Championship. La captura
definitiva incluye los aislamientos de INNODB_TRX y exige READ COMMITTED para E6.
El observer separado comprueba el estado commiteado y los archivos locales.
No se utiliza el mero sleep como prueba ni se simulan las mutaciones de negocio.

### Fallos conservados y correcciones exclusivamente de test

| Intento | Resultado / causa |
| --- | --- |
| `sporting-smoke-01` | 4 fallos / 26 aserciones, exit 1. El observer con polling 20 ms no refrescó la fotografía InnoDB y no acreditó esperas. |
| `sporting-smoke-02` | 1 fallo / 6 aserciones, exit 1. Añadidos marcadores de ejecución y SQL actual para localizar los procesos. |
| `sporting-smoke-03` | 1 fallo / 6 aserciones, exit 1. Se conservan PROCESSLIST, INNODB_TRX/LOCKS/WAITS: proceso esperando y fotografía antigua. |
| `sporting-smoke-04` | 4 PASS / 338 aserciones, exit 0. Polling 150 ms; cuatro esperas reales acreditadas. |
| `sporting-matrix-01` | 179 PASS / 13 fallos / 13.833 aserciones, exit 1. Fixtures de validate sin tanteo vivo, expectativa equivocada de ALLOW ante confirm submitted y archivo desaparecido durante el muestreo. |
| `expanded-01` | 67 PASS / 22 fallos / 4.566 aserciones, exit 2. Defaults de Championship no releídos, colisión de pista al construir segundo fixture y expectativa de IDs en firstOrFail de solicitud. Se conserva su ausencia estándar, sin IDs inventados. |
| `expanded-02` | 87 PASS / 11 fallos / 6.013 aserciones, exit 1. Los casos de portada Category-lock-first reprodujeron 1213 real con víctima writer; se separan del UPDATE realmente completado primero. Otra aserción comparaba partidos propios eliminables y ajenos protegidos sin distinguirlos. |
| `media-membership-03` | 56 PASS / 1 fallo / 4.124 aserciones, exit 1. Único fallo: reproducción C12C-H1 de objeto compartido eliminado por el writer. Se mantiene la aserción. |
| `physical-destructive-01` | 69 PASS / 4.996 aserciones, exit 0; 138 workers y 69 esperas reales, con 1213/1205 y víctimas verificadas. |
| `generator-ack-navigation-01` | 56 PASS / 2 fallos / 1.946 aserciones, exit 1. Diferencia de host APP_URL frente al Request de worker en la expectativa LOW-9; se compara la ruta exacta y el ID de Season pertinente. |
| `extract-01` | exit 1 del extractor auxiliar: un fallo de fixture no había iniciado workers. La versión original persiste; extract-v2 conserva también estos casos sin procesos. |
| `extract-02` | exit 0, recuperación de la evidencia de todos esos intentos sin sobrescribirla. |
| Resumen exploratorio | Lectura auxiliar fallida por tratar el flash PHP vacío `[]` como objeto JSON. Se conserva el stderr; `operations.py` distingue los dos tipos. No cambia tests, contratos ni resultados. |
| `focused-final-01` | 416 PASS / 1 fallo / 27.155 aserciones / 311,71 s, exit 1. Sólo C12C-H1. Anterior a añadir comandos/payloads e aislamiento InnoDB a la evidencia definitiva. |
| `focused-final-02` | 416 PASS / 1 fallo / 27.805 aserciones / 310,90 s, exit 1. Matriz definitiva con READ COMMITTED observado, comandos/payloads y el HIGH activo. |
| `regression-final` | 1.758 PASS / 20.838 aserciones / 215,55 s, exit 0. Regresión previa E6/M1/B/Stage 2/media/HTTP. |
| `full-final` | 4.386 PASS / 1 fallo / 65.125 aserciones / 672,91 s, exit 1. Comando oficial completo sin filtros; captura FK instalada en MariaDB desechable. Único fallo: C12C-H1. |

Las expectativas se corrigen sólo donde el fixture o el contrato atribuido eran
incorrectos; ningún test existente se debilita. No se cambia producción para
forzar una carrera o corregir un resultado. La aserción de media compartida
permanece activa y fallida, y la suite completa deberá mostrar ese defecto.

### C12C-H1 y autorización posterior

El writer de portada commitea la nueva referencia y elimina su antigua key sin
comprobar una Season gestionada que la conserva. El DELETE ancestral posterior
limpia la nueva key; la Season superviviente conserva una referencia a un objeto
ya eliminado. Impacto observado: **pérdida irreversible de media gestionada,
HIGH OPEN**. No se observó pérdida de historia deportiva en esa reproducción.
El caso, SQL/locks, snapshots de ambas unidades y hashes/estado de archivos se
preservan. Detalle y causa: [doc39 §27.4](39-competitive-history-deletion-guards.md#274-c12c-h1--pérdida-de-media-compartida-por-el-writer-competidor).

El usuario autorizó reservar un bloque correctivo independiente posterior,
con estudio de cleanup/propietarios/atomicidad/carreras y su propia verificación
y auditoría. Reiteró que **no autoriza todavía cambios de producción** y exige
seguir C manteniendo el fallo explícito. C1.2-C no se declara completamente
cerrado ni apto para despliegue mientras exista la reproducción.

### Evidencia persistente y límites

El registro histórico distinguió streams de workers, resultados y hashes de
fuentes por intento. Los recuentos y conclusiones relevantes se indican aquí.

Los deadlocks/timeout reales, pruebas FK de SQL sintético, inyección ACK y
controles seriales tienen clasificaciones distintas. No se atribuye a todas
las reasignaciones un 1213 que no ocurrió ni se declara libertad universal de
deadlocks. Los tamaños grandes, combinaciones no enumeradas, SQL privilegiado,
referencias externas a ManagedMediaDomain y S3 siguen sin prueba específica.
Los manifests son fixtures de esquema; no existe cobertura de un writer c3.

No se cierra E6 de direct Cup deletion/regeneración/c3 ni ninguna política
DE-1/DR-1/DE-2/DM-1/DM-2/DM-3. Se conservan 256M, runner oficial, ADR-062/063,
historia/digests y servicios protegidos. **LOCAL ONLY / NOT DEPLOYABLE. NO-GO
para cerrar C1.2-C mientras C12C-H1 HIGH siga abierto.**

### Recuentos definitivos y verificación

417 casos: **416 PASS y el HIGH fallido**, 833 workers con CONNECTION_ID distintos
en esa ejecución, 412 esperas reales observadas. Las identidades completas están
en `case-matrix.json` y los snapshots/SQL/comandos en `races/focused-final-02/`.
La misma matriz se repite dentro de `full-final`; no se duplica su recuento para
afirmar más escenarios distintos.

- 372 carreras con operaciones de producción: 371 satisfactorias y la pérdida
  de media reproducida. Incluyen fixtures permanentes sintéticos, sin atribuir
  a esos fixtures un writer c3 inexistente.
- 36 carreras físicas con SQL sintético: 32 aristas FK y cuatro ciclos de
  transferencia no operacional. No se presentan como endpoints deportivos.
- Cuatro carreras con pérdida de ACK inyectada; no equivalen a pérdida de red real.
- Cinco controles sin espera: cuatro solicitudes ya commiteadas y el caso LOW-5.

441 llamadas E6 DELETE con exactamente un BEGIN: 112 respuestas 204, diez 404,
211 redirects 302, 93 conflictos 409 y quince 500 JSON. Los 302 incluyen éxitos
y errores Blade; no se contabilizan todos como success. Treinta diagnósticos
técnicos (API/Blade): 26 rolled_back y cuatro commit_uncertain inyectados,
todos correlacionados con su incidente. Los otros outcomes siguen cubiertos
por la regresión B de inyección; no se declaran reproducidos físicamente en C.
El capture nativo de la matriz conserva los 30 incidentes, incluidos los 18
ScopeIntegrityException de FK/reasignación. No hay retry destructivo.

Los statements de workers registran 24 errores 1451, ocho 1213, 28 errores 1452
y cuatro 1205. Se conservan los SHOW ENGINE INNODB STATUS y las identidades de
víctimas; los 1213 se distinguen entre writer real y transferencia sintética.
El 1205 mantiene activo el PDO al fallar el statement y termina con la unidad
E6 completamente revertida. Los SQL/actores no se infieren de un simple errno.

Runtime observado en workers: MariaDB 11.4.10-MariaDB-ubu2404, PHP 8.2.32,
memory_limit 256M. Pint --test y lint de los doce PHP de tests PASS. Se contrasta
SHA-256 de todas las fuentes fuera de docs antes/después de foco, regresión y
suite completa con los archivos finales. Producción, tests previos, esquema,
runner, configuración y ADR-062/063 se contrastan con el HEAD inicial.

El cierre preserva `file-inventory.json`, `verification.json`, `race-summary.json`,
`case-matrix.json`, `operations-summary.json`, `versions.json`, las FK observadas,
el hallazgo `finding-C12C-H1.json`, los incidentes nativos correlacionados y copias
de los quince archivos finales en `final-sources/`. El manifest con SHA-256
incluye comandos, logs, exits e intentos fallidos. El histórico B de 220
artefactos se verifica y no se reescribe para incorporar C.

La evidencia HTTP concurrente de writers se concentra en pago y cuatro rutas de
generación; los demás competidores usan sus servicios o métodos de controlador
reales. Los DELETE sí recorren kernel API/Blade. No se atribuye cobertura HTTP
concurrente a todas las rutas deportivas, SPA o CSRF; su regresión previa se
mantiene. No se cualifica el destino posterior de un generador con Referer a un
contenedor ya desaparecido. Otras intercalaciones, tamaños grandes, S3 y c3
siguen sin acreditarse por estas ejecuciones.

La suite completa **no pasa**: su único fallo activo reproduce C12C-H1 HIGH,
igual que el foco. No se elimina, omite ni debilita. C1.2-C queda ejecutado
localmente pero **NO cerrado, pendiente de auditoría independiente y NO-GO para
su aprobación** hasta resolver el defecto mediante el bloque separado.

## G0.3 E6-C1.2-C-M1 — Corrección de portadas compartidas

**LOCAL ONLY / NOT DEPLOYABLE. Auditoría diferencial independiente superada:
M1 GO; C1.2-C GO WITH CONDITIONS para cierre LOCAL. Pendiente un único commit
local C1.2-C + M1, no ejecutado en este cierre documental.**
Baseline `develop @ 8ddc37404bb4c1bd9485ceaa6066778596b6be97`, índice vacío.
Los doce PHP C y sus tres documentos estaban pendientes al iniciar M1;
coincidían byte a byte con el inventario final C. Auditoría independiente de
Claude leída íntegramente; NO-GO previo por C12C-H1 HIGH. C-L1…C-L6 y la
corrección acotada de ambos caminos están en doc39 §28.

### Pruebas nuevas y preservadas

- `ManagedCompetitionMediaOwnershipTest`: 81 casos secuenciales MariaDB con
  filesystem local real y objetos responsive. 42 combinaciones de entidad
  Season/Championship/Category × sustitución/retirada × siete supervivientes
  (seis dominios, más News con soft delete). Comprueba preservación y warning
  con huella sin clave en claro. Incluye claves exclusivas, último propietario,
  DELETE directo Category compartido/exclusivo y exclusiones exactas.
- Dieciocho casos de error SQL en esa clase: SIGNAL 1644/1213/1205 durante la
  consulta de propietarios, en los tres writers y los tres DELETE protegidos.
  No se presentan como deadlocks/timeouts físicos. Comprueban rollback,
  compensación de la subida nueva, cero COMMIT, clave antigua y conjunto físico
  intactos, y ausencia de reintento destructivo. Los writers conservan sus
  reintentos no destructivos existentes para errores reconocidos de concurrencia.
- Cinco casos Category DENY/DEFER, rollback, rollback no confirmado y ACK incierto,
  con PDO real e inyección controlada. No se confunden con pérdida real de red.
- `ManagedCompetitionMediaConcurrencyTest`: 24 carreras nuevas con clave legacy
  compartida, subida real y DELETE API/Blade; ambos órdenes, los cinco pares
  raíz/propietario ancestrales de C y DELETE directo Category. Dos procesos/PDO,
  espera InnoDB observada, snapshot independiente y archivos reales. La Season
  superviviente mantiene el objeto antiguo; una subida perdedora compensa su
  conjunto nuevo y no publica éxito. Un DELETE ganador limpia sólo claves
  elegibles tras COMMIT.
- `AncestorMediaConcurrencyTest` original completo y C12C-H1 permanecen sin
  modificaciones; se repiten también los borrados enfrentados y toda la matriz C,
  incluidos 1213/1205 reales y deduplicación ancestral con propietarios externos.
  El test H1 corregido no se elimina, omite ni debilita.

Los casos secuenciales reutilizan sólo soporte de observación C, sin convertir
su uso en prueba multiproceso. Los spies de filesystem delegan a almacenamiento
local real y registran cada delete, estado físico PDO y nivel transaccional.
Se guardan consultas, exclusiones, propietarios, warnings, estados RC/RR,
commits/rollbacks, snapshots independientes y hashes de objetos. Las carreras
conservan los logs y CONNECTION_ID de cada worker y los INNODB_LOCK_WAITS.

### Evidencia e intentos

Registro histórico de C1.2-C-M1. Los resultados incluyen la reproducción
original, controles de rollback/commit y carreras de portadas compartidas.

| Intento | Resultado y alcance |
| --- | --- |
| `h1-original-01` | Test C12C-H1 original corregido: 1 PASS / 59 aserciones, exit 0; reproducción y expectativas intactas. Utilizó una versión anterior de ManagedMediaOwners.php; no sustituye las ejecuciones finales con fuentes estables (M1-L2). |
| `sequential-01` | 23 PASS / 58 fallos / 239 aserciones, exit 2. Error de fixtures nuevos: attributesToArray omite atributos ocultos y el modelo recién creado no había releído defaults. Se corrige el payload del test, sin cambiar expectativas ni producción para ocultarlo. |
| `ownership-and-shared-races-02` | 102 PASS / 3 fallos / 2.551 aserciones, exit 1. Las 24 carreras compartidas pasan; la inyección 1205 usaba un texto no reconocido por el detector Laravel y no provocaba el retry esperado. Se usa el mensaje MariaDB real, manteniendo la aserción. El helper y el formato cambiaron durante este intento intermedio; no se usa como acreditación de fuentes finales (M1-L2). |
| `focused-final-01` | 522 PASS / 30.402 aserciones / 335,89 s, exit 0. Los 417 casos C y 105 M1 pasan; H1 original conserva el objeto superviviente con ambos COMMIT confirmados. |
| `regression-final-01` | 2.227 PASS / 25.729 aserciones / 273,58 s, exit 0. E6 B/C1.1-C/M1, participantes/retiradas, Stage 2, HTTP y multimedia, incluidos los 105 M1 repetidos. |
| `full-final-01` | 4.492 PASS / 67.722 aserciones / 695,00 s, exit 0. Ejecución exacta interna `bash backend/scripts/run-tests.sh`, sin filtros ni cambios de configuración; wrapper persistente añade observación FK de sólo lectura. |

El foco final materializa 881 workers/PDO distintos y 436 esperas InnoDB
observadas. De ellos, los 24 casos nuevos aportan 48 workers y 24 esperas; los
81 casos secuenciales no se cuentan como carreras. Hay además cinco controles
seriales originales C. Se reproducen los ocho 1213, cuatro 1205, 24 errores
1451 y 28 errores 1452 originales, con sus assertions de rollback intactas.
Los 30 incidentes técnicos originales se correlacionan con el log del servidor.

Se verifican 245 estados de lectura de propietarios sobre el CONNECTION_ID
del llamador, sin FOR UPDATE. `read_states.isolation` y el agregado
`ownership_read_isolations: REPEATABLE-READ` proceden de `@@tx_isolation`:
informan del **aislamiento de sesión**, no necesariamente del aislamiento
efectivo de la transacción. E6 establece READ COMMITTED para la siguiente
transacción mediante SET TRANSACTION; INNODB_TRX confirma que la unidad E6
utiliza realmente READ COMMITTED. M1-L1 identifica una etiqueta imprecisa de
la evidencia, no un defecto transaccional. Se corrige la interpretación
documental y se mantiene intacta la evidencia histórica.

Foco, regresión y suite completa usan las mismas **1.575 fuentes fuera de docs**,
contrastadas antes/después y con el árbol final. PHP de pruebas 8.2.32, MariaDB
11.4.10-MariaDB-ubu2404 y memory_limit 256M. Host de lint PHP 8.3.6; no se
confunde con el runtime del runner. Pint --test de los seis PHP M1, lint y
git diff --check PASS, exit 0. Se verifican intactos los doce PHP C y los
43.886 artefactos históricos. Inventario final: 21 archivos pendientes,
seis modificados y quince nuevos; nueve afectados por M1, incluidos los tres
documentos ya pendientes de C. Índice vacío y HEAD inicial sin cambios.

El foco y la suite completa tienen las mismas 522 identidades de caso PASS;
ambas conservan 881 workers y 436 esperas. La regresión repite los 81 casos
secuenciales y las 24 carreras nuevas (48 workers, 24 esperas). H1 conserva
su objeto antiguo con la referencia superviviente vigente y ambos COMMIT
confirmados. **C12C-H1 corregido y validado por la auditoría diferencial
independiente; no eliminado ni omitido.** No se altera el HIGH histórico de C. Los 30 incidentes
de cada matriz completa se correlacionan con sus logs nativos; los warnings
de retención usan huellas, sin clave en claro. Las herramientas ejecutadas
persisten en M1, con hashes, timestamps y comandos; no dependen de /tmp.

`file-inventory.json`, `final-sources.json`, copias `final-sources/`,
`verification.json`, matrices por ejecución, diagnósticos, observaciones FK y
`finding-C12C-H1.json` M1 apuntan a la evidencia histórica inalterada. El
manifiesto M1 `manifest.json` y su `manifest.sha256` sellan también los fallos
intermedios. **M1 GO; C1.2-C GO WITH CONDITIONS para cierre LOCAL**, según los
dictámenes independientes comunicados por el usuario. No quedan BLOCKER, HIGH
ni MEDIUM en este bloque ni correcciones obligatorias de código. La configuración oficial
256M, runner, Stage 2, generadores, esquema, revisiones/digests, contratos HTTP,
ADR-062/063 y lifecycle no se modifican. No se afirma protección de avatares,
S3 ni alias creados por SQL privilegiado; no se cierran D07–D10, c3 ni políticas
DE-1/DR-1/DE-2/DM-1/DM-2/DM-3. Permanecen DM-2 como prerrequisito de c3,
despliegue previamente autorizado de c2/c2b, validación del almacenamiento
de producción y los demás gates documentados. LOCAL ONLY / NOT DEPLOYABLE.

### Cierre documental tras auditoría diferencial independiente

La decisión es agrupar C1.2-C y M1 en **un único commit local**, por dependencia
entre la reproducción C12C-H1 y su corrección; no se ejecuta Git de escritura.
Se mantienen C-L1…C-L6 y los LOW heredados de B, con los seguimientos y límites
descritos en doc39 §§26.7, 28.3 y 28.5. El cierre documental no es una nueva
ejecución de pruebas ni amplía la matriz cualificada.

Los cuatro LOW **M1-L1…M1-L4, no bloqueantes**, se detallan en
[doc39 §28.5](39-competitive-history-deletion-guards.md#285-cierre-documental-c12-c--m1-tras-auditoría-diferencial).
M1-L1 precisa la interpretación del aislamiento; M1-L2 conserva la trazabilidad
del helper intermedio y M1-L3 distingue las ediciones documentales concurrentes
de las fuentes ejecutables estables. Las ejecuciones finales revalidan la
corrección completa, sin regresión identificada por esos hechos. M1-L4 conserva
el contrato de claves nuevas, la retención conservadora de huérfanos y los
límites de dominio/almacenamiento: leer los propietarios Avatar/News/Sponsor no
incorpora esta comprobación a sus lifecycles. No se amplía la garantía a SQL
privilegiado, referencias externas ni S3.

Se contrastan por SHA-256 los **1.064 archivos PHP** con las fuentes selladas
M1, incluyendo producción y pruebas; las fuentes auditadas permanecen idénticas.
Los tres documentos se actualizan después del sellado: las copias y hashes
documentales de los manifiestos describen su versión histórica y no se
regeneran para incorporar este cierre. Se conservan intactos los **43.886
artefactos C** y **22.983 artefactos M1**, incluidos manifiestos, logs, snapshots,
fallos intermedios y fuentes. No se reescribe ninguna evidencia histórica.

## E6 D07-D10-B0 — Plan de pruebas aprobado, no ejecutado

**2026-11-24. FASE EXCLUSIVAMENTE DOCUMENTAL. LOCAL ONLY / NOT DEPLOYABLE.**
Baseline `develop @ 596a5aa2e49314206d62343352ae5cd288bac3a0`, limpio antes
de editar. Contrato, fuentes externas verificadas y hallazgos:
[doc39 §29](39-competitive-history-deletion-guards.md#29-e6-d07-d10-b0--contrato-documental-y-decisiones-ratificadas).
DP-1…DP-8 están **APROBADAS PARA IMPLEMENTACIÓN LOCAL** (2026-11-24). DP-7
autoriza sólo las adaptaciones acotadas de la tabla siguiente, sin eliminar
aserciones ni modificar evidencias históricas. Las pruebas siguientes no se han
adaptado ni ejecutado en B0; no hay PASS nuevo ni auditoría de implementación.
Las evidencias C1.2-C/M1 conservan sus fuentes, resultados y límites históricos.

### DP-7: inventario de adaptaciones aprobadas

| Prueba / soporte | Casos identificados y aceptación futura |
| --- | --- |
| ResultRevisionRegenerationFailureTest::test_fk_rejection_is_not_disclosed_and_rolls_back_regeneration_or_deletion | Cuatro operaciones: league, cup, delete-cup y finals. Pasar del 1451 funcional al rechazo E6 anterior al primer DELETE. Exigir cero DELETE intentados/ejecutados, snapshot idéntico, dos revisiones, spare intacto y ausencia de success/SQL visible. Conservar semifinales validadas en finals. Mantener la prueba de 1451 ajeno y sus expectativas técnicas. |
| Su DB::listen | Reemplazar sólo la instrumentación incompatible con QueryExecuted por captura PDO del harness, sin listener de aplicación. No perder el conteo de DELETE reales ni confundir rechazo de prerrequisito por listener con rechazo histórico. Acreditar que se alcanzó el preflight E6 esperado. |
| AncestorGeneratorBoundaryConcurrencyTest, revision | 24 casos: 8 Liga y 16 Copa. Sustituir QueryException 1451 por rechazo histórico tipado tras rollback confirmado, cero COMMIT/DELETE y before==after. La raíz puede propagar dominio sin wrapper SQL; observar rollback físico, no inventar un tipo nuevo del coordinador. |
| Misma clase, manifest | 24 casos: **sólo 8 Liga** pasan de ok a rechazo de procedencia DP-1. **Conservar los 16 éxitos Copa** (cup-regenerate-preparatory y cup-delete), con manifest de Liga ajeno intacto y ancestro denegado. No hay writer c3 ni procedencia de Copa en estos fixtures. |
| Misma clase, after_ancestor_disappearance | Cuatro casos existentes League/Cup × Championship/Season, de 302 genérico a 404 estándar si se aprueba DP-4. Mantener cero COMMIT, rollback y ausencia de filas parciales/success. Añadir cobertura específica de Category ausente, D09 y D10; no atribuirla a esos cuatro casos. |
| VenueOccupancyConcurrencyTest + tests/Support/VenueOccupancyRaceWorker.php | generate_league/generate_cup/generate_cup_finals no pueden ejecutarse en la DB::transaction envolvente ni con SET previo del worker. Procesos raíz y barrera PDO interna antes del COMMIT; conservar disputa de pista, slots, bloqueo real y rollback. No alterar ramas de otros writers por comodidad. |
| CompetitionWithdrawalWriterConcurrencyTest + tests/Support/CompetitionWithdrawalWriterRaceWorker.php | Las ramas league/cup no admiten beginTransaction/RR previo del padre/worker. Ejecutar generación como raíz independiente y pausar dentro mediante PDO. Conservar: Liga excluye retirado y genera los 3 partidos del fixture; Copa rechaza la retirada; generación primero caduca preview. El resto de writers conserva ambient donde su contrato lo permite. |

§11.3 de doc39 ya no declara VenueOccupancyConcurrencyTest «intacto»: se
conservan sus garantías, pero se propone adaptar expresamente el harness.
Aprobar DP-7 no ejecuta ninguna adaptación: cada una se realiza en su bloque
autorizado (B2 Copa, B3 Liga). Pruebas que también ejecutan D08–D10 y no
figuran en la tabla (doc39 §29.9) son regresión sin cambios; adaptarlas exige
ampliación expresa. No eliminar pruebas,
no suavizar integridad, no bypass ambient ni excepción para DB::listen.

### Pruebas funcionales futuras por decisión

- DP-1: D07 sin genesis, con sólo genesis, manifest con/sin fixtures y
  observación con genesis; generación inicial/regeneración, categoría afectada
  al final del lote y genesis de categoría fuera del campeonato. Denegación
  del lote con cero DML destructivo; fixtures/procedencia intactos. Lectura
  `preparatory` obtenida en la raíz, sin JSON ni cambios de lector/evaluador.
- DP-2: D08/D09 con manifest de Liga y Liga jugada retenidas; D10 con
  semifinales validadas y revisadas retenidas. Mantener D09 sin veto global de
  retirada y el veto de generación D08/D10. Integridad discordante en Liga
  retenida sigue rechazándose conservadoramente, sin llamarla historia borrada.
- DP-3: motivos coexistentes (oficial + historia; error existente + revisión;
  error existente + genesis). Oficial primero, lectura histórica antes de
  helpers peligrosos y mensajes existentes antes de denegación E6/procedencia
  cuando puedan evaluarse sin destruir. Capacidad posterior al DELETE sólo
  tras ALLOW/gates, con rollback completo y texto existente; no invertir locks.
- DP-4: ausencia tras binding/espera y modelo/ID correctos, sin genérico,
  success ni recreación. D07 con Championship vivo puede generar las restantes
  categorías o fallar por falta de categorías, sin 404 falso.
- DP-5/DP-6: 1062 real del índice de ocupación con rollback confirmado y texto
  específico; 1062 de otro índice, 1213/1205, 1451/1452 inesperados, fallos de
  rollback/compensación/restauración, logger fallido y los cinco outcomes.
  Ningún conflicto de dominio oculta incertidumbre ni COMMIT confirmado con
  fallo posterior. Sin nuevo contrato API ni renderer global.
- DP-8: preparar y verificar todo el grafo, User con HasApiTokens/Notifiable,
  relaciones/pivote del ranking, boot antes/después, eventos de lectura,
  creación/guardado/eliminación y hooks desconocidos. Veto Round::delete,
  diferencia |M|/|R| y alta no persistida abortan; E6 siempre raíz exclusiva.
  Esos fallos se inyectan como pruebas negativas: no se autorizan callbacks
  operacionales que los prerrequisitos deban rechazar.

### Carreras reales y límites de aceptación futuros

Reutilizar la disciplina de AncestorRaceTestCase/AncestorConcurrencyPdo de
C1.2-C, sin editar sus fuentes históricas salvo allowlist expresa del bloque.
Procesos PHP independientes con Laravel arrancado por worker; PDO/PID/
CONNECTION_ID distintos y observer independiente. Barrera posterior al
statement real; antes del release exigir INNODB_LOCK_WAITS con requester,
blocker, tabla, índice, modos y clave, más aislamiento efectivo INNODB_TRX.
Un sleep, readiness o @@tx_isolation de sesión no prueba la carrera ni RC.

Obligatorias: D07–D10 contra resultados/validación/reset, reportes, propuesta
y confirmación de reprogramación, retirada, oficializar/reabrir, DELETE
Category/Championship/Season, cambio de slug, altas de entrada/inscripción/
equipo y pistas entre campeonatos; D07/D07 y combinaciones D08/D09/D10.
Ambos órdenes alcanzables; no imponer conflicto si dos operaciones pueden
serializar éxitos ni inventar 404 de Category viva en un segundo D09 vacío.
La inversión Category → Championship de slug está demostrada previamente,
pero sus víctimas frente a los generadores integrados deben observarse de
nuevo. Exigir deadlock 1213 y timeout 1205 reales, aborto completo, sin retry.

Observer registra estado antes, durante y después; SQL, alcance autorizado,
BEGIN/COMMIT/ROLLBACK, registros del manager y estado físico/Laravel al salir.
Fallo entre primer/último DELETE e INSERT debe conservar el conjunto completo
si rollback es confirmado. Las pérdidas de ACK inyectadas se etiquetan como
tales, nunca como corte real de red. No hay callback deportivo post-COMMIT
operacional ni writer c3 que pueda darse por ensayado mediante estos fixtures.
Grandes volúmenes, grafos cruzados e índices secundarios son complementarios.
Reapertura sin oficial, retirada prohibida por Copa, reparenting operacional
inexistente de Category y cálculos read-only no son carreras exitosas reales.

Cada bloque futuro conserva evidencia persistente fuera de Git y /tmp:
comandos, versiones, hashes de fuentes antes/después, stdout/stderr, exits,
intentos fallidos, snapshots, SQL y esperas por identidad de caso; auditoría
independiente y condición de cierre propias. Runner Docker/MariaDB aislado y
256M permanecen. B0 sólo comprueba integridad de informes, alcance del diff,
coherencia y git diff --check; no ejecuta ese runner, tests, migraciones ni SQL.

## E6 D07–D10-B1 — Componentes locales no conectados

**Registro histórico del B1 inicial.** El bloqueo DP-5 y la auditoría pendiente
de este apartado quedaron superados por la corrección DP-5 y el dictamen
GO WITH CONDITIONS; el estado actual y sus condiciones están en el apartado
«Auditoría independiente y corrección M1» al final y en doc39 §30.8.

**2026-11-26. LOCAL ONLY / NOT DEPLOYABLE.** Baseline completo
`develop @ f72f43753c5b60531adb3a3595c99d5d53f775bd`, índice y árbol inicialmente
limpios. Autorización expresa limitada a los seis nuevos PHP de doc39 §29.8
y a sus seis documentos de seguimiento. Implementación y auditoría del grafo:
[doc39 §30](39-competitive-history-deletion-guards.md#30-e6-d07d10-b1--prerrequisitos-y-respuestas-sin-conexión-operacional).
**B1 parcial: DP-5 BLOQUEADO / NO-GO de cierre.** Auditoría independiente
pendiente; D07–D10 no están conectados con E6.

### Matriz ejecutada y naturaleza de las pruebas

| Casos | Evidencia / límite |
| --- | --- |
| A–C | Preflight positivo de Liga con locks reales de Championship/Category/Round/GameMatch/entradas/Venue; Copa con ranking real de individuales/equipos, User, autorizaciones y Pivot. HasApiTokens/Notifiable presentes, cero tokens/notificaciones y conexiones E6 verificadas. CategoryEntryWithdrawal participa al construir la subconsulta de elegibilidad. |
| D–G | 55 combinaciones de eventos (retrieved/booting/booted en 13 clases y creación/guardado/actualización/baja en Round/GameMatch), observer after-commit, wildcard, boot callback, scope, relación dinámica, macro, hook de SQL, StatementPrepared y resolver extranjero rechazados antes de BEGIN; dispatcher original restaurado. |
| H–I | Ambient Laravel y PDO conservan su trabajo y transacción; el preflight no consume callbacks staged ni se ejecuta dentro de E6. RateLimiter con cache database preparado sobre la Connection original fuera de E6. |
| J/R | Raíz E6 real y PDO con inyecciones tras DELETE, antes de rollback y tras COMMIT; callback afterCommit fallido inyectado para committed. not_started conserva ambient. El estado físico/Laravel se registra antes del cleanup del test. No fue un corte de red ni un callback deportivo existente. |
| K–M | Lookups exactos con lock y ausencia real de Championship/Category; causa tipada e identidad requerida producen ModelNotFoundException y renderer estándar 404. Una relación genérica, causa de integridad, ID ajeno o incertidumbre no producen 404. Wrappers aislados cubren recuperación/rechazo del tipo. |
| N | Contrato aislado del mensaje seleccionado por el caller: oficial, deportivo, histórico de sustitución/eliminación y procedencia diferenciados. No ejecuta todavía el orden DP-3 completo ni casos de coexistencia desde generadores. Catálogo de mensajes constantes y parámetros numéricos revisado; mensaje privado o SQL previo recibe técnico. |
| O | Dos 1062 físicos sobre game_matches_venue_occupancy_unique: QueryException original y traducción existente dentro de E6. Ambos rolled_back/e6_connection y causa única, pero sólo el original conserva prueba del índice; la traducción recibe ahora texto técnico por falta de prueba. BEGIN=1, COMMIT=0, rollback ACK=1, PDO=false/nivel=0 al salir y observer independiente sin alta parcial. Un tercer caso físico con rollback fallido inyectado conserva rollback_unconfirmed. |
| P | 1062 físico de unicidad de categories con nombre del índice de ocupación dentro del slug, sin y con traducción: ambos quedan técnicos en el adaptador final. La traducción produce el mismo tipo sin previous que el conflicto legítimo y bloquea DP-5. No se usa SQL interpolado para identificar el índice. |
| Q | SIGNAL controlado 1213/1205/1451/1452 en raíz real y clasificación tras rollback. **No son carreras físicas B1.** La regresión E6 ejecuta además sus escenarios InnoDB físicos existentes. Origen no atribuido no se presenta como ocupación ni causa histórica. |
| R–S | Wrappers aislados con compensación, restauración, rollback adicional y múltiples causas impiden recuperación de dominio. Fallo real inyectado del logger conserva outcome e incidente, colecciones saneadas en fallback y cero SQL/paths privados. |
| Persistencia | Contratos directos para retorno vetado de Round::delete, rowCount PDO real en baja correcta, conteos discordantes, altas Round/GameMatch vetadas/no persistidas y rollback real tras DELETE parcial. No simulan generadores ya instrumentados. |
| T | Fuentes de controladores/generadores/concern y todos los demás PHP previos idénticos a HEAD; suites actuales ejecutadas sin adaptar expectativas. Las carreras de generadores existentes conservan su contrato previo, no acreditan integración E6 futura. |

Las pruebas nuevas son ScheduleGenerationPrerequisitesTest y
ScheduleMutationResponseTest; sólo usan ScheduleMutationFaultPdo como soporte
nuevo. No hay endpoint temporal, bypass de preflight ni cambios del runner.
No se desactivan eventos globalmente. Las inyecciones tardías de eventos que
vetan escrituras son pruebas negativas separadas de las extensiones que el
preflight rechaza operacionalmente.

### Ejecuciones, correcciones y fuentes

| Ejecución / artefacto externo | Resultado |
| --- | --- |
| focused-initial | 21 PASS / 1 fallo / 118 aserciones, exit 1. Expectativa equivocada del test: el fallo inyectado desde PDOStatement tras DELETE se envuelve por Laravel y E6. Corregida la aserción, sin tocar el coordinador. |
| focused-02 | 92 PASS / 351 aserciones / 3,44 s / exit 0. Intermedia. |
| focused-03 | 107 PASS / 382 aserciones / 3,96 s / exit 0. Intermedia. |
| focused-final-01 | 108 PASS / 384 aserciones / 3,80 s / exit 0. Aún anterior a la ampliación final de fallback/lifetime. |
| focused-final-02 | 109 PASS / 396 aserciones / 3,79 s / exit 0. Anterior al hallazgo físico de ambigüedad; no es evidencia de cumplimiento DP-5. |
| regression-final | **2 fallos / 2.847 PASS / 54.166 aserciones / 598,21 s / exit 1**. Timeout de production lock boundary en dos datasets previos de AncestorDestructiveConcurrencyTest; fuentes intactas. Anterior al cierre conservador DP-5. |
| physical-ambiguity-probe | **1 fallo / 3 aserciones / 0,70 s / exit 1**: 1062 físico ajeno traducido indebidamente a ocupación. Conservado como impedimento DP-5. |
| focused-safe-final | **112 PASS / 404 aserciones / 4,18 s / exit 0**. Adaptador conservador; cumplimiento DP-5 no acreditado. |
| regression-safe-final | **904 PASS / 6.972 aserciones / 72,80 s / exit 0**. Fuentes conservadoras; E6/oficiales/Stage 2/generadores y repetición PASS de los dos datasets fallidos, sin cambios de expectativas. |
| full-final | **4.604 PASS / 68.127 aserciones / 719,80 s / exit 0**. Suite oficial completa con fuentes conservadoras, MariaDB aislada y 256M originales. |
| quality-safe-final | Pint sobre los seis PHP, php -l y git diff --check: exit 0. |

Comandos completos en cada `.command`; stdout, stderr, exit y tiempo en archivos
separados. Las ejecuciones de tests usan `bash backend/scripts/run-tests.sh`,
MariaDB Docker aislada y la configuración **original 256M**. Entorno de tests:
PHP **8.2.32**, MariaDB **11.4.10-MariaDB-ubu2404**; Laravel **12.69.0**, Sanctum
**4.3.1**. Lint/Pint local con PHP 8.3.6. No se ejecuta RefreshDatabase sobre
desarrollo ni se modifica esquema/migraciones/runner.

Los logs B1 registran errorInfo y SQL del 1062 físico, causa y source E6,
BEGIN/COMMIT/rollback, estado PDO/Laravel y resultados de preflight. En
rollback_unconfirmed el test limpia después la transacción física que E6 no
pudo confirmar: esa limpieza **no se atribuye** a un rollback exitoso de E6.
commit_uncertain de ACK perdido está inyectado después de un COMMIT físico
exitoso; el observer confirma la persistencia sin que el adaptador afirme éxito.

Evidencia persistente propia:
`D07-D10-B1/` (referencia histórica). Los informes Codex/Claude del
paquete original conservan sus SHA-256 aprobados. `snapshot-safe.py` comprueba
allowlist, HEAD/rama/índice y byte a byte todos los archivos previos fuera de
los seis docs; registra hashes de **2.643 PHP** (repositorio y fuentes
Laravel/Sanctum), comparados antes y después de las pruebas finales.
El primer soporte externo usó un nombre de snapshot que colisionaba con el
metadato temporal del registrador; se conserva el intento y las versiones
corregidas, cuyos inventarios usan `.sources.json` separado. Ninguna evidencia
de otro bloque fue sobrescrita. El manifiesto SHA-256 final y copias revisables
permiten verificar el paquete fuera de Git y de /tmp.

**Límites:** sólo componentes B1. Sin carreras nuevas de generadores integrados,
DP-1, wiring de ausencias, integración de conteos reales, adaptación DP-7,
B2–B5, c3 o despliegue. El preflight depende de los detalles internos y fuentes
selladas enumerados en doc39 §30.2; actualizar Laravel/Sanctum/PHP exige nueva
auditoría. A-H1 sigue OPEN/PENDING de implementación B3.

El parche externo `DP5-proposed-v3-NOT-APPLIED.patch` es una propuesta textual
no aplicada: dos archivos existentes fuera de allowlist para preservar la
QueryException en una propiedad tipada y reconocer el índice del driver, más
el ajuste del adaptador y sus tests B1 ya permitidos. Sólo supera dry-run; requiere autorización y pruebas
propias. No se usa como evidencia de corrección implementada. La versión v1
con previous es obsoleta por su impacto potencial en handlers legacy.

La primera regresión amplia conserva dos fallos de barrera en
`request-championship-delete-api` y `league-regenerate-season-writer-api`
de AncestorDestructiveConcurrencyTest: `Bounded wait expired: production lock
boundary`, sin segundo worker ni espera acreditada. Sus 522 casos se extrajeron
a `races-regression-final/` con 434 esperas y dos fallos. La repetición focal
de ambos datasets en regression-safe-final pasó; no se atribuye por ello una
corrección al harness intacto ni se borra la ejecución fallida.

La versión intermedia del adaptador que confiaba en el tipo traducido se
conserva en `intermediate-before-ambiguity/ScheduleMutationResponse.php`,
reconstruida byte a byte y contrastada con el sello anterior al hallazgo:
SHA-256 `dcb38ea711c67290019d103783c06d7f3dafe5a08a285484225f0618ec02aa44`.
Es evidencia histórica refutada, no fuente ejecutada por la validación final.

La suite completa final supera también los 522 casos de evidencia ancestral
sin fallos; las dos incidencias de barrera de la primera regresión no se
reprodujeron. Este PASS no resuelve DP-5: la expectativa del camino traducido
en los tests finales acredita el fallback técnico conservador, no la
recuperación del mensaje de ocupación exigida por el contrato completo.

### E6 D07–D10-B1 — Corrección DP-5 autorizada

**2026-11-27. LOCAL ONLY / NOT DEPLOYABLE.** Allowlist ampliada por el usuario
a `VenueOccupancyService` y `VenueOccupancyConflictException`, más ajustes del
adaptador y de `ScheduleMutationResponseTest`. Solución y límites en
[doc39 §30.7](39-competitive-history-deletion-guards.md#307-dp-5--corrección-autorizada-con-ampliación-de-allowlist).
Los párrafos B1 anteriores que declaran DP-5 bloqueado conservan su contexto
histórico.

| Caso verificado (MariaDB física salvo indicación) | Resultado |
| --- | --- |
| 1062 real de ocupación, crudo y traducido dentro de E6 | rolled_back/e6_connection; la traducción conserva `databaseCause` con su PDOException y errorInfo idéntico al del driver, `getPrevious()` nulo; mensaje de pista; clasificación `occupancy_confirmed`; BEGIN=1/COMMIT=0/rollback=1, PDO y nivel Laravel a 0; observer sin alta parcial. |
| 1062 de `categories` con el nombre del índice o un sufijo `for key '…'` falso en el slug, crudo y traducido | `conflictFrom()` nulo; la traducción relanza la QueryException original; texto genérico de rollback; `other_constraint`. |
| UNIQUE homónima en otra tabla (texto del driver idéntico) | El traductor legacy, sólo con prueba del driver, sigue tipándolo (límite documentado); el adaptador lo rechaza por `schema_mismatch`. |
| Esquema instalado | El nombre designa sólo la UNIQUE de `game_matches` sobre las tres columnas, en orden. |
| Transacción ambiental o fallo de la consulta de esquema | `schema_unverified`, texto genérico, sin filtrar el mensaje inyectado. |
| Información de driver insuficiente o incoherente (sin PDOException, sin errorInfo, otro SQLSTATE/errno, prefijo de otra tabla, texto añadido o no analizable) | Nunca ocupación. Una causa tipada fuera de la rama 1062 atribuida tampoco. |
| Causa física genuina bajo not_started/rollback_unconfirmed/commit_uncertain/committed (wrapper aislado; no alcanzables físicamente con un 1062) | Prevalece el mensaje del outcome; sólo rolled_back limpio recupera la pista. El caso físico de rollback fallido inyectado sigue en rollback_unconfirmed. |
| Consumidor `HandlesScheduleMutationErrors` con la causa traducida real | Conserva el mensaje de pista. |
| Filtración | Sesión, flash y cabeceras sin SQL, `Duplicate entry`, índices, tablas, rutas, trazas ni la clasificación interna. |

| Ejecución | Resultado |
| --- | --- |
| focused-red-before-fix | **13 fallos / 36 PASS / 221 aserciones / 3,20 s / exit 2**. Pruebas nuevas contra el código previo: reproduce la traducción indebida del 1062 ajeno y la ausencia de causa/esquema. Fase roja conservada. |
| focused-01 / focused-02 | 49 PASS / 398 y 406 aserciones / exit 0 (02 añade las aserciones de clasificación). |
| quality-01 | Pint, php -l, git diff --check, sin espacios finales; UTF-8: exit 0. |
| regression-01 | **1.088 PASS / 8.429 aserciones / 77,80 s / exit 0**: B1, E6, oficiales, generadores, ocupación, reprogramación, resultados y conflictos. |
| full-01 | **1 fallo / 4.614 PASS / 68.339 aserciones / 705,51 s / exit 1**. `Bounded wait expired: InnoDB wait 1490 -> 1489` en AncestorDestructiveConcurrencyTest `cup-delete-history-championship-delete-api`. El volcado muestra la espera esperada ya presente (1490 bloqueado por 1489 en la PK de championships) y el escenario termina en 409 de dominio sin error SQL: no atraviesa el código modificado. Conservado. |
| race-repeat-01 | 16 PASS / 1.236 aserciones / exit 0: los 16 datasets cup-delete del test, incluido el fallido, con espera acreditada. |
| full-02 | **4.615 PASS / 68.368 aserciones / 756,52 s / exit 0**, 256M originales; 522 casos ancestrales sin fallos. |
| focused-b1-final | **123 PASS / 645 aserciones / 4,16 s / exit 0** (ambos tests B1). |

Entorno: PHP 8.2.32, MariaDB 11.4.10-MariaDB-ubu2404, Laravel 12.69.0, runner
Docker aislado. Evidencia propia, sin sobrescribir B1:
`D07-D10-B1/DP5-correction/` (referencia histórica) (comandos,
stdout/stderr, exits, tiempos, hashes de árbol antes/después, carreras
extraídas y manifiesto). El sello de árbol confirma que sólo cambian los
cuatro archivos autorizados además de la documentación.

### E6 D07–D10-B1 — Auditoría independiente y corrección M1

**Registro histórico de M1, anterior a H-1. Estado vigente: cierre conjunto
B1+H-1 al final de esta sección y doc39 §30.9.**

**2026-11-27. GO WITH CONDITIONS para commit LOCAL**, según la auditoría
independiente de Claude, leída íntegramente antes de modificar fuentes:
`galotxas_D07-D10_B1_auditoria_independiente_20261127.md`, SHA-256
`6a5215f84d902cba72d55827390f8d4b48adab47292ba7f1cbcf797388df4bab`.
Ese dictamen inicial no auditaba las fuentes M1 posteriores. La auditoría
diferencial posterior validó **M1: GO** y diagnosticó M3; la auditoría H-1
validó su corrección ancestral. Fuentes y hashes completos en doc39 §30.9.
Registro de condiciones M1–M3 y
L1–L8 en [doc39 §30.8](39-competitive-history-deletion-guards.md#308-b1--auditoría-independiente-corrección-m1-y-condiciones-de-cierre).
**LOCAL ONLY / NOT DEPLOYABLE.** Sin commit, wiring de generadores ni B2–B5.

M1 modifica una sola línea de `VenueOccupancyService::isOccupancyViolation`:
retira `(?:game_matches\.)?`. Permanece el formato ER_DUP_ENTRY completo
anclado y no prefijado, PDOException original/errorInfo idéntico, SQLSTATE y
errno estrictos; conserva databaseCause, esquema instalado, cinco outcomes,
compatibilidad legacy y fallo cerrado. No se modifica el adaptador ni E6.

**Pruebas nuevas y reforzadas, sin eliminar aserciones previas:**

- Contraprueba física con una UNIQUE literalmente llamada
  `game_matches.game_matches_venue_occupancy_unique` en otra tabla de fixture.
  Antes de M1 producía VenueOccupancyConflictException aunque la comprobación
  del nombre exacto en el esquema original seguía positiva; después produce
  QueryException/PDOException intactas y `other_constraint`, sin datos técnicos
  en sesión, flash o cabeceras. Sólo DDL aislado de fixture, con DROP en finally;
  no hay migración ni cambio de esquema versionado.
- Caso sintético del mismo prefijo con SQLSTATE/errno equivalentes: rechazo.
- Los dos casos de conflicto físico real, crudo y traducido, añaden aserciones
  de la clave final exacta **sin prefijo** y de `@@lc_messages = en_US`.
  errorInfo, lenguaje, versión, conexión y estado transaccional se conservan
  en el log. Se mantienen los homónimos sin prefijo, bindings/sufijos falsos,
  errores ajenos, causa original, compatibilidad legacy y outcomes existentes.

| Ejecución diferencial M1 | Resultado |
| --- | --- |
| red-m1 | **2 fallos / 9 aserciones / 0,86 s / exit 1**, físico y sintético. Se ejecutan contra la regex auditada anterior a M1. Fuente exacta previamente copiada y sellada. |
| focused-b1 | **124 PASS / 674 aserciones / 4,30 s / exit 0**. Ambos tests B1 completos; se conservan todas las pruebas anteriores. |
| regression | **1.089 PASS / 8.458 aserciones / 76,18 s / exit 0**. Ocupación física/consumidores, E6, resultados oficiales, Stage 2 y generadores anteriores, sin adaptar sus expectativas. |
| full | **2 fallos / 4.614 PASS / 68.337 aserciones / 695,71 s / exit 1**, en dos barreras del harness antiguo detalladas abajo. Runner oficial completo con 256M originales. |
| repeat-boundary | **1 PASS / 33 aserciones / 1,53 s / exit 0**. Una repetición del dataset `cup-regenerate-preparatory-manifest-season-writer-api`, con una espera InnoDB acreditada. |
| repeat-ready | **1 PASS / 34 aserciones / 1,47 s / exit 0**. Una repetición de `test_real_blade_generator_after_ancestor_disappearance_has_no_partial_rows_or_false_success#0`, con una espera InnoDB acreditada. |
| full-02 | **2 fallos / 4.614 PASS / 68.338 aserciones / 686,45 s / exit 1**. Expiran `InnoDB wait 898 -> 897` y `InnoDB wait 1661 -> 1660`; ambas esperas constan en sus volcados. Mismas fuentes PHP y memoria 256M. No hubo tercera suite en aquella tanda; la cualificación conjunta posterior B1+H-1 figura abajo. |
| quality-pre-tests | Pint de los dos PHP M1, lint PHP y git diff --check: exit 0; Pint no introduce cambios adicionales. |
| quality-final | Pint --test y lint de los ocho PHP B1, git diff --check y UTF-8/LF/sin espacios finales de los 14 archivos: exit 0. No altera las fuentes selladas. |

**M2 OPEN.** Formato ER_DUP_ENTRY en inglés con `lc_messages=en_US`,
verificado únicamente en MariaDB **11.4.10-MariaDB-ubu2404**. No se acreditan
otros idiomas ni versiones, no se cambia la configuración del servidor ni se
amplía el parser. La regresión de experiencia ante otro formato es un riesgo
conocido que falla en cerrado; documentarlo no lo resuelve. PHP de ejecución
8.2.32 y memoria 256M registrados; lint/Pint local con PHP 8.3.6.

**M3 — diagnóstico histórico, corregido en el harness ancestral por H-1.** En la
primera suite DP5-correction se declaró expirado el plazo **configurado de 8 segundos**
`InnoDB wait 1490 -> 1489` del dataset
`cup-delete-history-championship-delete-api`. El diagnóstico sí mostró la
espera física: 1490 pidiendo X en la PK de championships, id=1, bloqueado por
1489 detenido en la barrera posterior al lock de categories. worker-0 terminó
con 409 y rollback; worker-1 hizo COMMIT. No hubo efectos parciales indebidos.
El diagnóstico inicial no determinó el mecanismo. La auditoría diferencial
M1/M3 lo demostró después: los deadlines usaban `microtime(true)` y el reloj
de pared discontinuo del host WSL2 causaba falsas expiraciones. Las cinco
expiraciones reconstruidas duraron **0,41–0,76 s monotónicos**, no ocho.
No se demuestra el origen específico de los saltos, incluida la hipótesis
Hyper-V. H-1 conserva los plazos y corrige el reloj de decisión; su cierre
auditado y commit se registran abajo. N1/H-2 sigue separado para otros archivos.

Los **16 datasets** de DP5-correction/race-repeat-01 se ejecutaron **una vez
cada uno**. **No son 16 repeticiones del caso fallido**: ese dataset participó
una vez en aquella tanda. Aquel PASS sin corrección no cerraba M3. Lo cierra
la corrección ancestral H-1 y su auditoría; los logs fallidos siguen conservados.

**Cuatro expiraciones de M1, de la misma familia M3 que el caso histórico DP-5.**
`AncestorGeneratorBoundaryConcurrencyTest` agotó `production lock boundary`
en `cup-regenerate-preparatory-manifest-season-writer-api` y `worker ready`
en `test_real_blade_generator_after_ancestor_disappearance_has_no_partial_rows_or_false_success#0`.
En ambos volcados no consta espera InnoDB. En el primero sólo llegó a lanzarse
worker-0, que terminó con COMMIT, sin error SQL registrado ni transacción abierta. En el
segundo, worker-0 terminó con HTTP 204/COMMIT y worker-1 con HTTP 302/rollback,
ambos sin error SQL registrado ni transacción abierta. Estas observaciones no acreditan
las aserciones finales de carrera, que no se alcanzaron en esas ejecuciones.
La auditoría diferencial posterior demostró el mecanismo M3 común; se
preservan los fallos y no se clasifican automáticamente como ruido.
Las repeticiones dirigidas se registran por separado, una por dataset; una
suite posterior correcta no borra estas incidencias. El cierre depende de
H-1 corregido y auditado, no de repetir la suite sin corregir el reloj.

M1/full-02 registra además fallos en
`AncestorDestructiveConcurrencyTest::test_production_writer_and_ancestor_http_delete`
(`confirm-season-writer-blade`) y en
`AncestorGeneratorBoundaryConcurrencyTest::test_regeneration_and_direct_cup_boundary_preserve_revisions_or_permanent_manifest`
(`cup-regenerate-preparatory-manifest-season-delete-api`). En sus dos volcados
sí aparece una espera InnoDB; expiran respectivamente `898 -> 897` y
`1661 -> 1660`. La auditoría posterior acredita también aquí una falsa
expiración del plazo de 8 s por el mecanismo de reloj de pared.
Los workers del primero terminan en COMMIT y HTTP 302/rollback; los del
segundo en HTTP 409/rollback y COMMIT, sin transacciones abiertas en ninguno.
Las aserciones finales de carrera no se alcanzan y los resultados posteriores
no permiten declararlas acreditadas en aquellas ejecuciones. Los registros
se conservan individualmente, con mecanismo común M3. La cualificación vigente
procede del árbol combinado B1+H-1 corregido, con todos esos escenarios PASS.

El verificador auxiliar `review-differential` falló inicialmente al buscar los
diagnósticos físicos sólo en stderr del runner: Docker los había canalizado
a stdout. Se conservan su código, exit 1 y traceback; `review-differential-02`
lee ambos flujos y pasa sin cambiar PHP de aplicación ni pruebas. No es un
fallo de una prueba funcional ni se elimina del paquete de evidencias.

**LOW conservados, sin cierre implícito por documentación:** L1, correlación
sin identidad de objeto entre databaseCause y latch E6; L2, lectura posterior
information_schema sin timeout de sentencia (MDL es riesgo inferido, no
reproducido); L3, fallo de esa lectura no registrado y límites de Monolog al
normalizar databaseCause; L4, estados actuales corregidos al dictamen, sujetos
a comprobación diferencial; L5, fuente exacta de la fase roja DP-5 no sellada
(sólo acotada por tree-before/tree-mid); L6, diagnóstico de integridad no
diferenciado; L8, outcome comunicado dependiente de la frontera correcta.
El informe no enumera L7 y no se inventa resolución para él. La nueva fase
roja M1 sí se sella antes de ejecutar, pero no subsana retrospectivamente L5.
Los CRLF preexistentes de docs/00 y docs/08 quedan intactos, fuera de alcance.

Evidencia diferencial propia, sin sobrescribir originales:
`D07-D10-B1/M1-20261127/` (referencia histórica). Incluye la copia de
la auditoría y su hash, inventario de entrada, copias y hashes de fuentes de
entrada/rojo/final, comandos, stdout/stderr, exits, versiones, diff exacto y
manifiesto. Se exige identidad de todos los PHP con el sello anterior a las
validaciones finales y se verifica el alcance diferencial (dos PHP y seis
docs). Los demás PHP B1, los componentes protegidos y el harness permanecen
idénticos al árbol auditado de entrada.

Resultado histórico al terminar M1: **GO WITH CONDITIONS para comprobación
diferencial**, con aquellas suites sin validar. La auditoría diferencial
posterior dio **M1: GO**. La reparación ancestral H-1 se autorizó, implementó,
auditó y commiteó; su suite conjunta aceptada figura en el cierre siguiente.
Los manifiestos originales se verifican también al cierre: 1.260 entradas B1
y 1.135 de DP5-correction, exit 0. El sello final contrasta los **2.643 PHP**
con el sello previo a las pruebas; inventario y manifiesto en la carpeta M1.

### E6 D07-D10-B1 — H-1 reloj monotónico y cierre documental conjunto

**2026-11-28. H-1 CERRADO; M-A corregido documentalmente. GO para commit
local exclusivamente de B1. LOCAL ONLY / NOT DEPLOYABLE.** Estado canónico,
límites e informes independientes con sus SHA-256 completos en
[doc39 §30.9](39-competitive-history-deletion-guards.md#309-b1--cierre-documental-tras-h-1-monotónico).
H-1 reloj monotónico no es el gate de dominio A-H1 ni los hallazgos H-1 de
bloques anteriores de este documento.

Baseline verificado: `develop @ b324d008654048b0183416c8a7ee73d34075b7a3`,
`test(competition): use monotonic deadlines in E6 ancestor race harness`;
índice vacío. Ese commit contiene exclusivamente los dos archivos Support
AncestorRaceTestCase/AncestorRaceWorker y el nuevo Unit/AncestorRaceClockTest.
Sus tres hashes coinciden con los auditados y con el árbol vivo. El commit
H-1 ya existe; el commit B1 de 14 rutas lo realizará el usuario.

**Fuentes de evidencia contrastadas, sin tests ni SQL en esta fase.**
En `D07-D10-B1/` (referencia histórica) existen:

- `galotxas_D07-D10_B1_auditoria_independiente_20261127.md`, SHA-256
  `6a5215f84d902cba72d55827390f8d4b48adab47292ba7f1cbcf797388df4bab`:
  GO WITH CONDITIONS inicial B1/DP-5.
- `galotxas_D07-D10_B1_auditoria_M1_M3_20261127.md`, SHA-256
  `aedb6a22fa6c54be7614ecfe34d0f569cbacd555152e7a9496e65fbffad60e02`:
  M1 corregido y validado GO; mecanismo M3 demostrado para los cinco fallos.
- `galotxas_D07-D10_H1_auditoria_independiente_20261128.md`, SHA-256
  `84971b44d99666d1225e796487121ce3704c513bb3cc58178338977dcbace177`:
  GO para commit local H-1; acepta esta cualificación conjunta y exige M-A.

Los directorios originales B1, `DP5-correction/`, `M1-20261127/` y
`H-1-monotonic-clock/` (referencia histórica) permanecen íntegros:
SHA256SUMS verifica 1.260, 1.135, 1.267 y 1.503 entradas, respectivamente.
El manifiesto H-1 tiene SHA-256
`74e918df93730969a67577df79fb2d43d05442f7fa68024128a89b54e790892f`.
Se contrastan `verification-results.json`, `tested-source-identity.json`,
`full.stdout`, `full.exit`, `timings-full.json`, `H-1-source-hashes.json` y
los hashes B1 de `M1-20261127/source-hashes.json`.

| Verificación sobre fuentes finales B1+H-1 | Resultado conservado |
| --- | --- |
| H-1 determinista | **21 PASS / 109 aserciones / 0,47 s / exit 0**: +12 s no expira prematuramente; −12 s no alarga; 8,08 s monotónicos expiran; éxito sólo con predicado cumplido; estado de relojes aislado por llamada. |
| Cinco escenarios históricos | **15 ejecuciones PASS**, tres reales por cada escenario, con una espera InnoDB cada una. Hubo 16 intentos de runner por el fallo de arranque previo a PHPUnit. |
| Regresión del harness ancestral | **417 + 105 = 522 PASS / 30.402 aserciones**, con **436 esperas físicas**. Incluye las 10 clases Ancestor*/ManagedCompetitionMedia* y 81 casos secuenciales de ownership. |
| Foco B1 | **124 PASS / 674 aserciones / 3,99 s / exit 0**. |
| Regresión ampliada B1/E6 | **1.089 PASS / 8.458 aserciones / 75,73 s / exit 0**; consumidores, oficiales/Stage 2 y generadores anteriores sin nuevas expectativas. |
| Suite oficial conjunta | **4.637 PASS / 68.506 aserciones / 688,45 s / exit 0**, runner oficial y **256M originales**. Una sola ejecución completa tras H-1; 522 casos ancestrales correctos y 436 esperas InnoDB. |
| Calidad H-1 ya ejecutada | Pint, lint PHP y diff --check: PASS. |

El PASS de 4.637 corresponde al **árbol combinado B1+H-1**, aceptado por la
auditoría independiente. No acredita una ejecución independiente de B1 ni
del estado intermedio sin B1. Se verificó la identidad de 2.644 PHP antes/después
de 21 ejecuciones finales; el código B1 y H-1 actual conserva esos bytes.
Por ello esta fase documental no repite la suite ni ejecuta SQL/migraciones.

**M3 ancestral corregido.** `hrtime(true)` decide los deadlines de 8/2/18 s,
con los sondeos de 150/10 ms originales. Se mantienen consultas de observación,
requisito de espera física, CONNECTION_ID/procesos, locks, aislamiento,
lock_wait_timeout, rollback/COMMIT y aserciones. Pared sólo diagnostica.
La suite tiene **3.959 mediciones**, todas `satisfied` con predicado verdadero;
**22 mediciones** registran `clock_discontinuity`. Un salto puede aparecer en
varias mediciones y otros saltos transitorios pueden omitirse si no hay una
muestra intermedia. El conteo no es exhaustivo ni significa 22 saltos
independientes. No se demuestra el origen Hyper-V ni cuál reloj es exacto.

Se conservan la fase roja inicial y `red-legacy-sealed`: reproducción aislada
equivalente del helper anterior, con programa y copia sellados antes/después
en la segunda. No es el nuevo test ejecutado contra la API vieja. Las pruebas
2/18 s ejercitan el mecanismo; los valores reales de los callers se acreditan
por código y mediciones. La escritura `wait_timings` en finally puede producir
un fallo de E/S visible; el acoplamiento del worker al testcase queda como
LOW. No se declaran subsanados estos límites por documentarlos.

**Incidencia LOW de infraestructura:** `historical-F3-03` salió con 1 al
arrancar MariaDB, antes de que existiera el contenedor test/ejecutara PHPUnit.
Los eventos Docker y el intento fallido permanecen conservados; el runner
eliminó el contenedor y faltó su log interno. Causa desconocida; no se atribuye
al reloj ni a N3. Se retomaron sólo cuatro ejecuciones pendientes, todas PASS;
son 15 ejecuciones históricas correctas en 16 intentos. No hubo repetición
indiscriminada de la suite completa.

**Riesgos abiertos:** M2 (formato ER_DUP_ENTRY de MariaDB 11.4.10 con
`lc_messages=en_US`), R1 LOW (índices deliberadamente anómalos), N1
(**otros 24 archivos**, 16 tests y 8 workers, con plazos de pared; H-2 pendiente
antes de B4 y límite de futuras cualificaciones globales), N2 (Symfony
Process/stop dependen de pared) y N3 (timeout InnoDB ante saltos sin
caracterizar). N1 es separado de M3 ancestral ya corregido. L1–L6 y L8 se
conservan en doc39 §30.8, sin inventar L7. A-H1 sigue OPEN para B3.
**D07–D10 todavía sin integración E6; B2–B5 no implementados ni autorizados.**

**Comprobación documental y de inventario.** Permanecen las 14 rutas B1:
ocho PHP (cinco de producción y tres de tests) y seis docs. Antes de editar,
14/14 coincidían con los hashes M1. Tras esta fase, los ocho PHP B1 conservan
esos hashes y las tres rutas H-1 coinciden con sus hashes auditados/commit.
Sólo se modifican doc39, doc05 y CURRENT_STATE; docs 01/04/06 conservan sus
hashes y registros anteriores. El estado vigente se centraliza en estos tres
documentos autorizados. Se comprueban `git status -sb`, índice vacío,
inventario exacto, diff --check, referencias existentes, hashes, UTF-8 y LF.
No hay cambio de PHP, tests, harnesses, E6, esquema ni comportamiento funcional.
El árbol B1 continúa sin commit; el usuario hará el commit y la decisión de
traspaso tras dejarlo limpio. LOCAL ONLY / NOT DEPLOYABLE.

## P-1 — Custodia y generación de evidencias derivadas

La [política de W2](39-competitive-history-deletion-guards.md#316-gate-w2-y-riesgos-residuales)
conserva las condiciones técnicas de P-1/P-2 y el alcance de los controles
pendientes. P-1C fue un cierre documental, con emisión y extracción heredadas
sin corregir. Los capturadores históricos podían publicar salida cruda y
sobrescribir derivados. El siguiente ensayo que lo necesite debe demostrar
privacidad y conservación de la prueba con controles adecuados a la salida
real, sin reconstruir el expediente histórico.

## A0-RG — Protección local del runner

**A0-RG y A0-RG-C: cierre como implementación sintética auditada (2026-12-03),
incorporado al baseline `8e95e3e` (2026-12-04), sin despliegue. LOCAL ONLY / NOT
DEPLOYABLE.** A0-R permanece detenido. A0-RG-Q y el contrato A0-R2 siguen
pendientes; HIGH-1 permanece abierto y P2-2, W2–W6 y B2–B5 bloqueados.

### Auditorías del cierre sintético

Referencias en la raíz externa P-2, sin copiar ni modificar los informes:

- Auditoría independiente de implementación A0-RG:
  `qualification/A0-RG-review/A0-RG-auditoria-independiente-20261203.md`;
  SHA-256 `68db81761204d35dc9bfae5770fded8aa58a36ae32dfc2c6d4d2449edf54e4d6`.
- Auditoría independiente diferencial A0-RG-C:
  `qualification/A0-RG-C-review/A0-RG-C-auditoria-independiente-20261203.md`;
  SHA-256 `4e10edd66290bdad7e34d48fe740847b533e51b63957b61a8de5774ffae7c3e8`.

La diferencial confirma RGI-M1/M2/M3 resueltos, sin BLOCKER/HIGH/MEDIUM nuevos,
y preservación de RGA-H1 a H4. Su GO WITH CONDITIONS permite el cierre
sintético y un commit local posterior por el usuario: A0-RG-F aplica las
cuatro notas de A0-RG-review §14.B.4, recogidas por la diferencial en §9 y
§13.B.1 (RGC-L5). No se repiten pruebas en este cierre documental. El
gate está incorporado al baseline citado. El controlador posterior mantiene
su propio ciclo de revisión y checkpoint; no hay GO operacional ni autorización
para reanudar A0-R.

El runner requiere `/usr/bin/python3` con biblioteca estándar y **`/usr/bin/bash`**:
el gate hace exec de esa ruta absoluta, no del primer bash de PATH. La
portabilidad acreditada se limita al entorno Linux/WSL auditado con esos
intérpretes y primitivas; no se garantiza otro layout o sistema operativo.
Si falta `/usr/bin/bash` o no es ejecutable, el cuerpo no arranca; se requiere
provisión y cualificación del entorno, no un fallback implícito (RGI-L6).
También requiere Linux con
`flock(2)` y `fdinfo` verificable. Toda invocación usa `-I -B`; no se consulta
PYTHONPATH/sitecustomize ni se genera bytecode. La ruta de control es
`$HOME/.local/state/galotxas-test-stack-control/`: HOME debe coincidir con
`getpwuid(geteuid()).pw_dir`, ser absoluto/canónico y pertenecer al usuario.
XDG_STATE_HOME no la cambia. Apertura por descriptores de directorio,
O_NOFOLLOW, modos privados y comprobación dev/inode tras adquirir el lock;
no se reparan permisos preexistentes ni se borra `stack.lock`.

`bash backend/scripts/run-tests.sh [argumentos]` conserva argumentos, stdio,
TTY, selección, build y protocolos deportivos. El gate adquiere antes del
trap y de cualquier Compose; exec conserva PID y grupo de primer plano.
Los clientes Docker heredan la descripción bloqueada. El helper `test`
independiente adquiere el mismo lock; el anidado verifica su OFD en
`/proc/self/fdinfo`, sesión vigente y generación del supervisor, sin llamar
flock sobre el FD heredado. Variables de entorno solo transportan punteros,
no autorización. La rama e2e del helper y compose-isolation-guard.sh conservan
su política y comportamiento.

A0-RG-C corrige RGI-M1: inmediatamente antes de exec se restaura SIG_DFL para
SIGPIPE y SIGXFSZ (también SIGXFZ si existe), que CPython ignora al arrancar.
No se cambian SIGINT/SIGTERM, traps, grupo, terminal ni FD heredado. Las otras
operaciones del gate no cambian sus disposiciones; los inventarios lanzados
con subprocess ya usan su restauración predeterminada. Se comprueba SigIgn
real después del exec en Bash y en el cliente doble previo a arrancar Python.

El bloqueo del cliente no prueba el cierre del contenedor. Antes de admitir
se observan contenedores, redes y volúmenes mediante proyecciones sin logs,
credenciales, entorno ni argv. Un recurso cualificado, una atribución dudosa,
un ordinario activo o un estado no terminal impiden comenzar. Los residuos
ordinarios detenidos y correctamente atribuidos pueden reconciliarse sin
borrarlos; el siguiente cleanup ordinario sigue pasando por el guard.
`reconcile` nunca ejecuta down/stop/rm ni recupera automáticamente cualificados.

Operaciones desde la raíz, solo cuando esté autorizado inspeccionar el Docker
local que utiliza el operador:

```bash
/usr/bin/python3 -I -B backend/docker/test-stack-gate.py inspect
/usr/bin/python3 -I -B backend/docker/test-stack-gate.py reconcile
```

`inspect` no crea directorios/archivos ni modifica estado o recursos Docker.
Sondea el lock sobre una OFD independiente: si está libre lo conserva durante
la observación para obtener una instantánea coherente, y lo cierra al terminar;
si está ocupado no espera. No altera archivos ni recursos Docker. La lista de titulares es orientativa si
/proc restringe procesos del mismo UID: `holder_attribution_complete=false`
impide interpretar cero clientes identificados como ausencia de clientes.
El hecho kernel de lock ocupado sigue siendo independiente de esa lista.
La salida es una observación temporal, no autorización de limpieza.
**Nota RGI-L8:** si inspect encuentra el lock libre, lo retiene durante hasta
tres consultas de inventario de 20 s cada una (hasta 60 s). Una admisión
concurrente puede devolver 75/LOCK_BUSY aunque no haya runner ejecutándose.
Con un titular que persiste estado, inspect puede observar ATOMIC_PENDING
transitorio mientras el lock está ocupado; no prueba corrupción permanente
ni autoriza borrar estado/lock. Este comportamiento no se modifica en A0-RG-F.

`reconcile` adquiere exclusivamente el lock, verifica esquema, supervisor con
PID/starttime/boot y recursos. Solo pasa a IDLE con hechos suficientes; puede
retirar un `.next` propio no comprometido tras las comprobaciones pertinentes.
Estado incompatible o atribución insuficiente permanecen rechazados. No se
recupera borrando estado/lock: identificar el problema con inspect, obtener
intervención autorizada por IDs si subsisten recursos, y repetir reconcile
cuando hayan cesado los productores. Un estado corrupto sin predecesor
verificable requiere revisión y autorización específica, no una eliminación
manual propuesta como atajo.

Códigos del gate: 64 uso; 70 error interno acotado; 73 ruta/archivo/control no
conforme; 75 LOCK_BUSY antes de cualquier llamada Docker; 76 observación
incompleta o recuperación necesaria; 78 capacidad/esquema/transición inválida.
Se imprime categoría y fase, sin traceback. El mismo número devuelto por el
hijo conserva su procedencia en el estado (`result`, `cleanup`, `reason`).
Daemon inaccesible produce 76; antes el fallo aparecía desde el guard.

Se preserva r no cero del cuerpo aunque falle cleanup; cleanup fallido con
r=0 produce 1. Un fallo de protección después de un r=0 impide PASS. El
cleanup inicial fallido no se reintenta automáticamente desde EXIT: queda
INCOMPLETE y requiere reconcile. El guard rechazado antes de limpiar no
provoca down. Un BACKEND_TEST_COMPOSE_PROJECT_NAME explícitamente vacío se
rechaza con 1/PROJECT_INVALID; ausente conserva galotxas-test. INT/TERM/HUP
conservan 130/143/129. Desde A0-RG-C (RGI-M2), el resultado del cuerpo no decide
por sí solo el cierre: cleanup cero e inventario independiente vacío permiten
COMPLETED con result original y reason=INTERRUPTED. La siguiente admisión
ordinaria vuelve a observar recursos, sin exigir reconcile por esa interrupción.
Cleanup fallido o recursos presentes mantienen INCOMPLETE; observación no
verificable mantiene ERROR. Cleanup cero solo no acredita ausencia. Esto no
convierte una cancelación en éxito de PHPUnit ni recupera estados cualificados.
El helper directo que no acredita un cleanup cero permanece cerrado (RGI-L3,
fuera de estas correcciones). Bash espera al cliente foreground antes de
ejecutar su trap, sin reenviar por duplicado señales del terminal.
SIGKILL deja estado no terminal y el cliente conserva el lock mientras viva.

Pruebas del gate (no invocan Docker real ni PHPUnit):

```text
/usr/bin/python3 -I -B backend/docker/test-test-stack-gate.py --work-root <directorio-efímero-privado-autorizado>
```

La prueba exige un destino autorizado ya existente. Genera copias/dobles y
fixtures exclusivamente efímeros y los retira al terminar. Las rutas alternativas
son inyección interna de la API de pruebas; la CLI productiva no ofrece flags
ni variables para cambiar o desactivar el lock. Los dobles comprueban orden y
causa exacta, OFD heredada y rechazo cruzado, incluyendo dos runners normales,
helpers directos/anidados y titulares cualificados simulados. Las pruebas pty
incluyen tcsetattr, stdin/stdout/stderr, TOSTOP, Ctrl-C y comparación sintética
con el flujo baseline. SIGKILL conserva el lock del cliente sobreviviente;
la reconciliación exige nuevas observaciones.

Resultados de implementación: matriz sintética y kernel/pty local, con causas
exactas y controles positivos. A0-RG-C conserva los 48 métodos originales y
añade pruebas M1/M2. RGI-M3 cambia RG08/RG27 a fixtures privados independientes
con estado ausente, válido, INCOMPLETE y corrupto: ejercitan effective_home,
openat, permisos y flock/fdinfo reales mediante inyección de dependencias solo
de pruebas. No abren ni adquieren el lock operacional del usuario, y no borran
ni restauran su state.json. La suite se ejecuta en orden normal e inverso;
los identificadores históricos de los dos métodos se conservan. La CLI del
gate sigue sin permitir otra ruta o desactivar el bloqueo.
La verificación A0-RG-C completa 54 pruebas en cada orden (normal e inverso),
con exit 0, cero fallos/errores/omisiones y estado operacional sin cambios.
Las 17 comprobaciones originales del guard más dos nuevas se prueban con un
doble de Compose (19); no equivalen a su ejecución con el cliente real.
RG11/RG26 (contrato cualificado), RG20 (matriz A0-R2), RG28/RG30 (Docker real)
y RG29 (regresión PHPUnit) permanecen NOT_RUN en sus alcances completos.
Las entregas externas A0-RG y A0-RG-C son independientes y conservan sus propios
inventarios; A0-RG-C registra el delta, resultados y retornos de ambas secuencias.
La auditoría diferencial ya acredita esas correcciones en alcance sintético;
no valida operación real. Docker real y PHPUnit siguen NOT_RUN para esta
cualificación; los resultados históricos de otras suites no los sustituyen.

### Limitaciones conocidas aceptadas del cierre sintético

RGC-L1 a RGC-L4 permanecen sin corrección funcional:

- **RGC-L1:** la restauración incondicional a SIG_DFL diverge del baseline si
  el invocador ya ignoraba SIGPIPE; CPython no permite reconstruir esa
  disposición previa. Se acepta esta desviación en el alcance auditado.
- **RGC-L2:** antes de armar el cleanup, el campo cleanup=0 puede significar
  «no ejecutado», no «ejecutado correctamente». En esa ruta la readmisión
  depende de los inventarios final y de admisión; no hay prueba nueva de esa
  interrupción temprana. No se presenta el campo cero como prueba suficiente.
- **RGC-L3:** con interrupción y recursos restantes, INCOMPLETE puede conservar
  reason=INTERRUPTED, ocultando RESOURCES_REMAIN. Estado y rechazo 76 son
  correctos, pero esa precedencia diagnóstica y su aserción siguen pendientes.
- **RGC-L4:** RG08/RG27 validan fixtures, no la cadena del home operacional
  real; esta se comprobará en RG29 autorizado. Los nombres históricos
  RG08_real_HOME, RG27_real_control_location y RG06_then_record_incomplete se
  conservan y no describen literalmente todos los alcances/estados actuales.

RGC-L5 se atiende documentalmente en A0-RG-F: remedio de permisos/symlinks y
tabla frente a código en [doc13 §24](13-docker-environment-isolation.md#24-a0-rg--control-local-del-stack-de-tests),
dependencia de Bash y efecto de inspect en esta sección y doc13. No implica
corregir funcionalmente RGI-L7/L8 ni los demás LOW pendientes de integración.

La protección es cooperativa y local al usuario, máquina y distribución.
Antes de cada uso cualificado habrá que excluir runners de otras ramas o
checkouts aún sin gate, Compose manual, otros UID, Windows y otras WSL que
compartan Docker Desktop. 0700/0600 no restringe root/Docker. Deben cualificarse
aún el CLI real (herencia de FD y auxiliares), TTY Docker y regresión ordinaria
antes de depender operacionalmente de esta implementación. No hay GO de
A0-R, cierre de HIGH-1 ni evidencia física de carreras por estas pruebas.

## A0-RG-O1-C — Corrección del controlador

**2026-12-04. LOCAL ONLY / NOT DEPLOYABLE. Sin Docker activo autorizado.**
Los archivos `backend/docker/qualify-test-stack-gate.py` y
`backend/docker/test-qualify-test-stack-gate.py` conservan seis contratos y
la integración con el gate real. Son herramientas locales de cualificación;
no sustituyen al runner ni acreditan ejecución Docker, Compose o PHPUnit.
La receta y frontera se detallan en [doc13 §25](13-docker-environment-isolation.md#25-a0-rg-o1-c--controlador-y-candidato-a-smoke-exclusion).

La auditoría independiente O1-I-r2 de 2026-12-04, SHA-256
`08dcc4eba60a6a5e09d0d441359cda57b5df92f6dfa532d998d31e329ac639cf`,
detectó atribución tardía de procesos (B-1), doble limpieza (H-1), comparación
TTY después de restaurar (H-2), test dependiente de HEAD fijo (H-3) y ausencia
de frontera de namespace (H-4). El diseño O1-D sigue siendo diseño, con los
seis escenarios Docker NOT_RUN.

Correcciones locales:

- B-1: sonda privada con `Control.acquire`, `holders` y fdinfo originales
  antes de cualquier creación Docker en herencia, supervisor-kill y recovery.
  Atribución incompleta produce `2/PROC_ATTRIBUTION_INCOMPLETE`. `exclusion`
  no exige esa capacidad global; conserva las observaciones incompletas.
- H-1: el cuerpo posee la limpieza normal. El observador espera cuerpo y
  liberación de OFD antes de cualquier transferencia; no reintenta una
  tentativa fallida. ID completo y recibo siguen siendo obligatorios.
- H-2: captura de termios antes del fork, comparación antes de restaurar y
  comprobación independiente después. La mutación deliberada se detecta.
- H-3: `test_58` aplica la política a un snapshot deliberadamente sucio con
  HEAD obtenido en ese momento; también comprueba fuente por digest. No
  depende de que el checkout real siga sin commit. Las pruebas de Git/HOME
  ejercitan sus fronteras específicas, sin atribuirles rechazos de namespace.
- H-4: referencia externa fija del servicio Windows WSL para Ubuntu; fallo o
  desajuste devuelve 78. Los fixtures privados solo se inyectan por API de
  pruebas; la CLI operacional carece de bypass de namespace, home o daemon.
- Contexto consultado sin override de host y Engine cotejado por ID/endpoint;
  selección Docker ambiental ambigua rechazada. La retirada no depende de
  comparar relojes host/daemon. INT/TERM del observador tienen recuperación
  acotada y los cuerpos no TTY usan sesión separada.

Las pruebas usan `/usr/bin/python3 -I -B`, stdlib, gate original y primitivas
kernel/pty reales en fixtures nuevos. Solo Docker/daemon se sustituyen. La
preparación de datos de los tests de política no es un preflight ni permiso
de admisión; `Probe.execute` siempre repite el preflight. Se conservan los
63 identificadores originales y se añaden 17 comprobaciones. Los negativos
exigen categoría, fase y código propios; un rechazo anterior por otra causa
no cuenta como PASS del negativo pretendido.

Antecedente O1-I-r2: el primer intento sobre host tuvo cuatro errores de
atribución con 46 casos. La fuente final anterior de 63 casos solo se probó
en namespace privado en ambos órdenes; no se presentó una repetición host
final válida. Ese antecedente no es el resultado de O1-C.

Único candidato a primera autorización posterior: `exclusion`, cliente
`docker`, sin contenedores. El resto de escenarios permanece bloqueado por
política operacional, incluso si su modelo sintético pasa. Herencia,
supervisor-kill y recovery requieren además completar la atribución real
del host. Duración real de 20 s, arranque mínimo, CLI/plugins/auxiliares,
formatos Compose y baseline TTY fuera de `main` siguen pendientes.

Las ejecuciones sintéticas no abren/adquieren el lock operacional ni usan
su estado: comparan sus metadatos antes/después, sin restaurarlo. No se
realiza inventario Docker real en este bloque. A0-R continúa detenido,
HIGH-1 abierto, A0-R2 y A0-RG-Q sin iniciar; P2-1a, P2-2–P2-4, W2–W6 y
B2–B5 siguen sin autorización. El cierre sintético auditado permite el commit
local por el usuario tras verificar fuentes y documentación; no autoriza
smoke, cualificación operacional ni despliegue.

### Auditoría independiente O1-C y cierre documental O1-C-F

Informe de 2026-12-04 en la raíz externa relativa P-2:
`qualification/A0-RG-O1-C-review/A0-RG-O1-C-auditoria-independiente-20261204.md`;
SHA-256 `0a2307bd4eb7369c40dce8090596b4dbcc66df687cb67e403d30ebd9e4abfc25`.
Sin BLOCKER ni HIGH nuevos. Dictámenes de su §13:

| Dictamen | Alcance | Resultado |
| --- | --- | --- |
| A | B-1 y H-1 a H-4 | GO WITH CONDITIONS; corregidos en la frontera declarada, positivo real de H-4 pendiente |
| B | Cierre de implementación sintética | GO WITH CONDITIONS; se admite el host en exit 1 sin reclasificar casos |
| C | Commit local del usuario | GO WITH CONDITIONS; fuentes idénticas a las auditadas y actualización documental mínima |
| D | Smoke futuro `exclusion`/`docker` | GO WITH CONDITIONS como recomendación; requiere autorización posterior del usuario |
| E | Matriz completa de seis escenarios | NO-GO |

O1-C queda cerrado como implementación sintética auditada con condiciones.
O1-C-F cumple el registro documental y verifica integridad, sin modificar los
dos Python ni ejecutar pruebas adicionales. Los recibos siguientes pertenecen
a O1-C; no son nuevas ejecuciones de O1-C-F. Docker real sigue **NOT_RUN**.

Limitaciones MEDIUM conocidas, aceptadas para el cierre sintético y el commit,
sin atribuirles corrección de código:

- **O1C-M1:** `test_13`, `test_56` y `test_57` acoplan propiedades que no
  requieren atribución global al caso por defecto `inheritance` del rig. En
  este host se rechazan antes por `/proc`, por lo que la suite no termina con
  exit 0 y esas propiedades no quedan acreditadas aquí. Los otros cuatro
  casos rechazados sí requieren esa capacidad. No bloquea el commit ni el
  candidato `exclusion`; mantiene el NO-GO de los casos con contenedores.
- **O1C-M2:** el camino positivo real de `operational_namespace()` no está
  acreditado por una prueba o recibo que complete la comparación local en el
  host. `test_73` obtiene 78 tanto ante desajuste como ante una referencia
  inaccesible; no discrimina su causa. La referencia externa es válida frente
  al namespace privado accidental en la configuración WSL declarada, pero
  la viabilidad positiva debe verificarse mediante un `--preflight-only`
  autorizado y exitoso en el host antes de autorizar `exclusion`.

La evaluación de `SCENARIO_NOT_QUALIFIED` es tardía (O1C-L2): ocurre después
de consultas reales al daemon, `image save`, inspección del gate y, para los
casos PROC, la sonda privada. Un caso prohibido no equivale a una invocación
sin efectos. Tampoco se presupone que `--preflight-only` sea no destructivo
por su nombre: deben revisarse primero ruta efectiva, hashes, destino y
efectos previstos, y comprobarse después los efectos reales con autorización
específica. Procedimiento y frontera en doc13 §25. No se ejecuta en O1-C-F.

### Resultados O1-C sobre código final

| Vista y orden | Casos | PASS | Fallos | Errores | Omitidos | Exit |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Namespace privado, normal | 80 | 80 | 0 | 0 | 0 | 0 |
| Namespace privado, inverso exacto | 80 | 80 | 0 | 0 | 0 | 0 |
| Procesos del host, normal | 80 | 73 | 2 | 5 | 0 | 1 |

Las tres ejecuciones usan los mismos hashes finales del controlador y suite,
conservados en sus recibos. **La suite del host no está en PASS.** Sus errores
son `test_13`, `test_39`, `test_40`, `test_41` y `test_44`; los fallos son
`test_56` y `test_57`. Los siete se detienen por
`2/PROC_ATTRIBUTION_INCOMPLETE` en PREFLIGHT, sin preparar recursos ni ejecutar
la creación. Los dos últimos pretendían comprobar otros errores de limpieza:
al no llegar a su causa exacta siguen FAIL, sin alterar sus expectativas.
`test_64` registra aparte el NO-GO nativo anterior a crear; no sustituye esos
siete resultados. `exclusion` pasa en ambas vistas. Los escenarios Docker
siguen NOT_RUN y la atribución global del host no está acreditada.

Propiedades no acreditadas por esas pruebas en la vista host:

| Prueba | Propiedad que no llega a comprobar |
| --- | --- |
| `test_13_unique_identifiers_and_no_overwrite` | Nonces exclusivos y rechazo de sobrescritura de artefactos |
| `test_39_gate_real_inheritance_docker` | Herencia y cierre del cliente Docker doble bajo el gate real |
| `test_40_gate_real_inheritance_compose` | Herencia del cliente Compose doble bajo el gate real |
| `test_41_gate_real_sigkill_and_surviving_container` | Terminación abrupta, cliente reteniendo OFD y supervivencia del recurso modelado |
| `test_44_gate_real_reconcile_safety` | Inspección y reconciliación seguras de la sesión del escenario |
| `test_56_cleanup_failure_keeps_incomplete` | Fallo de retirada que conserva INCOMPLETE y RECOVERY_PENDING |
| `test_57_partial_cleanup_does_not_convert_failure_to_success` | Retirada parcial que conserva el fallo original |

Las mismas fuentes sí pasan estas propiedades en el namespace privado, con
daemon doble. Ese resultado no reemplaza la evidencia host ausente ni
acredita Docker real. La atribución completa del host sigue siendo requisito
para `inheritance`, `supervisor-kill` y `recovery`; no para `exclusion`.

La pasada de desarrollo previa tuvo 77 casos y un fallo en `test_67`: una
pty ya cerrada ocasionaba RECOVERY_PENDING y ocultaba el diagnóstico de
mutación. Se corrigió la espera de un hijo ya cerrado; una repetición dirigida
pasó cuatro casos y después se hicieron las tres suites anteriores. Ese
fallo de desarrollo permanece registrado; no es una pasada de cualificación.

Evidencias independientes y nuevas en la raíz externa relativa P-2
`qualification/A0-RG-O1-C/`: inventario previo, baseline, recibos
`private-normal`, `private-reverse`, `host`, matriz con los intentos de
desarrollo, hashes de fuentes, integridad, informe y manifiesto. No se
sobrescriben los bundles O1-I-r2 ni su auditoría. Los metadatos del control
operacional permanecen idénticos en las tres vistas; no se infiere de ello
quiescencia Docker ni exclusión Windows/otras WSL. La auditoría independiente
citada admite el cierre sintético con estos siete resultados sin PASS y las
condiciones O1C-M1/M2. No se declara cierre operacional ni se autoriza el smoke.

## A0-RG-O1-S1-C — Aislamiento de sesiones y supervisión

**2026-12-05. S1-C + M1: IMPLEMENTACIÓN SINTÉTICA AUDITADA FAVORABLEMENTE.
LOCAL ONLY / NOT DEPLOYABLE.** H1–H3 y S1CR-M1 resueltos según las auditorías
independientes citadas abajo. S1-F atendió documentalmente S1M1R-D1, sin cambiar
código ni repetir pruebas. En aquel cierre sintético, el commit y la
cualificación operacional estaban pendientes y el smoke `exclusion` estaba
**NOT_RUN**. El resultado posterior se registra en [smoke operacional S1](#a0-rg-o1-s1--smoke-operacional-limitado).
La matriz completa sigue **NO-GO**, A0-R detenido y HIGH-1 abierto. S1-F no
ejecutó Docker, Compose, controlador, gate, preflight, smoke, reconcile,
PHPUnit ni SQL.

S1C-H1 corrige la adopción de un identificador de sesión desde un snapshot sin
comparar su propietario. El controlador acredita hijo lanzado, rol, PID,
start y boot antes y después de inspect; registra `session_attested`. Si el
propietario terminó, cambió o no tiene identidad completa, no adopta la sesión.

S1C-H2 elimina la carrera entre inspect y reconcile. El controlador transmite
una expectativa `{session, owner, mode, project}` y el gate la compara dentro
del flock original. La modalidad condicionada no crea control ausente, conserva
estados ajenos y exige que `.next` sea un sucesor válido de la sesión propia.
Un transitorio corrupto/ambiguo se conserva. El inventario debe estar vacío y
el propietario muerto; no se modifican recursos Docker. El reconcile genérico
conserva su compatibilidad. Contrato y códigos en
[doc13 §26](13-docker-environment-isolation.md#26-a0-rg-o1-s1-c--recuperación-condicionada-de-la-sesión-propia).

S1C-H3 sustituye todas las llamadas alcanzables a subprocess.run con timeout
por supervisión compartida del gate: Popen, recibo de generación, pidfd,
SIGTERM a hijo propio y dos segundos adicionales de espera acotada. No hay
Popen.kill ni escalada implícita. Un auxiliar superviviente bloquea nuevas
consultas y produce AUXILIARY_*/pending_processes. Se conservan también los
recibos comunicados por el gate a través de pipes heredadas y del cuerpo Bash,
sin convertir los PIDs reportados en autoridad para señalarlos. El caso real
de prueba conserva el flock tras cerrar la copia del padre hasta liberar el
auxiliar sintético que ignora SIGTERM. No se promete terminar procesos que
no atienden SIGTERM: el resultado es pendiente y exige intervención separada.

M1 corrige la propagación del rechazo antes de registrar su diagnóstico. El
evento `reconcile` precede al error y conserva operación, sesión esperada,
resultado, código, categoría y fase auténticos. Si falla la recuperación,
`scenario_error` mantiene `recovery=PENDING` y añade `recovery_error`. Un fallo
del journal se distingue del rechazo original; un gate aceptado con journal
fallido produce `JOURNAL_WRITE_FAILED/3`, sin falso éxito ni reintento. El
contrato completo, incluido el posible efecto ya aplicado, está en doc13 §26.

Resultados definitivos auditados, con fuentes fijas y sin omisiones:

| Suite / entorno | Orden | Casos | PASS | FAIL | ERROR | Skip | Exit |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Gate, namespace privado | normal | 80 | 80 | 0 | 0 | 0 | 0 |
| Gate, namespace privado | inverso exacto | 80 | 80 | 0 | 0 | 0 | 0 |
| Controlador, namespace privado | normal | 107 | 107 | 0 | 0 | 0 | 0 |
| Controlador, namespace privado | inverso exacto | 107 | 107 | 0 | 0 | 0 | 0 |
| Controlador, host WSL2: última suite completa, S1-C | normal | 94 | 87 | 2 | 5 | 0 | 1 |
| M1, host WSL2: ejecución dirigida | normal | 13 | 13 | 0 | 0 | 0 | 0 |

El gate conserva sus 54 casos originales y las 26 incorporaciones S1-C
`test_S1C_01`–`test_S1C_26`. El controlador conserva los 94 casos anteriores,
incluidos los 80 originales y las 14 incorporaciones S1-C `test_81`–`test_94`,
con nombres y cuerpos AST sin cambios. M1 añade 13 pruebas `test_M1_01`–`13`:
107 en total, 27 incorporaciones respecto de los 80 originales. Las matrices
privadas enumeran cada nombre completo, requisito y resultado.
Los casos S1-C prueban atribución propia/ajena, pérdida de propietario,
timeout seguido de nueva admisión, identidad incompleta y cambio de estado
antes de adquirir el lock. Los rechazos verifican código/categoría/fase y
conservación de bytes/inodo/mtime/ctime de estado y transitorio. También
cubren owner vivo, recursos desconocidos/cualificados, recursos detenidos,
infraestructura ausente, PID reutilizado/desaparecido, SIGTERM por pidfd,
supervivencia, conservación del error y ausencia estática de kill implícito.
Los trece casos M1 prueban registro de éxito y rechazo, sesión y propietario
ajenos, transitorio ambiguo, owner vivo, observación fallida, códigos 73/76/78,
una sola invocación, estado ajeno intacto y fallos del journal sin falso éxito.
También verifican la causa auténtica en `RECOVERY_PENDING` y la salida técnica
segura cuando no puede escribirse el resumen.

En host persisten exactamente los siete casos históricos sin acreditar por
PROC_ATTRIBUTION_INCOMPLETE: 13, 39, 40, 41 y 44 como ERROR; 56 y 57 como FAIL
porque se detienen antes del motivo que pretendían probar. No se reclasifican
como PASS. Las catorce incorporaciones S1-C y sus casos específicos de exclusion
pasaron en la última suite completa del host. Los trece nuevos M1 pasan en
ejecución dirigida. La suite completa del host no se repite para M1 porque
preflight y `proc_capability` son AST-idénticos. No se suman ambas muestras ni
se presenta un resultado de 107 casos en host. Ninguna vista usa Docker real;
los positivos privados no sustituyen las siete propiedades host sin acreditar.

Se retienen todos los intentos de desarrollo: dos aserciones iniciales
confundían stdout con stderr del reconcile positivo; una pasada preliminar
del controlador quedó invalidada al modificarse el hash del gate durante
su ejecución y dio 2 FAIL/27 ERROR. No cuenta como regresión final ni se
sobrescribe. Las pasadas finales de S1-C, anteriores a M1, usan los mismos
cuatro Python; el ajuste que conserva el recibo del cuerpo Bash se validó
entonces en ambos órdenes y en host con 94 casos. M1 conserva esos recibos y
añade sus regresiones de 107 casos y la ejecución dirigida de 13 en host.

El usuario autorizó expresamente los SIGKILL de fixtures históricos de las
suites, exclusivamente para esas pruebas. No se usan contra procesos del
usuario ni se habilitan para exclusion operacional. No hay nuevos overrides
CLI de HOME, namespace, daemon, lock, carga o política de señales.

Evidencias nuevas y privadas en la raíz externa relativa P-2
`qualification/A0-RG-O1-S1-C/`: baseline, recibos completos, matriz, integridad,
hashes de fuentes, informe y manifiesto. Directorio 0700, artefactos 0600 y
umask 077; ejecutables de fixtures privados conservan el modo requerido por
las suites. Control real y lock mantienen metadatos; state.json y .next siguen
ausentes. Runner/helper/guard/Compose e índice Git sin cambios.

Las evidencias M1 están en `qualification/A0-RG-O1-S1-C-M1/`: 13 casos nuevos,
recibos de 107/107 en ambos órdenes, ejecución dirigida en host, delta,
integridad, informe y manifiesto. El cierre S1-F es exclusivamente documental:
no vuelve a ejecutar las pruebas ni altera estos bundles.

### Auditorías independientes y cierre S1-F

La auditoría S1-C, `qualification/A0-RG-O1-S1-C-review/A0-RG-O1-S1-C-auditoria-independiente-20261205.md`,
SHA-256 `83b577b68bed97dced5e5f924140c37fc5419cfc4682813e4aae7e5d82fe9074`,
resolvió H1–H3 y condicionó el cierre a corregir el diagnóstico S1CR-M1.

La auditoría final M1,
`qualification/A0-RG-O1-S1-C-M1-review/A0-RG-O1-S1-C-M1-auditoria-independiente-20261205.md`,
SHA-256 `cec5ffef5aac258d361768340e0b0127d5bfc58cde7d58cce6644363e995b5d3`,
dictamina **GO** para M1 y la preservación de H1–H3, y **GO WITH CONDITIONS**
para cierre sintético y commit local. La condición documental S1M1R-D1 se
atiende en S1-F mediante estos tres documentos, con los cuatro Python intactos.
Se mantienen los LOW S1CR-L1–L6 y S1M1R-L1–L6, sin nuevas correcciones exigidas,
y los siete casos del host sin acreditar. La matriz operacional sigue **NO-GO**.

Al cerrar S1-F, el preflight operacional histórico correspondía a las fuentes
anteriores y no cualificaba el código corregido. Se exigieron commit y árbol
limpio, nuevo preflight con autorización y ventana propias, y un encargo
separado para el smoke. Su cumplimiento posterior se registra a continuación;
las auditorías sintéticas y el cierre documental no autorizan nuevas
ejecuciones ni reservan ventanas.

## A0-RG-O1-S1 — Smoke operacional limitado

**2026-12-05. GO WITH CONDITIONS — PASS operacional limitado al escenario
`exclusion/docker`. LOCAL ONLY / NOT DEPLOYABLE.** Una ejecución manual real
(único journal observado en la raíz autorizada, conforme a la declaración
del usuario) de `--execute --case exclusion --client docker` utilizó el código del
commit `2c695ee2836099ca44e9f542e4f7695e01868db4`, en `develop` y con índice y
árbol limpios. No es una pasada sintética ni una cualificación completa del
gate o del runner ordinario. La evidencia no permite descartar otras
ejecuciones fuera de esa raíz.

Fuentes utilizadas, con SHA-256 verificados:

| Fuente | SHA-256 |
| --- | --- |
| `backend/docker/qualify-test-stack-gate.py` | `f63ff7a5a1a3b5c060dbc1f7ebf774e81c36eea9f7c8f50b7a8151e51c5fa49d` |
| `backend/docker/test-stack-gate.py` | `f1e722cd605a14138f14d8aa4b99ef759b64cdaeadf6d1364a4af7e11dcab2c2` |

### Evidencias y revisión de resultados

Referencias privadas relativas a la raíz externa P-2:

- `qualification/A0-RG-O1-S1-P1-preflight/`: preflight actualizado con cuatro
  eventos y final `preflight_end/READY_SNAPSHOT_ONLY`. El usuario comunicó
  exit 0; ese bundle no conserva un recibo separado del código de salida.
- `qualification/A0-RG-O1-S1-P2-smoke/`: snapshots de preparación y journal
  `probe-09230ae722a246930fdb72fb43b5b123/`, cinco trials, trazas, stdout,
  stderr y recibo de salida del smoke. `--execute` repitió el preflight
  completo sobre las fuentes actuales antes de las admisiones.
- `qualification/A0-RG-O1-S1-review/A0-RG-O1-S1-REVIEW-informe-20261205.txt`:
  dictamen **GO WITH CONDITIONS**, SHA-256
  `7eb141b536cc701f7f4778953a9f688143f0da8656ef065f2fe2223bf3d85c3b`.
  El informe revisa resultados y fuentes; no se presenta como una nueva
  auditoría independiente de implementación. Incluye las condiciones C1–C4,
  la secuencia completa y el manifiesto de las evidencias originales.

**O1C-M2: cumplido para `exclusion/docker`, según la ruta revisada.** El
preflight S1-P1 y el repetido dentro de `--execute` (evento 4,
`event-00004.json` del journal del smoke citado) aportan la evidencia positiva
en el host de namespace y frontera exigida para este caso, recogida en §6 del
informe de revisión anterior. Esto no demuestra atribución global de `/proc`,
no acredita los siete casos del host ni cualifica los restantes escenarios.

### Resultado acreditado

El journal contiene 23 eventos completos, consecutivos y con tiempos
monotónicos crecientes. La sesión inicial se atribuye al hijo propio mediante
`session_attested`. Los contendientes runner/helper devuelven **75/75**, con
trazas vacías, y el estado de la sesión retenida permanece idéntico. La causa
`LOCK_BUSY/ADMISSION` se acredita conjuntamente por esos hechos, las aserciones
efectivas de las fuentes fijadas por hash y la continuidad del recorrido;
no se conservó el stderr individual de los contendientes.

Tras liberar la sesión, las admisiones posteriores runner/helper terminan
con **0/0**. El evento final es `scenario_end`, `result=PASS`, `code=0`;
`exit-code.txt` contiene `0`, y stdout/stderr del controlador están vacíos.
Los cinco trials usan `payload=false`: cuerpos inocuos y gate real, sin
crear recursos Docker, ejecutar Compose ni efectuar limpieza Docker.
El helper atravesó la fase `CLEANING` del gate con una operación neutra (`:`);
esa transición de estado no realizó limpieza efectiva sobre recursos.

El `state.json` final se conserva con `status=COMPLETED`, `mode=helper`,
`result=0`, `cleanup=0`, `reason=FINISHED` y `sequence=3`. Coincide con el
inspect final, cuya evaluación es `IDLE`; no se observaron supervisor ni
bloqueo residual, y no quedaron `state.json.next` ni `.next`. La revisión
observó ausentes los cinco procesos con recibo, Git limpio y los tres
contenedores habituales detenidos. Son observaciones de ese cierre, no
vigilancia continua ni garantías globales.

El contraste de snapshots con el inventario de la revisión confirmó los
**mismos ocho IDs completos de contenedores y diez IDs completos de redes**,
sin altas ni bajas. Los **siete volúmenes coinciden por nombre**. No hay
indicios de operaciones Docker destructivas atribuibles al smoke; la igualdad
de censos no acredita el contenido de recursos ni excluye cambios efímeros.

### Condiciones y pendientes conservados

- No se verificaron contenido ni identidad inmutable de los volúmenes;
  igualdad de nombres no descarta su recreación ni cambios en datos.
- La atribución de procesos mediante `/proc` es parcial. No se acredita
  exclusividad global frente a Windows, otras WSL, otros UID o clientes API,
  ni ausencia exhaustiva de auxiliares no registrados.
- Falta stderr individual de los contendientes. Las trazas no son una
  auditoría completa del daemon ni una atestación frente al mismo UID. No
  hay snapshot final bruto de IDs en el journal: el PASS implica la
  comparación del controlador; la revisión aporta el contraste posterior.
- Recuperación, señales, interrupciones y fallos del journal no se
  cualificaron operacionalmente. Se conservan las limitaciones de las
  auditorías sintéticas y los siete casos del host sin acreditar.

`inheritance`, `supervisor-kill`, `survivors`, `tty` y `recovery` permanecen
**NOT_RUN/NO-GO**. La matriz completa sigue **NO-GO**; no hay cualificación
completa del gate ni del runner, A0-R continúa detenido y HIGH-1 abierto.
El contrato y las restricciones permanecen en [doc13 §26](13-docker-environment-isolation.md#26-a0-rg-o1-s1-c--recuperación-condicionada-de-la-sesión-propia).
S1-DOC solo registra este resultado: no repite pruebas, modifica estado
operacional, publica datos de autorización ni habilita otra ejecución,
la matriz completa, fases posteriores o despliegues. Durante la ejecución
del cierre documental y su auditoría no se creó ningún commit ni se modificó
el índice.

## G0.3 B2.c3+c4 — Procedencia operacional y fuente de Liga

La validación local cubre el alta Blade y API y el rollback conjunto de
categoría y genesis. La generación verifica el run de campeonato, las
secuencias, los conjuntos físicos y la preservación por valor de los
manifests anteriores. D07 conserva los rechazos ante evidencia o referencias
incoherentes y mantiene la exclusión de archivadas. Un fallo inyectado tras
el segundo INSERT de manifest comprueba la reversión de la nueva entrada,
el calendario reemplazado y los dos manifests.

El recorrido de composición incluye individuales y dobles, altas y bajas
de una cohorte con calendario, primera validación seguida de reset y una
categoría hermana con revisión protegida. Retirada cubre el cambio de
frontera o generación, los reintentos históricos v2 y v3, la retirada
precalendario, el caso manifestado, la carencia de prueba legacy y los
dos lados retirados. La lectura verifica que se conserve la causa original
del partido. El archivo DM-2 comprueba la coexistencia de manifest y
`archive_event_id` en la revisión.

El loader contrasta S/A/E/P, dos elegibles con Liga completa, las rondas
ambiguas y la firma de Copa, una observación v3 ausente y la pertenencia
de revisiones. Nueve carreras nuevas reutilizan los procesos y el observador
de D07. Acreditan ambos órdenes del loader frente a generación, reporte,
retirada y archivo, y dos confirmaciones v3 idénticas. Verifican tres
conexiones independientes, espera InnoDB sobre la categoría, resolución
física de la unidad y el estado causal visible. La regresión incluye
D01–D10, archivo, resultados, retiradas, ocupación, composición, rankings,
API y oficialización v1.

Evidencia W2/P-2 de alcance local. El runner ordinario comprueba el destino
MariaDB desechable y los originales concurrentes se capturan en un
directorio 0700 con archivos 0600. Se registran por separado el resultado
PHPUnit, el cleanup y el gate. El inventario HIGH-1 compara IDs, arranque,
reinicios y montajes de desarrollo, y registra los recursos etiquetados de
testing y E2E antes y después. [Controles operacionales](13-docker-environment-isolation.md#aislamiento-y-custodia-de-las-carreras-de-copa).


| Ejecución local | PHPUnit | Cleanup y gate |
| --- | --- | --- |
| Regresión dirigida amplia | 2.660 correctas, 40 fallos, 70.623 aserciones | 0 / 0 |
| Repetición de los grupos afectados y pruebas nuevas | 695 correctas, un fallo de aserción, 21.498 aserciones | 0 / 0 |
| Cierre de borrado y procedencia operacional | 96 correctas, 1.048 aserciones, salida 0 | 0 / 0 |

La entrada de composición conserva el error tipado de categoría ausente
cuando gana el borrado y la precedencia de la oficialidad vigente de Liga
y Copa. El borrado global de jugador conserva las entradas que requieren
pasar por composición. Los casos de Copa con semifinales ya validadas
comprueban el cierre de la cohorte según E4. El fallo restante en la
repetición comprobaba el mensaje HTTP del borrado de un equipo con
referencia ajena. La última ejecución verifica el rechazo exacto y la
preservación de todas las filas.

Las tres ejecuciones conservaron los tres contenedores de desarrollo y
dejaron cero contenedores, redes y volúmenes de pruebas y E2E. El registro
final acredita validación local de c3+c4. La aceptación integrada de E6 y
la activación de la oficialización de Liga v2 corresponden a sus etapas.

## G0.3 B2.c5+c6 — Evidencia oficial y reconstrucción de Liga v2

Base comunicada `9784fce`. La revisión de cobertura c4 del checkpoint
acreditó 21 pruebas y 112 aserciones. c5+c6 reutiliza el loader bajo sus
locks y valida los cuatro vectores desde un calendario real generado por
D07. [Contrato canónico, DDL y SHA-256](36-league-provenance-and-official-evidence.md#b2c5c6--contrato-de-evidencia-oficial-liga-v2).

| Bloque | Evidencia comprobada |
| --- | --- |
| Esquema | SQL CREATE-only cotejado con `SHOW CREATE TABLE`, CHECK, unicidad, FK RESTRICT, cuatro triggers, tablas vacías, rechazo de `down()` y colisión. Se ejecutó un CREATE real y se inyectó la pérdida del ACK al migrador. El journal retuvo la intención y bloqueó el replay. |
| Emisión y reconstrucción | Individuales, dobles, retirada precalendario, manifestada y en ambos lados, genuino ante retirado, anulación legacy con estado previo y cancelación sin tanteo. Verificación de proyecciones, identidad pública/autorizada y de menores, reapertura, reglas históricas, empates, exclusión de metadatos, reportes y archivo. Las consultas de reconstrucción se limitan a tablas oficiales. |
| Integridad y atomicidad | Rechazo de fuentes, proyecciones, revisiones y causalidad ausentes o discordantes. Inyecciones después de las inserciones de raíz, fuente, P, E y snapshots, y en la verificación final. Cada fallo restaura el estado exacto anterior. Borrado directo y ancestral preservan la versión reabierta. |
| Compatibilidad | Vector fijo Liga v1, digest de Liga y Copa, proyecciones históricas, lifecycle, regresión del loader y procedencia, retiradas, rankings, identidad, privacidad, DM-2 y E6. |

El primer pase amplio reveló dos vectores dependientes de contadores
`AUTO_INCREMENT` consumidos por pruebas anteriores y de la comprobación
de tablas vacías antes de truncar. El fixture restablece los contadores
de las coordenadas deportivas en la base aislada. El pase focal había
detectado además un mutex retenido por un PDO referenciado en la traza de
una excepción de DDL. La conexión libera explícitamente su mutex al salir.
Los bytes congelados permanecieron iguales.

| Ejecución local con PHPUnit 11.5.55 | Pruebas | Aserciones | PHPUnit / cleanup / gate |
| --- | ---: | ---: | --- |
| Regresión inicial para diagnóstico | 1.750, con dos fallos de fixture | 26.598 | 1 / 0 / 0 |
| Pase focal tras las correcciones | 134 | 1.177 | 0 / 0 / 0 |
| Regresión dirigida | 1.754 | 26.649 | 0 / 0 / 0 |
| Cierre con propagación E6, identidad y oficialización | 443 | 28.010 | 0 / 0 / 0 |

El pase focal, la regresión y el cierre terminaron sin advertencias de
PHPUnit y sin omisiones. Los recuentos incluyen pruebas compartidas entre
invocaciones. El cierre incluye cuatro comprobaciones adicionales de c5+c6.
La migración preserva una raíz preexistente y deja las nuevas tablas vacías.
El verificador recupera el mismo agregado de dobles tras retirar datos
deportivos vivos del fixture, reconstruye la cadena completa tras una
regeneración y comprueba la carrera con borrado directo.

### W2/P-2 y HIGH-1 del bloque

El runner ordinario validó host y daemon, recursos etiquetados, red
interna sin puertos, tmpfs y esquema desechable antes de PHPUnit 11.5.55.
El directorio privado 0700 y sus archivos 0600 conservan los originales
redirigidos de ambas salidas. Se usaron datos sintéticos, temporales propios
y el driver de logs `none`. El resumen omite parámetros, tokens,
identidades y payloads.

En la carrera del writer se identificaron las conexiones físicas de
requester, blocker y observador. El observador correlacionó
`INNODB_LOCK_WAITS` con las dos transacciones, el esquema de testing,
el registro PRIMARY de la categoría, el modo exclusivo y READ COMMITTED.
La barrera conservó la primera transacción abierta tras el INSERT de la
fuente. Se comprobó un agregado invisible antes del COMMIT, la resolución
del SELECT FOR UPDATE posterior, el rechazo bajo lock de la segunda
emisión y su rollback. Se contrastaron el estado completo publicado y
la salida limpia de los procesos con plazos monotónicos. En el cruce con
borrado directo se observó el mismo registro InnoDB. Tras el COMMIT, la
operación destructiva reevaluó la guarda de resultado vigente, revirtió
y conservó categoría y versión. Ambos cruces c5 ejercitan una espera
física con resolución ordenada.

El inventario independiente HIGH-1 comparó IDs, estado, arranque, reinicios
y montajes de los tres contenedores de desarrollo. Comprobó ausencia de
contenedores, redes y volúmenes testing/E2E antes y después. MariaDB
11.4.10 mantuvo su aviso de fallback de `io_uring` en el arranque. La
aceptación integrada E6 y la concurrencia operacional de B3 conservan
su alcance pendiente.

## G0.3 B2.c6-FIX — Integridad estructural del calendario histórico

Base comunicada `dff1986`. La revisión estática del checkpoint detectó
que `VerifyLeagueOfficialSportV2::calendar()` no exigía el número
reglamentario de rondas, los órdenes consecutivos desde 1 ni floor(N/2)
encuentros por ronda. c4 sí los exige en el calendario vivo. La prueba
previa con `order=99` no recalculaba el digest del manifest, así que la
rechazaba la cadena de digests y no la semántica.

Reproducción previa a la corrección. Las pruebas nuevas recalculan el
digest de cada manifest y el `previous_digest` siguiente y conservan los
bytes canónicos. Un control comprueba que el recálculo sobre los cuatro
vectores intactos reproduce sus bytes exactos y que se decodifican. Con el
verificador sin corregir se aceptaron seis documentos alterados:

| Caso | Manifest | Antes | Después |
| --- | --- | --- | --- |
| Dos elegibles, única ronda con `order=99` | Vigente | Aceptado | Rechazo `órdenes consecutivos de ronda` |
| N=4, órdenes 1, 2 y 4 | Vigente | Aceptado | Rechazo `órdenes consecutivos de ronda` |
| N=4, cuatro rondas con las seis parejas | Vigente | Aceptado | Rechazo `número reglamentario de rondas` |
| N=4, seis rondas de un encuentro con las seis parejas | Vigente | Aceptado | Rechazo `número reglamentario de rondas` |
| Cadena regenerada, primer manifest con `order=99` | Anterior | Aceptado | Rechazo `órdenes consecutivos de ronda` |
| Cadena regenerada, primer manifest con cuatro rondas | Anterior | Aceptado | Rechazo `número reglamentario de rondas` |
| Cadena regenerada, última ronda del primer manifest incompleta | Anterior | Rechazo `calendario completo` | Rechazo `partidos por ronda` |

Las pruebas fijan el motivo exacto de la excepción, de modo que un fallo de
digest no las satisface. En los casos del manifest vigente se trasladan las
mismas coordenadas de ronda a los fixtures deportivos. En los de cadena se
comprueba que el manifest vigente conserva su digest y su enlace al anterior
recalculado.

Corrección. `calendar()` calcula R = N-1 para N par y R = N para N impar,
exige N mayor o igual que 2 y R rondas, órdenes exactamente 1..R y floor(N/2)
encuentros por cada ronda. Conserva las comprobaciones de identidad, parejas,
pertenencia, duplicados y causalidad. Se aplica a cada manifest de la cadena
y sólo usa el documento decodificado. Con todas las parejas y sin
repeticiones por ronda, el número de rondas y el reparto se implican
mutuamente. Por eso el reparto irregular aislado se demuestra con un
manifest anterior incompleto. El contrato está en el
[doc 36](36-league-provenance-and-official-evidence.md#estructura-del-calendario-verificada-por-c6).

Se añadió además un caso positivo de cohorte impar real, con N=3, tres rondas
y un encuentro por ronda, emitido y reconstruido. Los cuatro vectores pares
siguen emitiéndose y reconstruyéndose con sus SHA-256 originales. Los
archivos JSON no cambiaron.

| Ejecución local con el runner ordinario | Pruebas | Aserciones | PHPUnit / cleanup / gate |
| --- | ---: | ---: | --- |
| Reproducción previa, pruebas nuevas | 9, siete fallos esperados | 46 | 1 / 0 / 0 |
| Suite focal de evidencia oficial Liga v2 y su migración | 53 | 473 | 0 / 0 / 0 |
| Regresión dirigida de loader, procedencia operacional, clasificación, reconstrucción, retiradas, archivo, revisiones y oficialización | 1.359 | 24.600 | 0 / 0 / 0 |

Las ejecuciones corregidas terminaron sin advertencias ni omisiones. Los tres
contenedores de desarrollo conservaron su arranque. Antes y después no quedó
ningún contenedor, red ni volumen de testing o E2E. No se modificaron el
runner, Docker, el gate, la configuración ni `phpunit.xml`.

Límites. La validación es local, sobre MariaDB desechable y datos sintéticos.
Las dos carreras c5 del archivo focal se ejecutaron como regresión. No se
repitieron la suite completa ni la captura W2/P-2 independiente de c5+c6,
porque no dependen del cálculo modificado. La aceptación integrada E6, la auditoría global y la
activación de B3 conservan su alcance pendiente.

## G0.3 B3 — Activación operacional de Liga v2

Base `feature/withdrawals` en `c988421bdc054f7acec79278d9aafbf27b16af06`
con árbol limpio. Se usaron exclusivamente fixtures sintéticas y MariaDB
11.4.10 desechable. El contrato de activación, los llamadores y límites
históricos figuran en el [documento 36](36-league-provenance-and-official-evidence.md#b3--activación-operacional).

| Matriz | Recorridos ejercitados |
| --- | --- |
| A · Emisión | Servicio ordinario y POST Blade. Individuales de dos, tres y más participantes, dobles, retiradas previas a la generación y manifestadas, resultados genuinos ante retirados, cancelaciones `not_played`, anulación legacy probada y retiradas de ambos lados. Se comprueban S/A/E/P, cantidades, snapshots y digest. Cero o un elegible, empate residual, legado sin procedencia y discordancias de manifest, fixture o revisión impiden emitir. |
| B · Lifecycle | Ordinal 1 con fuente v2, reapertura y segundo ordinal v2, reapertura histórica v1 y paso a v2 con procedencia admisible, rechazo sin procedencia, versión esperada obsoleta y duplicados. Se comparan las proyecciones de versiones previas. Los cinco vectores se cotejan con los bytes del checkpoint. Copa v1 se comprueba por sus recorridos propios. |
| C · Integridad y presentación | Administrador activo y actores no válidos, archivo, ausencia tipada, fallo entre escrituras, digest y proyecciones discordantes, fuente incompleta, P sin fuente y rechazo cuando falta v2 esperado. Se ejercitan la lectura pública, la lectura histórica Blade y el contrato público de menores, autorización, anonimato y visibilidad efectiva. |
| D · Concurrencia | Emisión frente a emisión, reapertura, retirada, D07, reporte concordante, corrección, archivo, D01–D06, revocación y desactivación del actor. La lectura pública concurrente usa la versión coherente que corresponde al orden observado. Se comprueban el rechazo previo de entornos transaccionales externos, timeout real, atribución de errores e inyección de incertidumbre de commit. |
| E · Regresión | Lifecycle de Liga y Copa, D01–D10, DP-1, DM-2, composición y generación, revisiones, retiradas, procedencia, rankings, API, Blade, identidad y privacidad. Vitest verifica los cuatro consumidores React del contrato. |

Los vectores v2 se emiten con el servicio ordinario desde D07 y revisiones
reales del fixture. El vector v1 se verifica con la fuente explícita y su
digest canónico excluye el LF final del archivo. Todos conservan sus bytes.
[Digests v2](36-league-provenance-and-official-evidence.md#vectores-congelados).

### Resultados exactos

El runner se invocó con `--without-tty --fail-on-warning --fail-on-empty-test-suite --fail-on-skipped`.
La regresión dirigió el filtro a servicios, Feature, HTTP y concurrencia de
Liga/Copa, D01–D10, retirada, ranking, procedencia, archivo, identidad y
revisiones. El último filtro repite los grupos corregidos, el POST Blade,
los lectores, los cinco vectores y las carreras que acreditan la activación.

| Ejecución | PHPUnit | Resultado / cleanup / gate |
| --- | --- | --- |
| Primer pase focal | 78 correctas, 696 aserciones | 0 / 0 / 0 |
| Diagnóstico de lifecycle, administración y harness ambiental | 131 correctas, 8 fallos, 1.896 aserciones | 1 / 0 / 0 |
| Diagnóstico de carreras y lector | 506 correctas, 20 fallos, 26.797 aserciones | 2 / 0 / 0 |
| Regresión dirigida | 2.005 correctas, 3 fallos de fixture, 27.871 aserciones | 2 / 0 / 0 |
| Primer cierre focal | 271 correctas, 2 fallos de instrumentación, 5.227 aserciones | 1 / 0 / 0 |
| Cierre focal final | **273 correctas, 5.253 aserciones** | **0 / 0 / 0** |

Vitest verificó 33 pruebas de cuatro archivos de React, con salida 0.
Los recuentos se solapan entre invocaciones. Los casos con fallos se
conservan en el registro. Las tres incidencias de fixture de la regresión
dirigida y las dos de instrumentación del primer cierre pasan en el cierre
final. El dictamen de B3 es **GO local para revisión del checkpoint**.

### Correcciones durante la validación

El harness anterior de oficialización retenía una transacción externa para
introducir barreras. Se trasladaron las barreras a los locks de la raíz real
y se añadió la comprobación de rechazo con trabajo del propietario intacto,
tanto en READ COMMITTED como en REPEATABLE READ.

La carrera de revocación registró un 1213 real al cruzar el índice secundario
y la fila primaria de la autorización. Liga v2 bloquea las autorizaciones
por PK y comprueba su pertenencia tras bloquear jugadores. La emisión
posterior a la revocación usa `Participante`. La versión emitida antes conserva
la proyección pública originalmente autorizada. El clasificador también
distingue el primer reporte real, que guarda autor pero deja el marcador
vacío, de un resultado incoherente. El caso concurrente observa el reporte
pendiente o el partido validado según el orden de commit.

Las fixtures de borrado ancestral generan la procedencia antes de añadir
la categoría hermana preparatoria. Los casos de visibilidad fijan los tres
flags de publicación mediante el mismo alcance de la rama efectiva. La
comparación de vectores restablece los contadores de las tablas que
contribuyen IDs deportivos congelados. Las pruebas de manifest alteran el
payload sin modificar la clave referenciada por las revisiones. El lector
HTTP que espera a la reapertura usa una sola barrera, en el primer proceso.
La inyección SQL sin atribución se produce en la preparación del SELECT de
verificación posterior a los INSERT, que sí emite `StatementPrepared`.

### W2/P-2 y HIGH-1

El harness usa procesos y PDO físicos distintos, un observador independiente
y esperas correlacionadas con `INNODB_LOCK_WAITS`, `INNODB_TRX` y los registros
bloqueados. Comprueba el aislamiento de cada lado, la resolución de la
sentencia tras COMMIT o ROLLBACK, las proyecciones finales y la ausencia de
publicación prematura. Las esperas de identidad y actor se observan en sus
registros respectivos. Las operaciones de Liga usan READ COMMITTED. La
lectura HTTP compartida conserva REPEATABLE READ en el runner. El cierre
correlaciona 48 esperas reales, de las que 40 corresponden a Liga B3
(16 cruces de borrado ancestral, 16 de lifecycle, identidad y lectura, cuatro
de evidencia y cuatro de D07) y ocho a Copa. Se cotejan requester, blocker,
registro y modo de la espera, aislamiento, ACK y estado final.

Los originales se guardan fuera del árbol de trabajo en directorios
privados 0700 con archivos 0600. Se comparan antes y después los tres
contenedores de desarrollo, incluidos sus IDs, estado, instante de arranque,
reinicios y montajes. El inventario incluye contenedores, redes y volúmenes
de testing y E2E. El runner conserva su gate y sus controles de identidad,
red interna, ausencia de puertos y tmpfs. El primer comparador externo de
inventario tuvo un error de formato. Los cuatro pases siguientes compararon
correctamente los tres contenedores de desarrollo y registraron cero
contenedores, redes y volúmenes testing/E2E al inicio y al final. El daemon
local era Docker Engine 29.10.2. El cierre final terminó con
`result=0 cleanup=0 gate=0`.
[Custodia y aislamiento](13-docker-environment-isolation.md#aislamiento-y-custodia-de-las-carreras-de-copa).

La inyección tras COMMIT acredita la propagación de un resultado incierto
sin replay. Este ensayo controlado no reproduce una interrupción de red.
La evidencia de B3 es local y E6 integrada permanece **NOT_VALIDATED**.

### Inventario exacto de archivos de B3

#### Archivos creados

- `backend/app/Exceptions/UnresolvedLeagueRankingException.php`
- `backend/app/Services/EvaluateLegacyLeagueOfficializationReadinessService.php`
- `backend/tests/Feature/LeagueOfficializationOperationalConcurrencyTest.php`

#### Backend modificado

- `backend/app/Http/Controllers/Admin/CategoryOfficialResultController.php`
- `backend/app/Http/Controllers/Api/V1/CategoryOfficialResultController.php`
- `backend/app/Services/Admin/CategoryOfficialResultsPresentationService.php`
- `backend/app/Services/Admin/OfficialResultReadinessIssueFormatter.php`
- `backend/app/Services/EvaluateLeagueOfficializationReadinessService.php`
- `backend/app/Services/LeagueCompetition/ClassifyLeagueCompetitionService.php`
- `backend/app/Services/LeagueCompetition/LeagueOfficialRulesV2.php`
- `backend/app/Services/LeagueCompetition/LoadLeagueCompetitionSource.php`
- `backend/app/Services/LeagueCompetition/PersistLeagueOfficialResultV2.php`
- `backend/app/Services/LeagueCompetition/VerifyLeagueOfficialResult.php`
- `backend/app/Services/LeagueOfficializationReadiness.php`
- `backend/app/Services/OfficialResultLockService.php`
- `backend/app/Services/OfficializeLeagueResultService.php`
- `backend/app/Services/PublicCategoryOfficialResultsService.php`
- `backend/app/Services/ReopenLeagueResultService.php`
- `backend/resources/views/admin/categories/official-results/show.blade.php`
- `backend/tests/Concerns/CreatesOfficialCupFixture.php`
- `backend/tests/Concerns/CreatesOfficialLeagueFixture.php`
- `backend/tests/Feature/AdminCategoryOfficialResultTest.php`
- `backend/tests/Feature/AncestorDestructiveConcurrencyTest.php`
- `backend/tests/Feature/CategoryArchiveTest.php`
- `backend/tests/Feature/CupOfficialResultConcurrencyTest.php`
- `backend/tests/Feature/CupOfficialResultLifecycleTest.php`
- `backend/tests/Feature/GameMatchResultRevisionMigrationTest.php`
- `backend/tests/Feature/LeagueOfficialEvidenceV2Test.php`
- `backend/tests/Feature/LeagueOfficialResultLifecycleTest.php`
- `backend/tests/Feature/LeagueOfficializationReadinessTest.php`
- `backend/tests/Feature/LeagueOfficializationTransactionTest.php`
- `backend/tests/Feature/LeagueOfficializationWithdrawalConcurrencyTest.php`
- `backend/tests/Feature/LeagueOfficializationWithdrawalInterleavingTest.php`
- `backend/tests/Feature/LeagueOfficializationWithdrawalTest.php`
- `backend/tests/Feature/LeagueProtectedMutationConcurrencyTest.php`
- `backend/tests/Feature/LeagueProvenanceMigrationTest.php`
- `backend/tests/Feature/OfficialResultConcurrencyTest.php`
- `backend/tests/Feature/OfficialResultSourceDigestTest.php`
- `backend/tests/Support/AncestorRaceTestCase.php`
- `backend/tests/Support/AncestorRaceWorker.php`
- `backend/tests/Support/LeagueOfficializationInterleavingWorker.php`
- `backend/tests/Support/LeagueOfficializationWithdrawalRaceWorker.php`
- `backend/tests/Support/OfficialResultRaceWorker.php`
- `backend/tests/Unit/OfficialResultReadinessIssueFormatterTest.php`

#### Documentación modificada

- `docs/01-domain.md`
- `docs/02-architecture.md`
- `docs/03-api-contract.md`
- `docs/04-admin-panel.md`
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/36-league-provenance-and-official-evidence.md`
- `docs/38-result-revision-writers.md`
- `docs/39-competitive-history-deletion-guards.md`
- `docs/40-category-administrative-archive.md`
- `docs/CURRENT_STATE.md`

## G0.3-B4.1 — Copa desde la Liga oficial

Base `feature/withdrawals` en `426356f` con los cambios B4.1 sin commitear.
Se usaron exclusivamente fixtures sintéticas y MariaDB 11.4.10 desechable del
runner ordinario. El contrato figura en el [documento 41](41-cup-withdrawals.md).
B4.2 y B4.3 no están implementados y no se validan aquí.

| Matriz | Recorridos ejercitados |
| --- | --- |
| A · Migración | Tablas vacías iguales a los artefactos efectivos, cuatro triggers, `down()` prohibido, rechazo por `CHECK`, FK y unicidad, y `UPDATE`/`DELETE` rechazados por trigger. |
| B · Generación | Liga oficial v2 con exactamente 4 (1 contra 4 y 2 contra 3) y con 6 (los cuatro primeros). La carga `cup-draw-v1` se decodifica, coincide con su SHA-256 y queda vinculada a ID, versión y digest de Liga. Con 3 elegibles, sin Liga oficial, con Liga v1 o con identidad viva discordante se rechaza sin rondas. La Liga queda byte a byte intacta. |
| C · Renuncias | Previsualización de solo lectura, sustitución por el 5.º, renuncias sucesivas, bajada de cuatro disponibles, previsualización obsoleta, reintento exacto y discordante, inscripción no elegible, miembro ajeno, administrador inactivo, renuncia tras el sorteo, parejas y supervivencia a la reapertura y reoficialización. |
| D · Protección | Reapertura de Liga bloqueada por cuadro vivo y admitida tras D09, con evidencia conservada y `draw_sequence` 2. Razones E6 de contenedor que no afectan al reemplazo de Copa, borrado de inscripción renunciada, rechazo de transacción ambiental y verificación de cargas alteradas. |
| E · Concurrencia | Sorteo frente a renuncia, renuncia frente a renuncia, reintento idéntico concurrente, sorteo frente a reapertura de Liga, renuncia frente a reapertura y archivo frente a sorteo y renuncia, en ambos órdenes cuando el resultado difiere. |

### Resultados exactos

| Ejecución | PHPUnit | Resultado / cleanup / gate |
| --- | --- | --- |
| Funcional, primer pase | 2 correctas, 12 fallos, 25 aserciones | 2 / 0 / 0 |
| Funcional, segundo pase | 13 correctas, 1 fallo de aserción, 97 aserciones | 1 / 0 / 0 |
| Funcional final | **14 correctas, 100 aserciones** | **0 / 0 / 0** |
| Concurrencia, primer pase | 7 correctas, 2 fallos de registro de espera, 577 aserciones | 1 / 0 / 0 |
| Concurrencia, segundo pase | 7 correctas, 2 errores de harness, 677 aserciones | 2 / 0 / 0 |
| Concurrencia final | **11 correctas, 799 aserciones** | **0 / 0 / 0** |
| Suite completa con `--fail-on-warning --fail-on-empty-test-suite --fail-on-skipped` | 5.228 correctas, 4 fallos, 100.056 aserciones | 1 / 0 / 0 |
| Diagnóstico aislado de los 4 fallos | 4 correctas, 4 fallos, 424 aserciones | 1 / 0 / 0 |

Los dos archivos B4.1, `CategoryOfficialResultMigrationTest`,
`LeagueOfficialEvidenceMigrationTest` y `GenerateCupServiceTest` pasan dentro
de la suite completa. Los cuatro fallos corresponden a los conjuntos
`officialize-*` de `CategoryDestructiveWriterConcurrencyTest`, que usan
`createReadySinglesLeague(4)` sin instrumentar. Desde la activación v2 de B3,
esa fixture no reúne las condiciones de oficialización y el worker recibe
`LeagueOfficializationNotReadyException`. Los servicios de oficialización y
readiness, las fixtures y el test no cambian respecto a `426356f`, por lo que se
registra como **defecto preexistente de fixture**, ajeno a B4.1 y sin corregir.
La suite completa no queda verde.

**W2/P-2.** El observador independiente correlacionó 12 esperas InnoDB reales
en `PRIMARY RECORD` X, con READ COMMITTED en solicitante y bloqueador: diez
sobre `categories` y dos sobre `championships` (archivo frente a sorteo, que
comparten el prefijo Campeonato → Categoría). **HIGH-1.** Cada worker termina
con transacción física inactiva y nivel 0, con un `BEGIN` y exactamente un
`COMMIT` o un `ROLLBACK`.

### Correcciones durante la validación

- `CupQualificationReader` comparaba las coordenadas de categoría con
  sensibilidad al orden de claves. Ahora compara su codificación canónica.
- `CupRenunciationService` no tipaba el rechazo de transacción ambiental. Ahora
  usa `reportPreflightFailure` y emite `CompetitionTransactionFailureException`
  con `not_started`.
- Las pruebas fijaban el orden de claves de las renuncias, registraban la
  espera del sorteo sobre `categories` en lugar de `championships` y
  reutilizaban el registro de workers dentro de un mismo caso. Se corrigieron
  las pruebas, sin cambiar el runner ni el harness.

### B4.1-REVIEW — Revisión previa al checkpoint

Revisión sobre el mismo árbol, base `426356f`, sin operaciones Git de
escritura. B4.2 y B4.3 siguen sin implementar y E6 integrada sigue
**NOT_VALIDATED**.

**Defecto corregido.** La guarda de reapertura de Liga consideraba vigente
cualquier cuadro cuya `semifinal_round_id` figurase entre las rondas de Copa
de la categoría. No contrastaba columnas y carga, secuencia ni partidos, y la
generación calculaba la secuencia por separado. `CupDrawReader` concentra ahora
la distinción entre cuadro vigente e histórico y falla cerrado ante evidencia
ambigua ([contrato](41-cup-withdrawals.md#31-cuadro-vigente-y-cuadros-históricos)).
El lector E6 exige además que renuncias y cuadros referencien un resultado
oficial de Liga.

| Prueba añadida | Comprobación |
| --- | --- |
| Ciclo completo | Renuncia, sorteo 1 con versión 1, reapertura rechazada, D09 por la ruta Blade autorizada, cuadro 1 histórico con bytes intactos, reapertura admitida, reoficialización en versión 2, segunda renuncia, sorteo 2 con versión 2, selección sin ambos renunciados y reapertura de nuevo rechazada. |
| Evidencia ambigua (4 escenarios) | Cuadro vigente que no es el último, columnas distintas de la carga, hueco de secuencia y partidos alterados. Reapertura y generación fallan cerradas sin escribir. |
| Protección ancestral | Campeonato y temporada protegen renuncias y cuadros. Los alcances de reemplazo de Liga, Copa y finales no los cuentan. |
| Copa v1 | La generación por clasificación viva no crea evidencia de cuadro y no bloquea la reapertura de Liga. |
| D09 frente a reapertura | Ambos órdenes: eliminada primero, la reapertura procede; reapertura primero, se rechaza y la eliminación procede. La evidencia del cuadro no cambia. |

| Ejecución | PHPUnit | Resultado / cleanup / gate |
| --- | --- | --- |
| Funcional tras la corrección | 19 correctas, 143 aserciones | 0 / 0 / 0 |
| Funcional y concurrencia B4.1, con indicadores estrictos | **33 correctas, 1.085 aserciones** | **0 / 0 / 0** |
| Suite completa, con indicadores estrictos | 5.235 correctas, 5 fallos, 100.231 aserciones | 1 / 0 / 0 |
| `LeagueOfficializationWithdrawalInterleavingTest`, tres repeticiones aisladas | 7 correctas, 80 aserciones en cada una | 0 / 0 / 0 |
| Sonda temporal de readiness, eliminada tras ejecutarse | 1 correcta | 0 / 0 / 0 |

**W2/P-2.** 14 esperas InnoDB correlacionadas por el observador independiente,
todas `PRIMARY RECORD` X con READ COMMITTED en ambas sesiones: 12 sobre
`categories` y 2 sobre `championships`. **HIGH-1.** Cada worker termina con un
`BEGIN` y exactamente un `COMMIT` o `ROLLBACK`, sin transacción física activa.
Los tres contenedores de desarrollo conservan ID e instante de arranque. Las
listas de contenedores, redes y volúmenes son idénticas antes y después, sin
residuos de testing ni de E2E.

**Integridad.** Runner, Docker, gate y configuración sin diferencias respecto a
`HEAD`. Los cinco vectores de `backend/tests/Fixtures/official-results/` son
byte a byte idénticos a `HEAD`. Copa v1 no tiene archivo de vector: su contrato
lo cubren `CupOfficialResultSourceDigestTest` y los servicios de Copa v1, sin
cambios. `git diff HEAD --check` termina con 0.

#### Fallos heredados y fallo intermitente

Los cuatro fallos persistentes son los conjuntos `officialize-writer-api`,
`officialize-writer-blade`, `officialize-delete-api` y
`officialize-delete-blade` de
`CategoryDestructiveWriterConcurrencyTest::test_real_writer_and_http_deletion_serialize_without_losing_history`.
Fallan en la línea 185, porque el worker de oficialización de Liga termina con
`LeagueOfficializationNotReadyException`.

- **Fixture.** `createReadySinglesLeague(4)` sin instrumentar construye el
  calendario con `createRoundRobin`, sin genesis ni manifest de D07. Los
  conjuntos `officialize-cup-*` usan `createReadySinglesCup(4)` y pasan.
- **Causa ejecutada.** Una sonda temporal sobre el árbol actual, con la misma
  fixture y los mismos ajustes, devolvió exactamente `league_manifest_missing`.
  B3 exige generación acreditada para emitir Liga v2.
- **Evidencia estática.** Son idénticos a `426356f` el test, su worker
  `CategoryDestructiveRaceWorker.php`, `CreatesOfficialLeagueFixture`,
  `CreatesOfficialCupFixture`, `CreatesResultRevisionFixtures`,
  `CreatesWithdrawalWriterFixtures`, `AncestorConcurrencyPdo`,
  `OfficializeLeagueResultService`,
  `EvaluateLeagueOfficializationReadinessService`,
  `LoadLeagueCompetitionSource`, `LeagueProvenance` y
  `LeagueOfficializationReadiness`.
- **Límite.** No se ejecutó una reproducción sobre el checkpoint `426356f`: habría
  requerido operaciones Git o un segundo árbol de trabajo. La atribución
  previa a B4 se apoya en la evidencia estática y en la sonda actual.
- **Cruces que deben seguir probándose tras corregir la fixture.** Oficialización
  de Liga v2 frente a borrado de categoría por API y por Blade, en ambos órdenes.
  Con el escritor primero, la oficialización confirma y el borrado se rechaza
  por historia oficial protegida. Con el borrado primero, el borrado se rechaza
  por la historia previa y la oficialización confirma. En los dos casos deben
  conservarse las filas comprometidas, las esperas reales y la evidencia final.

`LeagueOfficializationWithdrawalInterleavingTest` falló una vez en la segunda
suite completa, por timeout de la barrera `withdrawal.withdrawal_insert` en el
caso de retirada ajena sin bloqueo de hueco. Pasó en la primera suite completa y
en tres repeticiones aisladas. Ni la oficialización ni la retirada usan código
modificado por B4.1. El [bloque de corrección](#b3-regression-fix--recuperación-de-la-regresión-global)
recoge la investigación posterior.

**Dictamen B4.1-REVIEW:** B4.1 implementado y revisado, apto para consolidarse
como checkpoint intermedio. La regresión global queda pendiente por los cuatro
fallos heredados.

## B3-REGRESSION-FIX — Recuperación de la regresión global

Base local `feature/withdrawals` en `477bedd`, con B2, B3 y B4.1
consolidados. Las ejecuciones usan exclusivamente datos sintéticos.

### Reproducción y corrección de las fixtures

El filtro `CategoryDestructiveWriterConcurrencyTest.*"officialize-(writer|delete)-(api|blade)"`
reprodujo los cuatro fallos. El observador registró el cruce físico en los
cuatro casos. El servicio de Liga falló después con
`LeagueOfficializationNotReadyException`, por lo que la emisión y la
protección posterior al commit quedaban sin acreditar. Una sonda eliminada
tras el diagnóstico llamó a ese servicio con la misma fixture legacy y
obtuvo exactamente `league_manifest_missing`.

El calendario de `createRoundRobin` carecía de genesis y manifest D07. Las
cuatro variantes de Liga usan ahora `createReadySinglesLeague(4, instrumented: true)`.
El helper configura la categoría, genera con `GenerateLeagueScheduleService`
y registra los marcadores genuinos con `MatchResultService::updateFromAdmin`
y su precondición. Se recorren así la generación de genesis y manifest,
la escritura de las revisiones y la carga de la fuente elegible de Liga v2.
En el test, el lector v2 verifica el agregado emitido. El código de
aplicación y las condiciones de disponibilidad conservan los bytes de
`477bedd`.

### W2/P-2 de las cuatro carreras

Los workers usan procesos y PDO físicos distintos. Un tercer PDO comprueba
su identidad en el mismo servidor y que su `CONNECTION_ID()` es distinto de
ambos. Antes de liberar el primer worker, cruza `INNODB_LOCK_WAITS`,
`INNODB_TRX` y `INNODB_LOCKS` por requester, blocker, transacción y
registro. Las cuatro esperas recaen sobre `categories.id = 2` en el índice
`PRIMARY`, con `RECORD X` en ambos lados y aislamiento `READ COMMITTED`.
El estado completo observado permanece idéntico antes de liberar el mutex.
Cada fixture de Liga aporta una genesis, un manifest, tres jornadas,
seis partidos validados y seis revisiones `admin_set_result`.

| Dataset | Requester → blocker | Guarda de borrado | Respuesta |
| --- | --- | --- | --- |
| `officialize-writer-api` | 17 → 16 | Resultado oficial vigente | 409 JSON de dominio |
| `officialize-writer-blade` | 21 → 20 | Resultado oficial vigente | 302 con error de dominio |
| `officialize-delete-api` | 25 → 24 | Historial competitivo previo | 409 JSON de dominio |
| `officialize-delete-blade` | 31 → 30 | Historial competitivo previo | 302 con error de dominio |

Cada worker registra un `BEGIN`. El escritor obtiene un `COMMIT` y el
borrado un `ROLLBACK`. Los ocho procesos salen con el PDO fuera de
transacción, nivel Laravel cero y cero registros pendientes o comprometidos
en el gestor de transacciones. El estado final conserva la categoría, su
fichero de portada y todas las filas previas, incluidas genesis, manifest y
revisiones. Sólo añade una raíz oficial de versión 1, su fuente
`league-source-v2`, cuatro participantes, cuatro filas de Liga y seis
snapshots de partido, verificados juntos. La clase también conserva las
carreras complementarias en que el borrado sí confirma sobre una categoría
eliminable. La oficialización pierde entonces con ausencia tipada de
`Category` en el servicio y HTTP 404 en el recorrido Blade con negociación
JSON o HTML, sin escrituras parciales o huérfanas.

### Timeout de Liga frente a retirada

El original de la segunda suite completa identifica el dataset `#2`
de `LeagueOfficializationWithdrawalInterleavingTest` (oficialización primero
y jugador compartido). El padre declaró vencida
`withdrawal.withdrawal_insert` sin salida de los workers. Collision midió
0,43 s para el caso completo con `hrtime(true)` entre los eventos de
preparación y finalización de PHPUnit. El plazo de 10 s de la barrera se
decidía con `microtime(true)`. La diferencia acredita una expiración
prematura del harness. El registro carece de muestras simultáneas de ambos
relojes y de un volcado InnoDB. Queda sin identificar el origen de la
discontinuidad del reloj de pared.

Una sonda temporal reprodujo el mismo mensaje y dataset con los servicios
y procesos reales, inyectando +12 s sólo en las lecturas de reloj de pared
del padre dentro de esa espera. La condición de expiración se cumplió a los
15 µs monotónicos. Con `MonotonicDeadline`, la misma inyección (+12 s a los
18 µs) dio paso a la barrera real y las 13 aserciones del caso pasaron.
Los dos plazos de 10 s del padre y el de 12 s del worker usan ahora el reloj
monotónico. Se conservan los marcadores, el sondeo, los límites y el
`innodb_lock_wait_timeout`. Se retiró la sonda antes de la regresión. La
primera suite histórica y las tres ejecuciones aisladas posteriores
(7 pruebas y 80 aserciones cada una) ya habían pasado sin la inyección.

### Regresión local y aislamiento

Se usó el runner ordinario con `--without-tty --fail-on-warning --fail-on-empty-test-suite --fail-on-skipped`.
El filtro dirigido abarcó oficialización, retirada, borrado, procedencia de
Liga, Copa, guardas de historia y concurrencia. El foco de B4.1 reúne
`CupDrawFromOfficialLeagueTest` y `CupDrawConcurrencyTest`.

| Ejecución | PHPUnit | Resultado / cleanup / gate |
| --- | --- | --- |
| Reproducción de la fixture legacy y sonda de disponibilidad | 4 fallos esperados, 1 correcta, 137 aserciones | 1 / 0 / 0 |
| Cuatro carreras corregidas | 4 correctas, 380 aserciones | 0 / 0 / 0 |
| `CategoryDestructiveWriterConcurrencyTest` completa | 115 correctas, 8.361 aserciones | 0 / 0 / 0 |
| Sonda de reloj, selector inicial | Suite vacía por selector de dataset incorrecto | 1 / 0 / 0 |
| Sonda de reloj de pared en el dataset `#2` | 1 fallo esperado, 2 aserciones | 1 / 0 / 0 |
| Misma sonda con plazo monotónico | 1 correcta, 13 aserciones | 0 / 0 / 0 |
| Regresión dirigida | 2.391 correctas, 74.503 aserciones | 0 / 0 / 0 |
| Regresión focal B4.1 | 33 correctas, 1.085 aserciones | 0 / 0 / 0 |
| Suite backend completa | **5.240 correctas, 100.486 aserciones, 950,75 s** | **0 / 0 / 0** |

Las siete pruebas de oficialización frente a retirada pasaron tanto en la
regresión dirigida como en la completa. La suite completa se ejecutó una vez,
sin filtro, sin advertencias de PHPUnit y sin omisiones. Los avisos de
arranque de MariaDB corresponden a `io_uring` deshabilitado por el kernel.
MariaDB recurrió a `libaio` y superó el preflight.

**HIGH-1.** Docker Engine local 29.10.2 y MariaDB 11.4.10. El gate ordinario
comprueba la identidad de `galotxas-test`, el destino efectivo de Laravel y
PDO en `test-db:3306/galotxas_testing`, los montajes de solo lectura y los
tmpfs privados. Durante la suite completa se inspeccionó el puente interno
con modo `isolated`, sólo con `test` y `test-db`, sin puertos publicados y
con driver de logs `none`. En ese momento E2E no tenía contenedores, redes
ni volúmenes. `stat -f` dentro de `test-db` confirmó el tipo efectivo
`tmpfs` de `/var/lib/mysql`.

El inventario independiente de cada ejecución constató cero contenedores,
redes y volúmenes de testing o E2E al inicio y al cierre. Los tres
contenedores de desarrollo conservaron ID, estado, instante de arranque,
contador de reinicios y montajes desde el primer diagnóstico hasta el
cierre de la suite completa.

Los originales de las carreras se capturaron fuera del árbol de trabajo en
un directorio 0700 con archivos 0600. El registro derivado conserva sólo las
propiedades verificadas del bloqueo, los recuentos y los resultados.
[Custodia y aislamiento](13-docker-environment-isolation.md#aislamiento-y-custodia-de-las-carreras-de-copa).

**Integridad.** Los cinco archivos de `backend/tests/Fixtures/official-results/`
se cotejaron byte a byte con `477bedd`. Los servicios, esquemas y contratos de
Copa v1 y la prueba `CupOfficialResultSourceDigestTest` conservaron sus bytes
y su cobertura pasó en la regresión. El runner, el gate, Docker y la
configuración de PHPUnit coinciden con el checkpoint de partida.

**Dictamen.** GO local para el checkpoint de corrección y recuperación de la
dependencia de B4.2. B4.2 y B4.3 siguen pendientes. E6 integrada permanece
**NOT_VALIDATED**.

## G0.3-B4.2 — Retiradas de Copa

Base `feature/withdrawals` en `125a504`, con B2, B3, B4.1 y
B3-REGRESSION-FIX consolidados. La validación utiliza el runner ordinario
y sus fixtures sintéticos en MariaDB 11.4.10. B4.2 se prueba con el recorrido
administrativo preparado. La aceptación integrada de E6 sigue
**NOT_VALIDATED**.

### Cobertura de B4.2

| Área | Comprobaciones |
| --- | --- |
| Persistencia | DDL efectivo de ambas tablas, unicidad, CHECK, FK restrictivas, cuatro triggers y migración forward-only. Lectura que rechaza procedencia, participantes, fases, resultados y causas discordantes. |
| Deporte | Semifinal por retirada, semifinal genuina, generación posterior mixta, final y tercer puesto por retirada, parejas, sucesivas y dobles retiradas. Tercer puesto con dupla ya retirada al generar y conservación de la primera resolución cuando la doble se registra después. |
| Reportes | Bloqueo con reporte pendiente o conflicto. Validación y paso a fase posterior, o rechazo por el recorrido ordinario y nueva evaluación. Conservación de reportes y revisiones genuinas. |
| Confirmación | Previews sin escrituras, digest obsoleto, reintento exacto, motivo discordante, revalidación de autor y rechazo de raíz ambiental. Separación de impedimentos deportivos e integridad técnica. |
| Liga y Copa v1 | Comparación de tablas de Liga antes y después, verificación de la versión oficial enlazada, ranking sin puntos o estadísticas ficticias. Copa v1 sigue legible y operable en cuadros legacy. |
| Guardas | D09 intacto y con historia, sustitución D10 de fases posteriores intactas, archivo, evidencias en scopes E6 y precedencia de las guardas oficiales en borrados directos y ancestrales. |
| Blade | Acceso bajo middleware de administración, Form Request, consulta, renuncia, aviso si no quedan plazas suficientes, bloqueo de reporte, preview, confirmación y visualización del resultado. Las acciones se registran únicamente en las pruebas HTTP. |
| Fallos controlados | Fallos tras INSERT de retirada, tras INSERT de resolución y durante la generación posterior con resolución heredada. Rollback con comparación exacta de tablas y repetición autorizada. Pérdida controlada del acuse de un COMMIT real, resultado incierto en la raíz y reintento exacto sobre los hechos comprometidos. |

### Matriz física W2/P-2

El observador independiente correlaciona PDO solicitante, bloqueador y
observador con `INNODB_LOCK_WAITS`. Comprueba identidad, registro e índice
PRIMARY, orden de las transacciones y publicación posterior al COMMIT.
Las barreras del harness usan plazos monotónicos. Se proyectan únicamente
recuentos, propiedades de lock y desenlaces. Los originales se custodian
fuera del repositorio con acceso del operador.

| Cruce | Desenlace comprobado |
| --- | --- |
| Reporte y reprogramación | Si la retirada compromete el partido primero, el writer queda bloqueado. Si el writer confirma primero, la preview anterior de retirada caduca. |
| Validación de un reporte pendiente | La retirada espera la resolución ordinaria y la validación confirma. Cuando confirma primero la validación, la huella de retirada anterior caduca. |
| Reset y corrección de semifinal genuina | El primero en confirmar conserva la evidencia. La retirada protege su ancla genuina o exige nueva preview si primero cambió la revisión. |
| Generación D08 y D10 | Reemplazo de semifinales intactas, generación de fases posteriores y sustitución D10, en ambos órdenes. El fixture de fase posterior se deriva de la evidencia efectiva bajo bloqueo. |
| Retiradas y reintentos | Los rivales reevalúan tras la primera retirada y se conserva la doble retirada antes de cierre. Confirmaciones idénticas devuelven un único hecho. |
| Borrado D09, categoría, campeonato y temporada | Ambos órdenes. D09 sólo elimina un cuadro intacto. Los borrados directo y ancestrales respetan también la guarda previa de Liga oficial. |
| Archivo y reapertura de Liga | Desenlaces según quién confirme el archivo primero. La reapertura sigue bloqueada por el cuadro vigente en ambos órdenes. |
| Desactivación del autor | La cuenta se relee bajo lock de identidad. Si se desactiva antes de adquirirlo, la retirada se rechaza. Si la retirada ya adquirió el lock, puede confirmar antes que la desactivación. |

### Resultados locales y HIGH-1

B4.1 en el checkpoint de partida registró **33 pruebas y 1.085 aserciones**,
con salida `0/0/0`. La primera ejecución funcional de B4.2 registró
**16 pruebas y 117 aserciones**, y la primera ejecución de Blade y
concurrencia **28 pruebas y 1.862 aserciones**, ambas con salida `0/0/0`.
El primer foco conjunto tras añadir rollback de generación, acuse incierto,
verificación de revisiones y reprogramación registró **81 pruebas y 3.216
aserciones**, con salida `0/0/0`.

La comprobación iterativa del DDL ajustó dos artefactos efectivos a la
normalización de MariaDB de `IN`, la precedencia de condiciones de
`CHECK` y el orden de las FK. Los tres intentos detectaron la discrepancia
y terminaron con `2/0/0`. El DDL quedó verificado por el runner y por la
aserción de `SHOW CREATE TABLE` de la suite funcional.

La regresión dirigida de Liga, Copa, retiradas, ranking, revisiones y
guardas ejecutó 2.666 pruebas y 64.364 aserciones. Pasaron 2.665 pruebas.
La aserción de ranking de B4.2 comparaba el ID de instancia de modelos
Eloquent recargados. La prueba compara ahora el contenido serializado de
las cuatro clasificaciones. La ejecución inicial terminó con
`1/0/0`. El foco final conjunto B4.2/B4.1 pasó **89 pruebas y 3.573
aserciones** con `0/0/0`, incluida la aserción corregida.

En el foco final, W2/P-2 registró **33 esperas reales** de B4.2 en registros
PRIMARY X/X. Hubo 31 sobre `categories`, con READ COMMITTED en ambas
sesiones. Los dos cruces de desactivación observaron `users`, con READ
COMMITTED para la retirada y REPEATABLE READ para el writer de cuenta.
Los 66 workers de B4.2 terminaron con un BEGIN y exactamente un cierre
físico, 36 COMMIT y 30 ROLLBACK, sin transacción activa y con nivel Laravel
cero. El foco de B4.1 registró otras 14 esperas PRIMARY X/X, 12 sobre
`categories` y dos sobre `championships`, con READ COMMITTED en ambas
sesiones.

La primera suite backend completa pasó 5.292 de 5.296 pruebas y ejecutó
102.959 aserciones, con salida `2/0/0`. Tres pruebas de migración oficial v1
recibieron el error 1451 al desmontar el cuadro con sus nuevas tablas
dependientes. La fixture desmonta ahora las tablas vacías en orden inverso de
dependencia y restaura el esquema completo. La cuarta prueba falló al
asignar el orden fijo 17 a una jornada cuyo orden de fábrica podía ser 17.
La mutación de prueba incrementa el orden observado y verifica el mismo
contrato de digest. Los dos ajustes afectan a fixtures.

El foco de las dos correcciones pasó **15 pruebas y 154 aserciones** con
`0/0/0`. La segunda suite backend completa, con
`--fail-on-warning --fail-on-empty-test-suite --fail-on-skipped`, pasó
**5.296 pruebas y 102.996 aserciones** en 1.027,46 s. Resultado PHPUnit,
limpieza y gate **0/0/0**. El pase completo incluye la regresión dirigida
y el foco B4.2/B4.1 sobre el estado final.

**HIGH-1.** Docker Engine local 29.10.2 y MariaDB 11.4.10. El runner
comprobó el destino aislado, la configuración efectiva y la limpieza. El
inventario independiente antes y después coincide para daemon, contenedores,
redes y volúmenes. Los tres contenedores de desarrollo mantuvieron ID,
estado, arranque y reinicios. El inventario final confirma ausencia de
recursos de testing y E2E. La evidencia original se custodió fuera del
repositorio con permisos 0700 para el directorio y 0600 para los logs.

Los cinco vectores congelados de Liga conservan sus bytes y el contrato de
digest y ciclo histórico de Copa v1 pasa en la suite completa. Pint pasó en
los 25 archivos PHP de aplicación y pruebas del inventario y se verificó
sintaxis PHP, UTF-8, LF y `git diff --check`.

**GO local para revisión y consolidación de B4.2.** B4.3 conserva la
responsabilidad de oficialización, verificación histórica y activación.
E6 integrada permanece **NOT_VALIDATED**.

### Inventario de B4.2

- `backend/app/Http/Controllers/Admin/CategoryCupParticipationController.php`
- `backend/app/Http/Requests/CupParticipationRequest.php`
- `backend/app/Services/Admin/OfficialResultReadinessIssueFormatter.php`
- `backend/app/Services/CategoryArchiveService.php`
- `backend/app/Services/CompetitionHistory/CompetitiveHistoryEvidenceReader.php`
- `backend/app/Services/CompetitionWithdrawalGuard.php`
- `backend/app/Services/CompetitiveHistoryDeletionGuard.php`
- `backend/app/Services/CupCompetition/CupRenunciationService.php`
- `backend/app/Services/CupCompetition/CupSportingProgress.php`
- `backend/app/Services/CupCompetition/CupWithdrawalEvidenceReader.php`
- `backend/app/Services/CupCompetition/CupWithdrawalEvidenceWriter.php`
- `backend/app/Services/CupCompetition/CupWithdrawalService.php`
- `backend/app/Services/EvaluateCupOfficializationReadinessService.php`
- `backend/app/Services/GenerateCupService.php`
- `backend/app/Support/Migrations/CupDrawEvidenceMigration.php`
- `backend/app/Support/Migrations/CupWithdrawalEvidenceMigration.php`
- `backend/database/migrations/2026_12_19_000001_create_cup_withdrawal_evidence.php`
- `backend/database/schema/cup-withdrawal/cup_withdrawal_resolutions.effective.sql`
- `backend/database/schema/cup-withdrawal/cup_withdrawal_resolutions.sql`
- `backend/database/schema/cup-withdrawal/cup_withdrawals.effective.sql`
- `backend/database/schema/cup-withdrawal/cup_withdrawals.sql`
- `backend/database/schema/cup-withdrawal/immutability.sql`
- `backend/resources/views/admin/categories/_cup-participation-blockers.blade.php`
- `backend/resources/views/admin/categories/_cup-progress.blade.php`
- `backend/resources/views/admin/categories/cup-participation-preview.blade.php`
- `backend/resources/views/admin/categories/cup-participation.blade.php`
- `backend/tests/Concerns/CreatesAccreditedCupFixture.php`
- `backend/tests/Feature/CategoryEntryWithdrawalServiceTest.php`
- `backend/tests/Feature/CategoryOfficialResultMigrationTest.php`
- `backend/tests/Feature/CupWithdrawalAdminTest.php`
- `backend/tests/Feature/CupWithdrawalConcurrencyTest.php`
- `backend/tests/Feature/CupWithdrawalTest.php`
- `backend/tests/Support/AncestorRaceState.php`
- `backend/tests/Support/AncestorRaceWorker.php`
- `docs/01-domain.md`
- `docs/02-architecture.md`
- `docs/04-admin-panel.md`
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/07-decisions.md`
- `docs/36-league-provenance-and-official-evidence.md`
- `docs/38-result-revision-writers.md`
- `docs/39-competitive-history-deletion-guards.md`
- `docs/40-category-administrative-archive.md`
- `docs/41-cup-withdrawals.md`
- `docs/CURRENT_STATE.md`

## G0.3-B4.3 — Preparación y reconstrucción de Copa v2

Base consolidada `8381a0c` de `feature/withdrawals`, posterior a `125a504`.
El checkpoint cubre el candidato interno `cup-source-v2`. La oficialización
persistente, reapertura, guardas oficiales y activación siguen pendientes.

| Área | Comprobación |
| --- | --- |
| Fuentes y deporte | Cuadro real de Liga v2 con semifinales, final y tercer puesto. Individuales y parejas, renuncia previa con sustitución, retirada en semifinal, tras semifinal genuina, en final y en tercer puesto. Reportes concordantes y bloqueo por reporte pendiente o doble retirada de tercer puesto. |
| Reconstrucción | Cuatro vectores comparados byte a byte con digest fijo. Consultas inspeccionadas para excluir ranking, calendario, resultados, reportes y participantes vivos. El caso genuino cambia el alias y añade una revisión después de la preparación. El candidato conserva el snapshot anterior y el prefijo original. |
| Integridad | Documento con SHA-256 recalculado y posición, semifinal, versión de Liga, prefijo, renuncia, resolución o reporte alterados. El lector rechaza las discordancias. La preparación rechaza una transacción ambiental. |
| Identidad | Captura bajo los bloqueos existentes de jugador, cuenta y autorizaciones. Un menor sin autorización usa la proyección anónima en el vector de individuales. |
| Compatibilidad | Se cotejan los cinco vectores congelados de Liga. Copa v1 conserva las expectativas históricas de digest y lifecycle. No se modifican runners, gates ni fixtures históricos. |

| Ejecución | Pruebas | Aserciones | PHPUnit / limpieza / gate |
| --- | ---: | ---: | --- |
| Foco inicial de Copa v1, B4.1, B4.2 y primer núcleo B4.3 | 114 | 3.800 | 0 / 0 / 0 |
| Preparación con identidad y fuentes B4.1/B4.2 | 6 | 127 | 0 / 0 / 0 |
| Vectores, identidad y Liga v2 en orden aleatorio con semilla 431 | 70 | 875 | 0 / 0 / 0 |
| Suite backend completa con `--fail-on-warning --fail-on-empty-test-suite --fail-on-skipped` | 5.303 | 103.137 | 0 / 0 / 0 |

La matriz focal reprodujo 47 esperas físicas en InnoDB sobre registros
PRIMARY X/X. Hubo 43 sobre `categories` y dos sobre `championships`, con
READ COMMITTED en ambas conexiones. Los dos cruces sobre `users` observaron
READ COMMITTED en la retirada y REPEATABLE READ en el escritor de cuenta,
en ambos órdenes. Se trata de W2/P-2 de B4.1 y B4.2. W2/P-2 de emisión y
reapertura de Copa v2 y los fallos después de escrituras parciales del
agregado oficial siguen pendientes.

**HIGH-1.** El foco inicial y la suite estricta utilizaron Docker Engine
29.10.2 y MariaDB 11.4.10. El runner ordinario verificó el Compose aislado,
la red interna, el destino Laravel/PDO y el tmpfs de MariaDB antes de
migrar. Comprobó la limpieza al salir. Los inventarios independientes
antes y después coincidieron en ambos pases, incluidos daemon, contenedores,
redes y volúmenes. Los tres contenedores de desarrollo conservaron
identidad, estado, instante de arranque, reinicios y montajes. Los
inventarios iniciales y finales carecían de recursos de testing o E2E.
Los originales permanecen fuera del repositorio con directorio 0700 y
archivos 0600. Se compararon además los cinco vectores de Liga con HEAD
byte a byte.

El foco de consumidores React pasó **76 pruebas en 11 archivos**. ESLint
y la compilación Vite pasaron con Node 22.23.0. El pase frontend completo
registró 821 pruebas correctas y cinco fallos en dos archivos. El
compilador de conocimiento rechaza el alias de instrucciones versionado
`knowledge/CLAUDE.md` como Markdown fuera de las colecciones. El fichero
procede de `0c4da82`. El estado de ese compilador y sus pruebas se conserva
fuera del cambio de Copa. La activación B4.3 y su E2E siguen pendientes.

Los vectores nuevos, sus hashes y el perímetro de verificación se detallan
en el [contrato B4.3](41-cup-withdrawals.md#6-b43--evidencia-cup-source-v2).
**NO-GO para el cierre local de B4.** E6 integrada permanece **NOT_VALIDATED**.

### Inventario del checkpoint parcial B4.3

- `backend/app/Services/CupCompetition/CupOfficialSourceV2.php`
- `backend/app/Services/CupCompetition/CupQualificationReader.php`
- `backend/app/Services/CupCompetition/CupSportingProgress.php`
- `backend/app/Services/CupCompetition/CupWithdrawalEvidenceReader.php`
- `backend/app/Services/CupCompetition/CupWithdrawalService.php`
- `backend/app/Services/CupCompetition/LoadCupOfficialSourceV2.php`
- `backend/app/Services/CupCompetition/PrepareCupOfficialEvidenceV2.php`
- `backend/app/Services/CupCompetition/VerifyCupOfficialSourceV2.php`
- `backend/app/Services/GameMatchResultRevisionWriter.php`
- `backend/app/Services/MatchScoreRulesService.php`
- `backend/tests/Feature/CupOfficialSourceV2Test.php`
- `backend/tests/Fixtures/official-results/cup-source-v2-later.json`
- `backend/tests/Fixtures/official-results/cup-source-v2-played.json`
- `backend/tests/Fixtures/official-results/cup-source-v2-renunciation.json`
- `backend/tests/Fixtures/official-results/cup-source-v2-semi.json`
- `docs/01-domain.md`
- `docs/02-architecture.md`
- `docs/04-admin-panel.md`
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/36-league-provenance-and-official-evidence.md`
- `docs/38-result-revision-writers.md`
- `docs/39-competitive-history-deletion-guards.md`
- `docs/40-category-administrative-archive.md`
- `docs/41-cup-withdrawals.md`
- `docs/CURRENT_STATE.md`

## G0.3-B4.3b — Agregado oficial de Copa v2

Base `e2d1a16` de `feature/withdrawals`, árbol limpio y sincronizado con
origin. El bloque implementa servicios internos de Copa v2 sin activar rutas
Blade, generación ordinaria ni consumidores React.
[Contrato](41-cup-withdrawals.md#7-b43b--agregado-oficial-de-copa-v2).

| Área | Comprobación |
| --- | --- |
| Vectores | Los cuatro vectores de B4.3a emitidos con `PersistCupOfficialResultV2` producen los bytes y digests fijados. Primera versión con ordinal 1, cuatro posiciones, orígenes `played`/`walkover`, snapshots solo de partidos genuinos y ninguna fila de Copa v1. La verificación histórica excluye por inspección de consultas categorías, inscripciones, partidos, rondas, jugadores, parejas, usuarios, reportes y autorizaciones vivas. La evidencia de Liga queda intacta. |
| Historia | Cambio de alias tras emitir, reapertura, corrección genuina del tercer puesto, segunda y tercera emisión. La primera versión conserva sus filas salvo el lifecycle, sigue verificando byte a byte y el diario solo crece por su final. |
| Disponibilidad | Sin cuadro acreditado, cuadro sin procedencia (v1), reporte y partidos pendientes, doble retirada en tercer puesto, `ready` con ordinal, ya oficial, archivo y fallo técnico ante un tanteo alterado. El evaluador no escribe y el writer rechaza cada bloqueo con su excepción. |
| Discriminación | Copa v1 resuelve como v1, conserva su ganador y su reapertura, y deja editable el tercer puesto. La reapertura v1 rechaza v2 y viceversa. El borrado privilegiado de las filas v2 falla cerrado en resolutor, reaperturas y guarda de partido. |
| Integridad | Once manipulaciones rechazadas: tanteo de snapshot, ordinal, digest y auditoría de la raíz, ganador v1 insertado, identidad y origen de posición, coordenadas con digest recalculado, coordenadas de otra raíz, trayectoria y prefijo de revisiones con digests recalculados. El emisor eliminado conserva su copia inmutable. |
| Protección | Con v2 vigente se bloquean resultado de semifinales, final y tercer puesto, reporte y reprogramación del tercer puesto, generación D10, borrado D09 y retiradas. El archivo preserva la versión y la reapertura vuelve a liberar el tercer puesto. |
| Atomicidad | Fallos controlados tras insertar raíz, fuente, posiciones o snapshots y alteración de la raíz antes del cotejo final: ROLLBACK completo, contadores [1,0,1], estado idéntico y reintento correcto. COMMIT sin acuse: `commit_uncertain`, versión verificable y reintento rechazado por versión vigente. Rechazo de transacción ambiental. |
| Migración | DDL efectivo literal, cuatro triggers, CHECK (4025), UNIQUE (1062), FK (1452), inmutabilidad (45000), raíz, cuadro y categoría protegidos, ausencia de backfill, colisión sin diario, ACK perdido con diario `prepared, ddl_in_flight` que bloquea el replay y `down()` prohibido. |

### Concurrencia W2/P-2

`CupOfficialResultV2ConcurrencyTest` ejecuta 46 casos con dos procesos PHP,
PDO independientes y un observador root. Cruces de emisión contra emisión,
retirada en final y en tercer puesto, reporte, validación, reset y
corrección del tercer puesto, generación D10, borrado D09, borrado directo y
ancestral de categoría, campeonato y temporada, archivo, desactivación del
emisor y revocación de identidad. Cruces de reapertura contra emisión,
reapertura, reset y corrección del tercer puesto, reapertura de Liga,
archivo y borrado directo y ancestral. Cada cruce con efecto dependiente del
orden se ejecuta en ambos órdenes.

Se observaron 46 esperas físicas sobre registros PRIMARY X/X. Hubo 42 en
`categories` con READ COMMITTED en ambas conexiones, y dos en `users` y dos
en `public_identity_authorizations` con READ COMMITTED en la raíz E6 y
REPEATABLE READ en el escritor de cuenta o autorización, en ambos órdenes.
Las 92 resoluciones de workers fueron 56 COMMIT con contadores [1,1,0] y 36
ROLLBACK con [1,0,1], sin transacción física abierta al salir. Ningún estado
intermedio se publicó durante la espera.

| Ejecución | Pruebas | Aserciones | PHPUnit / limpieza / gate |
| --- | ---: | ---: | --- |
| Base focal B4.3a antes de cambiar código | 7 | 141 | 0 / 0 / 0 |
| `CupOfficialResultV2Test` | 28 | 314 | 0 / 0 / 0 |
| `CupOfficialEvidenceMigrationTest` | 4 | 49 | 0 / 0 / 0 |
| `CupOfficialResultV2ConcurrencyTest` | 46 | 3.479 | 0 / 0 / 0 |
| Suite backend completa | 5.381 | 106.996 | 0 / 0 / 0 |
| Suite backend completa con `--fail-on-warning --fail-on-empty-test-suite --fail-on-skipped` | 5.381 | 106.999 | 0 / 0 / 0 |

**HIGH-1.** Todas las ejecuciones usaron el runner ordinario con MariaDB
11.4.10 aislada y terminaron con `test-stack-gate: result=0 cleanup=0
gate=0`, salvo las iteraciones intermedias con fallos de prueba ya
corregidos, que también limpiaron el stack (`cleanup=0 gate=0`). Los
inventarios de contenedores, volúmenes y redes anteriores y posteriores
coinciden. Los tres contenedores de desarrollo conservaron identidad,
instante de arranque y cero reinicios. No quedaron recursos de testing ni
E2E; el único nombre coincidente es un contenedor Sail detenido desde mayo,
ya presente en el inventario inicial. Los inventarios quedan fuera del
repositorio.

Se cotejaron byte a byte con HEAD los nueve vectores congelados: cinco de
Liga, incluido `league-source-v1`, y cuatro de Copa v2. El frontend no se
modificó y no se ejecutó su regresión completa.

### Reprogramación del tercer puesto

`test_third_place_rescheduling_keeps_v1_history_and_is_rejected_under_current_v2`
usa los recorridos reales: las rutas API `request-reschedule` y
`confirm-reschedule` con usuarios participantes y el cambio administrativo
de calendario de `MatchResultService`.

| Caso | Resultado |
| --- | --- |
| Copa v1 oficial | Con el tercer puesto devuelto a `scheduled`, la solicitud y la confirmación pactadas responden 200, trasladan horario y pista, validan ambas solicitudes y no añaden revisiones de resultado. El cambio administrativo posterior también se aplica. El agregado v1 queda intacto. |
| Copa v2 vigente | Una solicitud registrada antes de la emisión no puede confirmarse después: 409 con el mensaje de `OfficialResultMutationBlockedException`. Una solicitud nueva sobre el partido validado mantiene el 422 histórico y el cambio administrativo de calendario queda bloqueado por la guarda. |
| Conservación | `game_matches`, incluida la ocupación de pista derivada de horario y pista, `match_reschedule_requests`, `game_match_result_revisions`, `match_result_reports` y las seis tablas del agregado oficial quedan idénticos, y el verificador devuelve la misma reconstrucción. |
| Reapertura | Tras reabrir la versión v2 y devolver el partido a `scheduled`, la misma confirmación se aplica. La versión reabierta conserva su documento. |

El cambio solo añade la prueba y no modifica código de aplicación, así que no se
repitieron las dos suites backend completas.

| Ejecución | Pruebas | Aserciones | PHPUnit / limpieza / gate |
| --- | ---: | ---: | --- |
| Prueba de reprogramación aislada | 1 | 22 | 0 / 0 / 0 |
| `CupOfficialResultV2Test`, `CupOfficialEvidenceMigrationTest`, `CupOfficialSourceV2Test`, `CupOfficialResultLifecycleTest` y `MatchRescheduleWorkflowTest` | 106 | 941 | 0 / 0 / 0 |

El equipo se reinició a las 05:30:30 del 2026-12-20, antes de estas dos
ejecuciones. El reinicio vació los inventarios temporales del día anterior
y arrancó los contenedores de desarrollo. Tras las ejecuciones, los tres
contenedores de desarrollo mantienen el arranque del sistema y cero
reinicios. No quedan contenedores, volúmenes ni redes de testing o E2E,
salvo el contenedor Sail detenido desde mayo y ya inventariado.

**GO local para revisar el checkpoint B4.3b.** B4 sigue abierto hasta B4.3c.
E6 integrada permanece **NOT_VALIDATED**.

### Inventario de B4.3b

- `backend/app/Http/Controllers/Admin/CategoryOfficialResultController.php`
- `backend/app/Services/CategoryArchiveService.php`
- `backend/app/Services/CompetitionHistory/CompetitiveHistoryEvidenceReader.php`
- `backend/app/Services/CompetitiveHistoryDeletionGuard.php`
- `backend/app/Services/CupCompetition/CupOfficialCoordinatesV1.php`
- `backend/app/Services/CupCompetition/CupOfficialSchemaResolver.php`
- `backend/app/Services/CupCompetition/EvaluateCupOfficializationReadinessV2.php`
- `backend/app/Services/CupCompetition/LoadCupOfficialSourceV2.php`
- `backend/app/Services/CupCompetition/PersistCupOfficialResultV2.php`
- `backend/app/Services/CupCompetition/ReopenCupOfficialResultV2.php`
- `backend/app/Services/CupCompetition/VerifyCupOfficialResult.php`
- `backend/app/Services/CupOfficializationReadiness.php`
- `backend/app/Services/LeagueCompetition/VerifyLeagueOfficialResult.php`
- `backend/app/Services/OfficialResultConflict.php`
- `backend/app/Services/OfficialResultMutationGuard.php`
- `backend/app/Services/OfficializeLeagueResultService.php`
- `backend/app/Services/ReopenCupResultService.php`
- `backend/app/Support/Migrations/CupOfficialEvidenceMigration.php`
- `backend/database/migrations/2026_12_19_000002_create_cup_official_evidence.php`
- `backend/database/schema/cup-official-v2/cup_official_participants.effective.sql`
- `backend/database/schema/cup-official-v2/cup_official_participants.sql`
- `backend/database/schema/cup-official-v2/cup_official_sources.effective.sql`
- `backend/database/schema/cup-official-v2/cup_official_sources.sql`
- `backend/database/schema/cup-official-v2/immutability.sql`
- `backend/tests/Concerns/CreatesAccreditedCupFixture.php`
- `backend/tests/Feature/CategoryOfficialResultMigrationTest.php`
- `backend/tests/Feature/CupOfficialEvidenceMigrationTest.php`
- `backend/tests/Feature/CupOfficialResultV2ConcurrencyTest.php`
- `backend/tests/Feature/CupOfficialResultV2Test.php`
- `backend/tests/Feature/CupOfficialSourceV2Test.php`
- `backend/tests/Support/AncestorRaceState.php`
- `backend/tests/Support/AncestorRaceWorker.php`
- `docs/01-domain.md`
- `docs/02-architecture.md`
- `docs/04-admin-panel.md`
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/36-league-provenance-and-official-evidence.md`
- `docs/38-result-revision-writers.md`
- `docs/39-competitive-history-deletion-guards.md`
- `docs/40-category-administrative-archive.md`
- `docs/41-cup-withdrawals.md`
- `docs/CURRENT_STATE.md`

## FRONTEND-REGRESSION-FIX — Compilación de Knowledge

Base `0a10708` de `feature/withdrawals`, con B4.3a consolidado y árbol
limpio. Se reprodujeron los cinco fallos con el runner ordinario de
Vitest sobre el corpus real.

| Archivo de pruebas | Casos que fallaban |
| --- | --- |
| `frontend/scripts/knowledge/compiler.test.js` | `valida el corpus completo, sus colecciones y exclusiones`, `mantiene versionado el artefacto exactamente sincronizado con el corpus`, `mantiene sincronizada la proyección pública versionada` |
| `frontend/scripts/knowledge/publicProjection.test.js` | `produce bytes deterministas para los dos artefactos del corpus real`, `mantiene sincronizada la proyección real con 40 documentos y la tabla REG-006` |

Los cinco casos lanzaron `KnowledgeValidationError: CLAUDE.md: documento
Markdown fuera de las colecciones aprobadas.` La CLI `knowledge:check`
reprodujo el mismo diagnóstico con el código `COLLECTION_UNKNOWN`.
`discoverKnowledge` encontró el archivo en la raíz y, al no estar en
`EXCLUDED_MARKDOWN`, intentó asignarle colección antes de cualquier
compilación o proyección. La inspección del historial muestra que
`0c4da82` añadió `knowledge/CLAUDE.md` con `@AGENTS.md` y mantuvo la
configuración de exclusiones de su padre. La reproducción se hizo en
`0a10708`. La atribución al commit de origen procede de esa comparación
de Git.

La corrección añade la ruta exacta `CLAUDE.md` a la lista existente de
exclusiones. El fixture de descubrimiento compila documentos válidos
junto a ambos archivos de instrucciones y comprueba su ausencia en las
salidas canónica y pública. El caso negativo sigue rechazando Markdown
desconocido y también comprueba que un `CLAUDE.md` con el mismo nombre
fuera de la ruta permitida recibe `COLLECTION_UNKNOWN`.
[Contrato de descubrimiento](11-knowledge-pipeline.md#4-colecciones-actuales).

| Validación con Node 22.23.0 | Resultado |
| --- | --- |
| Selección de los cinco fallos después de corregir | 5 de 5 correctos |
| Suites completas de compilación y proyección de Knowledge | 63 pruebas correctas en 2 archivos |
| `npm run test:run` | 827 pruebas correctas en 99 archivos |
| `npm run knowledge:check` | 40 documentos en 4 colecciones en cada artefacto, 6 exclusiones explícitas |
| `npm run lint` y `npm run build` | Correctos, incluidas las comprobaciones Legal y SEO del build |
| Tipos | El frontend JavaScript carece de comprobador de tipos configurado |

La compilación en memoria reprodujo los dos JSON versionados byte a byte
y la salida de Vite carece de referencias a las instrucciones. Se
conservan el contenido y los archivos de control versionados de
`knowledge/`, el backend y sus evidencias de B4.3a.

**GO local para la corrección frontend.** B4.3b y B4.3c siguen pendientes.
E6 integrada permanece **NOT_VALIDATED**.

## G0.3 B4.3c — Activación operacional de Copa v2

Base `feature/withdrawals@af0ed3a`, árbol limpio y rama remota coincidente al
inicio. La implementación conserva B4.1, B4.2, B4.3a y B4.3b como fuentes
de la generación, la resolución y la evidencia acreditada.
[Contrato activo](41-cup-withdrawals.md#79-activación-operacional-b43c).

### Recorridos

- HTTP Blade de Liga oficial, renuncia previa y sustitución, generación de
  semifinales, retirada, cierre de fases, emisión y reapertura. El detalle
  reconstruye las cuatro posiciones y la versión reabierta.
- HTTP público y de participante de resultados, cuadro, partido, calendario,
  workflows y acciones pendientes. La exportación distingue tanteos y
  resoluciones. Las pruebas comprueban identidad pública en la emisión y
  revocación posterior, reservas previas y exclusión de motivos privados.
- La regresión histórica comprueba la generación de fases posteriores, la
  consulta de campeón, la emisión y reapertura de v1, y mantiene su contrato
  de resultado histórico. Los rankings siguen consumiendo marcadores
  genuinamente validados.
- Playwright usa perfiles sintéticos en el runner E2E ordinario. La Copa v1
  empieza con un cuadro histórico. Las dos Copas v2 completan Liga oficial y
  generación desde Blade, una con partidos disputados y la otra con retirada.

### W2/P-2

Se observaron seis esperas físicas en la fila PRIMARY de la categoría, con
dos conexiones de aplicación y un observador MariaDB independientes en
cada cruce.

| Cruce HTTP, ambos órdenes | Bloqueos | Resultado observado |
| --- | --- | --- |
| D08 frente a renuncia | X/X, READ COMMITTED | El sorteo consume la renuncia si esta confirma primero. En el otro orden, la renuncia revierte y se conservan las primeras cuatro plazas. |
| Emisión frente a retirada en tercer puesto | X/X, READ COMMITTED | Si la retirada confirma primero, la emisión acredita dos posiciones por retirada y tres resultados genuinos. Si emite primero, revierte por clasificación incompleta y luego confirma la retirada. |
| Consulta pública frente a reapertura Blade | X/S y S/X, READ COMMITTED en el writer y REPEATABLE READ en el lector | La respuesta contiene las cuatro posiciones vigentes o una Copa nula tras la reapertura, con la Liga intacta. |

Cada petición efectúa una sola transacción física. Se comprobaron diez
COMMIT y dos ROLLBACK, la salida de los doce workers sin transacción abierta,
el estado anterior a liberar la espera y el resultado final. Las barreras PDO
y los ACK se correlacionaron con la espera de InnoDB. El resumen local vive
en `tmp/b43c/w2-p2-http.json` y la evidencia completa en el log del runner.
La regresión vuelve a ejecutar los cruces internos de B4.1 a B4.3b.

### Resultados locales

| Ejecución | Resultado |
| --- | --- |
| Backend focal estricto sobre código corregido | 41 pruebas y 2.374 aserciones. PHPUnit, limpieza y gate con salida 0. |
| Frontend completo final | 99 archivos y 830 pruebas correctas. |
| Frontend dirigido a los consumidores de Copa | 9 archivos y 73 pruebas correctas. |
| Calidad frontend | ESLint y compilación Vite de producción correctos. |
| Playwright ordinario `bash frontend/scripts/run-e2e.sh cup.spec.js` | 3 recorridos Chromium correctos en 32,7 s. |
| Backend completo estricto | 5.393 pruebas y 107.553 aserciones en 1.102,69 s. PHPUnit, limpieza y gate con salida 0. |

El paso E2E de retirada descubrió que el normalizador React descartaba
`cup_sporting_state` aunque el calendario lo devolviera. Se conserva ahora
su forma pública tipada y hay una prueba del normalizador. La ejecución
también comprobó CSRF, la ausencia de tanteos y reportes en la Copa
resuelta por retirada y la conservación del campeón de v1.

La lista de mensajes seguros de calendario incorpora los rechazos
controlados de B4.1 y B4.2. La proyección de lectura se integró sin cambiar
el modelo de partido cubierto por la huella de D07–D10. Se corrigieron
fixtures sintéticos con empate de Liga o colisión de pista y la barrera
del lector que observaba la reapertura.

### HIGH-1

Los inventarios `before.*` y `after.*` de `tmp/b43c/` conservan la evidencia
anterior y posterior. Coinciden la identidad, el arranque y los montajes de
`galotxas-app-1`, `galotxas-db-1` y `galotxas-web-1`. Los tres registran
cero reinicios y MariaDB registra cero transacciones físicas abiertas en
ambos inventarios. Los runners retiraron sus contenedores, redes y volúmenes.
Playwright también limpió sus directorios de resultados.

En el inventario final figuran cuatro contenedores, un volumen y una red del
proyecto ajeno `galis`, identificados mediante sus etiquetas Compose. El
inventario inicial incluía además el contenedor Node `peaceful_burnell`,
ausente al final. Los recursos de otros proyectos quedaron fuera de las
operaciones del bloque. Se conservaron los cinco contenedores detenidos
que ya figuraban en el inventario inicial.

### Dictamen

**GO local para B4.3c y para el cierre funcional de B4.** Los logs completos
se conservan en `tmp/b43c/`. Los nueve vectores canónicos coinciden byte a
byte con `af0ed3a`. El contrato histórico de Copa v1 pasa sus pruebas de
regresión y Playwright. E6 integrada permanece **NOT_VALIDATED**.

### Inventario exacto

El bloque afecta a 62 archivos. Los tres archivos nuevos aparecen con el estado «nuevo».

#### Backend de aplicación y fixtures E2E

- `backend/app/Http/Controllers/Admin/CategoryController.php`
- `backend/app/Http/Controllers/Admin/CategoryCupParticipationController.php`
- `backend/app/Http/Controllers/Admin/CategoryOfficialResultController.php`
- `backend/app/Http/Controllers/Api/V1/CategoryController.php`
- `backend/app/Http/Controllers/Api/V1/MatchController.php`
- `backend/app/Http/Controllers/Api/V1/MyDashboardController.php`
- `backend/app/Http/Resources/CategoryScheduleRoundResource.php`
- `backend/app/Http/Resources/ParticipantMatchResource.php`
- `backend/app/Http/Resources/PublicMatchResource.php`
- `backend/app/Http/Resources/PublicOfficialCupResultResource.php`
- `backend/app/Http/Responses/ScheduleMutationResponse.php`
- `backend/app/Services/Admin/CategoryOfficialResultsPresentationService.php`
- `backend/app/Services/Admin/OfficialResultReadinessIssueFormatter.php`
- `backend/app/Services/CompetitionExport/BuildCategoryCompetitionExportDocumentService.php`
- `backend/app/Services/CompetitionExport/CompetitionExportResultProjector.php`
- `backend/app/Services/CupCompetition/CupOfficialSchemaResolver.php`
- `backend/app/Services/EvaluateCupOfficializationReadinessService.php`
- `backend/app/Services/GenerateCupService.php`
- `backend/app/Services/MatchWritePrecondition.php`
- `backend/app/Services/PublicCategoryOfficialResultsService.php`
- `backend/database/seeders/E2ESmokeSeeder.php`
- `backend/resources/views/admin/categories/_archived-match-row.blade.php`
- `backend/resources/views/admin/categories/cup-participation.blade.php`
- `backend/resources/views/admin/categories/official-results/show.blade.php`
- `backend/resources/views/admin/categories/show.blade.php`
- `backend/routes/web.php`
- `backend/app/Services/CupCompetition/CupMatchSportingState.php` (nuevo)
- `backend/app/Services/CupCompetition/CupOfficialResultWorkflow.php` (nuevo)

#### Pruebas backend

- `backend/tests/Feature/AdminCategoryOfficialResultTest.php`
- `backend/tests/Feature/CupDrawConcurrencyTest.php`
- `backend/tests/Feature/CupOfficialResultV2ConcurrencyTest.php`
- `backend/tests/Feature/CupProtectedMutationHttpTest.php`
- `backend/tests/Feature/CupWithdrawalAdminTest.php`
- `backend/tests/Feature/GenerateCupServiceTest.php`
- `backend/tests/Feature/ResultRevisionRegenerationFailureTest.php`
- `backend/tests/Support/AncestorRaceWorker.php`
- `backend/tests/Feature/CupOperationalHttpTest.php` (nuevo)

#### Frontend y Playwright

- `frontend/e2e/cup.spec.js`
- `frontend/src/components/Competition/CupBracket.jsx`
- `frontend/src/components/Competition/CupBracket.test.jsx`
- `frontend/src/components/MatchCard.jsx`
- `frontend/src/components/MatchWorkflow/MatchWorkflow.jsx`
- `frontend/src/features/competition/categoryScheduleContract.js`
- `frontend/src/features/competition/categoryScheduleContract.test.js`
- `frontend/src/pages/Competition/competitionPresentation.js`
- `frontend/src/pages/Cup/CupPage.jsx`
- `frontend/src/pages/Cup/CupPage.test.jsx`
- `frontend/src/pages/MatchDetails.jsx`
- `frontend/src/pages/Schedule.module.css`

#### Documentación

- `docs/01-domain.md`
- `docs/02-architecture.md`
- `docs/03-api-contract.md`
- `docs/04-admin-panel.md`
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/21-privacy-hardening-and-public-identity.md`
- `docs/36-league-provenance-and-official-evidence.md`
- `docs/38-result-revision-writers.md`
- `docs/39-competitive-history-deletion-guards.md`
- `docs/40-category-administrative-archive.md`
- `docs/41-cup-withdrawals.md`
- `docs/CURRENT_STATE.md`

## G0.3-B5 — Cierre integrado de la lógica competitiva

Base `feature/withdrawals@99201d7`, árbol limpio. El bloque revisa la
composición de B1–B4 sin cambiar código de aplicación, contratos ni vectores.
Los contratos de referencia son los documentos [01](01-domain.md),
[36](36-league-provenance-and-official-evidence.md),
[38](38-result-revision-writers.md),
[39](39-competitive-history-deletion-guards.md),
[40](40-category-administrative-archive.md) y [41](41-cup-withdrawals.md),
junto con las decisiones E1–E5 de [07](07-decisions.md#g03--continuidad-de-liga-v2-dp-1-dm-2-y-e1e5).

### Matriz integrada

| Interacción | Evidencia que la acredita | Estado tras B5 |
| --- | --- | --- |
| Retirada de Liga y rankings (B1) | `RankingServicesTest`: categoría y campeonato excluyen el partido completo, mientras temporada y general conservan el resultado genuino. | Acreditada también dentro del recorrido integrado. |
| Procedencia, revisiones y Liga v2 con retirada (B2.c3–c6, B3) | `LeagueOfficialEvidenceV2Test`, `LeagueProvenanceOperationalTest` y carreras B3: participante no elegible, cancelaciones `not_played`, vectores y verificador. | Reutilizada. Sin cambios desde B3. |
| Selección de Copa desde Liga oficial (B4.1) | `CupDrawFromOfficialLeagueTest`: solo v2 vigente y verificable, top cuatro, renuncias sucesivas, renuncias que sobreviven a la reapertura y bloqueo `league_reopen_cup_draw`. | Las fixtures partían de Ligas sin retirada. **Brecha cubierta en B5.** |
| Renuncias, retiradas y resoluciones de Copa (B4.2) | `CupWithdrawalTest`, `CupWithdrawalConcurrencyTest`, `CupWithdrawalAdminTest` y `CupOperationalHttpTest`. | Reutilizada. Ahora también se compone con una Liga v2 que contiene una retirada. |
| Oficialización y reconstrucción histórica de Copa v2 (B4.3) | `CupOfficialSourceV2Test`, `CupOfficialResultV2Test`, cruces W2/P-2 de B4.3b–c y cuatro vectores. | Reutilizada. La referencia de Liga se verifica ahora con una retirada previa. |
| E4: frontera de composición | Pruebas de B2.c3+c4. `CupProtectedMutationConcurrencyTest` comprueba el rechazo «existe una ronda de Copa». | El recorrido integrado observa la precedencia efectiva: con Liga oficial vigente, `OfficialResultMutationGuard` (impacto `PARTICIPANTS`) rechaza la retirada de Liga antes de comprobar la Copa. Ambas guardas cierran el paso y no se escribe evidencia. |
| E6 y DM-2 entre bloques | Registro D01–D10 de [39](39-competitive-history-deletion-guards.md#estado-por-operación), `CategoryArchiveTest` y `CupWithdrawalTest::test_direct_and_ancestral_guards_delegate_to_b4_history_and_archive_preserves_it`. | Reutilizada. Sin cruce nuevo. E6 integrada sigue **NOT_VALIDATED**. |
| Compatibilidad v1 y E1–E5 | Vector `league-source-v1`, Copa v1 en `CupOfficialResultV2Test`, `CupDrawFromOfficialLeagueTest` y Playwright B4.3c. E1/E2 excluyen la adopción legacy. | Reutilizada. No se implementa adopción ni regularización retroactiva. |

### Prueba añadida

`backend/tests/Feature/CompetitiveWithdrawalJourneyTest.php` recorre un
campeonato sintético individual de seis entradas con calendario D07 real:

1. La entrada más fuerte gana un partido genuino y se retira. Sus otros
   cuatro partidos quedan `not_played`. El partido genuino conserva sus
   bytes y la evidencia de retirada se captura.
2. La retirada no altera la temporada ni el general. La categoría tiene
   cinco filas con cuatro partidos cada una, y el campeonato excluye al
   jugador retirado.
3. Blade oficializa la Liga v2. El retirado figura como participante no
   elegible y la clasificación tiene cinco posiciones.
4. El primero de Liga renuncia. Blade genera la Copa con las posiciones 2–5
   (1v4 y 2v3), sin el retirado ni el renunciante.
5. Una retirada de Liga posterior queda rechazada sin escribir evidencia.
6. Una retirada en semifinal no modifica ningún ranking. Las finales
   proceden del cuadro acreditado y se juega la final.
7. Blade oficializa la Copa v2. La referencia de Liga coincide en ID,
   versión, esquema y digest. La selección registra las posiciones 2–5, con
   una renuncia, una retirada y las fuentes `played, played, walkover,
   walkover`.
8. Al final, el verificador de Liga reproduce el mismo payload y los mismos
   participantes. La evidencia de retirada, el partido genuino y el ranking
   de categoría quedan intactos. La API pública devuelve cinco filas de Liga
   y cuatro posiciones de Copa, sin el motivo privado.

La prueba es secuencial y no introduce un cruce concurrente nuevo. Los
cruces físicos de cada par siguen acreditados por B3 y B4.1–B4.3c, por lo
que no se repite W2/P-2.

### Ejecuciones

Runner ordinario con `--without-tty --fail-on-warning
--fail-on-empty-test-suite --fail-on-skipped`. Logs en `tmp/b5/`.

| Ejecución | Resultado |
| --- | --- |
| `focal-1` | 1 error. La fixture de Liga no crea `CategoryRegistration` y la retirada exige con razón la inscripción aprobada. Se añadieron inscripciones aprobadas. |
| `focal-2` | 1 error de test. La tabla de versiones de confirmación no tiene `id`, por lo que el snapshot ordena por fila completa. |
| `focal-3` | 1 fallo de expectativa. La guarda de Liga oficial precede a la de Copa, como se describe en la matriz. |
| `focal-4` | 1 fallo de expectativa. El payload canónico ordena las claves de la referencia de Liga y se compara sin depender del orden. |
| `focal-5` | **1 prueba, 38 aserciones.** `result=0 cleanup=0 gate=0`. |
| `focal-joint` con `CupOperationalHttpTest` | **5 pruebas, 148 aserciones.** `result=0 cleanup=0 gate=0`. Comprueba el aislamiento entre clases con `DatabaseTruncation`. |

Ningún fallo procede del código de aplicación. Las cuatro correcciones
afectan solo a la prueba nueva.

### Evidencias reutilizadas

No cambia código de aplicación, migraciones, fixtures compartidas ni el
runner. Se reutiliza sin repetir la regresión de cierre de B4.3c: backend
completo **5.393 pruebas / 107.553 aserciones**, frontend **830 pruebas**,
tres recorridos Playwright, W2/P-2 de B3 y B4.1–B4.3c, y HIGH-1. La
suite completa no se repite porque el bloque solo añade una clase de prueba
independiente.

### HIGH-1 y vectores

Los inventarios `tmp/b5/before.*` y `tmp/b5/after.*` coinciden en
contenedores, redes y volúmenes, en la identidad, arranque, reinicios y
montajes de `galotxas-app-1`, `galotxas-db-1` y `galotxas-web-1`, y en cero
transacciones InnoDB abiertas. Los nueve vectores de
`backend/tests/Fixtures/official-results/` coinciden byte a byte con
`tmp/b43c/vectors.sha256`.

### Límites

- La evidencia es de nivel 1: PHPUnit con MariaDB desechable y datos
  sintéticos. No sustituye la aceptación funcional local con copia
  anonimizada ni la de staging.
- El recorrido integrado es individual. Dobles conserva su cobertura por
  bloque: Liga v2 dobles, renuncia de un miembro y retirada de pareja en
  Copa.
- La retirada de Liga no tiene superficie Blade ni API. El recorrido la
  invoca por servicio, igual que las pruebas de B1–B3. Corresponde a G0.4.
- E6 integrada permanece **NOT_VALIDATED** hasta G0.5.

### Dictamen

**GO local de B5 y cierre de la lógica competitiva G0.3.** No se detectaron
defectos de aplicación. La única brecha verificable era la composición
retirada de Liga → Liga v2 → Copa v2 con renuncia y retirada. Queda cubierta
por una prueba integrada.

### Inventario exacto

- `backend/tests/Feature/CompetitiveWithdrawalJourneyTest.php` (nuevo)
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/CURRENT_STATE.md`

## G0.4 — Incidencias de Liga, retirada administrativa y presentación

Base: `feature/withdrawals@660dc5c` con el árbol limpio. El contrato está en
[42](42-league-incidents-and-withdrawal-administration.md) y la decisión en
[07](07-decisions.md#g04--resolución-auditada-de-incidencias-de-liga). La
validación es selectiva: la regresión completa, la aceptación de E6 integrada
y la auditoría global corresponden a G0.5.

### Pruebas añadidas

| Prueba | Acredita |
| --- | --- |
| `LeagueIncidentResolutionTest` (7) | Recorrido Blade completo: reporte huérfano y solicitud pendiente bloquean la retirada; cierre con conjunto incorrecto, huella caducada y motivo vacío rechazados; reintento exacto idempotente y reintento discordante rechazado; jugadores sin poder confirmar ni reutilizar la evidencia cerrada; evidencia original intacta; retirada con declaración colectiva, previsualización caducada e idempotencia; temporada y general sin cambios y categoría sin el retirado; solicitud pendiente en partido validado que bloquea la oficialización y se cierra sin alterar el resultado; Liga v2 por Blade con `incident_resolutions` y generación de Copa sin el retirado; API pública con `league_withdrawal` y `withdrawn`, sin motivo ni evidencia. También: cierre de solicitud compatible con un resultado genuino posterior; guardas `ordinary_result_route`, `reports_resolved_by_result`, `no_open_evidence`, archivo y pertenencia (404); copias vivas discordantes o ajenas → `inconsistent_incident_resolution`; triggers 45000, FK y protección E6 al borrar la categoría; dobles por Blade con integrante, atestación especial obligatoria, pareja íntegra, `workflow` y `reschedule-workflow` con `league_withdrawal`, Mi Panel y exportación PDF; invitado, no administrador, administrador inactivo y CSRF (419) en las cinco rutas nuevas. |
| `LeagueIncidentEvidenceV2Test` (11) | Vector nuevo `league-source-v2-incidents.json` emitido y reconstruido desde fuentes reales (digest `c4a42213…03af`), sin motivo, actor, fecha, operación ni comentario. `decode` rechaza nueve daños: resolución eliminada, evidencia o digest alterados, ancla posterior a la retirada, partido ajeno, lista vacía, duplicado, marcador y jugador. Los vectores v2 anteriores no contienen la clave y siguen decodificando. |
| Frontend (Vitest) | Contrato del calendario (`league_withdrawal`, `withdrawn`, rechazo de outcomes desconocidos), etiquetas de presentación, calendario, detalle del partido y flujo del participante. |
| Playwright `league-withdrawal.spec.js` | Admin valida la primera jornada, registra la retirada desde Blade con las dos declaraciones y React muestra «No disputado por retirada» y «· Retirado» sin el motivo. CSRF ausente → 419. Seeder E2E: categoría `liga-retirada-e2e`. |

### Resultados

- Backend focal (35 clases: retirada, Liga v2, clasificador, E6, archivo,
  escritores, Copa v1/v2, privacidad, exportación y API):
  **902 / 7.254 PASS**. La regresión focal intermedia sobre el mismo núcleo
  dio 600 / 4.505 PASS tras la etapa 1.
- Frontend: **99 archivos / 836 pruebas PASS**. ESLint sin hallazgos en los
  archivos modificados.
- Playwright: `league-withdrawal.spec.js` y `cup.spec.js` (Copa v1, v2
  disputada y v2 retirada): **4 / 4 PASS**. `dashboard-navigation.spec.js`
  también PASS.
- `php -l` sin errores. UTF-8, LF y sin espacios finales.
- HIGH-1: `galotxas-app-1`, `galotxas-db-1` y `galotxas-web-1` conservaron
  ID, arranque (2026-12-20T04:30Z) y cero reinicios entre la captura
  intermedia y la final. No quedaron contenedores, redes ni volúmenes de
  testing o E2E. La captura inicial se tomó tras las primeras ejecuciones
  focales; el arranque de los contenedores es anterior a la sesión.

### Defectos corregidos

- La exportación PDF de categoría solo cargaba inscripciones `approved`. Tras
  cualquier retirada, de Liga o de Copa G0.3, fallaba con
  `INVALID_PARTICIPANTS`.
- La primera proyección de `withdrawn: false` rompía el contrato exacto de la
  entrada pública (lo detectó Playwright Copa v1). Ahora la clave solo aparece
  como `true`.

### Evidencias reutilizadas

Sin cambios desde B4 y B5: las carreras W2/P-2 de Copa y Liga, la matriz B1–B4,
los vectores de Copa v2 y `CompetitiveWithdrawalJourneyTest`.

### Revisión final: concurrencia del writer de incidencias

`LeagueIncidentResolutionConcurrencyTest` usa el arnés `AncestorRaceTestCase`
con dos procesos PHP y conexiones MariaDB independientes. El primer worker
retiene su transacción tras el `SELECT … FOR UPDATE` de la categoría. El
observador acredita en `INNODB_LOCK_WAITS` que el segundo espera ese mismo
registro. Al liberarse, cada worker termina con exactamente un `begin` y un
`commit` o `rollback`, y el que esperó relee la evidencia con `FOR UPDATE`.
Resultado: **12 / 840 PASS** y 12 esperas físicas verificadas sobre
`categories`.

| Cruce | Resolución primero | Writer primero |
| --- | --- | --- |
| Confirmación de la solicitud por el rival | Se cierra la incidencia. La confirmación se rechaza con `CLOSED_MESSAGE`. Solicitudes y horario intactos. | La confirmación reprograma el partido. La resolución se rechaza por previsualización caducada. Cero resoluciones. |
| Modificación de la solicitud por el mismo lado | Se cierra la incidencia. La modificación se rechaza. Solicitudes intactas. | La solicitud cambia de fecha. La resolución caduca. Cero resoluciones. |
| Confirmación del reporte huérfano por el rival | Se cierran los reportes. La confirmación se rechaza. Reportes intactos y partido `scheduled`. | El partido queda `validated`. La resolución caduca. |
| Resultado administrativo validado | Se cierran los reportes y el resultado administrativo genuino se registra igualmente (vía aprobada). | El resultado se valida y la resolución caduca. En ambos órdenes, reportes intactos. |
| Oficialización de Liga | La oficialización relee el cierre y emite v2 con `incident_resolutions`. | La oficialización se rechaza (`not_ready`) y revierte. La resolución procede con su huella intacta. En ambos órdenes, el resultado validado no cambia. |
| Retirada con una previsualización bloqueada | La retirada relee el cierre y su previsualización caduca. | La retirada se rechaza porque persiste el bloqueo `pending_reschedule`. En ningún orden se habilita una retirada confirmada sobre una previsualización bloqueada. |

El arnés incorpora tres operaciones nuevas al worker compartido
(`league-incident-resolve`, `league-reschedule-confirm` y
`league-report-confirm`). Las demás operaciones no cambian. No se repitieron
carreras anteriores ni suites completas.

**Vinculación al agregado oficial.**
`LeagueIncidentEvidenceV2Test::test_request_copy_is_bound_to_the_official_aggregate_independently_of_live_rows`
comprueba que la copia de la solicitud forma parte de `canonical_payload`,
cubierta por `payload_digest` igual a `source_digest`, y que es única en el
agregado. Comprueba también que su `id`, el partido, el identificador de la
solicitud, `revision_sequence`, `evidence_digest` y los bytes de
`evidence_payload` coinciden con la fila inmutable de la resolución, y que los
campos coinciden con la solicitud viva al emitir.

Después se altera la solicitud viva directamente en la base. La verificación
histórica devuelve el mismo payload, los bytes de la fuente no cambian y, tras
la reapertura, una nueva clasificación informa
`inconsistent_incident_resolution`. La clase vectorial pasa a
**12 / 43 PASS**.

HIGH-1 en esta revisión: captura antes y después de las ejecuciones,
idéntica (`galotxas-app-1`, `galotxas-db-1` y `galotxas-web-1`, con arranque
2026-12-20T04:30Z y cero reinicios). No quedan contenedores, redes ni
volúmenes de testing o E2E.

## G0.5a — Validación técnica integral local

Base `feature/withdrawals@12f7937` (G0.4 consolidado), con el árbol limpio y
sincronizado. La validación es de nivel 1, con datos exclusivamente sintéticos
y sin operaciones sobre staging ni producción. Los logs completos están en
`tmp/g05a/`.

### Atomicidad del writer de incidencias

Se añaden dos casos a `LeagueIncidentResolutionTest` con
`ScheduleMutationFaultPdo` sobre MariaDB real. El partido tiene dos reportes
huérfanos y la categoría ya tiene una resolución previa.
[Contrato](42-league-incidents-and-withdrawal-administration.md#6-atomicidad-del-writer-g05a).

| Caso | Acredita |
| --- | --- |
| Fallo tras la primera de varias inserciones | `[begin, commit, rollback] = [1, 0, 1]`, sin transacción abierta. Resoluciones, reportes, solicitudes, partidos y revisiones conservan sus bytes, incluida la resolución previa, y la huella no cambia. El mismo envío escribe después dos filas con un único `operation_id`. |
| Pérdida del acuse de COMMIT | La excepción original se propaga sin reclasificarse, con `[1, 1, 0]`. Las filas confirmadas existen. El reintento exacto las devuelve sin escribir (`[2, 2, 0]` y tablas idénticas). Un reintento con otro motivo se rechaza y la previsualización informa `no_open_evidence`. |

Primera ejecución focal: 1 fallo de la prueba, porque Laravel envuelve el
fallo inyectado en `QueryException`. Se corrigió la aserción para comprobar la
causa. Segunda ejecución: **9 / 209 PASS**. No hubo defectos de aplicación.

### Integración E6

La matriz D01–D10 está en el
[documento 39](39-competitive-history-deletion-guards.md#g05a--matriz-integrada-e6-sobre-el-checkpoint-g04).
Una brecha concreta: ninguna prueba aislaba la resolución de incidencia como
única historia. La cubre `LeagueIncidentHistoryProtectionTest` (nuevo), con
lector por alcance, D01–D06 por Blade y API, D07 y DM-2.

| Ejecución focal | Resultado |
| --- | --- |
| 1 | D07 rechaza antes por la precedencia deportiva existente (`ScheduleGenerationException`). Expectativa corregida. |
| 2 | DM-2 bloquea por la reserva futura con historia, conforme al documento 40. La prueba cubre ahora ambos estados. |
| 3 | **1 / 43 PASS.** |

Se reutilizan sin repetirlas focalmente las evidencias de B3, B4.1–B4.3c, B5
y G0.4. La suite completa vuelve a ejecutar todas sus clases.

### Regresión integral final

Runner ordinario con `--without-tty --fail-on-warning
--fail-on-empty-test-suite --fail-on-skipped`, MariaDB 11.4 desechable.

| Ejecución | Resultado |
| --- | --- |
| Suite backend completa en un proceso (`final-backend-strict.log`) | **Fallida por agotamiento de memoria.** `Fatal error` al llegar a 256 MB en `ResponsiveUploadLifecycleTest` tras 208 clases. `result=255 cleanup=0 gate=0`. Sin fallos de aserción previos. |
| Diagnóstico focal de `ResponsiveUploadLifecycleTest` | 65 / 2.497 PASS por sí sola. |
| Diagnóstico de memoria (`--log-events-verbose-text`) | Crecimiento de 72 a 238 MB repartido entre clases preexistentes: `ResponsiveMediaResolverTest` 26 MB, `CategoryCompetitionPdfExportTest` 23,5 MB, `CategoryParticipantFlowsTest` 18,5 MB y `BackfillSafetyPrimitivesTest` 17,7 MB. G0.4, B4.3c y G0.5a suman menos de 2 MB. Las pruebas repetidas de una misma clase apenas retienen memoria: es la huella de código y bibliotecas cargadas en un proceso, no una fuga de una prueba. |
| Suite completa con `-d memory_limit=512M` | 5.427 PASS y 1 fallo: `MonotonicDeadlineTest` exige el runtime oficial sin cambios (256M). **No es evidencia de aceptación.** Es solo un diagnóstico. |
| `--testsuite Unit` con el runtime oficial | **730 / 3.209 PASS**, `result=0 cleanup=0 gate=0`. |
| `--testsuite Feature` con el runtime oficial | **4.698 / 105.530 PASS** en 1.121,75 s, `result=0 cleanup=0 gate=0`. Pico de memoria de 242,5 MB. |
| Frontend completo | **99 archivos / 836 pruebas PASS**. |
| ESLint | Sin hallazgos. |
| Compilación Vite de producción | Correcta, 273 módulos. |
| Playwright `league-withdrawal.spec.js cup.spec.js dashboard-navigation.spec.js` | **5 / 5 PASS** (Copa v1, Copa v2 disputada y retirada, Mi Panel y retirada de Liga). |

Entre las dos particiones cubren la suite una vez, con **5.428 pruebas /
108.739 aserciones PASS**. El runner, el gate y el runtime no cambian.

**Decisión del usuario (2026-12-20).** Las ejecuciones `Unit` y `Feature`
anteriores se aceptan como la regresión integral particionada de G0.5a y no
se repiten. La [regla general](#regresión-backend-completa-por-particiones)
rige las regresiones futuras. Queda registrado lo siguiente:

- La ejecución monoproceso a 256 MB falló por agotamiento de memoria.
- La ejecución a 512 MB es solo un diagnóstico y no acredita la aceptación.

#### Cobertura de las particiones

Comprobación documental sobre `backend/phpunit.xml` y los logs, sin volver a
ejecutar nada:

| Comprobación | Resultado |
| --- | --- |
| Suites de `phpunit.xml` | Hay dos, `Unit` → `tests/Unit` y `Feature` → `tests/Feature`, en directorios disjuntos y sin `<exclude>`. |
| Archivos `*Test.php` | 30 en `tests/Unit` y 223 en `tests/Feature`, 253 en total. Ninguno fuera de esos directorios. |
| Otros `.php` | `tests/TestCase.php` y `tests/Support/AncestorRaceTestCase.php` son clases abstractas. `tests/Unit/Media/ResponsiveImageFixtures.php` es un trait. Ninguno contiene pruebas propias. |
| Clases ejecutadas (`final-backend-unit.log`, `final-backend-feature.log`) | 30 en `Unit` y 223 en `Feature`, sin ninguna en ambas. Su unión es exactamente la lista de los 253 archivos. |
| Contraste con el diagnóstico monoproceso de 512 MB | Mismas 253 clases. 730 + 4.698 = 5.428 = 5.427 PASS + 1 fallo. Sirve solo para comprobar el descubrimiento de pruebas, no la aceptación. |

No hay omisiones ni duplicidades.

### W2/P-2 y HIGH-1

G0.5a no introduce operaciones concurrentes. La partición `Feature` vuelve a
ejecutar todas las carreras con el arnés ordinario: 32 clases y 1.047 casos
PASS. Entre ellos están los 12 casos de G0.4
(`LeagueIncidentResolutionConcurrencyTest`), los 50 de
`CupOfficialResultV2ConcurrencyTest`, los 33 de `CupWithdrawalConcurrencyTest`,
los 15 de `CupDrawConcurrencyTest`, los 16 de
`LeagueOfficializationOperationalConcurrencyTest`, los 4 cruces HTTP de
`CupOperationalHttpTest`, los 112 de `CupProtectedMutationConcurrencyTest` y
los 42 de `LeagueProtectedMutationConcurrencyTest`. Sus carreras comprueban la
espera física y que cada proceso termina con una sola resolución, como en los
bloques de origen.

> **Aclaración G0.5b-FIX (L02).** «Una sola transacción por proceso» admite la
> excepción documentada C-L1
> ([39](39-competitive-history-deletion-guards.md#253-matriz-m-1--c-l1-y-observación-independiente)).
> Al cambiar el slug, la inversión Category → Championship puede provocar un
> interbloqueo físico 1213, seguido de un reintento no destructivo. El resumen
> W2 de G0.5b lo observó en 3 de 224 procesos de
> `CupProtectedMutationConcurrencyTest` (221 con una transacción) y en 1 de 84
> de `LeagueProtectedMutationConcurrencyTest` (83 con una transacción). Esos
> procesos abren dos transacciones, y la primera termina en ROLLBACK. En las
> demás clases citadas, cada proceso abre exactamente una transacción. Las
> aserciones de cardinalidad de G0.4, B4.2 y B4.3b comprobaban la presencia de
> los eventos, no su número. G0.5b-FIX las sustituye por recuentos exactos
> ([registro](#g05b-fix--remediación-de-la-auditoría-global)). Resolución frente a archivo y
resolución frente a D01–D06 no forman cruces materiales
([39](39-competitive-history-deletion-guards.md#cruces-concurrentes)).

`tmp/g05a/before.*` se capturó antes de la primera ejecución y
`tmp/g05a/after.*` después de la última (E2E). Ambos coinciden en
contenedores, redes y volúmenes, y en la identidad, arranque
(2026-12-20T04:30Z), reinicios (0) y montajes de `galotxas-app-1`,
`galotxas-db-1` y `galotxas-web-1`. Hay 0 transacciones InnoDB abiertas. No
quedan recursos de testing ni E2E.

Los diez vectores de `backend/tests/Fixtures/official-results/` coinciden byte
a byte antes y después, y con `12f7937`. Los nueve anteriores coinciden además
con `tmp/b43c/vectors.sha256`. El contrato de Copa v1 pasa en
`CupOfficialResultV2Test` y en Playwright.

### Riesgos y límites

- **Margen de memoria de la suite.** Con el runtime oficial, la suite no cabe
  en un único proceso PHPUnit, y la partición `Feature` llega a 242,5 MB de
  256 MB. Ya se decidió el tratamiento: regresión oficial particionada, con
  más particiones deterministas si hacen falta. Reducir la huella de memoria
  es deuda técnica no bloqueante.
- El aviso de Pint en `LeagueIncidentResolutionTest::doublesLeague` (FQCN de
  `Championship`) ya existía en `12f7937`.
- Nivel 1 únicamente. E6 sigue **NOT_VALIDATED** hasta la auditoría global y
  la aceptación con datos representativos.

### Dictamen

**GO técnico local.** Las brechas de atomicidad y la de E6 están cerradas, y
no hay defectos de aplicación. La regresión integral pasa en dos particiones
bajo el runtime oficial, que el usuario aceptó como regresión oficial el
2026-12-20. Su cobertura está verificada, sin omisiones ni duplicidades. El
checkpoint queda listo para la auditoría global, que no se ha iniciado. E6
integrada sigue **NOT_VALIDATED** hasta la auditoría global, la aceptación
con datos representativos y la validación por entorno.

### Inventario exacto

- `backend/tests/Feature/LeagueIncidentResolutionTest.php`
- `backend/tests/Feature/LeagueIncidentHistoryProtectionTest.php` (nuevo)
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/39-competitive-history-deletion-guards.md`
- `docs/42-league-incidents-and-withdrawal-administration.md`
- `docs/CURRENT_STATE.md`

## G0.5b-FIX — Remediación de la auditoría global

Base: `feature/withdrawals@12b0ced`, con el árbol limpio. El alcance son los
siete hallazgos de la auditoría global de G0.5b: H01, H02, M01, M02, M03, L01 y
L02. Validación de nivel 1 con datos sintéticos, runner ordinario, MariaDB
11.4 desechable y runtime oficial de 256 MB. No hubo operaciones sobre staging
ni producción, ni cambios de infraestructura, gate, runtime o configuración.
Los logs están en `tmp/g05b-fix/` y no se versionan. No se ejecutó la suite
completa: la regresión dirigida cubre las clases afectadas y sus
consumidores.

### Hallazgos y corrección

| Hallazgo | Defecto | Corrección | Documentos |
| --- | --- | --- | --- |
| H01 | La clasificación oficial de Liga (v1 y v2) y el campeón de Copa v1 publicaban la identidad congelada de un menor tras revocar su autorización. | `OfficialResultPublicIdentityPolicy` aplica en lectura la regla de Copa v2 a todos los lectores de resultados oficiales. Delega en los servicios de identidad y autorización existentes. La evidencia no cambia. | [21](21-privacy-hardening-and-public-identity.md#identidad-histórica-y-autorización-efectiva-en-resultados-oficiales-g05b-fix), [23](23-verifiable-minor-public-identity.md#17-proyección-pública), [03](03-api-contract.md#identidad-en-resultados-oficiales-g05b-fix), [01](01-domain.md) |
| H02 | Retirar una entrada con un partido cancelado de forma ordinaria lo congelaba irresoluble y la Liga quedaba sin poder oficializarse. | `matchBlocker` bloquea con `ordinary_cancellation` en la previsualización y en la confirmación transaccional. Blade enlaza el partido para devolverlo al calendario. | [42](42-league-incidents-and-withdrawal-administration.md#cancelación-ordinaria-de-la-entrada-que-se-retira-h02), [04](04-admin-panel.md#liga) |
| M01 | Una resolución con ancla inexistente, ajena o con otro digest contaba como cierre. | `LeagueIncidentEvidence::anchored` verifica pertenencia, partido, secuencia, digest y que el ancla fuera la cabeza. Se aplica en la resolución, la retirada y la carga previa a emitir. El formato canónico no cambia. | [42](42-league-incidents-and-withdrawal-administration.md#ancla-causal-verificada-m01), [36](36-league-provenance-and-official-evidence.md#comprobación-causal-antes-de-emitir-g05b-fix-m01) |
| M02 | Mi Panel y `workflow` ofrecían confirmar un reporte cerrado, que el writer rechazaba. | `incident_closed`. Los reportes cerrados no se ofrecen ni se serializan. Los cierres de solicitudes y de reportes se evalúan por separado. | [42](42-league-incidents-and-withdrawal-administration.md#acciones-alineadas-con-los-writers-m02m03), [03](03-api-contract.md#incidencias-cerradas-en-los-workflows-g05b-fix), [38](38-result-revision-writers.md#evidencia-cerrada-por-una-resolución-de-incidencia-g04) |
| M03 | El flujo de un partido resuelto por retirada republicaba el marcador y el comentario de reportes cerrados. | Con `league_withdrawal`, `my_report`, `same_side_report_by_teammate` y `opposite_report` valen `null`. | [42](42-league-incidents-and-withdrawal-administration.md#3-api-y-react), [03](03-api-contract.md#estado-de-retirada-de-liga-g04) |
| L01 | El detalle del partido presentaba como «Fecha reservada» la fecha de un partido de Liga no disputado por retirada, cuya pista ya está liberada. | `getMatchDateLabel`: «Fecha reservada» solo para resoluciones de Copa y «Fecha prevista» para la retirada de Liga. La ocupación de Copa no cambia. | [01](01-domain.md) |
| L02 | Las aserciones de cardinalidad (`assertCount(1, array_intersect(...))`) aceptaban dos transacciones. | `AncestorRaceTestCase::assertSingleTransaction` comprueba eventos exactos, contadores físicos `[begins, commits, rollbacks]` y el cierre del PDO. Se aclara C-L1 en G0.5a. | [G0.5a](#w2p-2-y-high-1-1) |

### Reproducción antes y después

Las reproducciones reutilizan `tmp/g05b/WithdrawalObservationTest.php` (H01
v2, H02, M01 digest y M02/M03) y añaden
`tmp/g05b-fix/G05bFixReproductionTest.php` (H01 v1, M01 ancla inexistente y
ajena, y M02 en Mi Panel). Se copiaron temporalmente a `backend/tests/Feature`
y se retiraron después de cada ejecución.

| Ejecución | Código | Resultado |
| --- | --- | --- |
| Antes (`repro-before.log`) | Aplicación de `12b0ced`, restaurada sin operaciones Git de escritura | **7 / 7 PASS**, 43 aserciones. Los siete defectos se reproducen. |
| Después (`repro-after-final.log`) | Corrección definitiva | **7 / 7 FAIL** exactamente en las aserciones del defecto. El alias v1 pasa a `Participante`, el ancla a `inconsistent_resolution`, Mi Panel deja de ofrecer la acción, `can_confirm` es `false` y `eligible` es `false`. `result=2 cleanup=0 gate=0`. |
| L01 (`l01-before.txt`) | `MatchDetails.jsx:159` en `12b0ced` | `resolution && match.scheduled_date ? 'Fecha reservada' : 'Fecha'` |
| L02 (`l02-before.txt`) | Aserciones de `12b0ced` | Con los eventos `[begin, rollback_ack, begin, rollback_ack]`, ambos `array_intersect` cuentan 1 y la aserción pasa con dos transacciones reales. |

### Pruebas permanentes

| Clase | Acredita |
| --- | --- |
| `OfficialResultPublicIdentityTest` (nueva, 5) | Liga v2 y Copa v2 en la misma respuesta HTTP. La revocación neutraliza solo al menor, en ambas partes. Expiración, flag desactivado y sustitución por `name_initial` publican `Participante` y nunca la identidad nueva. Tablas oficiales y salidas de los verificadores conservan sus bytes. En v1 (Liga y Copa), un adulto conserva el alias congelado tras renombrarse y un jugador sin fecha de nacimiento pasa a `Participante`. |
| `LeagueWithdrawalOrdinaryCancellationTest` (nueva, 3) | En individuales, dobles y retiradas sucesivas, el bloqueo de la previsualización y de la confirmación (servicio y Blade) no deja escrituras en siete tablas. La etiqueta y el enlace Blade apuntan a la fila `#league-match-{id}`. Tras la recuperación por el PATCH administrativo, la retirada y la oficialización v2 verificada funcionan. La cancelación causada por una retirada anterior se conserva. |
| `LeagueIncidentAnchorTest` (nueva, 7) | Anclas nula y anterior legítimas, con revisiones posteriores, cierran la incidencia para la retirada y la emisión. El documento canónico conserva sus secuencias. Digest erróneo, secuencia inexistente, revisión ajena, revisión anterior que no era la cabeza y ancla nula con revisiones previas se rechazan en la resolución, la retirada y la emisión, sin escrituras. La regla pura cubre además la categoría ajena, el orden temporal y el empate. |
| `LeagueIncidentWorkflowAlignmentTest` (nueva, 3) | Solicitud cerrada: `incident_closed` en ambos lados y solicitud oculta, mientras el reporte genuino posterior se envía y se confirma por HTTP. Reporte cerrado: no se ofrece en Mi Panel ni en `workflow`, que no serializa el comentario, y el writer lo rechaza. Partidos resueltos por retirada, `not_played` y `legacy_annulled`, sin reportes. La evidencia conserva sus bytes. |
| `CategoryEntryWithdrawalConcurrencyTest` | Caso nuevo «ordinary cancellation»: un escritor concurrente cancela el partido. La confirmación en espera se rechaza bajo bloqueo y una previsualización nueva informa `ordinary_cancellation`. |
| `CategoryEntryWithdrawalServiceTest` | Dos casos nuevos de `blockedFixtures` (cancelación ordinaria con fecha futura y pasada). Una cancelación con marcador sigue siendo `ambiguous_result`. El caso colectivo ya no contiene una cancelación ordinaria. |
| `LeagueOfficialEvidenceV2Test` | El caso de identidad histórica distingue al adulto (conserva el alias congelado) del menor cuyo alias cambió (`Participante`). |
| `PublicCategoryOfficialResultApiTest` | Las filas sintéticas apuntan a jugadores adultos reales. La comprobación de fuentes vivas sigue prohibiendo `category_entries` y `teams`, y admite las lecturas de jugadores, usuarios y autorizaciones de la política. |
| Carreras de G0.4, B4.2 y B4.3b | `assertSingleTransaction` sustituye a las aserciones laxas de `LeagueIncidentResolutionConcurrencyTest`, `CupWithdrawalConcurrencyTest` y `CupOfficialResultV2ConcurrencyTest`. |
| Frontend | `getMatchDateLabel`, la etiqueta `incident_closed` y «Fecha prevista» en el detalle de un partido de Liga retirado. |

### Ejecuciones

| Ejecución | Resultado |
| --- | --- |
| Clases nuevas (primeras ejecuciones) | Fallos de la propia prueba: nombre de método protegido, campos del formulario Blade y readiness que clasifica el ancla como fallo técnico. Corregidos. |
| Regresión dirigida 1 (`regression-1.log`, 39 clases) | 712 PASS y 5 fallos. Dos eran el cambio de H02 en `CategoryEntryWithdrawalServiceTest`. Uno era el caso de identidad de G0.5a, que contradecía la regla de Copa v2. Dos eran **defectos de la corrección**: el vector de incidencias congela el reloj, la resolución y la revisión siguiente empatan y la regla estricta rechazaba un ancla legítima. La regla acepta ahora el empate. Además, el bloqueo H02 pasa detrás del diagnóstico de ambigüedad. |
| Regresión dirigida 2 (`regression-2.log`) | **177 / 1.604 PASS**. |
| Carreras W2/P-2 (`races-1.log`) | **157 / 8.966 PASS**, `result=0 cleanup=0 gate=0`. Siete clases: retirada de Liga, resolución de incidencias, retirada de Copa, Copa v2, oficialización operacional, oficialización frente a retirada y escritores protegidos. |
| Regresión dirigida final (`regression-3.log`, 43 clases) | **784 / 7.098 PASS** en 108,44 s, `result=0 cleanup=0 gate=0`. |
| Frontend completo | **99 archivos / 838 pruebas PASS**. ESLint sin hallazgos en los archivos modificados. |
| Playwright `league-withdrawal.spec.js cup.spec.js public-identity.spec.js` | 6 PASS. Retirada de Liga, Copa v1 y las dos Copas v2 pasan. `public-identity.spec.js` falla de forma intermitente en otro caso en cada ejecución, en la confirmación pública del token. Ver límites. |
| `php -l`, UTF-8, LF y espacios finales | Correctos en los 30 archivos creados o modificados. |
| Pint `--test` | Las reglas que fallan en `CategoryEntryWithdrawalService`, `LoadLeagueCompetitionSource` y `LeagueIncidentResolutionConcurrencyTest` son idénticas en `12b0ced`. No se introduce ninguna nueva. |

### W2/P-2 y HIGH-1

Los writers no cambian de orden de bloqueo ni de transacción. La retirada y
la resolución leen además las revisiones del partido bajo el bloqueo
existente. La carga de Liga ya las leía. El cruce nuevo, cancelación
ordinaria frente a retirada, se acredita con el arnés existente: espera
física sobre la categoría y relectura bajo bloqueo. Las carreras endurecidas
exigen exactamente `[begin, commit_ack]` o `[begin, rollback_ack]`, los
contadores `[1, c, r]` con `c + r = 1`, ninguna transacción física activa y
nivel 0 al salir. C-L1 sigue siendo la única excepción documentada y no
afecta a estas clases.

`tmp/g05b-fix/before.*` se capturó antes de la primera ejecución y coincide con
`tmp/g05b/after.*`. `tmp/g05b-fix/after.*` se capturó después de la última
ejecución (E2E). Ambos coinciden en contenedores, redes, volúmenes, identidad,
arranque (2026-12-21T05:13:31Z), reinicios (0) y montajes de `galotxas-app-1`,
`galotxas-db-1` y `galotxas-web-1`. Hay 0 transacciones InnoDB abiertas. No
quedan recursos de testing ni E2E: el contenedor `backend-laravel.test-1` ya
figuraba en la línea base.

Los diez vectores de `backend/tests/Fixtures/official-results/` coinciden byte
a byte antes y después, y con `tmp/g05b/`. Los digests fijos de
`LeagueOfficialEvidenceV2Test` y `LeagueIncidentEvidenceV2Test` pasan. La
compatibilidad v1 queda acreditada por `OfficialResultPublicIdentityTest`,
`CupOfficialResultV2Test`, `PublicCategoryOfficialResultApiTest` y Playwright
(Copa v1).

### Riesgos y límites

- **Decisión visible (H01).** Se extiende a Liga y a Copa v1 la regla aprobada
  de Copa v2. Esto oculta tres casos que antes se publicaban:
  - el alias histórico de un menor que lo cambió después de oficializar, aunque
    su autorización siga vigente;
  - las filas v1 cuyo jugador no existe o no tiene fecha de nacimiento;
  - los adultos con fecha desconocida.

  En todos ellos se publica `Participante`, nunca otro nombre. Si producto
  quisiera conservar el alias histórico mientras exista la misma autorización,
  haría falta asociar la autorización a la identidad congelada, que hoy no se
  guarda.
- **Orden temporal del ancla (M01).** Depende del reloj de la aplicación. Un
  retroceso del reloj entre dos escrituras del mismo partido cerraría la emisión
  de forma conservadora. Un empate exacto se acepta por indecidible.
  *Superado en [G0.5b-FIX2](#g05b-fix2--correcciones-finales-de-la-revisión-diferencial):
  la aceptación ya no depende del reloj.*
- **Verificador histórico.** No puede recomprobar el digest ni el orden
  temporal del ancla, porque el formato canónico no los congela. Los agregados
  ya emitidos no se reevalúan, salvo mediante una reapertura y una nueva
  clasificación.
- **Defecto previo fuera de alcance (E2E).**
  `PublicIdentityConfirmationPage` lee y elimina `#token` en el inicializador
  de `useState`. En el servidor Vite de desarrollo con StrictMode, si se
  descarta un intento de render, la página queda en `invalid` sin consultar la
  API. La traza muestra una sola carga del documento, sin llamada de consulta y
  con `/api/v1/me` duplicado. El fallo cambia de caso entre ejecuciones y
  ningún archivo de G0.5b-FIX interviene. Se registra como deuda de frontend.
  *Corregido en [G0.5b-FIX2](#g05b-fix2--correcciones-finales-de-la-revisión-diferencial).*
- No se ejecutaron la suite completa ni las particiones oficiales. La
  regresión integral posterior queda pendiente.
- Nivel 1 únicamente. E6 integrada sigue **NOT_VALIDATED**.

### Dictamen

**GO técnico local para revisión independiente.** Los siete hallazgos están
corregidos, se reproducen antes y dejan de reproducirse después. La regresión
dirigida, las carreras, el frontend y los E2E directamente afectados pasan.
HIGH-1 y los vectores no cambian. El cierre de G0.5b queda sujeto a revisión
independiente y a la regresión integral particionada posterior. E6 integrada
sigue **NOT_VALIDATED**.

### Inventario exacto

Sin commit. Creados (5):

- `backend/app/Services/OfficialResultPublicIdentityPolicy.php`
- `backend/tests/Feature/LeagueIncidentAnchorTest.php`
- `backend/tests/Feature/LeagueIncidentWorkflowAlignmentTest.php`
- `backend/tests/Feature/LeagueWithdrawalOrdinaryCancellationTest.php`
- `backend/tests/Feature/OfficialResultPublicIdentityTest.php`

Modificados (38):

- `backend/app/Http/Controllers/Api/V1/MatchController.php`
- `backend/app/Http/Resources/Concerns/ResolvesOfficialSnapshotPublicName.php`
- `backend/app/Http/Resources/PublicOfficialCupWinnerResource.php`
- `backend/app/Http/Resources/PublicOfficialLeagueRowResource.php`
- `backend/app/Services/CategoryEntryWithdrawalService.php`
- `backend/app/Services/LeagueCompetition/LoadLeagueCompetitionSource.php`
- `backend/app/Services/LeagueIncident/LeagueIncidentEvidence.php`
- `backend/app/Services/LeagueIncident/LeagueIncidentResolutionService.php`
- `backend/app/Services/PublicCategoryOfficialResultsService.php`
- `backend/resources/views/admin/categories/league-withdrawal-preview.blade.php`
- `backend/resources/views/admin/categories/show.blade.php`
- `backend/tests/Feature/Api/V1/PublicCategoryOfficialResultApiTest.php`
- `backend/tests/Feature/CategoryEntryWithdrawalConcurrencyTest.php`
- `backend/tests/Feature/CategoryEntryWithdrawalServiceTest.php`
- `backend/tests/Feature/CupOfficialResultV2ConcurrencyTest.php`
- `backend/tests/Feature/CupWithdrawalConcurrencyTest.php`
- `backend/tests/Feature/LeagueIncidentResolutionConcurrencyTest.php`
- `backend/tests/Feature/LeagueOfficialEvidenceV2Test.php`
- `backend/tests/Support/AncestorRaceTestCase.php`
- `docs/01-domain.md`
- `docs/02-architecture.md`
- `docs/03-api-contract.md`
- `docs/04-admin-panel.md`
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/21-privacy-hardening-and-public-identity.md`
- `docs/23-verifiable-minor-public-identity.md`
- `docs/36-league-provenance-and-official-evidence.md`
- `docs/38-result-revision-writers.md`
- `docs/39-competitive-history-deletion-guards.md`
- `docs/42-league-incidents-and-withdrawal-administration.md`
- `docs/CURRENT_STATE.md`
- `frontend/src/components/MatchWorkflow/MatchWorkflow.jsx`
- `frontend/src/components/MatchWorkflow/MatchWorkflow.test.jsx`
- `frontend/src/pages/Competition/competitionPresentation.js`
- `frontend/src/pages/Competition/competitionPresentation.test.js`
- `frontend/src/pages/MatchDetails.jsx`
- `frontend/src/pages/MatchDetails.test.jsx`

## G0.5b-FIX2 — Correcciones finales de la revisión diferencial

Base: `feature/withdrawals@1b06cf8`, con el árbol limpio. La revisión
diferencial G0.5b-R cerró seis de los hallazgos de G0.5b-FIX. Este bloque
corrige solo los tres pendientes:

- la dependencia de reloj en la aceptación del ancla (M01);
- la captura del enlace de identidad pública;
- la fecha de los partidos de Copa resueltos.

Validación de nivel 1 con datos sintéticos, runner ordinario, MariaDB 11.4
desechable y runtime oficial de 256 MB. No hubo operaciones Git de escritura,
staging ni producción, ni cambios de infraestructura, gate, runtime o
configuración. No hay migraciones, formatos canónicos nuevos ni mecanismos de
ordenación persistida. Los artefactos están en `tmp/g05b-fix2/` y no se
versionan. No se ejecutó la regresión integral.

### Hallazgos y corrección

| Hallazgo | Defecto (G0.5b-R) | Corrección | Documentos |
| --- | --- | --- | --- |
| M01 | La aceptación del ancla comparaba `recorded_at` con `resolved_at`. Tres cierres legítimos tras un retroceso del reloj se rechazaban y bloqueaban la retirada y la emisión. Cuatro anclas obsoletas se aceptaban igualmente. | `LeagueIncidentEvidence::anchored` deja de leer relojes. Comprueba forma, pertenencia, existencia, secuencia y digest. Comprueba también que el reporte esté en el prefijo anclado y que el ancla preceda a la retirada que consumió el partido. `temporalDiagnostics` informa de las discrepancias de reloj como aviso técnico en el log de la carga de Liga, nunca como bloqueo. | [42](42-league-incidents-and-withdrawal-administration.md#ancla-causal-verificada-m01), [36](36-league-provenance-and-official-evidence.md#comprobación-causal-antes-de-emitir-g05b-fix-m01), [01](01-domain.md) |
| Identidad | El inicializador de `useState` retiraba `#token` durante el render. Un render descartado (Suspense, StrictMode) dejaba la página montada sin token y el enlace válido terminaba en «Enlace no disponible», sin lookup. | El render solo lee el fragmento. El token vive en memoria. El efecto de montaje retira el fragmento después de confirmar el montaje y antes del lookup. Lo aborta en la limpieza e ignora las respuestas obsoletas. | [23](23-verifiable-minor-public-identity.md#10-tokens), [21](21-privacy-hardening-and-public-identity.md#enlace-de-confirmación-de-identidad-pública-g05b-fix2) |
| Fecha de Copa | Un walkover de Copa programado, aplazado o cancelado se presentaba siempre como «Fecha reservada». Solo el programado ocupa pista. | `cup_sporting_state.venue_reserved` proyecta `VenueOccupancyPolicy::occupies`. React muestra «Fecha reservada» solo con `true` y, si no, la etiqueta neutra «Fecha». La política, las reglas y las resoluciones no cambian. | [03](03-api-contract.md#calendario-público-común-para-liga-y-copa), [01](01-domain.md), [41](41-cup-withdrawals.md) |

### Reproducción antes y después

| Reproducción | Antes (G0.5b-R o `1b06cf8`) | Después |
| --- | --- | --- |
| `anchor.php` (`tmp/g05b-r/anchor.log`, `tmp/g05b-fix2/anchor-after.log`) | Tres cierres legítimos con retroceso del reloj se rechazaban. Cuatro anclas obsoletas se aceptaban. El digest erróneo se rechazaba. | Los tres cierres legítimos se aceptan, con su diagnóstico. El digest erróneo se rechaza. Las cuatro anclas obsoletas se siguen aceptando: sin reloj no son demostrables (ver límites). |
| `identity-render.mjs` (build de producción, Chromium) | Con render suspendido, el fragmento desaparecía antes del primer commit, no había lookup y la página quedaba en «Enlace no disponible». | Con y sin suspensión: el fragmento sigue intacto mientras el render está suspendido. Hay un único lookup con el token correcto y ya sin fragmento. La página muestra el botón de confirmación (`identity-render-after.log`). |
| Vitest de identidad contra el componente de `1b06cf8` (`identity-before.log`) | 2 FAIL: render descartado (fragmento retirado antes del commit) y StrictMode en raíz (la respuesta abortada sobrescribía el estado y ocultaba la confirmación). | 11 / 11 PASS (`identity-after.log`). |
| `cup-date.mjs` (`tmp/g05b-r/cup-date.log`, `tmp/g05b-fix2/cup-date-after.log`) | «Fecha reservada» en programado, aplazado y cancelado. | Programado «Fecha reservada», aplazado y cancelado «Fecha». |
| Vitest de fecha contra la presentación de `1b06cf8` (`cup-date-before.log`) | 5 FAIL en aplazado, cancelado y reserva no acreditada. | PASS. |

La versión anterior se restauró temporalmente desde `git show`, sin
operaciones Git de escritura, y se repuso la corrección comprobando su
identidad byte a byte.

### Pruebas permanentes

| Clase | Acredita |
| --- | --- |
| `LeagueIncidentAnchorTest` (10 ejecuciones) | Anclas cero y anteriores legítimas, con revisiones posteriores, cierran la incidencia para la retirada y la emisión. Digest erróneo, secuencia inexistente y revisión ajena se rechazan en la resolución, la retirada y la emisión, sin escrituras. Un reporte cerrado con un ancla anterior a su introducción se rechaza. Un ancla igual o posterior a la retirada que consumió el partido se rechaza en la carga y la secuencia anterior se acepta. Con instantes iguales, con retroceso del reloj al resolver y con una revisión posterior registrada antes del cierre, la retirada y la oficialización v2 verificada funcionan y solo los casos discordantes emiten el aviso. La regla pura cubre 18 casos, categoría ajena, secuencias duplicadas, reporte legado y diagnósticos. |
| `CupResolvedFixtureReservationTest` (nueva, 3) | Walkover programado, aplazado y cancelado: la política de ocupación, el detalle público y el calendario coinciden en `venue_reserved`. La semifinal pendiente conserva su pista y la lectura no altera el partido. |
| `PublicIdentityConfirmationPage.test.jsx` (+3) | Render descartado por Suspense: la URL no cambia hasta el montaje, hay un lookup con el token correcto, la confirmación funciona y no se usa almacenamiento ni cookies. StrictMode en raíz, como en `main.jsx`: el primer lookup se aborta, su respuesta tardía se ignora y el fragmento sale antes del lookup. Desmontaje con lookup pendiente sin actualizaciones ni errores. |
| `competitionPresentation.test.js`, `MatchDetails.test.jsx`, `categoryScheduleContract.test.js` | Programado, aplazado y cancelado para walkover y doble retirada. Reserva ausente o no booleana tratada como no acreditada. Normalización de `venue_reserved`. |

### Ejecuciones

| Ejecución | Resultado |
| --- | --- |
| `LeagueIncidentAnchorTest` y `CupResolvedFixtureReservationTest`, primeras ejecuciones | Fallos de la propia prueba: el CHECK `ck_lir_anchor` impide insertar un ancla cero con digest (el caso queda en la regla pura) y un escenario de reloj movía la retirada antes del manifiesto. Corregidos. Después, 10 / 10 y 3 / 3 PASS. |
| Regresión dirigida funcional (`regression-functional.log`, 34 clases) | **615 / 11.968 PASS** en 174,06 s, `result=0 cleanup=0 gate=0`. |
| Carreras W2/P-2 (`regression-races.log`, 6 clases) | **107 / 4.845 PASS**, `result=0 cleanup=0 gate=0`. Retirada de Liga, resolución de incidencias, retirada de Copa, oficialización operacional, oficialización frente a retirada y escritores protegidos. |
| Compatibilidad v1 y readiness (`regression-v1.log`, 9 clases) | **91 / 643 PASS**, `result=0 cleanup=0 gate=0`. |
| Frontend completo (`frontend-full.log`) | **99 archivos / 848 pruebas PASS**. ESLint del frontend sin hallazgos. |
| Playwright `public-identity.spec.js`, dos ejecuciones (`e2e-public-identity-1.log`, `-2.log`) | **5 / 5 PASS** en ambas, con la configuración vigente: Vite de desarrollo con StrictMode, sin reintentos locales y sin cambiar timeouts. |
| `php -l`, UTF-8, LF y espacios finales | Correctos en los archivos creados o modificados. |
| Pint `--test` | Los fixers que fallan en `CategoryEntryWithdrawalService` y `LoadLeagueCompetitionSource` son idénticos en `1b06cf8`. Los demás archivos pasan. |

### W2/P-2 y HIGH-1

Ningún writer cambia de bloqueo, transacción ni orden. La retirada y la
resolución de incidencias leen más columnas de las revisiones del partido en
la misma consulta y bajo el mismo bloqueo. `venue_reserved` es una proyección
de lectura. Las carreras de las clases afectadas pasan con
`assertSingleTransaction`.

`tmp/g05b-fix2/before.*` se capturó antes de la regresión dirigida, después de
las primeras ejecuciones focales y de la E2E. `tmp/g05b-fix2/after.*` se
capturó después de la última ejecución. Ambas capturas coinciden en
contenedores, redes, volúmenes, identidad, arranque (2026-12-21T05:13:31Z),
reinicios (0) y montajes de `galotxas-app-1`, `galotxas-db-1` y
`galotxas-web-1`, con 0 transacciones InnoDB abiertas. Los diez vectores de
`backend/tests/Fixtures/official-results/` coinciden byte a byte con
`tmp/g05b-fix/after.vectors`. Sus pruebas de digest y la compatibilidad v1
pasan.

### Riesgos y límites

- **Anclas obsoletas (M01).** Los datos persistidos no permiten demostrar a
  posteriori la cabeza exacta de cada cierre. Sin reloj, un ancla que nombra
  una revisión anterior real del mismo partido, previa a cualquier retirada y
  compatible con el prefijo del reporte, es indistinguible de una legítima.
  Tampoco se distingue un ancla cero sobre un diario que ya tenía revisiones.
  La garantía de cabeza reside en el writer, bajo el bloqueo del partido.
  Cerrar este límite exigiría un mecanismo persistido de ordenación, excluido
  de este bloque.
- **Diagnóstico de reloj.** Las discrepancias solo se registran como aviso
  técnico (`Log::warning`) con categoría, partido, `operation_id` y códigos.
  No tienen superficie en Blade.
- **Dependencia de reloj residual fuera de alcance.**
  `LeagueWithdrawalObservation` exige `observed_at >= manifest.recorded_at`
  (`withdrawal_manifest_identity`). Un retroceso del reloj entre la
  generación y la retirada seguiría cerrando la emisión de forma
  conservadora. No se modifica.
  *Corregido en [G0.5b-CLOCK](#g05b-clock--integridad-histórica-ante-discontinuidades-del-reloj).*
- **Verificador histórico.** Sigue sin poder recomprobar el digest ni el
  prefijo anclado de un agregado ya emitido.
- **Identidad.** Si la pestaña se cierra entre el render y el montaje, el
  fragmento permanece en esa entrada del historial. Es el mismo estado que
  antes de abrir el enlace, porque el token no se ha usado. El uso único y la
  caducidad del backend siguen aplicando.
- **Fecha de Copa.** `venue_reserved` es aditivo. Un consumidor que no lo
  reciba presenta la etiqueta neutra.
- No se ejecutaron la suite completa ni las particiones oficiales. Nivel 1
  únicamente. E6 integrada sigue **NOT_VALIDATED**.

### Dictamen

**GO técnico local hacia la regresión integral.** Las tres correcciones
pendientes de G0.5b-R se reproducen antes y dejan de reproducirse después. La
regresión dirigida, las carreras W2/P-2, la compatibilidad v1, el frontend
completo y la E2E de identidad pasan. HIGH-1 y los vectores no cambian. E6
integrada sigue **NOT_VALIDATED**.

### Inventario exacto

Sin commit. Creados (1):

- `backend/tests/Feature/CupResolvedFixtureReservationTest.php`

Modificados (23):

- `backend/app/Services/CategoryEntryWithdrawalService.php`
- `backend/app/Services/CupCompetition/CupMatchSportingState.php`
- `backend/app/Services/LeagueCompetition/LoadLeagueCompetitionSource.php`
- `backend/app/Services/LeagueIncident/LeagueIncidentEvidence.php`
- `backend/app/Services/LeagueIncident/LeagueIncidentResolutionService.php`
- `backend/tests/Feature/LeagueIncidentAnchorTest.php`
- `docs/01-domain.md`
- `docs/03-api-contract.md`
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/21-privacy-hardening-and-public-identity.md`
- `docs/23-verifiable-minor-public-identity.md`
- `docs/36-league-provenance-and-official-evidence.md`
- `docs/41-cup-withdrawals.md`
- `docs/42-league-incidents-and-withdrawal-administration.md`
- `docs/CURRENT_STATE.md`
- `frontend/src/features/competition/categoryScheduleContract.js`
- `frontend/src/features/competition/categoryScheduleContract.test.js`
- `frontend/src/features/publicIdentity/PublicIdentityConfirmationPage.jsx`
- `frontend/src/features/publicIdentity/PublicIdentityConfirmationPage.test.jsx`
- `frontend/src/pages/Competition/competitionPresentation.js`
- `frontend/src/pages/Competition/competitionPresentation.test.js`
- `frontend/src/pages/MatchDetails.test.jsx`

## G0.5b-CLOCK — Integridad histórica ante discontinuidades del reloj

Base: `feature/withdrawals@b1def7c`, con el árbol limpio. Validación de nivel 1
con datos sintéticos, runner ordinario, MariaDB 11.4 desechable y runtime
oficial de 256 MB. Las discontinuidades se simulan con `travelTo`, sin tocar
el reloj del anfitrión. No hubo operaciones Git de escritura, staging ni
producción, ni migraciones, formatos canónicos o mecanismos nuevos de
persistencia. Los artefactos están en `tmp/g05b-clock/` y no se versionan. No
se ejecutaron la suite integral ni la regresión completa del frontend.

### Defecto y corrección

`LeagueWithdrawalObservation::read()` exigía `observed_at >=
manifest.recorded_at` (`manifested_generation`) y `observed_at <=
first.recorded_at` (`before_first_generation`). Un retroceso del reloj entre
la generación y la retirada invalidaba para siempre una observación legítima.
La revisión acotada encontró un defecto equivalente: `reopened_at >=
officialized_at` en la raíz oficial. La corrección separa el orden causal
acreditado del cronológico declarado, y el reloj pasa a ser diagnóstico.
[Reglas, clasificación y límites](36-league-provenance-and-official-evidence.md#g05b-clock--integridad-histórica-ante-discontinuidades-del-reloj).

### Reproducción antes y después

`tmp/g05b-clock/ClockConsequencesReproductionTest.php` registra el resultado
de cada consumidor tras un retroceso de una hora. Se copió temporalmente a
`backend/tests/Feature` y se retiró después de cada ejecución.

| Operación | Antes, `b1def7c` (`consequences-before.log`) | Después (`consequences-after.log`) |
| --- | --- | --- |
| Retirada tras la generación: reintento idempotente | `withdrawal_manifest_identity` | Devuelve la misma retirada |
| Retirada tras la generación: carga, readiness y oficialización | `technical_failure`, `league_source_integrity`, rechazo | `ready`, `[]`, versión 1 emitida |
| Retirada previa a la generación: reintento | `withdrawal_before_first_generation` | Devuelve la misma retirada |
| Retirada previa a la generación: regeneración | `league_provenance` | Regenera |
| Retirada previa a la generación: carga, readiness y oficialización | `technical_failure`, `league_source_integrity`, rechazo | `ready`, `[]`, versión 1 emitida |
| Reapertura v1 con el reloj retrasado | Persiste; readiness `league_history_integrity` | Persiste; readiness sin fallo de historia (`league_manifest_missing`, propio de una Liga sin procedencia) |
| Reapertura v2 con el reloj retrasado | Rechazo transitorio (`lifecycle de la raíz`); prospera al recuperar el reloj | Prospera |

`HistoricalEvidenceClockTest` sobre `b1def7c` (`repro-before.log`): 7 FAIL y
1 PASS. Los dos fallos de retirada se producen en
`LeagueWithdrawalObservation.php:123` y `:135`. El caso de Copa, que
documenta el rechazo transitorio conservado, ya pasaba.

### Pruebas permanentes

| Prueba de `HistoricalEvidenceClockTest` (8 ejecuciones) | Acredita |
| --- | --- |
| Retirada tras la generación con retroceso | Observación anterior a su manifiesto. Reintento idempotente, readiness vacía, oficialización v2 verificada y aviso `observation_recorded_before_manifest`. |
| Retirada previa a la generación con retroceso | Primer manifiesto anterior a la observación. Reintento, regeneración con segundo manifiesto, nuevo reintento, oficialización v2 verificada y aviso `observation_recorded_after_first_manifest`. |
| Observaciones realmente discordantes | La entrada retirada antes de generar aparece en el primer o en un manifiesto posterior: rechazo. Esto último no se detectaba antes. Manifiesto con otro digest, secuencia, run o id, o sin la entrada en su cohorte: `withdrawal_manifest_identity`. |
| Diagnósticos de observación | Igualdad, microsegundos, ambos sentidos, cadena vacía, legado, fecha ilegible y manifiesto ausente. |
| Reapertura anterior a su oficialización (v1 y v2) | La verificación conserva el payload, readiness no informa `league_history_integrity` y emite el aviso. En v2, la reoficialización da la versión 2 verificada. |
| Raíz discordante | Sin fecha de reapertura, con plaza vigente, sin motivo o autor, vigente con reapertura o estado desconocido: rechazo. Diagnóstico ilegible. |
| Copa: resolución anterior a su causa | La generación de finales se rechaza sin cambiar cinco tablas y prospera al recuperar el reloj. |

### Ejecuciones

| Ejecución | Resultado |
| --- | --- |
| `HistoricalEvidenceClockTest`, primeras ejecuciones | Fallo de la propia prueba: Carbon interpreta `'x'` como zona horaria válida. Corregido. Después, **8 / 67 PASS** (`clock-test-final.log`, tras Pint). |
| Regresión focal Liga (`regression-league.log`, 27 clases) | **884 PASS y 1 FAIL**, 5.765 aserciones, `result=2 cleanup=0 gate=0`. El fallo es previo y ajeno al bloque (ver riesgos). |
| Regresión focal de resultados oficiales y Copa (`regression-official.log`, 22 clases) | **294 / 2.979 PASS**, `result=0 cleanup=0 gate=0`. |
| `ResultRevisionStage2Test` con la aplicación de `b1def7c` (`stage2-head.log`) | El mismo caso falla: **61 PASS y 1 FAIL**. Confirma que el fallo es previo. |
| `php -l`, UTF-8, LF y espacios finales | Correctos. |
| Pint `--test` | `LoadLeagueCompetitionSource` conserva los fixers de `b1def7c`. Los demás archivos pasan. |

### W2/P-2 y HIGH-1

No cambia ningún bloqueo, transacción ni orden de escritura.
`LeagueWithdrawalObservation::read()` solo cambia predicados en memoria. La
carga y readiness añaden avisos de log. Las carreras W2/P-2 no se ejecutan,
conforme al alcance del bloque.

`tmp/g05b-clock/before.*` y `after.*` coinciden en contenedores, redes,
volúmenes, identidad, arranque (2026-12-21T05:13:31Z), reinicios (0) y
montajes de `galotxas-app-1`, `galotxas-db-1` y `galotxas-web-1`, con 0
transacciones InnoDB abiertas. Los diez vectores coinciden byte a byte con
`tmp/g05b-fix/after.vectors`.

### Riesgos y límites

- **Fallo previo, cerrado.**
  `ResultRevisionStage2Test::test_withdrawal_legacy_annulment_preserves_genuine_and_preexisting_cancelled_matches`
  contradecía H02 desde G0.5b-FIX (`1b06cf8`). Se alineó con el contrato sin
  tocar código productivo. Ver
  [cierre](#cierre-de-la-prueba-incompatible-con-h02).
- **Rechazos transitorios conservados (Copa).** Ver
  [clasificación](36-league-provenance-and-official-evidence.md#comparaciones-examinadas).
- **Garantías retrospectivas.** Los instantes no prueban el orden entre
  escrituras independientes. La garantía reside en los writers bajo bloqueo.
- Nivel 1 únicamente. E6 integrada sigue **NOT_VALIDATED**.

### Cierre de la prueba incompatible con H02

El caso único original mezclaba en una retirada una anulación legacy
explícita, un resultado genuino y una cancelación ordinaria previa sin causa.
Desde H02, esa cancelación bloquea la retirada. Se sustituye por dos
escenarios que conservan toda la cobertura compatible. No se modifica código
productivo, guardas ni contratos.

| Escenario | Acredita |
| --- | --- |
| `test_withdrawal_with_an_ordinary_cancellation_is_blocked_without_partial_writes` | La previsualización no es elegible y bloquea solo la cancelación ordinaria (`ordinary_cancellation`), sin tratarla como causada. La confirmación y su reintento se rechazan con el mensaje de bloqueo. Catorce tablas (participación, partidos, reportes, solicitudes, retiradas, causas, observaciones, versiones de confirmación, revisiones, génesis y manifiestos) conservan sus filas. El resultado genuino, el partido legacy y la entrada no cambian. |
| `test_withdrawal_legacy_annulment_preserves_genuine_results_and_a_cancellation_caused_by_a_prior_withdrawal` | Una retirada legítima anterior del rival cancela su partido. La retirada posterior lo conserva en `cancelled`, con su única causa y sus revisiones intactas. La anulación legacy explícita escribe exactamente una revisión `withdrawal_legacy_annulled`, con el estado previo validado, y una sola causa. El resultado genuino conserva todos sus atributos y no recibe revisiones. El reintento exacto no cambia ninguna de las catorce tablas. |

| Ejecución | Resultado |
| --- | --- |
| `ResultRevisionStage2Test` (`stage2-aligned-1.log`) | **63 / 265 PASS**, `result=0 cleanup=0 gate=0`. Antes, 61 PASS y 1 FAIL (`stage2-head.log`). |
| `ResultRevisionStage2Test`, `LeagueWithdrawalOrdinaryCancellationTest` y `HistoricalEvidenceClockTest` (`h02-alignment.log`) | **74 / 385 PASS**, `result=0 cleanup=0 gate=0`. |
| HIGH-1 (`tmp/g05b-clock/final.*`) | Idéntico a `before.*`, con 0 transacciones InnoDB abiertas. |
| Diez vectores | Sin cambios. |
| `php -l`, Pint, UTF-8, LF y espacios finales | Correctos. |

Las regresiones focales no se repiten, porque el código productivo no cambia
respecto de su ejecución.

### Dictamen

**GO técnico local hacia la regresión integral.** El defecto de reloj y su
equivalente se reproducen antes y no después. La regresión focal pasa y la
única prueba incompatible con H02 está alineada. HIGH-1 y los vectores no
cambian. E6 integrada sigue **NOT_VALIDATED**.

### Inventario exacto

Sin commit. Creado (1):

- `backend/tests/Feature/HistoricalEvidenceClockTest.php`

Modificados (11):

- `backend/app/Services/EvaluateLeagueOfficializationReadinessService.php`
- `backend/app/Services/LeagueCompetition/LeagueWithdrawalObservation.php`
- `backend/app/Services/LeagueCompetition/LoadLeagueCompetitionSource.php`
- `backend/app/Services/LeagueCompetition/VerifyLeagueOfficialResult.php`
- `backend/tests/Feature/ResultRevisionStage2Test.php`
- `docs/05-testing.md`
- `docs/06-roadmap.md`
- `docs/36-league-provenance-and-official-evidence.md`
- `docs/38-result-revision-writers.md`
- `docs/42-league-incidents-and-withdrawal-administration.md`
- `docs/CURRENT_STATE.md`

## G0.5b-FINAL — Regresión integral definitiva

**GO técnico local hacia G0.5c** el 2026-12-21. Checkpoint
`feature/withdrawals@4d6f048b540d0cf8f3670409a8d3bd09c13c39ff`, con árbol
limpio al inicio y alineado con la referencia local
`origin/feature/withdrawals` (0 commits a cada lado). La validación de nivel 1
se realizó con datos sintéticos después de FIX, FIX2 y CLOCK. La evidencia
local se conserva en `tmp/g05b-final/`, con inventario en `evidence.files`.

### Backend y cobertura

Runner oficial `backend/scripts/run-tests.sh`, con `--without-tty
--fail-on-warning --fail-on-empty-test-suite --fail-on-skipped`, MariaDB
11.4.10 desechable y PHP 8.2.32 con límite `256M`, confirmado por
`MonotonicDeadlineTest`. El preflight de cada partición comprobó Laravel y el
PDO instrumental sobre `test-db:3306/galotxas_testing`, con esquema inicial
vacío. El runner, el gate, Compose, PHPUnit, el bootstrap y la configuración
de Playwright coinciden con el checkpoint aceptado `12b0ced`. Sus hashes
iniciales y finales coinciden. El registro de eventos de PHPUnit recoge el
pico de memoria de cada proceso.

| Partición | Clases | Pruebas | Aserciones | Pico (MiB) | Duración (s) | Resultado del gate |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Unit | 30 | 730 | 3.209 | 106,94 | 16,52 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 115 | 2.373 | 64.839 | 194,46 | 543,57 | `result=0 cleanup=0 gate=0` |
| Feature 2 | 114 | 2.361 | 41.838 | 160,09 | 557,40 | `result=0 cleanup=0 gate=0` |
| **Total** | **259** | **5.464** | **109.886** | **194,46 máx.** | **1.117,49** | **PASS** |

`Unit` se ejecutó con `--testsuite Unit`. Por el margen de memoria registrado
en G0.5a y el crecimiento de 223 a 229 clases, `Feature` se dividió en los
primeros 115 y los 114 archivos restantes de la lista de rutas ordenada con
`LC_ALL=C`. Cada lista se pasó como argumentos de ruta a PHPUnit. Los
inventarios `backend-*.files` y `backend-*.executed.tsv` cotejan, para cada
partición, los archivos previstos, la clase cualificada y los casos
aprobados. El número de casos descubiertos por PHPUnit coincide con el de
eventos `Test Passed` únicos y con el total de cada log. La unión contiene
exactamente los 259 archivos `*Test.php` de `tests/Unit` y `tests/Feature`,
sin omisiones ni duplicidades. `backend-summary.json` conserva los recuentos,
los picos en bytes y la verificación de cobertura.

### Frontend y Playwright

| Ejecución | Resultado | Evidencia |
| --- | --- | --- |
| Vitest completa | **99 archivos / 848 pruebas PASS** | `frontend-test-run.log` |
| ESLint | **PASS**, sin hallazgos | `frontend-lint.log` |
| Build de producción | **PASS**, 273 módulos, comprobaciones de legales y SEO correctas | `frontend-build.log` |
| Playwright de G0.5a | **5 / 5 PASS** en 37,8 s. Copa v1 histórica, Copa v2 disputada, Copa v2 con retirada, las cinco secciones de Mi Panel y retirada de Liga desde Blade hasta React. | `e2e-acceptance.log` |
| Playwright de identidad pública | **5 / 5 PASS** en 16,7 s. Flujo desde Escuela, confirmación y revocación del alias en menores de 14, conformidad entre 14 y 17, enlaces caducados, denegados e inválidos y privacidad del recorrido. | `e2e-public-identity.log` |

Cada lote Playwright usó un stack E2E desechable nuevo con los datos del
seeder oficial. Se usaron las aserciones, timeouts, reintentos y configuración
vigentes, con un worker Chromium y Vite de desarrollo con StrictMode.

### Remediación, historia y concurrencia

| Corrección | Evidencia de regresión |
| --- | --- |
| H01 y captura de enlace de FIX2 | `OfficialResultPublicIdentityTest` (5), los casos de montaje, StrictMode y desmontaje de `PublicIdentityConfirmationPage.test.jsx` y los cinco recorridos de identidad pública. |
| H02 | `LeagueWithdrawalOrdinaryCancellationTest` (3), `CategoryEntryWithdrawalConcurrencyTest` (6) y `ResultRevisionStage2Test` (63), incluidos el rechazo sin escrituras parciales y el caso de anulación legacy que conserva resultados genuinos y una cancelación causada. |
| M01 y CLOCK | `LeagueIncidentAnchorTest` (10) y `HistoricalEvidenceClockTest` (8), con retirada, reintento, reapertura y verificación ante retroceso del reloj. |
| M02 y M03 | `LeagueIncidentWorkflowAlignmentTest` (3), la regresión de Mi Panel y la matriz E6, incluida la resolución como única historia protegida de `LeagueIncidentHistoryProtectionTest`. |
| L01 y etiqueta de Copa de FIX2 | `MatchDetails.test.jsx`, `competitionPresentation.test.js`, `categoryScheduleContract.test.js` y `CupResolvedFixtureReservationTest` (3). |
| L02 | Matrices de resolución de incidencias, retirada de Copa y Copa v2 con cardinalidad transaccional exacta. |

Los diez vectores de `backend/tests/Fixtures/official-results/` coinciden
byte a byte con la captura previa a las pruebas y con los blobs de
`12f7937` (base de G0.5a). Los manifiestos SHA-256 `before.vectors.sha256`
y `after.vectors.sha256` coinciden con FIX y CLOCK. La reconstrucción y los
digests se verificaron en las particiones. La selección histórica v1 de
FIX2 volvió a pasar sus 91 casos en nueve clases. También pasaron el
despacho de Liga que conserva los bytes v1, la lectura del cuadro histórico
de Copa v1 y la publicación de su campeón en Chromium.

Las particiones incluyen las cuatro clases del gate W2 original
(`AncestorRequestUnionLockTest`, `CategoryDestructiveWriterConcurrencyTest`,
`CategoryProtectedDeletionConcurrencyTest` y `CompetitiveHistoryConcurrencyTest`),
con 147 casos aprobados. El inventario de concurrencia recoge 1.062 casos en
33 clases. Los originales contienen 913 bloques instrumentados y 230
resultados de procesos C1.1-C sin transacción PDO activa y con nivel
Laravel cero. La matriz física
de nueve clases correlacionó **322 esperas InnoDB sobre registros de índice
primario en 321 casos**, con conexiones de solicitante, bloqueador y
observador independientes. Los **644 procesos** de la matriz terminaron
sin transacción PDO activa y con nivel Laravel cero. En 640 hubo una sola
transacción y cuatro siguieron la excepción C-L1 (tres de Copa y uno de
Liga). Cada excepción correspondió a un cambio de slug, con interbloqueo
físico 1213, secuencia BEGIN → ROLLBACK → BEGIN → COMMIT y un único commit
del cambio de slug. La operación destructiva conservó un solo intento.
La matriz y los controles de custodia se detallan en `backend-summary.json`
y en los logs privados del runner.

HIGH-1 se capturó antes de la primera ejecución y se cerró después de ambos
lotes E2E. `before.*`, `after.*` e `integrity.log` acreditan los mismos
contenedores, redes y volúmenes del daemon, los mismos IDs, estados,
arranques, reinicios y montajes de los tres contenedores de desarrollo,
**cero transacciones InnoDB abiertas** y **cero recursos de testing o E2E**
al inicio y al cierre.

### Incidencias y riesgos residuales

- Los primeros tres intentos se interrumpieron porque el registrador de
  eventos de PHPUnit no pudo abrir `/dev/stdout` (código 255 con
  `cleanup=0 gate=0`). Los originales están en `attempt-dev-stdout/`.
  La repetición cambió únicamente el destino de telemetría a
  `php://stdout` y completó las mismas particiones. La cobertura y los
  resultados de aceptación proceden de esta segunda ejecución.
- Reducir la memoria de PHPUnit sigue siendo deuda no bloqueante. La
  regresión oficial conserva la partición determinista y el límite de 256 MB.
- La garantía causal de las anclas reside en los writers bajo bloqueo. Se
  conservan los límites del verificador histórico y el rechazo transitorio
  recuperable de Copa ante retrocesos de reloj.
  [Registro de FIX2](#g05b-fix2--correcciones-finales-de-la-revisión-diferencial) y
  [comparaciones CLOCK](36-league-provenance-and-official-evidence.md#comparaciones-examinadas).
- E6 integrada permanece **NOT_VALIDATED**. Quedan la aceptación local de
  nivel 2 con datos representativos y la validación por entorno.

El alcance versionable de G0.5b-FINAL es `docs/05-testing.md`,
`docs/06-roadmap.md` y `docs/CURRENT_STATE.md`.

## G0.5c.1 — Recuperación verificada del backup de producción

**GO técnico** el 2026-12-23, sobre `feature/withdrawals@f260221`. G0.5c.1a
identificó el snapshot y G0.5c.1b recuperó sus dos artefactos no multimedia.
Roberto ejecutó la recuperación en su terminal y aportó el resultado
sanitizado. Los agentes no accedieron al contenido del dump ni a las
credenciales.

### Procedencia

| Elemento | Valor |
| --- | --- |
| Repositorio Restic | `65327d40bbd21a7b6d33e388b9ccd98ac6db077d38aa0c87a46eb15bba193b45` |
| Destino | `rclone:gdrive-galotxes-backup:galotxes-backup-drivefile/production` |
| Snapshot | `72ce0f84153b3a4bcc8fde1ec10d5836360508a1ca22fbac0ae0aef6240c000d` |
| Fecha del snapshot | 2026-12-23, 04:04:52 CET |
| Fecha del manifiesto | `2026-12-23T03:04:51Z` |
| Host y tag | `galotxas-production-backup`, `galotxas-production` |

El snapshot se fijó por su ID completo. El repositorio contenía snapshots
diarios de producción entre el 19 y el 23 de diciembre, en torno a las
04:00 CET. Esta observación no acredita la expresión cron configurada.

### Artefactos y comprobaciones

| Artefacto | Bytes | SHA-256 |
| --- | ---: | --- |
| `galotxas.sql` | 585.371 | `9c1f6ffb5460eb479d0fe39e83feb8f52d6c9e8011cb642e20386593cb9a455f` |
| `manifest.json` | 313 | `04caf0526a4f7996ae58b30330b1a225eaceb9a36bcfd98ea714231d7879bea9` |

- **Identidad: PASS.** ID del repositorio, y host, tag, ruta y fecha del
  snapshot.
- **Manifiesto: PASS.** Esquema 1 con sus claves exactas, entorno y base
  esperados. El recuento de media declarado (202 archivos, 5.754.666 bytes)
  coincide con el listado del snapshot.
- **Dump: PASS.** El tamaño y el SHA-256 calculados coinciden con el
  manifiesto. UTF-8 válido, cabecera y cierre de `mariadb-dump`, una única
  base de datos y 49 tablas sin duplicar, incluida `migrations`.
- **Relectura final con `sha256sum`: PASS.**

El SHA-256 del manifiesto se calculó tras la recuperación y sirve para
comprobar la copia conservada. No se contrastó con un valor externo.

La copia original se conserva fuera de Git en
`/home/robert/galotxas-backups/production-snapshot-72ce0f84`, con permisos
`0500` en el directorio y `0400` en ambos archivos. Contiene datos reales sin
anonimizar y queda sujeta a las
[reglas de las copias de producción](#niveles-de-validación-de-retiradas).
No se recuperó media.

### Pendiente de validar

- Importabilidad del dump en MariaDB.
- Esquema, constraints e integridad referencial.
- Estado efectivo de oficialización de Liga y Copa.
- Integridad global del repositorio Restic, fuera de esta validación
  selectiva.
- E6 integrada, que permanece **NOT_VALIDATED**.

Los tres primeros puntos corresponden a G0.5c.2, pendiente de autorización
expresa.

### Incidencias de infraestructura

| Incidencia | Estado |
| --- | --- |
| La autenticación OAuth de Rclone en WSL fallaba al acceder al repositorio. | **Resuelta** el 2026-12-23. Roberto reautenticó Rclone y comprobó el acceso con Restic. Fue un fallo del entorno local; no hay evidencia que lo relacione con Railway. |
| El temporizador `wsl-backup.timer` figura `disabled`. Pertenece al respaldo de WSL, independiente del backup de producción. | **Aclarada** el 2026-12-23: no es un fallo. El respaldo lo lanza a diario a las 07:00 la tarea de Windows `WSL Daily Backup`, con ejecuciones registradas del 20 al 22 de diciembre. |
| Ese respaldo copia `/home/robert` a un SSD y a Google Drive, e incluía el directorio de la copia recuperada. | **Resuelta** el 2026-12-23, antes de la ejecución de las 07:00. Roberto añadió el directorio al archivo de exclusiones que usan ambos destinos. |
| En `/home/robert/galotxas-backups/production/` hay un dump de producción del 2026-11-07 sin cifrar y con permisos `0644`, junto a una copia `.gpg`. | **Pendiente.** Restringir permisos y decidir su conservación o eliminación. |

## G0.5c.2b — Preparación y ensayo sintético del entorno aislado

**GO técnico del ensayo** el 2026-12-23, sobre `0ae3f16` con los cambios del
bloque sin consolidar. La copia real no se ha leído ni importado y el proyecto
`galotxas-g05c` no se ha creado. [Arquitectura y guardas](13-docker-environment-isolation.md#entorno-de-aceptación-de-g05c).

```bash
python3 -I -B backend/docker/test-acceptance-db.py
```

El dump sintético procede de las 54 migraciones de `origin/main`, con las
mismas opciones de `mariadb-dump` que el backup. Tiene 49 tablas, igual que el
dump real, y filas centinela para detectar fugas en la salida.

**65 comprobaciones PASS** en 56 s:

| Ámbito | Evidencia |
| --- | --- |
| Destino | Rechazo del contenedor de desarrollo, volumen recreado, contenedor ajeno en la red y recursos preexistentes. Seis alteraciones del Compose rechazadas, entre ellas puerto publicado, socket Docker y volumen de desarrollo. |
| Modo real | Rechazo sin terminal, con otra frase y con otro dump. |
| Red | Sin salida externa ni acceso a desarrollo. La misma sonda detecta un contenedor con salida. |
| Importación | Rechazo de otra base, permisos abiertos y enlace simbólico. Un error queda en código y línea, y bloquea el reintento. |
| Neutralización | Ocho tablas vacías y tres columnas modificadas, sin otros cambios. PHP no valida la contraseña original y reconoce el hash. Un fallo revierte la transacción completa. Un trigger o una columna sensible desconocida detienen el proceso. |
| Integridad | 74 claves foráneas sin huérfanos y 25 `CHECK` cumplidos. Se detectan un cambio no autorizado y huérfanos provocados. |
| Permisos | El usuario de aplicación no accede antes de `grant` y después solo a su base. |
| Limpieza | `destroy` se niega ante un recurso ajeno. Al terminar no quedan recursos sintéticos y desarrollo conserva su huella. |

### Límites

- El recorrido completo del modo `real` no se ha ejecutado. Comparte código
  con el sintético, salvo nombres, ruta y hash fijados y confirmación.
- No se repitieron las suites globales: no cambia código de la aplicación.
- La importación real, `validate` sobre ella y E6 (**NOT_VALIDATED**) siguen
  pendientes.

## G0.5c.2 — Restauración real y validación del estado inicial

**GO: G0.5c.2 completado** el 2026-12-23, sobre `feature/withdrawals@7f3559e`.
Roberto ejecutó `real prepare`, `real restore` y `real validate` en su
terminal, con dictamen GO en las tres órdenes, y aportó los resultados
agregados. Los agentes no accedieron a los datos. Este registro cierra los
pendientes que las secciones anteriores asignaban a G0.5c.2.

### Restauración y neutralización

| Control | Resultado |
| --- | --- |
| Destino | Contenedor, red y volumen de `galotxas-g05c` acreditados, sin puertos publicados. |
| Red | Sin salida externa ni acceso a desarrollo en seis destinos. |
| Copia original | SHA-256 correcto antes y después de importar. Rutas excluidas del backup de WSL. |
| Referencia 1, importada | 49 tablas, 3.814 filas. |
| Referencia 2, neutralizada | 49 tablas, 2.168 filas. |
| Cambios | Ocho tablas operativas vacías y credenciales y enlaces de confirmación inutilizados. 45 de 49 tablas idénticas y ningún cambio fuera de la lista autorizada. |
| Accesos | Usuario de aplicación sin permisos. Desarrollo intacto. |

### Estado inicial

| Control | Resultado |
| --- | --- |
| Esquema | 49 de 49 tablas y 54 de 54 migraciones, sin diferencias con las previstas. |
| Integridad | 74 de 74 claves foráneas sin huérfanos y 25 de 25 `CHECK` cumplidos. |
| Competición | 1 temporada, 1 campeonato (`active`), 9 categorías, 78 entradas y 347 partidos, todos validados. |
| Personas e informes | 84 usuarios, 81 jugadores y 565 informes de resultados. |
| Oficialización | 18 resultados vigentes: Liga y Copa de las nueve categorías, todos en versión 1. |
| Evidencia oficial | 78 filas de Liga, 9 campeones de Copa y 338 snapshots de partidos. |

La validación no escribió datos y dejó desarrollo intacto.

### Compatibilidad con E1

El estado `active` del campeonato es compatible con
[E1](07-decisions.md#g03--continuidad-de-liga-v2-dp-1-dm-2-y-e1e5), que exige
Liga y Copa «efectivamente cerradas», no un valor de `Championship.status`.
El [dominio](01-domain.md) declara que la oficialidad no depende de que ese
campo sea `finished`: es administrativo y puede cambiar sin oficializar,
reabrir ni recalcular nada. En el código solo se valida, se edita y se
muestra. `OfficialResultMutationGuard` decide la protección por los
resultados oficiales vigentes, no por ese estado.

Las 18 versiones vigentes acreditan ese cierre en la fecha de la copia. E1
pide confirmarlo antes del despliegue, así que debe repetirse entonces en
producción. Cambiar el campeonato a `finished` sería una edición
administrativa opcional, no un requisito.

### Diferencia entre partidos y snapshots

Los nueve partidos validados sin snapshot corresponden al tercer puesto de
cada categoría, que la evidencia de Copa v1 excluye por contrato:

- Liga v1 exige la liguilla completa y validada, y conserva todos sus
  partidos.
- Copa v1 conserva exactamente tres: dos semifinales y Final. El tercer
  puesto queda fuera de los snapshots y del digest.
- La regla ya está en `origin/main` y la fijan
  `CupOfficializationReadinessTest::test_third_place_content_never_blocks_or_enters_the_source`
  y `CupOfficialResultLifecycleTest::test_third_place_remains_editable_while_cup_is_official`.

| Parte | Partidos | Snapshots |
| --- | ---: | ---: |
| Liga | 311 | 311 |
| Copa: semifinales y Final (9 × 3) | 27 | 27 |
| Copa: tercer puesto (9 × 1) | 9 | 0 |
| **Total** | **347** | **338** |

Los 311 partidos de Liga coinciden con los de la
[auditoría de producción de 5.7-F](#57-f--ocupación-global-y-planificación-producción-pass--closed).
El desglose se deduce de esa cifra, los totales y las reglas v1; no se
cotejaron identificadores. Es historia correcta y no requiere corrección ni
regularización.

### Límites

- Acredita el estado anterior a las migraciones. Las diez pendientes y su
  comparación con la referencia 2 corresponden a G0.5c.3.
- No se han ejecutado los lectores de la aplicación ni recalculado los digests
  oficiales v1 sobre la copia.
- El tercer puesto de una Copa v1 sigue siendo editable aunque la Copa sea
  oficial.
- E6 integrada permanece **NOT_VALIDATED**.

## G0.5c.3a — Preparación y ensayo sintético de las migraciones

**GO técnico del ensayo** el 2026-12-23, sobre `63cf78d` con los cambios del
bloque sin consolidar. No se ha consultado ni migrado la copia real.
[Inventario, ejecutor, digests y recuperación](13-docker-environment-isolation.md#migraciones-pendientes).

```bash
for parte in base rechazos fallo migracion discrepancias; do
  python3 -I -B backend/docker/test-acceptance-db.py "$parte" &
done; wait
```

La fixture tiene el esquema de producción y dos categorías completas, una
individual y otra de dobles, con tercer puesto y partidos a cero. Sus cuatro
resultados oficiales los emite el código v1 de producción, de modo que los
digests son auténticos.

| Parte | PASS | Evidencia |
| --- | ---: | --- |
| `base` | 70 | Repite G0.5c.2b, porque se han reorganizado funciones compartidas. |
| `rechazos` | 29 | Se detiene sin preparar, sin restaurar, ante un digest alterado y ante una entrada `withdrawn` sin evidencia. Un preflight fallido no deja permisos. |
| `fallo` | 33 | MariaDB niega al migrador ocho cambios ajenos. Un fallo real en la cuarta migración deja DDL parcial (3 de 10 migraciones, 8 de 18 tablas): conserva journal, log y entorno, retira permisos y bloquea el reintento. La reconstrucción posterior termina en GO. |
| `migracion` | 35 | Recorrido completo con otra collation de base. 49 tablas previas idénticas, 121 claves foráneas y 99 `CHECK`, ocho journals completos y siete rankings iguales. Digests v1 reproducidos antes y después con el código de producción, y después con el actual. |
| `discrepancias` | 29 | Detecta e identifica nueve alteraciones, entre ellas un 10–0 modificado, un digest sustituido, evidencia fabricada y un trigger ausente. |

Las partes comparten las comprobaciones iniciales y finales, que cuentan en
cada una. Pico de memoria de Laravel: 28 MB de 256. Al terminar no quedan
recursos sintéticos y desarrollo y el proyecto real conservan su identidad.

### Límites

- El modo `real` de las órdenes nuevas solo se ha probado hasta su rechazo sin
  terminal. Comparte código con el sintético, salvo la confirmación, la
  exigencia de Git limpio y el control de la copia original.
- La reproducción de los 18 digests reales es desconocida hasta el preflight.
  Si alguno no coincide, se detiene antes de migrar y no se corrige nada.
- La fixture es pequeña. No acredita duraciones ni memoria con el volumen real.
- El ensayo usa `APP_ENV=local`. Las migraciones c2, c2b y c5 siguen bloqueando
  staging y producción, cuyo procedimiento remoto sigue pendiente.
- No se repitieron las suites globales: no cambia código de la aplicación ni
  ninguna migración.

## G0.5c.3 — Migración real en el entorno aislado

**GO: G0.5c.3 completado** el 2026-12-23, con checkpoint
`feature/withdrawals@5195a50`. Roberto ejecutó `real check`,
`real migrate-preflight`, `real migrate` y `real migrate-validate` en su
terminal, las cuatro con dictamen GO, y aportó los resultados agregados. Los
agentes no accedieron a los datos. Es la validación real de las migraciones
locales y cierra los pendientes que G0.5c.2 y G0.5c.3a dejaban para este bloque.

### Preflight y ejecución

| Control | Resultado |
| --- | --- |
| Destino | Identidad, aislamiento y exclusiones del backup verificados. |
| Estado previo | Esquema y datos idénticos a la referencia 2. 54 migraciones registradas y diez pendientes, las previstas. |
| Ejecutor | PHP 8.2.32 con límite de 256 MB. Pico de la sonda: 30 MB. |
| Digests y filas v1, código de producción | Liga 9/9 y Copa 9/9. |
| Escrituras del preflight | Ninguna. Permisos temporales retirados. |
| Migración | 10/10 migraciones y 18/18 tablas nuevas, sin errores de Laravel. Permisos retirados. |

### Validación posterior

| Control | Resultado |
| --- | --- |
| Totales | 67 tablas y 64 migraciones. |
| Histórico | 49 tablas previas preservadas, salvo los [cambios autorizados](13-docker-environment-isolation.md#migraciones-pendientes). |
| `categories.archived_at` | Presente y `NULL` en todas las filas. |
| Registro | Diez migraciones en orden y en un único lote. 8/8 journals completos. |
| Tablas nuevas | 18, vacías, con definiciones y triggers conformes. |
| Otros objetos | Sin vistas, eventos, rutinas ni triggers inesperados. |
| Integridad | 121/121 claves foráneas sin huérfanos y 99/99 `CHECK` cumplidos. |
| Digests y filas v1 | Liga 9/9 y Copa 9/9, con el código de producción y con el actual. |
| Rankings | Diez, idénticos con ambas versiones del código. |
| Memoria de las sondas | 30 MB con el código de producción y 32 MB con el actual. |
| Cierre | Sin escrituras, permisos retirados y referencia 3 registrada. Copia original y desarrollo intactos. |

No hubo regularización retroactiva, adopción legacy automática ni fabricación
de procedencia, retiradas o incidencias, conforme a E1 y E2.

La referencia 3 es el estado de integridad anterior a las modificaciones de
la aceptación funcional. [No es una copia restaurable](13-docker-environment-isolation.md#referencias-de-integridad).

### Pendiente

- Aceptación funcional de nivel 2, [cerrada después](#g05c--cierre) en G0.5c.4.
- Validación integrada de E6, que sigue **NOT_VALIDATED**.
- Procedimiento de migración remota, con sus guardas y preflights propios.
  Este resultado no se extrapola a staging ni a producción.
- Reconfirmación de E1 en producción antes del despliegue.
- Consolidación de un único entorno local habitual, después de cerrar G0.5.

## G0.5c.4a — Habilitación de la aplicación y ensayo sintético

**GO técnico, solo con datos sintéticos**, el 2026-12-23 sobre `857c0dd`. No se
ha habilitado la aplicación sobre la copia real ni se han leído sus datos.
[Arquitectura, guardas y uso](13-docker-environment-isolation.md#aplicación-de-g05c4).

`backend/docker/test-acceptance-db.py` incorpora tres partes. Las cinco
anteriores se repiten porque comparten funciones modificadas.

| Parte | PASS | Cobertura |
| --- | --- | --- |
| `habilitacion` | 32 | Rechazo sin restaurar, sin migrar o sin validar; referencia 3 alterada, ausente o de otro esquema; datos cambiados; otro servidor; contenedor ajeno en la red; frontend con otra API. Sin permisos ni servicios residuales. |
| `aplicacion` | 59 | Arranque sin migraciones ni recreación de la base, aislamiento de ambos servicios, permisos, administrador, HTTP, CORS, CSRF, cookies, navegador y acceso desde Windows. |
| `parada` | 34 | Cambio histórico y trigger eliminado detectados, parada sin permisos residuales, segundo arranque con la base detenida y esquema alterado. |
| `base`, `rechazos`, `fallo`, `migracion`, `discrepancias` | 200 | Regresión de la herramienta: 74, 29, 33, 35 y 29. |

- Chromium, con el mismo proxy y las mismas reglas de resolución que el
  procedimiento manual, completa portada, login SPA, `/me` y panel. Solo
  contacta con los dos orígenes locales; una petición y una navegación
  externas quedan bloqueadas.
- La cuenta de aplicación no puede ejecutar DDL ni escribir en `migrations`, y
  `migrate:fresh` falla sin efecto.
- La definición de base, red y volumen no cambia respecto al Compose con el
  que se creó el entorno real.
- Desarrollo y proyecto real sin cambios. Recursos sintéticos eliminados.

**Límites.** El perfil de navegador se ha probado con Chromium en Linux, no con
Chrome de Windows. No se han ejecutado recorridos funcionales.

## G0.5c.4b — Aplicación real aislada y convivencia con el histórico

**GO**, el 2026-12-23 sobre `7bf0f98`. Roberto habilitó la aplicación sobre la
copia real migrada y revisó personalmente las pantallas. No se han compartido
datos ni capturas.

- Arranque seguro de Laravel, Nginx y React, y acceso a la web pública y al
  panel con el administrador local.
- Campeonato histórico y sus nueve categorías, con clasificaciones oficiales
  de Liga, cuadros y campeones de Copa y estado oficial de ambas partes.
- Calendarios y resultados históricos, y rankings de categoría, campeonato,
  temporada y general.
- Sin errores, avisos de procedencia incompleta ni inconsistencias visuales
  relacionadas con las retiradas.
- `real app-compare`: `sessions` +2 y `users` +1. Definiciones y triggers de
  inmutabilidad conformes, filas históricas y esquema iguales a la referencia
  3 (67 tablas) y desarrollo intacto.

## G0.5c.4c — Aceptación funcional v2

**GO: G0.5c.4 completado** el 2026-12-24.
[Comprobación definitiva](#comprobación-definitiva). Roberto ejecutó los recorridos. La evidencia son la salida de las órdenes, que
es agregada, y un resultado por paso, sin nombres ni capturas.

### Escenario

`app-scenario` envía peticiones a las rutas del panel como administrador local
y usa los servicios de jugador para solicitudes, reportes y reprogramaciones.
No inserta filas: la procedencia, los manifests y las revisiones los escriben
los mecanismos instrumentados. Todo lleva el prefijo `[G05C-n]` o el dominio
`g05c.example.test`. La temporada se crea planificada, porque solo puede haber
una activa y la histórica no se toca.

| Campeonato | Contenido | Para qué |
| --- | --- | --- |
| Individual | «Liga y Copa», seis jugadoras. La 1 tiene una victoria y cuatro partidos pendientes, uno con reprogramación solicitada y otro con un reporte sin cerrar. La 7 está aprobada y sin inscribir. | A–E, D07–D10 |
| Dobles | «Parejas», tres parejas con las mismas jugadoras. La 1 tiene una victoria y un partido pendiente. | Retirada de pareja, reapertura de Liga |
| Archivo | «Para archivar» y «Hermana», dos jugadoras cada una, sin resultados. | DM-2, D07 |
| Campeonato vacío y Temporada vacía | Una categoría vacía y ningún participante. | D01, D03, D05 |

Son siete jugadoras sintéticas adultas en total. Si falta alguna pista
numerada de la 2 a la 5, se crea; las existentes no se modifican.

### Ensayo sintético

| Parte de `test-acceptance-db.py` | PASS | Cobertura |
| --- | --- | --- |
| `escenario` | 49 | Preparación, rechazos previos, guion HTTP antes y después, los pasos de la guía por las rutas del panel en el recorrido previsto y en el corregido, evidencias, Mi Panel, acceso de una jugadora y detección de una fila nueva unida al histórico y de una cuenta sin identificar. |
| `aplicacion` | 59 | Regresión, porque `app-compare` cambia. |

El ensayo no sustituye a la revisión visual de Roberto.

### Guía de ejecución

En cada paso se anota **PASS** o **FALLO** y, si falla, el texto del aviso. Ante
un resultado distinto del previsto, detenerse. No repetir la operación ni
tocar ninguna entidad sin el prefijo `[G05C-n]`.

**0. Preparar.** Con este bloque consolidado en Git:

```bash
python3 -I -B backend/scripts/acceptance-db.py real app-start      # solo si la aplicación está parada
python3 -I -B backend/scripts/acceptance-db.py real app-scenario   # una sola vez; elegir una contraseña nueva
python3 -I -B backend/scripts/acceptance-db.py real app-http       # pide la contraseña del administrador local
python3 -I -B backend/scripts/acceptance-db.py real app-open       # en otra terminal, mientras se navega
```

Las tres primeras deben terminar en `DICTAMEN: GO`. `app-scenario` muestra las
direcciones de cada categoría. El navegador se abre con el
[perfil aislado](13-docker-environment-isolation.md#aplicación-de-g05c4).

| Paso | Qué hacer | Resultado esperado |
| --- | --- | --- |
| **1. Composición cerrada (A)** | En Individual, inscribir a la Jugadora 7. Después, «Regenerar calendario de liga» en su campeonato. | Ambos se rechazan: «La composición está cerrada…» y «No se puede regenerar la liga: hay resultados…». La 7 no aparece en la categoría. |
| **2. Incidencias (C)** | En Individual, comprobar «Oficializar Liga». Abrir «Retiradas de Liga» y «Previsualizar retirada» de la Jugadora 1. Resolver con motivo «Resolver la solicitud pendiente» y «Cerrar los reportes como incidencia». | «Oficializar Liga» está desactivado. La previsualización no permite confirmar. Tras cada resolución: «Incidencia cerrada y registrada». |
| **3a. Retirada individual (B)** | Volver a previsualizar la retirada de la Jugadora 1, aceptar los cuatro partidos y confirmar. | «Retirada registrada». Conserva su victoria; los otros cuatro figuran no disputados y sin tanteo. |
| **3b. Retirada de pareja (B)** | En Dobles, previsualizar la retirada de la Pareja 1 indicando a la Jugadora 1. Sin cerrar esa pestaña, aplazar en otra su partido pendiente (`postponed`, Guardar). Confirmar en la primera. Previsualizar de nuevo y confirmar. | La primera confirmación se rechaza: «La previsualización ha caducado». La segunda retira a la pareja completa. |
| **4. Liga oficial (D)** | En Dobles: «Generar copa»; «Oficializar Liga»; «Reabrir» sin motivo y con motivo; «Oficializar Liga»; «Generar copa». En Individual: «Oficializar Liga». | Copa rechazada antes de oficializar y también después, por haber menos de cuatro participantes. Dobles queda en v2 y conserva v1 como reabierta. Individual queda en v1. Copa no cambia de estado. |
| **5a. Cuadro de Copa (B, F)** | En Individual, «Participación en Copa»: renuncia de la primera clasificada. «Generar copa» dos veces, «Eliminar copa» y «Generar copa». «Reabrir» la Liga con motivo. | Entra la siguiente clasificada. Todo se acepta salvo la reapertura, que se rechaza mientras exista el cuadro. **Generar Copa tres veces en total.** |
| **5b. Copa con historia (F)** | Validar las dos semifinales, por ejemplo 10–6 (`validated`, Guardar). «Generar copa» y «Eliminar copa». «Generar finales» dos veces. Validar la final. «Generar finales» otra vez. | Con semifinales jugadas, regenerar y eliminar se rechazan. Las finales intactas sí se regeneran; con la final jugada, no. |
| **5c. Retirada y oficialización (B, D)** | Retirar de Copa a una participante del tercer puesto. «Oficializar Copa», «Reabrir» con motivo y «Oficializar Copa». | El tercer puesto se resuelve sin tanteo. Copa queda en v2 y conserva v1. La Liga sigue oficial en v1. |
| **6. Archivo (F)** | «Regenerar calendario de liga» en el campeonato Archivo. Archivar «Para archivar» con motivo e intentar inscribir en ella. Regenerar de nuevo. Reactivar con motivo. Regenerar otra vez. | Las dos primeras regeneraciones se aceptan; la segunda solo cambia «Hermana». Archivada, la categoría no ofrece edición. Reactivada, su partido sigue aplazado. La última regeneración se rechaza. |
| **7. Borrados (F)** | Desde los listados, eliminar la categoría Individual, su campeonato y la temporada «Aceptación». Después, la «Categoría vacía», el «Campeonato vacío» y la «Temporada vacía», en ese orden. | Los tres primeros se rechazan. Los tres últimos se aceptan. |
| **8. Presentación (E)** | En React, revisar ambas categorías, el cuadro de Copa y los rankings. Entrar en Mi Panel como Jugadora 1 y como Jugadora 3. | La retirada figura como tal y sin posición en su categoría; sus resultados permanecen. Mi Panel no ofrece acciones sobre lo cerrado y es coherente con la web. El campeonato histórico se ve igual. |

**9. Cerrar.**

```bash
python3 -I -B backend/scripts/acceptance-db.py real app-evidence   # también sirve para ver el avance
python3 -I -B backend/scripts/acceptance-db.py real app-http
python3 -I -B backend/scripts/acceptance-db.py real app-compare
```

`app-evidence` debe terminar sin pasos pendientes y las tres órdenes en
`DICTAMEN: GO`. Se entregan sus salidas y la lista de pasos. El entorno se
conserva y no se ejecuta `destroy`.

### Guion HTTP: D02, D04 y D06

`app-http` usa el socket privado del proyecto acreditado, de modo que no puede
alcanzar otro destino. Actúa sobre entidades cuyo prefijo y procedencia comprueba
antes y nunca muestra cuerpos, cookies ni tokens.

| Petición `DELETE /api/v1/admin/…` | Previsto |
| --- | --- |
| `categories`, `championships` y `seasons` con historia, sin sesión | 401 |
| Las mismas, como administrador | 409, con mensaje y sin efecto en ninguna tabla |
| `categories` inexistente | 404 |
| Las tres, vacías y creadas por el propio guion | 204; las demás tablas quedan iguales |

### Comparación final

`app-compare` mantiene sus comprobaciones: definiciones, triggers y filas
históricas y esquema iguales a la referencia 3. Añade que ninguna fila nueva
dependa de una entidad histórica, salvo las pistas, y que las cuentas y
temporadas nuevas estén identificadas. Esto cubre E1 y E2: una procedencia
fabricada para una categoría histórica se detecta.

`app-evidence` recalcula los rankings históricos de categoría y campeonato y
los coteja con los de la migración. El ranking general y los listados sí pueden
incluir a las participantes sintéticas; ese cambio es esperado.

### Ejecución manual real

**Recorridos completados por Roberto** en la copia real aislada, el 2026-12-24:
retiradas de Liga y Copa, incidencias, oficializaciones, reaperturas, archivo
DM-2, guardas de eliminación y presentación en React y Mi Panel. Sin datos ni
capturas compartidos. La oficialización y la reapertura de Copa se
completaron en la [comprobación definitiva](#comprobación-definitiva).

**Desviación en el paso 5a.** Se generó Copa las tres veces previstas sin haber
registrado antes la renuncia de la primera clasificada. Con cuadro constituido la
renuncia se bloquea, y regenerar no deja hueco para registrarla. Sin ningún
resultado de Copa introducido, la secuencia correctiva fue: eliminar la Copa
intacta (D09), registrar la renuncia y generar por cuarta vez. D09 conserva la
evidencia de los sorteos anteriores, así que no se perdió ninguna.

`app-evidence` exigía tres cuadros por el orden de la guía, no por una regla del
producto. Ahora lee cada cuadro con el lector del producto y admite solo dos
historias exactas:

| Recorrido | Cuadros | Renuncias recogidas |
| --- | --- | --- |
| Previsto | 3 | 1, 1, 1 |
| Corregido, el ejecutado | 4 | 0, 0, 0, 1 |

Exige además secuencias consecutivas y que la renuncia sea de la primera
clasificada y la excluya de la selección. Es más estricto que el recuento
anterior: cualquier otra combinación queda pendiente.

### Observaciones de producto y correcciones

| Observación | Causa | Corrección |
| --- | --- | --- |
| Una Copa v2 oficial no mostraba el destacado «Campeón de Copa». | La API ya publicaba `cup.champion`. `CupPage` lo sustituía en v2 por la lista de posiciones. | El destacado es común a v1 y v2 y usa `cup.champion`. En v2 incluye las cuatro posiciones. Sin resultado oficial vigente no aparece. |
| «Registrar retirada» solo abría la previsualización. | Rótulo del botón. | «Previsualizar retirada». La definitiva sigue siendo «Confirmar retirada». |
| Regenerar finales protegidas por una retirada de Copa mostraba «Requiere revisión técnica». | El mensaje faltaba en la lista de `ScheduleMutationResponse`. | «La retirada de Copa protege este partido y su historial.» |
| El alta tardía hablaba de regenerar la Liga. | Se mostraba el rechazo interno del calendario. | «La composición está cerrada…», con la vía de la retirada competitiva. |
| El alta tardía posterior a una retirada devolvía un error 500. Detectado al probar la corrección anterior. | El rechazo de la guarda no se traducía. No había efectos. | El mismo mensaje de composición cerrada. |

Reglas, guardas y efectos no cambian.

**Mi Panel y rankings, conformes al dominio:**

- J3–J4 es el único partido de «Hermana». Sigue programado porque la segunda
  regeneración solo sustituyó su calendario y nunca se archivó.
- J1 figura con cero partidos y cero puntos en «Para archivar»: allí está
  inscrita y no se ha retirado. No aparece en las clasificaciones de
  las categorías que abandonó ni en el ranking de sus campeonatos.
- Sus resultados genuinos siguen en los rankings de temporada e histórico, que no
  aplican la [exclusión por retirada](01-domain.md#elegibilidad-competitiva-tras-retirada-g03-b1).

### Verificación focalizada de las correcciones

Solo con datos sintéticos:

| Comprobación | Resultado |
| --- | --- |
| PHPUnit, doce clases afectadas | 283 / 2.285 PASS |
| Vitest de Copa, categoría y componentes de competición: v1, v2, retirada y reapertura | 46 PASS |
| Playwright, `cup` y `league-withdrawal` | 4 PASS |
| ESLint y build | Correctos |
| `test-acceptance-db.py escenario`: ambos recorridos (49 y 52 pasos), doce historias de cuadros rechazadas y Mi Panel | 49 PASS |

### Comprobación definitiva

**GO** el 2026-12-24, sobre `5dd886d` y en la copia real aislada. La ejecutó
Roberto; aquí constan sus resultados comunicados, que son agregados.

**Revisión visual:**

- Copa histórica v1: destacado oficial del campeón preservado.
- Copa instrumentada v2: destacado del campeón y cuatro posiciones correctos.
  Los puestos resueltos por retirada se distinguen de los disputados.
- Copa oficializada en versión 1, reabierta y oficializada en versión 2. Estos
  pasos se omitieron en la primera pasada y se completaron después, sin crear
  versiones fuera de las previstas.
- Botón «Previsualizar retirada», React, Mi Panel y rankings correctos.

**`app-evidence`: GO, todos los pasos acreditados.**

| Recorrido | Evidencia |
| --- | --- |
| A. Procedencia | Procedencia instrumentada y manifests en las cuatro categorías. Alta tardía rechazada: la Jugadora 7 no se incorporó. |
| B. Retiradas | Individual, con cuatro partidos no disputados y sin tanteo, y de pareja completa. Renuncia y retirada de Copa. Resultados genuinos sin cambios. |
| C. Incidencias | Reprogramación y reporte resueltos. |
| D. Oficialización | Liga individual v2 verificada. Liga de dobles y Copa: versión 1 reabierta y versión 2 oficial, ambas verificadas. |
| E. Rankings | Retiradas sin posición en su clasificación y con sus resultados en la temporada. Diez rankings históricos de categoría y campeonato sin cambios. |
| F. E6 y DM-2 | D01, D03 y D05 con entidades vacías. D07: hermana regenerada y archivada intacta. D08 y D09: cuatro cuadros con renuncias 0, 0, 0, 1. DM-2: archivo, reactivación y partido aplazado. Entidades con historia conservadas. |

D10 y los rechazos de borrado desde el panel se acreditan con los recorridos
manuales 5b y 7.

**`app-http`: GO.** D02, D04 y D06: 401 sin sesión, 409 con mensaje de dominio
sobre entidades con historia, 201 al crear las vacías y 204 al borrarlas. D02
inexistente: 404. Los rechazos no alteraron ninguna de las 66 tablas
comprobadas y los borrados se limitaron a las entidades vacías del guion.

**`app-compare`: GO.** Definiciones y triggers de inmutabilidad conformes.
Filas históricas y esquema de las 67 tablas iguales a la referencia 3. Ninguna
fila nueva depende de entidades históricas (111 relaciones). Cuentas y
temporadas nuevas identificadas como sintéticas. Desarrollo intacto. Entre las
filas nuevas:

| Registro | Filas |
| --- | --- |
| Retiradas de Liga / partidos resueltos por ellas | 2 / 5 |
| Resoluciones de incidencias | 2 |
| Renuncias / retiradas / resoluciones de Copa | 1 / 1 / 1 |
| Fuentes de cuadros de Copa | 4 |
| Fuentes oficiales / participantes de Copa | 2 / 8 |
| Eventos de archivo y reactivación | 2 |
| Resultados oficiales | 5 |
| Revisiones de resultados | 25 |

**Límite.** Los mensajes de rechazo corregidos se acreditan en sintético: en la
copia real, los resultados oficiales vigentes se anteponen con su propio mensaje.

## G0.5c — Cierre

**GO: G0.5c completado el 2026-12-24. Aceptación funcional local de nivel 2
acreditada.**

| Bloque | Resultado |
| --- | --- |
| [G0.5c.1](#g05c1--recuperación-verificada-del-backup-de-producción) | Backup de producción recuperado y verificado. |
| [G0.5c.2](#g05c2--restauración-real-y-validación-del-estado-inicial) | Copia restaurada, neutralizada y validada. |
| [G0.5c.3](#g05c3--migración-real-en-el-entorno-aislado) | Diez migraciones aplicadas con el histórico intacto. |
| [G0.5c.4](#comprobación-definitiva) | Convivencia con el histórico, recorridos v2 y guardas E6 acreditados. |

**Alcance.** El resultado vale para este entorno local y su snapshot. No se
extrapola a staging ni a producción.

### Condiciones de E6

**Acreditado en el nivel 2:** D01, D03, D05 y D07–D10 desde Blade; D02, D04 y
D06 por la API; convivencia con el histórico v1 y archivo DM-2. Las carreras y
los fallos inyectados pertenecen al nivel 1 y ya estaban acreditados.

**Pendiente. E6 integrada sigue NOT_VALIDATED:**

- nivel 3, staging: procedimiento remoto de migraciones, permisos, recorridos y
  rollback operativo, con datos sintéticos persistentes desde la
  [revisión del criterio](07-decisions.md#g05d--procedimiento-remoto-y-datos-de-staging).
  **Acreditado después** en [G0.5e](#g05e--migración-y-aceptación-en-staging);
- nivel 4, producción: reconfirmación de E1, integración autorizada y
  despliegue controlado. **Acreditado después** en
  [G0.5f](#g05f--despliegue-y-cierre-en-producción).

Las decisiones de producto DE-1, DR-1, DE-2, DM-1 y DM-3 siguen pendientes.
[Estado por operación](39-competitive-history-deletion-guards.md#estado-por-operación).

## G0.5d.2 — Procedimiento de migración remota

**GO local el 2026-12-24, solo con datos sintéticos.** No se ha accedido a
staging ni a producción. El [runbook](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate)
describe el uso.

### Pruebas focalizadas

MariaDB 11.4.10 desechable y límite oficial de 256 MB:

| Selección | Resultado |
| --- | --- |
| `*MigrationTest`, guardas de conexión, ventana, comando y `ProductionReadinessTest` | **285 pruebas, 2.057 aserciones PASS** |
| `test-acceptance-db.py escenario`, tras adaptar el generador | **49 comprobaciones PASS** |
| Ensayo de redespliegue con las imágenes de producción anterior y nueva | **25 comprobaciones PASS** |

`WithdrawalMigrationCommandTest` parte de una base propia con las 54
migraciones de staging y producción. Acredita:

- `--check` no escribe, y el recorrido completo registra diez migraciones en un
  lote, con el histórico idéntico y el mantenimiento activo;
- 14 condiciones incumplidas detienen el proceso antes del primer DDL;
- la copia de la terminal coincide línea a línea con los journals;
- la confirmación exige una terminal y la frase exacta, y el estado se vuelve a
  comprobar después de escribirla.

### Estados parciales e interrupciones

| Situación | Resultado observado |
| --- | --- |
| `migrate --force` fuera del procedimiento | **Aplica `2026_11_08` y se detiene en `2026_11_14`.** Quedan dos tablas nuevas y nueve migraciones pendientes. |
| Fallo de la tercera migración | Dos registradas, estado `stopped`. `--check` y `--resume` se bloquean. |
| SIGKILL, SIGHUP o SIGINT con un `CREATE` en espera | El proceso termina, pero **MariaDB completa el `CREATE` después**. La tabla queda sin registrar y se detecta. |
| SIGKILL o SIGHUP con la terminal detenida | El proceso se para al llenarse la terminal. Después de interrumpirlo, el journal sin resolver bloquea. |
| Pérdida del contenedor y de sus journals | Decide el esquema: bloquea si hay algún objeto sin registrar. |

### Redespliegue en mantenimiento

Con la imagen de `2d18293` y la del árbol de trabajo:

- antes de detener PHP-FPM, las rutas responden 503 y `/up` 200;
- con PHP-FPM detenido, todo responde 502, incluido `/up`. Ese 502 no acredita el
  mantenimiento;
- la imagen nueva supera el healthcheck cerrada, no migra al arrancar y sigue
  cerrada tras migrar y tras reiniciarse;
- los cuatro resultados oficiales v1 creados con el código anterior conservan
  digests, filas y rankings con el código nuevo;
- el generador rechaza producción, otros destinos y las acciones solo locales.

El guion de este ensayo fue desechable y no se conserva en el repositorio.

### Límites

- No reproduce la consola de Railway: si al cortarla el proceso recibe una señal
  o continúa, se comprobará en staging.
- MariaDB 11.4.12, permisos, backup y metadata locks se completan en
  [G0.5d.3](#g05d3--compatibilidad-del-procedimiento-remoto).
- La regresión integral y el candidato se completan en [G0.5d.4](#g05d4--validación-definitiva-y-candidato).

## G0.5d.3 — Compatibilidad del procedimiento remoto

**GO local el 2026-12-24, solo con datos sintéticos.** No se ha accedido a
Railway. E6 integrada sigue **NOT_VALIDATED**.

### Configuración remota comunicada

Son datos **comunicados por Roberto** a partir de sus consultas de solo lectura.
Este bloque no los ha comprobado en remoto.

| Aspecto | Staging | Producción |
| --- | --- | --- |
| Servidor | `11.4.12-MariaDB-ubu2404` | Igual |
| Migraciones | 54, hasta `2026_11_05_000000`; lote 15 | Las mismas; lote 12 |
| Log binario y `log_bin_trust_function_creators` | 0 y 0 | 0 y 0 |
| Cuenta de Laravel | `USAGE` global y `ALL PRIVILEGES` sobre su base; sin roles | Igual |
| Mantenimiento | Driver `file`, no persistente | Driver `cache` con almacén `database` |

La cuenta de backup de producción tiene `SELECT`, `SHOW VIEW`,
`SHOW CREATE ROUTINE`, `EVENT` y `TRIGGER` sobre la base. **No necesita permisos
adicionales por los triggers.**

### Pruebas focalizadas

Con el límite oficial de 256 MB. `GALOTXAS_TEST_DB_PATCH=11.4.12` selecciona el
parche exacto del arnés; la versión efectiva se lee del servidor.

| Selección | 11.4.12 | 11.4.10 |
| --- | --- | --- |
| `MigrationTest`, `WithdrawalMigrationCommandTest`, `RemoteMigrationWindowTest`, `ConnectionGateTest` y `ProductionReadinessTest` | **330 pruebas, 2.484 aserciones PASS** | **330 pruebas, 2.484 aserciones PASS** |

El DDL resultante de las 18 tablas y los 22 triggers coincide en ambos parches
con las huellas revisadas. Por eso el comando admite ahora 11.4.12.

### Metadata locks de c2b

El `CREATE` real, frente a cada una de las cinco tablas padre. Los tiempos son
los extremos de las dos ejecuciones.

| Bloqueo mantenido | Resultado | Duración |
| --- | --- | --- |
| Transacción con lectura | Se crea sin esperar | 2 ms |
| Transacción con escritura | Se crea sin esperar | 2–3 ms |
| `LOCK TABLES … WRITE` | Se crea sin esperar | 2 ms |
| `FLUSH TABLES WITH READ LOCK` | Espera el bloqueo de backup y se rechaza con 1205 | 5,0–6,4 s |

En los rechazos hay un único `CREATE`, no queda tabla, el journal termina en
`execution_failed` y otra ejecución se detiene sin emitir DDL. Mientras espera,
otro cliente puede leer la tabla padre. El histórico no cambia en ningún caso.

### Ensayo con permisos, backup y restauración

Imágenes de producción anterior (`2d18293`) y nueva, MariaDB 11.4.12, cuentas
con los permisos comunicados y el `backup.sh` real, con Restic y rclone
sustituidos. **37 comprobaciones PASS.**

| Punto | Resultado |
| --- | --- |
| Sin `PROCESS` | El comando se bloquea y declara **no concluyente** la ausencia de sesiones. |
| Con `PROCESS` temporal | Detecta la sesión de otra cuenta sin mostrar su consulta. |
| Tras revocarlo | Postflight conforme, recorrido v2 completo de 49 pasos y triggers activos. |
| Triggers | Los 22 pertenecen a la cuenta migradora y rechazan con su propio error 1644. |
| Backup | Los 22 triggers salen en el dump con su `DEFINER`. |
| Restauración en otra instancia | Esquema, restricciones y triggers iguales. Un segundo dump es **idéntico byte a byte**. |
| Lectores nuevos sobre datos v1 | 38 lecturas correctas. La única diferencia es el campo nuevo `archived_at`. |

`CHECKSUM TABLE` no sirve para comparar: cambia al reconstruir una tabla con
el mismo contenido.

**Requisitos del propietario al restaurar**

| Situación | Efecto |
| --- | --- |
| Importa la cuenta propietaria | Correcto, sin privilegios globales. |
| Importa otra cuenta sin `SET USER` | Falla con 1227 y deja la base a medias. |
| Importa root sin que exista el propietario | Importa, pero las escrituras protegidas fallan con 1449. |
| El propietario no tiene `TRIGGER` | Las escrituras protegidas fallan con 1142. |
| Se importa el dump previo encima de la base migrada | **No retira las tablas ni los triggers nuevos.** El comando lo detecta. |

### Reanudación

Diez estados ambiguos rechazan `--resume`: histórico cambiado, otra referencia,
journal truncado o vacío, tabla registrada ausente o alterada, restricción
ausente, fila en una tabla nueva, tabla sin registrar y migración registrada sin
sus tablas. Un tramo inicial exacto continúa contra la referencia original. Una
interrupción anterior al primer DDL no deja nada y permite empezar de nuevo.

### Código anterior sobre el esquema migrado

Con las tablas nuevas vacías, `2d18293` responde igual en 38 lecturas, conserva
digests v1 y rankings, y supera `deploy:check`.

**También puede escribir, y ese es el riesgo:** las ligas que crea no tienen
procedencia instrumentada, y el código nuevo ya no puede acreditarlas. No se
ha ensayado sobre una base con evidencia v2.

### Límites

- El guion del ensayo fue desechable y no se conserva en el repositorio.
- Restic, Drive y la copia de media no forman parte del ensayo.
- La continuidad del comando al desconectarse la consola de Railway sigue
  pendiente de staging.
- La regresión integral y el candidato se completan en [G0.5d.4](#g05d4--validación-definitiva-y-candidato).

## G0.5d.4 — Validación definitiva y candidato

**GO técnico local el 2026-12-24.** Cierra G0.5d. Checkpoint
`feature/withdrawals@f9eda63d3bff435554fe96ad6144f389219f4206`, con el árbol limpio
al iniciar las pruebas. Además de documentación, este bloque solo cambia una
aserción de prueba. La aplicación es la de `f9eda63`. E6 integrada sigue
**NOT_VALIDATED**.

### Revisión diferencial desde `4d6f048`

Sin defectos funcionales. Se han revisado el código, las pruebas y la documentación
de doce commits.

| Punto | Comprobación |
| --- | --- |
| Diez migraciones | `backend/database` y el SQL que ejecutan no han cambiado. |
| Guardas de c2 y c2b | Los destinos locales son los mismos. Un destino remoto solo se admite dentro del proceso de `withdrawals:migrate`, con coincidencia exacta y sin variable que lo abra. |
| Journal | El único cambio copia cada línea a la terminal después de sincronizarla. Un fallo de la terminal no altera el DDL. |
| Reanudación | Exige la referencia original, la compara con el histórico y con los journals presentes, y nunca la sustituye. |
| Regularización retroactiva | No hay ninguna vía. El comando no escribe datos competitivos y el generador rechaza producción. |
| Correcciones de G0.5c | Cambian mensajes, un botón y la presentación del campeón de Copa v2. Las reglas y los efectos son los mismos. |
| 11.4.10 y 11.4.12 | Mismas huellas de esquema en ambos parches ([G0.5d.3](#g05d3--compatibilidad-del-procedimiento-remoto)). |

### Backend

Runner oficial, MariaDB `11.4.12-MariaDB-ubu2404` leída del servidor en cada
partición y límite de 256 MB. Mismo método de
[G0.5b](#g05b-final--regresión-integral-definitiva), con dos clases nuevas:
`RemoteMigrationWindowTest` y `WithdrawalMigrationCommandTest`. `Feature` se divide
en los primeros 115 archivos y los 115 restantes, en orden `LC_ALL=C`.

| Partición | Clases | Pruebas | Aserciones | Pico (MiB) | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Unit | 31 | 745 | 3.253 | 107,10 | 14,94 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 115 | 2.373 | 64.840 | 194,60 | 526,50 | `result=0 cleanup=0 gate=0` |
| Feature 2 | 115 | 2.431 | 42.481 | 160,97 | 587,66 | `result=0 cleanup=0 gate=0` |
| **Total** | **261** | **5.549** | **110.574** | — | — | **PASS** |

La unión contiene exactamente los 261 archivos `*Test.php`, sin omisiones
ni duplicidades, y cada caso descubierto figura una vez como aprobado.

**Una partición se repitió.** En la primera ejecución, `Feature 1` terminó con 12
fallos de 2.373, todos en `CompetitiveParticipantDeletionTest`. `5dd886d` había
cambiado el texto del rechazo a «La composición está cerrada…», aceptado en G0.5c.4,
y la prueba solo admitía los anteriores. La clase no estaba en la selección
focalizada de entonces. Se añadió el texto exacto a la aserción; la baja se
rechaza y el histórico queda intacto en los doce casos. La tabla recoge la
repetición completa. `Unit` y `Feature 2` no cargan ese archivo y no se
repitieron. El primer intento se conserva en `attempt-1/`.

- **Vectores.** Los diez coinciden byte a byte antes y después, con G0.5b y con
  `12f7937`. Su reconstrucción se verifica dentro de las particiones.
- **W2/P-2.** Las cuatro clases originales aprueban 147 casos. La matriz física
  acredita 322 esperas InnoDB y 644 procesos cerrados sin transacción;
  4 siguieron la excepción C-L1.
- **HIGH-1.** Contenedores, redes, volúmenes y estado de desarrollo idénticos antes
  y después, cero transacciones abiertas y cero recursos de prueba residuales.

### Frontend

| Ejecución | Resultado |
| --- | --- |
| Vitest completa | **99 archivos, 850 pruebas PASS** |
| ESLint | **PASS**, sin hallazgos |
| Build de producción | **PASS**, con las comprobaciones de legales y SEO |

**Playwright no se ha repetido.** Los dos recorridos afectados, `cup` y
`league-withdrawal`, pasaron con las correcciones de `5dd886d`, y ni el frontend ni
los servicios, controladores y vistas del backend han cambiado desde entonces.

### Estilo y sintaxis

`php -l` es correcto en todo el PHP modificado desde `4d6f048`. Pint completo señala
**38 archivos, los mismos y por las mismas reglas que en `4d6f048`**: la rama no añade
ninguno. Es deuda de formato anterior, no bloqueante, y no se corrige aquí para no
cambiar el candidato.

### Comandos del runbook

Ejecutados en contenedores desechables, con las imágenes de `2d18293` y del
candidato, y desde una consola interactiva: preparación de staging, guiones pegados
con su SHA-256, histórico v1, cierre, anulación, dump y restauración, migración,
postflight, reapertura y escenario v2. Todos **PASS**. La protección del snapshot
frente a la retención se probó con un repositorio Restic local.

**Hallazgo:** sin cambiar su etiqueta, el siguiente backup del mismo día UTC elimina
la copia previa. Cambiarla la protege, pero modifica el ID del snapshot. No es un
defecto del job; el runbook lo incorpora.

### Riesgos no comprobados en Railway

Lista al cerrar G0.5d.4. [G0.5e](#riesgos-de-g05d4-tras-staging) recoge qué se resolvió.

- Qué hace el proceso al cortarse la consola.
- Si el proxy muestra algo distinto de 502 o 503 al cambiar de contenedor.
- La cuenta administrativa con capacidad de conceder `PROCESS`.
- El acceso TCP a la base de staging para tomar el dump.
- Si `backend-staging` despliega `develop` automáticamente.
- La web anterior sobre datos v2.

La evidencia privada se conserva en `tmp/g05d4-final/`.

## G0.5e — Migración y aceptación en staging

**GO de nivel 3 el 2026-12-25.** La ventana se ejecutó el 2026-12-24 y la aceptación
funcional terminó el 25. **E6 integrada sigue NOT_VALIDATED**: falta producción.

**Origen de los datos.** Roberto ejecutó la ventana y los recorridos y comunicó los
resultados. Este registro los documenta sin haber accedido a staging ni leído las
evidencias privadas. En el repositorio se han comprobado los commits, los árboles y
la relación entre ramas.

### Candidato desplegado

| Elemento | Identidad |
| --- | --- |
| Candidato validado | `14a0926a81b7529c18c3381562a848769656911a` |
| Merge en `develop`, desplegado en staging | `af744ce43a9b1f4ad1027bfb0c1a45a2f4b006d4` |

Los dos commits tienen el mismo contenido y los cuatro
[árboles acreditados](27-production-readiness-and-deployment-runbook.md#identidad-del-candidato).
`backend-staging` en Railway y staging en Vercel desplegaron correctamente.

Al fusionar, `develop` local tenía 34 commits sin publicar. Todos eran antecesores
del candidato: no hubo divergencia, `reset` ni pérdida de commits.

### Ventana del 2026-12-24

| Fase | Resultado |
| --- | --- |
| Entorno | MariaDB `11.4.12-MariaDB-ubu2404` y PHP 8.2.37. |
| Mantenimiento | Driver `cache` con store `database`. Sobrevive a un redespliegue. |
| Histórico v1 sintético | Creado antes de migrar: temporada 4, categorías 17 y 18. |
| Estado previo | 54 migraciones; cuatro resultados oficiales y tres reabiertos. |
| Copia previa | Dump SQL con las escrituras congeladas, transferido por Railway SSH sin publicar un proxy TCP. |
| Restauración | Correcta en una instancia Docker aislada con MariaDB 11.4.12: 54 migraciones y los mismos recuentos oficiales. |
| Migración | `withdrawals:migrate` autorizado y completo: diez migraciones en el batch 16, 64 en total. |
| Esquema | 18 tablas nuevas, vacías al terminar, y 22 triggers de un único propietario: la cuenta de la aplicación. |
| Histórico | 46 tablas conservadas, según el migrador. |
| Permisos | `PROCESS` concedido a `galotxas_app@%` y revocado al terminar. `TRIGGER` conservado. |
| Comprobaciones | Preflight, postflight, comprobación independiente y `deploy:check` correctos. |
| Sondas | Previa y posterior conformes, con los ocho rankings históricos conservados. |
| Reapertura | HTTP 200. |

**Límites de esta evidencia:**

- **Consola.** En el primer ensayo de desconexión, el proceso terminó sin completar
  las 60 iteraciones: **no se acredita que sobreviva a un corte**. Roberto decidió no
  hacer el segundo ensayo. No está ejecutado ni superado.
- **Cierre.** Antes del merge, las respuestas pasaron de 502 a 503. **La causa no se
  determinó.**
- **Vigilancia.** El muestreo no registró ningún 200 en las rutas protegidas. Eso no
  garantiza que no hubiera una apertura entre dos muestras.

### Aceptación funcional del 2026-12-25

**Recorridos manuales de Roberto, confirmados por escrito.** Escenario sintético
`[G05E-1]`:

| Entidad | Identificadores |
| --- | --- |
| Temporadas | 5; vacía, 6 |
| Campeonatos | Individual, 9; Dobles, 10; Archivo, 11; Vacío, 12 |
| Categorías | Individual, 19; Dobles, 20; Para archivar, 21; Hermana, 22; Vacía, 23 |

| Área | Resultado confirmado |
| --- | --- |
| Composición y calendario | Alta tardía rechazada con el texto de composición cerrada. Regeneración de Liga con historia rechazada. |
| Incidencias | Reprogramación y reporte resueltos. |
| Retirada individual | Conserva el 10–6. Los cuatro partidos no disputados quedan sin tanteos ficticios. |
| Retirada de pareja | Pareja completa retirada, con el 12–6 conservado. |
| Concurrencia visible | Previsualización obsoleta rechazada y nueva previsualización aceptada. |
| Liga oficial | Individual: versión 1, con evidencia de esquema v2. Dobles: versión 1 reabierta y versión 2 oficial. |
| Generación de Copa | Rechazada sin Liga oficial y con menos de cuatro participantes. |
| Renuncia y cuadros | La primera clasificada renuncia antes del primer cuadro. Tres generaciones, con renuncias (1, 1, 1): el recorrido previsto, sin la secuencia correctiva de cuatro. |
| Copa con historia | Regeneración y eliminación rechazadas. Finales intactas, regeneradas; con historia, rechazadas. |
| Retirada de Copa | En el partido por el tercer y cuarto puesto, sin marcador ficticio. |
| Copa oficial | Versión 1 reabierta y versión 2 oficial. |
| Archivo DM-2 | Archivo y reactivación, con el partido aplazado conservado. Regeneración selectiva de «Hermana». |
| Borrados | Entidades con historia rechazadas; vacías, aceptadas. |
| Lectura | Rankings, Mi Panel, presentación pública e histórico anterior correctos. |
| Smoke | Áreas públicas y administrativas. |

**Comprobaciones automatizadas en staging**, con `acceptance-scenario.php`:

| Acción | Resultado |
| --- | --- |
| `deletions` | **9/9 PASS.** D02, D04 y D06 responden 401, 409 y 204 según cada supuesto. |
| `evidence` | **18/18 PASS.** Los ocho rankings históricos de categoría y campeonato coinciden con la sonda previa. |

**D01–D10 y DM-2 quedan acreditados en el nivel 3.**

**Observación descartada.** Se comunicó que el destacado del campeón seguía visible al
reabrir la Copa. Roberto aclaró que miraba otra categoría y confirmó que funciona
bien. No es un defecto pendiente, y no hizo falta otro escenario ni una tercera
versión.

### Riesgos de G0.5d.4 tras staging

| Riesgo | Estado |
| --- | --- |
| Corte de la consola | Continuidad **no acreditada**. En producción se supone que el corte detiene el proceso. |
| Respuestas al cambiar de contenedor | Sin ningún 200 en el muestreo. Queda sin explicar el paso de 502 a 503. |
| Cuenta que concede `PROCESS` | Resuelto en staging y, después, en producción. |
| Acceso TCP para el dump | No hizo falta: se usó Railway SSH. |
| Despliegue de `develop` | Desplegado correctamente tras el merge. |
| Web anterior sobre datos v2 | Sin ensayar. Se corrige hacia delante. |

### Evidencias privadas

En `~/galotxas-ventanas/staging/`, fuera de Git y con permisos `0400`. Roberto
verificó todos los archivos al terminar.

| Evidencia | SHA-256 |
| --- | --- |
| `previo.sql` | `cd0e481dfca1670bd2c8fd08bcef75b7ccaa832246a79d9926fb58f41d3c01ce` |
| `previo.sql.gz` | `b9c4d19df4119ddce20262fff476c4ab732e17d23162294ed1ea47813111ce06` |
| `sonda-antes.json` | `a58882dea2c7e329df7d333b03692b39a2457f13cdb1c9944c3d25964c708968` |
| `sonda-despues.json` | `6d6f5b200a4557f25f8c4696f9124d0b64b4f05e3a04f952c8bef67c127e868f` |

Referencia histórica del migrador, que es una huella y no la de un archivo:
`995f84e024c63f64ee5a140e174d5192cdb4639979ad208e235bafaf39e47547`.

También se conservan `ventana.log`, `vigilancia.log`, `journal.txt` (114 líneas),
`referencia-historica.sha256` y `SHA256SUMS`.

### Pendiente

- **G0.5f, producción**, pendiente al cerrar este bloque. [Secuencia](27-production-readiness-and-deployment-runbook.md#producción).
- Dos [mejoras de administración](06-roadmap.md#mejoras-de-administración-detectadas-en-staging), no bloqueantes.
- DE-1, DR-1, DE-2, DM-1 y DM-3 siguen sin decidir.

## G0.5f — Estabilidad del ranking de campeonato

**Resuelta el 2026-12-25.** Corregida en `b6d74a0` y desplegada en producción, donde la
sonda [recuperó la huella original](#g05f--despliegue-y-cierre-en-producción).

### Diagnóstico comunicado por Roberto

Consultas de solo lectura ejecutadas por Roberto en producción, con el mantenimiento
activo. Este bloque no ha accedido a producción ni ha usado datos reales.

**Estado tras migrar**, con `f1ba9faaee8c4399c4782a94437f7e4dcec92c6e` desplegado: 64
migraciones, 18 tablas nuevas vacías, 22 triggers conformes, 46 tablas históricas
intactas y nueve resultados oficiales de Liga y nueve de Copa íntegros. Los nueve
rankings de categoría conservan su huella. La copia previa está protegida y su
restauración, verificada.

**Diferencia:** solo la huella del ranking del campeonato.

| Momento | Huella |
| --- | --- |
| Antes | `8f1a5a9370216e923d9251744d4e5f746191fa103020fe26366c5cb6cb454e63` |
| Después | `d420fb1bf7fd88baa3d2678ef4123b0b465a7739bff338204c0f0d1d7e578a95` |

| Comparación | Resultado |
| --- | --- |
| Participantes y partidos | 78 y 347, idénticos |
| Posiciones distintas | 3 |
| Estadísticas enteras distintas | 0 |
| Diferencia decimal máxima | `7.105427357601002e-15`; ninguna supera `1e-9` |
| Consulta anterior | Reproduce la huella original |
| Consulta actual ordenada por `game_matches.id` | Reproduce la secuencia original de los 347 partidos |

**Causa.** `BuildChampionshipRankingService` suma puntos ponderados en coma flotante y
no pedía ningún orden. Los filtros de elegibilidad por retirada cambiaron el orden en
que MariaDB devuelve los partidos. Sumar en otro orden cambia los últimos decimales, y
el primer criterio del desempate los compara de forma exacta.

### Corrección

La consulta pide ahora `ORDER BY game_matches.id`. No cambian los filtros de retirada,
la puntuación, los comparadores, otros rankings ni el esquema.

### Pruebas

Datos sintéticos, runner oficial y MariaDB 11.4.12.

La prueba nueva de `RankingServicesTest` da a dos participantes las mismas victorias,
intercaladas entre dos categorías y en orden inverso. Comprueba el orden de lectura,
los puntos exactos, las posiciones y que la consulta pida el orden.

| Ejecución | Resultado |
| --- | --- |
| Prueba nueva **sin** la corrección, en 11.4.10 | **Falla**, como se esperaba: MariaDB agrupa por ronda y lee 1, 2, 5, 6, 3, 4 |
| Rankings, visibilidad e identidad pública y recorrido integrado de retirada | **62 pruebas, 1.069 aserciones PASS** |
| Retiradas de Liga y Copa, writers, oficialización y archivo | **211 pruebas, 1.844 aserciones PASS** |

No se ha repetido la regresión integral ni las carreras: la corrección solo afecta a
una lectura.

### Límites

- Los rankings de temporada e histórico también suman decimales sin un orden
  explícito. Su código no ha cambiado en esta release y la sonda no los cubre. Se
  tratan en la [mejora futura](06-roadmap.md#precisión-fija-en-puntuaciones-ponderadas).

## G0.5f — Despliegue y cierre en producción

**GO de nivel 4 el 2026-12-25.** Producción está migrada, reabierta y operativa. Con
este nivel se completan los cuatro y **E6 integrada pasa a VALIDATED**.

**Origen de los datos.** Roberto ejecutó la ventana, revisó producción y comunicó los
resultados. Este registro no ha accedido a servicios remotos. En local se han
comprobado los commits, los árboles y las huellas indicadas en
[evidencias](#evidencias-de-producción).

### Identidad

| Elemento | Valor |
| --- | --- |
| Commit definitivo en producción | `731315b09c99e36adca87fb359afb60c549003e9` |
| Primer despliegue de la ventana | `f1ba9faaee8c4399c4782a94437f7e4dcec92c6e` |
| Corrección del ranking | `b6d74a0c66550a01306eadd551b9eeb64ac5d3f0` |
| Árbol de `backend` | `cc09cb9952bc369be6d7373603f9f3955ff04478` |

`frontend`, `knowledge` y `legal` conservan los
[árboles acreditados](27-production-readiness-and-deployment-runbook.md#identidad-del-candidato).

**Staging, acreditado de nuevo** con la corrección: `deploy:check` GO y `evidence`
18/18, incluidos los ocho rankings históricos. **No se repitió la aceptación manual
completa.**

### Ventana

| Fase | Resultado |
| --- | --- |
| E1 | Reconfirmada: nueve categorías, 347 partidos, ninguno abierto, nueve Ligas y nueve Copas oficiales. |
| Copia previa | Protegida de la retención y restaurada en una instancia aislada y desechable. |
| Migración | 64 migraciones, 18 tablas nuevas inicialmente vacías y 22 triggers. |
| Histórico | 46 tablas intactas. |
| Permisos | `PROCESS` revocado. |
| Incidencia | Tres posiciones del ranking de campeonato alteradas por el orden de acumulación, sin diferencias materiales en las estadísticas. [Corregida](#g05f--estabilidad-del-ranking-de-campeonato) con un orden explícito por ID. |
| Sonda definitiva | 18 resultados oficiales y diez rankings idénticos a los previos. El campeonato recupera `8f1a5a9370216e923d9251744d4e5f746191fa103020fe26366c5cb6cb454e63`. |
| Cierre | Ninguna apertura indebida detectada antes de la reapertura autorizada. |
| Reapertura | Primer HTTP 200 a las 07:56:02 UTC (08:56:02 CET). Cuatro HTTP 200 y mantenimiento desactivado. |
| Revisión funcional | Roberto confirma el funcionamiento correcto. |

El monitor siguió activo un momento después de levantar el mantenimiento: sus avisos
posteriores a la reapertura no son incidentes. Como en staging, el muestreo no
garantiza que no hubiera una apertura entre dos muestras.

En producción **no se ejecutaron escenarios sintéticos ni operaciones destructivas**.

### Alcance de E6 VALIDATED

| Nivel | Qué acredita |
| --- | --- |
| 1. Pruebas automatizadas | Servicios, HTTP, rollback y carreras, con datos sintéticos. |
| 2. Copia real aislada | D01–D10 y DM-2 sobre relaciones reales de producción. |
| 3. Staging | **Pruebas destructivas**: D01–D10 y DM-2, con datos sintéticos. |
| 4. Producción | Despliegue, migración, conservación del histórico y **smoke de lectura**. |

**VALIDATED no significa** que se haya probado un borrado, una regeneración o una
retirada en producción. Tampoco resuelve DE-1, DR-1, DE-2, DM-1 ni DM-3. Los casos de
DE-1, DR-1 y DE-2 conservan el rechazo provisional vigente.

### Evidencias de producción

En `~/galotxas-ventanas/production`, fuera de Git.

| Evidencia | Valor |
| --- | --- |
| Snapshot protegido | `4fba2bbb50a084454ec9c7c50862e1290707f6c3011b84ceca266c3892f4b8c4` |
| SHA-256 del dump | `b3607735e0bdac353b46f3f5de137dfa40a9fed5673db8435b44412b35919cb4` |
| Referencia histórica del migrador | `825d859992494d8183c56aad1b807948d02874f02411027b7802db6c44c8814f` |
| SHA-256 de `sonda-antes.json` | `0d8902647cee15d1f16f4352a6abbac238491d01304fb08bda64a8de593464b4` |
| SHA-256 de `sonda-despues.json` | `781beeafb2529915d8749945a7ae6cd69e39e4e535d15df905c6effa9bfeaaa4` |

Comprobado en local, sin mostrar contenido: las dos sondas tienen esas huellas y los
otros tres valores figuran en sus archivos.

**Preservación, pendiente de acreditar.** Al cerrar este registro la carpeta no
contiene un manifiesto final `SHA256SUMS` y los archivos no están en `0400`.

### Límites

- La sonda **no cubre** los rankings de temporada e histórico, que tampoco tienen un
  orden de acumulación explícito.
- El resto de limitaciones y decisiones está en los
  [pendientes tras G0.5f](06-roadmap.md#pendientes-tras-g05f).

---

## R1 — Validación directa de resultados

Ejecutado el 2026-12-26 en local, sobre `feature/direct-match-results@15543e0` con
los cambios de R1 sin commit. Decisión: [ADR-064](07-decisions.md#adr-064--validación-directa-de-resultados-y-discrepancia-explícita-r1).

### Regresión backend completa

Runner oficial, MariaDB `11.4.10-MariaDB-ubu2404` aislada y límite de 256 MB. `Feature`
se divide en cuatro bloques consecutivos en orden `LC_ALL=C`. Cada bloque pasa sus
archivos como argumentos:

```bash
bash backend/scripts/run-tests.sh --without-tty --fail-on-warning \
  --fail-on-empty-test-suite --fail-on-skipped --testsuite Unit
bash backend/scripts/run-tests.sh --without-tty --fail-on-warning \
  --fail-on-empty-test-suite --fail-on-skipped <archivos del bloque>
```

| Partición | Primer y último archivo | Clases | Pruebas | Aserciones | Duración (s) | Gate |
| --- | --- | ---: | ---: | ---: | ---: | --- |
| Unit | — | 31 | 745 | 3.253 | 15,19 | `result=0 cleanup=0 gate=0` |
| Feature 1 | `Admin/CategoryParticipantFlowsTest` – `BackfillOperationalEvidenceFoundationTest` | 63 | 1.209 | 44.379 | 366,42 | `result=0 cleanup=0 gate=0` |
| Feature 2 | `BackfillReconciliationCoordinatorTest` – `ContactRequestOperationTest` | 53 | 1.173 | 20.530 | 167,64 | `result=0 cleanup=0 gate=0` |
| Feature 3 | `CreateAdministratorCommandTest` – `LeagueProvenanceOperationalTest` | 57 | 1.164 | 28.350 | 427,57 | `result=0 cleanup=0 gate=0` |
| Feature 4 | `LeagueProvenancePersistenceTest` – `WithdrawalMigrationCommandTest` | 58 | 1.317 | 14.849 | 182,13 | `result=0 cleanup=0 gate=0` |
| **Total** | | **262** | **5.608** | **111.361** | — | **PASS** |

La unión contiene exactamente los 262 archivos `*Test.php`, sin omisiones ni
duplicidades. Los vectores de `tests/Fixtures` no cambian.

### Escenarios

- **`DirectMatchResultTest`** (nueva, 44 casos): validación desde ambos lados en
  individuales y dobles, confirmación obligatoria, privacidad, discrepancia y sus tres
  resoluciones, rankings, orígenes no discutibles, edición de calendario, protecciones
  (oficial, archivo, retirada y fases posteriores sin sorteo acreditado), pendientes
  antiguos con y sin diario, casos reservados a la organización, fallo del diario y
  falsificaciones de la revisión.
- **Concurrencia:** dos primeros resultados simultáneos, miembros de una misma pareja al
  validar y al discrepar, y emisión oficial de Liga y Copa frente a un resultado directo.
- **Evidencia v2:** Liga y Copa oficializadas con validación directa y con discrepancia
  resuelta. En Liga se rechazan además versiones falsificadas.
- **Compatibilidad histórica:** `Tests\Support\LegacyResultFlow` reproduce el reporte
  pendiente que persistía el código anterior, porque ya no hay ruta que lo cree. La
  respuesta del rival usa siempre el servicio real.

**Expectativa cambiada.** Confirmar un reporte de un partido que la organización devolvió a
`scheduled` antes se aceptaba. Ahora se rechaza, y la prueba de carrera con el cierre de
incidencias lo refleja.

### Cierre de criterios de aceptación

Añadido el 2026-12-26 tras la revisión de R1. Solo pruebas y documentación: el código
funcional es el mismo de la regresión completa, que no se repite. Las dos pruebas están
en `CupOfficialResultV2Test`:

- **Copa v2 emitida y verificada con discrepancias resueltas.** Una semifinal y la final se
  validan directamente, se impugnan y se resuelven. En la semifinal gana la versión del
  rival, que pasa a la final. La discrepancia abierta en la final impide emitir. Después se
  oficializa y se verifica la versión: tanteos, cadenas de tres revisiones, reportes en
  `conflict`, administrador validador y campeón.
- **Tercer puesto en Copa v1 y v2.** Con Copa v1 oficial se admite la discrepancia en el
  tercer puesto y las filas oficiales no cambian; la final sigue protegida. Con Copa v2
  oficial no se ofrece, responde `409` y no escribe nada. Tras reabrir vuelve a admitirse.

```bash
bash backend/scripts/run-tests.sh --without-tty --fail-on-warning \
  --fail-on-empty-test-suite --fail-on-skipped \
  --filter='CupOfficialResultV2Test|OfficialResultMutationGuardTest|DirectMatchResultTest|CupOfficialSourceV2Test'
```

Resultado: **111 pruebas y 1.201 aserciones PASS**, 24,97 s,
`result=0 cleanup=0 gate=0`. `git diff --check` sin incidencias.

### Límites

- No se han ejecutado Vitest ni Playwright, porque R1 no toca el frontend. El recorrido de
  resultados de `e2e/mvp-smoke.spec.js` sigue el flujo de dos pasos y **debe fallar contra
  este backend** hasta que R2 lo adapte.
- Sin acceso a staging ni a producción, y sin pruebas sobre la base de desarrollo.

---

## R2 — Frontend de la validación directa

Ejecutado el 2026-12-26 en local, sobre `feature/direct-match-results@80f3ebf` con los
cambios de R2 sin commit. Contrato: [API](03-api-contract.md). El backend no cambia.

| Comprobación | Resultado |
| --- | --- |
| `npm run test:run` | **875 pruebas PASS** en 100 archivos |
| `npm run lint` | PASS |
| `npm run build` | PASS |
| `npm run e2e -- league-withdrawal.spec.js mvp-smoke.spec.js` | **22 / 22 PASS** |
| `npm run e2e` (completo, 86 pruebas) | **83 PASS y 3 FAIL ajenos a R2**. No está en verde. |

**Los tres fallos** corresponden a specs obsoletos que ya constaban en J2 y que R2 no
modifica: `cms-navigation` (el menú abierto tapa «Crear bloque»), `profile-photo` (la
respuesta incluye `width` y `height`) y `sponsors` (espera PNG y recibe WebP).

**Aislamiento entre specs.** En la primera ejecución completa, `mvp-smoke` falló en su
primer paso y dejó 20 pruebas sin ejecutar: `league-withdrawal` mantenía público su
campeonato. Ahora lo oculta al terminar, como ya hacía `cup`. Ninguna aserción se rebaja.

### Escenarios

- **`MatchWorkflow.flow.test.jsx`** usa el hook y el servicio reales y simula solo HTTP:
  confirmación sin escritura, cancelación y Escape, envío único con `confirmed`,
  discrepancia sin él, lados sin opción, pendientes antiguos, contrato anterior a R1,
  `422`, `409`, falta de respuesta, recarga fallida y resultado resuelto.
- **`mvp-smoke.spec.js`** recorre en Chromium la validación directa con teclado y a 320 px,
  la consulta del rival, la discrepancia, la resolución en Blade y la clasificación en
  cada paso: el partido puntúa, deja de puntuar en revisión y vuelve con el tanteo resuelto.
- **`cup.spec.js`** usa el flujo nuevo en las semifinales de Copa v1.

### Límites

- La compatibilidad con el backend anterior y los pendientes antiguos se prueba simulando
  las respuestas HTTP, no contra un servidor con aquel código.
- jsdom no implementa la apertura modal de `<dialog>`: Vitest usa un sustituto de prueba y
  el foco y Escape reales se comprueban en Playwright.

---

## R3 — Aceptación funcional local

Realizada el 2026-12-26 sobre `feature/direct-match-results@66a3197`, en el entorno local de
desarrollo con datos sintéticos. **Resultado: satisfactoria**, con dos ajustes menores de UX.

### Pruebas manuales

Las realizó Roberto desde la interfaz, en una Liga individual de cuatro jugadores y seis
partidos creada con el generador ordinario:

- cancelación del envío;
- validación directa por el lado local y por el visitante;
- consulta del resultado por el rival, sin confirmación pendiente;
- discrepancia y estado `under_review`;
- resolución administrativa conservando el primer tanteo y aceptando el alternativo;
- actualización de las clasificaciones.

**Cubierto solo por pruebas automáticas:** resolución con un tercer tanteo, envíos
simultáneos, tanteos no válidos, recarga fallida, respuesta incierta, dobles, pendientes
antiguos y contrato anterior a R1. Los registros [R1](#r1--validación-directa-de-resultados) y
[R2](#r2--frontend-de-la-validación-directa) detallan su cobertura.

### Ajustes de UX

- **R3-UX-01.** «Comunicar discrepancia» usa un estilo secundario ámbar. No cambia ningún
  otro botón.
- **R3-UX-02.** Con el workflow actualizado se muestra un único aviso, el del estado del
  partido. El mensaje de la API queda para lo que ese estado no cubre: envíos pendientes con
  el backend anterior y recargas fallidas. No hay aviso verde mientras se envía una discrepancia.

### Pruebas automáticas de los ajustes

| Comprobación | Resultado |
| --- | --- |
| `npm run test:run` | **877 pruebas PASS** en 100 archivos |
| `npm run lint` y `npm run build` | PASS |
| `npm run e2e -- mvp-smoke.spec.js cup.spec.js` | **24 / 24 PASS** |

El contraste se midió en Chromium sobre la pantalla real. El frontend solo tiene tema oscuro:
con el sistema en claro o en oscuro los valores son idénticos.

| Estado del botón | Texto y fondo | Borde y entorno |
| --- | ---: | ---: |
| Normal y foco | 9,80:1 | 8,09:1 |
| Hover | 7,54:1 | 8,09:1 |
| Deshabilitado | 5,07:1 | 4,11:1 |

El foco conserva el contorno azul común. No se repite el E2E completo: sus tres fallos ajenos
constan en R2.

---

## R5 — Publicación y cierre

Validación directa de resultados desplegada en producción el 2026-12-26. ChatGPT verificó los
despliegues; este registro no repite suites ni añade pruebas.

| Hito | Commit |
| --- | --- |
| Candidato aceptado (R3) | `2826b8e` |
| Frontend compatible en staging, antes que el backend | `521252b` |
| Integración completa en `develop` | `e68d00d` |
| Producción | `9dcc672` |

| Servicio en producción | Estado | Despliegue |
| --- | --- | --- |
| Vercel | READY | `dpl_9sLt253xGyhoHdp8GA62iGEf7R83` |
| Railway | SUCCESS | `f0c1c75d-85ad-4708-a296-455f6185b180` |

- Ambos servicios desplegaron `9dcc672`, sin diferencias de archivos con `2826b8e`.
- Sin migraciones.
- En producción se publicó todo en un único merge. Vercel terminó antes que Railway, el orden
  compatible, pero ese orden no estaba garantizado.

**Límites.** Roberto comunica que el sistema funciona correctamente en staging. En producción
no se han generado datos sintéticos: READY y SUCCESS acreditan el despliegue, no el recorrido,
que se validará con los primeros resultados reales. Los [tres fallos E2E ajenos](#r2--frontend-de-la-validación-directa)
siguen como deuda técnica conocida.

### Auditoría global retrospectiva

**Dictamen: GO, sin defectos bloqueantes.** Realizada el 2026-12-26, **después del despliegue**.
`AGENTS.md` la exige antes de integrar: se omitió, y solo existían las revisiones parciales de
R1, R2 y R3. Es una desviación del procedimiento y este registro no la convierte en una
auditoría previa.

Revisión de solo lectura del diff `15543e0..2826b8e`, cuyo árbol es idéntico al de `9dcc672`.
No se ejecutaron pruebas: el backend no cambia desde `80f3ebf`, el commit de R1, y valen las
evidencias de R1, R2 y R3.

Defectos no bloqueantes, sin corregir:

- **Carreras sin prueba propia.** Discrepar a la vez que se oficializa, se retira a un
  participante, se edita desde administración o se genera la final. Todas esas operaciones
  bloquean antes la categoría y hay pruebas secuenciales o de otros escritores.
- **Compatibilidad caducada.** El frontend y el [contrato](03-api-contract.md) conservan el
  tratamiento del backend anterior a R1, ya sin uso. Los pendientes antiguos sí deben seguir
  admitidos.
- **Códigos HTTP, anterior a R1.** En las escrituras del participante, un diario incoherente o
  una categoría archivada responden `422`; en otras rutas, `409`. No se escribe nada.

**Límites.** La hizo el mismo agente que implementó el bloque, así que no es una revisión
independiente. No se accedió a staging ni a producción.

---

## 6.D.3-a — Núcleo de notificaciones

Validado en local el 2026-12-27 sobre MariaDB 11.4.10 aislada, con el runner oficial. No se
ejecutó la regresión completa ni se accedió a staging o producción.

| Ejecución | Resultado |
| --- | --- |
| Pruebas dirigidas: `MatchResultNotificationTest` y `MyNotificationsApiTest` | 30 pruebas, 279 aserciones, PASS |
| Regresión relacionada, primera pasada: 67 clases en cuatro partes | 1983 PASS y **43 FAIL** |
| Las siete clases con fallos, las dirigidas y `MatchResultWorkflowTest`, tras corregir | 376 pruebas, 20961 aserciones, PASS |
| 23 clases más que usan el arnés de carreras o dependen del esquema, incluidas `ResultRevisionConcurrencyTest` y `ScheduleGenerationPrerequisitesTest` | 924 pruebas, 46291 aserciones, PASS |

Las ejecuciones comparten clases y no se suman.

**Los 43 fallos** venían de supuestos de las pruebas. Ninguna aserción se relajó:

- **Carreras (17).** El arnés exige una sola transacción por operación y la entrega abre otra
  después del commit. `RecordingNotificationDispatcher` ejecuta la entrega real, la registra
  aparte y comprueba que empieza tras el commit físico de la operación.
- **`withdrawals:migrate` (26).** Su lista de migraciones es cerrada y se bloquea ante una
  posterior. El ensayo usa ahora los archivos de aquella release y una prueba nueva acredita
  el bloqueo. El código del procedimiento no cambia.

**Qué cubren las dirigidas**, con commits reales: destinatarios en individual y dobles, las dos
vías de resolución y sus cinco estados, flujo antiguo, cuentas inactivas, operaciones
rechazadas, rollback propio y exterior, fallo de tabla, de un destinatario y del log, colisión
de identidad, dos entregas simultáneas, borrado o desactivación durante la entrega, límite de
espera por bloqueo y borrado de cuenta. En la API: autenticación, aislamiento, proyección
exacta, recursos no disponibles, orden estable, consultas constantes, idempotencia, límite con
precisión de microsegundo y cuota de escritura.

**Migración:** aplicada, revertida y aplicada de nuevo en el entorno local habitual, con la
tabla recién creada y vacía.

**Límites.** La muerte del proceso entre el commit y la entrega no se prueba: es la pérdida
aceptada en A3. No hay prueba de carga ni recorrido E2E, porque aún no existe interfaz.

---

## 6.D.3-b — Acontecimientos privados y retención

Validado en local el 2026-12-27 sobre MariaDB 11.4.10 aislada, con el runner oficial. No se
ejecutó la regresión completa ni se accedió a staging o producción.

| Ejecución | Resultado |
| --- | --- |
| Pruebas dirigidas: `MatchResultNotificationTest`, `MyNotificationsApiTest`, `RegistrationNotificationTest`, `CompetitionNotificationTest` y `PurgeNotificationsCommandTest` | 60 pruebas, 490 aserciones, PASS |
| Regresión de los servicios afectados, primera pasada: 101 clases en cuatro partes | 2890 PASS y **12 FAIL** |
| Cinco de las seis clases con fallos, tras corregir | 152 pruebas, 2136 aserciones, PASS |
| 35 clases: las que usan el arnés de carreras, incluida la sexta con fallos, las del fixture de Copa y las dirigidas | 1048 pruebas, 67622 aserciones, PASS |

Las ejecuciones comparten clases y no se suman. Tras la primera pasada solo cambiaron pruebas
y documentación, no código de la aplicación.

**Los 12 fallos** venían de supuestos de las pruebas:

- **Vectores oficiales congelados (9).** Usan una secuencia fija de UUID y Laravel consume uno
  por cada aviso enviado. Esos fixtures no entregan avisos; los vectores y sus digests no cambian.
- **Transacciones de la generación de Liga (1).** La prueba acredita ahora que el primer commit
  contiene los doce partidos y que después hay una transacción por cada uno de los ocho avisos.
- **Archivo (1).** Al generar la categoría hermana aparecen sus cuatro avisos. Se comprueba que
  son exactamente esos y que los anteriores no cambian.
- **Carrera de Copa (1).** Tras borrar y regenerar, el aviso ya existía y su entrega se revierte
  como duplicado. El arnés admite esa reversión y, a cambio, exige que no se registre ningún
  fallo de entrega.

**Qué cubren las dirigidas**, además de lo de 6.D.3-a:

- **Inscripciones:** aprobar, rechazar, repetir, volver a pendiente, lote, API, concurrencia y rollback.
- **Partidos:** aplazar y cancelar, y exclusión de cambios de fecha o pista, discrepancias, archivo y
  retiradas.
- **Liga y Copa:** retiradas en individual y dobles, primera disponibilidad, regeneraciones,
  incorporaciones, operaciones fallidas y las tres fases de Copa.
- **Entrega colectiva:** varias cuentas bloqueadas comparten una espera y no impiden las demás.
- **API:** contexto y destino de cada tipo, privacidad de la retirada, accesos perdidos y
  consultas constantes.
- **Limpieza:** simulacro, confirmación, límites de fecha y coherencia con el contador.

En la base local solo se ejecutó el simulacro de `notifications:purge`.

**Límites.** No hay prueba de carga con categorías grandes ni recorrido E2E, porque aún no
existe interfaz.

---

## 6.D.3-c — Interfaz de notificaciones y partidos propios

Validado en local el 2026-12-27. No se ejecutó la regresión completa de backend ni de E2E, ni
se accedió a staging o producción.

| Ejecución | Resultado |
| --- | --- |
| Vitest, suite completa de frontend | 103 archivos, 919 pruebas, PASS |
| Backend dirigido: 24 clases de notificaciones, generación de Liga y Copa, `workflow` y concurrencia | 645 pruebas, 19694 aserciones, PASS |
| Playwright: siete specs relacionados, sobre el entorno aislado `galotxas-e2e` | 54 pruebas, PASS |
| ESLint, build de producción y `seo:check` (28 rutas, 53 URLs en el sitemap) | PASS |

En la primera pasada de E2E falló `notifications.spec.js`, porque esperaba libre un partido que
`league-withdrawal.spec.js` ya había validado. Ahora elige cualquier rival disponible.

**Qué cubren:**

- **Interfaz:** los diez tipos, contextos y destinos nulos, tipos desconocidos, los cuatro estados
  de carga, teclado y foco, marcado individual y global con microsegundos, clics repetidos, fallos,
  paginación y ausencia de consultas periódicas.
- **Sesión:** ninguna consulta sin sesión confirmada, y descarte de datos y respuestas tardías al
  salir o cambiar de cuenta.
- **A4:** participante, no participante, visitante, partido público, cierre de sesión con el partido
  abierto y envío de un resultado.
- **Entrega colectiva:** una generación con una cuenta bloqueada en cada categoría o fase tarda unos
  cinco segundos, no diez.
- **Recorrido real (`notifications.spec.js`):** un participante registra el resultado de un partido no
  público; su rival recibe el aviso, abre el partido y ve bajar el contador.

**Comprobación visual:** cabecera, panel e historial a 320, 360, 768 y 1440 px, sin
desbordamientos y con controles de al menos 44 px en el panel. A 320 px la cabecera se
mantiene en una fila.

**Límites.** Solo Chromium. No se probó con lector de pantalla ni en dispositivos reales. El
resto de specs E2E no se ejecutó.

---

## 6.D.3-d — Consolidación de notificaciones privadas

Validado en local el 2026-12-27 y **aceptado tras su revisión**. El backend no cambia respecto a
6.D.3-c y sus pruebas no se repitieron. No se ejecutó la regresión integral ni se accedió a staging o producción.

### Validación funcional manual

Realizada por Roberto en local, con sesiones independientes en navegación normal e incógnito.
Resultado satisfactorio en:

- solicitud y aceptación de una inscripción, con su aviso y la navegación hasta ella;
- generación del calendario y avisos a los participantes;
- registro de resultados, y apertura y resolución de discrepancias;
- retirada de jugadores, con aviso a la persona retirada y al resto de destinatarios;
- marcado como leído y experiencia general.

Observó que el contador no siempre cambia al momento al volver a una pestaña, aunque la campana
muestra los avisos. Se acepta: es la actualización limitada prevista.

### Pruebas automatizadas

| Ejecución | Resultado |
| --- | --- |
| Vitest, suite completa de frontend | 103 archivos, 937 pruebas, PASS |
| Playwright: sesión, notificaciones, Mi Panel, retirada y `mvp-smoke` | 41 pruebas, PASS |
| ESLint, build de producción y `seo:check` | PASS |

Las pruebas nuevas de los dos fallos se ejecutaron también con el código anterior, donde fallan:

- **I1:** escritura pendiente al cambiar de cuenta, independencia entre las dos, contador de la
  cuenta nueva y ninguna petición originada por la sesión anterior, tampoco al volver a la misma.
- **I2:** ocultación inmediata, fallo de la comprobación, respuestas tardías de perfil, foto y
  alta de jugador, cambios de sesión seguidos, y datos de Mi Panel y de la inscripción propia.
- **Sin regresión:** una pestaña anónima no se interrumpe, y una comprobación pendiente o fallida
  no se confunde con una sesión anónima.

El E2E nuevo reproduce una sesión caducada en una pestaña mientras otra entra con otra cuenta. En
su primera ejecución falló por la propia prueba: borraba la cookie con peticiones en curso.

## 6.D.4-a — Novedades públicas, backend

Validado en local el 2026-12-27, sobre MariaDB aislada. No se ejecutó la regresión integral,
reservada para el cierre global, ni se accedió a staging o producción. Aceptado tras su revisión.

| Ejecución | Resultado |
| --- | --- |
| Pruebas dirigidas, 71 clases | 1203 pruebas, 17362 aserciones, PASS |
| `php -l`, Pint y `git diff --check` | PASS |

`PublicUpdatesApiTest` cubre:

- contrato exacto, respuesta idéntica para visitante, usuario y administrador, y destinos accesibles
  (el acceso del visitante se sustituyó en [6.D.4-b](#6d4-b--notificaciones-generales-en-la-campana));
- noticia en borrador, programada un segundo antes y al llegar su hora, retirada, republicada y
  eliminada;
- fecha de primera publicación desde Blade y API administrativa, sin cambios al editar, ocultar o
  republicar la entidad, su campeonato o su temporada;
- rechazo de una categoría bajo un campeonato privado, y registros anteriores sin fecha;
- Liga validada sin oficializar, oficializada, reabierta y oficializada de nuevo, sin nombres;
- empates en el mismo segundo, máximo exacto, ausencia de duplicados y número de consultas constante;
- ninguna notificación personal creada por estos acontecimientos.

`CompetitionPublicationMigrationTest` aplica, revierte y vuelve a aplicar la migración: las filas
previas quedan idénticas y sin fecha.

La regresión dirigida abarca noticias, visibilidad, temporadas, campeonatos, categorías, archivo,
oficialización de Liga y Copa, guardas y generación de calendarios, notificaciones privadas y
migraciones protegidas.

**Límite:** la Copa oficial y los empates se prueban con registros de fábrica. El ciclo real de
oficialización y reapertura se recorre con Liga.

## 6.D.4-b — Notificaciones generales en la campana

Validado en local el 2026-12-27. Aplica la rectificación que reserva las novedades a cuentas
activas. No se ejecutó la regresión integral, reservada para el cierre global, ni se accedió a
staging o producción. Aceptado, con validación funcional de Roberto,
que detectó la falta de un aviso visible y originó [6.D.4-c](#6d4-c--indicador-de-novedades-pendientes).

| Ejecución | Resultado |
| --- | --- |
| Backend dirigido: novedades, noticias, visibilidad, sesión y notificaciones personales | 110 pruebas, 943 aserciones, PASS |
| Vitest, suite completa de frontend | 105 archivos, 967 pruebas, PASS |
| Playwright: sesión, Mi Panel, retirada, `mvp-smoke`, navegación, noticias, notificaciones y SEO | 59 pruebas, PASS |
| `php -l`, Pint, ESLint, build de producción y `seo:check` | PASS |

- **Acceso:** `401` para visitantes, `403` para cuentas inactivas y respuesta idéntica para cuentas
  sin perfil de jugador, con él y de administración. Las noticias, el campeonato y la categoría
  anunciados siguen abiertos sin cuenta. Las demás aserciones de 6.D.4-a se conservan.
- **Interfaz:** sección inicial por perfil y por avisos sin leer, independencia de las dos cargas,
  contador y lectura solo personales, los cinco tipos, datos incompletos o inválidos, reapertura,
  teclado, cierre de sesión y cambio de cuenta con el panel abierto.
- **E2E:** un visitante no ve la campana ni origina peticiones de avisos. Un campeonato publicado
  de verdad llega a una cuenta sin perfil de jugador y desaparece al ocultarlo.
- **Visual:** 320, 360, 768 y 1440 px, con 20 novedades y nombres largos.

Hallazgos corregidos durante la validación:

- al cambiar de cuenta con el panel abierto, se reabría solo para la cuenta nueva;
- el contorno de foco pisaba el texto de las pestañas.

**Límites:** los veinte elementos y los resultados oficiales del E2E usan una respuesta simulada.
`SchoolEnrollmentForm.test.jsx`, ajeno a este bloque, falló una vez con la suite, ESLint y el build
ejecutándose a la vez. Pasó en la suite completa y en cinco repeticiones sin esa carga.

## 6.D.4-c — Indicador de novedades pendientes

Validado en local el 2026-12-27. No se ejecutó la regresión integral, reservada para el cierre
global, ni se accedió a staging o producción. Aceptado, con validación funcional de Roberto.

| Ejecución | Resultado |
| --- | --- |
| Backend dirigido, 84 clases: novedades, visibilidad, noticias, resultados oficiales, calendarios y sus guardas, notificaciones, borrado de cuentas y migraciones | 1396 pruebas, 18 615 aserciones, PASS |
| Vitest, suite completa de frontend | 105 archivos, 990 pruebas, PASS |
| Playwright: sesión, Mi Panel, retirada, `mvp-smoke`, navegación, noticias, notificaciones y SEO | 59 pruebas, PASS |
| `php -l`, Pint, ESLint, build de producción y `seo:check` | PASS |

`ClubUpdateViewTest` cubre:

- `401` y `403`, fechas modificadas o inválidas, y cuentas con y sin perfil de jugador;
- ausencia de referencia y de novedades, y activación por cada una de las cinco fuentes;
- noticia programada, ocultación, republicación, reapertura y nueva oficialización;
- publicación entre la carga y la confirmación, empate en el mismo segundo y fecha futura;
- confirmaciones simultáneas reales en ambos órdenes, sin retroceso;
- independencia de otras cuentas y de los avisos personales, y número de consultas acotado;
- borrado de la cuenta, también con una confirmación en espera;
- migración aplicada, revertida y vuelta a aplicar con cuentas existentes, que no cambian.

**Interfaz:** los cuatro estados, sección inicial, confirmación solo tras una carga correcta, fallos
de carga y de confirmación, respuestas tardías o desordenadas, cambio de cuenta y `419` sin
repetición de la escritura.

**E2E:** con publicaciones reales, el punto aparece, resiste un fallo de confirmación y la consulta
de las personales, se apaga al consultar las novedades, sigue apagado en otro dispositivo y vuelve
tras otra publicación.

**Visual:** los cuatro estados a 320, 360, 768 y 1440 px, sin solapes entre contador y punto ni
desplazamiento de la campana.

Hallazgo corregido: con el panel abierto, volver a la misma cuenta (A → B → A) lo reabría solo.

**Límite:** la revisión visual usa indicadores simulados.

## AUTH-1 — Aislamiento de peticiones por sesión

Validado en local el 2026-12-27. Sin cambios de backend, por lo que no se ejecutaron sus pruebas.
No se ejecutó entonces la regresión integral, realizada después en
[6.D-G1](#6d-g1--regresión-integral-previa-a-la-auditoría), ni se accedió a staging o producción.
Aceptado, con validación manual de Roberto.

| Ejecución | Resultado |
| --- | --- |
| Vitest, suite completa de frontend | 106 archivos, 1018 pruebas, PASS |
| Playwright: sesión, Mi Panel, retirada, `mvp-smoke`, navegación, noticias, notificaciones, foto, identidad pública, Escuela y SEO | 73 PASS y 1 fallo previo, `profile-photo` |
| ESLint, build de producción y `seo:check` | PASS |

**Fallo previo.** `profile-photo.spec.js` conserva una aserción obsoleta, que no espera `width` y
`height` en la respuesta. Al omitirla de forma temporal, tampoco aparece el mensaje de éxito tras la
subida. Con el código anterior a AUTH-1 falla igual y en los mismos puntos. El cambio de este bloque
en la subida de fotos queda cubierto solo por las pruebas unitarias. Resuelto en
[6.D-G1](#6d-g1--regresión-integral-previa-a-la-auditoría).

**Regresión corregida durante la validación.** Ligar la petición de forma síncrona hacía que saliera
aunque se cancelase en el mismo instante. Lo detectó `public-identity.spec.js`, que ya pasa, y hay
una prueba unitaria.

**Reproducción previa.** Con el código anterior, un `401` tardío de A cerraba B y una escritura de A
se repetía con el token de B. Las pruebas de inscripción A → B → A fallan con el componente original.

`sessionIsolation.test.jsx` usa el cliente y `AuthProvider` reales contra un servidor simulado con
sesión por cookies y token renovado al entrar y salir. Cubre:

- `401`, `403` de cuenta inactiva y `419` tardíos, con A → B y A → B → A;
- cookies de otra cuenta, o de otra sesión de la misma, sin aviso entre pestañas;
- cambio de cuenta durante la renovación, entre el token y `/me`, y durante la restauración;
- renovaciones simultáneas, fallidas y tardías;
- cierre de sesión con operaciones pendientes, tardío, caducado o con las cookies de otra cuenta;
- inscripción, su consulta derivada y la confirmación de novedades;
- `403` ordinario y sesión realmente caducada.

**E2E con la sesión y el CSRF reales de Laravel:** al sustituir las cookies por las de otra cuenta
sin aviso, el servidor rechaza la escritura con `419`, no se repite, la otra sesión sigue abierta y la
pestaña pasa a mostrarla. Un `401` tardío no cierra la cuenta nueva. El `401` y el `419` del caso
de reintento manual son respuestas simuladas.

## 6.D-G1 — Regresión integral previa a la auditoría

Ejecutada en local el 2026-12-27, sobre `feature/notifications@6754188` con los cambios de este
bloque sin consolidar. Datos sintéticos, sin acceso a staging ni producción. En la base de
desarrollo solo hubo consultas de lectura. No es la auditoría global independiente, que sigue
pendiente.

### Resultados finales

Todas las cifras son de ejecuciones completas sobre el código final.

| Suite | Resultado | Tiempo |
| --- | --- | ---: |
| Backend, tres particiones | 270 clases, 5693 pruebas, 114 515 aserciones, PASS | 1225 s |
| Vitest | 106 archivos, 1020 pruebas, PASS | 13 s |
| Playwright | **97 de 97 PASS**, sin omitidas, sin ejecutar ni reintentos | 308 s |
| ESLint | PASS | 6 s |
| Build de producción, con `legal:check` y `seo:check` | PASS | 1 s |
| `knowledge:check` | PASS | < 1 s |

Backend, con el [método oficial](#regresión-backend-completa-por-particiones), MariaDB
11.4.10 desechable y límite de 256 MB:

| Partición | Clases | Pruebas | Aserciones | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | --- |
| Unit | 31 | 745 | 3.253 | 15,96 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 120 | 2.412 | 66.433 | 563,67 | `result=0 cleanup=0 gate=0` |
| Feature 2 | 119 | 2.536 | 44.829 | 645,48 | `result=0 cleanup=0 gate=0` |
| **Total** | **270** | **5.693** | **114.515** | **1.225,11** | **PASS** |

`Feature` se divide en los primeros 120 archivos y los 119 restantes, en orden `LC_ALL=C`. La
unión contiene exactamente los 270 archivos `*Test.php`, sin omisiones ni duplicidades.

### Ejecuciones anteriores fallidas

No forman parte del resultado. Después de corregir cada causa se repitió la suite entera.

| Ejecución | Resultado | Causa |
| --- | --- | --- |
| Playwright, primera | 92 PASS, 1 fallo y 4 sin ejecutar | Prueba dependiente del orden, en `notifications` |
| Backend, primera | 5 fallos de 5693, en `VenueOccupancyConcurrencyTest` | Instrumento de prueba sin adaptar a los avisos |

El backend tampoco llegó a arrancar en un intento simultáneo con Playwright: la guarda de
aislamiento lo rechazó. Las dos suites se ejecutan una detrás de otra.

### Fallos y clasificación

| Prueba | Clasificación | Corrección |
| --- | --- | --- |
| `cms-navigation` | Prueba obsoleta. El menú CMS llega abierto en su sección y tapa «Crear bloque» | La prueba lo cierra con Escape, como haría una persona. El panel no cambia |
| `profile-photo`, respuesta | Prueba obsoleta: faltaban `width` y `height`, ya en el contrato | Se exigen sus valores exactos |
| `profile-photo`, imagen | **Defecto previo de configuración**, de los entornos con `media_local` | Cabecera CORS en Nginx de desarrollo y de E2E |
| `sponsors` | Prueba obsoleta: el logo se guarda en WebP sin pérdida si ocupa menos que el PNG | Se exige `image/webp` |
| `notifications` | Prueba dependiente del orden. El panel enseña seis avisos, y `cup` y `league-withdrawal` generan antes otros para la misma cuenta | El aviso de calendario se abre desde el historial. Se conservan las aserciones |
| `VenueOccupancyConcurrencyTest` | Prueba obsoleta desde 6.D.3-b, cuya selección dirigida no la incluía. Sumaba las transacciones de los avisos a la de la operación | Los avisos se entregan de verdad y se cuentan aparte, como en las demás carreras. Se añade el número exacto de avisos y que salen tras el commit |

**Imagen de la foto.** Al resolver `X-Accel-Redirect`, Nginx descarta
`Access-Control-Allow-Credentials` de Laravel, y el navegador rechaza la imagen pedida con cookies
desde otro origen. Se comprobó en ambos sentidos: con la configuración anterior la prueba falla, y con la
cabecera pasa. Con `media_s3`, Laravel transmite la imagen sin ese salto y no le afecta. Las plantillas
de producción y de aceptación conservaban la carencia. La de aceptación sí estaba afectada, porque ese
entorno usa `media_local`, y se corrigió en [6.D-G3](#6d-g3--resolución-de-hallazgos). La de producción solo lo
estaría si lo usara.

### Comprobaciones de AUTH-1

Se revisaron los dos huecos señalados y ambos existían. Cabían en el instante entre recibir el
token y usarlo:

- un token de la sesión anterior podía sustituir al de la que empezaba en ese momento;
- una renovación obsoleta podía preguntar todavía por `/me`, aunque su respuesta se descartaba.

Se añadió una comprobación en cada punto. Las dos pruebas nuevas de `sessionIsolation.test.jsx`
fallan sin ella. Ninguno de los dos podía ejecutar una escritura con otra identidad.

Las suites finales cubren además A → B → A, la confirmación de novedades, la inscripción pendiente,
el registro de resultados, y la subida, sustitución y borrado de la foto con la imagen visible.

**Aceptación manual.** Roberto validó AUTH-1 de forma manual, incluida la foto de perfil.

**Límite residual.** Entre el cambio de cookies en otra pestaña y su aviso, una lectura puede
responder con datos de la cuenta nueva. Aquí se afirmaba que ninguna escritura podía hacerlo; la
[auditoría 6.D-G2](#6d-g2--auditoría-global-independiente) encontró una excepción, corregida en
[AUTH-2](#auth-2--token-propio-para-entrar-y-registrarse).

### Migraciones y guardas

| Comprobación | Evidencia |
| --- | --- |
| Aplicación sobre un esquema anterior con registros, reversión y nueva aplicación | `CompetitionPublicationMigrationTest` y `ClubUpdateViewTest`, en MariaDB aislada |
| Registros previos conservados y sin fecha inventada | Las mismas pruebas y la copia local: 5 campeonatos y 6 categorías, todos sin fecha |
| Relaciones e índices | Clave foránea con borrado en cascada en `club_update_views`; índice por destinatario en `notifications`, que es polimórfica y no tiene clave foránea |
| Borrado de una cuenta | Elimina solo sus avisos y su referencia, también con una entrega o confirmación en espera. Ningún aviso huérfano en la copia local |
| Guardas de generación de calendarios | `ScheduleGenerationPrerequisitesTest` y las carreras de Liga y Copa |

**Orden de despliegue:** las tres migraciones deben aplicarse antes de activar el backend nuevo. El
contador de la campana consulta esas tablas y fallaría sin ellas.

## 6.D-G2 — Auditoría global independiente

Realizada por Codex con GPT-6.2 Astra xhigh sobre `feature/notifications@15fe500`, con `74a9152`
como base: 11 commits y 133 archivos. Fue estática y de solo lectura, sin ejecutar suites ni acceder a
bases de datos, staging o producción. Este apartado es el registro principal del informe; los demás
documentos remiten a él.

**Dictamen original: NO-GO para integrar `15fe500` en `develop`,** por G2-B1. Producción tampoco queda
autorizada. El dictamen se conserva: AUTH-2 corrige su causa, pero no lo convierte en un GO.

**Lo que la auditoría respalda:** la integridad del resultado deportivo, la separación entre las
transacciones deportivas y las de entrega, el avance sin retroceso de `club_update_views`, la
adaptación de `VenueOccupancyConcurrencyTest` y la evidencia de [6.D-G1](#6d-g1--regresión-integral-previa-a-la-auditoría)
sobre los recorridos que cubre.

### Estado de los hallazgos

A 2026-12-28, tras el despliegue registrado en
[6.D-G8](#6d-g8--despliegue-en-producción-y-cierre-de-6d):

| Hallazgo | Tipo | Estado |
| --- | --- | --- |
| G2-B1 | Bloqueante | Reproducido contra Laravel real y corregido en [AUTH-2](#auth-2--token-propio-para-entrar-y-registrarse) |
| G2-N1 | No bloqueante | Reproducido y corregido en 6.D-G3 |
| G2-N2 | No bloqueante | Reproducido, evaluado y corregido en 6.D-G3 |
| G2-N3 | No bloqueante | Corregidos sus tres escenarios en AUTH-2 |
| G2-N4 | No bloqueante | Reproducido y corregido en 6.D-G3 |
| G2-N5 | No bloqueante | **Aplazado, no corregido.** Roberto lo acepta como mejora futura independiente de Mi Panel |
| G2-N6 | No bloqueante | Reproducido y corregido en 6.D-G3, en Liga y en Copa |
| G2-P1 | Previo a producción | **Cerrado.** Mantenimiento persistente durante el despliegue y migraciones aplicadas y comprobadas |
| G2-P2 | Previo a producción | **Cerrado** con el límite escrito: recuperación solo hacia delante. La vuelta atrás no se ensayó |
| G2-P3 | Previo a producción | Plantilla de aceptación corregida en 6.D-G3 y comprobaciones preparadas en 6.D-G7. Aceptado de forma general en producción, **sin evidencia específica** |
| G2-P4 | Previo a producción | **Cerrado.** Criterios ratificados por Roberto en representación del Club, sin revisión jurídica profesional |

### Hallazgos

La auditoría dedujo estos efectos del código `15fe500`, sin ejecutarlos. Se conservan como los describió.

**G2-B1. Token preparatorio del registro.** Con las cookies ya de B y la pestaña mostrando a A,
preparar un registro guardaba el token de B como el común. Un `422` bastaba para que una escritura
posterior saliera con cookie y token válidos de B bajo la interfaz de A. Además, `login()` y
`register()` adoptaban su respuesta sin comprobar si el intento seguía vigente.

**G2-N1. Primera fecha de lectura.** Dos marcados individuales simultáneos, o uno que coincide con el
global, pueden leer el mismo `read_at` nulo. Si se guardan en segundos distintos, el segundo sustituye la
primera fecha, que el contrato promete conservar. La cuenta y el estado leído son correctos.
*Corrección propuesta:* actualización condicionada a destinatario, ID y `read_at IS NULL`, y relectura.
*Cierre:* prueba con dos conexiones de ambos cruces.

**G2-N2. Primera publicación concurrente.** La visibilidad del padre se valida antes de guardar y no se
vuelve a comprobar bajo bloqueo. Si otra persona oculta entretanto la temporada o el campeonato, el hijo
queda fechado sin haber sido visible. Sigue oculto, pero al restaurar la rama aparece con una fecha
adelantada. Afecta a [ADR-066](07-decisions.md#adr-066--fecha-de-primera-publicación-y-novedades-públicas-por-consulta).
*Propuesta del auditor:* revalidar las raíces dentro de la transacción, en orden ancestral, y probar la
ocultación concurrente. **No se autoriza modificar las guardas ni los órdenes de bloqueo sin
justificación.**

**G2-N3. Peticiones derivadas de operaciones invalidadas.** Un `419` tardío al cerrar sesión, un `404`
tardío del detalle de un partido y el fallo tardío de una variante de la foto podían iniciar lecturas
con la sesión siguiente.

**G2-N4. Confirmación tardía del indicador.** Si el servidor responde que no queda nada pendiente, después
se publica otra novedad y una lectura posterior ya ha encendido el punto, la confirmación atrasada puede
apagarlo. La referencia guardada y la lista son correctas, y el siguiente refresco lo corrige.
*Corrección propuesta:* ante un solapamiento ambiguo, volver a leer el indicador. *Cierre:* prueba de esa
secuencia; las actuales cubren el orden inverso y dos confirmaciones.

**G2-N5. Destino de inscripción tras reasignar un jugador.** La solicitud sigue siendo de la cuenta que la
hizo. Si administración reasigna después su jugador, Mi Panel omite las inscripciones y el enlace del
aviso no la muestra. El endpoint sí responde con el alcance correcto. *Propuesta:* permitir consultar la
solicitud histórica desde el enlace, y probar esa secuencia.

**G2-N6. Destinatarios de generaciones consecutivas.** Los destinatarios de un aviso de calendario o de fase de
Copa se calculan con los partidos vigentes después del commit. Si otra generación termina entretanto,
puede entrar alguien de la segunda con la exclusión de actor de la primera: un aviso mal atribuido,
incluso de una acción propia. No cambia el cuadro ni el calendario. *Corrección propuesta:* conservar
las entradas insertadas por la operación confirmada y mantener la entrega y la comprobación de cuenta
activa tras el commit. *Cierre:* dos generaciones con distinta composición y una barrera antes de resolver los
destinatarios de la primera.

### Condiciones previas a producción

**G2-P1. Esquema antes del tráfico.** Railway comprueba `/up`, que responde `200` sin consultar el esquema,
y Vercel y Railway pueden terminar en distinto orden. El contador depende de las tres migraciones.
*Evidencia exigible en staging:*

- el backend nuevo queda fuera de tráfico hasta validar el esquema y el registro de migraciones, con
  `migrate:status` y `deploy:check` repetidos;
- un esquema parcial detiene la promoción;
- después, y en este orden: backend, prueba autenticada de contador, lista y marcados, y frontend.

**G2-P2. Recuperación compatible con los datos escritos.** El código base convive con las columnas y tablas
nuevas, pero al borrar una cuenta no elimina sus avisos, que no tienen clave foránea. Tampoco fecha
publicaciones ni genera avisos, y su frontend repite escrituras tras un `419`, también en las pestañas que
lo tengan cargado. *Evidencia exigible:*

- límite de recuperación de la versión fijado por escrito;
- tras escrituras nuevas, corrección hacia delante como opción preferente, con mantenimiento para contener;
- decisión comprobada en un entorno aislado con avisos y fechas ya guardados.

**G2-P3. Fotos y CORS por entorno.** Desarrollo y E2E conservan las cabeceras CORS de Laravel. La plantilla de
aceptación no conserva `Access-Control-Allow-Credentials` y ese entorno sí prevé `media_local`, sesión
SPA y orígenes distintos: está afectado si se usa para aceptar la foto. Producción prescribe `media_s3`, que
transmite la imagen desde Laravel. *Evidencia exigible:*

- driver efectivo confirmado antes de promover;
- en cada entorno aplicable, foto y variante con sesión, cabeceras finales de privacidad y CORS, rechazo de un
  origen ajeno y denegación del acceso directo a la ubicación interna.

**G2-P4. Validación jurídica J1, J2 y J3.** *Evidencia exigible:* decisión del responsable, y su
correspondencia con el procedimiento efectivo, sobre:

- la base de los avisos operativos y su posible desactivación, incluida la retirada comunicada a toda la
  categoría (J1);
- el plazo de retención (J2). La purga es manual, simula por defecto, elimina por antigüedad avisos leídos
  y pendientes, y no tiene programación ni plazo automático;
- los destinatarios menores y los textos informativos (J3).

El inventario debe incluir destinatario, tipo, referencias, estado de resolución cuando proceda, fechas de
creación y de lectura, y `user_id` y `seen_at` de `club_update_views`. Esta fecha es la de la novedad más
reciente mostrada y persiste hasta la baja de la cuenta.

**Migraciones.** Las tres son aditivas y no rellenan datos. Revertirlas pierde historial, lecturas y
deduplicación, primeras fechas y el avance de cada cuenta. `000001` hace dos `ALTER` independientes: si el
segundo falla, la primera columna ya existe y un reintento ciego puede tropezar con ella. Los DDL
necesitan bloqueos de metadatos y no se ha medido su espera en la ventana real. Ante una interrupción, hay
que mantener el tráfico contenido, contrastar el esquema con el registro de migraciones y recuperar
hacia delante. `withdrawals:migrate` no corresponde a esta versión.

### Riesgo residual de lecturas

**Puede mostrarse información personal bajo la identidad visual incorrecta.** Ocurre si A y B comparten
las cookies del navegador, una pestaña sigue mostrando a A y una lectura sale después de que las cookies
pasen a B. El historial puede enseñar avisos y contexto deportivo de B. Una pestaña de Mi Panel ya abierta
puede cargar sus inscripciones, con campeonato, estado de solicitud y estado de pago. Si se pierde el
aviso entre pestañas, puede durar hasta una resincronización. El refresco de la campana no verifica la
identidad.

El servidor autoriza siempre a la identidad real de la petición: quien solo tiene las cookies de A no
obtiene por esta vía datos de B. La auditoría no encontró acceso entre navegadores independientes. El
impacto es de privacidad visual, sobre todo en un dispositivo compartido con menores. AUTH-2 no lo corrige.

El auditor lo considera aceptable mediante una decisión documentada previa a producción. ChatGPT
recomienda aceptarlo provisionalmente en el contexto de navegador compartido. **La aceptación definitiva está
pendiente** de la decisión expresa de Roberto y de la validación de privacidad previa a producción. Si no
se acepta, la intervención acotada es vincular las respuestas privadas sensibles a la identidad que las
pidió y descartarlas si no coincide. Consultar `/me` al recuperar el foco solo reduce la ventana.

**Actualización del 2026-12-28 (6.D-G7.1).** Roberto acepta expresamente el riesgo técnico para esta versión y no
lo considera bloqueante. Después lo ratificó en representación del Club. No está corregido.
[Límites y resolución futura](43-notifications-strategy.md#1223-cierre-previo-a-producción).

### Acciones pendientes

1. Aplazamiento de N5: **aceptado** por Roberto.
2. Integración en `develop`: **realizada** en `db80b6f`, tras [6.D-G4](#6d-g4--validación-integral-definitiva).
3. Riesgo residual de lecturas: **aceptado** por Roberto, también en representación del Club. No está corregido.
4. G2-P1 a P4: resueltos en [6.D-G8](#6d-g8--despliegue-en-producción-y-cierre-de-6d), con el límite de evidencia de P3.

## AUTH-2 — Token propio para entrar y registrarse

Validado en local el 2026-12-28, con cuentas sintéticas y sin cambios de backend. Aceptado
provisionalmente por ChatGPT. Sin acceso a staging ni producción. La regresión integral de backend y la E2E completa se
reservan para después de 6.D-G3.

| Ejecución | Resultado |
| --- | --- |
| Vitest, suite completa | 106 archivos, 1038 pruebas, PASS |
| Playwright: sesión y registro, `mvp-smoke`, Mi Panel, foto, retirada, Copa, notificaciones, Escuela e identidad pública | 63 de 63 PASS |
| ESLint, build de producción, `legal:check`, `seo:check` y `git diff --check` | PASS |

**Reproducción de G2-B1 contra Laravel real.** La pestaña muestra a A, las cookies pasan a B sin aviso y
se envía un registro que el servidor rechaza con `422`. Con el código anterior, pulsar después «Salir»
cerraba la sesión de B con un `200`. Ahora recibe un `419`, B sigue dentro y la pestaña pasa a mostrarla.

Doce casos de `sessionIsolation.test.jsx` fallan con el código anterior y pasan con la corrección.
Con el cliente y `AuthProvider` reales, sus pruebas cubren:

- login y registro rechazados, con las cookies de A o ya de B: se conservan la cuenta y su token, y
  ninguna escritura posterior se ejecuta como B;
- cambio de sesión durante la preparación: la petición no se envía;
- respuesta obsoleta: no se impone, y la pestaña muestra la cuenta que confirma `/me`;
- formulario de registro con y sin perfil de jugador, con respuesta obsoleta y con la sesión
  terminada justo al registrarse: el perfil solo se crea en la cuenta recién registrada;
- `419` tardío al cerrar sesión, `404` tardío de un partido y fallo tardío de una variante de la foto:
  no inician peticiones de la sesión siguiente.

**Hallazgo adicional, corregido.** El `401` de unas credenciales incorrectas se interpretaba como el
final de la sesión mostrada y la cerraba en la pestaña.

**Límites.** Descartar una respuesta no deshace lo que el servidor ya hizo: un registro con respuesta
obsoleta deja la cuenta creada, y la interfaz lo explica. Si la respuesta no llega, por ejemplo por un
fallo de red, la pestaña no comprueba de quién son las cookies hasta la siguiente operación.

## 6.D-G3 — Resolución de hallazgos

Validado en local el 2026-12-28 sobre `17abb91`, con datos sintéticos y MariaDB aislada. Aceptado por
ChatGPT y consolidado en `4ca6f55`. Sin migraciones, dependencias ni acceso a staging o producción. No sustituye a la regresión
integral de backend ni a la E2E completa, hechas después en [6.D-G4](#6d-g4--validación-integral-definitiva).

| Ejecución | Resultado |
| --- | --- |
| Backend relacionado: notificaciones, novedades, Liga, Copa, retiradas, guardas de calendario, concurrencia, visibilidad y portadas | 126 clases, 3217 pruebas, PASS |
| Vitest, suite completa | 106 archivos, 1043 pruebas, PASS |
| Playwright: notificaciones, Copa, retirada, foto, `mvp-smoke`, sesión e identidad pública | 55 de 55 PASS |
| PHP lint y Pint de los archivos modificados, ESLint, build, `legal:check`, `seo:check` y `git diff --check` | PASS |

**Fallo detectado durante la validación.** 15 casos de `ResponsiveUploadLifecycleTest` fallaron con G2-N2:
su fixture creaba una categoría pública bajo una temporada privada, algo que Blade y la API ya
rechazaban. Se hizo pública esa temporada, sin cambiar aserciones, y la clase pasa completa (65).

### Reproducción y cierre

Los cuatro defectos se reprodujeron con pruebas que fallan con el código anterior y pasan con la corrección.

| Hallazgo | Con el código anterior | Prueba de cierre |
| --- | --- | --- |
| G2-N1 | El marcado que esperaba sustituyó la primera fecha | `NotificationReadConcurrencyTest`: peticiones HTTP en procesos y conexiones distintas. Dos individuales, e individual tras global. El cruce contrario ya era correcto y queda cubierto |
| G2-N2 | La API respondió `200` y fechó una categoría cuyo campeonato acababa de ocultarse | `CompetitionPublicationConcurrencyTest`: ocultar temporada o campeonato mientras se publica su hijo. El orden contrario también queda cubierto |
| G2-N4 | La confirmación atrasada apagó el punto | `notifications.test.jsx`: la secuencia de la auditoría, su orden inverso y dos confirmaciones simultáneas |
| G2-N6 | Liga avisó a quien había ejecutado su propia incorporación. En Copa, el primer cuadro avisó a la reserva del segundo y omitió a quien renunció después | `CompetitionNotificationTest`: una barrera completa la segunda generación antes de entregar la primera |

En la prueba previa de dos confirmaciones en orden inverso, el servidor simulado responde ahora
«nada pendiente» a la lectura adicional. Su aserción no cambia.

### G2-N2: por qué se corrige

- **Orden de bloqueo:** temporada, campeonato y categoría, el mismo que usan borrado, archivo y
  generación. Quien bloquea un campeonato no pide después su temporada, salvo al cambiarlo de temporada
  sin publicarlo, que ya ocurría antes.
- **Guardas intactas:** esta corrección no toca los modelos, los generadores ni `ScheduleGenerationPrerequisites`.
- **Coste:** guardar algo como público espera a una generación u ocultación en curso de su misma rama. La
  temporada se bloquea en modo compartido, así que dos publicaciones no se esperan por ella.

### G2-P3: plantilla de aceptación

Se añade a la ubicación interna la misma línea que en desarrollo y E2E. Se comparó antes y después con
`nginx:1.27-alpine` en una red aislada y un PHP simulado: el origen autorizado recibe
`Access-Control-Allow-Credentials`, uno ajeno no recibe cabeceras CORS y el acceso directo da `404`.
No prueba Laravel ni el entorno de aceptación real. Lo pendiente está en el
[runbook](27-production-readiness-and-deployment-runbook.md#backend-y-railway).

Los límites resultantes están en el
[documento 43](43-notifications-strategy.md#1222-aceptación-técnica-conjunta).

## 6.D-G4 — Validación integral definitiva

Ejecutada en local el 2026-12-28 sobre `feature/notifications@4ca6f55`, con el árbol limpio y datos
sintéticos. Sin acceso a staging, producción ni la base de desarrollo. No se modificó código ni pruebas, así
que todas las cifras corresponden a ese commit.

**Dictamen: PASS técnico en local.** Es distinto del [NO-GO de 6.D-G2](#6d-g2--auditoría-global-independiente)
sobre `15fe500`, que se conserva. No es una segunda auditoría independiente, ni autoriza por sí mismo la
integración en `develop`, la aceptación de staging o la producción.

### Resultados

| Suite | Resultado | Tiempo |
| --- | --- | ---: |
| Backend, tres particiones | 272 clases, 5706 pruebas, 114 595 aserciones, PASS | 1198 s |
| Vitest | 106 archivos, 1043 pruebas, PASS | 13 s |
| Playwright | **98 de 98 PASS**, sin fallos, omitidas, sin ejecutar ni reintentos | 316 s |
| ESLint, build con `legal:check` y `seo:check`, y `knowledge:check` | PASS | < 15 s |
| PHP lint de los 64 archivos PHP cambiados desde `74a9152`, y `git diff --check` del rango | PASS | — |

Backend, con el [método oficial](#regresión-backend-completa-por-particiones) y sus criterios estrictos,
MariaDB 11.4.10 desechable y límite de 256 MB:

| Partición | Clases | Pruebas | Aserciones | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | --- |
| Unit | 31 | 745 | 3.253 | 15,31 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 121 | 2.422 | 66.485 | 556,84 | `result=0 cleanup=0 gate=0` |
| Feature 2 | 120 | 2.539 | 44.857 | 625,42 | `result=0 cleanup=0 gate=0` |
| **Total** | **272** | **5.706** | **114.595** | **1.197,57** | **PASS** |

`Feature` se divide en los primeros 121 archivos, hasta `CreateAdministratorCommandTest`, y los 120
restantes, en orden `LC_ALL=C`. La lista de clases ejecutadas coincide exactamente con los 272 archivos
`*Test.php`, sin omisiones ni duplicidades. Son 13 pruebas más que en 6.D-G1, las añadidas en 6.D-G3.

**Incidencias.** Ninguna prueba falló. Un primer intento del backend no llegó a ejecutar ninguna: se pasó
`--without-tty` al final, y el runner solo la admite como primera opción. Pint señala estilo en
`CategoryEntryWithdrawalService` y `ChampionshipRegistrationRequestService`. Ambos ya tenían avisos en
`74a9152`; es deuda ajena al bloque y no se corrige.

### Contraste con la auditoría

| Hallazgo | Evidencia dentro de esta regresión |
| --- | --- |
| G2-B1 | `sessionIsolation.test.jsx`, `client.test.js` y `auth-session.spec.js` contra Laravel real |
| G2-N1 | `NotificationReadConcurrencyTest` |
| G2-N2 | `CompetitionPublicationConcurrencyTest` |
| G2-N3 | `sessionIsolation.test.jsx`: cierre de sesión, partido y foto |
| G2-N4 | `notifications.test.jsx` |
| G2-N6 | `CompetitionNotificationTest`, generaciones consecutivas de Liga y Copa |

| Garantía | Pruebas representativas |
| --- | --- |
| Dominio deportivo y concurrencia | Clases de Liga, Copa, retiradas, resultados y rankings, y `VenueOccupancyConcurrencyTest` |
| Guardas de calendario | `ScheduleGenerationPrerequisitesTest` |
| Entrega tras el commit, fallos aislados y deduplicación | `MatchResultNotificationTest`, `RegistrationNotificationTest`, `CompetitionNotificationTest` |
| Cuentas, sesiones y visibilidad | `MyNotificationsApiTest`, `PublicUpdatesApiTest`, `CompetitionPublicVisibilityTest` |
| Novedades consultadas y borrado de cuentas | `ClubUpdateViewTest`, `MatchResultNotificationTest` |

### Migraciones

El esquema no ha cambiado desde `15fe500`: no hay diferencias en `backend/database`. Las tres migraciones se
aplican desde cero en las bases aisladas de backend y de E2E, y el código final funciona sobre ellas.
`CompetitionPublicationMigrationTest` y `ClubUpdateViewTest` comprueban además que las dos últimas se
pueden revertir y volver a aplicar. No se ha ensayado su aplicación sobre una copia con datos reales, ni el
orden de despliegue, que son G2-P1 y G2-P2.

### Pendiente al cerrar 6.D-G4

La integración en `develop` y el aplazamiento de G2-N5 se resolvieron después, según
[6.D-G7](#6d-g7--cierre-de-staging-y-preparación-de-producción). Antes de producción quedaban el riesgo
residual de lecturas, G2-P1 a P4 y J1 a J3. H7 sigue aplazado.

## 6.D-G7 — Cierre de staging y preparación de producción

Describe la situación **antes del despliegue**; el resultado está en
[6.D-G8](#6d-g8--despliegue-en-producción-y-cierre-de-6d).

Bloque documental y legal del 2026-12-28 sobre `db80b6f`. Sin cambios de lógica, esquema, dependencias
ni API, y sin acceso del agente a staging ni producción.

### Staging

Evidencias confirmadas y comunicadas por ChatGPT:

| Comprobación | Resultado |
| --- | --- |
| Railway staging | SUCCESS sobre `db80b6f` |
| Vercel staging | READY sobre `db80b6f` |
| Migraciones de notificaciones | Las tres aplicadas, en unos 330 ms en conjunto |
| `migrate:status` | 67 aplicadas y ninguna pendiente |
| `deploy:check` | PASS |

**Candidato.** `db80b6f` integra en `develop` el commit `76611d9`, y sus árboles son idénticos. Respecto a
`4ca6f55`, el commit de [6.D-G4](#6d-g4--validación-integral-definitiva), no cambia nada en `backend/`,
`frontend/`, `legal/` ni `knowledge/`: se desplegó el código validado.

**Simplificación respecto a G0.5,** aprobada por Roberto. No se hizo una copia específica de staging ni otro
ensayo de restauración, porque:

- las tres migraciones son exclusivamente aditivas;
- no transforman el histórico deportivo;
- staging contiene datos de prueba;
- las tres se aplicaron y validaron satisfactoriamente.

**No consta** que se usara mantenimiento durante la migración, ni comprobaciones manuales de la campana, la foto
o CORS en staging. No se dan por hechas.

### Producción

Sin desplegar. El backup automático del 2026-12-28 terminó correctamente a las 04:03, hora española, según lo
comunicado. **Falta verificar el artefacto almacenado y su checksum.** El
[procedimiento de diez pasos](27-production-readiness-and-deployment-runbook.md#despliegue-de-notificaciones-en-producción)
está preparado y sin ejecutar.

### Privacidad

La política de privacidad pasa a `1.3.0`, aprobada por Roberto como propuesta, igual que los criterios R1 a R5
(6.D-G7.1). El [documento 43](43-notifications-strategy.md#1210-privacidad) recoge las bases, su ponderación, la oposición y la
conservación. No hay revisión jurídica profesional ni ratificación del Club. No se ha ejecutado ninguna purga.

Al contrastar la política con el código aparecieron dos
[limitaciones que deben resolverse](43-notifications-strategy.md#limitaciones-de-privacidad-que-deben-resolverse): no se pueden cumplir
algunas solicitudes de oposición, y el nombre automático de una pareja puede contener el nombre y los apellidos de un menor.

### Validación local

| Ejecución | Resultado |
| --- | --- |
| Vitest, suite completa | 106 archivos, 1043 pruebas, PASS |
| `legal:check` | PASS: 3 documentos, 46 504 bytes; 4 avisos sin cambios |
| `seo:check` y build de producción | PASS: 28 rutas y 53 URLs |
| PHP lint de `PurgeNotifications.php` | PASS |
| `git diff --check`, UTF-8, LF y espacios finales | PASS |
| Enlaces de los documentos modificados | PASS, salvo el ancla `#pendientes-tras-g05f`, rota desde antes y ajena al bloque |

Con autorización expresa se actualizaron la versión y la fecha de la política en `LegalPage.test.jsx`, con las mismas
aserciones, y un comentario obsoleto de `PurgeNotifications.php`. No se repitieron la regresión integral de backend ni Playwright.

## 6.D-G8 — Despliegue en producción y cierre de 6.D

**6.D cerrado el 2026-12-28: desplegado en producción y aceptado funcionalmente por Roberto.** Bloque documental,
sin repetir pruebas ni acceder a producción. Las evidencias son las comunicadas por Roberto y ChatGPT.

### Aceptación técnica

| Evidencia | Valor |
| --- | --- |
| Código validado | `4ca6f55` |
| Regresión integral, [6.D-G4](#6d-g4--validación-integral-definitiva) | 5706 pruebas de backend, 1043 de Vitest y 98 E2E: 6847, todas en verde |
| Cierre de la regresión | `76611d9` |
| Privacidad y preparación, [6.D-G7](#6d-g7--cierre-de-staging-y-preparación-de-producción) | `d7d767a` |
| Integración final en `develop` | `bd326c0` |
| Merge de producción | `fc64be712801b7bda03f35ce684d632b87d3f6c2` |

Entre `4ca6f55` y `fc64be7`, en `backend/` y `frontend/` solo cambian un comentario de `PurgeNotifications.php`, la
proyección legal generada y la prueba que fija su versión. Vitest se repitió completo con esos cambios. La
[auditoría 6.D-G2](#6d-g2--auditoría-global-independiente) conserva su NO-GO sobre `15fe500`; las correcciones posteriores
no lo convierten en una segunda auditoría.

### Producción

| Comprobación | Resultado |
| --- | --- |
| Copia previa | Snapshot `555f309f`, de menos de 24 horas, con el SHA-256 de su manifiesto y `restic check` sin errores |
| Railway y Vercel | SUCCESS y READY sobre `fc64be7`, en producción |
| Migraciones | Las tres aplicadas, en 217,99 ms en total. 67 aplicadas y ninguna pendiente |
| `deploy:check --allow-live-features` | 24 comprobaciones OK |
| Funcionamiento | Aceptación general de Roberto |

**Staging previo.** ChatGPT verificó con los conectores los despliegues del 28/12/2026 de
`bd326c0362c93317ba20f8ccea3e85b0f43f0b59`, ambos desde `develop`: Railway
`98ea6b03-d27d-4cda-a97f-b9d8270ad44c`, SUCCESS, y Vercel `dpl_5TvLfePW61X4z4W1odCiGifbTJDD`, READY. Confirman el
despliegue, no una validación funcional.

Identificadores, tiempos y pasos de producción en el
[registro del runbook](27-production-readiness-and-deployment-runbook.md#ejecución-del-28-de-diciembre-de-2026).

### Aceptación funcional

- **En local,** antes del despliegue: Roberto validó con sesiones independientes inscripciones, calendario, resultados,
  discrepancias, retiradas y lectura ([6.D.3-d](#6d3-d--consolidación-de-notificaciones-privadas)), y las novedades
  generales y su indicador ([6.D.4-b](#6d4-b--notificaciones-generales-en-la-campana) y
  [6.D.4-c](#6d4-c--indicador-de-novedades-pendientes)).
- **En producción:** aceptación general, sin un registro por recorrido.
- **Con el uso real:** no se crearon datos sintéticos. La generación de avisos personales por nuevos hechos deportivos
  se comprobará cuando ocurran.

### Límites de la evidencia

- No constan respuestas HTTP individuales, ni comprobaciones de foto, CORS real, `media.disk`, ubicación interna o logs.
  **G2-P3 queda aceptado de forma general, sin evidencia específica.**
- No se hizo una nueva restauración integral de la copia.
- El despliegue de `bd326c0` en staging está confirmado, pero no consta una validación funcional específica sobre él.
- No se ha comprobado la retención efectiva configurada en `backup-production`.

### Privacidad

Roberto ratificó expresamente, en representación del Club, los criterios R1 a R5, la política `1.3.0`, el riesgo
residual entre pestañas y el despliegue. **No hay revisión jurídica profesional.**

**Parejas con menores.** Roberto confirmó que una consulta en producción devolvió cero equipos con jugadores menores según su
fecha de nacimiento. No cubre a quien no la tenga registrada ni a las parejas futuras. El defecto que puede
formar un nombre con datos de un menor **no está corregido**.

Lo aplazado está en el [roadmap](06-roadmap.md#13-6d--sistema-general-de-correo-y-notificaciones).

## N1 — Editor de noticias por bloques

2026-12-29, en local, sobre `2b9bd71` con los cambios de N1 sin consolidar. MariaDB aislada 11.4.10.

| Comprobación | Resultado |
| --- | --- |
| Regresión dirigida de backend: Noticias, CMS, multimedia, backfill, colaboradores, foto, novedades y notificaciones | 1.537 pruebas y 20.139 aserciones, PASS |
| Playwright: Noticias, CMS, notificaciones y colaboradores | 12 / 12, PASS |
| Vitest y ESLint | 1.043 pruebas, PASS. Sin errores |
| Migración en la base de desarrollo | Aplicada solo la incremental. La noticia existente conserva la misma huella SHA-256 |

**Qué acreditan las pruebas nuevas:**

- `NewsBlocksMigrationTest`: las filas existentes no cambian, incluidas las eliminadas. La reversión se niega si hay
  noticias por bloques.
- `NewsBlockDocumentTest`: los siete tipos, límites, HTML y enlaces hostiles, y proyección con y sin texto.
- `AdminNewsBlockEditorTest`: guardado completo y atómico, versión desfasada con `409`, permisos y pertenencia de
  imágenes, compensación y limpieza, condiciones de publicación, y edición de una noticia publicada sin mover
  `published_at` ni duplicar novedades. También que las noticias de texto conservan su formulario.
- `e2e/news.spec.js`: escritura, formato, enlace, pegado sin HTML, subida de imagen, duplicado, orden con botones y
  arrastre, y conservación de todo lo escrito tras un guardado rechazado.

El alta desde el panel ya no crea noticias de texto. Las pruebas que la usaban crean ahora la noticia con la factoría y
suben la portada al editarla.

**Límites:** el editor solo se ha probado en Chromium. La galería y el documento enlazado tienen pruebas de servidor, no
de navegador. No se han probado `media_s3` ni un lector de pantalla. La regresión completa queda para N4.

### Aceptación manual de N1

El 2026-12-29 Roberto validó satisfactoriamente el editor administrativo en local y aprobó la experiencia editorial y el
diseño. Es una aceptación general: no consta un registro por recorrido, tipo de bloque ni navegador.

**Comprobado también:** la web actual muestra la proyección textual de `body`, sin formato enriquecido, enlaces activos,
imágenes interiores ni botones. Es el comportamiento esperado hasta N2, no un defecto de N1.

**Pendiente:**

- N2: representación pública de los bloques y entrega pública de las imágenes interiores;
- N3: vista previa y previsualización social;
- N4: regresión completa, auditoría global, staging con `media_s3` y producción;
- sin evidencia específica: otros navegadores y lector de pantalla.

## N2 — API y representación pública de las noticias por bloques

2026-12-29, en local, sobre `8016c61` con los cambios de N2 sin consolidar. MariaDB aislada 11.4.10.

| Comprobación | Resultado |
| --- | --- |
| Regresión dirigida de backend: Noticias, CMS, multimedia, colaboradores, foto, novedades, notificaciones, contacto y Escuela | 1.371 pruebas y 19.468 aserciones, PASS |
| Playwright: Noticias, CMS, notificaciones, Home y navegación, SEO y accesibilidad | 26 / 26, PASS |
| Vitest y ESLint | 1.078 pruebas, PASS. Sin errores |

**Qué acreditan las pruebas nuevas:**

- `PublicNewsBlocksApiTest`: orden y forma cerrada de los siete tipos, sin datos privados; listado sin cambios; una sola
  consulta en las noticias de texto y tres en las de bloques; y `404` de la imagen y sus variantes en borradores,
  programadas, eliminadas, ajenas y pendientes. También objetos ausentes o de otro prefijo, `503` saneado y S3 simulado.
- `newsBlocksContract.test.js`: contrato anterior sin `content_format`, bloques desconocidos o inválidos, imágenes con URL
  no estable y enlaces hostiles.
- `NewsBlocks.test.jsx`: representación de cada tipo, HTML mostrado como texto, imagen responsive y ampliación de galería.
- `e2e/news.spec.js`: creación en el panel con los siete tipos, `404` de la imagen antes de publicar, API, página pública,
  galería con teclado y 320 px sin desbordamiento.

La noticia de prueba que conserva Roberto se abrió solo para lectura, a 1280 y 390 px.

**Límites:** solo Chromium. No se han probado `media_s3` real ni un lector de pantalla. La regresión completa y la
auditoría quedan para N4.

### Aceptación manual de N2

El 2026-12-29 Roberto completó satisfactoriamente la validación manual de N2 en local. Es una aceptación general: no
consta un registro por recorrido, tipo de bloque ni navegador. N2 queda cerrado en local.

**Pendiente:** N3, sin autorizar; y N4, con la regresión completa, la auditoría global, staging con `media_s3` y
producción. Siguen sin evidencia específica otros navegadores y el lector de pantalla.

## N3 — Open Graph y previsualizaciones

2026-12-29, en local, sobre `977c33d` con los cambios de N3 sin consolidar. MariaDB aislada 11.4.10.

| Comprobación | Resultado |
| --- | --- |
| Regresión dirigida de backend: la misma selección que en N2 | 1.377 pruebas y 19.543 aserciones, PASS |
| Playwright: Noticias, CMS, Home y navegación, SEO y accesibilidad | 17 de 19 en la primera ejecución; los 2 restantes, PASS tras corregir las pruebas |
| Vitest y ESLint | 1.110 pruebas, PASS. Sin errores |
| `vercel build` local (CLI 69.10.0), en una copia y sin desplegar | PASS. El middleware se empaqueta y responde al invocarlo con respuestas simuladas |

Los dos fallos de Playwright eran de las pruebas: un localizador ambiguo y un
permiso de red local de Chromium. Tras corregirlos se repitió `news.spec.js`, 4 / 4; el resto no se repitió.
Una ejecución de Vitest simultánea a la suite de backend falló en dos pruebas por la carga: el límite de tiempo del
middleware, que ya no depende del reloj, y una de Escuela, ajena a N3, que pasó al repetirla.

**Qué acreditan las pruebas nuevas:**

- `NewsSocialPreviewTest`: JPEG de 1200 × 630 px y menos de 600 KB en ambos formatos, también con ruido y en vertical;
  portada original intacta; URL nueva y `404` de la anterior al sustituirla; `404` en borradores, programadas y
  eliminadas; `503` saneado; y vista previa solo para administradores, con el contenido escapado.
- `middleware.test.js`: metadatos de texto y bloques, escapado, y paso sin cambios con la API caída, lenta, inválida o sin
  configurar, y con noticias no públicas. Las cookies de la visita no llegan a la API.
- `assets.test.js`: etiquetas generales únicas en `index.html`, sin `og:url`; imagen general ligera y sin EXIF; y aviso si
  cambia el hero sin revisar su variante.
- `NewsSeo.test.jsx` y `e2e/news.spec.js`: React conserva las mismas etiquetas que el HTML inicial, sin duplicados, y las
  sustituye al navegar.

La vista previa y el editor se revisaron a 1280 y 390 px, sin desbordamiento.

**Límites:** el middleware no se ha ejecutado en Vercel; los E2E lo invocan directamente. Solo Chromium. No se han probado
`media_s3` real, WhatsApp ni Facebook. `npm audit --omit=dev` avisa de `axios`, `follow-redirects`, `react-router` y
`react-router-dom`, ya presentes antes de N3; el aviso que añadía la dependencia nueva, `cross-spawn`, se corrigió en el lock.

### Aceptación manual de N3

El 2026-12-29 Roberto validó satisfactoriamente las funcionalidades de N3 disponibles en el entorno local. Es una
aceptación general: no consta un registro por recorrido ni navegador. N3 queda cerrado en local. La aceptación no alcanza
al middleware en Vercel, que no se ejecuta en local.

**Pendiente de N4:**

- regresión integral;
- auditoría global independiente;
- revisión de los avisos de `npm audit`;
- funcionamiento real del middleware en Vercel
  ([procedimiento](27-production-readiness-and-deployment-runbook.md#comprobación-de-open-graph-en-vercel));
- entrega multimedia mediante S3 real;
- previsualizaciones en WhatsApp y Facebook;
- despliegue y aceptación en producción.

## N4.1 — Regresión integral y dependencias

2026-12-29, en local, sobre `5926cb1` con los cambios de N4.1 sin consolidar. PHP 8.2.32 con 256 MB, MariaDB aislada
11.4.10 y Laravel 12.69.0. **Resultado: PASS, GO técnico para N4.2,** pendiente de revisión. `Feature` 2 falló en su
primer intento y se aceptó al repetirla completa con el reloj del equipo estable.

### Ajustes y dependencias

- `frontend/middleware.js`: la petición de `index.html` usa la URL de la visita y rechaza redirecciones, con pruebas
  sobre servidores HTTP reales para `302` y `307`. Las pruebas fallan sin `redirect: 'error'`.
- Frontend: `axios`, `follow-redirects`, `react-router`, `vite`, `vitest` y transitivas, sin saltos de versión mayor.
- Backend: solo `composer.lock`. Symfony 7.4.27, Guzzle, Carbon, CommonMark, `email-validator` y otras. `composer.json` no
  cambia.

| Auditoría | Antes | Después |
| --- | --- | --- |
| `npm audit` | 16 avisos | 0 |
| `composer audit` | 106 avisos en 20 paquetes | 29, todos de `laravel/framework` |

### Regresión de backend

Según la [regla de particiones](#regresión-backend-completa-por-particiones), con el runner ordinario, los criterios
estrictos y `--log-events-verbose-text php://stdout`. `Feature` se divide en los primeros 123 y los 122 archivos
restantes de la lista de rutas ordenada con `LC_ALL=C`.

| Partición | Clases | PASS | Fallos | Omitidas | Aserciones | Pico (MiB) | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| Unit | 32 | 799 | 0 | 0 | 3.355 | 108,01 | 15,31 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 123 | 2.441 | 0 | 0 | 66.752 | 198,91 | 551,57 | `result=0 cleanup=0 gate=0` |
| Feature 2, segundo intento | 122 | 2.545 | 0 | 0 | 44.936 | 179,84 | 655,53 | `result=0 cleanup=0 gate=0` |
| **Total** | **277** | **5.785** | **0** | **0** | **115.043** | **198,91 máx.** | **1.222,41** | **PASS** |

El primer intento de `Feature` 2 no cuenta como evidencia: 2.543 PASS, 2 fallos y 44.890 aserciones, con `result=2
cleanup=0 gate=0`. `Unit` y `Feature` 1 no se repitieron, porque el código y las dependencias no cambiaron.

Las clases ejecutadas coinciden con los 277 archivos `*Test.php`, sin omisiones ni duplicidades.

### Fallos del primer intento de Feature 2

Los dos casos pasaron antes en las dos ejecuciones monoproceso descritas abajo. Después, los nueve casos de ambos métodos
pasaron en tres repeticiones aisladas (9 pruebas y 321 aserciones cada una). Esas repeticiones no convertían la partición
en válida, y por eso se repitió entera. Ni las pruebas, ni su soporte, ni el código que ejercitan cambian en el bloque N.

| Caso | Diagnóstico |
| --- | --- |
| `CupProtectedMutationConcurrencyTest::test_real_cup_lock_timeout_rolls_back_without_replay`, D08 | **Causa: salto del reloj de WSL2.** La espera de InnoDB, de 2 s, expiró con la prueba en 0,66 s monotónicos, antes de que el observador la viera. El worker registró el resultado a las 14:05:46,114 y el sistema un cambio de reloj a las 14:05:46,118. El rollback fue correcto. Materializa el riesgo N3 de [H-1](#e6-d07-d10-b1--h-1-reloj-monotónico-y-cierre-documental-conjunto) |
| `LeagueProvenanceMigrationTest::test_runner_stops_without_replay_when_killed_before_create_or_after_acknowledged_create`, observaciones antes de `CREATE` | **Causa probable, no demostrada:** `GET_LOCK` sin espera cuando MariaDB aún no ha liberado el bloqueo de una sesión anterior cerrada o eliminada. El mismo mensaje ya constaba en este documento, en otra variante de la prueba |

**Estado del reloj:** el sistema registró entre 122 y 207 cambios por hora durante la mañana. Dos mediciones de unos 50 s
dieron desfases de 7,2 y 3,6 s entre el reloj de pared y el monotónico. Roberto reinició WSL. Después no hubo ningún salto
en 240 s de medición previa ni durante `Feature` 2 y la E2E, vigiladas de principio a fin.

**Riesgo abierto:** no se ha corregido ninguna de las dos pruebas. Los saltos del reloj se
[resolvieron después](#incidencia-del-entorno-reloj-de-wsl-inestable) en el entorno local, y la causa del segundo fallo
sigue sin demostrarse. Antes de una regresión conviene comprobar el reloj con
`journalctl -b | grep "Clock change"`.

### Incidente de memoria

- **Desviación del procedimiento:** la primera regresión se lanzó por error en un único proceso, contra la regla de
  particiones. Agotó los 256 MB en `NewsSocialPreviewTest`, la clase 228 de 277. No cuenta como evidencia.
- **Diagnóstico:** la repetición con `MemoryProfileBootstrap` agotó la memoria en la misma clase, en
  `test_noisy_covers_stay_under_the_limit_and_portraits_are_not_cropped`. El proceso pasó de 73,9 a 231,5 MB repartidos
  entre muchas clases. Las diez de Noticias ejecutadas suman alrededor de 1 MB.
- **Prueba aislada:** 6 pruebas, 75 aserciones y un pico de 71,4 MB.
- **Producción:** sin indicios de impacto. Las operaciones de la imagen social alcanzan 43,2 MB con 1920 × 1920 px y
  liberan la memoria al repetirse. No se probó carga simultánea.
- **Límite:** no se midió la suite con las dependencias anteriores ni qué objetos quedan retenidos.
- La huella de memoria de la suite sigue siendo la [deuda no bloqueante](06-roadmap.md#calidad) ya registrada.

### Otras comprobaciones

| Comprobación | Resultado |
| --- | --- |
| Vitest y ESLint | 109 archivos y 1.112 pruebas, PASS. Sin errores |
| `npm ci` limpio, `deploy:build`, `knowledge:check` y `legal:check` | PASS |
| `vercel build` local (CLI 69.10.0), sin desplegar | PASS |
| Código de `main` sobre el esquema migrado | 58 pruebas y 853 aserciones, PASS |
| Frontend de `main` con la API nueva, y al revés | PASS |
| `composer validate --strict` | PASS |
| Playwright completo, 16 archivos | 101 / 101, PASS, en 5,1 min. Sin reintentos ni omisiones |

### Avisos de Laravel sin corregir

**Corregidos: Laravel 12.78.0 está en producción desde el 2026-12-31** ([M5](#m5--producción-y-cierre-del-mantenimiento)). Lo que sigue es la
evaluación en su fecha.

Evaluación de solo lectura de los 29 avisos de `laravel/framework` 12.69.0, versión que ya usa `main`: 5 aplicables,
4 potencialmente aplicables y 20 no aplicables. Es un análisis del código, sin pruebas de explotación.

- **Sin autenticación:** GHSA-8h64-cpq2-9h2g (alta, cuerpo JSON manipulado, antes de los límites de peticiones) y
  GHSA-cvfq-f547-rv2g (media, correos con dominios Unicode enormes). El efecto es la denegación de servicio.
- **Solo desde administración:** GHSA-c25c-x5r7-2v5m, GHSA-95r9-r7qm-3h5q y GHSA-jrc9-gpx2-4p3r.
- **El bloque N no añade exposición.** El informe técnico no exige actualizar antes de desplegarlo y recomienda un bloque
  independiente y prioritario justo después. La decisión corresponde a Roberto y ChatGPT.
- **Versión propuesta: 12.78.0.** La 12.77.0 corrige los 29 avisos, pero entre 12.73 y 12.77 un campo de texto puede ocultar
  un archivo homónimo a la validación.
- **Guarda del calendario:** desde 12.73.0 cambian `HasAttributes` y `GuardsAttributes`, y `ScheduleGenerationPrerequisites`
  bloquea la generación de Liga y Copa. Exige la reauditoría del
  [documento 39](39-competitive-history-deletion-guards.md#302-preflight-y-auditoría-del-grafo-real), nunca recalcular las
  huellas automáticamente.
- **Soporte:** PHP 8.2 deja de recibir correcciones de seguridad el 2026-12-31, y Laravel 12 el 2027-02-24.

### Límites de N4.1

- La E2E solo usa Chromium. El middleware se invoca directamente, no en Vercel.
- Sin probar: S3 real, WhatsApp, Facebook, otros navegadores y lector de pantalla.
- Los 29 avisos de Laravel siguen abiertos.
- N4.1 no sustituye la auditoría global independiente (N4.2).

## N4.2.1 — Corrección de los hallazgos de la auditoría

2026-12-29, en local, sobre `f84ec24`, con los cambios sin consolidar. Laravel 12.69.0, PHP 8.2 con 256 MB y MariaDB 11.4
aislada. Sin migraciones ni cambios de dependencias. Las correcciones se confirmaron después en el [cierre de N4.2](#n42--regresión-final-y-cierre). El
informe de la auditoría no está en el repositorio; los hallazgos proceden del encargo de N4.2.1.

| Hallazgo | Corrección | Evidencia |
| --- | --- | --- |
| **1. Lecturas públicas incoherentes.** Publicación, bloques e imágenes se leían en consultas separadas. Un guardado intermedio podía exponer un borrador | `PublishedNewsReader`, compartido por el detalle y las imágenes interiores: una transacción `REPEATABLE READ, READ ONLY`, cerrada antes de usar storage | `PublicNewsReadConsistencyTest` |
| **2. `body` demasiado largo para el frontend en producción.** El servidor contaba caracteres y aquel cuenta unidades UTF-16 | Límite de 20.000 unidades UTF-16, sin partir caracteres compuestos. Son 60.000 bytes como máximo y caben en la columna. Los bloques no cambian | `NewsBlockDocumentTest` y el contrato de `a426575` |
| **3. Puertos no válidos en los enlaces** | Solo de 1 a 65535, en `NewsBlockDocument` y `normalizeNewsLink` | `NewsBlockDocumentTest` y `newsBlocksContract.test.js` |
| **4. Cabeceras comprobadas con `HEAD`,** que el middleware no atiende | Un único `GET` guarda cabeceras y HTML | [Procedimiento](27-production-readiness-and-deployment-runbook.md#comprobación-de-open-graph-en-vercel), con el comando ensayado ante un servidor local |

**Concurrencia.** Al terminar una consulta concreta del lector, el servicio real guarda y confirma otra versión desde una
segunda conexión. No hay esperas ni depende del reloj. La sesión del lector usa `READ COMMITTED` por defecto, para probar
que el aislamiento no depende del servidor.

- Con el código anterior fallaron los ocho casos de mezcla: el detalle devolvía bloques del borrador o perdía la imagen, y
  la imagen pendiente citada por primera vez en un borrador se entregaba con `200`, en original y en variante.
- Con la corrección, el detalle devuelve íntegra la versión publicada, y la imagen pendiente responde `404`.
- El guardado se confirma con la lectura abierta y una espera máxima de 2 s: el lector no lo bloquea.
- Storage se consulta con la transacción cerrada.

**Compatibilidad.** El `body` generado antes y después de la corrección se pasó por el `newsContract.js` extraído de
`a426575`. ASCII, `ñ` y `界` se aceptaban y se aceptan. Emojis simples, familias, banderas y texto mixto se rechazaban
(de 22.857 a 32.766 unidades) y ahora se aceptan (19.999 o 20.000). Como control, 20.001 letras se rechazan.

| Comprobación | Resultado |
| --- | --- |
| Backend dirigido: Noticias, concurrencia, multimedia, contratos y Open Graph | 1.047 pruebas y 13.918 aserciones, PASS. `result=0 cleanup=0 gate=0` |
| Vitest completo | 109 archivos y 1.123 pruebas, PASS |
| ESLint y build, con `legal:check` y `seo:check` | PASS |
| Playwright: `news`, `seo-accessibility` y `mvp-smoke` | 33 / 33, PASS |

**Límites:**

- Una lectura iniciada antes de despublicar puede terminar entregando la versión que era pública, y una URL firmada de S3
  ya emitida sirve hasta que caduca.
- Las noticias por bloques ya guardadas en local conservan su `body` hasta el siguiente guardado. En staging y producción
  no hay ninguna: la migración no se ha aplicado.
- S3 real y el middleware en Vercel siguen sin probarse.
- La regresión completa de N4.1 no se ha repetido.
- El reloj de WSL volvió a registrar saltos durante la sesión. Hay que comprobarlo antes de la regresión final.

## N4.2 — Regresión final y cierre

2026-12-30, en local, sobre `e2a75f6` con el árbol limpio. Laravel 12.69.0, PHP 8.2 con 256 MB y MariaDB 11.4 aislada.
**Resultado: PASS. N4.2 cerrado, GO técnico para N4.3.**

La revisión independiente N4.2.2 confirmó sobre `e2a75f6` la resolución de los cuatro hallazgos de la auditoría, según el
encargo de cierre. Su informe no está en el repositorio.

### Resultados

Una única ejecución, sin repeticiones, con las [particiones](#regresión-backend-completa-por-particiones) y criterios de
N4.1. `Feature` se divide en los primeros 123 y los 123 archivos restantes de la lista ordenada con `LC_ALL=C`.

| Partición | Clases | PASS | Fallos | Omitidas | Aserciones | Pico (MiB) | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| Unit | 32 | 830 | 0 | 0 | 3.688 | 108,13 | 18,60 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 123 | 2.441 | 0 | 0 | 66.752 | 198,92 | 574,26 | `result=0 cleanup=0 gate=0` |
| Feature 2 | 123 | 2.558 | 0 | 0 | 45.020 | 180,29 | 651,82 | `result=0 cleanup=0 gate=0` |
| **Total** | **278** | **5.829** | **0** | **0** | **115.460** | **198,92 máx.** | **1.244,68** | **PASS** |

Las clases ejecutadas coinciden con los 278 archivos `*Test.php`, cada una exactamente una vez.

- **Playwright completo:** 101 / 101, PASS, en 5,0 min, sin reintentos ni omisiones.
- **Se conservan de [N4.2.1](#n421--corrección-de-los-hallazgos-de-la-auditoría):** Vitest, ESLint y build.
- **Se conservan de [N4.1](#n41--regresión-integral-y-dependencias):** `npm audit` y `composer audit`, porque las
  dependencias no han cambiado. Siguen abiertos los 29 avisos de Laravel.

### Incidencia del entorno: reloj de WSL inestable

**Resuelta el 2026-12-30, después de la regresión.** El reloj de pared de WSL saltaba hacia delante cada 32 o 33 s, también
tras reiniciar Windows. Roberto y ChatGPT autorizaron una única regresión en esas condiciones, con los saltos registrados.

**Causa probable:** dos sincronizaciones simultáneas, `systemd-timesyncd` y la implícita de Hyper-V. La primera frenaba el
reloj y la segunda lo adelantaba a saltos. No se ha reactivado el servicio para confirmarlo.
**Solución:** Roberto detuvo y deshabilitó `systemd-timesyncd.service` en su WSL y conservó la sincronización de Hyper-V. No
afecta a la configuración del proyecto.

| Medición | Duración | Saltos | Tamaño |
| --- | ---: | ---: | --- |
| Antes de reiniciar Windows | 60 y 90 s | 5 | 0,6 s |
| Después de reiniciar | 250 s | 8 | 0,9–1,15 s |
| Durante la regresión | 26 min | 49 | 1,07–1,81 s |
| Recién detenido el servicio | 302 s | 2, en los primeros 45 s | 2,21 y 1,52 s |
| Con el servicio deshabilitado | Unos 100 s, con la comprobación dirigida | 0 | — |

- **Relojes:** en la regresión, el monotónico ordinario avanzó un 4,5 % más despacio que el monotónico sin ajustes (71 s en
  26 min). Este último coincide con el contador de alta precisión de Windows, así que no hay indicios de un fallo del equipo.
- **Estado final:** con el servicio detenido, la diferencia entre WSL y Windows pasó de −1,85 s a menos de 1 ms, y ambos
  relojes monotónicos avanzan igual.

**Efecto en la regresión:**

- Los saltos se repartieron así: 0 en `Unit`, 19 en `Feature` 1, 20 en `Feature` 2 y 10 en la E2E.
- Un salto hacia delante solo acorta plazos. En las pruebas de concurrencia revisadas, agotar un plazo de reloj de pared
  produce un fallo explícito, no un PASS: exigen haber observado la espera o la barrera.
- Ningún salto coincidió con `PublicNewsReadConsistencyTest`, que además no depende de esperas.
- En `GameMatchResultRevisionMigrationTest`, un salto de 1,57 s cayó dentro del caso `league_generation_manifests
  global_read_lock`, que comprueba una espera de unos 5 s. La prueba duró unos 3,8 s una vez corregido el reloj lento, así
  que esa espera no quedó acreditada. Los otros cuatro casos equivalentes duraron unos 5,5 s, sin saltos.

**Comprobación dirigida final:** la clase `GameMatchResultRevisionMigrationTest`, repetida aislada sobre `e2a75f6` con el
reloj estable: 44 pruebas y 391 aserciones, PASS, `result=0 cleanup=0 gate=0`, sin saltos. En los cinco casos, `CREATE`
esperó 5,00 s y terminó con el error 1205 y un único intento; las pruebas duraron entre 5,26 y 5,29 s. **El caso pendiente
queda acreditado** y el resto de la regresión se conserva.

### Límites

- La E2E solo usa Chromium. Quedan para las etapas siguientes el middleware en Vercel, S3 real, WhatsApp y Facebook.
- Se mantienen los límites funcionales registrados en N4.2.1.

## N4.3 y N4.4 — Despliegue, aceptación y cierre

**Bloque N cerrado el 2026-12-30: desplegado en producción y aceptado por Roberto en staging y producción.** Bloque
documental, sin repetir pruebas ni acceder a los entornos remotos. La aceptación es la comunicada por Roberto. Las listas de
pendientes de los registros anteriores de N describen el estado en su fecha.

### Evidencias consolidadas

| Etapa | Commit | Evidencia |
| --- | --- | --- |
| Diseño (N0) | `2b9bd71` | [ADR-068](07-decisions.md#adr-068--noticias-por-bloques-y-open-graph-en-el-html-inicial) |
| Editor e imágenes (N1) | `8016c61` | [Pruebas](#n1--editor-de-noticias-por-bloques) y [aceptación local](#aceptación-manual-de-n1) |
| API y React (N2) | `977c33d` | [Pruebas](#n2--api-y-representación-pública-de-las-noticias-por-bloques) y [aceptación local](#aceptación-manual-de-n2) |
| Open Graph y vistas previas (N3) | `5926cb1` | [Pruebas](#n3--open-graph-y-previsualizaciones) y [aceptación local](#aceptación-manual-de-n3) |
| Regresión y dependencias (N4.1) | `f84ec24` | [Resultados](#n41--regresión-integral-y-dependencias) |
| Hallazgos de la auditoría (N4.2.1) | `e2a75f6` | [Cuatro corregidos](#n421--corrección-de-los-hallazgos-de-la-auditoría), confirmados en N4.2.2 |
| Regresión final (N4.2) | `63674a7` | [5.829 pruebas de backend y 101 E2E](#n42--regresión-final-y-cierre) sobre `e2a75f6`, con 1.123 de Vitest de N4.2.1 |
| Integración en `develop` | `3ff2693` | Mismo árbol que `main` |
| Producción | `52857f3` | Aceptación general de Roberto |

Entre `e2a75f6`, el código validado, y `52857f3` solo cambia documentación. La
[incidencia del reloj de WSL](#incidencia-del-entorno-reloj-de-wsl-inestable) quedó resuelta antes del despliegue.

### Alcance de la aceptación

Es una aceptación general de staging y producción, sin un registro por recorrido, tipo de bloque ni navegador.

| Comprobación | Acreditado | Sin evidencia específica |
| --- | --- | --- |
| Middleware de Open Graph | Pruebas con servidores HTTP y `vercel build` en local | Etiquetas servidas por Vercel en staging o producción |
| Imágenes en S3 | Pruebas con S3 simulado | Subida, entrega y limpieza con el bucket real |
| WhatsApp y Facebook | Etiquetas e imagen según el contrato | Vista previa real en cada plataforma |
| Despliegue | Commits integrados y aceptación de Roberto | Identificadores, copia previa, salida de la migración y `deploy:check` |
| Navegadores y accesibilidad | Chromium | Otros navegadores y lector de pantalla |

El [procedimiento de Vercel, WhatsApp y Facebook](27-production-readiness-and-deployment-runbook.md#comprobación-de-open-graph-en-vercel)
sigue vigente para acreditar esos puntos. Ninguno reabre el bloque.

### Continuidad

- Siguen abiertos los [29 avisos de Laravel](#avisos-de-laravel-sin-corregir). El bloque siguiente es el
  [mantenimiento tecnológico](06-roadmap.md#15-mantenimiento-tecnológico).
- Lo pendiente de N está en el [roadmap](06-roadmap.md#14-n--editor-de-noticias-por-bloques).

## M2.1 — PHP 8.5 y plataforma de construcción

2026-12-30, en local, sobre `cb7eeb7` con los cambios sin consolidar. Laravel 12.69.0 y MariaDB aislada 11.4.10.
**Resultado: PASS en las pruebas focales. Candidato local, sin desplegar y pendiente de revisión.** No sustituye la regresión
integral (M3). Decisión: [ADR-069](07-decisions.md#adr-069--mantenimiento-tecnológico-php-85-y-plataforma-de-construcción).

### Plataforma

Las [referencias y digests](13-docker-environment-isolation.md#imagen-de-php) se contrastaron con Docker Hub. Ambos índices
incluyen `amd64` y `arm64`; solo se ha construido y ejecutado `amd64`.

| Comprobación | Desarrollo y tests | Producción |
| --- | --- | --- |
| PHP CLI y FPM | 8.5.14 | 8.5.14 |
| Composer | 2.11.4 | Solo durante la construcción; ausente de la imagen final |
| Requisitos, `--lock` e instalados | Todos `success`, con desarrollo | Todos `success`, `--no-dev` |
| Paquetes iguales al lock | 127 | 92 |
| ICU, libzip y GD | 78.3, 1.12.1 y JPEG, WebP y FreeType | Iguales |
| Memoria y subidas | 256 MB, 10 y 12 MB | Iguales |
| OPcache | Activo, comprueba cambios | Activo, `validate_timestamps=0` |
| JIT | Desactivado, búfer 0 | Igual; confirmado también en FPM |

- **Arranque de producción:** sin red, con una clave desechable y sin base de datos. Las tres cachés se generaron, y `/up` y
  `/admin/login` respondieron `200`. PHP-FPM se ejecuta como `laravel`, puede escribir en `storage` y no en `app`.
- **Contexto de construcción:** copia de Git con los cuatro archivos modificados. Una primera imagen, hecha con los permisos
  `0600` del directorio de trabajo, respondía `500`. Git entrega esos archivos con `0644`.
- **Lock intacto:** `composer.json` y `composer.lock` conservan su contenido, y `vendor` no se ha reinstalado.
- **ICU sin cambios de alcance:** Alpine sigue incluyendo solo los datos en inglés, así que `NumberFormatter` con `es_ES`
  usa ese formato.

### Pruebas

Runner oficial, cuatro particiones en serie, con `--fail-on-warning --fail-on-empty-test-suite --fail-on-skipped`.

| Partición | Clases | PASS | Aserciones | Memoria máx. (MiB) | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| A. E6, PDO y guardas | 14 | 377 | 3.435 | 117,58 | 15,69 | `result=0 cleanup=0 gate=0` |
| B. Dominio, evidencias y autenticación | 27 | 585 | 4.689 | 119,71 | 82,38 | `result=0 cleanup=0 gate=0` |
| C. Carreras, locks y persistencia | 12 | 524 | 25.390 | 121,80 | 334,97 | `result=0 cleanup=0 gate=0` |
| D. Imágenes, media y PDF | 23 | 482 | 5.633 | 181,12 | 89,57 | `result=0 cleanup=0 gate=0` |
| **Total** | **76** | **1.968** | **39.147** | **181,12** | **522,61** | **PASS** |

Sin fallos, omisiones ni advertencias de PHPUnit. La memoria es la mayor registrada en los eventos de PHPUnit. **Corregida en
M2.2:** antes figuraba la del final de cada partición, con un máximo de 159,04.

- **A:** las nueve clases exigidas (`MonotonicDeadlineTest`, `ConcurrencyDeadlineCompatibilityTest`,
  `ScheduleGenerationPrerequisitesTest`, `CompetitionTransactionTest`, `CompetitionRootBoundaryTest`,
  `CompetitionAfterCommitTest`, `CompetitionServiceLifetimeTest`, `CompetitionRollbackAttributionTest` y
  `CompetitionCleanupOutcomeTest`), `CompetitionPdoDriverTest` (nueva) y las que usan dobles de PDO o atribuyen errores:
  `CompetitionStatementPreparedAttributionTest`, `CategoryDeletionDiagnosticsTest`, `CategoryProtectedDeletionTest` y
  `AncestorRaceClockTest`.
- **B:** generación y mutación protegida (`GenerateLeagueScheduleServiceTest`, `GenerateCupServiceTest`,
  `LeagueWeekendAllocatorTest`, `CupDrawFromOfficialLeagueTest`, `LeagueProtectedMutationTest`, `CupProtectedMutationTest`);
  oficialización e históricos v1 y v2 (`LeagueOfficializationTransactionTest`, `LeagueOfficialResultLifecycleTest`,
  `LeagueOfficialEvidenceV2Test`, `CupOfficialResultLifecycleTest`, `CupOfficialResultV2Test`, `CupOfficialSourceV2Test`,
  `OfficialResultSourceDigestTest`, `CupOfficialResultSourceDigestTest`, `OfficialResultIdentitySnapshotTest`,
  `HistoricalEvidenceClockTest`); serialización, fechas y rankings (`ResultRevisionCanonicalJsonTest`,
  `LeagueCompetitionSnapshotTest`, `CompetitionScheduleDateTimeContractTest`, `CompetitionScheduleDateTimeFormatterTest`,
  `PublicMatchResourceTest`, `RankingServicesTest`); y autenticación y despliegue (`SpaSessionAuthenticationTest`,
  `AdminActiveSessionTest`, `AdminLoginRateLimitingTest`, `ApiPasswordResetTest`, `ProductionReadinessTest`).
- **C:** `LeagueProtectedMutationConcurrencyTest`, `CupProtectedMutationConcurrencyTest`, `CupDrawConcurrencyTest`,
  `VenueOccupancyConcurrencyTest`, `MatchParticipantConcurrencyTest`, `OfficialResultConcurrencyTest`,
  `ResultRevisionConcurrencyTest`, `AncestorPhysicalConcurrencyTest`, `CategoryDestructiveWriterConcurrencyTest`,
  `PublicNewsReadConsistencyTest`, `GameMatchResultRevisionMigrationTest` y `LeagueProvenanceMigrationTest`. Estas dos últimas y
  `CupProtectedMutationConcurrencyTest` tuvieron incidencias en N4.
- **D:** las 15 clases de `Unit/Media`, `CompetitionImageTest`, `NewsSocialPreviewTest`, `ProfilePhotoLifecycleTest`,
  `ResponsiveUploadLifecycleTest`, `ResponsiveMediaTransactionTest`, `MediaStorageProbeTest`,
  `CategoryCompetitionPdfRendererTest` y `CategoryCompetitionPdfExportTest`.

### PDO y guardas

| Garantía | Evidencia con MariaDB real |
| --- | --- |
| Clase de la conexión | `Pdo\Mysql`. E6 usa la misma instancia para leer y escribir |
| Identidad física y lógica | El mismo `CONNECTION_ID()` antes, durante y después. Laravel recupera su conexión original |
| `READ COMMITTED` | `INNODB_TRX` lo muestra en la transacción abierta, observada desde otra sesión. La sesión conserva `REPEATABLE READ` |
| Transacciones y callbacks ajenos | Un callback propio, ejecutado una vez, y gestor vacío al terminar. `CompetitionTransactionTest` y `CompetitionAfterCommitTest` cubren los rechazos |
| Cardinalidad y atribución de errores | Partición A y las mutaciones protegidas de B y C, sin cambios en sus expectativas |
| Dobles | Los que extienden `PDO` y los simulados funcionan sin modificarlos |
| Calendario | Huellas originales. Pasan los casos que admiten el grafo y los que rechazan alteraciones |

Las cuatro primeras filas las acredita `CompetitionPdoDriverTest` (18 aserciones), añadida porque ninguna prueba comprobaba
la clase de la conexión ni el aislamiento visto por el servidor. Tras un ajuste de estilo se repitió aislada, PASS.

### Reloj

`systemd-timesyncd` inactivo y deshabilitado. Los 76 cambios de reloj del arranque terminan a las 06:31:35, poco después de
detener el servicio. En 240 s de medición previa y durante las cuatro particiones no hubo saltos: la diferencia máxima entre
el reloj de pared y el monotónico fue inferior a 0,1 ms.

### Incidencias, deprecaciones y límites

- **Ejecución rechazada por la guarda.** Un contenedor auxiliar creado desde la imagen de tests heredó la etiqueta del
  proyecto y la guarda impidió empezar. No llegó a ejecutarse PHPUnit. Se recuperó con `reconcile --expected` sobre la sesión
  propia, terminada y sin recursos ([regla](13-docker-environment-isolation.md#imagen-de-php)).
- **Deprecaciones de PHP 8.5:** ninguna al analizar los 1.142 archivos PHP del backend, al cargar unas 7.200 clases de la
  aplicación y sus dependencias, ni al generar un PDF e imágenes. Ese análisis no detecta métodos obsoletos. **Corregido en
  M2.2:** el registro solo citaba una prueba, pero también hay un uso
  [en código de producción](#deprecaciones-de-php-85). Laravel silencia estos avisos durante PHPUnit, así que las particiones no
  descartan otros en ejecución.
- Los [29 avisos de Laravel](#avisos-de-laravel-sin-corregir) seguían abiertos. Los corrige [M2.2](#m22--laravel-12780).
- **Sin probar:** regresión integral, Playwright, construcción en Railway, `arm64`, S3 real y carga simultánea.
- Los paquetes de Alpine no están fijados, y el identificador de la imagen puede variar entre construcciones.

## M2.2 — Laravel 12.78.0

2026-12-30, en local, sobre `dfe21ca` con los cambios sin consolidar. PHP 8.5.14, Composer 2.11.4 y MariaDB aislada 11.4.
**Resultado: candidato apto para M3, no desplegable.** Las guardas conservan las huellas originales y bloquean la generación de
calendarios hasta reauditarlas. Las pruebas son focales y **E6 no está revalidada**.
Decisión: [ADR-069](07-decisions.md#adr-069--mantenimiento-tecnológico-php-85-y-plataforma-de-construcción).

### Dependencias y plataforma

| Comprobación | Resultado |
| --- | --- |
| Alcance | Solo `laravel/framework`, de 12.69.0 a 12.78.0. `composer.json` no cambia. Sin altas, bajas ni archivos de proveedores publicados |
| Paquetes iguales al lock | 127 en desarrollo y 92 en la imagen de producción |
| Requisitos de plataforma | Todos `success`, desde el lock y sobre lo instalado, en desarrollo y en producción |
| `composer audit --locked` | De 29 avisos a 0, sin paquetes abandonados |
| Imagen de producción | Construida desde una copia de Git con el lock nuevo. Sin red ni base de datos: tres cachés generadas y `200` en `/up` y `/admin/login` |
| Datos privados en la imagen | Ninguno: `storage/app` solo contiene sus `.gitignore`, y no hay `.env`, pruebas ni Composer |
| Contenedor de desarrollo | Recreado con PHP 8.5.14. La base conserva sus 71 tablas con las mismas sumas de control. Responden la API pública y el acceso de administración |

### Archivos protegidos

De los 38 archivos con huella cambian los dos previstos en M1 y ninguno más:

- **`HasAttributes`:** al resolver una relación anidada durante una carga anticipada, conserva sus restricciones. Además,
  `asDecimal` rechaza exponentes mayores que 1.000.
- **`GuardsAttributes`:** `isGuarded` también compara las claves normalizadas.

Cambian además archivos sin huella que recorre la generación y que M3 debe revisar: `Relation` (nuevo estado estático de
restricciones), `Eloquent\Builder`, `QueriesRelationships`, `BelongsToMany` y `Query\Builder` (operadores nulos y formas de dos
argumentos). En `Connection` solo cambia un comentario, así que `CompetitionConnection` hereda el mismo código.

### Rechazo seguro

Prueba temporal con MariaDB real, ejecutada con el runner y retirada después. No se conserva porque M3 la invalidará.

| Operación | Servicio | Blade |
| --- | --- | --- |
| D07, primera generación y regeneración | Rechazada | Rechazada |
| D08, primera generación y reemplazo | Rechazada | Rechazada |
| D09, borrado de Copa | Rechazada | Rechazada |
| D10, final y tercer puesto | Rechazada | Rechazada |

En todos los casos hay 0 `BEGIN`, 0 `COMMIT`, 0 `ROLLBACK` y ninguna escritura, y todas las tablas conservan sus filas y sumas de
control. El servicio devuelve `not_started`, causado por «El framework del grafo de calendario requiere reauditoría». Blade
muestra que el cambio no se ha iniciado.

**El bloqueo es más amplio que D07–D10.** También afecta a las altas y bajas de participantes y equipos en una categoría con
calendario de Liga, porque lo regeneran. Se comprobó en la baja desde Blade y el alta por API: tampoco escriben, pero **responden
`500`**, ya que sus controladores no traducen este rechazo. Es un comportamiento anterior a M2.2 que la actualización deja a la vista.

### Pruebas

Las cuatro particiones de M2.1 y una quinta, en serie y con las mismas opciones del runner.

| Partición | PASS | Rechazo de la guarda | Aserciones | Memoria máx. (MiB) | Duración (s) |
| --- | ---: | ---: | ---: | ---: | ---: |
| A. E6, PDO y guardas | 362 | 15 | 3.394 | 117,84 | 17,30 |
| B. Dominio, evidencias y autenticación | 319 | 266 | 2.326 | 132,34 | 30,15 |
| C. Carreras, locks y persistencia | 296 | 228 | 10.457 | 127,75 | 262,48 |
| D. Imágenes, media y PDF | 482 | 0 | 5.633 | 181,35 | 90,15 |
| E. Administración, permisos, validación, borrados y archivos | 859 | 26 | 7.812 | 166,88 | 57,89 |
| **Total** | **2.318** | **535** | **29.622** | **181,35** | **457,97** |

`cleanup=0 gate=0` en todas. D termina con `result=0` y las demás con `result=2` por los rechazos. Sin omisiones ni advertencias de
PHPUnit. `CompetitionOperationExceptionsTest` pasa antes y después de actualizar.

**Los 535 fallos se atribuyen a la guarda; no se ha detectado ninguna regresión ajena:**

- 485 muestran su mensaje o el punto exacto donde se invoca.
- 45 solo muestran el error de E6 o el aviso de cambio no iniciado, en llamadas a los mismos generadores.
- 5 de `VenueOccupancyConcurrencyTest` agotan la espera de una barrera. Al ejecutar aparte su worker, los tres generadores
  terminan con `not_started` y 0 `BEGIN` antes de alcanzarla.

**Sin cobertura efectiva hasta M3,** porque sus fixtures generan el calendario con el servicio real: `CupProtectedMutationTest`,
`CupProtectedMutationConcurrencyTest`, `LeagueProtectedMutationConcurrencyTest`, `CupDrawConcurrencyTest` y
`OfficialResultConcurrencyTest` fallan completas. También casi todas las de generación y mutación de Liga y Copa, y gran parte de la
oficialización y las evidencias v2.

**E6 sin bloquear:** pasan las otras 13 clases de A, incluidas las de transacción, callbacks, atribución de errores y PDO, y los
borrados D01–D06 de A, C y E, salvo los casos que necesitan generar un calendario.

**Cambios de Laravel con efecto en Galotxas:**

- **Archivos y texto con el mismo nombre:** si una petición envía ambos, se rechaza con `422`. Comprobado en la foto de perfil.
- **Sesión:** el acceso guarda ya el resumen de la contraseña, con el formato que espera Sanctum. Pasan
  `SpaSessionAuthenticationTest`, `AdminActiveSessionTest` y las pruebas de revocación.

**Reloj:** `systemd-timesyncd` sigue inactivo. Sin saltos ni retrocesos en los 240 s previos ni durante las cinco particiones; el
mayor desvío fue de 0,11 ms.

### Deprecaciones de PHP 8.5

- **Producción:** `DeletionFailureDiagnostics.php:15` usa `SplObjectStorage::contains()`. Interviene al diagnosticar un borrado fallido
  de categoría, temporada o campeonato. El resultado es correcto y el canal de deprecaciones está desactivado por defecto.
- **Solo en pruebas:** `contains()` y `attach()` en `CompetitionOperationExceptionsTest`, e `imagedestroy()` en `ResponsiveImageFixtures` e
  `ImageNormalizerTest`.
- **Sin corregir,** conforme al alcance. Conviene sustituir la de producción por `offsetExists()` antes de cambiar a una versión de
  PHP que retire el método.

### Incidencias y límites

- **`vendor` con archivos de `root`:** `composer install` como usuario 1000 no pudo reemplazar `laravel/framework`, instalado antes como
  `root`. Se instaló desde el lock con el usuario del contenedor, sin cambiar permisos. El comando de `backend/README.md`, que usa
  `--user`, fallará mientras se conserve esa propiedad. **Resuelto en [M3](#m3--revalidación-de-e6-y-regresión-integral).**
- **Sin probar:** regresión integral, Playwright, construcción en Railway, `arm64` y S3 real.

## M3 — Revalidación de E6 y regresión integral

2026-12-30, en local, sobre `ec16e8b` con los cambios de M3 sin consolidar. PHP 8.5.14, Laravel 12.78.0, 256 MB y MariaDB aislada
11.4. **Resultado: PASS. Las garantías de E6 se conservan en local y el candidato es apto para la auditoría independiente (M4).** Sin desplegar.
[Revalidación de las guardas](39-competitive-history-deletion-guards.md#m3--revalidación-sobre-laravel-12780).

### Cambios

- **Código:** las dos huellas de `ScheduleGenerationPrerequisites` y `offsetExists()` en `DeletionFailureDiagnostics`.
- **Pruebas:** deprecaciones de `CompetitionOperationExceptionsTest`, `ImageNormalizerTest` y `ResponsiveImageFixtures`; un caso nuevo en
  `ScheduleGenerationPrerequisitesTest` (cada huella por separado) y otro en `LeagueProvenanceOperationalTest` (altas y bajas por
  HTTP con calendario); y `FrameworkInputHardeningTest`, nueva.
- **Equivalencia de `offsetExists()`:** mismo resultado que `contains()` en cinco grafos de excepciones, con referencias repetidas y
  fallos de limpieza, y sin avisos de deprecación.

### Regresión de backend

Según la [regla de particiones](#regresión-backend-completa-por-particiones), con el runner y los criterios estrictos de N4.2.
`Feature` se divide en los primeros 123 y los 125 archivos restantes de la lista ordenada con `LC_ALL=C`.

| Partición | Clases | PASS | Fallos | Omitidas | Aserciones | Memoria máx. (MiB) | Memoria final (MiB) | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| Unit | 32 | 830 | 0 | 0 | 3.688 | 109,40 | 68,49 | 16,24 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 123 | 2.438 | 0 | 0 | 66.748 | 201,82 | 168,02 | 577,94 | `result=0 cleanup=0 gate=0` |
| Feature 2 | 125 | 2.573 | 0 | 0 | 45.223 | 186,55 | 186,55 | 662,25 | `result=0 cleanup=0 gate=0` |
| **Total** | **280** | **5.841** | **0** | **0** | **115.659** | **201,82** | — | **1.256,43** | **PASS** |

La memoria máxima es la mayor registrada en los eventos de PHPUnit, no la del final. Las clases ejecutadas coinciden con los 280
archivos `*Test.php`, cada una exactamente una vez, sin advertencias.

**Diferencias con [N4.2](#n42--regresión-final-y-cierre)** (278 clases, 5.829 pruebas y 115.460 aserciones):

| Origen | Clases | Pruebas | Aserciones |
| --- | ---: | ---: | ---: |
| `CompetitionPdoDriverTest` (M2.1) | +1 | +1 | +18 |
| `FrameworkInputHardeningTest` | +1 | +9 | +43 |
| Cada huella por separado | — | +1 | +116 |
| Altas y bajas por HTTP | — | +1 | +22 |
| **Total** | **+2** | **+12** | **+199** |

**Los 535 rechazos de M2.2 pasan todos,** cotejados uno a uno por identificador. No se ha excluido ninguna prueba ni ha cambiado
ninguna expectativa.

### Otras comprobaciones

| Comprobación | Resultado |
| --- | --- |
| Vitest y ESLint | 109 archivos y 1.123 pruebas, PASS. Sin errores |
| `npm ci` limpio, `deploy:build`, `knowledge:check` y `legal:check` | PASS |
| Playwright completo, 16 archivos | 101 / 101, PASS, en 5,1 min. Sin reintentos ni omisiones |
| `npm audit` y `composer audit` (lock e instalado) | 0 avisos |
| Requisitos de plataforma, lock e instalado | Todos `success`, en desarrollo y en producción |
| Paquetes iguales al lock | 127 en desarrollo y 92 en producción |
| Reloj | Sin saltos ni retrocesos en los 26 min de `Feature` y Playwright, ni durante `Unit`. Desvío máximo, 0,12 ms |

### Seguridad

`FrameworkInputHardeningTest` fija las entradas que Laravel 12.69.0 no acotaba y que alcanzan rutas de Galotxas:

- **JSON con claves muy anidadas, sin cuenta:** `413`. Sobre la imagen de producción, en 0,02 s y con el servicio operativo después.
- **Correos enormes con dominio Unicode:** `422` en acceso, registro, recuperación y contacto.
- **Listas grandes, duplicadas o con claves inválidas:** acotadas y rechazadas.
- **Archivo y texto con el mismo nombre:** `422`.
- **Proxy:** conserva HTTPS y descarta un `X-Forwarded-Prefix` hostil.

**Sobre la imagen de producción,** sin red ni base de datos: cookies `Secure`, formularios con HTTPS y token, `419` sin CSRF, y todas
las vistas Blade compiladas y válidas. La sesión, la revocación, los límites de peticiones, las subidas y el almacenamiento los cubren
sus clases en la regresión.

### Incidencias y límites

- **`vendor`:** se cambió solo la propiedad de sus 6.214 entradas de `root`, sin tocar contenido ni permisos. `composer install` con
  `--user` vuelve a funcionar ([procedimiento](13-docker-environment-isolation.md#imagen-de-php)).
- **Exponentes extremos en niveles escolares:** Laravel corta el cálculo y responde `500`, sin escribir. Solo se alcanza con una
  petición manipulada desde administración.
- **Equipo sin el campo `name`:** responde `500` y revierte. El formulario siempre lo envía. Es anterior a este bloque.
- **Rechazo de la guarda en altas y bajas:** sigue respondiendo `500` ([deuda](06-roadmap.md#15-mantenimiento-tecnológico)).
- **Sin probar:** construcción en Railway, `arm64`, S3 real, carga simultánea y navegadores distintos de Chromium.

## M4 — Auditoría, staging y corrección del redondeo

2026-12-30. **M4.1:** auditoría independiente de `dd7395f`, GO sin hallazgos bloqueantes. Los hallazgos H01, H02, H03 y H06 quedan como
[deuda](06-roadmap.md#15-mantenimiento-tecnológico).

### M4.2 — Primer despliegue en staging

Publicado en `develop` con el merge `c7ec0b6`, con el mismo árbol que `dd7395f`. Verificación de solo lectura:

- **Plataforma:** construcción en Railway correcta, PHP 8.5.14, Laravel 12.78.0, las nueve extensiones, requisitos en `success` y
  `deploy:check` en OK. Sin migraciones pendientes.
- **Datos:** 63 tablas, 12 resultados oficiales y 15 rankings internos iguales que antes. **53 de 56 respuestas de la API, idénticas.**
- **Sesiones:** las tres abiertas antes del despliegue se conservaron. Las pruebas manuales de continuidad fueron satisfactorias según Roberto.
- **Diferencia:** los rankings de un campeonato, de su temporada y el histórico mostraban 1,72 en vez de 1,73 y 0,7762 en vez de 0,7763.

**Este candidato no se aceptó.** D01–D10 no se iniciaron con él.

### M4.3 — Diagnóstico

Desde PHP 8.4, `round()` y `number_format()` ya no corrigen el error binario antes de redondear. Los valores exactos son 69/40 = 1,725 y
621/800 = 0,77625, dos empates. De 934 valores de staging contrastados con el cálculo exacto, PHP 8.2 no fallaba en ninguno y PHP 8.5, en 8.
Solo afectaba a lo mostrado: puntos internos, posiciones y resultados oficiales no cambiaron.

**La regresión de M3 no lo detectó:** ninguna prueba cubría un empate exacto en el redondeo.

### M4.3-R — Corrección

[ADR-070](07-decisions.md#adr-070--redondeo-de-presentación-en-los-rankings-agregados): `RankingDisplayRounding`, usada en dos Resources y tres vistas
Blade. No cambian los servicios de cálculo, las guardas E6, la base de datos, las dependencias ni el frontend.

- **`RankingDisplayRoundingTest`, nueva, 51 pruebas:** empates, valores contiguos, ceros, límites, los 16 pares de multiplicador y peso, y la escala. Los
  valores esperados son literales. Falla si cambia un factor vigente.
- **`RankingServicesTest`, un caso nuevo:** reproduce los dos valores reales y comprueba API y panel, el orden y los puntos internos sin redondear.
- **Pruebas eficaces:** con el `round()` anterior fallan 6, y con un redondeo previo a cuatro decimales, 9.
- **Datos de staging:** aplicada a los puntos guardados de las tres respuestas distintas, la clase recupera las huellas exactas anteriores al
  despliegue, en PHP 8.2 y en 8.5.

### Regresión del candidato

Sobre `dd7395f` con M4.3-R sin consolidar. Mismo runner, particiones y criterios que en M3.

| Partición | Clases | PASS | Fallos | Omitidas | Aserciones | Memoria máx. (MiB) | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| Unit | 33 | 881 | 0 | 0 | 3.803 | 109,50 | 15,36 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 123 | 2.438 | 0 | 0 | 66.748 | 201,82 | 572,87 | `result=0 cleanup=0 gate=0` |
| Feature 2 | 125 | 2.574 | 0 | 0 | 45.245 | 186,66 | 663,31 | `result=0 cleanup=0 gate=0` |
| **Total** | **281** | **5.893** | **0** | **0** | **115.796** | **201,82** | **1.251,54** | **PASS** |

Las 281 clases se ejecutan una sola vez, sin advertencias. La diferencia con M3, 52 pruebas y 137 aserciones más, corresponde a la clase nueva
(51 y 115) y al caso de `RankingServicesTest` (1 y 22). Ninguna expectativa anterior ha cambiado. El reloj no tuvo saltos.

| Comprobación | Resultado |
| --- | --- |
| Vitest y ESLint | 109 archivos y 1.123 pruebas, PASS. Sin errores |
| `npm run build` y `knowledge:check` | PASS |
| Playwright completo, 16 archivos | 101 / 101, PASS, en 5,1 min. Sin reintentos ni omisiones |
| `npm audit` y `composer audit` (lock e instalado) | 0 avisos |
| Requisitos de plataforma del lock | Todos `success` |
| Guardas E6 y diez vectores deportivos | PASS, dentro de la regresión, sin cambios en código, huellas ni fixtures |

**Contenido probado:** árbol Git de `backend` `43ecdc83cc50e8150ab95240d28c96df57840352` y de `frontend` `6c5b11cab0f369e711b8c11fd1e759661c9f4815`,
calculados antes y después de la ejecución. Tras consolidar, `git rev-parse HEAD:backend` debe devolver el primero. Los registros completos se
conservan fuera del repositorio, con sus SHA-256.

### Límites

- Esta regresión es local. La aceptación en staging figura en el [apartado siguiente](#m43--aceptación-funcional-en-staging).
- **Doble redondeo en React:** la media por partido llega con cuatro decimales y se muestra con dos. Puede diferir en una centésima del panel a
  partir de 50 partidos por jugador. En staging, el máximo es 11 y no afecta a ningún valor.
- **Orden de empates exactos:** sigue dependiendo de la suma en coma flotante. [Mejora pendiente](06-roadmap.md#precisión-fija-en-puntuaciones-ponderadas).

## M4.3 — Aceptación funcional en staging

2026-12-30. **Resultado: PASS. Aceptación en staging cerrada, con GO para preparar M5**, que se cerró
[al día siguiente](#m5--producción-y-cierre-del-mantenimiento).

### Candidato

`175651d`, publicado en `develop` y desplegado en Railway (`e2cf6ba4`) y Vercel. Árbol de `backend` `43ecdc83…`, de `frontend` `6c5b11ca…`: los mismos
de la regresión anterior. PHP 8.5.14, Laravel 12.78.0, 68 migraciones y ninguna pendiente. Tras desplegar, las 56 respuestas de la API recuperaron la
referencia tomada con PHP 8.2.

### Método

Un navegador recorrió por HTTPS los formularios reales del panel, la API con sesión de la SPA y la web. No hubo SQL de escritura, seeders, migraciones ni
restauraciones. Roberto creó en el panel la única cuenta de administrador temporal. El recorrido se ensayó antes en una base desechable, salvo las vistas de React.

255 comprobaciones registradas, todas correctas, y 18 de 18 en la acción `evidence` de `acceptance-scenario.php`, que solo lee.

### D01–D10

| Operación | Admitido | Rechazado |
| --- | --- | --- |
| D01 y D02, categoría | Vacía, en el panel y por API (`204`) | Con resultado oficial y con historia de archivo. API: `409`, `401` sin sesión y `404` inexistente |
| D03 y D04, campeonato | Vacío, en el panel y por API (`204`) | Con resultado oficial y con historia de archivo. API: `409` y `401` |
| D05 y D06, temporada | Vacía, en el panel y por API (`204`) | Con historia. API: `409` y `401` |
| D07, Liga | Generar, regenerar intacta y con otra categoría archivada | Con resultados y con historia de archivo |
| D08, Copa | Generar y regenerar intacta | Sin Liga oficial, con dos parejas y con semifinales jugadas |
| D09, Copa | Eliminar intacta y volver a generar | Con semifinales jugadas |
| D10, finales y tercer puesto | Generar y regenerar intactas | Con la final jugada y con una retirada en el tercer puesto |

También se comprobó:

- **Altas y bajas con calendario:** en individual, 6 → 10 → 6 partidos; en dobles, 3 → 6 → 3. Con resultados, la composición queda cerrada.
- **Resultados:** introducción por una jugadora, discrepancia de la rival, revisión en el panel y vuelta al calendario.
- **Retiradas:** individual, de pareja y de Copa, con dos incidencias resueltas y una previsualización caducada rechazada.
- **Oficialización y reapertura:** Liga y Copa, con la versión 1 reabierta y la 2 vigente. Sin motivo o con Copa generada, se rechaza.
- **Archivo:** archivar, rechazar un alta y reactivar.

### Infraestructura, medios y rankings

- **HTTPS y sesión:** redirección a HTTPS, cookies `Secure`, CORS limitado a la web de staging y URLs correctas aunque se envíen otros `X-Forwarded-Proto` o
  `X-Forwarded-Host`. La continuidad y la revocación de sesiones se probaron antes, tras el primer despliegue.
- **`X-Forwarded-Prefix`:** Railway lo deja pasar, y un prefijo inocuo aparece en las URLs de esa respuesta. No se ha encontrado efecto en caché: las
  respuestas con URLs llevan `no-store` o `private`, y la caché de la aplicación no guarda ninguna. Tampoco se guardan en la base de datos, salvo la última URL
  visitada, que Laravel conserva en la sesión de quien envía la cabecera. Aceptado provisionalmente como observación no bloqueante.
- **S3:** noticia por bloques con portada, imagen interior, variantes y tarjeta social; URLs firmadas de 300 s; borrador oculto; reemplazo y borrado, con `404`
  posterior en todas las direcciones. La foto privada solo la recibe su titular.
- **Rankings:** Blade, React y API coinciden, con 1,73 y 0,7763 (0,78 con dos decimales).

### Integridad posterior

| Referencia | Resultado |
| --- | --- |
| Filas preexistentes, con huella por fila | 867 iguales, ninguna alterada ni ausente. La referencia tenía 868: la restante es la cuenta de administrador temporal, que solo cambió al desactivarla |
| Resultados oficiales anteriores | 12, iguales |
| Rankings internos de categoría y campeonato | 15, iguales |
| Respuestas públicas de la API, tras ocultar lo sintético | 56 de 56, idénticas |
| Medios en S3 | 33 objetos, idénticos |
| Vistas de rankings, antes y después | Cinco idénticas. El histórico del panel añade seis jugadoras de prueba y conserva las filas originales |

Las filas de cachés y sesiones, que cambian con el uso, quedan fuera de la comparación.

### Datos sintéticos

- **Eliminados desde la aplicación:** la categoría, el campeonato y la temporada vacíos, en el panel y por API, los medios y la foto. La noticia queda como borrado
  lógico, que es el comportamiento normal.
- **Conservados por diseño:** temporadas 8 y 10, campeonatos 14–16, 18 y 19, categorías 25–28, 30 y 31, con el prefijo `[M4-1]`, y ocho jugadoras. E6 protege su
  historia: también rechazó borrar las categorías 30 y 31, que solo tienen el calendario intacto. **No restaurar ni borrar por SQL.**
- **Ocultos y desactivados:** las dos temporadas no son públicas (`404` en la API) y las ocho cuentas están inactivas y sin sesiones.
- Los 89 avisos internos fueron solo para esas jugadoras.
- **Administrador temporal:** Roberto desactivó `admin@m4.example.test` en el panel. Comprobado después en modo lectura: cuenta inactiva y sus 18 sesiones revocadas.
  Ninguna de las nueve cuentas de M4 está activa ni conserva sesiones o tokens. La comparación final repitió los resultados anteriores.
- **Cuentas de prueba anteriores a M4:** siguen activas 28 con dominios de prueba, sin sesiones ni tokens y sin rol de administrador. 15 son de G0.5e. Este
  bloque no las creó ni las ha modificado.

### Observaciones de la aceptación

- **Consultas lentas en staging:** entre 4 y 225 ms por consulta, con medianas de 9 a 32 ms. Aplicación y base de datos están en la misma región y MariaDB no tenía
  carga apreciable ni consultas lentas. **La causa no está determinada**, y no hay medidas comparables anteriores a la actualización.
- **Muchas consultas en el detalle de categoría:** unas 600 con 15 partidos, porque repite lecturas por partido. El bloque no ha modificado ese código. Con la
  latencia anterior, la página tardó entre 2 y 26 s.
- **Una espera agotada:** al oficializar con incidencias, el navegador de prueba superó sus 30 s. Antes de seguir se comprobó que el servidor había respondido en 9,4 s
  y que no había cambiado ninguna fila. La operación se repitió y se rechazó, como estaba previsto. No hubo respuestas `5xx` en los registros consultados.
- **Alta admitida por API (`201`) en una categoría con calendario:** es inscribir a un participante, no crear una cuenta. No se probó en staging. Exige una inscripción sin participante, un estado que el panel no permite crear en individual. La cubre
  `LeagueProvenanceOperationalTest` en local. En staging se comprobó el `422`, sin cambios en la Liga.
- La API no envía `Strict-Transport-Security`; la web, sí. No bloquea.

## M5 — Producción y cierre del mantenimiento

**Bloque cerrado. Desplegado en producción y aceptado por Roberto el 2026-12-31, a las 06:09 CET.** La verificación técnica fue de solo lectura. No se
repitió la regresión: los árboles desplegados son los de la [regresión del candidato](#regresión-del-candidato), 5.893 pruebas de backend, 1.123 de
Vitest y 101 de Playwright.

### Identidad

| Elemento | Valor |
| --- | --- |
| Commit en `main` | `53f3cc27c7b0b1d8964f0d320b40c0a9c05c3b9e`, con el mismo árbol completo que `develop` en `beba664` |
| Árbol de `backend` | `43ecdc83cc50e8150ab95240d28c96df57840352` |
| Árbol de `frontend` | `6c5b11cab0f369e711b8c11fd1e759661c9f4815`, sin cambios respecto al anterior |
| Railway | `e076c74a-cb6d-401e-a376-2d3a70bcb1b8`, SUCCESS, activo desde las 06:03 CET |
| Vercel | Publicado desde el mismo commit, según el estado registrado en GitHub |
| Versión sustituida | Railway `5023abed-53dd-42c1-b51e-bb3b18cfef21`, de `52857f3`, con PHP 8.2.37 y Laravel 12.69.0 |

### Copia previa

Verificada por Roberto antes del despliegue. Repositorio Restic `65327d40`, snapshot `b9a55c96`, de `2026-12-31T03:03:24Z`, posterior a la última
migración. El SHA-256 del volcado coincide con el del manifiesto y `restic check` terminó con `no errors were found`. Contiene 202 medios, 5.754.666 bytes.
Entre la copia y el despliegue no cambió ningún dato deportivo ni editorial. No se hizo una nueva restauración.

SHA-256 del volcado: `df65898595857a8d1095adc1be3ea4e81f54ebfba354dab24f82dbfd34cd1b4c`.

### Comprobaciones

La referencia se tomó el día 30 y se repitió el 31 a las 05:56 CET, antes de integrar. Se comparó tras desplegar y otra vez después de las pruebas manuales.

| Comprobación | Resultado |
| --- | --- |
| Runtime | PHP 8.5.14 en CLI y FPM, Laravel 12.78.0, requisitos en `success`, las nueve extensiones, 256 MB y JIT desactivado |
| Salud | `deploy:check`, 24 comprobaciones OK. 68 migraciones aplicadas y ninguna pendiente |
| Datos, con huella por fila | 2.184 filas iguales, ninguna nueva ni alterada. Excluye cachés y sesiones |
| Resultados oficiales | 18, iguales e íntegros: 9 de Liga y 9 de Copa, todos v1 |
| Rankings internos y respuestas de la API | 10 y 59, iguales |
| Medios en S3 | 202 objetos, iguales |
| ADR-070 | 390 valores contrastados con la regla exacta, sin diferencias. Ningún empate exacto ni caso de doble redondeo |
| Cuentas y límite de correo | 84 cuentas válidas. El correo más largo ocupa 35 bytes, y el límite es de 254 |

**Aceptación manual de Roberto:** satisfactoria, incluida la continuidad de las sesiones abiertas antes del despliegue. Es una aceptación general, sin un
registro por recorrido. Los registros muestran una salida y una entrada correctas en la web y en el panel.

### Rendimiento

Mismo método antes y después, sin carga añadida. Las dos primeras filas se miden dentro del contenedor.

| Medida | PHP 8.2 y Laravel 12.69.0 | PHP 8.5 y Laravel 12.78.0 |
| --- | --- | --- |
| Consulta mínima, mediana de 40 | 0,97–1,12 ms | 0,79–0,82 ms |
| Detalle de una categoría con 49 partidos | 0,86–1,15 s, 641 consultas | 0,79–0,94 s, 641 consultas |
| Ranking histórico por la API, desde fuera | 0,24–0,28 s, más una lectura de 1,27 s | 0,26–0,30 s |

- **No hay indicios de empeoramiento,** pero son pocas muestras y no demuestran una mejora.
- **Consultas del detalle:** en las categorías con resultados oficiales v1, 12 por partido más 53. En staging, con el mismo número de partidos y los
  resultados reabiertos, son 1.323.
- **La latencia de staging no aparece en producción.** Su causa sigue sin determinar.
- **Lecturas aisladas de 1,0 a 1,4 s:** en rutas que suelen tardar menos de 0,3 s, con la versión anterior y con la nueva. Sin causa determinada.

### Límites

- **Observación: seis minutos y 245 peticiones,** incluidas las de la propia verificación. No hubo respuestas `5xx` ni excepciones. Hubo dos `499`, canceladas
  por el navegador. **No demuestra estabilidad a largo plazo.** El [seguimiento](06-roadmap.md#seguimiento-tras-el-cierre) está en el roadmap.
- **D01–D10 no se han ejecutado en producción,** ni otra operación deportiva. Se acreditan en local y en staging
  ([niveles](39-competitive-history-deletion-guards.md#m5--aceptación-de-nivel-4-del-candidato)).
- **El alta admitida por API en una categoría con calendario** solo está acreditada en local.
- **La vuelta a la versión anterior** estaba disponible, pero no se ensayó.
- **Sesiones guardadas:** pasaron de 7 a 2 al desplegar. Es compatible con la limpieza de sesiones caducadas, aunque no se registró su antigüedad.

Las evidencias se conservan fuera del repositorio, en `~/galotxas-ventanas/m5-prod`, con sus SHA-256.

## A1 — Archivo de categorías con reportes ya resueltos

2026-12-31, en local, sobre `e6469a5` con los cambios sin consolidar. Corrección funcional independiente del mantenimiento tecnológico, que sigue cerrado.
**Resultado: PASS.** Aceptado el mismo día en [staging](#a2--aceptación-del-archivo-de-categorías-en-staging) y en
[producción](#a3--producción-y-cierre-del-archivo-de-categorías).

### Defecto

En producción, Juvenil tenía la Liga y la Copa oficiales y todos sus partidos validados, pero el archivo la rechazaba por reportes pendientes o
conflictos. `CategoryArchiveService` miraba solo el estado del reporte, desde la implementación de DM-2 (`e275fd5`), sin tener en cuenta que un resultado
validado ya lo resuelve.

Diagnóstico de solo lectura en producción (`53f3cc2`), el mismo día:

| Dato | Valor |
| --- | --- |
| Categorías bloqueadas | 7 de 9 |
| Reportes que bloqueaban | 21, de 20 partidos, todos `validated` |
| Reportes en `submitted` | 19: la organización validó el partido con un solo reporte |
| Reportes en `conflict` | 2, de una discrepancia resuelta |
| Tanteo oficial distinto del reportado | 7 de los 19 partidos con un solo reporte, siempre con el mismo ganador |
| Revisiones de resultado | Ninguna: los partidos son anteriores al diario |

Ningún mecanismo ordinario los cerraba: la resolución de conflictos exige `under_review` y la de incidencias rechaza los partidos validados.

### Corrección

El criterio excluye los reportes de partidos `validated`. Se conservan la exclusión de los cerrados por incidencia y las demás precondiciones, bloqueos y
huella. Sin cambios de esquema, datos, frontend ni guardas E6. [Regla](40-category-administrative-archive.md#reportes-históricos-y-trabajo-pendiente).

### Pruebas

En `CategoryArchiveTest`, con diez casos nuevos y dos pruebas ampliadas. Antes de corregir el servicio, 14 de sus 32 casos fallaban por este bloqueo.

| Garantía | Prueba |
| --- | --- |
| Archivo tras resolver una discrepancia o validar con un reporte `submitted`. La huella previsualizada es la confirmada, y solo cambian la categoría y el evento | `test_a_validated_result_settles_its_historical_reports` |
| Reportes sin diario y con otro tanteo, con y sin Liga y Copa oficiales. Evidencias y ranking intactos | `test_archive_preserves_validated_results_and_official_aggregates_exactly`, ampliada |
| Rechazo si el partido deja de estar validado (`scheduled`, `postponed`, `cancelled`, `submitted` o `under_review`), también con la huella anterior y con otro partido resuelto en la categoría | `test_results_and_reports_without_a_validated_result_still_block` |
| Una reprogramación abierta sigue bloqueando con el resultado validado | `test_open_rescheduling_and_conflict_block_archive`, ampliada |
| Reportes sin resultado: bloquean hasta cerrarlos como incidencia | `test_reports_closed_as_an_incident_remain_settled_without_a_result` |

Las 72 clases relacionadas (archivo, oficialización, resultados, retiradas, incidencias, rankings e histórico competitivo) pasan: 1.975 pruebas y 73.773
aserciones, `result=0 cleanup=0 gate=0`.

### Regresión de backend

Según la [regla de particiones](#regresión-backend-completa-por-particiones), con el runner, los criterios y las listas de la
[regresión del candidato](#regresión-del-candidato). PHP 8.5.14, 256 MB y MariaDB aislada 11.4.

| Partición | Clases | PASS | Fallos | Omitidas | Aserciones | Memoria máx. (MiB) | Duración (s) | Gate |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | --- |
| Unit | 33 | 881 | 0 | 0 | 3.803 | 109,50 | 15,55 | `result=0 cleanup=0 gate=0` |
| Feature 1 | 123 | 2.448 | 0 | 0 | 66.962 | 202,09 | 576,41 | `result=0 cleanup=0 gate=0` |
| Feature 2 | 125 | 2.574 | 0 | 0 | 45.245 | 186,67 | 664,37 | `result=0 cleanup=0 gate=0` |
| **Total** | **281** | **5.903** | **0** | **0** | **116.010** | **202,09** | **1.256,33** | **PASS** |

Las 281 clases se ejecutan una sola vez, sin advertencias. Las 10 pruebas y 214 aserciones más que en M4 están en `Feature` 1, la partición de
`CategoryArchiveTest`. `php -l` y Pint, PASS en los dos archivos. No se repitieron Vitest ni Playwright, porque el frontend no cambia.

**Contenido probado:** árbol Git de `backend` `e7b2f0d5cef9bef5408429146be86772ae0d4a12`, igual antes y después. Tras consolidar,
`git rev-parse HEAD:backend` debe devolverlo.

### Límites

- Los casos usan datos sintéticos. El comportamiento con los datos reales se acredita en [A3](#a3--producción-y-cierre-del-archivo-de-categorías).
- Los partidos anulados por una retirada (`legacy_annulled`) con reportes sin cerrar siguen impidiendo el archivo, como antes. En producción no hay ninguno.

## A2 — Aceptación del archivo de categorías en staging

2026-12-31. **Resultado: PASS. GO para producción**, donde se aceptó en [A3](#a3--producción-y-cierre-del-archivo-de-categorías).
Todas las comprobaciones fueron de solo lectura: no se archivó ninguna
categoría ni se crearon datos. No se repitió la regresión, porque el árbol desplegado es el probado en [A1](#a1--archivo-de-categorías-con-reportes-ya-resueltos).

### Identidad

| Elemento | Valor |
| --- | --- |
| Commit en `develop` | `764fb2e0b56706b7736a376fa08c286ae9168fc9`, fusión de `df000e6` con el mismo árbol completo que el candidato |
| Árbol de `backend` | `e7b2f0d5cef9bef5408429146be86772ae0d4a12`, el de la regresión de A1 |
| Árbol de `frontend` | `6c5b11cab0f369e711b8c11fd1e759661c9f4815`, sin cambios |
| Railway | `888056d3-863d-4410-a28d-6df957d45e00`, SUCCESS. Sustituye a `e2cf6ba4`, de `175651d` |
| Vercel | Staging, publicado desde el mismo commit según GitHub. El proyecto de producción omitió la compilación, como corresponde |
| Runtime | PHP 8.5.14 y Laravel 12.78.0. `deploy:check` correcto, 68 migraciones y ninguna pendiente |

### Método

Una sonda ejecutó `CategoryArchiveService::preview` en el contenedor, para archivar y para reactivar, en las 14 categorías. MariaDB rechaza los `SELECT … FOR UPDATE`
de la previsualización en una sesión `READ ONLY`. Por eso se usó una lista blanca de consultas de lectura, que también hereda la conexión E6, y se comprobaron los
contadores de la sesión: ninguna inserción, modificación ni borrado. Las previsiones se fijaron antes de desplegar.

### Previsualizaciones de archivo

| Categoría | Antes | Después |
| --- | --- | --- |
| 2, Profesional. Tres partidos validados con reportes en `conflict` | Bloqueada por reportes | Sin impedimentos |
| 25, `[M4-1]` Liga y Copa. Un partido validado con reportes en `conflict` y una reserva protegida | Bloqueada por reportes y por la reserva del partido 984 | Bloqueada solo por la reserva |
| 19, `[G05E-1]` Liga y Copa. Reserva protegida y dos incidencias cerradas | Bloqueada solo por la reserva | Igual, con la misma huella |
| Las otras 11 | Sin impedimentos | Igual, con la misma huella |

En las 14, la huella de la reactivación es la misma. La de archivo solo cambia en las categorías 2 y 25, porque incluye los impedimentos.

### Integridad

| Referencia de staging | Resultado |
| --- | --- |
| Filas, con huella por fila y sin cachés ni sesiones | 1.272 iguales, ninguna nueva ni alterada |
| Resultados oficiales, reportes y revisiones | 17, 102 y 52, iguales |
| Rankings internos y respuestas de la API | 26 y 56, iguales |
| Medios en S3 | 33 objetos, iguales |
| Registros tras desplegar | Sin errores, excepciones ni respuestas `5xx`. Solo cubren los primeros minutos y las peticiones de la verificación |

**Producción, sin cambios durante A2:** seguía en `53f3cc2`, con el despliegue `e076c74a` y el servicio anterior. Frente al cierre de M5, 2.183 filas son
iguales. Las únicas diferencias son la categoría 1 y su evento, por el archivo administrativo de Primera a las 07:22 UTC, anterior a A1.

### Nivel de acreditación

| Caso | Local | Staging |
| --- | --- | --- |
| Reportes `conflict` de un partido validado no bloquean | Sí | Sí, en dos categorías |
| Reportes `submitted` de un partido validado no bloquean | Sí | Sin datos |
| Una reserva protegida por un resultado oficial bloquea | Sí | Sí, en dos categorías |
| Los reportes y solicitudes cerrados como incidencia no bloquean | Sí | Sí |
| Un partido `submitted` o `under_review` bloquea | Sí | Sin datos |
| Los reportes sin cerrar de un partido no validado bloquean | Sí | Sin datos |
| Una reprogramación abierta bloquea | Sí | Sin datos |
| Confirmar el archivo conserva reportes, resultados, evidencias y rankings | Sí | No ejecutado con A1 |
| Una huella caducada se rechaza | Sí | No ejecutado con A1 |

«Sin datos» significa que staging no contiene ese caso, no que haya fallado. Roberto dio por suficiente la cobertura local y no autorizó crear datos.

### Límites

- En producción, 19 de los 21 reportes que bloqueaban están en `submitted`, el caso sin datos en staging. Se acreditó
  después en [A3](#a3--producción-y-cierre-del-archivo-de-categorías).
- La previsualización se comprobó con el servicio. No se abrió la pantalla del panel, que A1 no modifica.

Las evidencias se conservan fuera del repositorio, en `~/galotxas-ventanas/a2-staging`, con sus SHA-256.

## A3 — Producción y cierre del archivo de categorías

**Bloque cerrado. Desplegado en producción y aceptado por Roberto el 2026-12-31.** Archivó desde el panel las ocho categorías que seguían activas, incluidas
las siete que el defecto bloqueaba. La verificación técnica fue de solo lectura. No se repitió la regresión, porque el árbol de `backend` es el probado en
[A1](#a1--archivo-de-categorías-con-reportes-ya-resueltos) y aceptado en [A2](#a2--aceptación-del-archivo-de-categorías-en-staging).

### Identidad

| Elemento | Valor |
| --- | --- |
| Commit en `main` | `5d0f4abb5551914c42d72bffa0228216df6e0710`, con el mismo árbol completo que `develop` en `d48526f`: `f67453160b43aff92058d9dcaf27a193531f8146` |
| Cambios desde lo aceptado en staging (`764fb2e`) | Solo documentación |
| Árbol de `backend` | `e7b2f0d5cef9bef5408429146be86772ae0d4a12`, el de A1 y A2. El servicio desplegado tiene la huella prevista |
| Árbol de `frontend` | `6c5b11cab0f369e711b8c11fd1e759661c9f4815`, sin cambios |
| Railway | `2bbbe607-1c53-4113-b4dd-09a9db3aca51`, SUCCESS, activo desde las 12:09 UTC. Sustituye a `e076c74a`, de `53f3cc2` |
| Vercel | Producción, publicado desde el mismo commit según GitHub |
| Runtime | PHP 8.5.14 y Laravel 12.78.0. 68 migraciones y ninguna pendiente. `deploy:check --allow-live-features` correcto; `/up` y la web responden `200` |

### Momentos de la comprobación

| Hora UTC del día 31 | Hecho |
| --- | --- |
| 07:22 | Roberto archiva Primera, con el servicio anterior. No tenía reportes sin cerrar |
| 12:05 | Referencia de A3.1: datos, API, medios y previsualizaciones de las nueve categorías, con el servicio anterior |
| 12:09 | Se activa el despliegue de A1 |
| 14:32–14:35 | Roberto archiva las otras ocho categorías |
| 14:43 | Verificación final, comparada con la referencia de las 12:05 |

**No hay una toma entre el despliegue y el archivo.** Las siete categorías no se previsualizaron por separado con el servicio nuevo antes de archivarlas, así que
la comparación abarca el despliegue y el archivo juntos. Lo que acredita la corrección es el propio archivo: el servicio repite la inspección al confirmar y
rechaza la operación si queda algún impedimento.

### Archivo de las categorías

| Categoría | Reportes sin cerrar | A las 12:05 | Archivada (UTC) |
| --- | ---: | --- | --- |
| 1, Primera | 0 | Ya archivada | 07:22:23 |
| 2, Segunda | 2 | Bloqueada por reportes | 14:33:23 |
| 3, Tercera | 3 | Bloqueada por reportes | 14:34:14 |
| 4, Cuarta | 2 | Bloqueada por reportes | 14:34:39 |
| 5, Quinta | 2 | Bloqueada por reportes | 14:35:05 |
| 6, Primera Femenina | 2 | Bloqueada por reportes | 14:32:55 |
| 7, Juvenil | 5, dos de ellos en `conflict` | Bloqueada por reportes | 14:32:30 |
| 8, Sexta | 5 | Bloqueada por reportes | 14:35:33 |
| 9, Segunda Femenina | 0 | Sin impedimentos | 14:33:43 |

- **Eventos:** nueve, uno por categoría, todos de archivo y con operaciones distintas. La misma cuenta administradora firma los nueve. Cada fecha coincide con
  `archived_at`, y todos tienen motivo y huella.
- **Reportes históricos:** los 21, de 20 partidos `validated`, siguen igual: 19 en `submitted` y 2 en `conflict`.
- **Reservas:** ninguna liberada.
- **Reactivación:** la previsualización no muestra impedimentos en ninguna de las nueve. No se ejecutó.
- **Segunda Femenina:** la huella confirmada es la que se previsualizó a las 12:05, con el servicio anterior.

### Integridad

| Referencia de las 12:05 UTC | Resultado |
| --- | --- |
| 2.185 filas, con huella por fila y sin cachés ni sesiones | 2.177 iguales. Las otras 8 son las categorías archivadas |
| Las 8 categorías modificadas | Solo cambia `archived_at`: al anularlo, cada fila recupera su huella anterior |
| Filas nuevas | 8, los eventos de archivo |
| Resultados oficiales, reportes y partidos | 18, 565 y 347, iguales |
| Revisiones de resultado | Ninguna, antes y después |
| Rankings internos | 10, iguales |
| API | 59 respuestas `200`. 49 iguales y 10 distintas, solo por `archived_at`: las ocho categorías, `/championships` y `/championships/1` |
| Medios en S3 | 202 objetos, iguales |
| Registros, de 12:09 a 14:44 UTC | Sin errores, excepciones ni respuestas `5xx`. Incluyen el archivo de las ocho categorías y las peticiones de la verificación |

No hay ninguna diferencia sin explicar.

### Nivel de acreditación

| Caso | Local | Staging | Producción |
| --- | --- | --- | --- |
| Reportes `submitted` de un partido validado no bloquean | Sí | Sin datos | Sí, 19 reportes en siete categorías |
| Reportes `conflict` de un partido validado no bloquean | Sí | Sí | Sí, en Juvenil |
| Confirmar el archivo conserva reportes, resultados, evidencias y rankings | Sí | No ejecutado con A1 | Sí, en ocho categorías |
| Una reserva protegida por un resultado oficial bloquea | Sí | Sí | Sin datos |
| Los reportes y solicitudes cerrados como incidencia no bloquean | Sí | Sí | Sin datos |
| Un partido `submitted` o `under_review` bloquea | Sí | Sin datos | Sin datos |
| Los reportes sin cerrar de un partido no validado bloquean | Sí | Sin datos | Sin datos |
| Una reprogramación abierta bloquea | Sí | Sin datos | Sin datos |
| Una huella caducada se rechaza | Sí | No ejecutado con A1 | No ejecutado |

### Límites

- **Los impedimentos legítimos no se han comprobado en producción,** porque ninguna categoría los tenía. Se acreditan en local y, en parte, en staging.
- **La aceptación de Roberto es general,** sin un registro por pantalla.
- **La vuelta a la versión anterior** estaba disponible, pero no se ensayó.
- **La copia `b9a55c96` es anterior a los nueve archivos.**
  [Recuperación](27-production-readiness-and-deployment-runbook.md#corrección-del-archivo-de-categorías-a3).

### Observación de rendimiento

Roberto percibe entre 3 y 5 segundos desde que pulsa «Ver» hasta que aparece el detalle de una categoría en el panel. **Pendiente de diagnóstico.** No se atribuye
a A1 ni es una regresión acreditada: no hay una medida anterior equivalente, y en este bloque no se hicieron mediciones.

En [M5](#rendimiento), una categoría con 49 partidos hizo 641 consultas y tardó entre 0,79 y 0,94 s; las tres últimas muestras, entre 0,80 y 0,84 s. Se
midió dentro del contenedor, sin red ni navegador, así que no es comparable con lo que percibe Roberto. Se estudiará en un
[bloque propio](06-roadmap.md#17-rendimiento-general).

Las evidencias se conservan fuera del repositorio, en `~/galotxas-ventanas/a3-prod`, con sus SHA-256.
