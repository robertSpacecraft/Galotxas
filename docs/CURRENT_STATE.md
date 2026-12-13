# Estado actual para traspaso entre agentes

## Propósito

Este archivo describe únicamente el estado de traspaso vigente. No es arquitectura, no es roadmap y no sustituye a la documentación técnica.

Es el punto de entrada de cualquier agente que inicie un bloque nuevo o tome el relevo de otro.

Es deliberadamente mutable: se actualiza al cerrar cada bloque.

## Fuente de verdad

Si este archivo entra en conflicto con el código o con un documento técnico específico, prevalecen esas fuentes más concretas y actuales, y este archivo debe corregirse.

No debe contener secretos, credenciales, identificadores de infraestructura, rutas personales, detalles de cuota o contexto de agentes, ni relatos históricos extensos. El historial pertenece a `06-roadmap.md`, `07-decisions.md` y `CHANGELOG.md`.

## Línea de trabajo actual

**Retiradas de jugadores — SAN-3C. B2 NOT_VALIDATED / E6 NOT_VALIDATED.**
Se ha retirado el perfil B2 del host. CONTEXT-FIX2, readiness R1–R5 y S1-R2
quedan en la [custodia histórica](13-docker-environment-isolation.md#custodia-histórica-del-perfil-b2-del-host).
READINESS terminó en **NO-GO** y S1-R2 permanece **NOT_RUN**. Los dictámenes
estáticos conservan su alcance original y los identificadores consumidos
quedan cerrados.

La prioridad es completar G0.3, G0.4 y G0.5. La estrategia de validación
operacional sigue pendiente. Se priorizará el entorno local si acredita
aislamiento efectivo. La VM queda aplazada como alternativa. Se mantienen
HIGH-1, W2/P-2 o equivalente y la cobertura pendiente de D08–D10.

## Antecedentes

**B2-TEST-P2-DOC-CLOSE — P2-C-REVIEW: GO STATIC (2026-12-07).** Dictamen de
Claude facilitado por el usuario; informe íntegro no localizado, sin SHA
atribuido. **P2-A/P2-B/P2-C/N1/N2 CLOSED estático; P2 preparado para checkpoint
local NOT VALIDATED.** Procedencia, observaciones no bloqueantes, custodia e
inventario en [doc13 §29 cierre P2](13-docker-environment-isolation.md#b2-test-p2-doc-close--go-static-para-checkpoint-local-not-validated).
41 sintéticos, preflight operacional y PHPUnit/MariaDB **NOT_RUN**; HIGH-1
pendiente de cualificación operacional. **GO para checkpoint local NOT VALIDATED;
NO-GO operacional / LOCAL ONLY / NOT DEPLOYABLE.** No declara aislamiento probado
operacionalmente. Solo cuatro documentos actualizados; mismos siete modificados,
índice vacío, gate/código/pruebas intactos respecto a la entrada. Sin commit ni
checkpoint limpio de traspaso; checkpoint a cargo del usuario. Persisten A0-R,
W2/P-2 y B3–B5; no se autorizan merge, despliegues ni nuevas ejecuciones.
Los registros siguientes son históricos.

**B2-TEST-P2-C — corregida estáticamente, pendiente de revisión diferencial
limitada a P2-C (2026-12-07).** Baseline `368c308`, mismos siete modificados e
índice vacío. P2-FIX-REVIEW según dictamen aportado, sin informe íntegro
localizado: **GO STATIC; P2-A/P2-B/N1/N2 CLOSED estático**. Observación terminal
antes del rechazo, incertidumbre de aplicación separada y logs revalidados,
sin retirada ni pérdida de clasificación/79 ante fallos secundarios. Análisis:
[doc13 §29 P2-C](13-docker-environment-isolation.md#b2-test-p2-c--evidencia-ante-terminación-anómala-sin-retirada).
41 sintéticos preparados **NOT_RUN**; HIGH-1 sin cualificación operacional;
preflight operacional y PHPUnit/MariaDB **NOT_RUN**; B2 funcional **NOT VALIDATED**.
**GO para revisión diferencial de P2-C; NO-GO operacional / LOCAL ONLY / NOT
DEPLOYABLE.** Delta: host, sintéticos y cuatro documentos; runner/gate y demás
archivos protegidos intactos. Sin Composer/vendor, índice cambiado, commit ni
checkpoint limpio. Persisten A0-R, W2/P-2, B3–B5 y las restricciones de ejecución,
merge y despliegues. Registros siguientes históricos.

**B2-TEST-P2-FIX — P2-A/P2-B corregidos estáticamente (2026-12-07).** Baseline
`feature/withdrawals-e6-cup-b2 @ 368c308`, siete modificados e índice vacío.
P2-REVIEW de Claude según hallazgos aportados, sin informe íntegro localizado:
**N2 CLOSED estático; N1 PARTIAL hasta revisión diferencial de P2-B**. Todo exit
host/app superior a 128 recibe tratamiento conservador; recibos previos no
habilitan retirada. P2-A exige cleanup exacto en guard/helper. Fuente y contrato:
[doc13 §29 P2-FIX](13-docker-environment-isolation.md#b2-test-p2-fix--p2-a-y-p2-b-corregidos-pendientes-de-auditoría-diferencial).
40 sintéticos preparados **NOT_RUN**; preflight operacional y PHPUnit/MariaDB
**NOT_RUN**. HIGH-1 sin cualificación operacional; B2 funcional **NOT VALIDATED**.
**GO para auditoría diferencial final; NO-GO operacional / LOCAL ONLY / NOT
DEPLOYABLE.** Mismos siete archivos modificados, sin nuevos ni índice cambiado;
gate/guard/helper/Compose/Dockerfile y código deportivo intactos. Sin Composer,
vendor, commit ni checkpoint limpio de traspaso. A0-R, W2/P-2, B3–B5, ejecución,
merge y despliegues mantienen sus restricciones. Registros siguientes históricos.

**B2-TEST-P2 — N1/N2 corregidos estáticamente (2026-12-07).** Baseline
`feature/withdrawals-e6-cup-b2 @ 368c308`, árbol e índice limpios a la entrada.
Pendiente auditoría diferencial de Claude: exits host 129/130/137/143 bloquean
disposición/retirada incluso con recibo terminal; write/flush fallidos de
stderr conservan `IntegrityUnknown` y exit 79. Contrato, fuentes y límites en
[doc13 §29 P2](13-docker-environment-isolation.md#b2-test-p2--n1-y-n2-corregidos-estáticamente).
38 sintéticos preparados **NOT_RUN**; preflight operacional y PHPUnit/MariaDB
**NOT_RUN**. HIGH-1 sin cualificación operacional. **GO para auditoría
diferencial; NO-GO operacional / LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.**
Solo runner, host, sintéticos y cuatro documentos: siete archivos modificados,
sin nuevos, índice intacto. Gate/guard/helper/Compose/Dockerfile y código
deportivo intactos; sin Composer ni vendor provisionado. Sin commit ni
checkpoint limpio de traspaso; checkpoint a cargo del usuario. Persisten los
bloqueos A0-R/HIGH-1, W2/P-2, B3–B5, PHPUnit/MariaDB, merge y despliegues.
Los registros siguientes conservan el estado histórico de bloques anteriores.

**B2-TEST-P1-CHECKPOINT-DOC — FIX2-REVIEW: GO STATIC (2026-12-07).**
GO STATIC para checkpoint local **NOT VALIDATED / LOCAL ONLY / NOT DEPLOYABLE**,
según dictamen y hallazgos facilitados por el usuario. **F1/F2/F3 y M2 CLOSED
estático; N1/N2 OPEN; NO-GO operacional.** N1: señales solo a Python deben
tratarse como interrupción conservadora sin retirada automática. N2: proteger
stderr ante doble fallo de diagnóstico preservando `IntegrityUnknown`.
Ambos deben corregirse antes de cualificación operacional, no necesariamente
antes de sintéticos aislados y expresamente autorizados; aquí no se ejecutan.
34 sintéticos, preflight operacional y PHPUnit/MariaDB **NOT_RUN**; HIGH-1
pendiente de cualificación operacional. Fuente, límites y hashes N3 íntegros:
[doc13 §29 cierre documental](13-docker-environment-isolation.md#b2-test-p1-checkpoint-doc--go-static-para-checkpoint-local).
Solo cuatro documentos actualizados; siete modificados, cuatro nuevos e índice
vacío. Gate/código/pruebas intactos respecto a la entrada de este bloque.
Sin commit ni checkpoint limpio todavía. Persisten A0-R/HIGH-1, W2/P-2,
B3–B5 y los bloqueos de PHPUnit/MariaDB, merge y despliegues; sin validación
funcional ni cualificación del perfil.

**B2-TEST-P1-FIX2 — F1/F2/F3 corregidos estáticamente (2026-12-07).**
Auditoría FIX-REVIEW y SHA registrados, alcance y correcciones en
[doc13 §29 FIX2](13-docker-environment-isolation.md#b2-test-p1-fix2--f1-f2-y-f3-corregidos-estáticamente).
Corrección de propagación de incertidumbre/recibos pendientes, con los límites
N1/N2 del cierre documental anterior; negativos de entorno con categoría
exacta y positivo controlado. IDs de imágenes registrados y contrastados;
Compose usa referencias mutables y requiere quiescencia del daemon. **M2
CLOSED estático según FIX2-REVIEW.** 34 sintéticos preparados **NOT_RUN**;
preflight operacional y PHPUnit/MariaDB **NOT_RUN**, B2 funcional **NOT VALIDATED**.
Gate y cuerpos ordinarios intactos; siete modificados, cuatro nuevos e índice
vacío, sin commit ni checkpoint limpio. Vendor y mountpoint sin provisionar.
**GO STATIC para checkpoint local; NO-GO operacional / LOCAL ONLY / NOT
DEPLOYABLE.** No declara el perfil listo para ejecutar; HIGH-1 sigue sin cierre
operacional y no habilita A0-R, W2/P-2 ni B3–B5. Los registros siguientes son
antecedentes, con inventarios históricos.

**B2-TEST-P1-FIX — corrección estática preparada (2026-12-06).**
Se mantienen rama/HEAD e índice vacío y todos los cambios P1. Admisión local
sin gate/Docker (incluido mountpoint vacío), intención durable antes de create,
IDs de imágenes locales registrados y contrastados, resultado separado de retirada,
plazo app 600 s y sintéticos sobre copias/stubs con guard real. Gate y cuerpos
ordinarios intactos. Contrato y correspondencia H1/M1–M4/L1–L6 en
[doc13 §29](13-docker-environment-isolation.md#29-b2-test-p1-fix--admisión-resultado-y-retirada-separados).
Informe íntegro P1-CODE-REVIEW leído y SHA facilitado verificado; condiciones y
limitación de custodia de referencias conservadas en doc13. Mountpoint y vendor
siguen sin provisionar. 31 métodos sintéticos y operacionales **NOT_RUN**; solo
verificación estática. **GO para auditoría diferencial independiente; NO-GO
operacional / LOCAL ONLY / NOT DEPLOYABLE / NOT VALIDATED.** No habilita
ejecución, HIGH-1, A0-R, W2/P-2 ni B3–B5.

**B2-TEST-P1 — implementación estática preparada (2026-12-06).**
Continuación autorizada con ampliación acotada de guard/helper; gate intacto.
Par Compose B2 fijo, preflights host/contenedor, dos selectores cerrados y
cleanup por IDs admitidos, sin limpieza inicial. Los cuerpos ordinarios se
conservan. Contrato, fuentes con SHA, desviaciones y límites en
[doc13 §28](13-docker-environment-isolation.md#28-b2-test-p1--perfil-cerrado-implementado-estáticamente).
Se conservan los cuatro cambios documentales del diagnóstico de entrada;
índice vacío, sin commit ni checkpoint limpio de traspaso. Vendor sigue
ausente y no se instala/copia. Sintéticos y ambos modos **NOT_RUN**; solo
verificaciones estáticas. **GO para auditoría independiente del diff;
NO-GO operacional / NOT VALIDATED / LOCAL ONLY / NOT DEPLOYABLE.** No habilita
HIGH-1, A0-R, W2/P-2, B3–B5, suites generales ni despliegue.

**Antecedente B2-TEST-P1 — diagnóstico previo bloqueado (2026-12-06).**
La parada de integración de este registro queda superada por la ampliación
autorizada anterior; se conserva el diagnóstico original:
Baseline `feature/withdrawals-e6-cup-b2 @ fbd1dd4f52f89eda063a222b24b1e76581949cf2`,
árbol e índice limpios al inicio. El gate comparte control por UID/home entre
worktrees, pero guard y cleanup solo admiten el Compose ordinario individual:
no pueden validar y retirar con el mismo contexto base+override B2. Se detiene
la integración conforme al encargo; runner, gate, guard y cleanup intactos.
Detalle, dependencias ausentes y requisitos para retomar en
[doc13 §27](13-docker-environment-isolation.md#27-b2-test-p1--diagnóstico-estático-previo-bloqueado).
Solo diagnóstico documental; no hay override, preflights ni sintéticos nuevos.
Todo operacional **NOT_RUN**; perfil **NO IMPLEMENTADO / NOT VALIDATED**.
Fuentes completas B2-TEST-P0/auditoría del perfil pendientes de localizar.
No se modifican recursos del otro worktree ni se instala/copia vendor.
**LOCAL ONLY / NOT DEPLOYABLE.** No habilita PHPUnit, A0-R, W2 ni B3–B5.

**D07–D10/B2 — Copa: implementación estática realizada; NOT VALIDATED /
LOCAL ONLY / NOT DEPLOYABLE (2026-12-06).** D08/D09/D10 están conectados a E6
en la rama de implementación. Auditoría independiente **GO WITH CONDITIONS**,
sin defectos de código bloqueantes conocidos; correcciones documentales
B2CR-M1/L1 en [doc39 §32](39-competitive-history-deletion-guards.md#32-e6-d07d10-b2--integración-copa-estática--not-validated). Pendiente de checkpoint local del usuario.
Todas las pruebas operacionales siguen **NOT_RUN**; D08↔D10 y D10↔D10 sobre
una misma Copa requieren completar cobertura antes del cierre operacional.
D07–D10/B3–B5 y demás bloques posteriores no se desbloquean. A0-R/HIGH-1 y
W2/P-2 mantienen sus restricciones: el PASS limitado de `exclusion/docker`
no cualifica el runner ni autoriza PHPUnit/MariaDB, tampoco regresiones W2
indirectas mediante suites generales. Detalle y auditoría: doc39 §32.6.

**A0-RG-O1-S1 — GO WITH CONDITIONS: PASS operacional limitado a `exclusion/docker` (2026-12-05).**
S1-C + M1 están commiteados en `2c695ee2836099ca44e9f542e4f7695e01868db4`.
Las auditorías sintéticas mantienen H1–H3 y S1CR-M1 resueltos; S1-F atendió
S1M1R-D1. El preflight actualizado fue satisfactorio y el primer smoke real
terminó con exit 0. Evidencias, SHA del informe de revisión, resultado y
límites en [testing S1](05-testing.md#a0-rg-o1-s1--smoke-operacional-limitado);
contrato vigente en [doc13 §26](13-docker-environment-isolation.md#26-a0-rg-o1-s1-c--recuperación-condicionada-de-la-sesión-propia).
Persisten la atribución parcial de `/proc`, la falta de stderr individual de
contendientes y la ausencia de verificación del contenido e identidad
inmutable de volúmenes. Recuperación, señales e interrupciones siguen sin
cualificación operacional. Los LOW y los siete casos del host sin acreditar
se conservan; `inheritance`, `supervisor-kill`, `survivors`, `tty` y `recovery`
siguen **NOT_RUN/NO-GO**. No hay cualificación completa del gate ni del runner;
matriz completa **NO-GO**, A0-R detenido y HIGH-1 abierto.
S1-DOC y DOC-FIX se limitaron al cierre documental y a las correcciones de su
auditoría independiente; durante esos bloques no se creó ningún commit ni se
modificó el índice.
No crea autorización, reserva ventana ni habilita otra ejecución o fase.
**LOCAL ONLY / NOT DEPLOYABLE.** Los cierres siguientes son históricos.

**A0-RG-O1-C — CIERRE SINTÉTICO AUDITADO CON CONDICIONES (2026-12-04).**
Auditoría independiente en la raíz externa relativa P-2:
`qualification/A0-RG-O1-C-review/A0-RG-O1-C-auditoria-independiente-20261204.md`;
SHA-256 `0a2307bd4eb7369c40dce8090596b4dbcc66df687cb67e403d30ebd9e4abfc25`.
Dictámenes A (B-1 y H-1–H-4), B (cierre sintético), C (commit del usuario) y
D (recomendación de smoke futuro): GO WITH CONDITIONS; E (matriz completa):
NO-GO. A0-RG-O1-C-F aplica el cierre documental y verifica las fuentes
auditadas sin cambiarlas ni repetir pruebas. Commit local pendiente del
usuario; sin checkpoint limpio de traspaso ni cualificación operacional.

Código final: 80/80 PASS sintéticos en namespace privado, orden normal e
inverso exacto. Suite final del host: **73 PASS, 5 errores y 2 fallos, exit 1**;
no está en PASS. Siete casos se detienen en preflight por atribución `/proc`
incompleta, antes de crear recursos. `exclusion` pasa también en el host.
O1C-M1 conserva sin acreditar en host las propiedades de los siete casos,
incluido el acoplamiento de `test_13/56/57` a `inheritance`. O1C-M2 exige
acreditar el camino positivo real de namespace con un `--preflight-only`
autorizado en el host antes de autorizar el smoke; `test_73` no discrimina
la causa del 78. Control operacional sin cambios; Docker real NOT_RUN.
Resultados, alcance de ambos MEDIUM y condiciones en
[testing O1-C](05-testing.md#a0-rg-o1-c--corrección-del-controlador);
frontera y recuperación en [doc13 §25](13-docker-environment-isolation.md#25-a0-rg-o1-c--controlador-y-candidato-a-smoke-exclusion).
Solo `exclusion`/`docker` es candidato al primer smoke, con autorización
expresa de escritura persistente real. `inheritance`, `supervisor-kill`,
`survivors`, `tty` y `recovery` siguen sin autorización operacional; la
atribución completa del host permanece pendiente. Docker activo continúa
prohibido. A0-R detenido y HIGH-1 abierto: reanudar exige las cualificaciones
pendientes y los contratos A0-R2/A0-RG-Q, que no se inician. P2-1a,
P2-2–P2-4, W2–W6 y D07–D10/B3–B5 siguen bloqueados según sus dependencias.
D07–D10/B2 mantiene el bloqueo operacional; su implementación estática posterior,
NOT VALIDATED y pendiente de checkpoint, se registra en [doc39 §32](39-competitive-history-deletion-guards.md#32-e6-d07d10-b2--integración-copa-estática--not-validated).
**LOCAL ONLY / NOT DEPLOYABLE.**

**A0-RG y A0-RG-C — CIERRE SINTÉTICO AUDITADO (2026-12-03).** Las auditorías
independientes de implementación y diferencial acreditan RGA-H1 a H4 y el
cierre de RGI-M1/M2/M3 en su alcance sintético. A0-RG-F incorpora las cuatro
notas documentales de RGC-L5; no cambia código ni repite pruebas. El gate
está incorporado al baseline `8e95e3e` del 2026-12-04, sin despliegue. Los
cambios posteriores del controlador O1-C no están commiteados ni constituyen
un checkpoint limpio de traspaso.

Recibos auditados: 54 casos únicos ejecutados en orden normal e inverso,
ambos con exit 0, sin fallos, errores ni omisiones; 19 comprobaciones del
guard con doble de Compose. Son pruebas sintéticas y de kernel/pty local:
Docker real y PHPUnit permanecen NOT_RUN para esta cualificación.
RGC-L1 a L4 se aceptan como limitaciones conocidas del cierre sintético y
siguen pendientes; no se presentan como corregidos. Auditorías con sus SHA,
notas de permisos/symlinks, dependencia `/usr/bin/bash`, tabla frente a código
y retención de lock por inspect, en
[testing A0-RG](05-testing.md#auditorías-del-cierre-sintético).
Contrato, códigos y recuperación:
[doc13 §24](13-docker-environment-isolation.md#24-a0-rg--control-local-del-stack-de-tests)
El guard Compose sigue intacto. NO-GO operacional: A0-R continúa detenido;
A0-RG-Q y el contrato A0-R2 siguen pendientes y requieren encargos propios.
HIGH-1 permanece abierto; P2-2–P2-4, W2–W6 y D07–D10/B3–B5 siguen bloqueados.
La autorización posterior de D07–D10/B2 es solo estática ([doc39 §32](39-competitive-history-deletion-guards.md#32-e6-d07d10-b2--integración-copa-estática--not-validated));
su ejecución sigue bloqueada y no cualifica el runner.
P2-1a no se inicia. El cierre sintético no sustituye las verificaciones con
Docker autorizado ni habilita fases posteriores.
**LOCAL ONLY / NOT DEPLOYABLE.**

**P-1C — revisión independiente diferencial completada (2026-11-29).**
GO WITH CONDITIONS para commit local P-1; C-1/C-2/C-3 resueltos documentalmente
y C-4 cumplida mediante esta actualización. Cierre documental aceptado;
P-1 pendiente exclusivamente del commit local del usuario, todavía no realizado.
Baseline `develop @ bf0a9ec0f8f4ce57b07e4991d5e1a710d563f4b0`, tras H2-1a.
Hallazgos C-1/C-2/C-3 corregidos documentalmente: custodia histórica ampliada,
`gmrs1` como evidencia de integridad y vía Bearer actual por timeout.
**W2 BLOQUEADO** hasta autorizar/cualificar una captura y extracción mínima
en P-2 (no iniciado ni autorizado), con M-2/M-4 y GO independiente, y acreditar
custodia/acceso de todo el perímetro histórico. Controles técnicos pendientes;
W2 no autorizado.
Política, auditorías y controles en
[doc39 §31](39-competitive-history-deletion-guards.md#31-p-1--privacidad-de-evidencias-y-control-previo-a-w2);
procedimiento en [doc05](05-testing.md#p-1--custodia-y-generación-de-evidencias-derivadas).
N1, N2 y N3 siguen OPEN. Sin autorización de W2–W6 ni D07–D10/B3–B5 ni despliegue.
D07–D10/B2 solo cuenta con implementación estática NOT VALIDATED ([doc39 §32](39-competitive-history-deletion-guards.md#32-e6-d07d10-b2--integración-copa-estática--not-validated));
no autoriza ejecución, tampoco W2 indirecta mediante suites generales.
**LOCAL ONLY / NOT DEPLOYABLE.** Los cierres históricos siguientes se conservan.

P1.D — backfill de masters legacy — está completado y cerrado canónicamente.
P1.D.2 quedó cerrado hasta producción y P1.D.3 fue completado y aceptado
mediante un canary APPLY real, estrictamente acotado a una referencia de
staging. Un futuro backfill productivo es una actividad operacional separada
que requiere autorización explícita; no es un bloque de implementación abierto
ni un requisito para cerrar P1.D.

La auditoría CURRENT-STATE de **5.7 — Hardening P1/P2 vigente** está completada
y su descomposición risk-first ha sido aprobada. No se encontró ningún P0.
**5.7-A — Validación estricta de fecha en administración de partidos** está
completado y cerrado canónicamente: regresión automatizada y aceptación manual
de staging en PASS, con el código promovido a `main`. Producción no dispone de
datos de competición representativos para repetir el smoke manual dependiente
de partidos; no se fabricaron datos y esa limitación aceptada no reabre 5.7-A.

**5.7-B — Privacidad del recurso de partidos de participante** está completado
y cerrado canónicamente. El commit funcional es
`1a628f2120e911daaea6f36bbc9003471c600271`, promovido a `main` por
fast-forward antes de este cierre documental.
`GET /me/matches` y los partidos de `GET /me/calendar` se serializan con
`ParticipantMatchResource` mediante allowlists exactas, sin reportes,
comentarios, emails ni trazabilidad de actores, y con tanteo y ganador sólo
cuando el partido está `validated`. `MatchResource` administrativo,
`PublicMatchResource` y las reprogramaciones no cambiaron en aquel bloque; el
hardening de estas últimas se cerró después en 5.7-C. No hubo migración ni
cambio de código React. La regresión automatizada está en PASS; staging desplegó
el SHA exacto y la aceptación humana fue PASS; producción desplegó el SHA exacto
y superó el arranque y la salud HTTP. Producción no dispone de datos de
competición representativos, así que su evidencia es sólo de despliegue y salud:
no hubo smoke funcional y no se fabricaron datos. La gate de producto/privacidad
sobre la identidad privada de participantes y de menores en contextos
autenticados sigue abierta y no forma parte de 5.7-B.

**5.7-C — Hardening de la API de reprogramaciones** está completado y cerrado
canónicamente en el commit funcional
`2df9da1263fa4b12e98a4f15b1a761d607046f3d`. Los tres endpoints autenticados
usan validación estricta y mensajes controlados; los payloads de participante
son mínimos, las dos escrituras comparten el limiter `match.reschedules` y el
workflow refleja que una propuesta propia pendiente puede actualizarse. El
dominio existente, la ocupación dentro del mismo campeonato y sus estados se
preservaron. No hubo migración ni cambio frontend. La validación automatizada
está en PASS; staging desplegó el SHA exacto y recibió aceptación humana sin
que se ejecutara un walkthrough manual paso a paso de la API. Producción
desplegó el mismo SHA con SUCCESS y salud/readiness HTTP `200`; no hubo smoke
funcional de reprogramación ni datos fabricados.

**Cierres recientes y estado operacional:**
- **PROFILE-SELF-SERVICE-1** está completado y cerrado canónicamente (perfil editable self-service, integridad DOB y nivel, declaraciones versionadas).
- **CATEGORY-COMPETITION-PDF-VISUAL-1** está completado y cerrado canónicamente (refinamiento visual de la exportación PDF por jornadas/fases manteniendo una A4).
- **MINOR-PUBLIC-IDENTITY-DIRECT-1** está completado, cerrado canónicamente y **operativo en producción**. El administrador inicia la solicitud directa desde un Player menor existente y el representante la confirma por correo. Para edades 14-17 se requiere adicionalmente la conformidad informada del menor registrada administrativamente. La identidad pública verificable se actualiza. La gate de privacidad sobre la identidad privada en contextos autenticados permanece abierta.

**5.7-E — Integridad de CategoryEntry** está completado y cerrado canónicamente.
**5.7-F — Ocupación global de pistas y planificación de Liga/Copa** está
**CLOSED / PASS**. F1–F5 y la alineación exclusiva de fixtures `c8e4c26`
conservan la regresión local PASS (2047 tests / 19457 aserciones / 159,86 s)
y la aceptación sintética de staging PASS; `STAGING-F57` fue eliminado y la
clasificación explícita de pistas reales se retuvo.

Producción completó el rollout bajo congelación continua de writers y
mantenimiento persistente entre releases: F2 → F3 → clasificación humana →
remediación expresamente autorizada de dos informes legacy → regeneración F4 →
preflight final limpio → F1. La auditoría dio 69 rondas y 311 partidos
programados, sin colisiones ni inicios/pistas inválidos; MariaDB rechazó la
ocupación duplicada con 1062 en una transacción revertida (311/311 filas).
Tras levantar mantenimiento, la aceptación humana fue PASS y el resultado real
se reintrodujo por el workflow normal. Contrato, evidencia y procedimiento
reutilizable: `01-domain.md`, `06-roadmap.md`, `05-testing.md` y
`27-production-readiness-and-deployment-runbook.md`.

**5.7-J — Hardening de sesión de autenticación: CLOSED / PASS**.
J1 (revocación), J2 (backend de sesión SPA), J3 (React a cookie HttpOnly) y J4 (retirada
controlada del Bearer legacy) están CLOSED / PASS. Staging y producción usan sesión SPA
(`SPA_SESSION_AUTH_ENABLED=true`) y la emisión y aceptación Bearer están en `false/false`
(fail-closed; sólo el booleano exacto `true` abre un gate). Tras la purga, los PAT de usuario
son 0 en ambos entornos remotos. `bfeac1f` es el hash funcional final. J2 se desplegó
históricamente apagada; ese no es el estado actual. Contrato y evidencia: `03-api-contract.md`,
`07-decisions.md` (ADR-059, ADR-060 y ADR-061), `05-testing.md`, `27-production-readiness-and-deployment-runbook.md`
y `legal/cookies.md` (LEG-003 1.1.0). **5.7-G: EN CURSO / OPEN**. El writer
canónico de Liga está desplegado en staging y producción; los datos legacy
están normalizados en ambos entornos. **G4 staging: CLOSED / PASS.
G4 production: CLOSED / PASS. G4 global: CLOSED / PASS.** Se normalizaron nueve
rondas en staging, preservando Copa, y 69 en producción, preservando las mismas
filas y sus atributos ajenos a `phase/stage`. Ambos entornos están live, con
**0 legacy y 0 ambiguas** tras las validaciones independientes.
La tolerancia legacy `league/NULL/NULL` sigue presente en código.
**G5: PENDING; siguiente paso**, retirada controlada de esa tolerancia con las
condiciones de datos ya acreditadas en ambos entornos. **5.7-G sigue abierto
hasta cerrar G5**. Alcance: `06-roadmap.md`; evidencia G3, validación local y
ejecuciones de G4 en staging y producción: `05-testing.md`.
Orden restante canónico: 5.7-G → 5.7-H → 5.7-D → 5.7-Q1. Sólo podrá reordenarse si un bloque
cerrado descubre una dependencia. H conserva gates explícitos; la
dependencia backend de D quedó satisfecha por C, pero D mantiene su posición
canónica posterior. Las mejoras de producto no decididas y el cleanup P3 no
bloquean el cierre del tranche. `06-roadmap.md` y `05-testing.md` conservan el
alcance, la evidencia, las gates y los propietarios externos completos.

**G0.1 — Protección del histórico frente a borrados de participantes:
IMPLEMENTADO Y VERIFICADO LOCALMENTE; NO DESPLEGADO.** Los borrados
administrativos de inscripción individual, equipo, jugador y usuario rechazan
eliminar historia competitiva: partidos de cualquier estado, autoría de
reportes, reprogramaciones y `submitted_by`/`validated_by`, y referencias
oficiales vigentes o reabiertas. Un jugador tampoco puede borrarse mientras
pertenezca a un equipo con categoría o con entradas; sólo un equipo huérfano
(`category_id` nulo) sin entradas ni historia protegida no bloquea. Sin
migración, cambio de FK ni cambio frontend. Revisión independiente y
remediación de sus tres hallazgos MEDIUM completadas; suite backend completa
PASS en MariaDB aislada. Pendiente: despliegue y aceptación en staging y
producción. Fuera de alcance: retiradas, sustituciones, alineaciones, rankings
y borrados de categoría/campeonato/temporada. Contrato y limitaciones:
`01-domain.md` (G0.1); evidencia y test intermitente conocido `LockBusy`:
`05-testing.md` (G0.1).

**G0.2b — Servicio interno de retirada transaccional: IMPLEMENTADO; pendiente
de nueva revisión tras remediación, sin llamador operacional ni despliegue.** Usa el
esquema G0.2a existente, preview con digest canónico y confirmación atómica con
evidencia tipada. La remediación interpreta fechas en Europe/Madrid y propone
también los elegibles pasados/sin fecha con acreditación adicional obligatoria.
G0.2c protege los writers existentes y está pendiente de revisión independiente;
G0.3 (rankings/oficialización) y G0.4 siguen pendientes antes de activar
retiradas. G0.4 debe incluir la resolución administrativa auditada de solicitudes
pendientes y reportes huérfanos, hoy bloqueantes sin flujo seguro.
Contrato y límite de transacciones externas: `01-domain.md`, «Servicio interno
transaccional (G0.2b)», y ADR-062; validación local: `05-testing.md` (G0.2b).
Este estado no constituye un checkpoint de traspaso commiteado.

**G0.2c — Protección de writers tras retirada: IMPLEMENTADO LOCALMENTE,
con remediaciones M1/M2 de auditoría independiente; pendiente de nueva revisión;
sin despliegue.** Reportes/reprogramaciones abren transacción raíz READ
COMMITTED y traducen 1213/1205 a 422 en raíz. Al anidar, el rollback completo
invalida la unidad externa y lanza un fatal propio (`RuntimeException`), que
exige abortar; ignorarlo aún permite autocommit posterior. N1 aplica READ
COMMITTED en la raíz del alta de inscripción individual. No cambian el
aislamiento externo ni reintentan dentro de él. Guard común para
resultados, reportes y reprogramaciones, con categoría antes de partido y
lecturas actuales bajo locks. Liga excluye retirados y preserva evidencia;
Copa no se genera con retiradas hasta G0.3. Se conservan los bloqueos de
solicitudes/reportes pendientes para G0.4. Auditoría de writers y contrato:
`01-domain.md`, «Protección de writers tras la retirada (G0.2c)» y ADR-062;
validación y límites: `05-testing.md` (G0.2c). No se ha conectado retirada a
ninguna superficie operacional ni se han cambiado frontend/knowledge.
Los LOW L1/L2/L4/L6/L7 se conservan documentados en `01-domain.md`; L3 queda
acotado por el manejo de 1213/1205 y L5 está corregido.
Regresión final M2/N1 PASS: foco 632 tests / 4.262 aserciones, altas 52 / 196
y suite completa 2.585 / 23.012 en MariaDB aislada. Comandos y límite de
reconexión/aislamiento en `05-testing.md`; contrato externo en `01-domain.md`.

**G0.3-B1 — Elegibilidad de rankings competitivos tras retirada: IMPLEMENTADO
LOCALMENTE; pendiente de revisión independiente, sin despliegue.** Categoría y
campeonato excluyen el partido completo para ambos rivales si cualquiera tiene
estado `withdrawn` o registro de retirada. Temporada e histórico conservan los
resultados genuinos y sus pesos. Sin migración, cambio de fórmulas, snapshots,
readiness, Copa ni acceso operacional. B2.b añade clasificación interna y
B2.c/B3 conservan la persistencia de evidencia y oficialización pendientes; B4 conserva las decisiones
pendientes de Copa y B5 el cierre integrado. G0.3 y G0.4 siguen abiertos.
Contrato: `01-domain.md`, «Elegibilidad competitiva tras retirada (G0.3-B1)»;
validación focal y límites: `05-testing.md`, G0.3-B1. No es un checkpoint de
traspaso commiteado.

**G0.3-B2.a — Cierre fail-closed de la oficialización legacy de Liga:
IMPLEMENTADO LOCALMENTE; pendiente de revisión independiente, sin despliegue.**
Readiness y oficialización directa rechazan estado, registro o evidencia de
retirada con `withdrawals_require_v2`, sin fuente v1 ni nuevos snapshots.
Lecturas actuales bajo el orden de locks existente y vector SHA-256 fijo de
dobles; payload/serialización v1 intactos. M-1 remediado localmente: raíz READ
COMMITTED antes de BEGIN y 1213/1205 con respuesta controlada; aislamiento
externo preservado, rollback completo explícito y fatal propagado ante conflicto
anidado. Pendiente de nueva revisión independiente. No cambia esquema, Copa,
fórmulas ni acceso operacional. B2.c conserva pendientes las decisiones de
persistencia v2; B3 debe implementar y validar independientemente v2 antes de
retirar el guard. L-1 (vector sin generación completa de fuente) queda como
cobertura a considerar antes de B3; nomenclatura B2.a/B2.b corregida (L-4).
Contrato y decisiones: `01-domain.md`, «Cierre de la vía insegura de
oficialización v1» y ADR-062; pruebas: `05-testing.md`, G0.3-B2.a. No es un
checkpoint de traspaso commiteado.

**G0.3-B2.b — Clasificador interno read-only de Liga: IMPLEMENTADO
LOCALMENTE; pendiente de revisión independiente, sin commit ni despliegue.**
Snapshot explícito sin consultas ni escrituras; desenlaces exclusivos, evidencia
causal tipada, exclusión de ambos rivales del cómputo competitivo y comprobación
del round robin contra S observado. Procedencia siempre
`original_cohort_unproven`, incluso ante estructura completa o retirado sin
fixtures; mínimo de tres elegibles sólo descriptivo. Sin loader operacional,
persistencia oficial, migración, digest v2 ni modificación del guard B2.a.
M-1/M-2/M-3 de revisión independiente remediados localmente: formas completas
con errores estructurados, todas las rondas de categoría antes del filtrado y
regresión par de cuatro/seis participantes. Foco final 305 tests / 2.428
aserciones, PASS; pendiente de revisión focal final. Los cinco LOW se conservan
como consideraciones futuras en el contrato, sin ampliar implementación.
La subdivisión vigente reserva B2.b al clasificador y B2.c a persistencia v2;
B3 conserva activación y validación independiente. Contrato y límites:
`01-domain.md`, «Clasificador interno de Liga (G0.3-B2.b)»; evidencia focal:
`05-testing.md`, G0.3-B2.b. No es un checkpoint de traspaso commiteado.

**G0.3-B2.c1 — Arquitectura y contrato de producto: REVISADO
INDEPENDIENTEMENTE Y COMMITEADO en `a2af5d9`, sin implementación ni
despliegue.** Contrato propuesto y límites:
[36-league-provenance-and-official-evidence.md](36-league-provenance-and-official-evidence.md).
**E6 APPROVED** (ADR-063, 2026-11-14), pendiente de implementación; E1–E5 siguen
pendientes. Sustituye sólo la consecuencia de borrado de ADR-062: genesis sola
eliminable; manifest o historia real, también legacy, protegen categoría y
ancestros. Los guards operacionales conservan todavía la conducta anterior.
**B2.c2 IMPLEMENTADO Y VERIFICADO LOCALMENTE**, bajo autorización exclusiva
para implementación local y pruebas MariaDB 11.4 aisladas (PHPUnit/E2E)
sobre `develop @ 3a36693`; sin despliegues ni fases posteriores. El paquete
de traspaso revisado se recibió y verificó por SHA-256.
La implementación usa los tres CREATE literales, sesión PDO sin replay, journal
JSONL configurable con fsync y barrera ante ejecuciones sin resolver, y harness
histórico restaurable. La remediación de auditoría añade E2E aislado,
configuración local documentada, hashes de los seis SQL fijados y diagnóstico
de divergencia SHOW CREATE TABLE por patch. Remediación H-1/M-1–M-4 verificada:
foco normal/inverso 309 / 1.541, backend 3.118 / 26.554 y E2E 33, PASS;
MariaDB 11.4.10 y seis hashes finales en `05-testing.md`. La evidencia renovada
sustituye la anterior. B2.c2 quedó cerrado y commiteado en `d62626d`;
no está desplegado en remotos.
Identidades, DDL, recuperación
y límites en el documento 36. **B2.c2 no puede ejecutarse en Railway staging
ni producción: un migrate --force normal se detiene aquí y bloquea también
las migraciones pendientes posteriores**, hasta disponer de un procedimiento
remoto independientemente revisado y específicamente autorizado. Sin bypass
automático ni fallback remoto; la aprobación local no autoriza remotos. Contrato y
aceptación: documento 36 y `05-testing.md`, E6. Sin purgas ni anulación autorizadas.
C2 sólo esquema vacío; c2b implementa guards E6 de historia legacy/revisiones,
independientes de E3 para el núcleo legacy; c3 amplía protección/concurrencia de
manifests/observaciones y c5 integra oficial v2. Cerrar clasificación M-1 en
diseño antes de implementar guards. Existe brecha con el código desplegado:
no declarar producción conforme con E6 hasta verificar toda protección requerida
por la evidencia realmente escrita y todos los puntos de borrado operacional.

**G0.3-B2.c2b — etapa 1 CREATE-only: IMPLEMENTADA, AUDITADA Y COMMITEADA
EN `25eaa15`.** La condición de bootstrap E2E real está satisfecha con PASS.
Sólo tabla vacía, ejecutor/journal y harness en ese commit. Contrato:
[documento 37](37-result-revision-persistence.md); evidencia en `05-testing.md`.
C2 y los artefactos protegidos de etapa 1 permanecen intactos.

**G0.3-B2.c2b — etapa 2: IMPLEMENTADA Y VERIFICADA LOCALMENTE**, desde
`develop @ 25eaa15`, con D1/D2 APPROVED. Auditoría independiente recibida:
GO WITH CONDITIONS, sin BLOCKER/HIGH; **M-1–M-5 confirmados RESOLVED** por
auditoría diferencial. N-1 restaura mensajes accionables de calendario mediante
excepciones de dominio tipadas; los fallos técnicos siguen siendo genéricos.
El runner oficial plano, sin bootstrap diagnóstico, conserva **256 MB** y pasa
**3.399 tests / 27.832 aserciones, exit 0**. Evidencia e intermitencia observada
de una prueba de concurrencia (no se afirma corregida):
`05-testing.md`. Frontend focal previo: 3 tests, ESLint y build PASS.
Contrato, inventario y límite interino: [documento 38](38-result-revision-writers.md).
GET/HEAD con cadena dañada devuelve 409 sin redirect/token. Regeneración o
borrado de un partido revisado puede alcanzar la FK y recibe un error técnico
genérico con rollback; el preflight y rechazo de dominio E6 se difieren a su
etapa autorizada. Implementación E6 y c3 siguen PENDING; los objetivos P1/P2
están APPROVED por el registro E6-A posterior, sin autorización de PHP.
L-1: borrar contenedores con partidos revisados puede responder 500 por FK;
la activación futura debe verificar APP_DEBUG=false. L-2: errores inesperados de
Liga se reportan y no exponen mensajes arbitrarios. N-1 RESOLVED localmente;
GO WITH CONDITIONS para commit por el seguimiento de aquella intermitencia,
pendiente de revisión final del usuario. El cambio sigue sin preparar ni
commit por el usuario. No es un checkpoint de traspaso ni autoriza remotos.

**G0.3 E6-A — diseño y decisiones registrados en `409eb22`.** P1/P2 y N-1
opción A APPROVED. Políticas finales DE-1, DR-1, DE-2, DM-2 y DM-3 PENDING;
DM-2 sigue HARD PREREQUISITE antes de activar manifests c3. Autoridad, matrices
y trazabilidad de auditoría: [documento 39](39-competitive-history-deletion-guards.md).

**G0.3 E6-B — núcleo interno commiteado** en
`85956a7d7e0d44ba5d57215fff3650aaf4e6100d`, hijo de E6-A `409eb22`.
M-1/M-2 RESOLVED y auditoría diferencial final cerrada sin BLOCKER/HIGH/MEDIUM.
La evidencia histórica E6-B y su deuda de pruebas se mantienen en doc39 §16/§17
y `05-testing.md`; no equivalen a pruebas de DELETE integrado.

**G0.3 E6-C1.0/M-C1 está commiteado** en
`a2298ea5e2b3db9b9db3bf609743b56f1cb9f5e0`, sobre E6-B. Raíz reservada al
coordinador, latch SQL, savepoints, lifetime de servicios y sus límites:
[doc39 §§18–19](39-competitive-history-deletion-guards.md#18-e6-c10--endurecimiento-transaccional-previo-a-integración).

**G0.3 E6-C1.1-A está commiteado** en
`577c02cf7f07e30259fcf3fb6d274ac3fcff6c87`, sobre C1.0. Su auditoría read-only
D01/D02, restricciones LC-8/LC-9, ventanas de listeners y puntos de integración
siguen en [doc39 §20](39-competitive-history-deletion-guards.md#20-e6-c11-a--prerrequisitos-finales-y-auditoría-del-caller-de-categoría).
La revisión posterior detectó A1/A2; la evidencia C1.1-A no los daba por resueltos.

**G0.3 E6-C1.1-B0 está commiteado** en
`3520f51b61eb504ea7a0745e75edcfe44f7c2256`, sobre C1.1-A. Contrato y evidencia
histórica A1/A2: [doc39 §21](39-competitive-history-deletion-guards.md#21-e6-c11-b0--diagnóstico-de-compensación-y-atribución-del-rollback).

**G0.3 E6-C1.1-B0.1 está commiteado** en
`7bfaaa84f4b6c1a7015d34b077c7d4e8ff2139b0`, baseline limpio de C1.1-B.
B0-1/B0-2 y evidencia histórica:
[doc39 §22](39-competitive-history-deletion-guards.md#22-e6-c11-b01--procedencia-en-statementprepared-y-excepciones-distintas).
Los seguimientos advisory-lock del harness y HTML 1451 continúan sin causa
establecida; no se cambian sus tests protegidos ni se declaran corregidos.

**G0.3 E6-C1.1-B está commiteado** en
`1c4fdd5908386f2df05952aca2a69c9cd42bbdf7`, baseline limpio C1.1-C; GO WITH
CONDITIONS independiente para commit local comunicado por el usuario.
Contrato/evidencia histórica: [doc39 §23](39-competitive-history-deletion-guards.md#23-e6-c11-b--integración-local-del-borrado-directo-de-categoría).

**G0.3 E6-C1.1-C está commiteado** en
`a8dd1291b6e1a026da833437938b29401839262c`; GO WITH CONDITIONS independiente
para commit LOCAL ONLY comunicado por el usuario. Contrato/evidencia histórica:
[doc39 §24](39-competitive-history-deletion-guards.md#24-e6-c11-c--concurrencia-destructiva-directa-y-diagnóstico-operacional).

**G0.3 E6-M1 — corrección commiteada en
`5e822940b87edf906bf12b04f8cb1af1c9458340`, tras la finalización local del
23/11/2026.** El commit no sustituye la evidencia ni los límites de auditoría
descritos abajo. M-1/C-L1 siguen
resueltos por ausencia Category tipada y aserciones exactas. Opción B aprobada:
renderer global retirado, bootstrap/app.php idéntico a a8dd129, 404 estándar de
Laravel conservado y propagación de calendario específica intacta. N-M1-L1
cerrado; N-M1-L2/L3 LOW permanecen documentados. OfficialResultLockService.php
es la única excepción protegida autorizada; no se declara 51/51 intactos.
Grafo e inventario: [doc39 §25](39-competitive-history-deletion-guards.md#25-e6-m1--ausencia-tipada-después-de-delete-concurrente)
y [testing E6-M1](05-testing.md#g03-e6-m1--ausencia-tipada-tras-delete-concurrente).

La auditoría no pudo verificar los logs previos, perdidos tras reinicio. No se
han recuperado: se regeneran sobre las fuentes finales en el directorio
persistente `/home/robert/galotxas-e6-audit/E6-M1-final/`, fuera de Git y /tmp.
Resultados nuevos: foco **118 / 5.160**, regresión **1.144 / 16.653**, suite
completa plana **3.796 / 36.247**, exit 0, MariaDB 11.4.10 / PHP 8.2.32 / 256M.
Pint/lint/diff-check e integridad PASS; fuentes finales idénticas en los tres runs.
Manifest persistente: E6-M1-final/manifest.json y manifest.sha256.
**GO WITH CONDITIONS para auditoría diferencial final E6-M1 local.**

**G0.3 E6-C1.2-B — auditoría independiente superada; commiteado localmente en
`8ddc37404bb4c1bd9485ceaa6066778596b6be97` con GO WITH CONDITIONS.** Claude no identificó BLOCKER, HIGH ni
MEDIUM ni requiere correcciones de código. Los nueve hallazgos LOW quedan
registrados en doc39 §26.7; LOW-1 se acepta como excepción acotada: extracción
de la serialización de excepciones desde CategoryDeletionResponse hacia
DeletionFailureDiagnostics sin alterar el contrato observable.
Championship/Season DELETE comparten una raíz E6 exclusiva,
con conjuntos descendientes bloqueados y comparados con la evidencia, guard
oficial previo y tri-state completo. Incluye unión PRIMARY de solicitudes,
recheck de pago, prerrequisitos ancestrales, conservación de portadas compartidas
y adaptador HTTP local. Category DELETE conserva su flujo y contrato; M1,
Stage 2, generadores, esquema y ADR-062/063 no cambian. Contrato y evidencia:
[doc39 §26](39-competitive-history-deletion-guards.md#26-e6-c12-b--borrado-protegido-de-campeonato-y-temporada)
y [testing C1.2-B](05-testing.md#g03-e6-c12-b--integración-local-de-borrado-ancestral).

**G0.3 E6-C1.2-C-M1 — GO tras auditoría diferencial independiente de Claude.
E6-C1.2-C — GO WITH CONDITIONS para cierre LOCAL. C12C-H1 corregido y validado;
sin BLOCKER, HIGH ni MEDIUM pendientes en este bloque ni correcciones adicionales
de código obligatorias. C1.2-C + M1 commiteados conjuntamente en
`596a5aa2e49314206d62343352ae5cd288bac3a0`**, por la dependencia entre la
reproducción H1 y su corrección. El defecto previo
de portadas compartidas afecta a sustitución/retirada y DELETE directo Category,
sin depender del DELETE ancestral. M1 comprueba propietarios supervivientes en
los seis ManagedMediaDomain mediante un helper compartido, preservando el
coordinador E6, outcomes, historia deportiva y callbacks tras ACK. Excepciones
acotadas autorizadas sobre deleteCategory y AncestorMediaCleanup. El test H1
original permanece idéntico y pasa, con resolución auditada en ambos caminos.
Foco 522/30.402, regresión 2.227/25.729 y
suite completa oficial 4.492/67.722, exit 0 y 256M. Las evidencias rojas C siguen
intactas; nueva evidencia en E6-C1.2-C-M1. Cualificación: 522 casos, 881
workers/conexiones y 436 esperas InnoDB. M1-L1…M1-L4 son LOW no bloqueantes:
precisión del aislamiento de sesión frente al efectivo E6, trazabilidad del
helper intermedio, documentación concurrente con fuentes ejecutables estables
y garantía multimedia acotada. Detalle y límites, junto con C-L1…C-L6 y los
LOW heredados de B, en [doc39 §28.5](39-competitive-history-deletion-guards.md#285-cierre-documental-c12-c--m1-tras-auditoría-diferencial).
Resultados y gates: [doc39 §28](39-competitive-history-deletion-guards.md#28-e6-c12-c-m1--propietarios-supervivientes-de-portadas)
y [testing M1](05-testing.md#g03-e6-c12-c-m1--corrección-de-portadas-compartidas).

**LOCAL ONLY / NOT DEPLOYABLE. E6-C1.1 no se declara completo.** C1.2-C está
cualificado para cierre LOCAL con condiciones y commiteado con M1. Cup
deletion/regeneration, C1.1-D y c3 siguen
OPEN como gates separados. A4, LC-2/3/5/6/8/9/N-L3 y los follow-ups de fiabilidad
advisory-lock/HTML 1451 permanecen abiertos. P1/P2/N-1 A APPROVED; políticas
finales DE-1/DR-1/DE-2/DM-1/DM-2/DM-3 PENDING y manifest protegido ADR-063.
DM-2 sigue siendo prerrequisito de c3; almacenamiento de producción y sus
semánticas pendientes de validar. c2/c2b
Stage 1 exigen despliegue previamente autorizado antes de E6 remoto. Este bloque
se cerró localmente en C1.2-C-M1, sin remotos ni despliegues.

**E6 D07–D10-B1 — cierre documental M-A corregido; GO para commit local
exclusivamente de B1.** Baseline `develop @ b324d008654048b0183416c8a7ee73d34075b7a3`,
índice vacío. **H-1 reloj monotónico cerrado** en ese commit, auditado GO,
con sólo sus tres rutas de tests; **M1 corregido y validado GO independiente**.
**M3 corregido para el harness ancestral**, con plazos monotónicos 8/2/18 s.
Los ocho PHP B1 y las tres rutas H-1 coinciden con los hashes auditados.
Suite **conjunta B1+H-1** validada: **4.637 PASS / 68.506 aserciones /
exit 0 / 256M**, 21 pruebas H-1 y 522 casos ancestrales superados,
436 esperas InnoDB y 22 mediciones con discontinuidad tolerada (no
necesariamente 22 saltos independientes). Pruebas e incidencia de arranque
MariaDB previa a PHPUnit, de causa desconocida, conservadas en doc05.
Auditorías, SHA completos, integridad y límites:
[doc39 §30.9](39-competitive-history-deletion-guards.md#309-b1--cierre-documental-tras-h-1-monotónico).
M2 sigue OPEN (MariaDB 11.4.10/ER_DUP_ENTRY y `lc_messages=en_US`), R1 LOW
(índices anómalos), N2/N3 y L1–L6/L8 permanecen abiertos; no hay L7.
**N1 separado de M3:** otros 24 archivos de harness conservan plazos de pared;
H-2 pendiente, con revisión antes de B4 y límites para futuras cualificaciones.
**Estado histórico al cierre de B1:** A-H1 OPEN para B3; D07–D10 aún sin
integración E6 y B2–B5 entonces no implementados ni autorizados.
**Estado posterior de Copa:** D07–D10/B2 está implementado estáticamente,
NOT VALIDATED y pendiente de checkpoint; véase [doc39 §32](39-competitive-history-deletion-guards.md#32-e6-d07d10-b2--integración-copa-estática--not-validated).
D07–D10/B3–B5 no se desbloquean. En aquel cierre B1 quedaban 14 archivos
pendientes de commit; esa fase solo actualizó doc39/doc05/CURRENT_STATE y
conservó los registros anteriores de docs 01/04/06. **LOCAL ONLY / NOT DEPLOYABLE.**
El commit B1 correspondía al usuario; aquel estado todavía no era un checkpoint
limpio de traspaso.

**Antecedente B0:** contrato DP-1…DP-8 ratificado y commiteado en `f72f437`;
fuentes, decisiones, allowlists y observaciones pendientes de B2 en
[doc39 §29](39-competitive-history-deletion-guards.md#29-e6-d07-d10-b0--contrato-documental-y-decisiones-ratificadas).
DM-2 conserva su requisito previo a c3; Git permanece bajo control del usuario.

Secuencia: c1 contrato → c2 esquema sólo de procedencia → c2b persistencia de
revisiones/writer/protección de regeneración → c3 genesis/generación/
observaciones/preview v3 → c4 loader bloqueado/validación/clasificador →
c5 esquema oficial v2/payload/participantes → c6 reconstrucción/integridad/
compatibilidad → B3 oficialización operacional de Liga → B4 política de Copa →
G0.4 activación administrativa y adopción auditada. Se preservan v1 y B2.a.
Validación local de c1: sólo consistencia documental, enlaces y
`git diff --check`; no acredita código, MariaDB ni funcionalidad v2.

| Bloque | Estado |
| --- | --- |
| P1.D.1A — fundación de lectura | completado |
| P1.D.1B — primitivas de seguridad | completado |
| P1.D.1C-A — dry-run read-only | completado hasta producción |
| P1.D.1C-B1 — rango/checkpoint/barrera internos | completado hasta producción |
| P1.D.1C-B2 — publicador interno item-atomic | completado hasta producción |
| P1.D.1C-B3-A — coordinador interno de invocación/rango APPLY | completado hasta producción |
| P1.D.1C-B3-B — wiring CLI APPLY | completado hasta producción |
| P1.D.1C-B3 — coordinador y wiring CLI APPLY | completado hasta producción |
| P1.D.2-A — inspector/clasificador de reconciliación read-only | completado hasta producción |
| P1.D.2-B1 — esquema y representación durable read-only | completado hasta producción |
| P1.D.2-B2 — APIs internas item-atomic de resolución | completado hasta producción |
| P1.D.2-B3 — cierre tardío de run, Barrier V2 y guards APPLY | completado y aceptado hasta producción |
| P1.D.2-C1 — base de evidencia operacional exacta | completado y aceptado hasta producción |
| P1.D.2-C2 — coordinador interno exact-one-run | completado y aceptado hasta producción |
| P1.D.2-C3 — CLI mutante explícito y mapeo de exits | completado y aceptado hasta producción |
| P1.D.2 — reconciliación de runs APPLY | cerrado hasta producción |
| P1.D.3 (D3) — aceptación operacional final y cierre de P1.D | completado y aceptado en staging |
| P1.D — backfill de masters legacy | completado y cerrado canónicamente |

P1.D.1C-A está completado hasta producción. Su smoke de producción terminó correctamente con exit 0, cero bloqueos y cero escrituras de storage.

Los smokes read-only de B1 en staging y producción validaron el JSON tipado de
`ApplyRunSelection` y devolvieron `recoveryBarrier()=clear` en el momento de cada
comprobación, ambos con exit 0.

Los smokes no destructivos de B2 en staging y producción confirmaron la
resolución por DI de `ApplyItemPublisher`, la firma de tres parámetros de
`publish()`, `recoveryBarrier()=clear` en el momento de cada comprobación y la
ausencia de `--apply`; ambos finalizaron con exit 0.

Los smokes no destructivos de B3-A en staging y producción confirmaron para el
commit aceptado la resolución por DI de `ResponsiveBackfillApply`, la firma de
un parámetro de `run()`, `recoveryBarrier()=clear` en el momento de cada
comprobación y la ausencia de `--apply`; ambos finalizaron con exit 0. Ese valor
`clear` es evidencia puntual, no una propiedad permanente. No se autorizó ni
ejecutó ningún APPLY operacional ni se publicó media durante estos smokes.

## Cierre de P1.D.1C-B3

El commit `a39a0b15f42eb74817855675ec4479992ce92317` está desplegado y
aceptado en staging y producción. `--apply` existe en ambos entornos y
`--resume` no existe. B3-A sigue siendo la única fuente de orquestación de
negocio y seguridad; el CLI B3-B permanece fino.

La aceptación fue exclusivamente no destructiva. En staging y producción,
Laravel no estaba en mantenimiento: help mostró `--apply` y no `--resume`, la
invocación prohibida con `--resume` devolvió exit 2 y la invocación con forma
válida `--apply --domain=news --limit=1` mostró la advertencia sobre writers
externos y se detuvo en `maintenance_required`, exit 3. El journal permaneció
en runs/items/objects `0/0/0` antes y después; no se creó ningún run ni se
publicó media. Esto no acredita que workers estuvieran detenidos.

El contrato permanece en un dominio explícito, `--limit` obligatorio entre 1 y
1000, `--after-id` exclusivo opcional, sin `--resume` y con exits
`0/2/3/4/5/6/7`.

En el cierre de P1.D.1C-B3 no se había autorizado ni ejecutado ningún APPLY
operacional bajo mantenimiento ni ningún backfill/publicación de media;
P1.D.1C-B, P1.D, D2 y D3 permanecían abiertos en ese momento.

## Cierre de P1.D.2-A

El commit `b4f68144258900764ccf5790f3a09e4aa1e04030` está desplegado y
aceptado en staging y producción. El comando read-only independiente
`media:responsive-backfill-reconcile` existe en ambos entornos. La aceptación
fue estrictamente no mutante: en cada entorno el journal permaneció en
runs/items/objects `0/0/0` antes y después, la barrera global se observó
`clear`, el resumen acotado terminó con exit 0 y declaró cero mutaciones de
journal y cero escrituras/borrados de storage. `--execute` no existe y fue
rechazado con exit 2; `--limit` con selector de item u objeto también fue
rechazado con exit 2, conforme al contrato.

D2-A sólo añade lecturas acotadas del journal, observación de claves exactas y
clasificaciones tipadas de objetos, items y runs. No incorpora estados durables
de reconciliación ni APIs de mutación, no usa listing heurístico, no muta
journal, checkpoint, dominio o storage, no adquiere el lock de APPLY y no exige
ni activa mantenimiento.

`absent_now` es exclusivamente una observación puntual. En particular, ante
`intent` o `unknown` no acredita ausencia permanente, no fabrica un recibo y no
despeja la barrera de recuperación. Tampoco la igualdad actual de contenido
acredita ownership. Un conjunto funcional exacto describe únicamente que el
plan completo y sus bytes actuales coinciden; conserva por separado la
atribución histórica, incluso `rejected`, `failed` o `planned`. En la inspección
de un run, `--limit` acota el trabajo sobre items y un detalle truncado se marca
explícitamente sin convertirlo en inconsistencia. Las contradicciones entre run
e item se propagan fail-closed a las clasificaciones de item, objeto y resumen
global. La clasificación de conjunto funcional exacto es independiente de la
atribución histórica y sigue siendo sólo un candidato read-only: C1 ya aporta
la revalidación exacta de dominio y evidencia, pero su uso operacional para
resolver permanece pendiente de C2. D2-A no implementa cleanup automático local
ni cleanup S3.

P1.D.1C-B3 permanece aceptado hasta producción. El despliegue de D2-A no
autoriza ningún APPLY real: durante su aceptación no hubo APPLY operacional,
reconciliación mutante, publicación de storage ni creación de evidencia
artificial. P1.D.2 y P1.D permanecían abiertos en ese cierre. El diseño D2-B posterior definió
el modelo mínimo de resolución durable; el cierre de su primer bloque se detalla
a continuación. Toda reconciliación mutante sigue siendo trabajo futuro.

## Cierre de P1.D.2-B1

El commit `ad6334b60415ceab3b1658cc700e842e52183e9f` está desplegado y
aceptado en staging y producción. Añade el esquema híbrido de eventos de
reconciliación conceptualmente append-only y proyecciones nullable en runs,
items y objetos. `NULL` significa sin resolución D2 aceptada, incluida toda fila
pre-D2. Los hechos originales de APPLY y los checkpoints no se reescriben.

El despliegue de código en Railway no ejecutó la migración Laravel. En cada
entorno se instaló exclusivamente la migración B1 con `php artisan migrate`
usando el path exacto
`database/migrations/2026_09_12_000000_add_media_backfill_reconciliation_representation.php`
y `--force`; no se usó migrate general, rollback ni fresh. Es una nota
operativa de despliegue, no un cambio de arquitectura de la aplicación.

La inspección read-only muestra las proyecciones como una dimensión separada.
También incorpora `functionalStorageSetExact`: acredita sólo que el plan
completo y los bytes actuales forman el conjunto funcional exacto. Es
independiente de la atribución histórica y puede coexistir con cleanup
`pending`, `failed` o `unknown`, pero es falso ante cleanup `deleted`, lectura
no exacta, plan incompleto/duplicado, identidad distinta o evidencia
inconsistente. No acredita ownership ni constituye una resolución durable.

La barrera de recuperación conserva deliberadamente en B1 sus cuatro
predicados históricos sin override por proyecciones. No existe todavía ningún
repositorio/API de mutación de reconciliación, cierre tardío de run, cleanup ni
ausencia confirmada. El rollback físico de la migración B1 sólo se permite
cuando no hay eventos ni proyecciones.

En staging y producción, runs/items/objects/events y los cinco conteos de
proyecciones no nulas fueron cero antes y después. `--execute` continuó
rechazado con exit 2; la inspección read-only terminó con exit 0 y observó
`recoveryBarrier()=clear`, sin mutaciones de journal ni escrituras/borrados de
storage. Las APIs item-atomic de resolución forward/no-effect corresponden a
D2-B2 y se describen a continuación. Barrier V2 y el cierre tardío de run siguen
en D2-B3; la reconciliación destructiva/cleanup permanece para trabajo
posterior. P1.D.2 y P1.D continuaban abiertos en ese cierre.

## Cierre de P1.D.2-B2

El commit `64af3f2358afdaad08ac34bfe8d758121d54711d` está desplegado y
aceptado en staging y producción. Añade el repositorio interno de mutación
`backend/app/Services/Media/Backfill/Reconciliation/ReconciliationJournal.php`
con exactamente cuatro operaciones: `beginRunReconciliation()`,
`recordBlockedAttempt()`, `recordForwardItemResolution()` y
`recordNoEffectItemResolution()`. `ApplyJournal` no gana métodos de mutación de
reconciliación y no existen setters genéricos. No requirió ninguna migración
propia: el esquema instalado en D2-B1 ya cubría eventos y proyecciones.

Los eventos son append-only y se direccionan por `event_id` y `attempt_id` del
llamador: replay idéntico es no-op, cualquier divergencia o intento de
sustituir una proyección terminal falla cerrado, y un estado durable parcial se
rechaza en lugar de repararse. La aceptación forward es item-atomic sobre una
sola transacción con orden de bloqueo run → item → objetos ascendentes y valida
una evidencia tipada v1 con hashing canónico, sin ningún I/O de storage en el
repositorio. El cierre no-effect sólo se apoya en la historia inmutable del
journal y proyecta únicamente el item; no existe setter público por objeto.

Dos ayudantes read-only, `ReconciliationEventValidator` y
`CandidateManifestReader`, comparten una sola regla de validación semántica
entre la inspección D2-A y el repositorio de mutación. Toda resolución exige un
`attempt_started` semánticamente válido; un puntero durable que no resuelve a
un evento válido del tipo, parent y procedencia esperados se informa como
inválido e inconsistente en la inspección read-only, nunca como un simple
fingerprint. La igualdad entre la proyección del item y la de cada objeto se
comprueba sobre los identificadores durables de evento, nunca sobre el
fingerprint truncado, que sigue siendo sólo metadato de presentación. La
procedencia de un evento está anclada al hash de identidad de storage durable
del run: un inicio y una resolución corrompidos de forma coherente entre sí,
pero discordantes con su run, fallan cerrado. Los metadatos de candidato deben
corresponder a la clasificación de preflight antes de cerrar un item por
no-effect, y cualquier `reconciliation_event_id` no nulo en un run deja fuera
de alcance las cuatro operaciones B2, porque el cierre de run pertenece a
D2-B3.

Los hechos de APPLY y los checkpoints permanecen inmutables y
`ApplyJournal::recoveryBarrier()` conserva exactamente sus cuatro predicados
históricos: ninguna proyección B2 despeja todavía un bloqueo. No hay llamador
operacional: ningún comando, endpoint, job o provider alcanza estas APIs. No
hay cleanup, borrado, ausencia confirmada ni cierre de run.

En staging y producción, antes del despliegue, runs/items/objects/events y los
cinco conteos de proyecciones no nulas eran cero; `--execute` siguió rechazado
con exit 2; la inspección read-only terminó con exit 0, observó
`recoveryBarrier()=clear`, mostró cero runs activos, items sin terminar y
objetos no resueltos, y declaró cero mutaciones de journal y cero
escrituras/borrados de storage. Después del despliegue, los nueve conteos eran
idénticos a los de antes en ambos entornos. La aceptación fue deliberadamente
no mutante: no se invocó ninguna operación de `ReconciliationJournal`, porque
D2-B2 carece de llamador operacional.

Validación local: focales 280 tests / 3.216 aserciones y suite backend completa
1.549 tests / 15.550 aserciones, ambas con exit 0; `php -l`, Pint sobre los
archivos afectados y `git diff --check` en PASS. La auditoría humana exacta del
diff dio PASS.

En el cierre de B2, D2-B3 era el siguiente bloque: cierre tardío de run,
Barrier V2 y guards de APPLY frente a proyecciones reconciliadas. La frontera
heredada era que las proyecciones B2 no despejaban los cuatro predicados hasta
que B3 los extendiera explícitamente. D2-C se descompone después en C1, C2 y C3;
el cierre de C1 se documenta más abajo. P1.D.2 y P1.D permanecían abiertos en
ese momento.

## Cierre de P1.D.2-B3

El commit `255688b914a6659136c73bb74a0eb6601cf941fe` está desplegado y
aceptado en staging y producción. P1.D.2-B3 queda cerrado hasta producción.
Añade un validador semántico compartido y exclusivamente DB para Barrier V2,
las precondiciones de cierre y la validación del puntero de run. Una proyección
`forward_accepted` válida puede despejar sólo el item exacto y las escrituras
`intent`/`unknown` de sus objetos `forward_retained` bajo el mismo
`reconciliation_event_id`; `closed_no_effect` despeja sólo su item exacto. Un
run activo y todo cleanup `pending`, `failed` o `unknown` siguen bloqueando
siempre.

`ReconciliationJournal` gana una única operación pública,
`closeRunAfterReconciliation()`. Bajo una sola transacción y orden de bloqueo
run → items ascendentes → objetos ascendentes, deriva de la DB la evidencia v1,
inserta `run_closed_after_reconciliation` y cambia exclusivamente el run exacto
de `active` a `interrupted`, con un único timestamp canónico para evento,
`finished_at` y `updated_at`. Nunca produce `completed` ni `failed`, no toca
checkpoints ni hechos APPLY y ofrece replay exacto sin reparación de estados
parciales.

Todo camino normal de mutación de un run APPLY queda congelado desde que existe
cualquier evento o proyección de reconciliación. El error explícito
`reconciliation_required` se mapea al outcome homónimo; el publicador comprueba
la congelación antes de revalidar dominio o storage. No se modifican el writer,
el creador exclusivo ni el CLI.

B3 no requiere migración: reutiliza íntegramente la representación B1. No añade
cleanup, ausencia confirmada, observación o mutación de storage, coordinador
D2-C, comando, endpoint, job, provider ni frontend. No se ha ejecutado ninguna
reconciliación real. P1.D.2 y P1.D permanecían abiertos en ese cierre.

Validación local B3: foco de cinco suites con 278 tests / 3.529 aserciones y
suite backend completa con 1.594 tests / 15.925 aserciones, ambas mediante el
runner Docker/MariaDB aislado y con exit 0. `php -l` sobre todos los PHP
afectados, Pint limitado a esos archivos, `git diff --check` y auditoría humana
del diff: PASS.

La aceptación de staging y producción fue no mutante y usó MariaDB. En ambos
entornos, los nueve conteos de journal/proyecciones permanecieron en cero antes
y después, Barrier V2 devolvió `clear` con exit 0 y la API pública de
`ReconciliationJournal` mostró exactamente sus cinco métodos soportados con
exit 0. `--execute` siguió rechazado con exit 2 y la reconciliación read-only
terminó con exit 0; hubo cero mutaciones de journal, cero escrituras/borrados de
storage y ninguna modificación de la barrera. Después de B3 comenzó la
descomposición de P1.D.2-C; C1 queda cerrado a continuación. P1.D.2 y P1.D
permanecen abiertos.

## Cierre de P1.D.2-C1

El commit `a73475e4289fcfb235cd3a15be323fe54744f825` está desplegado y
aceptado en staging y producción. C1 añade únicamente la base read-only de
evidencia operacional exacta para el futuro coordinador C2: gate de capacidad
que contrasta identidad, topología y adaptador real local/S3; observaciones
tipadas de clave exacta; revalidación del estado actual de entidad, referencia,
owner único y master; análisis operacional DB-only compartido por
`ReconciliationStateValidator`; y construcción read-only del
`ForwardItemEvidence` B2 desde hechos durables y observados exactos.

La fuente canónica del SHA esperado de cada variante es
`media_backfill_objects.expected_sha256`; el SHA del manifest planificado debe
concordar con `candidate_manifest_sha256`. La elegibilidad no-effect se obtiene
sólo de historia APPLY inmutable y hace cero observaciones de storage. C1 no
añade migración ni configuración, no modifica `ApplyItemPublisher`, no incorpora
coordinador, CLI ni llamador de `ReconciliationJournal`, y no escribe, borra,
copia o enumera storage. `absent_now` sigue siendo puntual; los bytes actuales
exactos no acreditan ownership histórico y cleanup continúa sin resolución.

La aceptación no mutante confirmó en staging y producción MariaDB, modo `s3`,
disco `media_s3`, los adaptadores runtime Laravel y Flysystem esperados y la
resolución de los servicios C1. En ambos entornos Barrier V2 se observó `clear`,
el comando read-only terminó con exit 0, los nueve conteos de
journal/proyecciones permanecieron en cero y hubo cero mutaciones de journal y
cero escrituras/borrados de storage. La API pública de `ReconciliationJournal`
conservó exactamente sus cinco métodos.

Esta aceptación del gate de capacidad runtime para lectura exacta sobre el
adaptador S3 real no incluyó la lectura de ningún objeto concreto, porque los
conteos de journal/proyecciones eran cero, y no autoriza una reconciliación
forward mutante en S3. C1 no resolvió el TOCTOU storage/DB ni la congelación de
escritores externos. El coordinador C2 queda cerrado a continuación y C3
conserva por separado el wiring del CLI mutante. P1.D.2 y P1.D permanecían
abiertos en ese cierre.

## Cierre de P1.D.2-C2

El commit `36274f27029178af82ec6f5c686b8a9c2ce2a621` está desplegado y
aceptado en staging y producción. Añade el coordinador interno
`ReconciliationCoordinator::run(ReconciliationInvocation):
ReconciliationReport` para exactamente un UUID canónico de run, sin selector
de item/objeto, límite de mutación ni llamador operacional. Recorre como máximo
1000 items durables completos por ID ascendente, lee mediante write PDO y
mantiene mantenimiento, lock consultivo, identidad y capability gate en cada
frontera de mutación. Sólo muta mediante las cinco operaciones existentes de
`ReconciliationJournal`.

El camino DB-only no-effect queda disponible dentro del coordinador interno.
Su elegibilidad procede exclusivamente de historia APPLY inmutable, observa
cero objetos y no consulta la deriva actual de entidad, referencia o master.
Los checkpoints y hechos APPLY no cambian. En cambio, el writer freeze global
no es demostrable con el runtime actual: mantenimiento no detiene por sí solo
peticiones en curso, procesos directos/workers ni clientes externos/S3, y el
advisory lock sólo congela código cooperante. Por ello
`ManagedMediaWriterFreezeGuard` rechaza local y S3 con
`storage_observation_untrusted`, sin override permisivo, antes de observar
objetos o registrar una resolución forward. La ruta de doble observación existe
estructuralmente, pero forward no está disponible.

Un cierre B3 válido existente devuelve `AlreadyClosed` sin evento nuevo. Un
run terminal `completed`, `failed` o `interrupted`, sin cierre B3 y ya resuelto
según la evaluación compartida completa, devuelve
`NoReconciliationRequired` sin attempt, evento ni proyección. Un run activo
resuelto sí inicia attempt y sólo puede cerrar mediante la transición B3
`active → interrupted`. Los terminales failed/interrupted con items pendientes
pueden resolver no-effect elegible, pero nunca reciben un primer cierre B3.

La validación local final pasó con 33 tests / 660 aserciones focales, 314 tests /
4.126 aserciones en el foco combinado C1/B2/B3/APPLY y 1.647 tests / 16.884
aserciones en la suite backend completa sobre MariaDB aislada; `php -l`, Pint,
`git diff --check` y la auditoría humana también pasaron. C2 no añadió
migración, configuración, cleanup, ausencia confirmada ni escritura, borrado,
copia, movimiento o listing de storage.

Los smokes de staging y producción fueron no destructivos: MariaDB,
`media_s3`, backend `s3`, adaptadores Laravel/Flysystem esperados, servicios C2
resolubles, capability gate correcto, writer-freeze rechazado fail-closed, API
del journal de cinco métodos, CLI mutante ausente, comando read-only con exit 0,
`--execute` rechazado con exit 2 y Barrier V2 puntualmente `clear`. Los nueve
conteos de journal/proyecciones permanecieron en cero. No se invocó
`ReconciliationCoordinator::run()`, no hubo reconciliación real ni lectura de
un objeto S3 concreto para aceptar C2, no se activó mantenimiento y no se mutó
storage.

El bloque siguiente a C2 fue P1.D.2-C3, propietario exclusivamente del CLI
mutante explícito y el mapeo de exits. Su cierre se documenta a continuación.

## Cierre de P1.D.2-C3 y P1.D.2

El commit `68794a1e8428f0c60952638620fe9adc6e1e502c` está desplegado y
aceptado en staging y producción. Añade el CLI mutante explícito
`media:responsive-backfill-reconcile-run --run=<uuid> --execute`; ambas
opciones son obligatorias y el UUID debe ser canónico y minúsculo. El comando
construye una única `ReconciliationInvocation`, invoca exactamente una vez
`ReconciliationCoordinator::run()` y presenta los hechos tipados de
`ReconciliationReport`. No reproduce política C2, no muta DB o storage
directamente, no llama al journal, no gestiona un lock paralelo y no activa ni
desactiva mantenimiento. El comando D2-A
`media:responsive-backfill-reconcile` permanece read-only y rechaza
`--execute` con exit 2.

El mapeo operacional es `0` para `Completed`, `AlreadyClosed` y
`NoReconciliationRequired`; `2` para uso CLI inválido sin invocar el
coordinador; `3` para `MaintenanceRequired`; `4` para `LockBusy`; `5` para
`LockAcquireFailed`; `6` para `SafetyFailure` con `attemptId == null` y
`durableProgressOccurred != true`; y `7` para `Blocked` o `SafetyFailure` con
intento o progreso durable. Una Barrier V2 global `blocked` causada por otro
run se muestra, pero no convierte en fallo el éxito del run seleccionado.

La rama no-effect DB-only de C2 queda accesible operacionalmente sin cambiar su
semántica: sólo usa historia APPLY inmutable, no observa storage y no depende de
deriva actual de entidad, referencia o master. La validación local la ejercitó
con MariaDB aislada, pero staging y producción tenían los nueve conteos a cero
y mantenimiento desactivado, por lo que sus smokes no ejecutaron una
reconciliación no-effect real.

Forward continúa fail-closed. `ManagedMediaWriterFreezeGuard` no tiene bypass y
rechaza local y S3 con `storage_observation_untrusted`. El camino actual inicia
la procedencia durable normal del intento antes de bloquear, de modo que el CLI
devuelve exit 7; no observa objetos, no registra `ItemForwardAccepted` y no muta
storage.

Los smokes no destructivos de staging y producción confirmaron el SHA exacto,
MariaDB, el registro único del comando, su help y superficie de opciones, los
rechazos de uso inválido con exit 2, el rechazo de `--execute` por el comando
read-only, la API pública de cinco métodos de `ReconciliationJournal` y Barrier
V2 puntualmente `clear`. La forma mutante válida alcanzó el primer gate del
coordinador y devolvió `MaintenanceRequired / exit 3`, sin attempt, eventos,
proyecciones, lectura concreta de storage ni mutación de journal o storage. El
smoke de producción reutilizó el script cuyo encabezado textual decía
`STAGING ACCEPTANCE`; la ejecución se realizó en producción.

P1.D.2 queda cerrado hasta producción mediante D2-A, D2-B1, D2-B2, D2-B3,
D2-C1, D2-C2 y D2-C3. Esto no habilita cleanup, ausencia confirmada ni forward,
no demuestra una congelación global de writers y no acredita una
reconciliación mutante real en entornos compartidos.

## Cierre de P1.D.3 y P1.D

El 14 de septiembre de 2026, tras un readiness audit PASS, descubrimiento
read-only y confirmación explícita de congelación de writers, staging ejecutó
exactamente un APPLY autorizado sobre
`--domain=news --after-id=0 --limit=1`. El run durable
`cf2a56f9-6af0-400d-8af6-55304aa2544b` terminó `completed`, con checkpoint
`{"news":1}`, un item `news#1` publicado y cinco objetos creados —cuatro
variantes y un manifest—. La ejecución transcurrió de
`2026-09-14T16:27:50Z` a `2026-09-14T16:27:53Z` y devolvió exit 0.

Los gates congelados mantuvieron identidad de storage, MariaDB, mantenimiento,
cola `sync`, scheduler desactivado, capacidad de observación y create
condicional, journal inicial vacío y Barrier V2 `clear`. Después del APPLY, el
journal quedó en runs/items/objects/events `1/1/5/0`, sin runs activos, items
sin terminar, objetos ambiguos ni atención de cleanup; el dry-run exacto
reclasificó `news#1` como `responsive_ok` con cero candidatas y bloqueos. La
inspección global de reconciliación fue read-only, terminó con exit 0 y declaró
cero mutaciones de journal y cero escrituras/borrados de storage. Mantenimiento
permaneció activo durante estas comprobaciones; después el operador restauró
staging y confirmó visualmente que la imagen correspondiente se renderizaba
correctamente.

La aceptación acredita sólo el camino normal exitoso bajo el procedimiento de
freeze auditado. No fue un backfill completo de staging y no acredita una
migración productiva. No hubo retry, cleanup, reconciliación mutante, APPLY de
producción ni mutación de datos productivos; ninguna mutación productiva es
necesaria para cerrar P1.D. Las limitaciones de recuperación y operación
permanecen canónicas en `32-responsive-backfill-safety.md`,
`34-responsive-backfill-apply-design.md` y
`35-responsive-backfill-reconciliation.md`.

## Documentos de referencia

- [31-responsive-backfill-foundation.md](31-responsive-backfill-foundation.md) — fundación de lectura, inspección y preflight (P1.D.1A).
- [32-responsive-backfill-safety.md](32-responsive-backfill-safety.md) — journal, identidad, lock, mantenimiento y escritura exclusiva (P1.D.1B).
- [33-responsive-backfill-runner.md](33-responsive-backfill-runner.md) — dry-run, wiring CLI y evidencia exacta del canary APPLY D3 en staging.
- [34-responsive-backfill-apply-design.md](34-responsive-backfill-apply-design.md) — diseño aprobado de APPLY, aceptación operacional D3 y límites conservados.
- [35-responsive-backfill-reconciliation.md](35-responsive-backfill-reconciliation.md) — P1.D.2 cerrado hasta producción y frontera de reconciliación preservada tras el canary D3.

## Invariante de traspaso

Sólo se arranca otro agente de implementación desde un checkpoint limpio y commiteado.

No se traspasa un bloque a medio implementar sin checkpoint seguro explícito y decisión del usuario. Las reglas completas están en `/AGENTS.md`.
