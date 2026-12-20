# Estado actual del proyecto

## Retiradas de jugadores

**Objetivo vigente: gestionar retiradas desde la aplicación sin perder historia
deportiva.** La implementación B3 parte del checkpoint
`c988421bdc054f7acec79278d9aafbf27b16af06` de `feature/withdrawals`, con
B2.c3+c4, B2.c5+c6 y B2.c6-FIX aceptados localmente.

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
- **B4.3b implementado localmente:** agregado oficial inmutable de Copa v2,
  discriminación v1/v2, coordenadas acreditadas, emisión, verificador
  histórico, reapertura y protección del tercer puesto como servicios
  internos sin activación. [Contrato](41-cup-withdrawals.md#7-b43b--agregado-oficial-de-copa-v2)
  y [validación](05-testing.md#g03-b43b--agregado-oficial-de-copa-v2).
- **Dependencia frontend cerrada localmente:** el compilador de Knowledge
  excluye por ruta exacta el alias de instrucciones `CLAUDE.md`. La suite
  frontend pasa completa y los artefactos editoriales conservan sus bytes.
  [Validación](05-testing.md#frontend-regression-fix--compilación-de-knowledge).
- **Pendiente:** B4.3c, B5 y G0.4. G0.5 conserva la validación
  integrada y la puesta en funcionamiento.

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

Continuar con **B4.3c**: conectar juntos Blade, API y React a la Copa v2
persistida, la generación ordinaria del cuadro acreditado y las rutas de
renuncia y retirada. La lista exacta está en el
[contrato B4.3b](41-cup-withdrawals.md#79-conexiones-pendientes-de-b43c).
El flujo ordinario sigue en Copa v1 y B4 no está cerrado. E6 integrada
permanece **NOT_VALIDATED**. La auditoría global y el despliegue quedan
pendientes.

## Otros bloques

- **5.7-G:** G4 cerrado en staging y producción. G5 sigue pendiente.
  [Roadmap competitivo](06-roadmap.md).
- **P1.D:** backfill cerrado tras el canario D3 de staging. P1.D.2 cerrado
  hasta producción. El alcance del canario y los límites de reconciliación
  siguen en los [documentos 33](33-responsive-backfill-runner.md),
  [34](34-responsive-backfill-apply-design.md) y
  [35](35-responsive-backfill-reconciliation.md).

El usuario y ChatGPT gestionan Git y publican los checkpoints en la rama
feature. Las reglas de trabajo, traspaso y Git viven en [AGENTS.md](../AGENTS.md).
