# Estado actual del proyecto

## Validación directa de resultados

**Bloque cerrado. Desplegado en producción el 2026-12-26** con `9dcc672`, tras la aceptación
funcional local. Un participante valida directamente el primer resultado y el lado contrario puede
discrepar. Sin migraciones.

- Decisión: [ADR-064](07-decisions.md#adr-064--validación-directa-de-resultados-y-discrepancia-explícita-r1).
- Dominio: [gestión de resultados](01-domain.md#6-gestión-de-resultados).
- Contrato para el frontend: [API](03-api-contract.md).
- Diario y límite de rollback: [writers de revisiones](38-result-revision-writers.md#formas-admitidas-desde-r1).
- Pruebas: [registro R1](05-testing.md#r1--validación-directa-de-resultados),
  [registro R2](05-testing.md#r2--frontend-de-la-validación-directa),
  [aceptación R3](05-testing.md#r3--aceptación-funcional-local) y
  [publicación](05-testing.md#r5--publicación-y-cierre).

**No volver a un backend anterior a `9dcc672`.** La recuperación es solo hacia delante
([runbook](27-production-readiness-and-deployment-runbook.md#runbook-de-rollback-y-maintenance)).
La validación funcional en producción queda pendiente de los primeros resultados reales.

La [auditoría global](05-testing.md#auditoría-global-retrospectiva) dio GO, pero se hizo
**después del despliegue**, por una desviación del procedimiento.

## Retiradas de jugadores

**Objetivo vigente: gestionar retiradas desde la aplicación sin perder historia
deportiva.** **Desplegado y operativo en producción desde el 2026-12-25**, con
`731315b`. G0.5 está cerrado en sus cuatro niveles y **E6 integrada está VALIDATED**
en el [alcance acreditado](05-testing.md#alcance-de-e6-validated). La última regresión
integral es la de [G0.5d.4](05-testing.md#g05d4--validación-definitiva-y-candidato).

El registro siguiente es histórico: cada punto describe el estado en su fecha.

- **Cerrado localmente:** G0.1 protege el histórico de participantes. G0.2
  aporta persistencia, previsualización, confirmación y guardas de escritura.
  DM-2 y Gate H-1 tienen aceptación local.
- **G0.3 parcial:** B3 conecta la emisión ordinaria de Liga v2 con c4+c5+c6,
  añade disponibilidad, reapertura y lectores por esquema. **GO local para
  revisar el checkpoint**, con 273 pruebas y 5.253 aserciones en el cierre
  focal. La evidencia operacional vive en el [registro B3](05-testing.md#g03-b3--activación-operacional-de-liga-v2).
  E6 sigue **NOT_VALIDATED** hasta su aceptación integrada.
- **G0.3-B4 parcial:** B4.1 consolidado desde `125a504` con
  B3-REGRESSION-FIX. B4.2 implementa retiradas de Copa y resoluciones
  independientes, generación de fases posteriores, guardas y adaptador
  Blade preparado. **GO local** con 5.296 pruebas y 102.996 aserciones
  en la suite backend estricta. [Contrato](41-cup-withdrawals.md) y
  [validación local](05-testing.md#g03-b42--retiradas-de-copa).
- **B4.3a consolidado en `0a10708`:** preparación bajo bloqueo, contrato canónico
  `cup-source-v2`, reconstrucción de cuatro posiciones y cuatro vectores.
  [Contrato](41-cup-withdrawals.md#6-b43--evidencia-cup-source-v2)
  y [pruebas](05-testing.md#g03-b43--preparación-y-reconstrucción-de-copa-v2).
- **B4.3b consolidado en `af0ed3a`:** agregado oficial inmutable de Copa v2,
  discriminación v1/v2, coordenadas acreditadas, emisión, verificador
  histórico, reapertura y protección del tercer puesto como servicios
  internos sin activación. [Contrato](41-cup-withdrawals.md#7-b43b--agregado-oficial-de-copa-v2)
  y [validación](05-testing.md#g03-b43b--agregado-oficial-de-copa-v2).
- **Dependencia frontend cerrada localmente:** el compilador de Knowledge
  excluye por ruta exacta el alias de instrucciones `CLAUDE.md`. La suite
  frontend pasa completa y los artefactos editoriales conservan sus bytes.
  [Validación](05-testing.md#frontend-regression-fix--compilación-de-knowledge).
- **B4.3c y cierre funcional de B4:** GO local. Blade, API y React completan
  el recorrido de Liga oficial a Copa v2 oficial, con compatibilidad v1.
  [Validación e inventario](05-testing.md#g03-b43c--activación-operacional-de-copa-v2).
- **B4 consolidado en `99201d7`.**
- **G0.3-B5:** GO local. La matriz integrada de B1–B4 y un recorrido
  sintético (retirada de Liga → Liga v2 → Copa v2 con renuncia y retirada)
  cierran la lógica competitiva de G0.3 sin defectos de aplicación.
  [Validación](05-testing.md#g03-b5--cierre-integrado-de-la-lógica-competitiva).
- **G0.4 consolidado en `12f7937`.** Resolución auditada de incidencias de
  Liga (opción A aprobada el 2026-12-20), retirada de Liga desde Blade y
  presentación en API y React. [Contrato](42-league-incidents-and-withdrawal-administration.md)
  y [validación](05-testing.md#g04--incidencias-de-liga-retirada-administrativa-y-presentación).
- **G0.5a consolidado en `12b0ced`:** GO técnico local. Se cierran las brechas de
  atomicidad del writer de incidencias y la resolución como única historia en
  E6. La regresión integral pasa en dos particiones bajo el runtime oficial:
  730 + 4.698 pruebas, frontend 836 y Playwright 5/5. En un único proceso
  agota los 256 MB.
  [Validación](05-testing.md#g05a--validación-técnica-integral-local)
  y [matriz E6](39-competitive-history-deletion-guards.md#g05a--matriz-integrada-e6-sobre-el-checkpoint-g04).
- **G0.5b-FIX:** consolidado en `1b06cf8`. La revisión diferencial
  G0.5b-R cerró seis hallazgos y dejó tres pendientes. Corrige los siete
  hallazgos de la auditoría global de G0.5b:
  - identidad oficial filtrada por la autorización efectiva (H01);
  - bloqueo de cancelaciones ordinarias en la retirada (H02);
  - ancla causal verificada (M01);
  - workflows alineados con los writers de incidencias (M02 y M03);
  - «Fecha prevista» en Liga (L01);
  - cardinalidad transaccional exacta (L02).

  Regresión dirigida 784 / 7.098 y carreras 157 / 8.966 PASS. HIGH-1 y los
  diez vectores no cambian.
  [Registro](05-testing.md#g05b-fix--remediación-de-la-auditoría-global).
- **G0.5b-FIX2:** consolidado en `b1def7c`. Corrige los tres pendientes de
  G0.5b-R:
  - aceptación del ancla sin dependencia de reloj, con el reloj solo como
    diagnóstico (M01);
  - captura del enlace de identidad pública tras el montaje confirmado;
  - «Fecha reservada» en Copa solo con `venue_reserved`.

  Regresión dirigida 615 / 11.968, carreras 107 / 4.845, v1 91 / 643,
  frontend 848 y Playwright de identidad 5/5 PASS. HIGH-1 y los diez vectores
  no cambian.
  [Registro](05-testing.md#g05b-fix2--correcciones-finales-de-la-revisión-diferencial).
- **G0.5b-CLOCK:** consolidado en `4d6f048`. La observación de
  retirada y la raíz oficial dejan de depender del reloj. El orden causal
  procede de lo que los writers capturan bajo bloqueo, y el reloj solo emite
  diagnóstico. Las comparaciones de Copa se conservan como rechazo
  transitorio recuperable. La regresión focal da 884 + 294 PASS. La prueba
  previa de `ResultRevisionStage2Test` incompatible con H02 queda alineada en
  dos escenarios, sin tocar código productivo.
  [Registro](05-testing.md#g05b-clock--integridad-histórica-ante-discontinuidades-del-reloj).
- **Regresión backend oficial particionada** (decisión del 2026-12-20), con
  cobertura verificada y particiones adicionales deterministas si hacen falta.
  [Regla](05-testing.md#regresión-backend-completa-por-particiones). Reducir
  la huella de memoria es deuda no bloqueante.
- **G0.5b-FINAL:** 5.464 pruebas y 109.886 aserciones backend en tres
  particiones exhaustivas, Vitest 848, ESLint, build y Playwright 10/10
  PASS. HIGH-1, W2/P-2 y los diez vectores verificados.
  [Registro definitivo](05-testing.md#g05b-final--regresión-integral-definitiva).
- **G0.5c.1 completado el 2026-12-23:** dump y manifiesto de un snapshot de
  producción identificados, recuperados en local y verificados, sin media y
  sin importarlos en MariaDB.
  [Registro e incidencias](05-testing.md#g05c1--recuperación-verificada-del-backup-de-producción).
- **G0.5c.2 completado el 2026-12-23:** copia de producción restaurada y
  neutralizada en el
  [entorno aislado](13-docker-environment-isolation.md#entorno-de-aceptación-de-g05c),
  con esquema, integridad y oficialización de Liga y Copa acreditados antes de
  migrar. [Registro](05-testing.md#g05c2--restauración-real-y-validación-del-estado-inicial).
  Una [excepción puntual](07-decisions.md#g05c--excepción-puntual-a-la-anonimización)
  permite usar la copia sin anonimizar solo en G0.5c.
- **G0.5c.3 completado el 2026-12-23:** las diez migraciones pendientes están
  aplicadas y validadas en la copia real aislada, con el histórico, los
  digests oficiales v1 y los rankings intactos. [Registro](05-testing.md#g05c3--migración-real-en-el-entorno-aislado).
  No acredita la ejecución remota.
- **G0.5c.4a preparado el 2026-12-23, solo con datos sintéticos:** Laravel,
  Nginx y React en el entorno aislado, con habilitación condicionada a la
  referencia 3. [Ensayo](05-testing.md#g05c4a--habilitación-de-la-aplicación-y-ensayo-sintético).
- **G0.5c.4b superado el 2026-12-23:** aplicación habilitada sobre la copia real
  y convivencia con el histórico validada por Roberto, con `app-compare` GO.
  [Registro](05-testing.md#g05c4b--aplicación-real-aislada-y-convivencia-con-el-histórico).
- **G0.5c.4 cerrado el 2026-12-24:** recorridos v2, guion HTTP y comparación
  final en GO sobre la copia real aislada, con las correcciones de presentación
  consolidadas en `5dd886d`. [Registro](05-testing.md#comprobación-definitiva).
- **G0.5c completo. Aceptación local de nivel 2 acreditada**, incluidos D01–D10
  y DM-2 en ese ámbito. [Cierre](05-testing.md#g05c--cierre).

- **G0.5d.2 implementado localmente el 2026-12-24:**
  admisión remota limitada al proceso, comando `withdrawals:migrate` y generador
  de datos sintéticos para staging. Sin acceso remoto ni regresión integral.
  [Registro](05-testing.md#g05d2--procedimiento-de-migración-remota) y
  [runbook](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate).
- **G0.5d.3 completado localmente el 2026-12-24:**
  MariaDB 11.4.12, metadata locks de c2b, permisos, backup y restauración con
  triggers, reanudación y código anterior.
  [Registro](05-testing.md#g05d3--compatibilidad-del-procedimiento-remoto).
- **G0.5d.4 consolidado en `14a0926`. Cierra G0.5d:** regresión integral en MariaDB 11.4.12 con 5.549 pruebas y 110.574 aserciones en
  backend y 850 pruebas en frontend, y
  [runbook canónico](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate).
  [Registro](05-testing.md#g05d4--validación-definitiva-y-candidato) e
  [identidad del candidato](27-production-readiness-and-deployment-runbook.md#identidad-del-candidato).
- **G0.5e cerrado el 2026-12-25, GO de nivel 3:** diez migraciones aplicadas en
  staging el 24, con el histórico conservado, y aceptación funcional confirmada por
  Roberto. D01–D10 y DM-2 acreditados en ese nivel.
  [Registro y límites](05-testing.md#g05e--migración-y-aceptación-en-staging).
- **G0.5f cerrado el 2026-12-25, GO de nivel 4:** producción migrada, con el histórico
  y los diez rankings conservados, tras corregir el orden de acumulación del
  [ranking de campeonato](05-testing.md#g05f--estabilidad-del-ranking-de-campeonato).
  [Registro](05-testing.md#g05f--despliegue-y-cierre-en-producción).

**Decisiones de producto del 2026-12-14:** relevo DP-1 hacia la generación
instrumentada, dirección DM-2 de archivo preservador, E1–E5, mínimo de dos
elegibles en Liga v2, simplificación futura de reportes y niveles de
validación. [Registro canónico](07-decisions.md#g03--continuidad-de-liga-v2-dp-1-dm-2-y-e1e5).
Aprobar no equivale a implementar ni a aceptar.

La [hoja de ruta](06-roadmap.md#retiradas-de-jugadores-g0) recoge el estado por
funcionalidad y el orden de continuación. El [dominio](01-domain.md#retirada-competitiva-de-participantes-persistencia-g02a)
y las [decisiones ADR-062/063](07-decisions.md) definen las reglas.
El [inventario de operaciones E6](39-competitive-history-deletion-guards.md#estado-por-operación)
y el [registro de pruebas](05-testing.md#retiradas-estado-de-validación)
delimitan la evidencia y sus incertidumbres.

## Siguiente paso

**No hay ningún bloque en curso.**

**Corrección del archivo de categorías (A): bloque cerrado. En producción desde el 2026-12-31 con `5d0f4ab`,** aceptado por Roberto. Los reportes de partidos
ya validados no impiden el archivo. [Regla](40-category-administrative-archive.md#reportes-históricos-y-trabajo-pendiente) y
[evidencias y límites](05-testing.md#a3--producción-y-cierre-del-archivo-de-categorías).

- **Las nueve categorías de producción están archivadas.** Es una acción administrativa de Roberto, reversible desde el panel. Los datos deportivos no cambiaron.
- **Recuperación:** se puede volver a `53f3cc2`, sin ensayar. La copia `b9a55c96` es anterior a los nueve archivos, y restaurarla los perdería.
  [Procedimiento](27-production-readiness-and-deployment-runbook.md#corrección-del-archivo-de-categorías-a3).

**Rendimiento: pendiente de diagnóstico, sin bloque iniciado.** Roberto percibe entre 3 y 5 segundos al abrir el detalle de una categoría en el panel. No es una
regresión acreditada. [Alcance previsto](06-roadmap.md#17-rendimiento-general).

**Mantenimiento tecnológico: bloque cerrado. En producción desde el 2026-12-31 con `53f3cc2`,** aceptado por Roberto.
[Evidencias y límites](05-testing.md#m5--producción-y-cierre-del-mantenimiento).

- **Runtime en todos los entornos:** PHP 8.5.14 y Laravel 12.78.0, sin avisos en `composer audit` al validar el candidato.
  [Diseño y diferencia con Composer](02-architecture.md#runtime-de-php-y-construcción-de-imágenes).
- **Comprobaciones pendientes, no bloqueantes:** los registros de producción del 2027-01-01 y la siguiente copia automática. La aceptación solo observó seis
  minutos. [Seguimiento](06-roadmap.md#seguimiento-tras-el-cierre).
- **Después:** evaluar Laravel 13 en enero de 2027, como [mantenimiento independiente](06-roadmap.md#mantenimiento-posterior). El soporte de Laravel 12 termina el
  2027-02-24.
- **Cada mes:** [revisar imágenes, digests, dependencias y la versión de MariaDB en Railway](27-production-readiness-and-deployment-runbook.md#revisión-mensual-de-imágenes-y-dependencias),
  sin actualizar automáticamente.
- [Deuda técnica no bloqueante](06-roadmap.md#deuda-técnica-del-mantenimiento).
- **Recuperación:** se puede volver temporalmente a `52857f3`, sin ensayar.
  [Procedimiento](27-production-readiness-and-deployment-runbook.md#ejecución-del-31-de-diciembre-de-2026).
- **No desplegar `dd7395f` ni `ec16e8b`.** No modificar `User.php` ni los demás modelos protegidos: bloquearía la generación de calendarios.
- **Redondeo de los rankings:** solo presentación. Un multiplicador o un peso nuevo exige revisar la
  [escala de 1/400](07-decisions.md#adr-070--redondeo-de-presentación-en-los-rankings-agregados).
- **E6 está revalidada** con estas versiones en local, staging y, solo con lecturas,
  [producción](39-competitive-history-deletion-guards.md#m5--aceptación-de-nivel-4-del-candidato).
- **Datos de prueba `[M4-1]` en staging:** ocultos y conservados por diseño. No borrarlos por SQL.

**Editor de noticias por bloques (N): bloque cerrado. En producción desde el 2026-12-30 con `52857f3`,** aceptado por Roberto
en staging y producción. [Evidencias y límites](05-testing.md#n43-y-n44--despliegue-aceptación-y-cierre).

- **Sin evidencia específica:** middleware en Vercel, imágenes en S3 real y vistas previas en WhatsApp y Facebook.
  [Procedimiento](27-production-readiness-and-deployment-runbook.md#comprobación-de-open-graph-en-vercel).
- **Si se vuelve a una versión anterior,** no editar ni eliminar noticias por bloques, ni revertir la migración.
  [Límite](27-production-readiness-and-deployment-runbook.md#despliegue-de-las-noticias-por-bloques-n).
- Quien cambie la foto hero de Home debe actualizar su variante social.
- Referencias: [ADR-068](07-decisions.md#adr-068--noticias-por-bloques-y-open-graph-en-el-html-inicial),
  [contrato](03-api-contract.md#noticias-por-bloques), [metadatos](25-public-seo-accessibility-and-indexing.md#16-open-graph) y
  [pendientes](06-roadmap.md#14-n--editor-de-noticias-por-bloques).

**Entorno local:** los saltos del reloj de WSL quedaron resueltos al deshabilitar `systemd-timesyncd`, que probablemente
competía con la sincronización de Hyper-V. Si se reinstala WSL, comprobarlo antes de una regresión.
[Alcance](05-testing.md#incidencia-del-entorno-reloj-de-wsl-inestable).

**Notificaciones (6.D): bloque cerrado. En producción desde el 2026-12-28 con `fc64be7`,** aceptado por Roberto.
[Evidencias y límites](05-testing.md#6d-g8--despliegue-en-producción-y-cierre-de-6d) y
[alcance definitivo](43-notifications-strategy.md#1224-cierre-definitivo).

- **No volver a una versión anterior.** La recuperación es solo hacia delante
  ([límite](27-production-readiness-and-deployment-runbook.md#recuperación)).
- **Tarea periódica:** [limpieza manual mensual](27-production-readiness-and-deployment-runbook.md#limpieza-manual-de-notificaciones),
  desde julio de 2027.
- **Por comprobar con el uso real:** los avisos personales que generen los nuevos hechos deportivos.
- **Aplazado, sin bloque autorizado:** las
  [mejoras de notificaciones](06-roadmap.md#ampliaciones-de-notificaciones-aplazadas), G2-N5, H7, el aislamiento de lecturas
  entre sesiones y los [pendientes de privacidad](06-roadmap.md#privacidad-de-las-notificaciones-pendientes), con la revisión
  de seguridad, privacidad y cookies que Roberto prevé como bloque independiente.

**No hay ningún bloque de resultados pendiente.**

**No hay ningún bloque de retiradas autorizado.** Lo que queda está en los
[pendientes tras G0.5f](06-roadmap.md#pendientes-tras-g05f): decisiones de producto, mejoras no
bloqueantes y tareas del entorno local.

- **Primero:** generar el manifiesto final de las
  [evidencias de producción](05-testing.md#evidencias-de-producción) y protegerlas.
- **No borrar** evidencias, copias ni el entorno `galotxas-g05c`, que
  [se conserva](13-docker-environment-isolation.md#estado) con la aplicación detenida.
  No ejecutar `destroy`.

## Otros bloques

- **5.7-G:** G4 cerrado en staging y producción. G5 sigue pendiente.
  [Roadmap competitivo](06-roadmap.md).
- **P1.D:** backfill cerrado tras el canario D3 de staging. P1.D.2 cerrado
  hasta producción. El alcance del canario y los límites de reconciliación
  siguen en los [documentos 33](33-responsive-backfill-runner.md),
  [34](34-responsive-backfill-apply-design.md) y
  [35](35-responsive-backfill-reconciliation.md).
- **6.D, notificaciones:** cerrado y en producción. Personales (6.D.3) y generales (6.D.4), estas para cuentas
  activas, no para visitantes.
  Sigue pendiente [H7](06-roadmap.md#zona-horaria-de-los-plazos-de-inscripción), la zona horaria de
  los plazos de inscripción.
  [Indicador](43-notifications-strategy.md#1221-implementación-de-6d4-c),
  [generales](43-notifications-strategy.md#1220-implementación-de-6d4-b),
  [fecha de publicación](43-notifications-strategy.md#1219-implementación-de-6d4-a),
  [cierre de las privadas](43-notifications-strategy.md#1218-consolidación-de-6d3-d),
  [interfaz](43-notifications-strategy.md#1217-implementación-de-6d3-c),
  [acontecimientos](43-notifications-strategy.md#1216-implementación-de-6d3-b),
  [pruebas](05-testing.md#6d3-d--consolidación-de-notificaciones-privadas),
  [Decisiones](43-notifications-strategy.md#1211-decisiones-aprobadas),
  [diseño](43-notifications-strategy.md) y
  [fases](06-roadmap.md#13-6d--sistema-general-de-correo-y-notificaciones).

El usuario y ChatGPT gestionan Git y publican los checkpoints. Las reglas de trabajo, traspaso y Git viven en [AGENTS.md](../AGENTS.md).
