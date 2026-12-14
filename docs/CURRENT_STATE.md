# Estado actual del proyecto

## Retiradas de jugadores

**Objetivo vigente: gestionar retiradas desde la aplicación sin perder historia
deportiva.** La referencia de partida comunicada por el usuario es
`feature/withdrawals` en `148567f`. El 14 de diciembre de 2026 el caso focal
D09 pasó con siete aserciones y sin advertencias PHPUnit. El lote posterior
de Copa y regresiones dirigidas pasó con **161 pruebas y 1.065 aserciones**
en MariaDB desechable.

- **Cerrado localmente:** G0.1 protege el histórico de participantes. G0.2
  aporta persistencia, previsualización, confirmación y guardas de escritura.
  En G0.2c se registraron **2.585 pruebas y 23.012 aserciones satisfactorias**
  sobre MariaDB aislada en el estado de entonces.
- **Parcial:** G0.3 tiene rankings vivos, bloqueo de oficialización Liga v1,
  clasificador interno, esquema de procedencia, revisiones y E6 para D01–D06
  con validación local histórica. D08, D09 y D10 tienen validación local de
  servicio, Blade y rollback no concurrente. E6 sigue **NOT_VALIDATED**.
  Quedan la concurrencia de Copa, D07 de Liga, la oficialización y la
  política competitiva con retiradas.
- **Pendiente:** G0.4, administración y presentación, y G0.5, validación
  integrada, puesta en funcionamiento y regularización de casos reales.

La [hoja de ruta](06-roadmap.md#retiradas-de-jugadores-g0) recoge el estado por
funcionalidad y el orden de continuación. El [dominio](01-domain.md#retirada-competitiva-de-participantes-persistencia-g02a)
y las [decisiones ADR-062/063](07-decisions.md) definen las reglas.
El [inventario de operaciones E6](39-competitive-history-deletion-guards.md#estado-por-operación)
y el [registro de pruebas](05-testing.md#retiradas-estado-de-validación)
delimitan la evidencia y sus incertidumbres.

## Siguiente paso

Completar los casos concurrentes de D08 frente a D10 en ambos órdenes y de
D10 frente a D10 sobre la misma Copa. Acreditar W2/P-2 o equivalente antes
de ejecutar las carreras y regresiones concurrentes de Copa. Después,
integrar D07 con E6/DP-1. El [estado por operación](39-competitive-history-deletion-guards.md#estado-por-operación)
y el [procedimiento de aislamiento](13-docker-environment-isolation.md#recuperación-del-entorno-local)
recogen los requisitos pendientes.

## Otros bloques

- **5.7-G:** G4 cerrado en staging y producción. G5 sigue pendiente.
  [Roadmap competitivo](06-roadmap.md).
- **P1.D:** backfill cerrado tras el canario D3 de staging. P1.D.2 cerrado
  hasta producción. El alcance del canario y los límites de reconciliación
  siguen en los [documentos 33](33-responsive-backfill-runner.md),
  [34](34-responsive-backfill-apply-design.md) y
  [35](35-responsive-backfill-reconciliation.md).

El usuario y ChatGPT gestionan Git. Las reglas de trabajo y traspaso viven en
[AGENTS.md](../AGENTS.md).
