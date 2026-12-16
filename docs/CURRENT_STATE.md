# Estado actual del proyecto

## Retiradas de jugadores

**Objetivo vigente: gestionar retiradas desde la aplicación sin perder historia
deportiva.** Base comunicada de c3+c4: `feature/withdrawals` en `e275fd5`.
DM-2 y Gate H-1 tienen aceptación local. La validación histórica de D07 con
DP-1 registró 89 casos concurrentes y una regresión dirigida de 2.270 pruebas
sobre MariaDB desechable.

- **Cerrado localmente:** G0.1 protege el histórico de participantes. G0.2
  aporta persistencia, previsualización, confirmación y guardas de escritura.
  En G0.2c se registraron **2.585 pruebas y 23.012 aserciones satisfactorias**
  sobre MariaDB aislada en el estado de entonces.
- **Parcial:** G0.3 tiene rankings vivos, bloqueo de oficialización Liga v1,
  clasificador interno, esquema de procedencia, revisiones y E6 para D01–D06
  con validación local histórica. D07–D10 tienen validación local de
  servicio, Blade, rollback y concurrencia. E6 sigue **NOT_VALIDATED**
  hasta la aceptación integrada. La oficialización y la política
  competitiva con retiradas conservan sus dependencias.
- **Pendiente:** G0.4, administración y presentación, y G0.5, validación
  integrada, puesta en funcionamiento y regularización de casos reales.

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

El [archivo de categorías DM-2](40-category-administrative-archive.md) y A-M1
tienen **PASS local**. El [registro de pruebas](05-testing.md#dm-2--archivo-administrativo-de-categorías)
acredita Gate H-1 local. c3+c4 incorpora genesis, generación instrumentada
en la raíz D07, composición E4, retirada v3 y loader autoritativo interno.
La [validación dirigida local](05-testing.md#g03-b2c3c4--procedencia-operacional-y-fuente-de-liga)
completó las correcciones y el pase final sobre MariaDB desechable.
La aceptación de c3+c4 precede a c5+c6 y B3 según el
[orden de continuación](06-roadmap.md#orden-de-continuación). El relevo local
de DP-1 y sus requisitos figuran en el
[contrato operativo](36-league-provenance-and-official-evidence.md#b2c3c4--implementación-local).
La aceptación integrada de E6 y la auditoría global preceden a integrar o
desplegar. El [estado por operación](39-competitive-history-deletion-guards.md#estado-por-operación)
y el [registro de D07](05-testing.md#validación-de-liga-d07) delimitan la
evidencia W2/P-2 y HIGH-1 de Copa y Liga.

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
