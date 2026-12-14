# Estado actual del proyecto

## Retiradas de jugadores

**Objetivo vigente: gestionar retiradas desde la aplicación sin perder historia
deportiva.** La referencia de partida comunicada por el usuario es
`feature/withdrawals` en `6c2676c`. D08–D10 completaron la validación local
de Copa en MariaDB desechable, incluidas **234 carreras** y la regresión
dirigida. El cierre de Copa habilita continuar con D07.

- **Cerrado localmente:** G0.1 protege el histórico de participantes. G0.2
  aporta persistencia, previsualización, confirmación y guardas de escritura.
  En G0.2c se registraron **2.585 pruebas y 23.012 aserciones satisfactorias**
  sobre MariaDB aislada en el estado de entonces.
- **Parcial:** G0.3 tiene rankings vivos, bloqueo de oficialización Liga v1,
  clasificador interno, esquema de procedencia, revisiones y E6 para D01–D06
  con validación local histórica. D08, D09 y D10 tienen validación local de
  servicio, Blade, rollback y concurrencia. E6 sigue **NOT_VALIDATED**.
  Quedan D07 de Liga y la aceptación integrada de E6. La oficialización y
  la política competitiva con retiradas conservan sus dependencias.
- **Pendiente:** G0.4, administración y presentación, y G0.5, validación
  integrada, puesta en funcionamiento y regularización de casos reales.

La [hoja de ruta](06-roadmap.md#retiradas-de-jugadores-g0) recoge el estado por
funcionalidad y el orden de continuación. El [dominio](01-domain.md#retirada-competitiva-de-participantes-persistencia-g02a)
y las [decisiones ADR-062/063](07-decisions.md) definen las reglas.
El [inventario de operaciones E6](39-competitive-history-deletion-guards.md#estado-por-operación)
y el [registro de pruebas](05-testing.md#retiradas-estado-de-validación)
delimitan la evidencia y sus incertidumbres.

## Siguiente paso

Integrar D07 con E6/DP-1 y validar los casos de Liga. Después queda la
aceptación integrada y la auditoría global antes de integrar o desplegar.
El [estado por operación](39-competitive-history-deletion-guards.md#estado-por-operación)
y el [procedimiento de aislamiento](13-docker-environment-isolation.md#recuperación-del-entorno-local)
delimitan la evidencia W2/P-2 y HIGH-1 de Copa.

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
