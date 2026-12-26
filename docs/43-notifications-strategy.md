# Sistema de notificaciones — Diseño funcional y estrategia (6.D)

**Estado: diseño aprobado, nada implementado.** Este documento no acredita
ninguna funcionalidad existente ni autoriza su implementación.

- Decisiones duraderas: [ADR-065](07-decisions.md#adr-065--sistema-de-notificaciones-interno-progresivo-y-separado-por-canales).
- Fases y activación: [bloque 6.D del roadmap](06-roadmap.md#13-6d--sistema-general-de-correo-y-notificaciones).
- Aquí: alcance funcional, criterios, restricciones detectadas y cuestiones
  pendientes.

## 1. Punto de partida

Comprobado en el código el 2026-12-26:

- No hay notificaciones internas, tabla de notificaciones, eventos de dominio,
  listeners, jobs ni service worker.
- `User` usa el trait `Notifiable`. Solo lo aprovecha la recuperación de
  contraseña, por correo.
- El correo operativo se limita a recuperación de contraseña, aviso auxiliar de
  Contacto y confirmación de identidad de menores, según sus flags. Se conserva
  sin cambios.
- Producción usa cola síncrona, sin worker ni scheduler
  ([runbook](27-production-readiness-and-deployment-runbook.md#scheduler-y-comandos-de-purga)).
- `/me/matches/pending-actions` ya informa de acciones pendientes
  ([ADR-021](07-decisions.md#adr-021--contrato-específico-para-acciones-pendientes-e-inclusión-informativa-de-revisiones)).
  Refleja el estado actual del partido; no es un historial de avisos.

## 2. Canales

| Canal | Situación prevista |
|---|---|
| Interno (in-app) | Prioritario. Primer alcance |
| Web Push | Ampliación futura, sujeta a validar su utilidad |
| Correo electrónico | Fuera del alcance inicial |

## 3. Notificaciones públicas

Se apoyan en las fuentes de verdad existentes. No copian contenido editorial ni
generan sin necesidad una fila por usuario.

| Acontecimiento | Fuente actual | Observación |
|---|---|---|
| Publicación de noticias | `NewsArticle` | Lo programado se hace visible al llegar `published_at`, sin que se ejecute ninguna operación |
| Publicación de campeonatos y categorías | `is_public` | La visibilidad efectiva depende también de los padres ([ADR-027](07-decisions.md#adr-027--visibilidad-explícita-y-jerárquica-de-la-competición)). Crear no es publicar |
| Apertura y próximo cierre de inscripciones | Estado y fechas de inscripción de `Championship` | Dependen del paso del tiempo |
| Publicación de resultados oficiales | Resultado oficial de Liga o Copa | Exige categoría visible. Puede reabrirse. Validar un partido no es oficializar |
| Comunicados relevantes del club | Sin fuente específica | Ver [cuestiones pendientes](#11-cuestiones-para-la-auditoría-6d2) |

## 4. Notificaciones privadas

### Prioritarias

| Acontecimiento | Situación en el dominio actual |
|---|---|
| Resultado introducido por el rival | Validación directa ([ADR-064](07-decisions.md#adr-064--validación-directa-de-resultados-y-discrepancia-explícita-r1)). Hoy no hay aviso (D4) |
| Incidencia sobre un resultado y su resolución | Discrepancia y resolución administrativa |
| Solicitud de cambio de fecha y su resolución | Existen confirmación del rival y cierre administrativo. No existe el rechazo por el rival |
| Suspensión o cancelación de una partida | Existen `postponed` y `cancelled`. No existe un estado «suspendida» |
| Aceptación o rechazo de una inscripción | Estados `approved` y `rejected`. Una solicitud puede volver a `pending` |
| Publicación del calendario | No hay un acto de publicación: el calendario generado es visible si la categoría lo es |
| Clasificación para una nueva fase | La clasificación se materializa al generar semifinales, final o tercer puesto |

### Ampliaciones

- Recordatorios de partidas programadas ([apartado 7](#7-recordatorios)).
- Resúmenes competitivos y otros hitos deportivos.
- Cambios de posición en rankings: aplazados por su volumen, su complejidad y
  el riesgo de generar ruido.

### Destinatarios

La auditoría fijará los destinatarios de cada acontecimiento, incluidos los
integrantes de parejas y equipos, según los permisos, estados y relaciones
reales. Una notificación nunca amplía lo que su destinatario puede consultar.

## 5. Experiencia de usuario

- Campana integrada en React, con contador de pendientes de lectura.
- Diferencia visible entre comunicaciones públicas y personales.
- Historial de notificaciones personales en Mi Panel.
- Marcado como leídas, individual y global.
- Navegación al recurso relacionado. El backend vuelve a comprobar permisos y
  disponibilidad; un recurso retirado u oculto tiene una salida comprensible.
- Sin polling continuo ni tiempo real obligatorio en la primera versión.

Leer una notificación no resuelve la acción pendiente a la que se refiere.

## 6. Criterios de generación y entrega

- Laravel decide qué se notifica y a quién. React solo lo presenta.
- Solo notifica un acontecimiento efectivo: nunca una operación fallida o
  revertida.
- Un fallo de entrega no revierte ni bloquea la operación deportiva.
- Un reintento o una repetición no produce avisos duplicados.
- El acontecimiento se genera sin conocer los canales que lo distribuirán.

### Restricciones técnicas detectadas

- **Guardas del grafo competitivo.**
  `backend/app/Services/CompetitionHistory/ScheduleGenerationPrerequisites.php`
  rechaza la generación de calendario si encuentra listeners u observers de
  Eloquent en modelos como `GameMatch`, `Category`, `Player` o `User`, o si
  cambia la huella de esos archivos o de los traits de notificaciones. Por
  tanto, generar avisos mediante observers de esos modelos bloquearía la
  generación. El [documento 39](39-competitive-history-deletion-guards.md)
  tampoco autoriza invocar `notify` dentro de las operaciones E6.
- **Transacciones.** Hay operaciones con raíz transaccional propia y otras que
  pueden anidarse. La generación debe esperar a la confirmación definitiva.
- **Cola síncrona.** Sin worker, la entrega se ejecutaría dentro de la propia
  petición.
- **Acontecimientos temporales.** Sin scheduler, nada se ejecuta al llegar la
  hora de una noticia programada, de un plazo de inscripción o de un
  recordatorio.

## 7. Recordatorios

Avisos previos a partidas programadas. Deben respetar:

- la fecha y el estado vigentes en el momento del envío;
- aplazamientos, cancelaciones y retiradas;
- la zona horaria `Europe/Madrid`;
- la prevención de duplicados;
- las preferencias del destinatario.

`scheduled_date` guarda la hora civil de Madrid y la aplicación trabaja en UTC:
no pueden compararse directamente. Este canal exige decidir antes la ejecución
de tareas programadas.

## 8. Web Push

Ampliación futura mediante estándares web, con:

- suscripción por dispositivo y autorización voluntaria;
- preferencias por tipo de comunicación;
- gestión de suscripciones revocadas o caducadas;
- estudio de compatibilidad entre navegadores, en especial iOS/iPadOS;
- evaluación de una PWA mínima, sin dar por necesarias funciones offline.

La infraestructura se decidirá tras validar la utilidad del canal y sus
implicaciones técnicas y jurídicas.

## 9. Privacidad y seguridad

Debe evaluarse antes de implementar lo que corresponda:

- RGPD, LOPDGDD y LSSI según el tipo de comunicación, con bases jurídicas
  diferenciadas y consentimiento cuando sea aplicable;
- separación entre comunicaciones operativas y promocionales;
- tratamiento de datos de menores;
- minimización, retención y eliminación, también al borrar una cuenta;
- autorización estricta: cada usuario accede solo a sus notificaciones privadas;
- protección de las suscripciones Web Push;
- información visible en pantallas de bloqueo.

La autorización de identidad pública deportiva no sirve como autorización para
notificar. Además, el texto de una notificación debe respetar esa misma
política cuando nombre a otra persona.

Los textos legales publicados no cambian ahora. Su revisión es requisito previo
cuando corresponda. En concreto, la [política de cookies](../legal/cookies.md)
declara que la web no incorpora service workers, algo que Web Push cambiaría.

## 10. Fuera de alcance

- Redis, WebSockets, Firebase, aplicaciones nativas, motores genéricos de
  reglas y plataformas comerciales de notificaciones.
- Tablas, endpoints y clases definitivos.
- Tareas programadas y refactorizaciones anticipadas.
- Cambios en reglas deportivas o flujos vigentes.
- Correo nuevo. Lo aplazado consta en el [roadmap](06-roadmap.md#correo-aplazado).

## 11. Cuestiones para la auditoría 6.D.2

### Dominio y producto

1. Destinatarios por acontecimiento: ambos integrantes de la pareja, el
   compañero de quien actúa, participantes retirados y usuarios inactivos.
2. Significado de «suspensión»: si equivale a `postponed` o exige otro concepto.
   Hay que decidir también si avisan los aplazamientos masivos al archivar una
   categoría y los partidos que una retirada deja sin disputar.
3. Resolución de una solicitud de cambio de fecha: qué se comunica en la
   confirmación y en el cierre administrativo, y si la falta de rechazo basta.
4. Qué hecho equivale a «publicar el calendario» y cómo tratar una regeneración.
5. Qué hecho acredita la clasificación para una fase nueva.
6. Cambios que se deshacen: resultado oficial reabierto, inscripción devuelta a
   pendiente o contenido ocultado después de notificarse.
7. Fuente de los comunicados del club: noticias, CMS u otra. No debe duplicar
   una existente.
8. Relación entre notificaciones y `pending-actions`, para no mostrar dos
   contadores contradictorios.
9. Avisos públicos para visitantes sin cuenta y forma de registrar su lectura.

### Arquitectura

10. Punto de generación compatible con las guardas del grafo competitivo y con
    las transacciones anidadas.
11. Garantía ante un fallo entre la confirmación de la operación y la creación
    del aviso: si se acepta la pérdida o se exige recuperación.
12. Clave de deduplicación por acontecimiento y destinatario.
13. Encaje del canal de base de datos de Laravel, incluidos borrado de usuarios,
    índices y retención.
14. Tratamiento de acontecimientos temporales sin scheduler, o condiciones para
    introducirlo.
15. Volumen esperado y suficiencia de la ejecución síncrona.
16. Momento de actualización del contador sin polling.
17. Contenido guardado como texto o como tipo y datos, para ser compatible con
    [ADR-046](07-decisions.md#adr-046--internacionalización-frontend-castellanovalenciano).

### Privacidad

18. Base jurídica de cada tipo de aviso y cuáles admiten desactivación.
19. Avisos a menores y, en su caso, a sus representantes.
20. Plazos de retención y textos legales que deben actualizarse antes de activar.
