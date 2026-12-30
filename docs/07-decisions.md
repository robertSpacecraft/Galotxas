# Decisiones arquitectónicas — Galotxas

## Propósito

Este documento registra las decisiones arquitectónicas relevantes (ADR simplificados) adoptadas durante el desarrollo del proyecto.

Su objetivo es conservar el contexto que motivó cada decisión para evitar reabrir debates ya resueltos.

No debe utilizarse para registrar tareas pendientes ni roadmap.

---

# Formato

Cada decisión debe incluir:

- Identificador.
- Estado (Aceptada, Sustituida o Rechazada).
- Fecha aproximada.
- Contexto.
- Decisión.
- Consecuencias.

---

# ADR-001 — Backend como fuente de verdad

Estado: Aceptada

Se decide que toda la lógica deportiva reside exclusivamente en el backend.

Consecuencias:
- React no calcula rankings.
- React no decide elegibilidad.
- Blade tampoco implementa reglas deportivas.

---

# ADR-002 — MariaDB como único motor soportado

Estado: Aceptada

El proyecto adopta MariaDB como único motor de base de datos.

Consecuencias:
- Eliminación de SQLite.
- Entorno de pruebas aislado con MariaDB.
- Migraciones orientadas a MariaDB.

---

# ADR-003 — API y Blade conviven

Estado: Aceptada

El backend ofrece simultáneamente:

- API REST.
- Panel administrativo Blade.

Ambas interfaces forman parte de la arquitectura oficial.

---

# ADR-004 — Resources por contexto

Estado: Aceptada

Cuando distintos consumidores requieren distinta información, se crean Resources independientes.

Ejemplos:

- PublicMatchResource
- ParticipantMatchResource
- ParticipantMatchResultReportResource
- PendingMatchActionResource

Se evita un único Resource con múltiples condicionales.

---

# ADR-005 — Desarrollo por bloques pequeños

Estado: Aceptada

Las implementaciones se realizan mediante bloques funcionales pequeños.

Cada bloque debe intentar incluir:

- pruebas;
- validación;
- documentación;
- commit independiente.

---

# ADR-006 — Documentación como fuente de contexto

Estado: Aceptada

La documentación forma parte del proyecto.

Las decisiones relevantes deben reflejarse en `/docs` y los principios estables en los distintos `AGENTS.md`.

---

# ADR-007 — Enfoque CMS basado en bloques estructurados

Estado: Aceptada

Se decide que la gestión de contenidos públicos se realizará mediante un sistema de bloques controlados (encabezado, texto, lista, imagen, documento) en lugar de permitir la inserción de HTML libre tipo WYSIWYG.

Contexto:
- El uso de HTML libre incrementa el riesgo de inyecciones XSS si la sanitización no es estricta.
- Un diseño consistente es más difícil de mantener si el administrador puede alterar los estilos incrustados.

Consecuencias:
- Mayor seguridad al evitar sanitización compleja de HTML en la base de datos y en React.
- React renderizará componentes nativos para cada tipo de bloque, asegurando que el diseño visual del frontend permanezca consistente.
- El panel de administración Blade requerirá una interfaz estructurada para agregar y ordenar estos bloques en lugar de un único editor de texto enriquecido.

---

# ADR-008 — Estrategia auth/token del frontend MVP

Estado: Sustituida parcialmente por ADR-035

Fecha aproximada: 2026-06

Contexto:
- El backend Laravel Sanctum ya emite tokens Bearer para la API.
- El frontend React consume endpoints privados de Mi Panel y mantiene rutas protegidas.
- Existían dos clientes Axios (`api.js` y `client.js`) con gestión parcial y divergente de errores de autenticación.

Decisión:
- Mantener en el MVP la autenticación Bearer con `token` y `user` en `localStorage`.
- Consolidar la instancia real de Axios en `client.js` y dejar `api.js` como alias compatible para evitar un refactor amplio.
- Limpiar siempre `token` y `user` ante `401`/`403` para impedir estado React/localStorage desincronizado.
- Mantener la migración a cookies `HttpOnly`/`SameSite`/CSRF como decisión futura, no incluida en este bloque.

Consecuencias:
- Los imports heredados de `api.js` y los nuevos de `client.js` comparten interceptores y comportamiento.
- `/player` depende de token y usuario local, y una sesión inválida termina limpiándose en el siguiente fallo autenticado.
- La estrategia actual sigue siendo adecuada para el MVP, pero no cierra la discusión de endurecimiento posterior con cookies seguras.

---

# ADR-009 — Datos de bloques CMS en JSON MariaDB

Estado: Aceptada

Fecha aproximada: 2026-06

Contexto:
- El CMS público necesita una base flexible para bloques controlados sin introducir HTML libre.
- Los tipos iniciales de bloque comparten una estructura común (`type`, orden y datos), pero cada tipo necesita atributos propios.
- MariaDB es el único motor soportado por el proyecto.

Decisión:
- Persistir los bloques CMS en `cms_blocks` con una columna `data` de tipo JSON gestionada por Laravel.
- Mantener el tipo de bloque en un enum controlado (`heading`, `text`, `list`, `image`, `gallery`, `button`, `document_link`).
- Serializar `data` mediante `PublicCmsBlockResource`, sin exponer campos internos como ids, claves foráneas o timestamps.

Consecuencias:
- La API pública entrega datos estructurados y evita almacenar HTML libre.
- React podrá renderizar componentes controlados por tipo de bloque.
- La validación fina de la forma de `data` deberá incorporarse cuando exista administración CMS o endpoints de escritura.

---

# ADR-010 — Autocompletar `published_at` al publicar páginas CMS

Estado: Sustituida por ADR-026

Fecha aproximada: 2026-06

Contexto:
- El panel admin permite cambiar una página CMS entre `draft` y `published`.
- El endpoint público solo considera visible una página publicada cuando `published_at` está vacío o no está en el futuro.
- En edición manual puede ocurrir que un administrador seleccione `published` sin introducir fecha.

Decisión:
- Cuando una página CMS se guarda con estado `published` y `published_at` vacío, el backend completa `published_at` con `now()`.
- Si el administrador proporciona una fecha, se respeta.
- Si el estado es `draft`, no se fuerza fecha de publicación.

Consecuencias:
- Publicar desde el panel tiene efecto inmediato aunque el campo de fecha quede vacío.
- Sigue siendo posible programar publicación introduciendo una fecha futura.
- La regla queda centralizada en el controlador admin de páginas CMS y cubierta por tests de creación.

Esta decisión se conserva como trazabilidad histórica. ADR-026 mantiene la publicación inmediata, pero formaliza `null` como valor significativo y deja de sustituirlo por `now()`.

---

# ADR-011 — Estructura MVP de `data` para bloques CMS

Estado: Aceptada

Fecha aproximada: 2026-06

Contexto:
- Los bloques CMS se almacenan como JSON para mantener flexibilidad sin HTML libre.
- El panel admin necesita validar una estructura mínima antes de persistir cada bloque.
- Todavía no existe subida real de imágenes o documentos.

Decisión:
- Mantener una estructura `data` explícita por tipo:
  - `heading`: `text` y `level`;
  - `text`: `text`;
  - `list`: `items`;
  - `image`: `url` y `alt`;
  - `gallery`: `urls`;
  - `button`: `label` y `url`;
  - `document_link`: `label` y `url`.
- Aceptar URLs `http(s)` y rutas internas que comiencen por `/`, excluyendo valores protocol-relative que empiezan por `//`.
- Convertir listas y galerías desde texto multilínea del panel admin a arrays.

Consecuencias:
- El endpoint público mantiene un contrato estable y sin HTML libre.
- React podrá renderizar por tipo de bloque sin interpretar contenido arbitrario.
- La futura subida de archivos deberá sustituir o complementar las URLs manuales sin romper el contrato público.

---

# ADR-012 — Ruta pública React para páginas CMS

Estado: Aceptada

Fecha aproximada: 2026-06

Contexto:
- Las páginas CMS públicas se identifican por `slug`.
- El frontend ya dispone de rutas públicas específicas para home, torneos, rankings, jugador y otras secciones.
- Una ruta raíz dinámica como `/:slug` podría colisionar con rutas presentes o futuras.

Decisión:
- Renderizar páginas CMS públicas bajo `/contenidos/:slug`.
- No introducir todavía un catch-all raíz.
- Consumir `GET /api/v1/cms/pages/{slug}` desde el servicio frontend CMS.

Consecuencias:
- Se evita romper rutas públicas existentes.
- Las páginas CMS quedan disponibles de forma explícita y reversible.
- Una futura fase podrá estudiar rutas limpias si se define una estrategia global de routing público.

---

# ADR-013 — Orden del índice público CMS

Estado: Aceptada

Fecha aproximada: 2026-06

Contexto:
- El índice público de páginas CMS debe ser descubrible y estable sin implementar todavía orden manual, categorías ni paginación.
- Las páginas ya tienen `published_at` como fecha funcional de publicación.

Decisión:
- Ordenar `GET /api/v1/cms/pages` por `published_at` descendente.
- Usar `id` descendente como desempate estable.
- No añadir campos nuevos de orden manual en CMS-5.

Consecuencias:
- Las páginas más recientes aparecen primero.
- El contrato queda documentado sin ampliar la base de datos.
- Una futura fase podrá introducir orden manual si se define una necesidad editorial clara.

---

# ADR-014 — Slugs institucionales CMS y seeder explícito

Estado: Aceptada

Fecha aproximada: 2026-06

Contexto:
- El CMS MVP debe servir páginas informativas enlazadas desde la navegación pública.
- El navbar no debe depender de rutas informativas estáticas o no implementadas.
- En desarrollo conviene disponer de páginas base sin sobrescribir contenido creado desde el panel.

Decisión:
- Fijar los slugs institucionales MVP: `prensa-media`, `nosotros`, `federaciones`, `academy`, `documentos` y `federarse`.
- Enlazar desde React a `/contenidos/{slug}` para las entradas institucionales principales.
- Crear `InstitutionalCmsPageSeeder` como seeder explícito, no llamado automáticamente desde `DatabaseSeeder`.
- El seeder solo crea páginas y bloques mínimos cuando el slug no existe.

Consecuencias:
- La navegación pública queda alineada con el CMS.
- Los entornos de desarrollo pueden poblar contenido institucional mínimo con un comando controlado.
- El contenido existente no se sobrescribe si un administrador ya ha creado una página con el mismo slug.

---

# ADR-015 — Contrato seguro por contexto para el workflow de resultados

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- El detalle público de partido ya utilizaba `PublicMatchResource` y ocultaba tanteos no validados y trazabilidad.
- El endpoint autenticado de workflow reutilizaba `MatchResource`, que podía incluir reportes, comentarios, responsables y emails aunque el usuario no participara.
- React ya distingue visualmente entre participante y usuario ajeno mediante `workflow.participates`.
- Al adoptarse esta decisión, el cliente frontend limpiaba globalmente la sesión ante respuestas `403`; ADR-035 sustituyó después ese criterio, pero se conserva la respuesta pública limitada para usuarios ajenos.

Decisión:
- Mantener respuesta `200` limitada para usuarios autenticados sin perfil de jugador o no participantes.
- Serializar su partido mediante `PublicMatchResource` y devolver todos los reportes del workflow a `null`.
- Crear `ParticipantMatchResource` para el partido del participante y `ParticipantMatchResultReportResource` para cada reporte que necesita React.
- Aplicar los Resources de participante también a las respuestas de `submit-result` y `confirm-result`.
- Mantener `MatchResultReportResource` en el contexto administrativo, donde la trazabilidad sí está autorizada.

Consecuencias:
- Un usuario ajeno puede seguir viendo el detalle público sin recibir datos privados ni perder su sesión.
- Los participantes conservan envío, confirmación, discrepancia y estados del workflow con el contrato mínimo necesario.
- Los emails, objetos de usuario, IDs internos de reporte y timestamps no forman parte del contrato del participante.
- La API aplica explícitamente el principio un contexto funcional ⇒ un Resource.

---

# ADR-016 — Resolución de la URL API del frontend por entorno

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- `frontend/.env.example` ya declaraba `VITE_API_BASE_URL`, pero el cliente Axios ignoraba la variable y fijaba `http://localhost:8080/api/v1`.
- Un build de producción con esa URL intentaría acceder al localhost del visitante.
- El proyecto mantiene una única instancia Axios compartida por los servicios frontend.

Decisión:
- Dar prioridad a `VITE_API_BASE_URL` y eliminar espacios exteriores antes de utilizarla.
- Usar `http://localhost:8080/api/v1` únicamente como fallback del servidor de desarrollo.
- Usar `/api/v1` como fallback de producción para permitir despliegue bajo el mismo dominio mediante proxy inverso.
- Mantener toda la resolución en `frontend/src/api/client.js`, sin duplicarla en servicios.

Consecuencias:
- Los builds de producción sin configuración explícita dejan de apuntar al localhost del visitante.
- Los despliegues con API en otro dominio deben proporcionar `VITE_API_BASE_URL` durante el build.
- El desarrollo local sigue funcionando sin crear un `.env` real.
- Los interceptores Bearer y de limpieza de sesión permanecen independientes de la URL configurada.

---

# ADR-017 — Pistas base explícitas y borrado administrativo conservador

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- El generador de liga heredado espera determinadas pistas, pero una instalación limpia no las crea de forma reproducible.
- `venues` solo contiene `name`, `location` y `description`; no existe un estado activo.
- Los partidos usan una clave foránea `nullOnDelete`, mientras que las solicitudes de reprogramación restringen el borrado de la pista solicitada.

Decisión:
- Gestionar pistas desde un CRUD Blade exclusivo para administradores usando únicamente los campos existentes.
- Crear `DefaultVenueSeeder` como seeder explícito, no incluido en `DatabaseSeeder`, con los nombres estables `Pista 1` a `Pista 5` y sin asumir IDs.
- Usar creación idempotente por nombre y no modificar registros que ya existan.
- Bloquear desde el panel el borrado de cualquier pista asociada a partidos o solicitudes de reprogramación, aunque una de las claves foráneas permita dejar el partido sin pista.
- No añadir `active` ni modificar todavía la selección principal de `GenerateLeagueScheduleService`.

Consecuencias:
- Una instalación puede preparar de forma controlada las pistas mínimas y gestionarlas posteriormente desde Blade.
- Repetir el seeder conserva la configuración administrativa existente.
- El calendario y la trazabilidad de reprogramaciones quedan protegidos frente a borrados administrativos accidentales.
- `SCHEDULE-1` sigue siendo necesario para eliminar los IDs mágicos y definir la consulta de pistas aptas para generación automática.

---

# ADR-018 — Todas las pistas configuradas participan en la generación de liga

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- La selección heredada reservaba nombres o IDs concretos para dobles de nivel 1 y usaba los IDs 2–5 para el resto.
- El modelo `Venue` no contiene modalidad, nivel, elegibilidad ni estado activo que permita expresar esa diferenciación como configuración de dominio.
- El calendario ya distribuye cruces en siete horarios distintos por pista y jornada.

Decisión:
- Consultar una sola vez todas las pistas existentes y ordenarlas por `id` para obtener un reparto estable.
- No depender de nombres, IDs concretos, secuencias consecutivas ni de `DefaultVenueSeeder`.
- Mantener los horarios y el orden de cruces existentes: por cada hora se recorren las pistas en el orden consultado.
- Permitir reutilizar una pista en horas diferentes, pero nunca duplicar pista y fecha/hora dentro de una liga generada.
- Fallar antes de crear datos si no existen pistas.
- Si una jornada supera los siete huecos por pista, lanzar un error dentro de la transacción para revertir rondas y partidos parciales.

Consecuencias:
- Una instalación con cualquier conjunto de pistas puede generar ligas sin preparar IDs o nombres especiales.
- Singles y dobles aplican la misma disponibilidad porque el esquema no expresa restricciones distintas.
- Una única pista admite hasta siete cruces por jornada; capacidades superiores requieren más pistas.
- La ausencia de colisiones queda garantizada dentro de la categoría generada; la coordinación entre categorías conserva la semántica heredada y queda como evolución futura.
- La disponibilidad avanzada, reservas, restricciones por modalidad y calendarios por pista permanecen fuera de alcance.

Nota de trazabilidad: ADR-018 completa la evolución que ADR-017 dejó expresamente para SCHEDULE-1. ADR-017 se conserva porque explica la decisión anterior de no mezclar el CRUD de pistas con el generador.

---

# ADR-019 — Desempates transitivos y deterministas en rankings

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- El ranking de categoría aplicaba enfrentamiento directo dentro de un comparador por parejas aunque el empate a puntos incluyera tres o más entradas.
- Un ciclo A vence a B, B vence a C y C vence a A produce relaciones no transitivas y puede hacer depender el resultado del algoritmo de ordenación.
- Los servicios agregados utilizaban el nombre como último criterio, pero dos jugadores pueden compartirlo.

Decisión:
- Agrupar primero el ranking de categoría por puntos.
- Aplicar enfrentamiento directo solo cuando el grupo empatado contiene exactamente dos entradas.
- Para grupos de tres o más, omitir el directo y ordenar por diferencia de juegos, juegos a favor, nombre y `entry_id`.
- Mantener el nombre como criterio heredado y usar el identificador únicamente cuando persiste la igualdad total.
- Añadir `player_id` como último criterio técnico en campeonato, temporada e histórico.
- Considerar `win_rate` un porcentaje en escala `0–100` en todo el contrato histórico.

Consecuencias:
- El comparador general vuelve a ser transitivo para empates múltiples.
- Repetir un cálculo con los mismos datos produce el mismo orden, incluso con nombres duplicados.
- El identificador garantiza estabilidad técnica; no representa mérito ni ventaja deportiva.
- No se introducen nuevos criterios como sets, average, fair play o miniligas entre empatados.

---

# ADR-020 — Reporte único e inmutable por lado y resolución atómica

Estado: Aceptada. **Actualizada por [ADR-064](#adr-064--validación-directa-de-resultados-y-discrepancia-explícita-r1)**: el primer resultado ya no espera al rival. El consenso automático queda solo para reportes pendientes anteriores a R1.

Fecha aproximada: 2026-07

Contexto:
- El workflow permitía localizar un reporte por partido y lado con `updateOrCreate`, de modo que el mismo jugador podía reenviarlo y sustituir su tanteo o comentario.
- En dobles, dos jugadores distintos representan al mismo lado y deben compartir una única declaración.
- La creación del segundo reporte, la comparación y el cambio del partido forman una sola decisión de dominio.

Decisión:
- Permitir un único reporte inmutable por partido y lado, respaldado por la restricción única de base de datos y por una comprobación explícita con mensaje de dominio.
- Considerar que el reporte de cualquier miembro de una pareja representa al lado completo.
- Bloquear la fila del partido y ejecutar dentro de una misma transacción la creación del reporte, la comparación y las transiciones de reportes y partido.
- Ante coincidencia, validar ambos reportes y fijar el resultado vivo del partido; ante discrepancia, marcar ambos como `conflict`, dejar vacíos tanteo y ganador y pasar a `under_review`.
- Conservar los reportes originales en conflicto cuando un administrador establece el resultado validado del partido; esta operación no crea una versión oficial de categoría.

Consecuencias:
- Un participante no puede corregir silenciosamente ni sobrescribir una declaración ya enviada; cualquier rectificación requiere intervención administrativa trazable.
- Los compañeros de dobles no pueden producir versiones rivales desde el mismo lado.
- Un fallo durante la comparación o resolución automática no deja un segundo reporte ni estados parciales persistidos.
- Los Resources seguros existentes no cambian: esta decisión afecta al comportamiento de dominio, no amplía el contrato de datos.

---

# ADR-021 — Contrato específico para acciones pendientes e inclusión informativa de revisiones

Estado: Aceptada. **Actualizada por [ADR-064](#adr-064--validación-directa-de-resultados-y-discrepancia-explícita-r1)**: `confirm_result` queda solo para reportes pendientes anteriores a R1. La discrepancia no es una acción pendiente.

Fecha aproximada: 2026-07

Contexto:
- El endpoint de acciones pendientes agrupaba partidos en varias colecciones solapadas y reutilizaba `MatchResource`, que contiene identificadores, responsables y trazabilidad innecesarios para Mi Panel.
- Un partido con reporte rival aparecía simultáneamente como pendiente de reporte y de confirmación.
- Los partidos `under_review` requieren visibilidad para el jugador, pero el dominio no permite nuevos reportes mientras se resuelve el conflicto.

Decisión:
- Devolver una colección plana con una única entrada por partido y los tipos `submit_result`, `confirm_result` o `under_review`.
- Crear `PendingMatchActionResource` como contrato del contexto y delegar la representación segura del partido en `ParticipantMatchResource`.
- Considerar `under_review` un aviso informativo enlazado al detalle, nunca una autorización para editar o reportar.
- Devolver una colección vacía a usuarios autenticados sin perfil de jugador.
- Mantener la representación por lado en dobles: ambos integrantes comparten la acción, pero cada consulta contiene una sola entrada por partido.

Consecuencias:
- React no deduce reglas deportivas ni combina colecciones potencialmente contradictorias.
- El Dashboard puede mostrar un contador directo a partir de la longitud de la colección.
- No se exponen reportes, comentarios, emails, usuarios ni trazabilidad administrativa.
- Cambiar o añadir tipos de acción exige revisar el contrato, los tests y su representación en Mi Panel.

---

# ADR-022 — Vitest y React Testing Library para la base de pruebas frontend

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- El frontend React no disponía de ejecución automatizada y solo se validaba mediante ESLint, build y comprobaciones manuales.
- Los flujos críticos necesitan proteger funciones puras, estados remotos e interacciones sin introducir todavía una infraestructura E2E completa.
- El proyecto utiliza React 19, Vite 8 y Node 22.

Decisión:
- Adoptar Vitest integrado en la configuración Vite como runner frontend.
- Usar React Testing Library, `jest-dom` y `user-event` para probar comportamiento accesible desde la perspectiva del usuario.
- Ejecutar componentes en jsdom con setup y limpieza centralizados.
- Mantener las suites junto al código cubierto y reutilizar una utilidad mínima con `MemoryRouter` y `AuthContext` opcional.
- Simular hooks y servicios de forma localizada, sin llamadas reales al backend, cobertura porcentual obligatoria ni snapshots masivos.
- Mantener E2E-1 como bloque independiente para navegador y sistema completos.

Consecuencias:
- `npm run test:run` se convierte en validación obligatoria de cambios frontend junto con lint y build.
- Los contratos críticos pueden evolucionar con regresiones rápidas y deterministas.
- jsdom no valida integración real con Laravel, comportamiento específico de navegador ni apariencia visual.
- Añadir cobertura debe responder a riesgo funcional, no a un porcentaje artificial.

Nota de trazabilidad: E2E-1 se implementó posteriormente mediante la decisión registrada en ADR-024. ADR-022 continúa aceptada porque Vitest/RTL y Playwright cubren capas distintas.

---

# ADR-023 — Actualizaciones de dependencias dirigidas y auditables

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- El MVP depende de ecosistemas npm y Composer con árboles de producción y desarrollo diferentes.
- Una actualización global puede introducir cambios funcionales o saltos principales no relacionados con el advisory que se intenta resolver.
- Los locks son la fuente reproducible de las versiones instaladas y deben mantenerse mediante sus gestores oficiales.

Decisión:
- Auditar por separado el árbol completo y el árbol de producción siempre que el gestor lo permita.
- Priorizar vulnerabilidades de producción y aplicar actualizaciones nominales del paquete afectado dentro de las versiones principales aprobadas.
- Permitir que npm o Composer actualicen las dependencias transitivas compatibles requeridas por ese paquete, sin editar manualmente los locks.
- No usar correcciones forzadas, actualizaciones globales ni saltos principales sin un bloque de migración específico.
- Ejecutar después la reauditoría y la regresión completa correspondiente, incluido E2E cuando cambien dependencias de runtime frontend o backend.

Consecuencias:
- Cada cambio de dependencias conserva un alcance identificable y una comparación antes/después.
- Las vulnerabilidades que requieran una migración principal permanecen documentadas en lugar de ocultarse mediante una actualización indiscriminada.
- `package-lock.json` y `composer.lock` solo cambian a través de npm y Composer.

---

# ADR-024 — Playwright en un stack E2E aislado y desechable

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- Vitest y los tests Feature validan sus capas de forma aislada, pero no recorren conjuntamente React, API, MariaDB y panel Blade en un navegador real.
- El smoke no puede utilizar la base de desarrollo ni depender de IDs o datos manuales.
- La versión de Chromium debe ser compatible con `@playwright/test` sin imponer una instalación global en WSL.

Decisión:
- Ejecutar Playwright con Chromium dentro de la imagen oficial fijada a la misma versión que `@playwright/test`.
- Levantar mediante `backend/docker/docker-compose.e2e.yml` un proyecto Compose separado con Laravel/Nginx, MariaDB `galotxas_e2e` sobre `tmpfs` y runner Playwright.
- Proteger `E2ESmokeSeeder` para que solo se ejecute con `APP_ENV=e2e` y `DB_DATABASE=galotxas_e2e`.
- Mantener una suite serial que narra el flujo crítico desde contenido público y Mi Panel hasta conflicto, resolución Blade y ranking.
- Desmontar contenedores, red y volúmenes al finalizar, también cuando la suite falla.

Consecuencias:
- `npm run e2e` prueba seis recorridos con frontend, backend y base reales sin tocar desarrollo.
- La ejecución es reproducible y no necesita navegador ni librerías Playwright instaladas globalmente en el host.
- Chromium es el único navegador cubierto en el MVP; una matriz adicional queda como evolución posterior.
- El smoke no sustituye tests Feature, Vitest ni QA visual/manual.

---

# ADR-025 — Gobernanza híbrida de contenido y arquitectura pública

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- El proyecto combina dominio competitivo, un CMS básico de páginas y bloques, páginas React estáticas y conocimiento estable en `knowledge/`.
- La navegación pública actual expone Torneos, Rankings, páginas institucionales y `/contenidos` sin una autoridad editorial única para todas las áreas.
- El Manual necesita contenido canónico versionado; las noticias, actividades e información institucional temporal deben poder actualizarse sin Git ni despliegue.
- La Escuela de Galotxas combina pedagogía estable con actividad operativa y no encaja por completo en una sola fuente.

Decisión:
- Adoptar tres canales: dominio Laravel mediante API, contenido administrable mediante CMS Laravel/Blade y conocimiento canónico mediante `knowledge/` y un futuro compilador build-time.
- Mantener el Manual estático desde `knowledge/` en su primera versión, sin base de datos, API Laravel, CRUD Blade, MDX o HTML ejecutable.
- Usar el CMS Laravel para el contenido que requiera edición administrativa, borradores, programación, archivos o actualización frecuente.
- Tratar la Escuela de Galotxas como sección pública híbrida e independiente del Manual: conocimiento pedagógico estable y actividad operativa administrable.
- Establecer React como capa de experiencia y presentación, nunca como fuente editorial.
- Mantener Blade como interfaz administrativa oficial; no crear un panel editorial React paralelo.
- Considerar `/contenidos` y sus páginas una estructura legada pendiente de inventario y migración, sin eliminarla ni cambiarla en la Fase 0.
- Organizar la arquitectura pública objetivo en Inicio, Competición, Aprende a jugar, Escuela de Galotxas y Club, con la zona autenticada separada.

Alternativas descartadas:
- Almacenar todo el contenido en el CMS: perdería la autoridad versionada y revisable del reglamento y los conceptos.
- Mantener todo el contenido en Markdown: impediría la edición operativa por administradores y la publicación temporal sin despliegue.
- Escribir contenido institucional o pedagógico directamente en JSX: convertiría React en fuente editorial y crearía duplicados difíciles de gobernar.
- Servir el Manual mediante una API Laravel o MDX en v1: añadiría persistencia o ejecución innecesarias antes de disponer de un contrato editorial validado.
- Situar la Escuela bajo `/manual/academy`: confundiría una sección educativa y operativa propia con el Manual, además de conservar una denominación pública legada.

Consecuencias:
- Cada nueva sección debe definir previamente fuente de verdad, responsables, publicación, URLs, multimedia, permisos, tests y documentación.
- Una misma pieza no puede mantenerse como copia editable en `knowledge/`, base de datos, React o seeders.
- El compilador, el contrato editorial, las nuevas rutas y las ampliaciones CMS requieren bloques posteriores; esta decisión no los implementa.
- El backend debe excluir contenido no publicable antes de responder y los Resources deben delimitar el contrato público.
- La migración de `/contenidos`, la duplicidad de Nosotros, el slug legado `academy`, el almacenamiento persistente y la protección de menores requieren auditoría y trabajo posterior.

---

# ADR-026 — Invariantes editoriales y estado derivado del CMS

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- El CMS admitía páginas nuevas publicadas antes de poder añadir bloques y permitía eliminar el último bloque de una página `published`.
- El filtro público ya interpretaba `published_at = null` como visible, mientras el controlador administrativo reemplazaba ese valor por `now()`.
- Una fecha futura se ocultaba correctamente en la API, pero Blade la presentaba como «Publicada».
- El formulario `datetime-local` no comunicaba la zona horaria utilizada.

Decisión:
- Crear siempre las páginas como `draft`; una petición manipulada que solicite `published` durante el alta falla de forma explícita.
- Permitir borradores vacíos, pero exigir al menos un bloque validado para pasar una página a `published`.
- Definir `status = published` y `published_at = null` como publicación inmediata, conservando el valor nulo.
- Derivar «Programada» cuando el estado persistido es `published` y la fecha es futura; no añadir un valor `scheduled` al enum ni al esquema.
- Considerar publicada una página `published` con fecha nula, pasada o igual al momento actual.
- Impedir eliminar el último bloque de una página con estado `published` hasta que un administrador la pase expresamente a borrador.
- Interpretar y mostrar el campo de fecha con la zona `config('app.timezone')`.

Alternativas descartadas:
- Mantener el autocompletado con `now()`: ocultaría la semántica explícita de publicación inmediata y divergiría del filtro público.
- Persistir un tercer estado `scheduled`: duplicaría información ya derivable de estado y fecha y exigiría migración sin aportar una transición distinta.
- Cambiar automáticamente la página a borrador al borrar su último bloque: introduciría una decisión editorial implícita e inesperada.
- Permitir páginas publicadas vacías y ocultarlas solo en React: rompería la invariancia del backend y convertiría al cliente en barrera editorial.

Consecuencias:
- El flujo administrativo es crear borrador, añadir bloques y publicar.
- Listado y detalle Blade distinguen Borrador, Programada y Publicada mediante un estado de presentación no persistido.
- Listado y detalle API conservan URLs, envelope y Resources y comparten la misma regla temporal.
- Las páginas ya publicadas conservan al menos un bloque a través de los flujos administrativos.
- Roles editoriales, trazabilidad, preview, revisiones, redirects, uploads y entidades específicas permanecen fuera de esta decisión.

---

# ADR-027 — Visibilidad explícita y jerárquica de la competición

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- Temporadas, campeonatos y categorías disponen de estados operativos, pero esos estados describen el ciclo deportivo y no una intención de publicación.
- Los endpoints públicos actuales aceptan campeonatos `pending` o `cancelled` y categorías `pending`; derivar su publicación del estado cambiaría comportamientos válidos y mezclaría responsabilidades.
- Fechas, apertura de inscripciones, calendarios y resultados tampoco expresan de forma estable si la administración desea mostrar una entidad.
- La incorporación del criterio no debe ocultar de forma repentina los registros existentes ni aplicar parcialmente filtros a unos endpoints y no a otros.

Decisión:
- Añadir el booleano no nullable `is_public` a temporadas, campeonatos y categorías.
- Mantener estado operativo y visibilidad pública como dimensiones independientes.
- Crear los registros futuros con `is_public = false` por defecto.
- Marcar con `is_public = true` los registros existentes durante la migración para preservar su accesibilidad anterior.
- Exigir una temporada pública para marcar público un campeonato, y campeonato y temporada públicos para marcar pública una categoría.
- Permitir ocultar una temporada o campeonato aunque existan descendientes con su flag activo.
- No propagar automáticamente el cambio del padre: cada descendiente conserva su visibilidad declarada para poder restaurar la rama.
- Gestionar y validar los flags desde el panel Blade mediante Form Requests y persistencia explícita.
- Excluir `is_public` de la asignación masiva y de la serialización Eloquent heredada para impedir que el CRUD API administrativo lo incorpore accidentalmente antes de 2B.5.
- Aplazar a 2B.4B la visibilidad efectiva y la aplicación conjunta de la jerarquía en todos los endpoints públicos.
- Mantener durante 2B.4A los controladores, Resources, rutas, envelopes y campos públicos anteriores; `is_public` no se serializa.
- Al implementar 2B.4B, mantener intactos rutas, envelopes y campos públicos; `is_public` continúa sin serializarse.
- Aplicar la visibilidad efectiva mediante scopes locales explícitos, sin global scopes, y reutilizar exactamente esas consultas en los métodos de instancia.
- Filtrar entidad raíz y relaciones anidadas antes de serializar; responder `404` en accesos públicos directos a una rama privada.
- Excluir de rankings y otros agregados públicos los partidos de ramas privadas mediante una opción explícita en los Services compartidos, manteniendo su comportamiento interno sin filtro.
- Mantener sin filtro público la administración, generación, datos personales y workflows de participantes.
- Sembrar explícitamente como pública sólo la jerarquía destinada a desarrollo público y E2E; conservar privadas las factories por defecto.
- En 2B.5, permitir que la API administrativa gestione `is_public` mediante los mismos Form Requests y reglas jerárquicas que Blade, con persistencia explícita y sin scopes públicos.
- Serializar esos CRUD mediante Resources administrativos dedicados; mantener `is_public` fuera de todos los Resources públicos.

Alternativas descartadas:
- Filtrar sólo por estado operativo: impediría combinaciones válidas como `pending + público`, `active + privado` o `cancelled + público`.
- Reutilizar fechas o ventanas de inscripción: expresan planificación deportiva, no intención de visibilidad.
- Mantener visibilidad implícita según calendario, resultados o relaciones: sería difícil de administrar, probar y explicar.
- Compartir un enum editorial con el CMS: confundiría entidades funcionales con páginas y bloques sujetos a borrador, programación y publicación editorial.
- Ocultar automáticamente todos los hijos al ocultar un padre: perdería la configuración declarada y obligaría a reconstruirla al restaurar la rama.

Consecuencias:
- El administrador puede configurar explícitamente la visibilidad sin alterar estados deportivos.
- Una rama puede conservar hijos declarados públicos mientras un padre la mantiene efectivamente oculta.
- Durante 2B.4A, persistencia, formularios y validación jerárquica quedaron preparados antes de modificar el contrato de lectura, y un registro privado siguió accesible temporalmente por la API pública.
- Los listados y relaciones públicas excluyen ramas privadas, y el conocimiento de un identificador no permite consultar directamente la entidad.
- Los agregados públicos no revelan indirectamente resultados de una rama privada.
- Ocultar un padre retira efectivamente la rama; restaurarlo recupera sólo los descendientes cuyo flag se conservó activo.
- No se añade un índice simple sobre `is_public`, de baja cardinalidad; la optimización queda supeditada a medir las consultas jerárquicas reales.
- Desde 2B.5, los CRUD API administrativos pueden consultar y modificar `is_public` con la misma jerarquía que Blade, sin alterar la visibilidad pública efectiva ni los contratos visitantes.

---

# ADR-028 — Cinco áreas canónicas y compatibilidad de la navegación pública

Estado: Sustituida parcialmente por ADR-033

Fecha aproximada: 2026-07

Contexto:
- Antes de 3B, Navbar exponía ocho enlaces públicos planos: Inicio, Torneos, Rankings, cuatro destinos CMS concretos y el índice técnico Contenidos.
- En ese momento, el router conservaba rutas funcionales de competición, una página React estática de Nosotros, rutas CMS bajo `/contenidos` y una zona de cuenta, pero no disponía de landings para organizar estos destinos.
- Nosotros está duplicado entre React y CMS; `academy` existe como slug legado, pero no acredita la futura arquitectura híbrida de Escuela.
- `knowledge/` contiene Reglamento y Conceptos, pero todavía no tiene contrato normalizado, compilador, artefactos React ni colecciones de Historia o Escuela.
- Retirar o redirigir rutas antes de disponer de contenido equivalente pondría en riesgo consumidores internos, marcadores, SEO y workflows funcionales.

Decisión:
- Fijar exactamente cinco áreas públicas de primer nivel: Inicio (`/`), Competición (`/competicion`), Aprende a jugar (`/aprende-a-jugar`), Escuela de Galotxas (`/escuela`) y Club (`/club`).
- Mantener identidad, acceso, registro, Mi Panel y cierre de sesión en una zona de cuenta separada del menú editorial.
- Conservar `/torneos`, `/rankings`, detalles de campeonato y categoría, standings, schedule y partidos como rutas funcionales secundarias de Competición, sin exigir que cambien de namespace.
- Mantener temporalmente `/contenidos` y `/contenidos/:slug` como infraestructura pública heredada del CMS, pero retirarlas del primer nivel final.
- Mantener `/nosotros` y `/contenidos/nosotros` hasta que el CMS tenga paridad canónica, se migren enlaces y se apruebe la compatibilidad.
- No equiparar ni redirigir automáticamente `academy` a Escuela de Galotxas o Aprende a jugar.
- Asignar fuentes diferenciadas: dominio Laravel para Competición; artefactos compilados desde `knowledge/` para Aprende a jugar; `knowledge/` futuro más CMS/backend para Escuela; CMS para Club; composición híbrida para Inicio.
- No registrar ni enlazar una landing sin propósito, fuente, contenido inicial mínimo, destinos, SEO, responsive y pruebas definidos.
- Aplazar aliases y redirects hasta que exista equivalencia. Los cambios con valor SEO deberán coordinar React Router con respuestas de servidor/CDN y canonical.
- Utilizar `09-public-navigation.md` como contrato operativo de rutas, clasificación, compatibilidad y gates 3B/3C.
- Aplicar el contrato progresivamente: en 3B el menú muestra sólo Inicio y Competición; las áreas pendientes no aparecen deshabilitadas, y Torneos y Rankings pasan a destinos secundarios de la landing mínima `/competicion`.
- Conservar todas las URLs deportivas e institucionales heredadas y no introducir redirects en 3B.
- Incorporar en 3C un sistema común de presentación para landings, compuesto por contenedor, cabecera, acciones, secciones, navegación secundaria y tarjetas-enlace, sin crear un Layout ni un `<main>` alternativos.
- Mantener esos componentes desacoplados de API Laravel, CMS y `knowledge/`: reciben contenido y destinos mediante props o `children` y no almacenan contenido editorial.
- Adoptar inicialmente la estructura común sólo en `/competicion`; la 404 reutiliza únicamente acciones y metadatos porque no es una landing editorial.
- Gestionar título y meta description mediante un componente mínimo y reversible por ruta; aplicar `noindex` local a 404 sin introducir canonical, Open Graph o robots globales.
- No crear en 3C rutas, enlaces o placeholders para Aprende a jugar, Escuela o Club, ni avanzar el contenido dinámico de Competición previsto para Fase 4.
- Aplazar el componente común de estados remotos hasta disponer de dos adopciones con semántica compatible; los patrones actuales de Torneos, Rankings, CMS y Mi Panel no justifican una abstracción segura dentro de 3C.
- Adoptar en 4A `GET /api/v1/seasons` como fuente primaria única de `/competicion`, porque ya entrega temporadas efectivamente públicas, campeonatos asociados y recuentos de categorías suficientes para el resumen; no duplicar la carga con `/championships` ni endpoints de detalle.
- Mantener Laravel como fuente y filtro de visibilidad: React preserva el orden recibido, no consulta ni vuelve a filtrar `is_public` y no infiere estados deportivos a partir de fechas.
- Separar en 4A la comunicación existente de `championshipsService`, el estado en `useCompetitionOverview`, la presentación en componentes específicos y la composición en `CompetitionPage`; loading, error, retry y vacío permanecen locales hasta acreditar una segunda adopción común.

Alternativas descartadas:
- Conservar los ocho enlaces planos: mezcla áreas, funciones deportivas, páginas institucionales y una ruta técnica sin jerarquía estable.
- Usar Torneos, Rankings y Competición simultáneamente como áreas de primer nivel: fragmentaría un mismo dominio funcional.
- Convertir `academy` en Escuela sólo por su nombre: atribuiría a una página genérica un alcance híbrido, operativo y de privacidad que no existe.
- Hardcodear contenido institucional o formativo en React para completar las landings: crearía fuentes editoriales duplicadas.
- Crear páginas “próximamente”: produciría rutas sin valor, metadatos débiles y falsos criterios de completitud.
- Mover todas las rutas deportivas bajo `/competicion`: rompería URLs funcionales sin aportar una necesidad demostrada.
- Aplicar redirects permanentes desde el primer cambio de Navbar: impediría una migración observable y reversible antes de validar paridad.
- Integrar Mi Panel como sexta área pública: mezclaría navegación editorial con permisos y estado de sesión.

Consecuencias:
- La auditoría 3A no cambió elementos visibles; 3B incorpora `/competicion` y una navegación progresiva compartida por desktop y móvil.
- Inicio y la landing dinámica de Competición están implementadas; Aprende a jugar, Escuela y Club conservan gates editoriales explícitos y no aparecen como enlaces deshabilitados.
- La retirada de un enlace del Navbar, la conservación de una URL y un redirect son decisiones independientes.
- Las rutas legadas pueden coexistir durante la migración sin convertirse en fuente canónica futura.
- Desktop y móvil comparten configuración, nombres, orden y estado activo; la cuenta es un grupo separado.
- Torneos y Rankings siguen operativos como navegación secundaria; las rutas heredadas no se eliminan ni redirigen.
- React dispone de fallback 404, aunque el estado HTTP real continúa dependiendo del hosting.
- Fase 3C aporta la estructura visual y técnica común, headings, enlaces y metadatos básicos, validada inicialmente en `/competicion` sin desarrollar su contenido en profundidad.
- Fase 4A utiliza esa base para presentar temporadas y campeonatos públicos con enlaces por ID, estados remotos y datos nullable seguros; los componentes comunes continúan sin conocer el contrato deportivo.
- La base común puede presentar datos del dominio, artefactos de `knowledge/` o contenido CMS sin conocer ni sustituir esas fuentes de verdad.
- La 404 deja de heredar el título de la ruta anterior y restaura su `noindex` al navegar; la cobertura de metadatos del resto de rutas continúa incompleta.
- Aprende a jugar, Escuela y Club siguen sin rutas ni placeholders; al cierre de 4A, los bloques 4B y 4C estaban pendientes. ADR-029 registra la implementación posterior de 4B y su seguimiento documenta el cierre de 4C.
- Consolidación institucional, migraciones, aliases, redirects, canonical, indexación de `/contenidos` y SEO completo quedan para bloques posteriores.

---

# ADR-029 — Preview histórico independiente y rutas deportivas contextuales

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- Fase 4A ya cargaba temporadas y campeonatos públicos en `/competicion`, mientras `/rankings` consumía el ranking histórico completo mediante `GET /api/v1/rankings/all-time`.
- El backend entrega el ranking en orden canónico, con participantes oficiales primero, provisionales después y `position = null` cuando todavía no existe puesto oficial.
- El detalle de campeonato enlazaba al detalle de categoría, pero no hacía visibles sus rutas existentes de clasificación y calendario; esas URLs se construían además en varios consumidores.
- La carga de temporadas y la de ranking tienen disponibilidad y fallos independientes.

Decisión:
- Reutilizar `championshipsService.getAllTimeRanking` y el endpoint existente; no añadir ni modificar API, Resources, seeders o reglas de visibilidad.
- Mantener dos recursos remotos independientes en `/competicion`: `useCompetitionOverview` para temporadas y `useAllTimeRanking` para el ranking. Cada uno conserva loading, error, retry, vacío, protección frente a respuestas obsoletas y contenido propios.
- Presentar exclusivamente las primeras cinco filas recibidas mediante un corte visual, sin ordenar, recalcular posiciones, ponderar puntos ni interpretar las reglas deportivas en React.
- Mostrar sólo nombre público, posición cuando existe, señal comprensible para la fila sin posición oficial, puntos ponderados cuando el contrato entrega un número y la lista de categorías cuando aporta contexto real. No presentar `player_id` ni otros campos técnicos.
- Mantener `Ver ranking completo` disponible en todos los estados y conservar `/rankings` como experiencia completa, sin aplicarle el límite del preview.
- Centralizar únicamente los generadores de las rutas deportivas existentes y usarlos para ofrecer desde campeonato y categoría accesos explícitos al detalle, standings y schedule.
- Mantener el preview separado de calendarios, partidos recientes, resultados y clasificaciones, que continúan fuera del alcance de 4B.

Alternativas descartadas:
- Ordenar o volver a numerar las filas en React: duplicaría reglas cuya fuente de verdad es Laravel y alteraría la distinción oficial/provisional.
- Acoplar temporadas y ranking en un único `Promise.all`: un fallo parcial ocultaría contenido válido y mezclaría reintentos independientes.
- Reutilizar directamente la tabla completa de `/rankings` dentro de la landing: introduciría densidad, paginación visual y responsabilidades impropias de un preview.
- Crear un endpoint agregado específico para la landing: ampliaría innecesariamente el contrato API cuando los dos endpoints públicos existentes ya cubren los datos.
- Incluir calendarios, standings o resultados en `/competicion`: adelantaría Fase 4C.
- Duplicar strings de rutas en cada tarjeta: mantendría divergencias evitables sin aportar flexibilidad.

Consecuencias:
- `/competicion` sigue siendo útil si sólo una de las dos cargas remotas responde correctamente y ofrece reintento específico para la que falla.
- El máximo de cinco es una decisión de presentación local, no un cambio de contrato ni de ranking; `/rankings` continúa mostrando su colección completa.
- En el estado inicial del seeder E2E no existen partidos validados y el preview presenta su vacío real. Tras validar resultados, refleja las filas reales del backend sin fixtures frontend.
- Las rutas de campeonato y categoría se conservan exactamente; no hay aliases, redirects ni rutas nuevas.
- Fase 4B queda completada y deja el cierre compositivo y de recorrido para Fase 4C.

Seguimiento de Fase 4C, 2026-07-19:
- Se mantiene la decisión de no reordenar ni recalcular datos deportivos: standings, rankings de campeonato, temporada e histórico muestran la `position` entregada por backend o un fallback neutral.
- Las raíces y generadores de detalle de la rama deportiva se concentran en el mismo contrato de rutas; los retornos son deterministas y no usan historial implícito.
- El detalle de categoría se limita a su entidad y contexto, mientras clasificación y calendario permanecen en sus URLs dedicadas mediante una navegación común con `aria-current`.
- La landing prioriza un único acceso a Torneos y conserva el enlace a Rankings dentro de su bloque histórico, sin duplicar acciones ni incorporar tablas, partidos o resultados.
- Fase 4C y la Fase 4 global quedan completadas sin cambiar backend, API, Resources, rutas, seeders, Home, Navbar o `knowledge/`.

---

# ADR-030 — Contrato y compilación build-time del conocimiento canónico

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:
- `knowledge/` ya contenía Reglamento y Conceptos reales, pero trece documentos compilables carecían de slug y no existían contrato ejecutable, validación global o artefacto consumible.
- React no puede convertirse en fuente editorial ni leer Markdown suelto desde el navegador.
- El Manual v1 no necesita Laravel, base de datos, API, CMS, MDX o HTML ejecutable.
- El repositorio no dispone de CI o configuración de despliegue que garantice que un build con raíz `frontend/` pueda acceder a la carpeta hermana `knowledge/`.

Decisión:
- Mantener `knowledge/` como única fuente canónica y editarla mediante Git y revisión humana.
- Compilar en Node antes del futuro renderizado, sin dependencias nuevas y con un parser limitado a los seis valores escalares reales del front matter.
- Exigir `id`, `slug`, `titulo`, `version`, `estado` y `ultima_revision`; derivar colección de la ruta y orden del sufijo numérico del ID.
- Compilar sólo `REG-001`–`REG-008`, `conceptos/elementos`, `conceptos/personas` y `conceptos/juego`; excluir instrucciones, README y `REG-000`, que declara no formar parte del reglamento.
- Validar ID único global, slug único por namespace, ruta lógica única, SemVer, fecha ISO real, estados `Borrador`/`Vigente`, headings, referencias y seguridad.
- Exigir exactamente un H1 como primer heading, coincidente con `titulo`, y una jerarquía H1–H6 sin saltos arbitrarios.
- Impedir que un documento `Vigente` referencie un documento que no esté también `Vigente`; permitir que un borrador futuro relacione borradores o vigentes mientras los destinos existan.
- Registrar la aprobación editorial humana de REG-001–REG-008 como Reglamento inicial `Vigente`, sin reformular contenido, reglas, terminología o referencias y conservando sus versiones actuales.
- Tratar cualquier modificación editorial futura como una revisión consciente: deberá revisar la versión y actualizar `ultima_revision` cuando corresponda.
- Rechazar HTML, JSX/MDX, scripts, iframes, eventos, código ejecutable, URLs peligrosas, imágenes y rutas que salgan de `knowledge/`.
- Generar JSON con `schemaVersion: 1`, orden explícito y sin timestamp, rutas absolutas, datos del sistema o HTML precompilado.
- Versionar `frontend/src/generated/knowledge/knowledge.json` y comprobar en tests su igualdad byte a byte con el corpus.
- No acoplar todavía `dev` o `build` a la generación. Mantener `knowledge:check` y `knowledge:build` explícitos hasta disponer de un contrato de CI/despliegue fiable.
- No importar el artefacto canónico en páginas, crear una proyección pública ni registrar rutas durante 5A o su normalización 5A.1.
- En 5B, generar `public-knowledge.json` como proyección separada que incluye exclusivamente documentos `Vigente`, omite colecciones vacías y no conserva estado, `sourcePath`, Markdown, rutas lógicas editoriales ni información de borradores.
- Transformar el Markdown público durante build a una estructura cerrada de bloques e inline nodes; rechazar cualquier sintaxis no soportada en lugar de interpretarla en el navegador.
- Resolver sólo referencias explícitas hacia IDs públicos y sus rutas React; bloquear la generación si el destino no existe o no es publicable.
- Versionar los dos artefactos y promoverlos de forma coordinada con temporales, copias anteriores y rollback para no dejar una pareja desincronizada.
- Permitir que React importe únicamente `public-knowledge.json` mediante un repositorio de esquema v1 y renderice los nodos con HTML semántico, `Link` y sin `dangerouslySetInnerHTML`.
- Registrar `/aprende-a-jugar`, `/aprende-a-jugar/manual`, los documentos de Reglamento y los tres grupos de Conceptos; utilizar la 404 existente para cualquier grupo, slug o forma no válida.

Alternativas descartadas:
- Hardcodear el contenido en JSX: duplicaría la fuente editorial y exigiría despliegues para cada corrección.
- Cargar Markdown directamente en el navegador: expondría archivos sin contrato y trasladaría parsing y seguridad al cliente.
- Importar Reglamento y Conceptos a Laravel o MariaDB: añadiría persistencia y sincronización sin necesidad funcional para el Manual v1.
- Duplicar el contenido en el CMS: crearía dos autoridades editables para las mismas reglas.
- Usar MDX: permitiría componentes y expresiones ejecutables dentro de la fuente canónica.
- Compilar HTML sin una política de sanitización y renderer aprobados: ampliaría la superficie de ejecución antes de construir la experiencia pública.
- Importar `knowledge.json` desde React y filtrar allí: introduciría borradores y metadatos editoriales en el bundle antes de aplicar la política de publicación.
- Usar un parser Markdown en navegador: duplicaría el contrato build-time y ampliaría la superficie de sintaxis y ejecución del cliente.
- Degradar silenciosamente nodos no soportados: podría publicar contenido incompleto o con semántica distinta de la fuente revisada.
- Ignorar el artefacto y regenerarlo automáticamente en cada build: el contexto de despliegue actual no garantiza acceso a `knowledge/` desde la raíz frontend.

Consecuencias:
- Un cambio estructural inválido falla con un diagnóstico localizado antes de producir una salida nueva.
- Fuente y artefacto versionado deben actualizarse en el mismo cambio; el JSON generado nunca se edita a mano.
- Dos compilaciones del mismo corpus producen los mismos bytes.
- Las rutas lógicas del artefacto canónico no son URLs públicas. La proyección asigna rutas públicas mediante helpers cerrados para Reglamento y Conceptos.
- El corpus alimenta en 5B una proyección de 40 documentos `Vigente`; un borrador futuro permanecerá en el JSON canónico y quedará completamente fuera del público y del bundle.
- Una normalización técnica no autoriza cambios de texto editorial: estado, fecha y marcadores estructurales se revisan separadamente del contenido semántico.
- Fase 5B queda implementada con una experiencia inicial funcional de Aprende a jugar y Manual.
- Cuando CI y despliegue estén definidos podrá revisarse la política de versionado y generación automática sin cambiar la autoridad editorial.

Seguimiento de Fase 5C, 2026-07-21:

- El repositorio conserva como unidad de navegación cada colección canónica y resuelve posición, anterior y siguiente sin wrap ni cruces entre Reglamento y los tres grupos de Conceptos.
- La tabla de contenidos consume exclusivamente `headings` H2–H6 ya compilados, conserva sus IDs y no analiza bloques o Markdown en el navegador.
- Los fragmentos forman parte de las URLs documentales existentes; el montaje diferido desplaza al destino tras navegación SPA o carga directa y sólo solicita foco programático cuando el usuario activa el índice.
- La navegación de contexto es local a Aprende a jugar y no establece un sistema global de breadcrumbs.
- Las tres páginas de Aprende se cargan mediante `React.lazy` y `Suspense`; repositorio, renderer y `public-knowledge.json` quedan fuera del chunk inicial sin cambiar rutas, metadatos, Navbar o 404.
- El esquema v1, el corpus, los artefactos, el backend, la API y el CMS permanecen inalterados. Fase 5C y la Fase 5 quedan completadas.

---

# ADR-031 — Escuela como vertical híbrida con dominio operativo propio

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:

- “Escuela de Galotxas” es una de las cinco áreas públicas aprobadas, pero `/escuela` no existe todavía y no aparece en el Navbar.
- `knowledge/` contiene Reglamento y Conceptos publicables, pero no una colección, metodología o programa pedagógico de Escuela.
- el CMS incluye una página genérica sembrada con slug `academy`; sus bloques no representan grupos, horarios, ubicaciones, periodos o solicitudes y el seeder no acredita el contenido real de cada entorno;
- Home y `/nosotros` contienen menciones React hardcodeadas que no son fuentes editoriales;
- las solicitudes de inscripción a campeonatos presuponen usuario y jugador y responden a una finalidad deportiva distinta;
- la futura Escuela puede involucrar menores, contacto y datos transaccionales con requisitos de minimización y autorización propios.

Decisión:

- tratar Escuela como una vertical híbrida independiente:
  - `knowledge/` será la única fuente de metodología, iniciación y recursos pedagógicos estables cuando exista contenido real y una colección aprobada;
  - Laravel/MariaDB será la fuente del programa permanente, niveles, horarios, ubicaciones, inscripciones, centros, actividades y datos personales;
  - Blade será la interfaz administrativa oficial de los dos subdominios: Escuela permanente y centros/actividades educativas;
  - una API pública específica filtrará la visibilidad y nunca expondrá alumnado, solicitudes, centros o actividades;
  - React será consumidor y capa de presentación de `/escuela`, nunca fuente editorial;
- permitir que la experiencia enlace al Manual existente sin copiar sus reglas;
- conservar temporalmente `academy` como contenido CMS legado, sin equipararlo, renombrarlo, redirigirlo o eliminarlo hasta inventariar datos y consumidores y disponer de paridad;
- representar la Escuela permanente mediante un `SchoolProgram` capaz de admitir varios registros, aunque el MVP administre uno y permita un único programa público;
- utilizar `SchoolLevel`, no `Category`, para una oferta extensible cuyo nivel inicial será infantil/juvenil;
- modelar horarios semanales con `SchoolSchedule` y día ISO 1–7, sin sesiones, excepciones o recurrencias complejas;
- crear `SchoolLocation` compartida por horarios y actividades, sin reutilizar `Venue`: el generador competitivo consume todas las filas de `venues` como pistas;
- recibir solicitudes públicas en `SchoolEnrollment` sin exigir cuenta; una sesión podrá asociarse opcionalmente sin sobrescribir datos ni crear `Player`;
- exigir teléfono y correo en toda solicitud, y representante y relación sólo cuando el participante sea menor al comparar nacimiento con fecha de solicitud;
- crear toda solicitud como pendiente y permitir únicamente los ciclos pendiente → activa → baja o pendiente → rechazada, conservando fechas e historial sin borrado normal;
- abrir o cerrar inscripciones desde `SchoolProgram`; el backend aplicará la restricción aunque React o el programa oculten el formulario;
- mantener fuera del MVP plazas, lista de espera, pagos, asistencia, perfiles académicos y adjuntos;
- representar centros reutilizables con `EducationalCenter` y actividades de nombre libre con `EducationalActivity`, sin asistentes nominales, cuentas de centro o API pública;
- implementar en el futuro `GET /api/v1/school` y `POST /api/v1/school/enrollments`; Blade seguirá sin API administrativa mientras sea su único consumidor;
- usar `/escuela` y la etiqueta “Escuela de Galotxas” cuando 6C supere los gates de contenido, backend, API y pruebas;
- tratar estas entidades como contrato de implementación de 6B, no como capacidades existentes;
- mantener Fase 6 abierta: 6A y 6A.1 cierran el contrato; 6B.1–6B.4 y 6C continúan pendientes.

Alternativas descartadas:

- usar `academy` como solución final: sólo ofrece una página CMS genérica y una URL técnica, con nombre y capacidades distintos;
- almacenar toda la Escuela en el CMS: forzaría bloques sin relaciones para información operativa y transaccional;
- almacenar toda la Escuela en `knowledge/`: convertiría fechas y oferta cambiante en contenido que necesita despliegue y no podría gestionar solicitudes;
- hardcodear la landing en React: duplicaría o inventaría contenido y eliminaría la edición administrativa;
- incorporar Escuela dentro de Aprende a jugar: confundiría una oferta operativa con el Manual canónico;
- reutilizar la inscripción deportiva o el perfil `Player`: impondría finalidad, estados, identidad y datos no justificados;
- reutilizar `Venue`: incorporaría colegios u otras sedes al conjunto que el generador de liga interpreta como pistas de Competición;
- exigir cuenta: excluiría el flujo público aprobado y confundiría identidad digital con admisión;
- registrar nominalmente asistentes de actividades con centros: ampliaría datos personales sin necesidad operativa;
- modelar desde 6A una plataforma educativa completa: introduciría pagos, asistencia, expedientes, calificaciones o perfiles sin necesidad real;
- publicar una ruta o enlace vacío mientras se construye el backend: violaría el gate de navegación funcional.

Consecuencias:

- 6B se divide en núcleo operativo, inscripciones, centros/actividades y lectura pública; cada bloque incorporará administración, validación, tests y documentación.
- 6C podrá ampliar `knowledge/` sólo si hay material aprobado; en caso contrario, enlazará el Manual y compondrá únicamente datos operativos reales.
- el contrato funcional ya no depende de preguntas bloqueantes, pero los nombres de columnas y detalles técnicos deberán validarse al crear migraciones y Resources.
- el CMS genérico conserva utilidad para piezas no estructuradas, pero no se convierte en una segunda fuente de niveles, horarios, solicitudes, centros o actividades.
- el canal público de contacto, los textos de aceptación, la conservación, la reinscripción compleja y varios programas públicos son decisiones futuras no bloqueantes para iniciar 6B.1.
- los textos de aceptación, la política de conservación extraordinaria, cualquier multimedia futura y la migración de `academy` se resolverán por bloques explícitos antes de ampliar la superficie pública.

Seguimiento de Fase 6B.1, 2026-07-28:

- Se implementan `SchoolProgram`, `SchoolLevel`, `SchoolLocation` y `SchoolSchedule` como núcleo operativo administrado exclusivamente mediante Blade.
- `SchoolLocation` exige nombre y localidad y conserva dirección, orden y notas administrativas opcionales; continúa separada de `Venue`.
- Los registros nacen privados o inactivos. La visibilidad efectiva se expresa mediante scopes de modelo y conjuga programa público, nivel activo y público, horario activo y ubicación activa sin modificar flags hijos.
- `SchoolDayOfWeek` representa el día ISO 1–7 como enum entero; un índice compuesto rechaza horarios exactamente duplicados y permite solapamientos parciales.
- MariaDB garantiza un único programa público mediante una columna generada nullable con índice único. `SchoolProgramService` añade transacción, bloqueo y un error de validación comprensible, sin despublicar otro programa.
- Las claves foráneas y los flujos Blade aplican borrado conservador. No se crean datos sembrados, inscripciones, centros, actividades, API, Resources, ruta React, Navbar o contenido pedagógico.
- Fase 6 continúa abierta con 6B.2–6B.4 y 6C pendientes.

Seguimiento de Fase 6B.2, 2026-07-28:

- Se implementan `SchoolEnrollment` y el enum string-backed `pending`, `active`, `rejected` y `withdrawn`. Toda alta pública o manual nace pendiente.
- La minoría de edad se calcula de forma centralizada respecto de `requested_at`; el mismo día del 18.º cumpleaños ya es adulto. Los menores exigen representante y relación, mientras los adultos normalizan esos campos a `null`; teléfono y correo son siempre obligatorios.
- `POST /api/v1/school/enrollments` es anónimo y admite una cuenta Sanctum opcional obtenida sólo de la sesión. Resuelve el único programa público abierto, acepta un nivel público y activo opcional y devuelve `201` sin identificador, estado o datos personales.
- El limitador `school-enrollments` permite cinco intentos por minuto por IP y hash SHA-256 del correo normalizado. Cuando el programa no está disponible, un único `409` evita distinguir ausencia, privacidad o cierre.
- `SchoolEnrollmentService` aplica en transacciones sólo `pending → active`, `pending → rejected` y `active → withdrawn`; activar exige nivel activo del programa, la reasignación sólo se admite en activas y la baja conserva `activated_at`.
- MariaDB garantiza la coherencia programa–nivel mediante clave foránea compuesta. Programa y nivel usan borrado restrictivo; eliminar una cuenta conserva la inscripción con `user_id = null`.
- Blade ofrece listado, filtros, contadores, alta manual pendiente, detalle, edición limitada y acciones explícitas, sin `destroy`, API administrativa, reactivación o edición directa de estados y fechas.
- No se crean seeders, `Player`, centros, actividades, lectura pública, Resources, React, ruta `/escuela`, Navbar o contenido pedagógico. Fase 6 continúa abierta con 6B.3, 6B.4 y 6C pendientes.

Seguimiento de Fase 6B.3, 2026-07-28:

- Se implementan `EducationalCenter` y `EducationalActivity` como subdominio operativo separado de `SchoolEnrollment`, administrado exclusivamente mediante Blade.
- Los centros admiten nombre libre no único, localidad, contacto opcional, activación y notas privadas. Nacen inactivos para exigir revisión antes de recibir actividades.
- Las actividades usan nombre libre, fecha, horas opcionales emparejadas, alumnado previsto nullable, `SchoolLocation` opcional y el enum string-backed `planned`, `completed` y `cancelled`.
- `EducationalActivityService` crea siempre en `planned` y aplica transaccionalmente sólo `planned → completed` o `planned → cancelled`. Completar exige alumnado previsto positivo; no existe reactivación ni edición arbitraria del estado.
- `SchoolLocation` se comparte con actividades sin reutilizar `Venue`. Un centro o ubicación inactivos bloquean asociaciones nuevas, pero conservan las relaciones históricas si no se cambian.
- El borrado es conservador: centros y ubicaciones con actividades quedan protegidos; sólo una actividad todavía planificada puede eliminarse. Completadas y canceladas permanecen como histórico.
- No se registran alumnos nominales, cuentas de centro, asistencia, pagos o adjuntos. No se crean seeders, API pública o administrativa, Resources, React, ruta `/escuela`, Navbar o contenido pedagógico. Fase 6 continúa abierta con 6B.4 y 6C pendientes.

Seguimiento de Fase 6B.4, 2026-07-28:

- Se implementa `GET /api/v1/school` como lectura anónima del único agregado público. La ausencia de programa público responde `200` con `data: null` y no diferencia ausencia, privacidad o configuración incompleta.
- `SchoolPublicOverviewService` concentra visibilidad efectiva, selección restringida de columnas, eager loading y orden de niveles y horarios. El controlador invocable no contiene consultas ni reglas de serialización.
- Cuatro Resources públicos aplican allowlists para programa, nivel, horario y ubicación. El contacto conserva siempre `phone` y `email` nullable; la ubicación habitual sólo aparece activa y un nivel efectivo puede publicarse con `schedules: []`.
- Se exponen únicamente los IDs mínimos de nivel, horario y ubicación. Programa, flags, órdenes, claves foráneas, notas, timestamps, inscripciones, alumnado, usuarios, centros y actividades permanecen fuera del contrato.
- Los horarios utilizan día ISO 1–7, horas `HH:MM` y orden por día, hora inicial, orden administrativo e ID. La cantidad de consultas permanece constante al crecer niveles, horarios y ubicaciones.
- `POST /api/v1/school/enrollments`, su limiter y su respuesta permanecen intactos. No se crean migraciones, seeders, frontend, `/escuela`, Navbar o contenido pedagógico. Fase 6 continúa abierta con 6C pendiente.

Seguimiento de Fase 6C, 2026-07-30:

- Se publica `/escuela` mediante una feature React diferida que consume los contratos GET y POST existentes con la instancia Axios común, sin cambiar backend, modelos o API.
- La landing presenta programa, apertura, niveles, horarios, ubicaciones y contacto en el orden autorizado. `data: null`, datos parciales, cierre y error de lectura conservan una página válida y el enlace al Manual.
- El formulario admite menores y adultos sin cuenta obligatoria. El helper local controla sólo la interfaz del representante; Laravel conserva la decisión definitiva. `201`, `409`, `422`, `429` y fallos generales mantienen el contrato opaco y los datos personales no se persisten.
- El Navbar incorpora “Escuela de Galotxas” en cuarta posición y Home sustituye su referencia pública “Academy” por un enlace a `/escuela`. El CMS `academy`, su URL y sus datos no cambian ni reciben redirect.
- No se crea colección pedagógica, contenido hardcodeado, multimedia, nuevos endpoints, API administrativa o dependencia. `frontend/src/features/school/` no importa el artefacto Knowledge y sólo enlaza al Manual.
- La falta de textos aprobados de privacidad y aceptación queda como deuda operativa antes de abrir inscripciones en producción; no se inventa consentimiento en React.
- SCHOOL-PUBLIC-EXPERIENCE-1, 312 tests frontend, 21 E2E, la regresión School 80/557 y la suite backend 356/2708 cierran 6C y la Fase 6.

Seguimiento de Fase 6C.1, 2026-07-30:

- La aceptación de 6C se suspendió al detectar que la limpieza posterior compartía el proyecto Compose de desarrollo y había eliminado su volumen local.
- 6C.1 separa desarrollo, tests backend y E2E, añade guardas previas a toda limpieza y revalida íntegramente 6C sin cambiar el dominio, los contratos GET/POST o Knowledge.
- Tras completar backend, frontend, E2E, hashes y prueba de no destrucción, se restablece el cierre de 6C y la Fase 6.

---

# ADR-032 — Proyectos Compose y recursos de prueba obligatoriamente aislados

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:

- El archivo `backend/docker/docker-compose.yml` reunía servicios de desarrollo y un perfil de tests backend.
- Los contenedores locales usaban nombres fijos, mientras la red y el volumen pertenecían al proyecto Compose derivado del directorio `backend/docker`.
- Un `down --volumes --remove-orphans` sin `--project-name` resolvió el proyecto `docker`, alcanzó los servicios de desarrollo y eliminó el volumen persistente local.
- E2E ya usaba un archivo y nombre de proyecto propios, pero su cleanup no verificaba la configuración resuelta ni la propiedad de los recursos antes de ejecutar.
- `APP_ENV`, el nombre de la base o el perfil activado no delimitan qué recursos considera Compose parte de un proyecto.

Decisión:

- mantener tres proyectos explícitos e incompatibles: `galotxas`, `galotxas-test` y `galotxas-e2e`;
- utilizar archivos Compose separados para desarrollo, tests backend y E2E;
- declarar `name:` en cada archivo y pasar además `--project-name` desde los comandos y runners oficiales;
- reservar el único volumen persistente para desarrollo y usar `tmpfs` sin volumen Docker en los dos entornos de prueba;
- asignar una red diferente a cada proyecto y prohibir referencias cruzadas a red, volumen o base;
- eliminar `container_name` para que todos los nombres incluyan el prefijo de proyecto;
- centralizar PHPUnit y E2E en runners que validan `docker compose config` antes de levantar o limpiar;
- permitir cleanup automático únicamente mediante un helper que exige entorno, proyecto y archivo explícitos, vuelve a ejecutar las guardas y actúa sólo sobre ese proyecto;
- mantener regresiones negativas para proyecto, archivo, entorno, base, volumen y nombres inseguros;
- inventariar recursos antes, durante y después de una validación integral;
- no reconstruir, migrar, sembrar o restaurar la base de desarrollo como parte de una prueba.

Alternativas descartadas:

- conservar un único archivo con perfiles: el perfil selecciona servicios, pero no crea una frontera de propiedad para `down`;
- depender del nombre de la carpeta: cambia según la ubicación y produjo la colisión;
- depender sólo de `APP_ENV` o `DB_DATABASE`: protegen comportamiento de aplicación, no recursos Docker;
- mantener nombres fijos en desarrollo: impiden simultaneidad y ocultan el proyecto propietario;
- compartir el volumen local como `external`: expondría datos de desarrollo a pruebas destructivas;
- documentar un comando seguro sin guarda ejecutable: no evita regresiones o variables manipuladas;
- usar limpieza global o por coincidencia de nombres: puede alcanzar proyectos ajenos.

Consecuencias:

- `docker-compose.yml` deja de ofrecer el perfil `test`; la entrada oficial pasa a `backend/scripts/run-tests.sh`.
- PHPUnit y Playwright crean redes y contenedores con prefijos distinguibles y bases efímeras.
- La limpieza falla de forma segura si el proyecto, el archivo o la configuración no son los esperados.
- El volumen de desarrollo no aparece en configuraciones de test ni puede ser eliminado por sus runners.
- Los comandos manuales de desarrollo deben incluir proyecto y archivo explícitos.
- La recuperación de datos locales es una operación humana separada; 6C.1 no crea un volumen nuevo ni inventa datos perdidos.
- La decisión es transversal y se documenta en `13-docker-environment-isolation.md`; no modifica ADR-031 ni los contratos de Escuela.

---

# ADR-033 — Navegación agrupada y contrato institucional del MVP

Estado: Aceptada

Fecha aproximada: 2026-07

Contexto:

- ADR-028 definió cinco áreas planas cuando Aprende, Escuela y Club todavía no
  estaban implementados.
- Aprende a jugar, Manual y Escuela ya tienen rutas y funciones distintas, pero
  comparten una intención de descubrimiento para quien quiere conocer o
  aprender el juego.
- Escuela mantiene un dominio Laravel independiente y no debe fusionarse con la
  fuente Knowledge.
- El contenido institucional continúa disperso entre `/nosotros`, páginas CMS
  bajo `/contenidos` y afirmaciones de Home; Contacto y legal no existen.
- Una landing `/club` no tiene contenido o tarea propia adicional a Quiénes
  somos, Contacto, Federarse y Documentos.
- El CMS puede administrar páginas y bloques estructurados, pero no resuelve
  por sí solo rutas canónicas, aliases, redirects, footer o revisión humana.

Decisión:

- conservar `Inicio` y `Competición` como enlaces directos;
- sustituir las áreas planas Aprende a jugar y Escuela por un disclosure
  `Aprende`, con hijas ordenadas `Aprende a jugar`, `Manual y reglas` y
  `Escuela de Galotxas`;
- mantener las rutas y fuentes de las tres hijas: Knowledge para Aprende/Manual
  y Laravel operativo para Escuela;
- utilizar `Club` como disclosure, no como enlace o landing;
- fijar como hijas `/club/quienes-somos`, `/club/contacto`,
  `/club/federarse` y `/club/documentos`;
- mantener Cuenta como grupo hermano separado;
- utilizar una sola configuración y el mismo árbol en desktop y móvil, con
  botones de revelación, `aria-expanded`, `aria-controls`, foco visible,
  cierre al navegar y Escape con retorno de foco;
- aplicar `aria-current="page"` sólo al enlace exacto y representar los
  descendientes mediante el estado visual de su rama, sin anunciar como actual
  una URL distinta;
- asignar el contenido institucional al CMS, React a presentación/navegación y
  reservar Knowledge para conocimiento estable del juego;
- elegir Contacto informativo mediante CMS, sin formulario ni almacenamiento
  de solicitudes en el MVP;
- mantener `/nosotros` y las URLs `/contenidos/...` durante una migración con
  paridad y aliases temporales; aplazar redirects permanentes hasta coordinar
  enlaces, canonical, servidor/CDN y rollback;
- excluir `academy` de cualquier equivalencia automática con Escuela;
- definir un footer global obligatorio para Quiénes somos, Contacto, Federarse,
  Documentos, privacidad, aviso legal, identidad oficial y copyright;
- mostrar Prensa, Federaciones, redes, accesibilidad y cookies sólo cuando
  exista contenido, responsable o aplicabilidad confirmados;
- registrar plantillas, matriz legal, checklist School y gates en
  `15-mvp-editorial-and-navigation-contract.md`;
- mantener abierta la política de identidad pública de participantes como gate
  humano de publicación.

Alternativas descartadas:

- conservar cinco áreas planas: ocupa el primer nivel con destinos relacionados
  y dificulta incorporar la vertical institucional;
- hacer de `Aprende` un enlace a `/aprende-a-jugar`: convertiría el padre y una
  hija en destinos indistinguibles;
- integrar Escuela técnicamente en Aprende o Knowledge: rompería su contrato
  Laravel y la separación de fuentes;
- usar `La entidad`, `Sobre nosotros` o `Información` como padre: son
  respectivamente burocrática, redundante o demasiado genérica;
- crear `/club`: duplicaría las cuatro tareas sin propósito independiente;
- usar rutas raíz `/contacto`, `/federarse` y `/documentos`: pierde agrupación y
  no aporta compatibilidad existente;
- enlazar directamente `/contenidos/:slug` como arquitectura final: expone una
  estructura técnica y acopla URL pública a persistencia;
- implementar un formulario de contacto por defecto: introduce datos,
  privacidad, entrega y abuso sin necesidad operativa aprobada;
- aplicar redirects en 7C: eliminaría la coexistencia reversible antes de
  acreditar paridad;
- cerrar una política de nombres deportivos sin revisión humana: afectaría
  privacidad, menores y Resources públicos sin mandato suficiente.

Consecuencias:

- ADR-028 queda sustituida sólo en su topología plana y en la landing `/club`;
  conserva cuenta separada, rutas deportivas, compatibilidad y fuentes.
- Durante 7B el Navbar no cambia; disclosures, rutas Club y footer se
  implementarán en 7C/7D con contenido real y pruebas.
- Escuela aparece bajo Aprende por descubrimiento, pero sigue siendo una
  vertical independiente.
- Las cuatro páginas Club tienen URL canónica estable sin duplicar su cuerpo en
  JSX.
- CMS y URL canónica pueden evolucionar de forma independiente durante la
  migración.
- Contacto no exige backend adicional para el MVP.
- Prensa y Federaciones pueden omitirse sin crear enlaces vacíos.
- Legal, contenido, imágenes, datos School e identidad deportiva siguen siendo
  gates humanos; Fase 7 y el MVP permanecen abiertos.

Aplicación en 7D.1:

- la configuración única, los disclosures Aprende/Club, Cuenta separada, Home
  y el footer global quedan implementados y validados;
- el footer publica identidad, cuatro rutas Club y redes confirmadas, pero no
  crea enlaces legales sin contenido;
- privacidad, aviso legal y cookies si aplica se separan como 7D.2; Fase 7D,
  Fase 7 y el MVP permanecen abiertos;
- no se introducen `/aprende`, `/club`, aliases, redirects o cambios de fuente
  editorial.

Seguimiento 7D.2A, sin ADR nuevo:

- se confirma `Club Galotxes de Monover` como denominación jurídica y `Club
  Galotxes Monòver` como denominación pública;
- se confirman CIF y domicilio social como datos legales y administrativos del
  club, sin elevarlos a certificación registral;
- la referencia estatutaria histórica acredita la fecha de constitución y
  apoya los fines, cuya adecuación normativa vigente sigue pendiente;
- Jorge Sánchez Romero queda confirmado como presidente y responsable web, y
  la Junta completa queda confirmada para publicación institucional; su
  inscripción, mandato y la representación legal general siguen pendientes de
  acreditación expresa;
- el registro deportivo y la relación federativa administrativa vigente
  permanecen pendientes; FedPiVal se registra sólo como organismo de referencia
  comunicado;
- para adultos se cierra alias deportivo o, si falta, nombre más inicial del
  primer apellido; menores e implementación backend permanecen como gate;
- `EST-REF-001` se conserva como referencia histórica fuera del Manual;
- la auditoría de cookies observa recursos remotos previos y exige resolver en
  7D.2B si se autocustodian/eliminan o qué mecanismo procede;
- los borradores legales son internos, no publicables, y no crean rutas,
  enlaces, CMS ni activación de Contacto.

Estas precisiones desarrollan gates ya previstos por ADR-033 y ADR-034. No
cambian la topología, las fuentes editoriales ni el diseño funcional, por lo que
no requieren una decisión arquitectónica adicional.

---

# ADR-034 — Contacto institucional persistente, opcional y desactivado por defecto

Estado: Aceptada

Fecha aproximada: 2026-08

Contexto:

- ADR-033 eligió inicialmente Contacto informativo mediante CMS y descartó un
  formulario en el MVP por no existir necesidad operativa aprobada.
- La decisión humana posterior exige un formulario público, pero todavía no
  están aprobados el texto de privacidad, la retención, el responsable, el
  destinatario ni la configuración productiva.
- El correo directo no garantiza conservación, trazabilidad o recuperación
  ante fallos de entrega, y un endpoint anónimo necesita límites y antispam.
- El cuerpo institucional continúa siendo contenido administrable: introducir
  copy en React, migraciones o seeders crearía una segunda fuente editorial.
- La auditoría confirma que `frontend/dist` está ignorado y contiene únicamente
  artefactos Vite derivados de fuentes versionadas.

Decisión:

- mantener `CmsPage`/`CmsBlock` como única fuente editorial de Quiénes somos,
  Contacto, Federarse y Documentos, con carga manual primero en borrador;
- incorporar `ContactRequest` como dominio funcional separado, con nombre,
  correo, asunto, mensaje, estado, `consent_at`, HMAC de IP y timestamps;
- no guardar IP en claro, teléfono, adjuntos, DNI, user agent o cookies;
- exponer `GET /api/v1/contact/config` con sólo `enabled` y
  `POST /api/v1/contact-requests` con un acuse mínimo;
- validar una allowlist, aceptación, honeypot y un límite de cinco solicitudes
  cada diez minutos mediante clave HMAC de IP y correo normalizado;
- persistir antes de notificar; hacer la notificación opcional, sin proveedor ni
  destinatario hardcodeados, y conservar un 201 si el correo falla;
- ofrecer en Blade listado, filtro, detalle, lectura y cierre, sin editar,
  borrar, responder, exportar o reabrir;
- mantener `CONTACT_FORM_ENABLED=false` y
  `CONTACT_NOTIFICATION_ENABLED=false` como defaults hasta superar privacidad
  y operación;
- preparar sólo un servicio React aislado en 7C.1, sin ruta o interfaz visible;
- conservar los assets fuente en `public`/`src/assets` y tratar `dist` como
  salida generada no editable.

Alternativas descartadas:

- conservar sólo el contacto informativo de ADR-033: ya no satisface la
  decisión funcional aprobada;
- enviar correo sin persistencia: perdería mensajes ante fallos y no permitiría
  una bandeja administrativa;
- hacer obligatoria la notificación o elegir ahora un proveedor: acoplaría el
  dominio a infraestructura todavía no decidida;
- activar el formulario por defecto: publicaría tratamiento de datos antes de
  cerrar sus bases y operación;
- almacenar IP en claro o telemetría adicional: excede la minimización necesaria
  para el MVP;
- crear contenido o páginas Club mediante código: duplicaría la fuente CMS;
- usar o versionar `dist` como fuente de assets: acoplaría la aplicación a
  nombres compilados inestables.

Consecuencias:

- esta decisión sustituye exclusivamente la elección “Contacto sin formulario”
  de ADR-033; mantiene su navegación, rutas canónicas, CMS, compatibilidad y
  resto de gates;
- 7C.1 puede cerrar la infraestructura sin publicar una experiencia Club;
- privacidad, retención, destinatario, operación, contenido, imágenes y
  aceptación humana bloquean la activación y 7C.2;
- un fallo de correo no pierde una solicitud ya persistida y no filtra detalles
  al remitente;
- Fase 7 y el MVP permanecen abiertos.

Aplicación posterior: 7C.2 implementa la UI condicionada prevista por esta
decisión sin cambiar sus defaults ni sus gates productivos. El cuerpo de
Contacto continúa en CMS y el formulario sólo se monta con `enabled: true`.
No se requiere un ADR nuevo porque la arquitectura y alternativas ya quedaron
cubiertas por ADR-033 y ADR-034.

---

# ADR-035 — Proyección pública fail-closed, sesión mínima y recursos locales

Estado: Aceptada

Fecha aproximada: 2026-08

Contexto:

- las respuestas anónimas de competición exponían identificadores y objetos de
  participante desde los que React podía reconstruir nombres civiles;
- el dominio conoce `birth_date`, pero no modela una autorización específica
  para publicar la identidad de un menor;
- React persistía tanto el Bearer como el perfil autenticado en
  `localStorage`, aunque `/me` ya permite restaurar la sesión;
- frontend, bienvenida Laravel y panel Blade iniciaban cargas no esenciales a
  Google Fonts, Bunny Fonts y jsDelivr antes de una acción del usuario.

Decisión:

- centralizar en Laravel `public_display_name` y exponerlo mediante Resources
  públicos con listas cerradas, sin serialización implícita de modelos;
- proyectar adultos mediante alias normalizado o nombres de pila más inicial
  del primer apellido; nunca usar el nombre completo como fallback;
- devolver `Participante` para menores, nacimiento ausente o datos
  insuficientes. Otra identidad de menores requiere autorización explícita y
  una decisión de dominio posterior; no se añade una migración por inferencia;
- retirar de las respuestas anónimas los IDs de jugador, equipo y entrada que
  no sostienen navegación o contexto, conservando los contratos autenticados y
  administrativos;
- hacer que React consuma la proyección sin reconstruir nombres;
- conservar sólo el Bearer en `localStorage`, mantener el perfil en memoria y
  restaurarlo con `/me`; login y registro eliminan cualquier perfil legado, y
  logout, `401` y `419` limpian la sesión; un `403` ordinario conserva la
  autenticación y sólo el mensaje contractual de usuario inactivo la invalida,
  porque el middleware ya ha revocado ese token en servidor;
- mantener `expiration = null` y la revocación exclusiva del token actual en
  logout hasta una decisión operativa; el riesgo XSS del Bearer continúa;
- sustituir fuentes remotas por la pila del sistema y Bootstrap/jsDelivr del
  panel por CSS y JavaScript locales mínimos, sin descargar fuentes ni añadir
  dependencias o CDN;
- no crear banner, rutas o enlaces legales ni activar Contacto como consecuencia
  de este endurecimiento técnico.

Alternativas descartadas:

- aplicar la abreviación sólo en React: mantendría datos privados en la API y
  duplicaría la política;
- publicar alias de menores por defecto o inferir autorización por categoría:
  el dominio no acredita consentimiento ni finalidad;
- conservar IDs y modelos completos por compatibilidad: los consumidores
  públicos no los necesitan;
- persistir una versión reducida del perfil: `/me` elimina esa necesidad y el
  dato seguiría expuesto al almacenamiento del navegador;
- migrar en este bloque a cookies Sanctum SPA: requiere contrato de despliegue,
  CSRF, CORS y operación propios;
- autocustodiar fuentes o sustituir un CDN por otro: añade activos y peticiones
  innecesarios;
- publicar legal o un banner a partir de la auditoría técnica: confundiría
  evidencia observada con validación jurídica.

Consecuencias:

- la superficie pública de competición queda minimizada y falla de forma
  neutra cuando no puede acreditar la regla adulta;
- Junta y demás contenido institucional siguen en CMS y no usan esta
  proyección deportiva;
- las respuestas privadas conservan datos necesarios para sus workflows;
- una recarga autenticada depende de `/me`, y un fallo de autenticación elimina
  estado persistido y memoria local;
- el criterio anterior de cierre global ante cualquier `403`, recogido en
  ADR-008, queda sustituido por la distinción entre credencial revocada y falta
  de autorización; las denegaciones ordinarias se propagan sin redirigir a login;
- no se observan cargas automáticas a los tres proveedores retirados en el
  código versionado, aunque el despliegue debe reauditarse;
- 7D.2C conserva los gates jurídicos, de Contacto, imágenes, proveedores y
  operación. Fase 7D, Fase 7 y el MVP permanecen abiertos.

---

# ADR-036 — Textos legales públicos versionados y compilados en build-time

Estado: Aceptada

Fecha aproximada: 2026-08

Contexto:

- 7D.2A creó borradores internos expresamente no publicables y 7D.2B cerró
  minimización y recursos externos, pero no existían páginas legales públicas;
- el CMS vive en MariaDB por entorno y está orientado a edición administrativa,
  mientras estos textos requieren revisión, versión, fecha e historial Git;
- escribir el cuerpo en JSX convertiría React en fuente editorial y mezclarlo
  con Knowledge confundiría contenido legal con conocimiento deportivo;
- el MVP necesita sólo tres destinos cerrados y no una colección dinámica.

Decisión:

- establecer `legal/` como fuente canónica de Aviso legal, Privacidad y
  Cookies, con metadatos obligatorios y cuerpo Markdown limitado;
- admitir exactamente tres documentos mediante filename, ID, slug y ruta
  allowlisted; `README.md` y `docs/legal-drafts/` quedan excluidos;
- conservar los borradores como historia interna no vigente y validar su
  referencia sin proyectarla al navegador;
- compilar en build-time con un pipeline propio, determinista y fail-closed,
  separado de los scripts, hashes y artefactos de Knowledge;
- versionar `frontend/src/generated/legal/public-legal.json` y hacer que el
  build falle si no coincide con la fuente;
- consumir sólo nodos seguros desde un repositorio React cerrado, con carga
  diferida, metadatos y 404 para `/legal`, descendientes o IDs desconocidos;
- enlazar las tres rutas desde un grupo del footer sin alterar el Navbar;
- mantener `CONTACT_FORM_ENABLED=false` y aplazar correo, primera capa,
  consentimientos verificables, imágenes y despliegue.

Alternativas descartadas:

- páginas CMS: perderían paridad Git por entorno y mezclarían publicación legal
  controlada con edición administrativa ordinaria;
- cuerpos completos en JSX: duplicarían contenido y harían de React una fuente
  editorial;
- reutilizar `knowledge/` o su artefacto: mezclaría autoridades, hashes y
  contratos de publicación distintos;
- servir Markdown directamente en runtime: trasladaría parsing y seguridad al
  navegador;
- ruta o endpoint dinámico por slug: ampliaría innecesariamente la superficie y
  permitiría destinos fuera del contrato;
- activar Contacto al publicar la política: el texto no acredita destinatario,
  proveedor, entrega, capacidad de atención o borrado técnico.

Consecuencias:

- una modificación legal exige fuente, versión, fechas, regeneración, revisión
  y pruebas en el mismo cambio;
- el artefacto público no contiene Markdown crudo, borradores o Knowledge y
  `frontend/dist` sigue siendo sólo salida descartable;
- el CMS permanece intacto y sus páginas siguen necesitando carga/importación
  en cada base de datos;
- 7D.2C1 puede cerrarse con páginas accesibles sin afirmar que Contacto,
  consentimientos, imágenes o infraestructura estén preparados;
- 7D.2C2, 7D.2, 7D, Fase 7, 7F y el MVP permanecen abiertos.

---

# ADR-037 — Identidad pública de menores con autorización verificable y fail-closed

Estado: Aceptada

Fecha aproximada: 2026-08

Contexto:

- 7D.2B minimiza la identidad deportiva y presenta todo menor como
  `Participante`, porque participación o categoría no acreditan autorización;
- Escuela recoge datos de participante y representante, pero una inscripción
  no está vinculada de forma fiable a `Player` ni debe condicionar el acceso al
  deporte;
- publicar alias o inicial necesita alcance, texto, versión, confirmación,
  revisión, retirada e historial verificables;
- fotografías y redes sociales tienen finalidades distintas y no deben
  mezclarse con la identidad mostrada en competición.

Decisión:

- modelar `PublicIdentityAuthorization` con estados `pending`, `approved`,
  `denied`, `revoked` y `expired`, y el único alcance
  `public_competition_identity`;
- permitir `alias`, `name_initial` y `anonymous`, sin fallback entre modos y
  con `Participante` como resultado ante cualquier duda;
- mantener la solicitud separada de Escuela; usar la fecha de nacimiento sólo
  para filtrar compatibilidad y exigir selección y confirmación administrativa
  explícitas antes de considerar inequívoco el vínculo y permitir aprobar;
- no preseleccionar candidatos ni cambiar de sujeto después de confirmar
  evidencia; las correcciones previas quedan en el historial y una corrección
  posterior exige cerrar o revocar cuando corresponda y registrar otra
  autorización;
- exigir confirmación de representante y revisión para todo menor y, entre 14
  y 17 años, conformidad informada registrada por un administrador;
- conservar un único slot aprobado por jugador y alcance, historial explícito
  y revocación inmediata sin alterar inscripción o resultados;
- guardar sólo hashes de tokens aleatorios de un uso, con caducidad y reenvío
  invalidante; enviar el token en fragmento y después sólo en cuerpos POST;
- versionar el aviso en `legal/notices/` y generar proyecciones cerradas
  separadas de las tres páginas legales, CMS y Knowledge;
- desactivar autorización y notificación por defecto y no configurar correo
  productivo en este bloque;
- resolver exclusivamente en backend la eficacia y exponer sólo
  `public_display_name`.

Alternativas descartadas:

- inferir autorización por inscripción, competición o categoría: no acredita
  sujeto, finalidad o decisión;
- guardar un booleano en `Player`: perdería estados, versión, evidencia,
  revocación e historial;
- confiar sólo en una casilla de React: permitiría payloads manipulados y
  duplicaría reglas de dominio;
- publicar alias de todo menor por defecto: incumple la regla fail-closed;
- usar nombre completo o fallback de alias a nombre: amplía datos más allá de
  la modalidad elegida;
- incluir fotos, vídeo y redes en el mismo alcance: mezcla finalidades que
  requieren decisiones independientes;
- guardar token en claro o usarlo como revocación permanente: aumenta el
  impacto de exposición y reutilización;
- vincular automáticamente por nombre o fecha de nacimiento: ninguno demuestra
  por sí solo la identidad.

Consecuencias:

- Escuela puede registrar una decisión opcional sin bloquear la inscripción;
- confirmar por correo nunca publica por sí solo y Blade no puede aprobar una
  evidencia incompleta;
- calendarios, partidos, resultados, standings y rankings cambian a la
  modalidad aprobada o a `Participante` de forma centralizada e inmediata;
- al alcanzar 18 años deja de aplicarse la autorización del representante y se
  aplica de forma independiente la política adulta vigente, aunque la
  autorización anterior esté revocada;
- entrega productiva, atención de retirada y purga necesitan operación
  posterior; 7D.2C2B queda reservado a la primera capa y operación de Contacto;
- las imágenes continúan como frente independiente posterior, sin numeración
  aprobada y sin reutilizar este alcance;
- Contacto, 7D.2, 7D, Fase 7 y MVP permanecen abiertos.

# ADR-038 — La persistencia acredita la recepción de Contacto y el correo es auxiliar

Fecha: 2026-08-07

Estado: Aceptada

Contexto:

- `ContactRequest` ya persistía antes de notificar, pero no registraba el
  resultado del correo ni existía una operación completa de reintento;
- hacer depender el `201` de un proveedor externo podría perder o duplicar una
  consulta ya guardada;
- la activación debe seguir cerrada si falta aviso, destinatario o persistencia,
  aunque el correo auxiliar puede estar desactivado;
- el navegador no debe conocer destinatario, remitente, proveedor o fallos.

Decisión:

- una consulta se considera recibida exclusivamente cuando se persiste en
  MariaDB;
- el correo es una notificación auxiliar posterior y no condiciona el acuse;
- el modelo registra `not_requested`, `pending`, `sent`, `failed` o `disabled`,
  intentos y código sanitizado;
- los reintentos son manuales, administrativos, auditados y limitados a tres;
- `From` procede de configuración controlada y el solicitante sólo puede ser
  `Reply-To` tras validación;
- `CONTACT_FORM_ENABLED=false` y `CONTACT_NOTIFICATION_ENABLED=false` siguen
  siendo los defaults, sin proveedor real elegido;
- el cierre inicia 12 meses de retención; un hold impide anonimizar sin cambiar
  el vencimiento original; el HMAC de IP es purgable a 30 días;
- el aviso `NOTICE-CONTACT-FORM` versiona el consentimiento sin copiar su texto
  en cada fila.

Alternativas descartadas:

- confirmar recepción sólo después del correo: acopla el contrato público a un
  tercero y contradice el registro ya persistido;
- usar el correo del solicitante como `From`: facilita suplantación y rompe
  políticas de entrega;
- reintentos automáticos ilimitados: pueden amplificar fallos y duplicados;
- hardcodear destinatario, remitente o proveedor: mezcla operación y dominio y
  expone cambios sensibles al código;
- guardar el texto legal completo: duplica una fuente versionada;
- borrar inmediatamente al cerrar o conservar indefinidamente: contradice el
  plazo aprobado y la atención de reclamaciones.

Consecuencias:

- un fallo de correo conserva la solicitud y devuelve el mismo `201` neutro;
- Blade concentra revisión, cierre, reintento, hold, historial y anonimización;
- los comandos de purga son idempotentes y quedan sin programación hasta 7F;
- la activación productiva requiere proveedor, remitente, credenciales,
  entrega, rebotes, logs, scheduler, backups, staging y rollback;
- 7D.2C2B y 7D.2 quedan cerradas, pero 7D.3, 7D, Fase 7 y MVP continúan abiertos.

---

# ADR-039 — Indexación pública fail-closed y canonicalización explícita en la SPA

Fecha: 2026-08-09

Estado: Aceptada

Contexto:

- el router combina contenido estable, aliases, CMS legado, datos deportivos
  volátiles, cuenta, tokens y 404, pero los metadatos anteriores no expresaban
  una política completa por ruta;
- no existe todavía un dominio productivo confirmado y publicar canonical,
  robots o sitemap con un host inventado sería incorrecto;
- las fachadas Club y sus rutas legadas pueden competir como duplicados sin un
  destino canónico explícito;
- la SPA puede actualizar el `<head>` al navegar, pero no garantiza previews a
  crawlers que no ejecuten JavaScript.

Decisión:

- mantener un único manifiesto de rutas con seis clasificaciones de indexación
  y una única resolución de canonical;
- hacer que `VITE_PUBLIC_INDEXING_ENABLED` sea falso por defecto y exigir una
  `VITE_PUBLIC_SITE_URL` HTTPS no local para activarlo;
- no emitir canonical ni sitemap cuando falta esa configuración y generar un
  `robots.txt` con cierre total;
- conservar los cinco aliases institucionales, marcarlos `noindex, follow`,
  apuntarlos a las cuatro fachadas Club y excluirlos del sitemap sin introducir
  redirects todavía;
- indexar sólo superficies estables y excluir del sitemap Cuenta, tokens, CMS
  genérico y competición dinámica centrada en datos volátiles;
- generar sitemap y robots de forma determinista durante Vite, sin archivos
  públicos tracked dependientes del entorno;
- aceptar metadata client-side como límite consciente del MVP y trasladar a 7F
  la comprobación del host real, canonical, robots, sitemap y previews.

Alternativas descartadas:

- activar indexación por detectar modo producción: no acredita URL, HTTPS ni
  intención operativa;
- hardcodear un dominio o usar el origen del navegador: puede generar URLs
  falsas, internas o dependientes del request;
- indexar todas las rutas públicas: incluiría duplicados, tokens y superficies
  deportivas volátiles;
- retirar o redirigir aliases en esta fase: cambia compatibilidad y requiere
  coordinación HTTP en hosting;
- incorporar una dependencia SEO, SSR o prerender completo: amplía de forma
  desproporcionada el alcance y no elimina los gates de despliegue.

Consecuencias:

- cualquier entorno permanece noindex hasta una activación explícita y válida;
- las rutas canónicas reciben title, description, robots, canonical y Open
  Graph coherentes; Home puede añadir JSON-LD sólo con datos confirmados;
- aliases continúan disponibles sin competir en sitemap y la retirada futura
  conserva una decisión separada;
- la política es testeable sin red mediante `npm run seo:check`;
- 7D.3 y 7D pueden cerrarse técnicamente, mientras dominio, indexación real,
  redirects, HTTP 404 y validación de previews permanecen en 7F o post-MVP;
- Fase 7 y el MVP continúan abiertos.

---

# ADR-040 — Apertura fail-closed de inscripciones de Escuela resuelta por Laravel

Fecha: 2026-08-09

Estado: Aceptada

Contexto:

- la apertura declarada en `SchoolProgram` no acreditaba por sí sola que
  contenido, ubicación, niveles, horarios, contacto operativo y privacidad
  estuvieran listos;
- React podía presentar el booleano recibido, pero no debía reconstruir reglas
  operativas ni convertirse en fuente editorial;
- un despliegue incompleto o sin datos reales debe conservar el formulario
  cerrado sin ocultar el contenido público disponible;
- teléfono y correo del programa son necesarios para la operación privada, no
  para el contrato público de lectura.

Decisión:

- centralizar la disponibilidad en Laravel con estados públicos `open`,
  `closed` y `unavailable`;
- exigir para `open` la flag `SCHOOL_ENROLLMENT_ENABLED`, desactivada por
  defecto, apertura declarada y configuración completa: programa y contenido
  públicos, ubicación activa, contacto operativo privado válido, nivel público
  con horario y ubicación activos y aviso vigente;
- impedir desde Blade guardar apertura declarada cuando la configuración está
  incompleta, manteniendo el backend como protección efectiva;
- publicar sólo estado, contenido administrable, niveles, horarios,
  ubicaciones y referencia mínima del aviso; excluir correo, teléfono y causas
  técnicas;
- mantener visible la Escuela cuando está `closed` y tratar la ausencia de
  configuración como `unavailable`, sin inventar fechas o detalles;
- cargar datos productivos y activar la flag únicamente tras los gates de 7F.

Alternativas descartadas:

- usar sólo `enrollments_open`: permite abrir configuraciones incompletas;
- decidir en React mediante presencia de niveles u horarios: duplica dominio y
  permite discrepancias con el POST;
- activar automáticamente en producción: confunde despliegue con autorización
  operativa;
- publicar contacto operativo para que el cliente evalúe disponibilidad:
  expone datos privados innecesarios;
- ocultar toda la página cuando se cierra: impide consultar programa, niveles y
  horarios y confunde cierre temporal con ausencia de contenido.

Consecuencias:

- GET y POST comparten una única evaluación y fallan cerrados;
- los administradores ven las causas de configuración incompleta, mientras el
  visitante recibe un estado neutro;
- presentación y proceso se mantienen en `SchoolProgram`, no en JSX;
- los fixtures ficticios pueden abrir exclusivamente el stack E2E sin cambiar
  el default ni introducir datos reales;
- 7E puede cerrarse técnicamente con inscripción productiva cerrada; datos
  reales, correo, scheduler, backups, restore, staging y activación permanecen
  en 7F, y Fase 7/MVP siguen abiertos.

---

# ADR-041 — Staging y producción separados con migraciones manuales forward-only

Fecha: 2026-08-10

Estado: Aceptada

Contexto:

- la aplicación combina contenido CMS persistido, formularios con datos
  personales, autenticación, Legal/Knowledge versionados y migraciones
  incrementales;
- un entorno staging que compartiera DB con producción podría descubrir,
  modificar o eliminar información real durante un ensayo;
- ejecutar migraciones en cada arranque acoplaría disponibilidad, rollout y
  cambio de esquema, impediría revisar `migrate:status` y complicaría volver a
  una imagen anterior;
- las migraciones existentes no establecen por sí solas que un `down()` sea la
  estrategia segura ante un incidente productivo.

Decisión:

- desplegar frontend, backend y MariaDB de staging físicamente separados de
  sus equivalentes productivos;
- prohibir E2E, seeders destructivos y copias no anonimizadas de datos reales
  en ambos entornos;
- ejecutar migraciones productivas manualmente, una sola vez y después de
  preflight, revisión de estado y backup cuando corresponda;
- no incluir `migrate`, seeders o purgas en el comando de arranque Railway;
- tratar la evolución de esquema como forward-only: ante un fallo se prefiere
  código compatible o migración correctiva, sin rollback automático de DB;
- reservar restore para una decisión humana apoyada en una copia verificada y
  ensayada primero en una DB temporal.

Alternativas descartadas:

- staging contra la DB productiva: mezcla datos, permisos y riesgo de
  escritura;
- un único servicio MariaDB con schemas por entorno: amplía el radio de una
  credencial o intervención equivocada;
- `php artisan migrate --force` en cada startup: ejecuta cambios sin revisión y
  puede bloquear todas las réplicas simultáneamente;
- rollback automático de aplicación y DB: una release anterior puede no ser
  compatible y un `down()` puede perder información;
- seeders para transportar CMS: convertirían datos editoriales de entorno en
  código y podrían sobrescribir decisiones administrativas.

Consecuencias:

- la release exige una operación manual y trazable de migración;
- el arranque puede reconstruir cachés y responder liveness, pero no acredita
  readiness de DB; `deploy:check` cubre esa comprobación por CLI;
- CMS se recrea manualmente y permanece protegido por backups de MariaDB;
- rollback de frontend/backend es rápido sólo si el esquema sigue siendo
  compatible;
- 7F.1 prepara el contrato, pero recursos, DNS, migración real, restore test y
  aceptación permanecen en 7F/7G.

---

## Mantenimiento

Cuando una decisión arquitectónica relevante cambie, deberá registrarse una nueva entrada en este documento en lugar de modificar silenciosamente una anterior.

---

# ADR-042 — Refinamiento de Competición como disclosure

Estado: Aceptada

Fecha aproximada: 2026-08

Contexto:
- ADR-033 fijó `Competición` como un enlace directo en el menú principal y estableció una landing `/competicion` con enlaces secundarios a Torneos y Rankings.
- Tras la validación inicial en staging y pruebas con usuarios, se decide consolidar `/rankings` como un centro unificado de clasificaciones (Histórico, Temporada, Campeonato, Categoría).
- Mantener Competición como enlace directo ocultaría esta nueva estructura centralizada.

Decisión:
- Sustituir únicamente la decisión de ADR-033 relativa a que “Competición es un enlace directo”.
- Convertir `Competición` en un elemento disclosure en el menú principal, con las opciones: Vista general (`/competicion`), Campeonatos (`/torneos`) y Rankings (`/rankings`).
- Mantener inalterado el resto de ADR-033 (Aprende y Club como disclosures, Cuenta separada, etc.).

Consecuencias:
- `/rankings` gana descubribilidad y actúa como un centro unificado.
- El menú de navegación debe actualizarse en React para reflejar este nuevo disclosure, manteniendo la accesibilidad y el soporte móvil.

Seguimiento de implementación (2026-08-15):
- ADR-042 queda aplicada en `develop` mediante el mismo sistema genérico de disclosures que Aprende y Club, con exclusión mutua, cierre exterior, Escape, restauración de foco y cierre al navegar en desktop y móvil.
- `/rankings` presenta Histórico por defecto y los ámbitos Temporada, Campeonato y Categoría. La jerarquía usa los endpoints públicos existentes y React conserva posiciones y orden backend sin recalcular reglas deportivas.
- El padre Competición queda activo en `/competicion`, `/torneos`, sus detalles, `/rankings`, categorías y partidos; sólo Vista general, Campeonatos y Rankings reciben `aria-current="page"` en su destino exacto.
- La implementación y la regresión automática están cerradas únicamente en `develop`. La promoción a staging, el smoke y la aceptación humana del nuevo baseline siguen pendientes; 7F.2B no se ha iniciado.

---

# ADR-043 — Multimedia persistente privada sobre object storage S3-compatible

Estado: Aceptada

Fecha aproximada: 2026-08

Contexto:
- El filesystem de la aplicación actual en Railway es efímero. No es apto para almacenar ficheros persistentes (banners, avatares, noticias) subidos por usuarios.
- La Fase 7F.2B exige soporte de multimedia persistente antes de Producción (Fase 7F).
- Se debe garantizar privacidad de recursos, evitar servir binarios pesados por PHP y simplificar la seguridad inicial sin integraciones complejas frontend-storage directo.

Decisión:
- Almacenamiento multimedia durable persistirá en object storage privado S3-compatible, desacoplado lógicamente del framework mediante un nuevo disco de Laravel (`MEDIA_DISK`).
- Mantener `FILESYSTEM_DISK=local` como predeterminado del sistema general.
- Desarrollo ordinario utilizará disco local (`media_local`); entornos remotos aislarán credenciales y namespaces. S3-compatible será validado inexcusablemente en el gate de Staging.
- Flujo MVP Upload: Navegador/Blade -> Endpoint de Laravel (autorización, normalización, redecodificación de JPEGs/PNGs, stripping explícito de metadata EXIF) -> Bucket.
- Referencia: Los modelos de base de datos usarán una 'object key' opaca sin ruta absoluta, sin tabla genérica `MediaAsset` por el momento.
- Flujo MVP Lectura pública: las imágenes persistidas tendrán rutas estables de Laravel, que validarán estado/políticas de publicación y harán redirección 302/307 hacia un enlace presigned GET (bucket) con un TTL corto (1-5 min). Los recursos privados autenticados pueden requerir entrega por backend cuando el redirect comprometa el contrato de acceso.

Consecuencias y aspectos abiertos:
- **Decisiones cerradas:** Almacenamiento privado S3-compatible; uso de capa abstracta de Laravel; redirect a presigned GET para lecturas públicas; backend upload MVP sin presigned PUT; keys opacas; fail-closed local por defecto; documentos PDFs/persistencia documental aplazados.
- **Decisiones mantenidas abiertas:** Proveedor definitivo S3; CDN; direct upload frontend a bucket futuro; múltiples variantes responsive generadas; tabla MediaAsset/DAM; política explícita de publicación de fotos de menores.

Seguimiento de implementación local (2026-08-15):
- 7F.2B.1 incorpora `media_local` y `media_s3`, configuración `MEDIA_DISK`, adaptador Flysystem S3, Intervention Image sobre GD y perfiles `avatar`, `banner` y `content`.
- El pipeline valida MIME y decodificación reales, límites de bytes/dimensiones/píxeles, orientación, animación, resize proporcional y stripping mediante re-encode JPEG/PNG/WebP.
- Las referencias se generan como UUID bajo prefijos cerrados y el servicio común ofrece primitivas privadas de almacenamiento, borrado, metadata y URL temporal con errores saneados.
- `media:probe` valida escritura/lectura/borrado local; su chequeo de URL temporal es opcional y no habilita serving local.
- No existe bucket, credencial, conexión Railway, endpoint, modelo o consumidor. El gate S3 de staging y las rutas estables de lectura siguen pendientes; 7F.2B permanece abierta y 7F.2C no se inicia.

Seguimiento posterior (2026-08-16):
- 7F.2B ya superó el gate S3 y la persistencia tras redeploy en staging.
- 7F.2C aplica ADR-043 a `Sponsor`: object key privada, normalización común,
  commit de dominio antes de limpiar el objeto anterior y rutas Laravel
  estables que autorizan antes de entregar o redirigir.
- `media_local` usa Nginx `internal` y permisos de grupo; `media_s3` conserva
  redirect temporal. Ninguna ruta expone la key.
- El nombre histórico “Banners administrables” se especializa en varios
  patrocinadores/colaboradores institucionales simultáneos. No se crean
  campañas, placements, CTA, rotación, tracking o cookies.
- No se abre un ADR nuevo: la decisión de almacenamiento y serving ya está
  cubierta por ADR-043. Staging validó el flujo principal de 7F.2C; ventanas,
  redeploy, borrado y revisión móvil/accesible siguen pendientes.

Seguimiento de foto de perfil privada (2026-08-16):
- 7F.2D reutiliza `User.profile_photo_path` como key opaca `avatars/` y no crea
  tabla, referencia en `Player`, gestor administrativo o consentimiento.
- El usuario activo gestiona su propia foto mediante rutas `/me`; la lectura
  estable autentica antes de usar Nginx `internal` en local o streaming desde
  Laravel en S3. React obtiene el binario con Bearer y object URL efímera.
- El lifecycle confirma MariaDB antes de borrar la referencia anterior y
  sanea los fallos de cleanup. Las keys legacy ilegítimas no se sirven ni se
  borran.
- La foto no se proyecta en identidad deportiva ni superficies públicas y
  subirla no implica consentimiento de publicación. Esta decisión queda dentro
  de ADR-043; no requiere otro ADR transversal.
- La regresión local está completada, pero 7F.2D continúa abierta hasta el
  gate manual con `media-staging`.

Corrección de serving privado de 7F.2D (2026-08-16):
- Staging confirmó que el bucket respondía correctamente a una petición
  prefirmada directa con el origen exacto, pero el XHR Bearer API → `302` → S3
  podía llegar al segundo origen con `Origin: null` por quedar la cadena de
  redirects contaminada entre orígenes.
- No se relaja CORS, no se acepta `Origin: null` y el bucket sigue privado. El
  avatar S3 se transmite desde Laravel con `200`, sin `Location` ni URL
  prefirmada; el coste limitado de egress backend se acepta para este recurso
  normalizado y privado.
- Los logos públicos de Sponsor conservan el redirect S3 prefirmado. No se
  abre un ADR nuevo porque se trata de una especialización del contrato de
  lectura de ADR-043, no de un cambio de almacenamiento.
- La corrección está validada localmente; 7F.2D sigue abierta hasta repetir
  upload, visualización, replace/delete, cleanup, redeploy, accesibilidad,
  ausencia pública y logs saneados en staging.

---

# ADR-044 — Noticias como dominio editorial cronológico dedicado

Estado: Aceptada. ADR-068 introduce bloques para las noticias nuevas. El resto sigue vigente.

Fecha aproximada: 2026-08

Contexto:
- Galotxas necesita un listado cronológico y detalles de noticias, con
  programación, portada y SEO propios.
- `CmsPage`/`CmsBlock` resuelve páginas institucionales y no expresa orden
  temporal, paginación, extracto ni lifecycle de una publicación periódica.
- `/contenidos/prensa-media` es una página institucional legada; convertirla
  en feed mezclaría fuentes, rompería su URL y reescribiría su finalidad.
- El almacenamiento privado S3-compatible y sus patrones de normalización y
  cleanup ya están decididos en ADR-043.

Decisión:
- Crear `NewsArticle` como agregado dedicado, sin reutilizar ni especializar el
  CMS. Su fuente de verdad es MariaDB y Blade es su administración oficial.
- Persistir sólo `draft|published`; derivar “Programada” de `published_at`
  futuro y hacer pública una noticia únicamente cuando la fecha sea efectiva y
  no exista soft delete.
- Reservar el slug desde la primera asignación de `published_at`, conservarlo
  al volver a borrador y no reutilizar el de una fila eliminada.
- Mantener contenido MVP en extracto manual y cuerpo de texto plano, sin HTML,
  Markdown, bloques, tags, autoría pública o destacado manual. La noticia más
  reciente de la primera página es la destacada.
- Exigir portada, alt, procedencia privada y confirmación administrativa de
  derechos para publicar. Esta confirmación registra una revisión de evidencia
  preexistente y no crea consentimiento.
- Hacer a `NewsArticleService` dueño del lifecycle: guardar el objeto antes de
  la transacción y compensarlo si ésta falla; en replace/delete confirmar
  MariaDB antes de limpiar el objeto anterior; sanear fallos post-commit.
- Exponer listado paginado, detalle e imagen mediante Resources allowlisted y
  rutas estables por slug. El servicio local usa Nginx `internal`; S3 usa una
  URL temporal pública indexable sin exponer o persistir la key.
- Mantener `/contenidos/prensa-media` intacta y añadir `/noticias` y
  `/noticias/:slug` como rutas estructurales independientes.
- Incluir sólo `/noticias` en el sitemap build-time. Los detalles son
  indexables después de cargar un contrato válido, pero el sitemap runtime de
  slugs queda fuera del MVP como deuda P1.

Alternativas descartadas:
- reutilizar `CmsPage` o añadir un tipo genérico: diluye dos workflows y
  contratos editoriales diferentes;
- reinterpretar o redirigir `prensa-media`: confunde información institucional
  con actualidad y rompe compatibilidad;
- modelar noticias como bloques, Markdown o JSX: duplica fuentes y obliga a
  desplegar para editar;
- añadir `is_featured`: introduce una segunda ordenación editorial innecesaria
  para el MVP;
- consultar Laravel durante el build del sitemap o introducir SSR/prerender:
  acopla el artefacto a un entorno remoto y amplía infraestructura fuera de
  alcance.

Consecuencias:
- Noticias dispone de autorización, persistencia, multimedia, API, React y SEO
  propios sin contaminar el CMS institucional.
- La trazabilidad de procedencia/derechos es privada y no equivale a un gestor
  documental de consentimiento.
- Tags, categorías, RSS, búsqueda, newsletter, autoría individual, sitemap
  dinámico y navegación CMS quedan aplazados.
- 7F.2E está implementada y validada localmente, pero permanece abierta hasta
  migración, storage real, gates editoriales y aceptación humana en staging.

---

# ADR-045 — Navegación CMS administrable mediante slots controlados

Estado: Aceptada

Fecha aproximada: 2026-08

Contexto:
- `publicNavigation` protege rutas de producto, disclosures, Cuenta y el orden
  común de desktop y móvil; convertirlo en un árbol editorial libre permitiría
  romper destinos funcionales.
- El CMS puede publicar páginas simples, pero su índice genérico no determina
  cuáles deben descubrirse desde el Navbar.
- Club dispone de cuatro fachadas estructurales sobre slugs reservados y
  necesita añadir futuras páginas sin duplicarlas ni desplegar React.

Decisión:
- Crear `CmsNavigationItem`, relacionado obligatoriamente con `CmsPage`, con
  etiqueta, orden, activación y un enum DB/PHP cuyo único valor MVP es `club`.
- Mantener el placement inactivo por defecto, una única asignación por
  página/slot y eliminación en cascade al borrar la página; no persistir URL.
- Exponer sólo placements activos con página efectivamente publicada,
  etiqueta válida y slug no reservado. La URL se deriva como
  `/contenidos/{slug}` y el Resource publica sólo slot, etiqueta, URL y orden.
- Reservar `nosotros`, `contacto`, `federarse` y `documentos` en Form Request y
  consulta pública. Los cuatro hijos estructurales de Club permanecen siempre
  primero, no editables ni reordenables desde CMS.
- Componer el árbol en React sin mutar la configuración estructural. Contrato,
  request o item inválido se omite; error o vacío conserva el Navbar base sin
  mensaje de error, retry o persistencia local.
- Mantener `/contenidos/:slug` en `noindex` y fuera del sitemap. Home, footer,
  Cuenta, Legal, Noticias, Competición y Aprende no reciben placements.

Alternativas descartadas:
- un editor de menú o árbol anidado genérico: amplía permisos y permite romper
  navegación de producto;
- guardar URL, route, target o enlaces externos: duplica el slug y abre una
  superficie de redirección no necesaria;
- inferir navegación de todas las páginas publicadas: publicación y
  descubribilidad son decisiones distintas;
- usar el título de `CmsPage` como etiqueta sincronizada: impide copy de menú
  específico y crea efectos laterales editoriales;
- modificar Home o footer con el mismo payload: no forman parte del slot Club.

Consecuencias:
- Blade dispone de un módulo independiente y puede preparar placements para
  borradores sin hacerlos públicos.
- Despublicar o programar una página retira el enlace automáticamente y
  republicarla lo restaura si el placement continúa activo.
- Añadir cualquier slot futuro requiere una decisión y migración explícitas.
- 7F.2F queda implementada y validada localmente; no se considera aceptada ni
  cerrada en staging hasta aplicar migración y ejecutar su checklist manual.

---

# ADR-046 — Internacionalización frontend castellano/valenciano

Estado: Aceptada

Fecha: 2026-08-29

Contexto:
- La experiencia pública y autenticada React debe poder ofrecer castellano y
  valenciano sin romper las URLs castellanas ya publicadas ni convertir React
  en fuente editorial.
- La interfaz, el contenido administrable, el dominio deportivo y Knowledge
  tienen autoridades distintas; una única estrategia de strings no puede
  sustituir esos contratos.
- La traducción runtime introduce inconsistencias terminológicas, dependencia
  externa, latencia, baja trazabilidad y una base SEO no reproducible.
- El panel administrativo Blade es una interfaz independiente, actualmente en
  castellano, y no necesita localizarse para servir contenido público
  traducido.

Decisión:
- Limitar la experiencia localizada al frontend público y autenticado React.
  `/admin` continuará en Blade, exclusivamente en castellano, sin selector y
  sin rediseño derivado de i18n.
- Mantener castellano (`es`) como idioma fuente y por defecto. Sus URLs
  actuales seguirán sin prefijo; no se migrarán a `/es/...`.
- Identificar el valenciano como `ca-valencia` cuando proceda y usar `/va/`
  como prefijo público. El prefijo `va` no sustituye al código lingüístico.
- Conservar inicialmente los mismos slugs en ambos idiomas. Traducir slugs será
  una evolución opcional posterior.
- Incorporar en Navbar desktop y móvil un selector explícito `ES | VA`, o una
  alternativa accesible equivalente. Una bandera no será el único
  identificador. El cambio navegará a la ruta equivalente cuando exista y no
  se redirigirá automáticamente sólo por el idioma del navegador.
- Usar infraestructura i18n específica para la UI React, con agrupaciones o
  namespaces coherentes y fallback técnico `ca-valencia → es`; las
  validaciones deberán detectar claves ausentes. `react-i18next`/i18next es la
  solución recomendada para la futura implementación, no una dependencia
  incorporada por esta decisión documental.
- Generar traducciones antes de servirlas: fuente castellana → borrador de IA
  → validación/revisión → traducción persistida o versionada → consumo React.
  La IA forma parte del authoring, nunca del runtime público.
- Mantener `knowledge/` como única fuente canónica de Reglamento y Conceptos.
  Una traducción valenciana futura se vinculará al ID y versión castellanos; un
  cambio semántico podrá marcarla como desactualizada.
- Mantener CMS, Noticias, Legal y cada dominio en su fuente vigente. La
  auditoría de 6.H decidirá la persistencia y API concretas para traducciones
  administrables sin duplicarlas en JSX y sin hacer bilingüe el panel Blade.
- No traducir nombres propios ni convertir la presentación lingüística en
  autoridad deportiva.
- Exigir URL independiente, canonical propio, `hreflang`, equivalencia entre
  idiomas, `x-default` cuando corresponda y sitemap coherente. Una versión no
  será publicable como valenciana si su contenido principal sigue en
  castellano.
- Permitir que una pieza exista temporalmente sólo en castellano; el primer
  lanzamiento no exige traducir retrospectivamente todo el histórico.
- Aprobar conceptualmente una futura Skill o agente Codex especializado en
  traducción, sujeto a terminología, IDs, estructura, ausencia de invenciones,
  incertidumbres explícitas y revisión humana reforzada en Reglamento, Legal y
  contenido sensible. No se crea con este ADR.

Alternativas descartadas:
- Google Translate embebido o traducción automática en el navegador;
- llamadas a Google, LLM u otro proveedor cada vez que cambia el idioma;
- traducción improvisada durante cada render;
- migrar castellano a `/es/` sin beneficio funcional;
- traducir slugs como requisito inicial;
- duplicar CMS o Knowledge en JSX para evitar cambios futuros de backend;
- localizar o rediseñar el panel Blade como consecuencia de la gate React.

Consecuencias:
- 6.H deberá comenzar con una auditoría de UI, rutas, CMS, Noticias, Knowledge,
  Legal, SEO y persistencia antes de fijar estructuras concretas.
- Navegación, Manual, Escuela, CMS público y nuevas decisiones de Knowledge
  deberán preservar desde ahora la compatibilidad con castellano canónico y
  traducción valenciana vinculada.
- Los contratos de equivalencia, sincronía y publicación requerirán pruebas
  específicas y revisión proporcional al riesgo.
- Esta ADR cierra la gate arquitectónica, pero no implementa `/va/`, selector,
  traducciones, persistencia, SEO multilingüe ni dependencia alguna.

---

# ADR-047 — Sistema visual frontend Liquid Glass y temas

Estado: Aceptada

Fecha: 2026-08-29

Contexto:
- El frontend React necesita una dirección visual coherente para las superficies
  públicas y autenticadas, con profundidad y jerarquía sin sacrificar datos
  densos, accesibilidad o rendimiento.
- Light, dark y los materiales visuales deben compartir un sistema de tokens;
  una conversión aislada a dark sobre estilos heredados multiplicaría
  excepciones.
- El panel administrativo Blade es una interfaz independiente y no forma parte
  del rediseño de producto React.

Decisión:
- Adoptar para React un lenguaje inspirado en Liquid Glass, no un clon literal
  de iOS, orientado a profundidad, separación entre contenido y controles,
  ligereza, jerarquía, movimiento contenido, legibilidad e identidad propia.
- Reservar glass principalmente para navegación, controles, filtros,
  selectores, toolbars, menús, overlays, modales, acciones flotantes y elementos
  sobre imágenes. Tablas, clasificaciones, formularios largos, textos,
  noticias y listados densos usarán superficies Content estables. Evitar
  glass-on-glass salvo decisión deliberada.
- Estructurar tokens en tres niveles: primitivos, semánticos y materiales. Los
  componentes consumirán semántica y no conocerán light/dark directamente.
  Los materiales serán específicos (`glass-regular`, `glass-elevated`,
  `glass-clear`, bordes, highlights, sombras y blur), sin una clase `.glass`
  genérica indiscriminada.
- Mantener como referencias iniciales calibrables `#003366`, `#005EA8` y
  `#58A6FF`, junto con neutros light `#F8F9FA`, `#1F2937`, `#4B5563` y
  `#DBE3EB`. Las bandas iniciales de Content y Glass, la escala de spacing,
  radios, blur, motion y tipografía se conservan en
  `frontend/FRONTEND_STYLE.md`; no son valores ópticos definitivos antes del
  piloto.
- Ofrecer exactamente `system`, `light` y `dark`, con `system` como default
  dinámico y persistencia local de la preferencia explícita. Tema y contexto
  permanecerán separados para público/autenticado. La implementación evitará
  cuando sea razonable el flash de tema incorrecto.
- Resolver la base con CSS y progressive enhancement. `backdrop-filter` no será
  requisito funcional: sin soporte o cuando la accesibilidad lo exija se usará
  una superficie más opaca con borde y sombra.
- Preservar contraste, teclado, `focus-visible`, áreas táctiles, estados no
  dependientes sólo del color, `prefers-reduced-motion`, `prefers-contrast`,
  reducción de transparencia y fallback sin blur. Disabled seguirá legible y
  loading no alterará innecesariamente la geometría ni duplicará acciones.
- Evitar Canvas, WebGL, shaders, refracción física y librerías externas de
  animación como base. No animar blur durante scroll, aplicar filtros grandes
  full-screen ni multiplicar superficies glass, especialmente en móvil.
- Implementar en este orden: normalizar tokens; separar primitivos, semánticos
  y materiales; construir Liquid Glass en light; migrar componentes
  estructurales; validar la dirección; cerrar valores; crear equivalentes dark;
  añadir selector Light/Dark/System; validar ambos temas; retirar estilos
  heredados obsoletos. No convertir primero toda la web actual a dark.
- Iniciar 5.6 desde `develop` en la rama `feature/liquid-glass`. Antes de migrar
  toda la web, pilotar Home + Navbar + hero, Competición/clasificación y Mi
  Panel + navegación móvil. Comparar rendimiento antes/después.
- Exigir aceptación humana de la dirección visual. Sin ella, abandonar la rama
  sin modificar `develop`; con ella, completar revisión, integración, staging y
  promoción mediante el workflow normal.
- Excluir absolutamente `/admin`: Blade conserva diseño, idioma y tema actuales
  y no recibe Liquid Glass ni selector Light/Dark/System.

Alternativas descartadas:
- clonar visualmente iOS o añadir una webfont sólo para imitarlo;
- aplicar cristal indiscriminado a contenido denso o usar glass-on-glass por
  defecto;
- crear una clase `.glass` genérica sin taxonomía;
- hacer primero una conversión global a dark sobre los estilos actuales;
- basar el efecto en Canvas, WebGL, shaders o una librería de animación;
- extender el rediseño al panel administrativo Blade.

Consecuencias:
- 5.6 consolidará primero el sistema visual light y su piloto; 6.G añadirá dark
  y el selector sobre los tokens ya validados.
- Blur, opacidades y sombras finales permanecerán abiertos hasta probar fondo
  claro, oscuro, fotografía, scroll/contenido dinámico y móvil.
- La validación futura deberá cubrir accesibilidad, responsive, rendimiento,
  estados interactivos y los cuatro cruces público/autenticado con light/dark.
- Home y su hero serán una superficie de referencia del piloto, pero el primer
  bloque 6.B no adelanta el rediseño global.
- Esta ADR cierra la gate arquitectónica; no implementa estilos, tokens, temas,
  selector, rama experimental ni cambios en Blade.

---

# ADR-048 — Resultados oficiales versionados por categoría y parte

Estado: Aceptada

Fecha: 2026-09-03

Contexto:
- Los rankings, partidos y ganadores vivos pueden cambiar después de una
  rectificación; recalcularlos al consultar no ofrece una evidencia histórica
  estable de qué se oficializó.
- `finished` y `cancelled` describen ciclos administrativos de temporada y
  campeonato, no la oficialidad deportiva de Liga o Copa.
- Una categoría puede completar ambas partes en momentos diferentes y necesita
  conservar rectificaciones sucesivas sin sobrescribir versiones anteriores.
- La historia deportiva debe sobrevivir a cambios o bajas en sus fuentes y
  minimizar los datos personales retenidos.

Decisión:
- Usar `CategoryOfficialResult` como raíz de un agregado por categoría, parte
  (`league` o `cup`) y número de versión positivo. El lifecycle admite sólo
  `official` y `reopened`; no existe `draft` y la ausencia de una versión
  vigente significa que esa parte no es oficial.
- Permitir la secuencia `v1 official → v1 reopened → v2 official`, conservando
  las versiones reabiertas. Liga y Copa pueden tener cada una una versión
  vigente simultánea, pero nunca dos de la misma parte.
- Garantizar la secuencia con la unicidad
  `(category_id, competition_part, version)` y el resultado vigente con
  `current_slot = IF(status = 'official', 1, NULL)` más la unicidad
  `(category_id, competition_part, current_slot)` en MariaDB.
- Congelar en los hijos la clasificación completa de Liga —incluida diferencia
  de juegos negativa—, únicamente el campeón de Copa con su Final fuente y los
  partidos que acreditan cada versión con ronda, `stage`, lados, tanteos y
  ganador. No recalcular snapshots al leer ni modelar todavía subcampeón o
  tercer puesto.
- Conservar `source_digest`, fechas, identificadores de actor y nombres snapshot
  en la raíz. La creación y validación efectiva del digest queda reservada al
  servicio de oficialización posterior.
- Mantener identidad histórica interna minimizada en
  `display_name_snapshot` y una proyección pública separada mediante
  `public_display_name` y `public_anonymized_at`. Excluir DNI, email, teléfono,
  dirección, nacimiento, licencia, representante, tokens, evidencias, notas
  privadas y fotografía. La acción de anonimización no se implementa en este
  bloque.
- Tratar los identificadores `source_*` como evidencia escalar sin claves
  foráneas destructivas hacia entradas, jugadores, equipos, rondas o partidos.
  Aplicar `RESTRICT` desde resultado a categoría —bloqueando también borrados
  transitivos de sus ancestros—, `SET NULL` a actores conservando sus nombres y
  `CASCADE` sólo desde una versión a sus hijos técnicos. No ofrecer una
  operación normal de borrado de resultados oficiales ni declarar resueltas
  las cascadas heredadas ajenas al agregado.
- Mantener constraints para versión, digest, identidades, fuentes y resultados.
  Excluir `reopened_by_user_id` del `CHECK` de coherencia porque una versión
  `reopened` debe sobrevivir al borrado del actor mediante `ON DELETE SET NULL`;
  esa constraint tampoco exige por sí misma que el campo sea nulo en estado
  `official`. Fecha, nombre y motivo de reapertura sí quedan protegidos. No
  introducir un trigger: el lifecycle posterior completará la coherencia y la
  limitación no bloquea este cierre de persistencia.
- Ejecutar una migración fail-closed: abortar si ya existe cualquiera de las
  cuatro tablas, preservar esas tablas y limpiar ante fallo sólo las iniciadas
  y marcadas en la misma ejecución con
  `galotxas:6f3b:official-results`. No atribuir transaccionalidad al DDL.
- Crear las tablas vacías, sin backfill ni conversión automática de partidos
  validados, rankings dinámicos o entidades `finished` a historia oficial.

Alternativas descartadas:
- usar el estado o ranking vivo como resultado histórico y recalcularlo en cada
  lectura;
- reutilizar `Season.finished`, `Championship.finished` o `cancelled` como
  certificado deportivo;
- mantener una única fila mutable por categoría o mezclar Liga y Copa en un
  único slot vigente;
- crear automáticamente versiones oficiales a partir de datos existentes;
- enlazar todos los `source_*` mediante borrados en cascada o retener datos
  personales completos por comodidad;
- imponer la coherencia restante del actor reabridor mediante trigger en esta
  fase de persistencia.

Consecuencias:
- El commit funcional `bf698708712a6682fa4a7faf6b8ce22defa1fd98` deja
  disponible una base histórica inmutable, versionada y preparada para
  privacidad, con backfill cero en staging y producción.
- En el cierre de 6.F.3B, `CategoryOfficialResult` no era consumible desde
  Blade, API o React y todavía no existían servicios de lifecycle, locks
  comunes, mutation guards, readiness, cálculo del digest o anonimización
  ejecutable. ADR-049 registra la protección incorporada después por 6.F.3C.

---

# ADR-049 — La evidencia oficial comparte un mutex por categoría

Estado: Aceptada

Fecha: 2026-09-04

Contexto:
- Un snapshot oficial dejaría de ser fiable si un writer pudiera alterar su
  ranking, partidos fuente o participantes mientras se crea, permanece vigente
  o se reabre.
- Liga y Copa comparten categoría, participantes y parte de la estructura; el
  cuadro de Copa depende además del ranking y del seeding de Liga.
- Los distintos controladores y servicios necesitan evitar prechecks
  incompatibles y órdenes de locks que introduzcan carreras o deadlocks.

Decisión:
- Usar `Category` como mutex común de cualquier operación que pueda mutar o
  congelar evidencia oficial. Adquirir después los resultados vigentes en
  orden estable `league` antes que `cup`, seguidos de `Round`, `GameMatch`,
  `CategoryEntry` y `Team`, todo dentro de una misma transacción.
- Centralizar esa disciplina en `OfficialResultLockService` y
  `OfficialResultLock`, y la matriz de impacto en
  `OfficialResultMutationGuard`. No admitir su uso fuera de una transacción.
- Bloquear cambios de resultado o estructura de Liga ante un oficial vigente
  de Liga o Copa, por la dependencia del cuadro de Copa; bloquear semifinal y
  Final ante un oficial de Copa; bloquear participantes ante cualquiera de las
  dos partes.
- Excluir el tercer puesto del resultado oficial v1 y permitir su mutación sólo
  si su clasificación estructural es inequívoca. Ante fase, tipo o `stage`
  ambiguos, consultar ambas partes y fallar de forma cerrada.
- Proteger borrados de categoría y ancestros mediante un precheck comprensible,
  manteniendo `RESTRICT` como defensa última incluso para historia `reopened`.
  No introducir bypass administrativo, force-delete ni borrado normal de
  versiones oficiales.
- Mantener fuera del bloqueo los estados administrativos de temporada y
  campeonato, visibilidad y metadatos no deportivos, nombres vivos de equipo e
  identidad, perfil o fotografía actuales del jugador. No confundir estas
  mutaciones con la evidencia snapshot.
- Exigir que los futuros servicios de oficialización y reapertura de Liga y
  Copa adquieran exactamente el mismo mutex `Category` antes de evaluar,
  congelar o liberar una versión.

Alternativas descartadas:
- comprobar la existencia de un oficial sin bloquear su categoría;
- usar un orden de locks distinto en cada writer;
- considerar independientes Liga y Copa pese a la dependencia de seeding;
- permitir por defecto un partido que no pueda clasificarse estructuralmente;
- añadir un bypass de administrador o depender sólo del error `RESTRICT` de la
  base de datos.

Consecuencias:
- El commit funcional `82d5c35b3c1b20fe6595c4d25f775298b765a154`
  protege los writers actuales y devuelve feedback de dominio uniforme en
  Blade y API, sin migración nueva.
- 6.F.3C no crea, oficializa ni reabre resultados; tampoco añade historial
  Blade, endpoint público, presentación React, cálculo runtime de
  `source_digest` o anonimización final.
- 6.F.3D acreditó después las carreras E2E de writer frente a
  officialize/reopen de Liga sobre este mutex; 6.F.3E incorpora después la
  cobertura equivalente de Copa sobre la misma disciplina.

---

# ADR-050 — Oficialización versionada y reproducible de resultados de Liga

Estado: Aceptada

Fecha: 2026-09-05

Contexto:
- El ranking vivo debe responder a rectificaciones, mientras un resultado
  oficial necesita conservar exactamente la clasificación y los partidos que
  se certificaron en un instante.
- Los fallbacks técnicos de presentación por nombre o identificador aportan un
  orden estable a la vista viva, pero no constituyen criterios deportivos
  legítimos para decidir una clasificación oficial.
- La identidad pública y sus autorizaciones cambian con el tiempo; la evidencia
  debe ser reproducible sin retener datos personales innecesarios ni depender
  de las fuentes vivas.
- ADR-048 define el agregado persistente y ADR-049 el mutex común, pero faltaba
  decidir el proceso autoritativo que crea y reabre una versión de Liga.

Decisión:
- Tratar el resultado oficial de Liga como un snapshot persistido y versionado,
  nunca como un cálculo live durante la lectura. Congelar la clasificación
  completa y todos los partidos fuente validados dentro de la misma operación.
- Evaluar readiness de forma fail-closed sobre filas bloqueadas: modalidad,
  entradas aprobadas, composición de dobles, round robin simple completo,
  estados, tanteos, ganadores y desempates deportivos deben ser coherentes. No
  inventar scores ni aceptar un empate residual no resoluble; devolver
  `unsupported_ranking_tie` cuando sólo quedaría un fallback técnico.
- Compartir el cálculo deportivo entre ranking vivo y oficial, manteniendo
  `name` y `entry_id` exclusivamente como recursos de presentación viva.
- Calcular un digest SHA-256 sobre JSON canónico con esquema versionado
  `league-source-v1`. Incluir reglas, participantes deportivos, partidos y
  ranking; excluir identidad editorial, programación, actor y timestamp para
  que el digest represente la fuente deportiva.
- Resolver la identidad pública exactamente a fecha `officialized_at` y
  congelar una proyección mínima `alias`, `name_initial`, `anonymous` o
  `team_name`, separada del nombre histórico interno. No recalcularla al leer.
- Mantener el lifecycle `official → reopened → nueva versión official`. La
  reapertura sólo añade actor, fecha y motivo normalizado a la versión vigente;
  no cambia su digest, snapshots ni metadatos de oficialización. La nueva
  versión usa una secuencia contigua `1..N`, mientras MariaDB genera
  `current_slot` y garantiza un único oficial vigente de Liga.
- Ejecutar officialize y reopen bajo el mutex `Category` y el orden de ADR-049,
  extendido con fuentes de identidad y actor después de las filas deportivas.
  Traducir las colisiones de unicidad conocidas a conflicto de concurrencia de
  dominio y verificar el agregado antes de confirmar la transacción.
- Permitir que una Copa oficial vigente coexista con officialize/reopen de Liga
  porque cada parte tiene su propio slot; tras reabrir Liga, esa Copa sigue
  bloqueando los writers de Liga y participantes de los que depende su cuadro.
- Mantener 6.F.3D como capa service-only. La UI Blade y el historial pertenecen
  a 6.F.3F; el contrato público de resultados oficiales, a 6.F.3G; la
  oficialización y reapertura de Copa, a 6.F.3E.

Alternativas descartadas:
- publicar como oficial el ranking calculado en cada lectura;
- ordenar empates oficiales mediante nombre o identificador técnico;
- aceptar fuentes incompletas, legacy incoherente o tanteos inferidos;
- sobrescribir una versión al reabrir o reutilizar su número;
- resolver identidad con el estado actual en vez de la fecha de oficialización;
- bloquear sólo la fila del resultado, usar un lock order distinto o tratar la
  Copa vigente como irrelevante para los writers de Liga;
- exponer prematuramente endpoints o botones sin contrato y autorización.

Consecuencias:
- El commit funcional `04231bd1368c10303476efd4b76f4edddf1bb437` implementa
  un lifecycle de Liga reproducible, trazable y resistente a carreras sin nueva
  migración ni superficie HTTP/UI.
- Las siete carreras sobre MariaDB con procesos y conexiones independientes
  acreditan writer/officialize/reopen y concurrencia entre operaciones del
  lifecycle sobre el mutex común.
- La evidencia histórica permanece estable aunque cambien las fuentes vivas o
  desaparezcan actores; una reapertura habilita una nueva versión sin borrar la
  anterior.
- 6.F.3E reutiliza este agregado, la disciplina de locks y las fronteras de
  responsabilidad para oficializar y reabrir Copa sin alterar el lifecycle de
  Liga.

---

# ADR-051 — Exportación PDF A4 live con overflow fail-closed

Estado: Aceptada

Fecha: 2026-09-05

Contexto:
- Administración necesita descargar una vista operativa completa de la
  competición de una categoría sin convertirla en evidencia histórica.
- Liga y Copa pueden existir por separado o simultáneamente, y los estados y
  rectificaciones de los partidos deben reflejarse en la siguiente descarga.
- El requisito de entrega es un PDF binario real, legible y de exactamente una
  página A4; una segunda página o el recorte silencioso de contenido no son
  resultados aceptables.

Decisión:
- Generar desde una ruta web administrativa un PDF A4 portrait con el estado
  `live` actual de Liga y Copa. No consumir snapshots oficiales ni presentar
  la descarga como certificado histórico.
- Separar una transacción corta de lectura y construcción de DTO readonly del
  renderizado posterior. Resolver la identidad con
  `PublicPlayerIdentityService` y excluir PII administrativa.
- Usar directamente Dompdf 3.1.6, con recursos remotos, PHP y JavaScript
  deshabilitados. Probar en orden los presets `standard`, `compact` y
  `dense`.
- Contar las páginas reales después de cada intento y aceptar únicamente una.
  Si todos los presets desbordan, fallar cerrado sin recortar partidos,
  nombres o secciones y sin generar una segunda página.
- Mostrar marcador únicamente para resultados `validated` coherentes;
  representar `postponed` como «Aplazado» y `cancelled` como «Cancelado»,
  sin tanteo para los demás estados.
- Usar temporales request-scoped con cleanup garantizado y devolver el binario
  sin persistirlo en base de datos, filesystem u object storage.

Alternativas descartadas:
- generar HTML imprimible o un fichero que no sea un PDF binario real;
- reutilizar `CategoryOfficialResult` o crear un snapshot persistido para una
  exportación que debe mostrar el estado vivo;
- permitir dos páginas, ocultar filas, truncar nombres o reducir
  indefinidamente la tipografía para forzar el ajuste;
- usar recursos remotos, ejecutar JavaScript/PHP en el renderer o compartir un
  directorio temporal mutable entre peticiones;
- añadir cola, migración, endpoint API público o consumidor React.

Consecuencias:
- El commit funcional `903eefce4d573f2447a0891dde914bf2a43ff6a9`
  proporciona la descarga administrativa sin nueva persistencia ni cambios en
  el contrato API.
- El page-count es un gate de dominio observable: categorías demasiado densas
  reciben un error controlado en vez de un documento incompleto.
- Una descarga posterior puede cambiar si cambian los datos vivos; sólo los
  resultados oficiales versionados conservan evidencia histórica.
- Mejorar la separación visual de jornadas y fases queda como deuda no
  bloqueante, condicionada a mantener una única A4, contenido completo, fixture
  10/45+4 y legibilidad.

---

# ADR-052 — Oficialización versionada y reproducible de resultados de Copa

Estado: Aceptada

Fecha: 2026-09-06

Contexto:
- 6.F.3B creó persistencia genérica para versiones oficiales de Liga y Copa.
- 6.F.3C estableció el mutex común y los guards de evidencia vigente.
- 6.F.3D implementó el lifecycle reproducible de Liga.
- El cuadro de Copa se genera desde el Top 4 de la clasificación viva de Liga y
  el campeón previo podía derivarse de una Final validada, pero seguía siendo
  mutable y no constituía historia oficial persistida.
- El tercer puesto no forma parte del resultado público Cup v1 aprobado.

Decisión:
- Oficializar Copa mediante un lifecycle independiente
  `official → reopened → nueva versión`, reutilizando
  `CategoryOfficialResult` con `competition_part=cup`.
- Resolver los cuatro seeds desde el estado vivo de Liga bloqueado dentro de la
  misma transacción, mediante `BuildCategoryLeagueTableService`; una versión
  oficial de Liga no es precondición ni sustituye esa fuente.
- Rechazar cualquier empate deportivo no resuelto que afecte al Top 4 o al
  corte 4.º/5.º; los fallbacks técnicos por nombre o ID no deciden seeds.
- Exigir exactamente dos semifinales con cruces 1.º–4.º y 2.º–3.º y una Final
  cuyos participantes sean los ganadores de semifinales. Todos los partidos
  decisivos deben estar validados y ser íntegros.
- Permitir cero o una ronda estructural de tercer puesto, excluyéndola de
  readiness deportiva, campeón, snapshots y digest.
- Congelar exactamente un campeón y tres snapshots decisivos con identidad
  minimizada a la fecha de oficialización.
- Calcular `source_digest` canónico bajo `cup-source-v1` a partir de reglas,
  seeds/composición, semifinales, Final y campeón, excluyendo identidad
  presentacional, actor, tiempos, pista, metadatos editoriales, estadísticas
  agregadas de Liga y tercer puesto.
- Mantener la disciplina de ADR-049: mutex `Category`, locks ordenados,
  evaluación sobre datos bloqueados y `current_slot` generado por MariaDB.
- Reabrir sólo mediante actor válido y motivo no vacío, preservando digest,
  campeón y snapshots y sin reabrir Liga en cascada.

Consecuencias:
- El campeón de Copa deja de depender para su historia de una lectura mutable
  de la Final viva.
- Liga y Copa pueden tener simultáneamente una versión oficial vigente, pero
  nunca dos versiones vigentes de la misma parte.
- Una Copa oficial protege semifinales, Final y las fuentes vivas de
  Liga/participantes que determinan su seeding; el tercer puesto continúa
  editable en v1.
- Reabrir Copa libera sus partidos decisivos, pero no anula bloqueos
  independientes de una Liga oficial.
- No existe backfill ni reparación automática de historia.
- La decisión no incorpora UI Blade, API pública, React ni anonimización
  ejecutable; esos consumidores permanecen en bloques posteriores.

---

# ADR-053 — Administración Blade delegada para resultados oficiales

Estado: Aceptada

Fecha: 2026-09-06

Contexto:
- 6.F.3B–E ya proporcionan persistencia versionada, mutex, mutation guards,
  readiness y lifecycle transaccional independientes para Liga y Copa.
- Administración necesita conocer si cada parte puede oficializarse, crear una
  versión, consultar toda la evidencia histórica y reabrir la vigente sin
  reproducir reglas deportivas en Blade.
- Una lectura histórica no puede reconstruirse desde partidos, rankings o
  identidades vivas, porque dejaría de representar lo que se oficializó.
- La reapertura debe actuar únicamente sobre el resultado solicitado mientras
  continúe siendo el current official de su categoría y parte.

Decisión:
- Incorporar al detalle administrativo de categoría una card «Resultados
  oficiales» con estados independientes para Liga y Copa.
- Presentar el current official con versión, fecha, actor snapshot, detalle y
  reapertura. Cuando no exista, consumir la readiness real del backend: READY
  expone un formulario POST con confirmación y NOT READY muestra motivos
  seguros traducidos al español con un control visual y funcionalmente
  deshabilitado, sin POST accionable.
- Centralizar la composición de la vista en
  `CategoryOfficialResultsPresentationService` y la traducción de issues en
  `OfficialResultReadinessIssueFormatter`. Blade no calcula reglas deportivas
  ni duplica guards.
- Mantener un histórico compacto de todas las versiones. El detalle read-only
  consume exclusivamente ranking y snapshots persistidos de Liga o campeón y
  los tres snapshots decisivos de Copa; no inventa subcampeón/tercero ni
  reconstruye identidades históricas desde entidades vivas.
- Reabrir mediante una pantalla de confirmación y un motivo obligatorio de
  hasta 2.000 caracteres. Validar ownership categoría/resultado y que la
  versión siga siendo el current official tanto en HTTP como dentro del
  servicio transaccional.
- Delegar officialize/reopen en los servicios de dominio existentes y traducir
  sólo excepciones conocidas. No incorporar `catch (Throwable)`.
- Limitar 6.F.3F a administración Blade e histórico. No añadir migraciones,
  API pública, Resources, React, anonimización ni borrado de versiones.

Alternativas descartadas:
- recalcular readiness o replicar guards deportivos en vistas/controladores;
- renderizar una acción POST habilitada cuando la parte está NOT READY;
- reconstruir el histórico desde rankings, partidos o identidades actuales;
- permitir reapertura directa de cualquier versión histórica o confiar sólo
  en un precheck HTTP fuera de la transacción;
- mezclar en este bloque el contrato API público o la presentación React.

Consecuencias:
- El commit funcional `a3c4cae6b0f07e08d9afd0f8900169a763a8d918` ofrece la
  gestión Blade completa de Liga y Copa sobre el dominio oficial existente,
  sin migración ni cambio del contrato público.
- El recorrido humano local acreditó Cup
  `v1 official → v1 reopened → v2 official` manteniendo Liga v2 oficial y
  preservando la Final original en v1 y la corregida en v2; el tercer puesto
  permaneció fuera de la evidencia oficial.
- Staging permitió oficializar Liga y Copa de un campeonato finalizado.
  Producción se validó manualmente sin modificar datos reales.
- 6.F.3G incorporó después el API público de resultados oficiales y 6.F.4
  abordará su presentación React.

---

# ADR-054 — API pública de resultados oficiales basada en snapshots

Estado: Aceptada

Fecha: 2026-09-06

Contexto:
- Los rankings y partidos públicos existentes representan el estado deportivo
  vivo y pueden cambiar tras una rectificación; no son una fuente válida para
  reproducir lo que se oficializó.
- Liga y Copa tienen lifecycles, slots vigentes e historias independientes. Una
  versión `reopened` conserva evidencia histórica, pero deja de ser el resultado
  oficial público actual.
- La identidad pública puede cambiar o anonimizarse después de oficializar. La
  lectura histórica debe respetar la proyección congelada sin consultar
  jugadores, usuarios o equipos vivos.
- El contrato público necesita una allowlist menor que el detalle
  administrativo: no debe exponer fuentes, digest, actores, motivos de
  reapertura ni evidencia probatoria de partidos.

Decisión:
- Publicar
  `GET /api/v1/categories/{category}/official-results` sin autenticación y con
  la visibilidad efectiva completa de categoría, campeonato y temporada. Una
  rama privada o inexistente responde `404`; los estados operativos no
  determinan la oficialidad.
- Usar como única fuente pública las versiones `official` vigentes y sus hijos
  persistidos. Resolver Liga y Copa de forma independiente: una parte ausente o
  `reopened` devuelve `null`, sin fallback a datos vivos ni a la última versión
  histórica.
- Publicar para Liga sólo versión, fecha y ranking ordenado por la `position`
  persistida con tipo, nombre público y estadísticas congeladas. Publicar para
  Copa sólo versión, fecha y campeón con tipo y nombre público. No ofrecer
  histórico, subcampeón, tercero o snapshots de partidos en este endpoint.
- Proyectar la identidad exclusivamente desde `public_display_name`. Ante
  `public_anonymized_at` no nulo o nombre público nulo/vacío, devolver
  exactamente `Participante`; nunca usar `display_name_snapshot` interno ni
  reconstruir identidad desde entidades actuales.
- Aplicar Resources públicos dedicados con allowlists estrictas que excluyan
  IDs, `source_*`, digest, actor, estado, parte, metadatos de reapertura y
  timestamps técnicos.
- Cargar únicamente `leagueRows` y `cupWinner` mediante un servicio de lectura.
  Una Liga vigente sin filas, una Copa vigente sin campeón o evidencia tipada
  incoherente falla cerrada para todo el agregado con `500` genérico y
  `data: null`, sin payload parcial ni reconstrucción viva.
- Mantener el endpoint read-only sin nuevos locks. No añadir migraciones,
  operaciones REST de officialize/reopen, endpoints por versión o histórico ni
  consumidor React en 6.F.3G.

Alternativas descartadas:
- reutilizar `CategoryRankingResource`, `PublicCompetitionEntryResource` o
  servicios vivos para calcular ranking, campeón o identidad durante la
  lectura;
- publicar la última versión `reopened` o volver al resultado vivo mientras no
  exista una nueva versión oficial;
- serializar directamente modelos Eloquent o ampliar el payload con evidencia
  y metadatos internos;
- devolver la parte íntegra de un agregado cuando la otra parte oficial está
  estructuralmente corrupta;
- mezclar en el mismo endpoint el histórico, versiones concretas,
  administración o presentación React.

Consecuencias:
- El commit funcional `527cc4873fbd3565c000ce4dd5967801c7f9768f` ofrece un
  contrato público estable y mínimo sobre la misma evidencia reproducible que
  administra Blade, sin nueva migración.
- Cambios posteriores en datos vivos o autorizaciones no reescriben el resultado
  publicado; una anonimización futura puede cerrar la identidad sin filtrar el
  nombre interno.
- Local y staging acreditan payloads con datos, privacidad y estados nulos.
  Producción desplegó el SHA exacto y fue aceptada con la limitación explícita
  de no disponer de categorías públicas para un smoke dependiente de datos.
- 6.F.3 queda CLOSED/PASS. 6.F.4 puede consumir este contrato para presentar en
  React el resultado final oficial sin reproducir reglas deportivas.

---

# ADR-055 — Presentación React de resultados oficiales sin inferencia viva

Estado: Aceptada

Fecha: 2026-09-07

Contexto:
- El frontend ya disponía de standings, schedule y `winner_entry` de partidos
  validados, pero esas proyecciones describen estado deportivo vivo y pueden
  cambiar después de una rectificación.
- 6.F.3G publicó los snapshots vigentes de Liga y Copa mediante
  `GET /api/v1/categories/{category}/official-results`, con partes
  independientes que pueden ser `null`.
- El contrato incluye `version` y `officialized_at` para describir el snapshot,
  aunque la interfaz pública sólo necesita el resultado deportivo útil.
- La presentación debe seguir siendo fail-soft sin trasladar reglas deportivas
  ni autoridad de oficialización a React.

Decisión:
- Tratar `official-results` como la única fuente de oficialidad en React.
  Standings y schedule pueden seguir mostrando estado vivo, pero nunca
  sustituyen una parte oficial ausente o una lectura oficial fallida.
- Usar exclusivamente `officialResults.league.ranking` para la tabla
  «Clasificación oficial». Si `league` es `null` o no puede comprobarse,
  conservar los standings vivos como «Clasificación actual», sin semántica
  oficial.
- Mantener `CupBracket` como representación de partidos y permitir «Ganador:
  X» desde el `winner_entry` de un partido validado, pero no proclamar desde él
  un campeón de Copa. El campeón oficial procede exclusivamente de
  `officialResults.cup.champion`.
- Proyectar en el resumen las tres primeras filas disponibles del ranking
  oficial en el orden y con la `position` recibidos. Este Top 3 es una decisión
  de presentación; React no ordena, recalcula ni consulta standings vivos para
  formarlo.
- Presentar en la tarjeta de Copa la etiqueta «Ganador» y el nombre del champion
  snapshot. No presentar en la interfaz pública `version`, `officialized_at`,
  actor, digest, reapertura, motivo, fuentes, IDs ni otros metadatos
  administrativos o técnicos.
- Resolver errores de `official-results` de forma independiente. Las vistas
  vivas pueden permanecer disponibles con un aviso controlado, pero no se
  convierten en fallback oficial.
- Conservar las cuatro vistas existentes —Resumen, Clasificación, Calendario y
  resultados y Copa— sin ruta, pestaña, store global o dependencia nueva.

Alternativas descartadas:
- inferir el campeón oficial desde el `winner_entry` de una Final validada;
- tratar standings vivos como clasificación oficial;
- usar el último estado vivo mientras `official-results` sea `null` o falle;
- mostrar metadatos administrativos de oficialidad por defecto;
- ordenar o recalcular el Top 3 y duplicar reglas deportivas en React.

Consecuencias:
- El commit funcional `2897a547dc564367891cfbe7a447a9360d5e96a8` implementa
  esta decisión exclusivamente en frontend. Local cerró con 692/692 tests en
  93 archivos, lint, build, `git diff --check` y E2E dirigido de Copa 1/1 PASS.
- Staging quedó READY en Vercel con el SHA exacto y validó humanamente una
  categoría con Liga/Copa oficiales y otra con ambas partes `null`; Railway
  marcó correctamente el cambio frontend-only como SKIPPED.
- Producción desplegó el mismo SHA en Vercel
  (`dpl_HtutX6DydF261YfAwiyvBEKqToGo`, READY) y Railway volvió a marcarlo
  SKIPPED sin alterar su backend SUCCESS. Los smokes generales respondieron
  `200` y la aceptación humana fue PASS.
- Producción no dispone de categorías públicas, por lo que no se atribuye un
  smoke dependiente de `/categories/{id}` ni se fabrican datos para obtenerlo.
- La normalización visual del fondo de Clasificación, Calendario y resultados y
  Copa permanece abierta y fuera de 6.F.4, preferiblemente antes de Liquid
  Glass.
- 6.F.4 y 6.F quedaron CLOSED/PASS y dieron paso a 6.C, imágenes de
  Temporadas, Campeonatos y Categorías, cerrado posteriormente en ADR-056.

# ADR-056 — Portadas de competición independientes con URL pública estable

Estado: Aceptada

Fecha: 2026-09-07

Contexto:
- Temporadas, Campeonatos y Categorías necesitan identidad visual administrable
  sin convertir React en fuente editorial ni crear un segundo sistema de
  archivos.
- `Championship` y `Category` conservaban un `image_path` legado, mientras
  `Season` no disponía aún de esa referencia.
- Las object keys y URLs temporales del bucket son detalles privados e
  inestables que no deben formar parte del contrato público.
- Sustituir o eliminar una imagen combina una escritura MariaDB con object
  storage, que no comparten una transacción atómica.

Decisión:
- Permitir exactamente una portada opcional propia para cada `Season`,
  `Championship` y `Category`, sin galería, herencia ni fallback entre niveles.
- Reutilizar el núcleo multimedia privado con `MediaPurpose::Banner`, perfil
  `banner` y keys opacas en los tres `image_path`; añadir únicamente
  `seasons.image_path` como columna nullable sin backfill.
- Exponer públicamente sólo `image: { "url": "<ruta Laravel estable>" }` o
  `null`. Cada Resource y relación anidada describe la imagen de su propia
  entidad; ninguna respuesta revela key, disco, bucket o URL firmada.
- Servir las tres rutas públicas tras comprobar visibilidad efectiva y reservar
  las rutas Blade autenticadas para preview administrativo de entidades
  privadas.
- Aplicar el ciclo «guardar nuevo → confirmar dominio → limpiar anterior»:
  compensar el objeto nuevo si falla la mutación, ejecutar el cleanup anterior
  sólo tras commit y no revertir una mutación confirmada si ese cleanup falla.
  Una referencia legada inválida no se sirve ni se elimina como media
  gestionada, pero puede sustituirse o retirarse.
- Tratar estas portadas como presentación editorial del dominio, sin impacto en
  rankings, resultados oficiales, snapshots o reaperturas.

Alternativas descartadas:
- heredar la portada del padre cuando falta la propia: ocultaría la ausencia de
  una decisión editorial y acoplaría visualmente niveles independientes;
- serializar `image_path`, una URL S3 o una URL firmada: filtraría persistencia
  interna o entregaría una referencia temporal;
- introducir una galería o un uploader CMS nuevo: ampliaría el alcance y
  duplicaría responsabilidades ya cubiertas por la multimedia común;
- borrar el objeto previo antes de confirmar MariaDB: podría dejar una
  referencia vigente sin binario recuperable.

Consecuencias:
- Blade permite subir, previsualizar, sustituir y retirar la portada de las
  tres entidades sin aceptar `image_path` directo; la API administrativa JSON
  conserva su contrato sin ficheros.
- React puede consumir el descriptor común, ocultar fallos de carga y conservar
  el diseño previo cuando `image` es `null`, sin procesar o ampliar imágenes.
- Las mejoras automáticas de variantes responsive, compresión y entrega siguen
  en el hardening P1 de media y no forman parte del cierre de 6.C.
- 6.C fue aceptado funcionalmente en local, staging y producción. El dataset
  productivo no permite recorrer todos los casos dependientes de competición y
  esa limitación no se presenta como una prueba ejecutada.


---

# ADR-057 — Identidad competitiva única y verificable de `CategoryEntry`

Estado: Aceptada (implementación completa; pendiente de aceptación operacional)

Fecha: 2026-09-24

Contexto:
- `category_entries` sólo garantizaba claves foráneas: permitía filas sin
  identidad, con jugador y equipo a la vez, con un tipo que no coincidía con su
  origen y con la misma identidad repetida en una categoría. Los snapshots
  oficiales ya imponían un `CHECK` equivalente, pero la fuente viva no.
- Generación de Liga y Copa, rankings, dashboard y oficialización confían en la
  entrada como participante; los lectores infieren la identidad de formas
  distintas (`entry_type`, claves foráneas o ambas).
- La API administrativa heredada creaba entradas con validación superficial y
  con el `status` por defecto `pending`, que ningún flujo aprueba después.
- Los escritores Blade repartían reglas entre controladores, y los de dobles no
  usaban el guard de resultados oficiales ni bloqueaban la comprobación de
  pertenencia a un equipo.

Decisión:
- Exigir que una entrada referencie exactamente un jugador (`player`) o un
  equipo (`team`), coherente con su tipo, y que cada identidad aparezca como
  máximo una vez por categoría con independencia de `status`.
- Aplicar la modalidad del campeonato en escritura y rechazar, sin convertir ni
  reparar datos, el cambio de `type` mientras existan inscripciones, entradas o
  equipos.
- Concentrar toda escritura de entradas en `CategoryEntryService`, que exige el
  `OfficialResultLock` devuelto por el guard de impacto `PARTICIPANTS` y el orden
  de locks canónico, y que valida identidad, modalidad, duplicados, inscripción
  aprobada y composición del equipo.
- Respaldar la garantía en MariaDB con un único `ALTER` que añade el `CHECK`
  `category_entries_identity_check` y los `UNIQUE`
  `category_entries_category_player_unique` y
  `category_entries_category_team_unique`. La migración es forward-only, aborta
  antes de cualquier cambio de esquema si hay datos heredados incoherentes y
  no repara, fusiona ni elimina filas.
- Traducir los fallos `1062` y `4025` de la base de datos a la misma excepción
  de dominio controlada (`422`), sin exponer SQL; el `409` de resultados
  oficiales no cambia.
- La API heredada conserva ruta y respuesta, valida con un FormRequest y crea
  entradas `approved`.
- No modificar las acciones `ON DELETE`, no añadir un `CHECK` sobre `status` ni
  un ciclo de vida de entradas, y no añadir `championship_id` ni triggers.

Alternativas descartadas:
- unicidad acotada por estado con una columna generada: exigiría un vocabulario
  de estados y un flujo de reingreso que no existen;
- reglas de modalidad, equipo o composición mediante triggers o claves
  compuestas: sin precedente en el repositorio y frágiles frente a
  `teams.category_id` nullable con `SET NULL`;
- reparar o depurar automáticamente los datos heredados: inventaría identidad;
- serializar en este bloque de forma concurrente la regla funcional vigente de
  exclusividad de jugador entre categorías del mismo campeonato, hoy comprobada
  sólo en la aplicación: exigiría estado denormalizado o un lock de campeonato y
  amplía el alcance.

Consecuencias:
- El flujo de inscripción de individuales sólo reutiliza una entrada existente si
  ya es exactamente coherente y `approved`; cualquier otra falla cerrada y revierte
  la inscripción, porque no existe un ciclo de vida de `status` que promueva o
  repare una entrada heredada.
- Los lectores existentes no necesitan cambios: con el `CHECK`, los predicados
  por `entry_type` y por clave foránea son equivalentes. La readiness conserva
  sus comprobaciones defensivas para datos escritos por SQL.
- Las tres pruebas de readiness que persistían filas malformadas se evalúan con
  entradas en memoria.
- El índice implícito de la clave foránea de `category_id` queda sustituido por
  el `UNIQUE` compuesto, que la sirve; no hay cambio de semántica.
- Persiste como deuda la serialización concurrente de la regla funcional de
  exclusividad de jugador entre categorías de un mismo campeonato, que sigue
  vigente y comprobada sólo en la aplicación, y, en la gate de borrado, el equipo
  que queda con un miembro tras eliminar un jugador.
- La migración remota exige sondas de solo lectura previas, autorización
  explícita y el gate de backup/dump de ADR-041.

# ADR-058 — Revocación total defensiva de credenciales

Estado: Aceptada

Fecha aproximada: 2026-09

Contexto:
- ADR-035 estableció que el logout normal de la API revoca únicamente el token de acceso actual (Sanctum), no todos los tokens, lo cual sigue siendo válido y necesario para permitir múltiples dispositivos.
- Existía un riesgo de seguridad de que un usuario desactivado o un administrador que restablece o cambia su contraseña pudiera mantener otras sesiones activas (ya sea mediante otros tokens no revocados o sesiones de base de datos) o que la reactivación revalidara credenciales antiguas.

Decisión:
- Un restablecimiento exitoso de contraseña, un cambio de contraseña por parte de un administrador y la desactivación explícita de un usuario (`active=false`) provocarán la revocación inmediata de todos sus personal access tokens (Sanctum) y todas sus sesiones duraderas de base de datos.
- La reactivación de un usuario no restaura las credenciales previas; el usuario deberá iniciar sesión nuevamente para obtener un nuevo token.
- El middleware `EnsureUserIsActive` deja de revocar únicamente el token en uso y se convierte en una ruta defensiva de revocación total.
- El logout normal a través de la API preservará deliberadamente su semántica actual (revocar sólo el token de la sesión desde la que se invoca).
- Si un administrador cambia su propia contraseña o se desactiva a sí mismo, su sesión en Blade terminará explícitamente, obligándole a re-autenticarse.

Consecuencias:
- Sustituye parcialmente a ADR-035 únicamente en lo que respecta a la revocación por inactividad y restablecimiento de contraseña. El historial de ADR-035 sobre el logout normal y el token actual no se reescribe.
- Protege el sistema frente a credenciales filtradas o compromisos de cuenta detectados, asegurando que un usuario desactivado no conserva ninguna vía de acceso subyacente.
- El riesgo de que un token sea extraído mediante XSS se mitiga al disponer de un botón de emergencia (desactivación/cambio de contraseña). El cambio de arquitectura a cookies (J2) no es un requisito previo para esta capa defensiva fundamental.
- No se requiere migración de esquema. Las tablas `sessions` y `personal_access_tokens` existentes, junto con la arquitectura Bearer/localStorage actual, son suficientes para J1 hasta que se aborde la migración J2.

# ADR-059 — Sesión SPA de doble modo (5.7-J J2)

Estado: Aceptada (validada en staging; capacidad apagada por defecto; supuestos operativos de coexistencia Bearer y rollback sustituidos por ADR-061, conservada como registro histórico)

Fecha aproximada: 2026-10

Contexto:
- La auditoría J0 mantuvo como riesgo que un XSS puede exfiltrar el Bearer durable de `localStorage`. La arquitectura objetivo (A2) es una sesión Laravel de primera parte con cookie HttpOnly, host-only en el host de la API, frontend y API en el mismo sitio (`galotxesmonover.es` / `api.galotxesmonover.es`; staging `api-staging.`).
- `statefulApi()` de Sanctum decide el modo por `Origin`/`Referer` y aplicaría CSRF y sesión a un bundle React ya cargado que aún envía Bearer, provocando `419` y el borrado de un token válido. Tampoco encaja una cookie `XSRF-TOKEN` legible por JavaScript con una cookie host-only de la API.

Decisión:
- Endpoints dedicados (`GET /auth/csrf`, `POST /auth/session/login|register|logout`) en lugar de ramificar los endpoints legacy, para dejar intacto el contrato Bearer y simplificar el rollback; la lógica de cuenta se comparte en `AccountAuthenticationService`.
- Señal de transición explícita `X-Galotxas-Auth-Mode: session`; además exige flag activo, `Origin` exactamente igual a `FRONTEND_URL`, ausencia total de `Authorization` y una ruta de sesión o `auth:*` con la cookie SPA, de modo que la navegación pública anónima no crea sesiones. La cabecera por sí sola nunca basta.
- No se habilita `statefulApi()` globalmente. Un middleware (`SpaSessionMode`) ejecuta, sólo en modo sesión, un pipeline con `EncryptCookies`, `AddQueuedCookiesToResponse`, `StartSession`, un CSRF propio y `AuthenticateSession` de Sanctum.
- Cookie SPA propia (`SPA_SESSION_COOKIE`, por defecto `galotxas-spa-session`) aislada de la de Blade: host-only, `HttpOnly`, `Secure` fuera de local, `SameSite=Lax`, `path=/`. La configuración de sesión se aplica por petición y se restaura en `finally`, reiniciando almacén de sesión y guards, para no filtrarse entre peticiones del mismo proceso; durante la petición el guard por defecto es `web`. Ambas sesiones comparten la tabla `sessions`, así que la revocación total de J1 las alcanza.
- CSRF explícito por JSON: `/auth/csrf` devuelve el token de sesión de Laravel; sin cookie `XSRF-TOKEN`; el cliente envía `X-CSRF-TOKEN` y renueva el token tras login, registro y logout y ante `419`. El CSRF se aplica también bajo PHPUnit.
- `SPA_SESSION_AUTH_ENABLED=false` por defecto; `supports_credentials` de CORS lo sigue y `deploy:check` valida cookie, origen y same-site cuando está activo.
- Bearer y sesión coexisten durante la transición; el login/registro por sesión no emite personal access tokens y el logout legacy invocado desde una sesión responde `409`.

Consecuencias:
- Con el flag apagado el comportamiento es el de ADR-008/ADR-035/ADR-058; React sigue usando Bearer y `localStorage`, y el XSS sobre ese token sigue siendo un riesgo abierto hasta J3. Estos ADR no se reescriben; ADR-008 y la parte de almacenamiento de ADR-035 se sustituirán cuando J3 esté aceptado en producción.
- Pendiente fuera de J2: migración de React (J3), `school/enrollments` no consume la identidad de sesión por ser una ruta pública sin estado, expiración de tokens, revocación global y corte de los PAT legacy de la SPA, y la actualización de `legal/cookies.md` antes de activar J3.
- Límites conocidos: la cookie no usa prefijo `__Host-` por mantener HTTP local; la validación same-site usa una heurística simple de dominio registrable.
- No requiere migración de esquema ni operación sobre datos.

# ADR-060 — Migración de React a sesión por cookie HttpOnly (5.7-J J3)

Estado: Aceptada (J3 CLOSED / PASS: local, staging y producción con aceptación manual real; commit funcional `526cf7f`, producción en `f7408d5`; la limpieza con logout remoto, la coexistencia Bearer y el rollback a Bearer quedan sustituidos por ADR-061, conservada como registro histórico)

Fecha aproximada: 2026-10

Contexto:
- ADR-059 dejó el backend preparado y validado en staging, pero React seguía enviando el Bearer guardado en `localStorage`, expuesto a exfiltración por XSS.
- Ante un rollback, un frontend que cambia de modo no debe degradar en silencio a anónimo una acción hecha con intención de sesión. El backend sigue aceptando Bearer, pero no se garantiza la continuidad de los bundles antiguos ya abiertos (ver la limpieza compartida de `localStorage.token` más abajo).

Decisión:
- Corte del navegador de Bearer/`localStorage` a la cookie de sesión SPA HttpOnly: `credentials: include`, `X-Galotxas-Auth-Mode: session`, `/auth/session/login|register|logout` y `/me`. Login y registro no reciben ni guardan ningún PAT, y el cliente normal no emite `Authorization`.
- El token CSRF (no es una credencial de autenticación) se obtiene de `/auth/csrf`, se mantiene sólo en memoria y se envía como `X-CSRF-TOKEN` únicamente en peticiones mutantes. Un primer `419` refresca el CSRF una vez (refresh de vuelo único compartido por las peticiones concurrentes) y reintenta una vez; `/auth/csrf` nunca se reintenta; un segundo `419` invalida la sesión local sin bucle (reintento e invalidación por `419` sustituidos por [ADR-067](#adr-067--peticiones-ligadas-a-su-sesión-y-sin-reintentos-automáticos)). `401` y el `403` de usuario inactivo invalidan; un `403` ordinario no.
- Arranque con verdad del servidor: `GET /me` forzado en modo sesión. Sin cookie SPA el backend permanece sin estado y responde `401`; no se pide `/auth/csrf` ni se crea sesión anónima, y no se persiste ningún indicador de sesión.
- Modelo de restauración de cuatro estados (`restoring`, `anonymous`, `authenticated`, `failed`). `AuthProvider` siempre renderiza sus hijos: las rutas públicas se pintan al instante. Sólo esperan `ProtectedRoute`, el área de cuenta del Navbar y Login. Un fallo de red o 5xx no se representa como anónimo confirmado y ofrece reintento.
- Sincronización entre pestañas con `BroadcastChannel` `galotxas-auth`, que sólo transporta el tipo de evento y un identificador de pestaña: un cierre de sesión limpia las demás y un cambio de sesión provoca un nuevo `/me`; sin soporte hay consistencia eventual en la siguiente petición.
- Limpieza única del Bearer heredado: se captura `localStorage.token`, se elimina de inmediato, se intenta un `/auth/logout` aislado y best-effort y nunca se restaura ni se canjea por una sesión. No revoca globalmente los PAT de otros dispositivos.
- Un logout sin confirmación del servidor devuelve `false`, conserva la sesión local y muestra un error accesible. Tras un restablecimiento de contraseña (que ejecuta la revocación total de J1) React limpia su estado y avisa a las demás pestañas; el usuario inicia sesión de nuevo.
- Inscripción de Escuela: el marcador de ruta `SpaSessionWhenClaimed` conserva la ruta pública y sin estado sin cabecera de modo (y con Bearer legacy); con la cabecera nunca se guarda como anónima: `403` con el flag apagado, `401` sin sesión autenticada y vínculo con el usuario con sesión válida. El origen exacto sigue exigiéndolo `SpaSessionMode`.
- La compatibilidad Bearer del backend, los endpoints legacy y `HasApiTokens` se mantienen temporalmente para rollback, para clientes que aún posean un PAT y para J4. Como `localStorage` es compartido por las pestañas del mismo origen, la limpieza de J3 puede retirar el token de una pestaña antigua ya abierta en el mismo perfil de navegador: su continuidad no está garantizada y pedir un nuevo inicio de sesión es aceptable e intencionado.
- La infraestructura E2E adopta SPA session activada, driver `database`, runner con la red de `web` en `127.0.0.1` y healthcheck `/up`, para que la semántica de sitio y origen de la cookie coincida con la arquitectura real.

Consecuencias:
- J3 está aceptado operacionalmente en producción: queda sustituido el almacenamiento en `localStorage` de ADR-008 y de la parte de almacenamiento de ADR-035 para el navegador. Esos ADR históricos no se reescriben.
- Rollback: primero devolver el frontend a la versión Bearer anterior; sólo después, si se desea, apagar `SPA_SESSION_AUTH_ENABLED`. Apagar el flag con el frontend J3 activo hace que sus peticiones con intención de sesión fallen cerradas (los `403` de `RequireSpaSessionMode`/`SpaSessionWhenClaimed`) en lugar de degradarse a anónimas.
- Un arranque anónimo emite un `GET /me` con `401` esperado, visible en la consola del navegador; es aceptable y no bloquea el contenido público.
- La cookie de sesión es la credencial del navegador: está protegida frente a la lectura por JavaScript, pero no frente a acciones realizadas dentro de la página. No se añade CSP, expiración de PAT, logout global ni sesión absoluta.
- `legal/cookies.md` (LEG-003) se actualiza a 1.1.0 y se regenera la proyección legal.
- Pendiente fuera de J3: J4 para corte y limpieza de PAT legacy; expiración de tokens de clientes externos; heurística same-site simple y ausencia de prefijo `__Host-` (heredadas de ADR-059).
- No requiere migración de esquema ni operación sobre datos.

# ADR-061 — Retirada controlada del Bearer legacy y estado final de autenticación

Estado: Aceptada (5.7-J J4 CLOSED / PASS en staging y producción; commit funcional final `bfeac1f`)

Fecha aproximada: 2026-10

Contexto:
- ADR-059 introdujo la sesión SPA de doble modo y ADR-060 migró React a ella.
- Tras J3 seguían existiendo la emisión y la aceptación de Bearer y filas históricas de PAT en `personal_access_tokens`.

Decisión:
- La sesión SPA por cookie es el único mecanismo de autenticación soportado para React y para la API de primera parte consumida por la SPA. El panel administrativo Blade conserva su sesión Laravel propia.
- Estado final y por defecto de los gates Bearer: `LEGACY_BEARER_ISSUANCE_ENABLED=false` y `LEGACY_BEARER_ACCEPTANCE_ENABLED=false`, con semántica fail-closed estricta: sólo el booleano exacto `true` abre un gate. `true/true` permanece como compatibilidad break-glass explícita, `false/true` como estado de transición controlada y `true/false` es inválido y lo rechaza `deploy:check`.
- Los endpoints legacy de emisión (`POST /auth/login` y `/auth/register`) permanecen en el código pero responden `403` mientras la emisión esté apagada.
- Un intento `Authorization: Bearer` explícito se rechaza con `401` antes de Sanctum mientras la aceptación esté apagada. Si hay a la vez sesión SPA y Bearer explícito, se rechaza como Bearer: no hay fallback a la sesión.
- Comandos operativos: `auth:legacy-pat-report` (sólo lectura, agregados, `--since` ISO 8601) y `auth:purge-legacy-pats` (dry-run por defecto; la eliminación exige `--confirm=PURGE-LEGACY-PATS` exacto y sensible a mayúsculas, ambos gates como booleanos estrictos `false`, sólo `tokenable_type` `App\Models\User`, bloques acotados, conserva otras filas, usuarios y sesiones y es repetible tras un fallo parcial).
- La limpieza final de `localStorage` sólo elimina `token` y `user`; no los lee, no los reutiliza, no los transmite y no llama a `/auth/logout`.
- `HasApiTokens`, `personal_access_tokens` y las rutas legacy se mantienen intencionadamente; no se elimina esquema.
- No se introduce expiración global de PAT: no existe ningún consumidor PAT soportado que mantener vivo, y actualmente no hay cliente externo o móvil Bearer soportado.
- Staging y producción se purgaron hasta 0 PAT de usuario.

Consecuencias:
- Se cierra la exposición a XSS causada específicamente por el almacenamiento Bearer duradero en el navegador. No se afirma que HttpOnly elimine todo el riesgo XSS/CSRF ni de seguridad.
- El rollback operativo a un frontend Bearer anterior a J3 deja de ser el camino normal. Reabrir el Bearer es una acción break-glass explícita que exige ambos gates en `true` y, si se usa la emisión legacy, crearía PAT nuevos; los PAT purgados no regresan.
- Sustituye los supuestos operativos vigentes de coexistencia Bearer, logout remoto legacy y rollback de ADR-059 y ADR-060, que se conservan como registro histórico.
- La revocación de J1 sigue aplicándose a las sesiones y a cualquier PAT que existiera si se reabre la compatibilidad.
- No requiere migración de esquema.

# ADR-062 — Retirada competitiva de participantes: persistencia e integridad (G0.2a)

Estado: Aceptada (G0.2a, servicio interno G0.2b y guards G0.2c implementados localmente; M1/M2 remediados y N1 acotado, pendiente de nueva revisión independiente; sin llamador operacional ni despliegue)

Fecha: 2026-11-08

Amplía ADR-057.

**Supersesión parcial posterior (2026-11-14):** [ADR-063 — E6](#adr-063--e6-conservación-de-procedencia-e-historia-frente-a-borrados)
sustituye únicamente la consecuencia que permite borrar evidencia de retirada
al eliminar categoría, campeonato o temporada. El texto original se conserva
como registro histórico; las demás reglas deportivas de ADR-062 siguen vigentes.
La aprobación normativa de E6 no acredita implementación ni cambia las FK existentes.

Contexto:
- ADR-057 garantizó una identidad competitiva única por categoría y no definió
  un ciclo de vida de `status`. Un abandono durante la competición no tenía
  representación: el único recurso era borrar participantes, que G0.1 bloquea
  cuando existe historia, o introducir resultados artificiales como 10-0.
- Las reglas deportivas aprobadas exigen conservar los resultados jugados
  reales, excluir del cómputo de categoría y campeonato los partidos contra un
  retirado y no inventar tanteos para los partidos no disputados.

Decisión:
- La retirada es un estado de la participación competitiva, no un borrado del
  jugador, equipo, inscripción ni partidos. `CategoryEntry.status` sigue siendo
  texto sin cast a enum y añade el valor canónico `withdrawn`
  (`CategoryEntryService::WITHDRAWN`). No se duplica la fecha de retirada en
  `category_entries` ni se añaden estados de `GameMatch`, indicadores de
  elegibilidad de ranking ni columnas en `game_matches`.
- En individuales se retira la entrada del jugador. En dobles, el abandono de
  cualquiera de los dos miembros retira siempre la entrada completa del
  equipo; no hay sustituciones ni cambios de composición. Equipo, miembros,
  inscripciones y la regla de una categoría por jugador y campeonato se
  conservan.
- `category_entry_withdrawals` guarda una única retirada por entrada (`UNIQUE`):
  administrador que la registra (`actor_user_id`), miembro afectado cuando se
  conoce (`affected_player_id`, nullable; nunca se inventa quién inició el
  abandono), motivo no vacío, huella SHA-256 hexadecimal de la previsualización
  confirmada y fecha.
- `category_entry_withdrawal_matches` guarda, por cada partido modificado por la
  retirada (`UNIQUE` por partido), la acción (`not_played` o `legacy_annulled`)
  y los valores vivos previos en columnas tipadas: estado, tanteos, ganador,
  `submitted_by` y `validated_by`. Un `CHECK` ata cada acción a un estado previo
  coherente: `not_played` sólo procede de `scheduled` o `postponed` sin tanteo,
  ganador ni actores; `legacy_annulled` sólo de `validated` con tanteo no
  empatado y ganador.
- Claves foráneas: la evidencia sigue a su entrada y a su partido en cascada,
  igual que el resto de la historia de una categoría; el actor, los actores de
  resultado preservados y el miembro afectado usan `RESTRICT`. Los flujos
  administrativos de borrado de inscripción, equipo, jugador, entrada y usuario
  rechazan antes, con el `409`/flash controlado de G0.1, cualquier borrado que
  destruiría esa evidencia, incluida una entrada retirada sin partidos.
- Invariante del servicio, no de la base de datos: una entrada `withdrawn` tiene
  exactamente una retirada y toda retirada pertenece a una entrada `withdrawn`.
  Ningún `CHECK` puede garantizar esta relación entre tablas; la mantendrá el
  único escritor (G0.2b) dentro de una transacción. La migración aborta, sin
  reparar nada, si ya existen entradas `withdrawn` sin evidencia.
- Los resultados jugados reales no se modifican y siguen contando en los
  rankings de temporada e histórico. Los partidos contra un retirado no cuentan
  en categoría ni campeonato para ninguno de los dos lados. Los no disputados
  por la retirada no tienen tanteo, ganador ni aportación a ranking.
- Un 10-0 artificial heredado nunca se infiere del tanteo: sólo se anula si el
  administrador lo identifica expresamente, de forma atómica con la retirada.
  Un 10-0 real se conserva.
- La retirada es irreversible por el flujo normal en esta versión. La evidencia
  previa permite una rectificación auditada futura, que no forma parte de esta
  decisión.

Servicio interno G0.2b y flujo administrativo futuro G0.4:
- El administrador selecciona un jugador o una pareja y elige «Registrar
  abandono». El sistema previsualiza todos los partidos afectados y propone
  cerrar como «no disputado por retirada» los no resueltos y sin reportar. El
  administrador confirma el conjunto completo una sola vez, no partido a
  partido.
- Un partido sin resultado registrado no es necesariamente un partido no
  jugado. Los partidos `submitted`, `under_review`, incoherentes o ambiguos
  bloquean la confirmación. No todos los bloqueos tienen hoy una resolución
  administrativa segura: solicitudes pendientes y reportes huérfanos requieren
  el mecanismo auditado obligatorio de G0.4 descrito más abajo.
- G0.2b ejecuta la retirada confirmada de forma atómica, con el orden de locks
  canónico, el guard de resultados oficiales y la huella de la previsualización.
  El contrato implementado se describe en `01-domain.md`, «Servicio interno
  transaccional (G0.2b)»: preview read-only, confirmación del conjunto completo,
  anulación legacy exclusivamente explícita, conservación de reportes y
  reintentos exactos sin duplicación. Propone todos los `scheduled`/`postponed`
  elegibles, independientemente de su fecha, sin inferir que se jugaron o no por
  la fecha o la ausencia de tanteo. `scheduled_date` es hora civil Europe/Madrid;
  preview distingue futuros, pasados (incluido el instante exacto de inicio) y
  sin fecha, muestra ISO CET/CEST y marca los dos últimos para verificación
  administrativa especial. La confirmación exige digest canónico vigente y
  declaración colectiva expresa de que **todos** los propuestos no se
  disputaron; si hay pasados/sin fecha exige además una acreditación explícita
  de su verificación especial. El conjunto completo se deriva en backend,
  sin selección mediante casillas por partido. Ninguna declaración salta
  bloqueos por resultados, reportes o solicitudes. Cualquier ronda de Copa
  impide la retirada, aunque no tenga partidos.
- G0.2b conserva el rechazo de solicitudes pendientes y reportes huérfanos en
  partidos sin resolver. No se exige ni permite inventar resultados o destruir
  evidencia para desbloquearlos. **G0.4 debe aportar, antes de activar retiradas,
  un mecanismo administrativo auditado de resolución de estas incidencias**,
  preservando reportes y trazabilidad de reprogramaciones. El flujo actual de
  conflictos sólo resuelve `under_review` con un resultado real y no sustituye
  ese mecanismo. G0.2b no lo implementa.
- No se conecta el servicio a ninguna superficie operacional. G0.2c añade
  guards comunes de resultados/reportes/reprogramaciones y generación, con
  lecturas actuales bajo el mutex de categoría; conserva resultados genuinos,
  evidencia tipada y solicitudes anteriores sin reabrir fixtures. La generación
  de Copa en categorías con retiradas queda bloqueada hasta G0.3, sin definir
  ahora la política de clasificación. Auditoría de llamadores, locks y límites:
  `01-domain.md`, «Protección de writers tras la retirada (G0.2c)». Las lecturas
  actuales de competición bajo locks no renuevan el snapshot de modalidad de
  una transacción externa `REPEATABLE READ`; el llamador debe tomar el lock de
  categoría antes de su primera lectura consistente (detalle en `01-domain.md`).
  Tras la auditoría independiente M1, reportes y reprogramaciones abren sus
  transacciones propias en READ COMMITTED para evitar gap locks cruzados entre
  categorías sobre lados ausentes, preservando todos los locks actuales.
  Se prefiere prevenir ese patrón a repetirlo mediante reintentos. No se cambia
  el aislamiento de una transacción externa ni se reintenta dentro de ella:
  1213/1205 abortan toda la unidad externa. M2 distingue su invalidación fatal
  con `MatchParticipantTransactionInvalidatedException` (`RuntimeException`,
  no `InvalidArgumentException`); el llamador debe abortar la operación y no
  continuar escribiendo. El tipo por sí solo no impide autocommit posterior si
  se ignora el fatal. En raíz se conserva el conflicto 422 existente; otros
  errores SQL se propagan. N1 aplica READ COMMITTED sólo en raíz del alta de
  inscripción individual, manteniendo el lookup actual de `ensureForPlayer`
  introducido por G0.2c. El SET previo a BEGIN no garantiza el aislamiento si
  Laravel reconecta entre ambos; ese límite se documenta sin hooks nuevos ni
  cambio global de aislamiento. Contrato y límites completos en
  `01-domain.md`, G0.2c; evidencia reproducible en `05-testing.md`.

Contrato de presentación futuro (G0.4), en administración Blade y en React:
- se mantienen visibles los nombres de ambos rivales en todos los partidos del
  calendario original, y la identidad y los nombres originales de la pareja;
- el participante o equipo retirado se muestra claramente como «Retirado»;
- partido futuro no disputado: «No se disputará · Retirada de
  [participante/equipo]»; cancelación registrada: «No disputado por retirada»;
- nunca se muestran tanteos artificiales 0-0 ni 10-0 para esos partidos; los
  partidos jugados conservan su tanteo real aunque no cuenten en la
  clasificación de categoría o campeonato;
- las entradas retiradas siguen visibles en listas históricas de participantes
  y calendarios, a pesar de los filtros `approved` existentes.

Consecuencias:
- G0.2a sólo añadió persistencia e integridad. G0.2b añade el servicio interno;
  no existe ruta, comando, controlador, job ni API que lo invoque. G0.2c
  (guards de writers) está implementado localmente, pendiente de revisión
  independiente. G0.3 (rankings y oficialización de Liga/Copa) y G0.4
  (administración, corrección legacy y presentación) siguen siendo obligatorios
  antes de activar la funcionalidad.
- G0.2a no modificó los lectores `approved` ni la readiness: ésta podía aceptar
  una categoría si el retirado no tenía partidos y los restantes `approved`
  formaban una competición válida. G0.3-B1 excluye retiradas del ranking vivo
  competitivo y G0.3-B2.a cierra expresamente esa vía v1 con
  `withdrawals_require_v2`, también ante registro sin cambio de estado o
  evidencia de partidos con referencias discordantes/ajenas. El guard se aplica
  en la revalidación operacional bajo locks y permanece hasta implementar y
  validar independientemente v2 en B3. B2.a no define ni activa esa versión ni
  cambia el esquema oficial. B2.b añade exclusivamente el clasificador interno
  read-only descrito en
  `01-domain.md`, con procedencia `original_cohort_unproven` separada de la
  completitud estructural. B2.c conserva el diseño de persistencia v2 pendiente.
  La remediación M-1 abre la oficialización de Liga raíz con READ
  COMMITTED y controla 1213/1205; en transacción externa preserva aislamiento,
  revierte explícitamente toda la unidad y propaga invalidación fatal.
  Contrato y decisiones B2.c pendientes:
  `01-domain.md`, «Cierre de la vía insegura de oficialización v1».
- Los borrados de categoría, campeonato y temporada conservan su política en
  cascada y eliminan también esta evidencia, como el resto de la historia de
  la categoría (limitación conocida de G0.1).
- La migración es forward-only, aditiva y exige el gate de ADR-041 en entornos
  remotos. El marcador de propiedad, único por ejecución, se incorpora al
  `CREATE TABLE`; la limpieza sólo elimina tablas con el marcador exacto de esa
  ejecución. Una interrupción del proceso o un fallo de limpieza requiere la
  recuperación manual autorizada descrita en `01-domain.md` (G0.2a).

### Anexo arquitectónico NO NORMATIVO a ADR-062 — G0.3-B2.c1

**Nota de lectura posterior:** este anexo conserva el estado histórico de c1,
anterior a la aprobación de E6. El estado vigente es **E6 APPROVED** por ADR-063;
E1–E5 siguen pendientes. C1 no aprobó esas decisiones ni DDL final. La
supersesión limitada de borrados procede de ADR-063, no de este anexo.

Fecha: 2026-11-13; correcciones de auditoría: 2026-11-14. C1 está verificado
localmente y pendiente de cierre independiente tras incorporar la revisión
final. Este anexo describe una propuesta futura; **no modifica la decisión
aceptada de ADR-062**, sus reglas deportivas ni sus cascadas de borrado.
No aprueba DDL final ni presenta E1–E6 como decisiones aceptadas.

Contrato dedicado:
[36-league-provenance-and-official-evidence.md](36-league-provenance-and-official-evidence.md).
Propone genesis de categoría, manifests append-only con secuencia y run común
por campeonato, observaciones separadas de retirada y revisiones inmutables de
resultado. Separa generación instrumentada de adopción legacy auditada: ésta
certifica el estado observado, sin recuperar el calendario original perdido.
Genesis es frontera de aplicación, no prueba criptográfica frente a SQL directo
o writers sin instrumentar.

La dirección oficial v2 usa un payload canónico por versión, participantes
relacionales, filas existentes sólo para elegibles y snapshots existentes para
todos los resultados genuinos validados. Cancelaciones sin scores inventados;
v1 intacta byte por byte, sin backfill ni reinterpretación oficial histórica.
El contrato distingue integridad SQL/aplicación, migración MariaDB 11.4
forward-only, recuperación DDL parcial, locks y riesgos de versiones mixtas.

**E1–E6 pendientes de aprobación explícita:** E1 oficialización de calendarios
legacy adoptados (procedimiento G0.4 aprobado); E2 retiradas previas sin
procedencia fiable (recomendación fail-closed); E3 regeneración tras revisiones
(prohibir por defecto preservando correcciones); E4 altas posteriores al
calendario (mantener inscripción y bloquear elegibles ajenos a cohorte);
E5 identidad histórica de retirados (mínima y con reglas vigentes de
anonimización, sin posiciones inventadas); E6 borrado de categorías/campeonatos/
temporadas con manifests o revisiones (preservar borrado sin historia y proteger
historia deportiva efectiva). Son recomendaciones, no reglas aprobadas.
E6 debe aprobarse antes de autorizar c2 y de elegir acciones FK; contrastar
sus efectos sobre las rutas reales de borrado, incluida categoría vacía.

B2.c2 **no está autorizado**. Secuencia reservada: c1 arquitectura/contrato →
c2 esquema de procedencia → c2b persistencia append-only de revisiones, writer
y protección de regeneración → c3 writers de genesis/generación/observaciones
y preview v3 → c4 loader bloqueado/validación de procedencia/clasificador →
c5 esquema oficial v2/payload canónico/participantes → c6 reconstrucción
histórica/integridad/compatibilidad → B3 oficialización operacional de Liga →
B4 política de Copa → G0.4 activación administrativa y adopción legacy auditada.
Las tablas oficiales v2 pertenecen a c5, tras aprobar formato y decisiones
relevantes; c2 sólo crea infraestructura de procedencia. Sólo documentación
en c1, sin activación ni retirada del guard B2.a.

---

# ADR-063 — E6: conservación de procedencia e historia frente a borrados

Estado: Aceptada — **E6 APPROVED**; conformidad operacional pendiente. B2.c2
autorizado sólo para implementación local y E2E aislado; ejecución remota
bloqueada hasta procedimiento revisado y específicamente autorizado.

Fecha: 2026-11-14

**Actualización posterior B2.c2 (2026-11-14):** el usuario autorizó por separado
la implementación local del esquema vacío sobre `3a36693`. C1 ya estaba revisado
y commiteado en `a2af5d9`. La implementación y su evidencia están en documento 36
y `05-testing.md`; no acreditan conformidad operacional E6 ni autorizan remotos
o fases posteriores. Los estados de autorización del texto de aprobación que
sigue describen aquel momento histórico. E1–E5 y P1/P2 continúan pendientes.

Autoridad: aprobación de producto expresamente delegada por el usuario para
registrar la alternativa B sobre el baseline `develop @ a2af5d9`.

Sustituye **sólo** la consecuencia de ADR-062 que permite que el borrado de
categoría/campeonato/temporada elimine en cascada la evidencia de retirada.
Se identifica en su apartado «Consecuencias», en el párrafo que comienza
«Los borrados de categoría, campeonato y temporada conservan su política en
cascada». Ese párrafo histórico se conserva íntegro.
No reescribe su historia ni sustituye sus demás reglas deportivas, de retirada,
resultados genuinos, rankings, composición de parejas o ausencia de tanteos
artificiales. Tampoco aprueba cambios concretos de las FK de retirada existentes.

Contexto:

- `OfficialResultProtectedDeletionService` protege oficiales vigentes e
  históricos, incluidos reabiertos, pero no bloquea por partidos jugados ni
  retiradas sin oficial. Las cascadas actuales pueden destruir esa historia.
- G0.1 protege bajas de participantes; no cubre el borrado de sus contenedores.
- Genesis acredita una frontera de procedencia, no una competición realizada.
  Un manifest append-only conserva un acto de generación o adopción incluso
  cuando el calendario no ha llegado a jugarse. Una revisión conserva historia
  que puede haber desaparecido del estado vivo del partido.

Decisión:

- Las categorías vacías, incluidas las que sólo contienen genesis, siguen
  siendo eliminables por el flujo ordinario. Genesis por sí sola no bloquea.
- Desde el primer manifest append-only de calendario, generado o adoptado,
  se prohíbe el borrado ordinario de la categoría, aunque no haya partidos jugados.
  Conservar una adopción no aprueba su admisibilidad para oficializar (E1).
- La historia deportiva real protege también categorías legacy sin manifests:
  resultados validados, reportes relevantes, retiradas y su evidencia, revisiones,
  oficiales y demás evidencia histórica de competición, incluidas reprogramaciones
  y autoría de resultados. Ausencia de procedencia no equivale a ausencia de historia.
- Campeonato y temporada se borran sólo si ninguna categoría descendiente está
  protegida. El rechazo debe ser atómico: sin bajas parciales ni limpieza de media.
- La regeneración legítima de calendarios conserva sus reglas de seguridad y
  toda la procedencia histórica. Corregir o sustituir estructura permitida no
  permite borrar manifests, revisiones ni evidencia para superar un guard.
- Si una operación de Copa elimina o reemplaza un partido que tiene evidencia
  append-only de revisiones de resultado, se rechaza esa operación. Estar hoy
  `scheduled` no lo hace reemplazable si conserva revisiones históricas.
  No se bloquean operaciones que afectan sólo a fixtures ajenos; se preserva
  la generación legítima de finales que retiene las semifinales existentes.
  Esta preservación de fixtures con historia deriva de E6, sin aprobar la
  decisión más amplia E3. No decide elegibilidad de retirados, seeding ni B4.
- La atribución histórica de actores conocidos debe sobrevivir como evidencia
  adecuada, sin hacer innecesariamente indelebles las cuentas administrativas.
  El formato histórico y cualquier vínculo vivo se revisan en cada DDL; un
  `SET NULL` sin otra evidencia de autoría no cumple esta regla. No se inventa actor
  para legacy ni se aprueba una acción nueva de anonimización.
- El borrado ordinario de historia protegida queda prohibido. Purgas auditadas
  excepcionales o anulación administrativa de la competición quedan fuera de
  alcance y **NO AUTORIZADAS**; no se incorpora force-delete ni bypass.

Consecuencias y límites:

- E6 es normativa desde esta aprobación, pero el código de `a2af5d9` mantiene
  el comportamiento anterior hasta una implementación autorizada y verificada.
  Existe una brecha temporal entre aprobación normativa e implementación en
  código desplegado: aprobar o commitear este registro no la cierra. Ningún
  despliegue de producción se describirá como conforme con E6 hasta implementar
  y verificar toda la protección exigida por la evidencia que realmente escribe.
  El test que espera borrar una categoría con retirada deberá cambiar en ese
  bloque; hoy no se modifica ni se presenta como conforme con E6.
- Los guards futuros deben cubrir Blade y API mediante servicio común, todas
  las categorías descendientes, lecturas actuales bajo locks y referencias
  legacy incoherentes que amplíen una cascada; rechazo controlado `409`/flash,
  conservando la precedencia de los guards oficiales y sin efectos parciales.
- La integridad DB debe impedir que borrar los padres de la nueva evidencia
  protegida la destruya por una cascada alternativa, preservando a la vez el
  borrado con sólo genesis. Se mantienen las garantías oficiales de ADR-048/049,
  también para `reopened`. FK y guards se complementan: una FK no protege por
  sí sola del DELETE directo de la evidencia hija ni de SQL privilegiado.
- No se fijan acciones FK definitivas: el DDL propuesto y todas sus rutas de
  borrado requieren revisión independiente y verificación real en MariaDB 11.4
  antes de cerrar las definiciones. La preferencia aditiva no autoriza ALTER de
  tablas existentes ni sustituye guards para historia legacy sin procedencia.
- E1–E5 permanecen pendientes. Se preservan v1 byte por byte, el guard B2.a y
  todos los gates de activación. Aprobar E6 no autoriza c2, c2b, c3, c5 ni despliegues.
- Antes de implementar los guards, su diseño debe cerrar la clasificación
  operacional exacta de categorías con entradas aprobadas o inscripciones
  `category_registrations` pero sin calendario, fixtures legacy sólo programados
  sin manifests, y el catálogo de evidencia histórica protegida. Registrar un
  participante no equivale a historia jugada; ausencia de manifest no demuestra
  que nunca hubo historia. No se concede un permiso automático de borrado para
  esos casos pendientes. Genesis sola sigue sin impedir el borrado aprobado.
- Responsabilidades de implementación, sin cambiar la numeración c1–c6:
  B2.c2 sólo crea el esquema de procedencia vacío, sin guards operacionales ni
  writers. B2.c2b **implementa** los guards administrativos E6 de historia legacy
  y revisiones, además del writer de revisiones y protección de regeneración;
  los guards básicos de historia legacy **no dependen de aprobar E3**. B2.c3
  amplía protección y pruebas de concurrencia para manifests/observaciones
  cuando sus writers pasan a ser operacionales. B2.c5 integra la evidencia
  oficial v2 en la protección histórica existente. Todos los puntos de borrado
  operacional, incluidos categoría/campeonato/temporada en Blade y API, deben
  cumplir E6 y rechazar atómicamente ancestros con algún descendiente protegido.
- El siguiente paso es **revisión independiente del DDL propuesto y del plan de
  implementación/validación/recuperación**, sin ejecución. C2 sólo reservará las
  tres tablas de procedencia vacías; c2b implementará revisiones y guards básicos
  antes de activar c3, con autorización propia. Remotos conservan ADR-041.

Contrato y aceptación detallados:
[dominio](01-domain.md#borrado-de-categoría-ancestros-y-calendarios-e6),
[arquitectura de procedencia](36-league-provenance-and-official-evidence.md#e6-approved--contrato-normativo-de-borrado),
[pruebas](05-testing.md#e6--expectativas-de-borrado-aprobadas-implementación-pendiente).

## G0.3-B2.c2b — D1/D2: precondición administrativa y autoría en calendario

Estado: **APPROVED**, por instrucción expresa del usuario el 2026-11-15.
Esta aprobación no acredita implementación ni verificación de la etapa 2.

**D1 — `write_precondition` administrativa obligatoria.** La edición
administrativa de partidos, la validación de resultados y la resolución de
conflictos requieren una precondición versionada generada en servidor. Los
valores mostrados y el token deben proceder de una misma instantánea coherente
de sólo lectura. La mutación compara el token con el estado actual bajo locks.
La precondición incorpora estado deportivo, reportes, cabeza de revisiones,
calendario, solicitudes de reprogramación y evidencia de retirada. Se utilizará
el formato aprobado `gmrs1`; React sólo transporta el token, nunca lo calcula.
Ausencia o formato incorrecto producen un error de validación controlado 422;
un token válido pero obsoleto produce HTTP 409 o redirección Blade con flash de
error. Deben actualizarse conjuntamente formularios Blade, API administrativa
y consumidores React. Los reportes legítimos concurrentes de participantes no
requieren esta precondición. No se añade una columna genérica de versión del
partido.

**D2 — Preservación de autoría en edición pura de calendario.** Si la operación
administrativa sólo cambia fecha programada o sede/pista, conserva
`submitted_by` y `validated_by` y no genera revisión de resultado deportivo.
La validación explícita, la corrección y los cambios de atribución son
operaciones distintas y se registran cuando modifican realmente el estado
relevante. Una edición pura de calendario no se convierte implícitamente en una
validación ni reasigna el resultado al administrador que cambia la fecha.

Autorización de implementación: exclusivamente etapa 2 en desarrollo local y
pruebas aisladas, desde `develop @ 25eaa15`, sin operaciones Git de escritura,
despliegues ni migraciones remotas. Los guards de borrado de contenedores E6 y
P1/P2 permanecen **PENDING**; c3, preview v3 y E1–E5 quedan fuera de esta
autorización. Se conservan el digest histórico de retirada v2, la fuente
oficial `league-source-v1` y las reglas deportivas y de ranking vigentes.

## G0.3-E6 — P1/P2 aprobadas y condiciones de diseño E6-A

Estado: **P1 APPROVED / P2 APPROVED** por instrucción expresa del usuario,
aprobación previa del 2026-11-16 ratificada en la revisión documental del
2026-11-21. Registro canónico de decisiones ya aprobadas; **el diseño de implementación E6
sigue PROPOSED / NOT IMPLEMENTED**. No autoriza PHP, guards, migraciones ni activación.

**P1.** Una categoría preparatoria con inscripciones, equipos o entradas puede
eliminarse físicamente cuando no exista historia competitiva ni otra evidencia
protegida que la operación destruiría.

**P2 revisada.** La mera existencia de fixtures generados no prohíbe borrar una
categoría o borrar/reemplazar su calendario sin uso y sin evidencia protegida.
Incluye errores de configuración, pocos participantes, fusión y reestructuración
legítima. Sustituye la propuesta restrictiva de vetar todo calendario no acreditado.

Esto no permite destruir reportes, oficiales, retiradas, observaciones,
manifests ni revisiones, tampoco las de **sólo estado**. Scheduled →
postponed/cancelled → scheduled registra historia administrativa duradera en Stage 2,
aunque jamás haya tanteos; las FK RESTRICT y el carácter append-only impiden
borrar físicamente esos partidos y categorías. Una edición sólo de fecha/pista
por el administrador conserva D2 y no genera por sí misma una revisión; debe
comprobarse que no haya otra evidencia previa. La reprogramación confirmada por
participantes conserva filas validated y constituye evidencia protegida.

**ADR-063 se conserva íntegra:** manifest protege categoría/ancestros aun sin
resultados; genesis aislada no. Este registro cierra P1/P2 para los supuestos
preparatorios sin evidencia y actualiza las menciones históricas de P1/P2
PENDING en los documentos anteriores. No supersede las protecciones de ADR-063,
no autoriza anulación/purga y no relaja G0.1 ni aprueba E1–E5.

**HARD PREREQUISITE antes de activar writers de manifests c3:** DM-2 debe contar
con decisión explícita, diseño revisado y un lifecycle no destructivo autorizado,
implementado y verificado. Un primer manifest no debe activarse operacionalmente
sin una salida preservadora para categorías sin actividad. El contenido final
de DM-2 sigue **PENDING**; este gate no aprueba archivo, cancelación ni una adenda
a ADR-063. Un diseño, un is_public=false o un status existente no satisfacen el
gate por sí solos.

Permanecen **PENDING, sin aprobación implícita**: DE-1 (postponed/cancelled legacy
sin evidencia adicional), DR-1 (solicitudes de reprogramación submitted), DE-2
(protección por pago y valores desconocidos), DM-3 (operación explícita de borrado
puro de Liga) y DM-2 (lifecycle final). Sus alternativas y recomendaciones no
son reglas nuevas aprobadas de denegación. E6-B puede avanzar independientemente
con el evaluador interno **ALLOW_CORE / DENY_PROTECTED / DEFER_PRODUCT** bajo su
autorización propia; no decide la respuesta operacional a DEFER_PRODUCT, que
no es una respuesta HTTP ni un permiso de borrado.

**E6-A N-1 — OPCIÓN A APPROVED por aprobación expresa del usuario**, registrada
en esta actualización documental del 2026-11-21. Sustituye el estado anterior
PENDING USER APPROVAL únicamente para la contención operacional temporal.
En E6-C1 D01–D06, si el evaluador devuelve DEFER_PRODUCT por DE-1 (legacy
postponed/cancelled sin otra evidencia protegida), DR-1 (reprogramación submitted)
o DE-2 (información de pago cuya política de borrado sigue sin finalizar,
incluidos valores no reconocidos), **rechazar provisionalmente sin borrar ni
modificar registros**. Ninguna evidencia histórica puede descartarse mientras
la política correspondiente siga pendiente.

Contrato aprobado: **HTTP 409 en la respuesta administrativa JSON pertinente**
y **conflicto/error visible en Blade**, conforme a la negociación existente,
sin cambio global de formato API. Mensaje estable y no revelador:
«Los datos existentes requieren revisión administrativa antes de eliminar este
elemento». Es contención temporal, **no clasificación permanente como historia
protegida** ni aprobación de las políticas finales DE-1/DR-1/DE-2 o de DM-2/DM-3.

**Decisión de producto N-1 APPROVED; implementación y pruebas PENDING.** E6-B
mantiene DEFER_PRODUCT interno, sin conexión a HTTP/controladores. E6-C1 debe
implementar y verificar el contrato aprobado (T51) antes de activarse; no basta
la aprobación documental. Esta aprobación no autoriza implementación E6-C1,
despliegue ni operaciones remotas. P1/P2 conservan su aprobación.

Diseño y correspondencia de auditoría: [documento 39](39-competitive-history-deletion-guards.md).

## G0.3 — Continuidad de Liga v2: DP-1, DM-2 y E1–E5

Estado: **APPROVED como decisiones de producto** por instrucción expresa del
usuario el 2026-12-14. Este registro no acredita diseño técnico cerrado,
implementación, validación ni aceptación. Cada bloque conserva su propia
autorización de implementación y su evidencia. Sustituye las menciones
anteriores de E1–E5 como PENDING y el estado PENDING de la dirección de DM-2.

| Nivel | Alcance de este registro |
| --- | --- |
| Aprobación de producto | DP-1 evolutivo, dirección DM-2, E1–E5, mínimo de Liga v2 y futura simplificación de reportes. |
| Diseño técnico | DM-2 mínimo propuesto en el [documento 40](40-category-administrative-archive.md). c3–c6 y B3 conservan su contrato en el [documento 36](36-league-provenance-and-official-evidence.md). |
| Implementación | Ninguna nueva. D01–D10 conservan su estado local en el [documento 39](39-competitive-history-deletion-guards.md#estado-por-operación). |
| Aceptación | Pendiente en aquella fecha. E6 integrada está **VALIDATED** desde [G0.5f](#g05f--cierre-en-producción). |

**DP-1 — relevo controlado.** `GenerateLeagueScheduleService` evoluciona hacia
la generación instrumentada de c3; no se crea un generador paralelo. El gate
temporal DP-1 se mantiene hasta que ese recorrido acredite y confirme
calendario, genesis y manifests en la misma unidad transaccional. Los writers
de genesis no se activan por separado de ese relevo, porque DP-1 dejaría a D07
sin poder generar Liga. Se conservan las reglas deportivas, la asignación de
pistas y las garantías E6.

**DM-2 — archivo administrativo preservador.** Dirección aprobada: archivo no
destructivo y reversible que conserva categoría, participantes, resultados,
manifests, retiradas y demás evidencia protegida. Distingue trabajo
administrativo activo de consulta histórica, con permisos, actor, motivo y
trazabilidad. No equivale a oficializar, retirar jugadores, anular resultados
ni ocultar mediante `is_public`. Las operaciones permitidas, la reactivación y
el tratamiento de reservas de pistas se concretan en su contrato detallado.
**Gate H-1 vigente:** no activar manifests hasta implementar y verificar DM-2.
ADR-063 no cambia y la anulación sigue NO AUTORIZADA.

La aprobación posterior de D1–D3 se registra en
[DM-2 · Decisiones finales](#dm-2--decisiones-finales-de-archivo-administrativo).

**E1 — perímetro de Liga v2.** El único campeonato real finalizado se conserva
sin regularización retroactiva dentro del alcance ordinario de este
desarrollo. Los campeonatos futuros usarán procedencia instrumentada y
oficialización v2. No se desarrolla ahora un procedimiento de adopción legacy.
Antes del despliegue se confirma que Liga y Copa de ese campeonato están
efectivamente cerradas.

**E2 — evidencia legacy insuficiente.** No se reconstruyen cronologías por
inferencia ni se convierten automáticamente resultados asignados
anteriormente. Una retirada legacy sin evidencia suficiente no es admisible
para oficialización v2. Los resultados históricos del campeonato anterior no
se modifican.

**E3 — regeneración.** Se veta la regeneración destructiva cuando existan
revisiones o evidencia protegida de los fixtures afectados. Las correcciones
auditadas siguen disponibles. E6 se conserva aunque un partido vuelva a
`scheduled`.

**E4 — composición de la competición.** El punto de corte deportivo es el
primer resultado validado de la categoría. Un reset posterior del estado del
partido no elimina esa frontera.

- Antes de la frontera se permite incorporar y quitar participantes y generar
  o regenerar Liga si se respetan E3, E6, las restricciones oficiales y la
  integridad del calendario. Una modificación de participantes no debe dejar
  una cohorte y un calendario incoherentes utilizables como competición
  válida. El recorrido instrumentado resuelve esa dependencia sin destruir
  evidencia ni dejar bloqueos administrativos sin salida.
- Después de la frontera no se incorporan participantes por el procedimiento
  ordinario ni se eliminan destruyendo su historia. Se usa la retirada y se
  mantienen las correcciones auditadas.
- Los reportes y revisiones anteriores a la validación conservan sus
  protecciones independientes. Las reglas se aplican a la entrada individual y
  a la pareja de dobles como unidad.

**E5 — identidad histórica.** Se conserva la identidad histórica interna
minimizada, separada de su proyección pública. Los retirados pertenecen a la
evidencia histórica, pero no tienen posición en la clasificación oficial. Se
preservan las autorizaciones de identidad pública y el sistema de privacidad
de menores. La presentación concreta de retirados corresponde a G0.4.

**Oficialización de Liga v2.** Tras la activación aceptada de B3, las nuevas
oficializaciones ordinarias usan v2. Se conservan lectores, serializers y
verificaciones v1 para las versiones históricas, sin convertir ni reescribir
resultados oficiales existentes. v1 nunca es fallback de una fuente v2
ausente, incoherente o dañada. El mínimo deportivo de Liga v2 pasa de tres a
**dos participantes elegibles**, tanto en categorías constituidas por dos como
en las que terminan con dos tras retiradas. Con cero o un elegible no se
oficializa automáticamente. Los requisitos de Copa no cambian y se tratan en
B4.

**Simplificación futura de reportes de resultado.** Decisión de producto para
un bloque posterior al cierre de retiradas, sin implementación ni cambios de
writers o eventos de revisión ahora (**implementada después por [ADR-064](#adr-064--validación-directa-de-resultados-y-discrepancia-explícita-r1)**). El resultado introducido por un único
jugador autorizado de cualquiera de los lados, incluidos los miembros
autorizados de una pareja, podrá quedar validado sin confirmación del
contrario. Condiciones en el [roadmap](06-roadmap.md#simplificación-futura-de-reportes-de-resultado).
La validación de un partido es distinta de la oficialización versionada de
una Liga o Copa.

**Validación y despliegue.** Se distinguen cuatro niveles: PHPUnit y
concurrencia sobre MariaDB desechable con datos sintéticos; aceptación local
sobre copia anonimizada de producción y escenarios sintéticos; aceptación de
staging sobre datos sintéticos persistentes, según la
[revisión de G0.5d](#g05d--procedimiento-remoto-y-datos-de-staging); despliegue
controlado de producción. Reglas
en el [registro de pruebas](05-testing.md#niveles-de-validación-de-retiradas).

### G0.5d — Procedimiento remoto y datos de staging

Aprobada por el usuario el 2026-12-24.

- **Migración explícita y supervisada.** Las diez migraciones se aplican con
  `withdrawals:migrate` desde la consola del backend, nunca al arrancar. No hay
  servicio migrador, anonimizador ni barrera de arranque.
- **Admisión mínima.** Las dos guardas admiten el destino exacto solo mientras
  ese proceso ejecuta la operación. Ninguna variable de entorno la abre.
- **Sin recuperación automática.** Una migración pendiente puede haber ejecutado
  DDL. `--resume` solo continúa un tramo inicial con esquema exacto, sin objetos
  sin registrar y con una nueva confirmación. Lo ambiguo se detiene.
- **Evidencia fuera del contenedor.** Cada evento se copia a la terminal tras
  sincronizarse. No se añade un volumen.
- **Staging usa datos sintéticos persistentes**, con histórico oficial v1 previo.
  Sustituye a la copia anonimizada en el nivel 3. Los datos de producción siguen
  prohibidos en staging.

- **`PROCESS` temporal, sin cuenta migradora.** Se concede a la cuenta de Laravel
  durante la ventana y se revoca al terminar. Migrar con otra cuenta la haría
  propietaria de los triggers y obligaría a conservarla.
- **Ámbitos exactos.** Un permiso cuenta solo si nombra literalmente la base:
  `galotxas\_staging` vale; `galotxas_staging`, donde `_` es comodín, no.
- **Referencia histórica original.** `--resume` exige la huella guardada antes de
  la primera migración. Nunca se sustituye por otra tomada tras un fallo.
- **Código anterior, solo como contención.** Lee bien el esquema migrado vacío,
  pero no debe volver a escribir.

Una barrera permanente de arranque queda como posible mejora futura.

### G0.5e — Cierre de staging

Decisiones de Roberto del 2026-12-24 y del 2026-12-25.
[Registro](05-testing.md#g05e--migración-y-aceptación-en-staging).

- **Aceptación de nivel 3 en GO.** No se extrapola a producción: E6 integrada sigue
  **NOT_VALIDATED**.
- **Sin segundo ensayo de desconexión.** La continuidad del proceso tras un corte de
  la consola queda sin acreditar.
- **Dump de staging por Railway SSH**, sin publicar un proxy TCP.
- **UX-1 y UX-2, para un bloque posterior** ([alcance](06-roadmap.md#mejoras-de-administración-detectadas-en-staging)).

**Pendientes en esa fecha, sin aprobación implícita:** la autorización de G0.5f y la
restauración de una nueva copia real, resueltas en
[G0.5f](#g05f--cierre-en-producción); la consolidación del entorno local habitual; la retirada de las
copias temporales; y DE-1, DR-1, DE-2, DM-1 y DM-3, sin cambios.

### G0.5f — Cierre en producción

Decisiones de Roberto del 2026-12-25. [Registro](05-testing.md#g05f--despliegue-y-cierre-en-producción).

- **Producción aceptada, GO de nivel 4.** G0.5 queda cerrado.
- **E6 integrada VALIDATED** en el
  [alcance acreditado](05-testing.md#alcance-de-e6-validated): las pruebas destructivas
  son de los niveles 1 a 3 y producción se verificó en lectura.
- **Ranking de campeonato corregido hacia delante**, sin revertir migraciones ni
  aceptar la huella alterada.
- **Staging acreditado de nuevo** con `deploy:check` y `evidence`, sin repetir la
  aceptación manual completa.
- **Copia previa restaurada** en una instancia aislada y desechable. No amplía la
  excepción de G0.5c ni autoriza otros usos de datos reales.

**Pendientes, sin aprobación implícita:** DE-1, DR-1, DE-2, DM-1, DM-3 y el resto de
[pendientes tras G0.5f](06-roadmap.md#pendientes-tras-g05f).

### G0.5c — Excepción puntual a la anonimización

Aprobada por el usuario el 2026-12-23. La regla general de copias
anonimizadas sigue vigente sin cambios.

Se permite usar una copia sin anonimizar del snapshot de producción
`72ce0f84` exclusivamente para G0.5c, en un entorno local aislado y operado
por Roberto. La excepción:

- no se extiende a staging, producción, otros bloques ni otras copias;
- exige [neutralización operativa](13-docker-environment-isolation.md#neutralización)
  antes de habilitar cualquier acceso de aplicación;
- prohíbe compartir datos personales con agentes, logs externos, informes o
  capturas;
- excluye a los menores reales de los recorridos manuales de autorización;
- finaliza al cerrar G0.5c. La conservación o eliminación de la copia original
  se decide entonces y no se automatiza.

**Finalizada el 2026-12-24** con el [cierre de G0.5c](05-testing.md#g05c--cierre).
El usuario mantiene la copia original y el entorno, sin uso, hasta decidir su
conservación o eliminación.

Motivo: la identidad pública, las autorizaciones y el histórico dependen de
fechas de nacimiento, estados y nombres congelados. Transformarlos de forma
incoherente podría confundirse con un defecto de la aplicación.


## DM-2 — Decisiones finales de archivo administrativo

El usuario aprobó D1–D3 y autorizó su implementación local el 2026-12-15.
Este registro completa la decisión de producto sobre DM-2. Su aceptación
se apoya en [el contrato efectivo](40-category-administrative-archive.md)
y [la evidencia local](05-testing.md#dm-2--archivo-administrativo-de-categorías).

- **D1:** el archivo aplaza partidos futuros programados y sin disputar cuando
  las guardas permiten liberar su reserva. El conjunto se confirma atómicamente
  con el evento, la proyección y las revisiones. Un impedimento rechaza el
  conjunto. Reactivar preserva el aplazamiento y sus revisiones y no recobra
  reservas. E3 protege esos fixtures de la regeneración destructiva.
- **D2:** el archivo es independiente de visibilidad y estado editorial. Las
  categorías públicas siguen consultables como históricas, con indicación de archivo.
- **D3:** se admite archivo con resultados validados, también con Liga o Copa
  oficiales, cuando las restantes guardas lo permiten. Se conserva la condición
  oficial o no oficial de cada clasificación y toda su evidencia.
- E6 conserva los eventos incluso después de reactivar. D07 excluye las
  archivadas del alcance de reemplazo bajo el prefijo ancestral existente.
  DP-1 sigue vigente en todo el conjunto afectado.

Para el futuro sistema de validación unilateral se aprueba mantener una vía
de reclamación accesible a las personas participantes afectadas. Su plazo,
tramitación y efecto sobre el resultado se concretarán en ese bloque.


## G0.3-B4 — Copa con retiradas

Estado: **APPROVED como decisiones de producto** por el contrato B4 y por las
respuestas expresas del usuario del 2026-12-19. B4.1 está implementado y
validado localmente. B4.2 tiene implementación local. B4.3 sigue pendiente. El contrato técnico
vive en el [documento 41](41-cup-withdrawals.md).

- **Fuente.** Las nuevas generaciones de Copa parten de la versión oficial
  vigente de Liga con evidencia `league-source-v2` verificable y coherente con
  la categoría viva. El cuadro queda vinculado a esa versión. Con menos de
  cuatro elegibles disponibles no hay Copa, aunque la Liga se oficialice.
- **Selección.** Los cuatro primeros disponibles por orden oficial juegan 1
  contra 4 y 2 contra 3. No hay cuadros alternativos, finales directas ni plazas
  ficticias.
- **Renuncia previa al sorteo.** Solo afecta a la Copa y no reabre la Liga. La
  plaza pasa al siguiente disponible por orden oficial. Se admiten renuncias
  sucesivas. La renuncia es **persistente e irrevocable** en este bloque:
  pertenece a la Copa de la categoría, registra la versión de Liga observada y
  sobrevive a la reapertura y reoficialización de Liga.
- **Tras el sorteo.** Sin sustitutos, reordenaciones ni cambios retroactivos.
  Semifinal pendiente: el rival avanza por retirada y el retirado pierde el
  3.º/4.º. Final: el rival es campeón y el retirado subcampeón por retirada.
  Tercer puesto: el rival es 3.º y el retirado 4.º. Nunca se inventa marcador.
- **Reporte pendiente.** Un reporte `submitted` o `under_review` no es
  resultado genuino. La retirada queda **bloqueada hasta resolverlo**.
- **Retirada doble.** Se registra, sin ganador arbitrario ni desempate por la
  posición de Liga. Es un impedimento deportivo explícito. Cuando afecta solo al
  3.º/4.º, también **bloquea la oficialización**.
- **Cierre de fase por retirada.** Confirmado por el usuario durante B4.2.
  La primera retirada mantiene abierta la semifinal hasta generar y conservar
  el cuadro posterior. En final y tercer puesto la fase se cierra al
  oficializar la Copa. Hasta ese cierre, una segunda retirada registra el
  impedimento y conserva la resolución anterior.
- **3.º/4.º obligatorio.** La oficialización de Copa v2 exige el partido por el
  tercer puesto validado o resuelto por retirada. La evidencia siempre contiene
  las cuatro posiciones.
- **Reapertura de Liga.** Se rechaza la reapertura ordinaria mientras exista un
  cuadro de Copa vivo generado desde su clasificación oficial. Antes de B4 esta
  protección no existía, aunque el contrato B4 la suponía vigente.
- **Compatibilidad.** Los vectores congelados de Liga v1, Liga v2 y Copa v1 no
  cambian. No hay backfill ni reescritura de campeonatos históricos. La ruta
  Blade conserva la generación v1 hasta la activación completa de B4.3.
- **Arquitectura aprobada (B4.1-REVIEW, 2026-12-19).** Las resoluciones de Copa
  por retirada se persisten de forma independiente, sin debilitar ni
  reinterpretar las restricciones de `game_match_result_revisions`. La
  oficialización B4 usará una nueva evidencia `cup-source-v2` y conservará
  íntegro el contrato histórico de Copa v1.

## G0.4 — Resolución auditada de incidencias de Liga

Estado: **APPROVED** por el usuario el 2026-12-20 (opción A con precisiones).
Implementado y validado localmente en G0.4. El contrato técnico vive en el
[documento 42](42-league-incidents-and-withdrawal-administration.md).

- **Contrato.** Se mantiene `league-source-v2`. Cuando un partido tiene
  resoluciones, la evidencia las incorpora en la clave aditiva
  `incident_resolutions`. Los vectores anteriores conservan sus bytes y sus
  digests, y un vector nuevo fija los casos con incidencias resueltas. El
  clasificador y el verificador comprueban identidad, pertenencia, integridad,
  cobertura exacta y causalidad. Una resolución posterior nunca reinterpreta una
  versión oficial anterior, porque solo se admite sin Liga oficial vigente.
- **Irrevocabilidad de la incidencia, no del partido.**
  - Una solicitud cerrada no puede confirmarse, sobrescribirse ni
    reutilizarse.
  - Cerrar una solicitud no impide reportar un resultado genuino. Si la
    unicidad impide abrir otra solicitud, el horario se cambia por la vía
    administrativa ordinaria.
  - Los reportes cerrados tampoco pueden sobrescribirse ni reutilizarse. Un
    resultado genuino posterior va por la vía administrativa auditada.
  - Cerrar reportes no acredita que el partido no se disputara.
  - Una solicitud pendiente en un partido validado puede cerrarse sin alterar
    el resultado.
  - Los reportes `submitted` o `under_review` siguen las vías ordinarias.
- **Alcance.** Es un mecanismo general de Liga. No sustituye la resolución de
  conflictos ni convierte una incidencia en resultado. La vinculación a la
  evidencia afectada es exacta. La persistencia es independiente y append-only,
  con autoría, motivo, fecha, huella, ancla causal y copia de la evidencia
  original, que no se modifica ni se borra.
- **Procedencia legacy.** Se mantienen E1/E2. Blade no habilita
  `establishLegacyBoundary` ni la adopción legacy.
- **Presentación (aplicación del doc 01, sin decisión nueva).** El estado de
  retirada lo proyecta el backend y React lo muestra tal cual. Los partidos
  afectados se muestran sin tanteos y sin acciones. Los retirados siguen
  visibles con su identidad histórica. Nunca se publican el motivo, el actor ni
  la evidencia interna.

---

# ADR-064 — Validación directa de resultados y discrepancia explícita (R1)

Estado: Aceptada. Decisiones D1–D9 aprobadas por el usuario. Backend y API en R1; frontend en R2.

Fecha: 2026-12-26

Actualiza ADR-020 y ADR-021, que conservan su texto y su historia.

Contexto:
- Exigir la confirmación del rival dejaba resultados reales sin validar y fuera de los rankings.
- El diario de revisiones y la evidencia oficial ya registran autoría, estado anterior y posterior, y no admiten reescritura.

Qué cambia respecto de ADR-020:
- El primer resultado de un partido `scheduled` sin reportes queda `validated` al introducirlo un participante. Ya no se crean reportes pendientes.
- El desacuerdo pasa a ser una operación propia (`dispute-result`) sobre un resultado validado. Sigue llevando ambos reportes a `conflict` y el partido a `under_review`.
- Se mantienen el reporte único e inmutable por lado, la atomicidad y la resolución administrativa.

Qué cambia respecto de ADR-021:
- `confirm_result` solo aparece para reportes pendientes anteriores a R1. Poder discrepar no genera acción pendiente.

Decisión:
- **D1. Sin eventos ni migraciones nuevos.** `report_submitted` hacia `validated` acredita la validación directa; `reports_disagreed` desde `validated`, la discrepancia.
- **D2. Autoría real.** El participante figura en `submitted_by` y `validated_by`. No se simula al rival.
- **D3. Límite de la discrepancia.** Hasta la oficialización, una fase posterior de Copa, una retirada, el archivo o una intervención administrativa en el resultado. Sin plazo adicional. La fase posterior se comprueba también en Copas sin sorteo acreditado. La oficialización protege lo que cada versión ya protegía: en Copa v1 el tercer puesto queda fuera del resultado oficial y sigue admitiendo discrepancia; en v2 no.
- **D4. Sin aviso al rival** en este bloque.
- **D5. Los pendientes anteriores terminan por el flujo antiguo.** No hay validación masiva.
- **D6. Un `submitted` administrativo sin reportes** queda reservado a la organización, igual que los reportes de un partido devuelto a `scheduled`.
- **D7. Un único jugador puede cerrar la composición** (frontera E4), porque su resultado es genuino.
- **D8. Se puede introducir antes de la fecha prevista**, como hasta ahora.
- **D9. El autor no puede autocorregirse.**
- **Confirmación explícita en la API.** `confirmed: true` es obligatorio para validar directamente. Un cliente anterior recibe `422` y no escribe nada.
- **Una sola regla de elegibilidad** para la escritura y para `workflow` y `pending-actions`.
- **Procedencia acreditada por el diario.** Solo se discrepa si la última revisión es la validación directa del reporte rival. Sin ella no hay prueba y se rechaza. Los pendientes anteriores al diario sí pueden responderse, porque sus columnas bastan para acreditarlos.

Consecuencias:
- Un resultado erróneo puntúa en los rankings vivos hasta que se discrepa o se corrige.
- Validar un partido sigue sin oficializar una Liga o una Copa.
- **Rollback limitado.** Desde la primera validación directa persistida, el código anterior no reconoce la transición y rechaza la cadena. La recuperación conserva lectores compatibles y avanza; no se vuelve al código anterior ni se reescribe el diario.
- R2 debe ser compatible con el backend anterior durante la publicación coordinada. Entre la publicación de R1 y la de R2, el frontend anterior no puede introducir resultados: recibe el `422` de confirmación.

Presentación (R2):
- **La capacidad se lee del contrato.** La ausencia de `can_dispute` identifica al backend anterior. No hay versiones ni flags.
- **La confirmación precede solo al primer envío.** Discrepar y responder a un pendiente antiguo ya son acciones explícitas con su propio formulario.
- **Un tanteo escrito para una operación no se traslada a otra**, aunque la recarga cambie las acciones disponibles.
- **`<dialog>` nativo** para la ventana: aporta foco, Escape y fondo inerte sin dependencias.

---

# ADR-065 — Sistema de notificaciones interno, progresivo y separado por canales

Estado: Aceptada. Completada tras la auditoría 6.D.2. Avisos privados e interfaz implementados y validados en local en 6.D.3, y notificaciones generales en 6.D.4 ([ADR-066](#adr-066--fecha-de-primera-publicación-y-novedades-públicas-por-consulta)). Desplegada en producción el 2026-12-28.

Fecha: 2026-12-26, ampliada y rectificada el 2026-12-27 y el 2026-12-28

Contexto:
- Los participantes solo conocen los cambios que les afectan si entran a consultarlos. ADR-064 dejó sin aviso al rival (D4).
- El orden anterior de 6.D mezclaba correo, avisos de competición y newsletter en una sola secuencia.
- Producción funciona con cola síncrona, sin worker ni scheduler.

Decisión:
- Construir progresivamente notificaciones públicas y privadas, distinguiendo tres canales: interno, Web Push y correo.
- Priorizar el canal interno. Web Push es una ampliación futura y no se anticipa su infraestructura.
- Dejar el correo nuevo fuera del alcance inicial y conservar los usos operativos existentes.
- Mantener Laravel como fuente de verdad, sobre MariaDB, React y la API autenticada actual. Aprovechar Laravel Notifications y su canal de base de datos cuando resulten adecuados.
- Generar avisos solo por acontecimientos efectivos del dominio, sin duplicados y nunca desde operaciones fallidas o revertidas.
- Impedir que un fallo de entrega comprometa una operación deportiva.
- Separar la generación del acontecimiento de su distribución por canales.
- Apoyar los avisos públicos en las fuentes existentes, según su publicación efectiva, sin copiar contenido ni crear innecesariamente una fila por usuario.
- Restringir cada notificación privada a su destinatario y a los permisos vigentes del recurso.
- No reutilizar la autorización de identidad pública deportiva como autorización para notificar.
- Separar comunicaciones operativas y promocionales, con base jurídica propia.

Decisiones tras la auditoría 6.D.2 (2026-12-27):
- **Generación:** una llamada explícita posterior a la confirmación definitiva de la operación. Sin observers ni eventos de Eloquent, y nunca dentro de operaciones E6.
- **Garantía best effort:** el fallo del aviso queda aislado de la operación deportiva y se registra en el logging existente, sin información personal innecesaria. Se acepta expresamente perder un aviso si el proceso falla después del commit.
- **Sin duplicados:** un acontecimiento produce como máximo un aviso por destinatario, también ante reintentos y concurrencia.
- **Fuente de verdad:** el dominio y Mi Panel. Un aviso no infiere resultados ni clasificaciones, y leerlo no resuelve una acción pendiente.
- **Destinatarios:** personas afectadas con cuenta activa, sin avisar a nadie de sus propias acciones. Una retirada en Liga se comunica a los miembros de la categoría, incluido quien se retira cuando la registra la organización, con un único aviso y sin su motivo. Solo se excluye a quien ejecuta la operación. En categorías no públicas no se identifica a nadie ante los demás. Archivar una categoría no genera avisos.
- **Contenido:** tipo e identificadores mínimos. El texto se compone al presentar y el acceso al recurso se comprueba al leer.
- **Partidas no públicas:** un participante autorizado accede a la información que le corresponde, sin ampliar la API pública.
- **Web Push y recordatorios programados:** fuera del plan activo y sin fecha. El diseño admite canales posteriores sin anticipar su infraestructura.

Rectificación aprobada por Roberto (2026-12-27, 6.D.4-b):
- **Motivo:** «públicas» se había interpretado como dirigidas a cualquier visitante. La intención era distinguir lo que interesa a toda la comunidad registrada de lo que afecta a personas concretas.
- **Generales:** disponibles para todas las cuentas activas, sean o no jugadores. Sustituyen a las «públicas».
- **Personales:** dirigidas a usuarios concretos según el acontecimiento. Sustituyen a las «privadas» y no dependen de tener perfil de jugador.
- **Visitantes:** no tienen campana ni acceso a `GET /api/v1/updates`. Esto sustituye el acceso anónimo previsto en 6.D.2 e implementado en 6.D.4-a, que no llegó a desplegarse.
- **Sin cambios:** el contenido público de la web sigue accesible sin cuenta. Las generales siguen sin copias, filas por usuario, lectura, contador ni historial.

Modificación acotada aprobada por Roberto (2026-12-27, 6.D.4-c):
- **Motivo:** al validar 6.D.4-b publicó una noticia y nada en la campana lo indicaba. Había que abrir la sección para descubrirlo.
- **Decisión:** un indicador sin número, basado en una única referencia temporal por cuenta: la fecha de la novedad más reciente que se le ha mostrado.
- **Única excepción:** siguen sin existir lectura por novedad, filas por acontecimiento, contador e historial de las generales. Tampoco se guarda nada en el navegador.
- **Persistencia:** tabla auxiliar con una fila por cuenta. Se descartó una columna en `users` porque obliga a revisar un modelo protegido por las guardas de calendario y expone el dato al serializar la cuenta.
- **Empates:** la referencia incluye su segundo completo, la precisión de las cinco fuentes. ADR-066 no cambia.

Los textos anteriores a esta fecha conservan los términos «públicas» y «privadas».

Decisiones de Roberto previas a producción (2026-12-28, 6.D-G7):
- **Conservación:** seis meses para el historial personal, con limpieza manual mediante el comando existente. Sin scheduler ni borrado automático.
- **G2-N5:** aplazado como mejora futura e independiente de Mi Panel. No está corregido.
- **Despliegue:** [procedimiento simplificado](27-production-readiness-and-deployment-runbook.md#despliegue-de-notificaciones-en-producción), porque las migraciones son aditivas y no transforman el histórico deportivo.
- **Bases jurídicas:** relación deportiva para los avisos propios; interés legítimo, con su [ponderación](43-notifications-strategy.md#1210-privacidad), para las retiradas ajenas y las novedades generales.
- **Oposición:** atención individual, sin ajustes de notificaciones. Las solicitudes que hoy no se pueden cumplir constan como limitación que debe resolverse.
- **Menores:** no se amplían los datos del registro. La gestión de sus cuentas se revisará aparte.
- **Riesgo residual de lecturas entre pestañas:** aceptado técnicamente para esta versión. No está corregido y queda como deuda técnica.
- **Alcance de estas decisiones:** son criterios de proyecto. Roberto los ratificó en representación del Club, como responsable del tratamiento. No equivalen a una revisión jurídica profesional, que no se ha hecho.

Alternativas descartadas para el inicio:
- Redis, WebSockets o polling continuo: añaden infraestructura o carga sin una necesidad demostrada de tiempo real.
- Firebase, aplicaciones nativas o plataformas comerciales: introducen terceros antes de validar el canal.
- Guardar el aviso dentro de la transacción deportiva: un fallo del aviso revertiría la operación.
- Transactional outbox, broker, colas persistentes o recuperación automática: su coste no se justifica frente a la pérdida ocasional aceptada.
- Un motor genérico de reglas: anticipa una complejidad que los casos previstos no justifican.
- Empezar por el correo: exige resolver antes consentimiento, preferencias y entrega.
- Incluir los movimientos de ranking: su volumen puede generar ruido.

Consecuencias:
- 6.D se reordena y sus funciones de correo quedan aplazadas en el roadmap.
- La activación en producción exige validar antes la base jurídica, la retención, los avisos a menores y los textos legales.
- Retomar recordatorios exige decidir antes cómo se ejecutan las tareas programadas.
- Los avisos de reprogramación dependen de la evolución de 5.7-D.
- El alcance, la matriz de acontecimientos, el diseño técnico propuesto y las cuestiones pendientes viven en el [documento 43](43-notifications-strategy.md).

---

# ADR-066 — Fecha de primera publicación y novedades públicas por consulta

Estado: Aceptada. Aplicada en 6.D.4-a y desplegada en producción el 2026-12-28. La rectificación de ADR-065 reserva la consulta a cuentas activas y no altera esta decisión: las fuentes, su fecha y su visibilidad son las mismas.

Fecha: 2026-12-27

Desarrolla ADR-065 y complementa ADR-027, que no cambia.

Contexto:
- `is_public` no guardaba cuándo se publicó un campeonato o una categoría (H6).
- `created_at` precede a la publicación y `updated_at` cambia con cualquier edición.
- La visibilidad efectiva depende de los padres, y ocultarlos no modifica a los descendientes.
- `Championship.php` y `Category.php` están en la huella que protege la generación de calendarios.

Decisión:
- Añadir `published_at`, nullable, a `championships` y `categories`. Se asigna una sola vez, en el paso de privado a público, en los Services de escritura y con la fila bloqueada.
- Interpretarla como primera publicación. Como un hijo solo puede declararse público bajo una rama pública, coincide con su primera visibilidad efectiva.
- Conservarla al ocultar y republicar, propia o por herencia. Republicar no es novedad, igual que en Noticias.
- Dejar en `NULL` los registros existentes. No se inventan fechas y el despliegue no genera novedades.
- Obtener las novedades por consulta de lo que es público en cada momento, sin persistirlas.

Alternativas descartadas:
- `created_at` o `updated_at`: no representan la publicación.
- Observers o eventos de Eloquent: incompatibles con las guardas de calendario y excluidos por ADR-065.
- Tabla de eventos de publicación: exigiría invalidar cada fila cuando su origen se oculta.
- Fecha en temporadas, o fecha efectiva como la más reciente de la rama: ocultar y restaurar una temporada anunciaría de nuevo todo su contenido.
- Renovar la fecha en cada publicación: ocultar un instante para corregir algo la anunciaría otra vez.
- Propagar escrituras a los descendientes: contradice ADR-027.

Consecuencias:
- Una entidad anterior a la migración que se oculte y vuelva a publicarse recibe entonces su fecha, porque la original no se conoce.
- Una entidad anterior cuya primera visibilidad llegue solo al publicar su padre no se anuncia.
- Toda vía nueva que cambie `is_public` debe pasar por `CompetitionPublication`.
- Revertir la migración pierde las fechas registradas. No afecta a la visibilidad.

Precisión, 2026-12-28 (6.D-G3), por el hallazgo G2-N2 de la
[auditoría 6.D-G2](05-testing.md#6d-g2--auditoría-global-independiente):
- «Un hijo solo puede declararse público bajo una rama pública» se comprobaba al validar la petición, no al guardar. Ocultar el padre entre ambos momentos dejaba una fecha anterior a la primera visibilidad.
- La rama se vuelve a comprobar en la transacción que publica, bloqueando temporada, campeonato y categoría en ese orden. Toda vía nueva que publique debe respetarlo.
- Editar algo que ya era público bajo una rama oculta no cambia su fecha ni su visibilidad.

## ADR-067 — Peticiones ligadas a su sesión y sin reintentos automáticos

Fecha: 2026-12-27

Sustituye la política de `419` del corte del navegador a la sesión SPA (5.7-J J3).

Contexto:
- Un `401` tardío de una sesión anterior cerraba la vigente.
- Tras un `419`, el cliente renovaba el token y repetía la escritura con las cookies del momento, que podían ser de otra cuenta.
- El aviso entre pestañas no es instantáneo ni infalible.
- El identificador de la cuenta no distingue A → B → A.

Decisión:
- Ligar cada petición a la sesión de la pestaña en que se originó, con un objeto en memoria.
- Descartar los efectos sobre la autenticación de las respuestas de sesiones anteriores.
- No repetir automáticamente ninguna escritura. El `419` garantiza que no se ejecutó, y la persona usuaria la repite viendo la cuenta real.
- Tratar el `419` como una duda, no como el final de la sesión: lo resuelve `/me`.
- Adoptar un token solo si `/me`, preguntado después de obtenerlo, responde por la cuenta mostrada.
- Que las demás pestañas comprueben su sesión en lugar de darla por cerrada.

El backend no cambia. La garantía se apoya en que el token CSRF pertenece a una única sesión y se renueva al entrar y salir.

Alternativas descartadas:
- Repetir si coincide el identificador de la cuenta: no distingue sesiones sucesivas y exige más estado.
- Devolver la identidad en `/auth/csrf`, o enviar en cada petición la cuenta esperada: cambia el contrato sin ser necesario.
- Cancelar las peticiones pendientes: no revierte lo que el servidor ya ha recibido.

Consecuencias:
- En un caso poco frecuente, normalmente otra pestaña que ha vuelto a entrar, hay que repetir la acción. El formulario se conserva si la cuenta es la misma.
- Al restaurar una sesión se hace una petición `/me` más. Los visitantes no hacen ninguna adicional.
- Toda operación nueva que encadene peticiones debe usar `captureSession()`.

Ampliación, 2026-12-28 (AUTH-2), por el hallazgo bloqueante G2-B1 de la
[auditoría 6.D-G2](05-testing.md#6d-g2--auditoría-global-independiente):
- Contexto: login y registro guardaban como token común el de las cookies vigentes, sin confirmar la cuenta. Con las cookies ya de B, un registro rechazado dejaba a la pestaña de A con el token de B, y su siguiente escritura se ejecutaba como B.
- Precisión: el `419` solo garantiza el aislamiento si el token enviado es de la cuenta mostrada. No toda escritura hecha con las cookies de otra cuenta se rechaza por sí misma.
- Decisión: el token que prepara un login o un registro pertenece a esa petición y no se guarda. El token común solo cambia al empezar o terminar una sesión, o cuando `/me` confirma la cuenta.
- Decisión: el rechazo de un login o de un registro no afecta a la sesión mostrada, y su respuesta obsoleta no se impone: decide `/me`.
- Alternativa descartada: impedir el acceso a `/register` con una cuenta abierta. Es navegación y no aísla el cliente HTTP.
- Consecuencia: toda petición nueva que obtenga un token de `/auth/csrf` debe usarlo solo para sí o confirmar antes la cuenta.
- Riesgo que se mantiene: las lecturas hechas antes de que llegue el aviso entre pestañas.

---

# ADR-068 — Noticias por bloques y Open Graph en el HTML inicial

Estado: Aceptada por Roberto y ChatGPT el 2026-12-28, con las puntualizaciones de cierre de N0 incorporadas. Persistencia, imágenes y editor (N1), API y React (N2), y Open Graph y vistas previas (N3), implementados. Auditoría global (N4.2) cerrada, con sus cuatro hallazgos corregidos, confirmados por revisión independiente y la regresión final superada. Desplegada en producción el 2026-12-30 con `52857f3` y aceptada por Roberto en staging y producción. Sin evidencia específica del middleware en Vercel, S3 real, WhatsApp ni Facebook ([límites](05-testing.md#n43-y-n44--despliegue-aceptación-y-cierre)).

Fecha: 2026-12-28

Amplía ADR-044. ADR-039 mantiene la indexación fail-closed.

Contexto:
- El cuerpo de texto plano no admite imágenes interiores, enlaces ni estructura.
- Los bloques del CMS guardan URLs de imágenes, sin procedencia, derechos ni ciclo de vida.
- El servidor limita cada petición a 12 MB, y PHP descarta los campos que superan `max_input_vars` (1000 por defecto).
- Los metadatos se escriben en el cliente. Un rastreador sin JavaScript no recibe ninguna etiqueta Open Graph.

Decisión sobre el contenido:
- Mantener `NewsArticle` y añadirle un formato explícito, `text` o `blocks`. El formato no cambia después de crear la noticia.
- Reservar los bloques a las noticias nuevas. Las existentes quedan en `text`, con su contenido, sus imágenes, su formulario y sus reglas actuales. No reciben conversión, proyección ni restricciones nuevas.
- Guardar los bloques en `news_blocks`, propia de Noticias, con tipo, orden y datos JSON. No compartir motor con el CMS ni modificarlo.
- Enviar el documento completo en un único campo JSON y sustituir sus bloques en la misma transacción que la noticia. Un cambio a medias nunca llega a ser público.
- Tratar los bloques como única fuente editorial de las noticias nuevas. En cada guardado, el servidor genera a partir de ellos una proyección en texto plano y la conserva en la columna `body` existente. No se puede editar, no se lee para reconstruir bloques y no supera 20.000 unidades UTF-16, que es lo que medía el frontend anterior a N. Si los bloques no contienen texto, usa el resumen, que es obligatorio.
- En las noticias por bloques, rechazar un guardado hecho sobre una versión anterior. Sin esa comprobación, una pestaña antigua podría retirar imágenes en uso.
- Representar el texto enriquecido como párrafos con fragmentos de texto, negrita, cursiva y enlace. No se guarda ni se interpreta HTML: el servidor valida una lista cerrada, y Blade y React crean los elementos.
- Admitir solo enlaces `http(s)`, `mailto` y rutas internas. Rechazar `//`, barras invertidas, caracteres de control y puertos fuera de 1–65535.

Decisión sobre las imágenes interiores:
- Registrarlas en `news_article_images`, propiedad de una noticia, con dimensiones, texto alternativo, crédito, procedencia y confirmación de derechos. Los bloques las citan por identificador.
- Subirlas de una en una a una noticia ya creada, en borrador o publicada, con el perfil `content` y `ResponsiveMediaLifecycle`.
- Permitir añadirlas, sustituirlas y retirarlas en una noticia publicada, sin pasarla a borrador. El público sigue viendo la versión guardada hasta que se confirma la nueva.
- Servir al público solo las que cite el contenido guardado de una noticia efectivamente publicada. Las pendientes responden `404` y solo se ven en la administración.
- Al guardar, retirar las que el documento ya no use y borrar sus objetos tras el commit. Una subida abandonada se limpia en el siguiente guardado o al eliminar la noticia, sin tarea programada.
- Exigir para publicar texto alternativo, procedencia y derechos confirmados en cada imagen usada.
- Dejarlas fuera del backfill, que está cerrado: nacen con sus variantes. Toda herramienta futura que busque objetos huérfanos debe consultar esta tabla.

Decisión sobre la API y las novedades:
- Añadir `content_format` y `blocks` solo al detalle. `body` sigue siendo una cadena no vacía en ambos formatos: en las noticias por bloques contiene la proyección. Home y el listado no cambian.
- No tocar las novedades generales: se consultan a partir de `published_at`, que no cambia al editar una noticia ya publicada.
- Leer publicación, bloques e imágenes en una transacción `REPEATABLE READ, READ ONLY` propia, tanto en el detalle como en las imágenes interiores (N4.2.1). No bloquea a quien edita y se cierra antes de acceder a storage. El aislamiento se pide de forma explícita, sin depender del valor del servidor.

Decisión sobre Open Graph:
- Incluir en `index.html` etiquetas generales, sin `og:url`: una URL fija atribuiría a la portada cualquier página compartida.
- Usar como imagen general la fotografía del hero de Home, y compartir en todas las páginas que no son noticias el título y la descripción generales del Club (decisión de Roberto, 2026-12-29). La variante es `frontend/public/media/social/club-galotxes.jpg`, recortada de `hero-desktop.webp`. **Toda sustitución de la fotografía hero debe actualizar su variante social en el mismo cambio.** Una prueba falla si cambia solo el hero.
- Completar el HTML de `/noticias/:slug` con un Routing Middleware de Vercel que consulta la API. Ante cualquier fallo o demora no interviene y se sirve la SPA habitual.
- Aplicarlo a todas las visitas directas, sin una lista de rastreadores que mantener.
- Servir desde Laravel una versión JPEG de la portada, de menos de 600 KB, con una URL que cambia al sustituirla. Se genera al pedirla, sin modificar la imagen ni los datos de ninguna noticia. Facebook documenta JPEG, PNG y GIF, y las variantes actuales son WebP o PNG.
- Emitir las etiquetas también con la indexación desactivada, sin retirar `noindex`, para poder probarlas en staging.

Alternativas descartadas:
- Guardar cada bloque por separado, como el CMS: publicaría estados intermedios.
- Una columna JSON en `news_articles`: es algo más pequeña, pero carga el contenido en cada listado y se aparta del patrón conocido.
- `body: null` en las noticias por bloques: rompería el contrato que exige el frontend actual.
- HTML saneado o Markdown: añaden una dependencia o una sintaxis y amplían la superficie de XSS.
- Reutilizar la portada original para redes: puede ser WebP o superar el tamaño admitido.
- SSR, prerender o cambio de framework: desproporcionados para una sola ruta.

Consecuencias:
- El editor necesita JavaScript. Las noticias tradicionales no.
- Cada carga directa de una noticia ejecuta el middleware y una consulta a la API, y espera como máximo dos segundos si la API no responde.
- El middleware usa `@vercel/functions`, la vía documentada por Vercel para continuar sin intervenir.
- Las versiones anteriores muestran las noticias por bloques como texto, sin imágenes, enlaces ni formato. Tampoco deben editarlas ni eliminarlas: cambiarían solo la proyección o dejarían imágenes sin limpiar. El [roadmap](06-roadmap.md#14-n--editor-de-noticias-por-bloques) fija el orden de despliegue y el límite de vuelta atrás.

# ADR-069 — Mantenimiento tecnológico: PHP 8.5 y plataforma de construcción

Estado: Aceptada por Roberto y ChatGPT a partir del análisis M1. M2.1, M2.2 y M3 están consolidados y la auditoría independiente M4.1 dio GO. El primer despliegue en staging mostró un cambio de redondeo, que corrige [ADR-070](#adr-070--redondeo-de-presentación-en-los-rankings-agregados). El segundo, `175651d`, superó la [aceptación funcional](05-testing.md#m43--aceptación-funcional-en-staging). Producción no ha cambiado.

Fecha: 2026-12-30

Contexto:
- PHP 8.2 deja de recibir correcciones de seguridad el 2026-12-31.
- `laravel/framework` 12.69.0 acumula 29 avisos, y actualizarlo exige reauditar las guardas de calendario.
- Las imágenes seguían etiquetas móviles (`php:8.2-fpm-alpine`, `composer:2`), y las dependencias de producción se instalaban con un PHP distinto del que las ejecuta.

Decisión:
- Separar los dos cambios: primero PHP y la construcción, sin tocar dependencias ni código, y después Laravel. Así, un fallo se puede atribuir a uno de ellos.
- Usar PHP 8.5.14 sobre Alpine 3.25 y Composer 2.11.4 en desarrollo, pruebas y producción, fijados por etiqueta y digest.
- Instalar y comprobar las dependencias de producción sobre la misma base que las ejecuta ([diseño](02-architecture.md#runtime-de-php-y-construcción-de-imágenes)).
- Mantener el límite de 256 MB y desactivar JIT de forma explícita.
- Conservar en este checkpoint Laravel 12.69.0, Sanctum 4.3.1, PHPUnit 11.5.55, MariaDB 11.4, los 127 paquetes del lock y las huellas de calendario.

Alternativas descartadas:
- PHP 8.4.29 queda como contingencia. Cambiar a ella exige una decisión expresa.
- Actualizar PHP y Laravel a la vez: mezclaría sus incidencias.
- Ignorar o simular requisitos de plataforma en Composer: ocultaría incompatibilidades.

Consecuencias:
- Las versiones ya no avanzan solas al reconstruir. Los parches de seguridad de PHP, Alpine y Composer exigen cambiar a mano las referencias de los dos Dockerfiles.
- Los paquetes de Alpine que instala `apk` no están fijados y pueden variar entre construcciones.
- Desde PHP 8.4, Laravel abre las conexiones con `PDO::connect()` y recibe `Pdo\Mysql`, una subclase de `PDO`. `CompetitionPdoDriverTest` fija ese contrato en la raíz de E6.
- Los avisos de Laravel seguían abiertos hasta M2.2.

Decisión efectiva en M2.2:
- Actualizar solo `laravel/framework`, de 12.69.0 a 12.78.0. `composer.json` y los otros 126 paquetes no cambian. La 12.77.0 también corrige los 29 avisos, pero entre 12.73 y 12.77 un campo de texto puede ocultar un archivo homónimo a la validación.
- Conservar las huellas originales. Cambian los dos archivos protegidos previstos en M1, `HasAttributes` y `GuardsAttributes`, y la guarda rechaza las operaciones antes de abrir la transacción ([evidencias](05-testing.md#m22--laravel-12780)).
- Aceptar que el checkpoint no se puede desplegar. Sustituir cada huella exige revisar su archivo y corresponde a M3, junto con la revalidación de E6 y los archivos sin huella que también han cambiado.

Decisión efectiva en M3:
- Sustituir solo las huellas de `HasAttributes` y `GuardsAttributes`, tras revisar cada cambio y comprobar que cada huella antigua basta para impedir las operaciones ([revalidación](39-competitive-history-deletion-guards.md#m3--revalidación-sobre-laravel-12780)).
- Considerarlos compatibles porque Galotxas no usa los comportamientos que cambian y porque la regresión integral pasa sin modificar ninguna expectativa deportiva.
- No añadir huellas a los archivos sin proteger que también cambian. Se han revisado a mano, y ampliar el inventario sería otra decisión.
- Dejar como deuda el `500` de las altas y bajas cuando la guarda rechaza: no escribe, y corregirlo cambiaría el contrato de tres controladores.

# ADR-070 — Redondeo de presentación en los rankings agregados

Estado: Regla ratificada por Roberto el 2026-12-30. Consolidada en `49b509a` y comprobada en staging. Pendiente de producción.

Fecha: 2026-12-30

Contexto:
- Los puntos ponderados se suman en coma flotante. El valor exacto 1,725 se guarda como 1,72499999999999986….
- Hasta PHP 8.3, `round()` y `number_format()` corregían ese error antes de redondear. PHP 8.4 lo eliminó. Con PHP 8.5, 1,725 pasó a mostrarse como 1,72 y 0,77625, como 0,7762.
- PHP 8.5 no aplica otra regla coherente: el resultado de un empate depende de si el número cae por encima o por debajo en binario. El dominio no definía qué hacer con los empates.

Decisión:
- Redondear al valor más próximo y resolver los empates exactos hacia arriba. Solo se aplica a la presentación.
- Recuperar el valor exacto como un entero de unidades de 1/400 y redondear con aritmética entera. La escala no es una aproximación: puntos enteros × multiplicadores en centésimas × pesos en cuartos siempre dan un múltiplo de 1/400.
- Calcular la media desde el total exacto y el porcentaje desde los partidos ganados y jugados, sin redondeos intermedios.
- Reunirlo en `App\Services\Ranking\RankingDisplayRounding`, que usan los Resources y las vistas Blade.
- Conservar los servicios de cálculo, el orden, la precisión y los tipos de la API.

Alternativas descartadas:
- Aceptar los valores de PHP 8.5: son incorrectos y cambian datos publicados sin motivo deportivo.
- Sumar un epsilon: su tamaño sería arbitrario.
- Redondear antes a más decimales: vale para los puntos, pero falla en la media. Al dividir entre 107 partidos, 0,34498 acabaría en 0,35.
- Calcular todo con precisión fija: puede cambiar posiciones publicadas y es [otra decisión](06-roadmap.md#precisión-fija-en-puntuaciones-ponderadas).

Consecuencias:
- Los valores coinciden con los que mostraba PHP 8.2 en staging.
- Un multiplicador con más de dos decimales, o un peso que no sea múltiplo de 0,25, exige cambiar la escala. Una prueba falla si cambia alguno de los factores vigentes.
- Los campos que son múltiplos de 0,25 (`raw_points` y juegos) y `games_diff_per_match` conservan `round()`: no presentaban errores.
