# Roadmap — Galotxas

## Propósito

Este documento representa el estado y el orden oficial de evolución del proyecto. Es dinámico: no sustituye la documentación funcional ni conserva el detalle de cada implementación ya cerrada.

---

# Programa de arquitectura pública y contenidos

La arquitectura híbrida y la nueva organización pública se desarrollarán mediante bloques separados. Una decisión documental no pasa a “Completado” hasta que su implementación y validación existan.

## Fase 0 — Gobernanza documental completada

Este bloque formalizó fuentes de verdad, responsabilidades editoriales, arquitectura pública objetivo, reglas para agentes y criterios de seguridad, multimedia y testing. No creó rutas, componentes, endpoints, modelos, migraciones, pantallas Blade, compiladores ni nuevas colecciones en `knowledge/`.

## Bloques completados del programa

1. **Fase 1 — Auditoría del CMS, panel Blade, rutas y API:** capacidades, permisos, contenido, duplicados, consumidores y cobertura reales inventariados.
2. **Fase 2A — Endurecimiento editorial del CMS:** creación obligatoria en borrador, contenido mínimo publicable, publicación inmediata o programada, estado derivado, protección del último bloque, feedback y cobertura dirigidos.
3. **Fase 2B.1 — Integridad administrativa de Temporadas:** formularios Blade, enum casteado, fechas nullable, validación cronológica, persistencia explícita, permisos y regresión pública verificados.
4. **Fase 2B.2 — Integridad administrativa de Campeonatos:** contrato Blade completo para campos no multimedia, validación, persistencia explícita, conservación de `image_path`, permisos y regresión pública verificados.
5. **Fase 2B.3 — Integridad administrativa de Categorías:** contrato Blade completo para campos no multimedia, relación inmutable con campeonato, valores nullable y controlados, conservación de `image_path` y regresiones deportivas y públicas verificados.
6. **Fase 2B.4A — Visibilidad explícita de la competición:** `is_public` administrable en temporadas, campeonatos y categorías, backfill compatible, jerarquía sin cascada y contrato público temporalmente inalterado.
7. **Fase 2B.4B — Aplicación pública de visibilidad:** scopes locales y filtro jerárquico en listados, detalles, relaciones, partidos, rankings, standings, schedules e inicio de inscripciones, preservando administración y Mi Panel.
8. **Fase 2B.5 — Endurecimiento de la API administrativa:** CRUD de temporadas, campeonatos y categorías protegido por administrador activo, Form Requests, persistencia explícita, Resources propios, `is_public` jerárquico y campos no administrables aislados.
9. **Fase 3A — Contrato de navegación y rutas públicas:** router, enlaces, CMS, API, `knowledge/`, compatibilidad, accesibilidad, responsive y SEO auditados; cinco rutas canónicas y sus gates documentados sin cambiar React.
10. **Fase 3B — Navegación pública funcional:** configuración editorial única con Inicio y Competición, cuenta separada, estado activo de toda la rama deportiva, menú accesible y responsive, landing mínima `/competicion`, fallback 404 React y rutas existentes preservadas.
11. **Fase 3C — Sistema común de landings públicas:** contenedor, cabecera, acciones, secciones, destinos y metadatos básicos reutilizables, aplicados a `/competicion` y de forma acotada a 404 con semántica, teclado y responsive validados.
12. **Fase 4A — Landing dinámica de Competición:** una única carga de temporadas con sus campeonatos públicos desde la API, jerarquía accesible, enlaces de detalle, estados loading/error/retry/vacío y matriz responsive validados sin modificar backend.
13. **Fase 4B — Rankings y navegación contextual en Competición:** preview independiente de las primeras cinco filas del ranking histórico en orden backend, enlace al ranking completo y accesos de categoría a detalle, clasificación y calendario mediante las rutas existentes.
14. **Fase 4C — Cierre de la experiencia pública de Competición:** composición final, navegación contextual determinista, estados remotos recuperables, jerarquía y etiquetas coherentes, tablas accesibles y recorrido completo hasta partido y rankings sin ampliar backend.
15. **Fase 5A — Contrato y compilador de Knowledge:** auditoría de las colecciones reales, contrato de seis metadatos, validación de IDs, slugs, referencias y seguridad, compilador determinista y artefacto JSON versionado sin rutas públicas.
16. **Fase 5A.1 — Preparación del corpus publicable:** aprobación editorial de REG-001–REG-008, 40 documentos `Vigente`, un único H1 y jerarquía coherente por documento, y referencias vigentes restringidas a destinos vigentes.
17. **Fase 5B — Consumo público seguro de Knowledge:** proyección pública sin borradores ni Markdown, parser build-time limitado, renderer semántico, repositorio frontend, landing `/aprende-a-jugar`, Manual, documentos, referencias, Navbar y 404 validados.
18. **Fase 5C — Cierre de Aprende a jugar y el Manual:** contexto local, índice por headings compilados, navegación anterior/siguiente dentro de colección, deep links estables y carga diferida de toda la rama con regresión completa.
19. **Fase 6A — Auditoría y contrato de Escuela de Galotxas:** backend, frontend, CMS, `academy`, inscripciones deportivas y `knowledge/` auditados; fuentes, MVP, dominio provisional, privacidad y planes de implementación documentados sin publicar la sección.
20. **Fase 6A.1 — Cierre funcional de Escuela de Galotxas:** Escuela permanente, niveles, horarios semanales, ubicación escolar, inscripción pública sin cuenta obligatoria, ciclo de estados, centros y actividades definidos como contrato documental sin implementar código.
21. **Fase 6B.1 — Núcleo operativo de Escuela:** `SchoolProgram`, `SchoolLevel`, `SchoolLocation` y `SchoolSchedule`, integridad relacional, visibilidad efectiva, administración Blade, permisos y tests sobre MariaDB, sin API o frontend públicos.
22. **Fase 6B.2 — Inscripciones de Escuela:** `SchoolEnrollment`, enum y ciclo de estados, solicitud pública anónima con cuenta opcional, menores y adultos, administración Blade, privacidad, rate limiting y cobertura MariaDB, sin lectura pública o frontend.
23. **Fase 6B.3 — Centros y actividades educativas:** `EducationalCenter`, `EducationalActivity`, enum y transiciones definitivas, ubicación opcional, administración Blade, borrado conservador, permisos y cobertura MariaDB, sin API pública o frontend.
24. **Fase 6B.4 — Lectura pública de Escuela:** `GET /api/v1/school`, consulta centralizada, Resources cerrados, visibilidad efectiva, orden estable, privacidad y cobertura MariaDB, sin frontend público.
25. **Fase 6C — Experiencia pública de Escuela:** `/escuela` diferida, agregado público, niveles, horarios, ubicaciones, contacto, apertura, inscripción de menores y adultos, Navbar/Home, accesibilidad, responsive y E2E.
26. **Fase 6C.1 — Remediación del aislamiento Docker:** proyectos, archivos, redes y bases separados para desarrollo, backend test y E2E; guardas de cleanup, prueba de no destrucción y revalidación completa de 6C sin reconstruir la base local.
27. **Fase 7A — Auditoría de paridad y plan del MVP completo:** backend, Blade, API, React, CMS, autogestión, contenido y despliegue inventariados; definición observable, prioridades, decisiones humanas y plan 7B–7G documentados sin implementar funciones.
28. **Fase 7B — Decisiones y preparación editorial:** navegación final, grupos Aprende/Club, cuenta separada, rutas institucionales canónicas, compatibilidad, fuentes CMS, footer, plantillas, matriz legal, identidad pública pendiente y gates 7C–7G cerrados documentalmente sin implementar código ni contenido.
29. **Fase 7C.0 — Auditoría de preparación de Club:** Knowledge, CMS, API, React, `/nosotros`, rutas, recursos y datos aportados contrastados; readiness, preguntas y gates documentados sin implementar 7C ni cargar contenido.
30. **Fase 7C.1 — Preparación técnica de Club y contacto:** assets y `dist` auditados; capacidad CMS y carga manual documentadas; dominio, API, antispam, administración y notificación opcional de contacto implementados con flags desactivados; servicio React aislado validado, sin contenido CMS ni rutas Club.
31. **Fase 7C.2 — Fachadas públicas de Club:** carga editorial local realizada manualmente; cuatro rutas canónicas diferidas sobre slugs CMS cerrados; estados completos, metadatos y formulario condicionado; legado, Navbar y datos locales conservados; cobertura frontend/backend/E2E y documentación cerradas.
32. **Fase 7D.1 — Navegación, Home y footer estructural:** configuración única con Inicio/Competición, disclosures Aprende/Club y Cuenta separada; interacción desktop/móvil accesible; Home con destinos reales; footer global con identidad, rutas Club y redes confirmadas; legal y Contacto productivo aplazados.
33. **Fase 7D.2A — Consolidación legal, privacidad y cookies:** identidad jurídica/pública y datos institucionales confirmados correctamente separados de acreditaciones registrales y validaciones pendientes; estatutos históricos, matriz institucional, tratamientos, identidad deportiva, menores, imágenes, almacenamientos, cookies y terceros auditados; cinco borradores internos creados sin rutas, enlaces legales, CMS ni activación de Contacto.
34. **Fase 7D.2B — Endurecimiento técnico de privacidad:** identidad deportiva anónima proyectada mediante allowlists y criterio fail-closed; perfil retirado de `localStorage` y restaurado con `/me`; recursos automáticos de Google Fonts, Bunny Fonts y jsDelivr eliminados; contratos privados, CMS, imágenes, legal y Contacto conservados.
35. **Fase 7D.2C1 — Fuente y páginas legales versionadas:** fuente canónica `legal/`, metadatos y compilador fail-closed independientes de Knowledge, proyección build-time, tres rutas lazy y enlaces de footer; política de menores y conservación publicada, con Contacto, correo, consentimientos e imágenes todavía desactivados.
36. **Fase 7D.2C2A — Identidad pública verificable de menores:** aviso de formulario versionado, estados y modos explícitos, tokens hash de un solo uso, confirmación de representante, conformidad 14–17, revisión y revocación Blade, integración opcional con Escuela y proyección fail-closed en toda Competición; flags y correo productivo desactivados.
37. **Fase 7D.2C2B — Primera capa y operación de Contacto:** aviso versionado, consentimiento trazable, config fail-closed, persistencia como recepción, correo auxiliar configurable, reintento limitado, administración Blade, cierre, retención, holds, anonimización y purga de HMAC; producción y proveedor siguen desactivados.
38. **Fase 7D.3 — SEO, accesibilidad e indexación pública:** inventario y clasificación de rutas, canonical y aliases centralizados, indexación fail-closed, metadata/OG/JSON-LD prudentes, robots y sitemap deterministas, foco y anuncio SPA, reflow y 61 escenarios E2E validados; sin dominio, activación o despliegue.
39. **Fase 7E — Preparación operativa de Escuela:** apertura fail-closed centralizada, contenido de programa administrable, contacto operativo privado, aviso versionado, trazabilidad, retención, holds y anonimización; 421 tests backend, 484 frontend y 63 E2E validados con producción cerrada y sin inventar datos reales.
40. **Fase 7F.1 — Production readiness, entornos y runbooks:** dominio y API canónicos centralizados, staging/producción separados, preflights fail-closed, liveness mínima, bootstrap administrativo seguro, CORS/headers/proxy, artefactos Vercel/Railway y operación de DB, CMS, correo, DNS, backup, restore y rollback documentados; 431 tests backend, 493 frontend y 63 E2E validados sin desplegar ni activar servicios.
41. **Fase 7F.2A — Rankings y navegación de Competición en `develop`:** `/rankings` consolidado en Histórico, Temporada, Campeonato y Categoría sobre contratos API existentes; selectores jerárquicos seguros; Competición convertida en disclosure accesible con Vista general, Campeonatos y Rankings; 508 tests frontend y 63 E2E validados sin modificar backend, desplegar ni obtener aceptación humana de staging.
42. **Fase 7F.2B — Infraestructura multimedia persistente:** auditoría, ADR-043 aprobado, núcleo local implementado y validado, bucket staging creado, conectado y validado con persistencia tras redeploy; 7F.2B cerrada.
43. **Fase 7F.2C — Patrocinadores/colaboradores administrables:** modelo Sponsor, CRUD Blade, lifecycle privado, API efectiva, serving estable y franja React pre-footer implementados; staging validó el flujo principal y posteriormente todos los gates secundarios diferidos (temporalidad, redeploy, borrado y revisión móvil/accesible). 7F.2C completamente aceptada y cerrada en staging.
44. **Fase 7F.2D — Foto de perfil privada de Usuario:** referencia User.profile_photo_path endurecida, API propia, serving privado backend (200 OK) resolviendo CORS de S3 y UI accesible en Mi Panel implementados; está aceptada completamente en staging y cerrada.
45. **Fase 7F.2E — Noticias:** `NewsArticle` dedicado, administración Blade, publicación efectiva, lifecycle de portada, API paginada, listado/detalle React, Navbar, SEO article y E2E implementados; migración aplicada manualmente y flujo aceptado en staging. 7F.2E cerrada.
46. **Fase 7F.2F — Navegación CMS administrable:** placements dedicados con slot Club único, administración Blade, publicación efectiva desde `CmsPage`, API cerrada y composición React structural-first/fail-soft implementados; migración y flujo completo aceptados manualmente en staging. 7F.2F cerrada.
47. **Cierre del gap preproducción de Copa en `develop`:** fases y stages explícitos, resultados comunes a Liga/Copa caracterizados, validación administrativa coherente, generación segura de Final/3.º-4.º, contrato público con ganador validado del partido, cuadro React y E2E completo implementados, validados localmente y con aceptación humana completada en staging.
48. **Refinamiento público de Copa y rankings en `develop`:** vista dedicada `/categories/{id}/cup`, navegación contextual de cuatro destinos y Schedule reservado a Liga; categoría y Mi Panel excluyen Copa, mientras campeonato, temporada e histórico incluyen sus partidos validados sin bonus. Aceptación humana en staging completada.
49. **Fase 7G.0 — Auditoría y preparación del cierre final:** baseline, vigencia de evidencias, matriz staging/producción, flags, restricciones de proveedor, regresión 7F.2, Go/No-Go y gates 7G.1–7G.7 documentados sin ejecutar Copa, suites, staging, producción, migraciones, flags, tag o release. En aquel bloque, 7G quedó preparada, sin iniciar su gate irreversible y todavía abierta.
50. **Fase 7G.1A — Auditoría del P0 de correo/password-reset:** flujo Laravel/React, tokens, límites, tests, mailers, lock, runtime y preflight auditados; Resend por API HTTPS seleccionado y Postmark conservado como alternativa. La solución quedó lista para implementación/prueba, sin proveedor, dependencia, secret, DNS, entorno o envío modificado; el P0 permaneció abierto al cerrar aquel bloque.
51. **Fase 7G.1B — Integración de Resend/password-reset:** SDK oficial fijado, preflight Resend/`array` fail-closed, fallo de transporte no enumerable, token fallido invalidado y regresión backend completa. Validación extrema a extremo completada operativamente con éxito en staging; baseline restaurado a `array`. El P0 permaneció abierto entonces sólo por la configuración productiva.
52. **Fase 7G.1C — Auditoría de backup, restore y rollback:** capacidades actuales de Railway, arquitectura MariaDB/bucket/Git, estrategia de tres capas, gate predeploy, restore lógico aislado, RPO/RTO y rollback por superficie reconciliados documentalmente. No se ejecutaron operaciones; el P0 permaneció abierto en aquel bloque hasta el ensayo controlado posterior.
53. **Fase 7G.1D — Restore lógico aislado de staging:** drill documentado validando la extracción, compresión (gzip), checksum SHA-256 (no cifrado) y restauración limpia de MariaDB con RTO de 5m27s, cerrando el P0 de DB para staging sin usar features bloqueadas. Producción y Media quedaron entonces pendientes de sus gates propios.
54. **Fase 7G.3 — Preparación de backup y auditoría de configuración productiva:** Se preparó la automatización de backup con `galotxas-backup`. El subbloque de infraestructura productiva en Railway fue superado operativamente: la app OAuth `Galotxas Backup` pasó a 'En producción' con acceso restringido al repositorio `galotxes-backup-drivefile/production` usando exclusivamente `drive.file`. Se configuró el servicio `backup-production`, se le inyectaron las secret references operativas y el token, y se creó el usuario MariaDB `galotxas_backup` de mínimo privilegio. La operación se validó con la ejecución exitosa de su modo `check`, el primer backup productivo automático supervisado, validación de integridad SHA-256 de su restauración (con DB vacía pre-migraciones), programación en cron UTC y alertas activas en Railway. El P0 de control de source/autodeploy se cerró en ese gate con una política deliberadamente manual: `backend-production` quedó conectado a GitHub (`main`, root `/backend`) con autodeploy desactivado y `backup-production` source-less, validado mediante `railway up` manual. Esa fue la situación histórica de 7G.3; posteriormente se activó el autodeploy de `main` para `backend-production`. El antiguo repositorio permanece preservado. El gate 7G.3 cerró con excepción humana (rollback remoto NO ejecutado) y el hash exacto validado `0b78552612231a9bfd450e96bf258f66c3192586` para entrar a 7G.4. El P0 de ownership se cerró asumiendo un mantenedor único sin suplente y congelación de cambios ante indisponibilidad (bus factor 1 declarado). La infraestructura y configuración de Resend productivo quedó preparada y la prueba real de entrega extremo a extremo se superó en el smoke productivo 7G.6. El proyecto Vercel productivo quedó inerte al cierre de 7G.3 y fue desplegado después en 7G.5.
55. **Fase 7G.7 — Cierre final y publicación estable:** autorización humana concedida, tag anotado remoto `v0.1.0` verificado en `30a22844697e403d699926c2a5a0193f78a5bc71` y [GitHub Release `Galotxas MVP 0.1.0`](https://github.com/robertSpacecraft/Galotxas/releases/tag/v0.1.0) publicada. 7G.7 queda PASS/CERRADO; Fase 7G y el MVP quedan CERRADOS/PUBLICADOS. El hash `0b78552612231a9bfd450e96bf258f66c3192586` mantiene su significado histórico de 7G.3 y el rollback rehearsal remoto conserva la excepción humana NO EJECUTADA.

La Fase 2B queda completa con los subbloques 2B.1–2B.5. Las fases 3A–3C, 4A–4C, 5A–5C y 6A–6C.1 completan respectivamente las fases 3, 4, 5 y 6. Fases 7A, 7B, 7E y 7F.1, los bloques 7C.0–7C.2 y 7D.1–7D.3 están completados; 7C y 7D quedan cerradas.

**Fase 7F (Staging)** ha sido validada mediante *smoke test global y aceptación humana*: Vercel/Railway/MariaDB separados para staging, configuración de DNS/TLS, CMS verificado, API, Legal, Contacto (formulario/persistencia) y Escuela (inscripciones, permisos) validados. El envío **SMTP real desde Railway queda BLOQUEADO por el plan Railway Hobby**; 7G.1B integra Resend por API HTTPS y ha validado operativamente en staging la recuperación de contraseñas. En 7G.3 se configuró y validó la infraestructura productiva (dominio verificado, SPF/DKIM, API key separada en Railway). La prueba real controlada (smoke productivo 7G.6) para la recuperación de contraseña fue superada exitosamente. Las notificaciones reales de Contacto siguen pendientes; la entrega real para identidad de menores fue validada operativamente a través de MINOR-PUBLIC-IDENTITY-DIRECT-1 tras reconfigurar staging a Resend. El restore lógico de staging se completó exitosamente (PASS) durante 7G.1D (RTO 5m27s). 7G.1C corrige la premisa histórica comprobando operativamente que Railway restringe los backups nativos a Pro; la estrategia en capas externa está lista. El rollback rehearsal remoto no fue ejecutado y conserva la excepción humana aprobada, sin convertirse en PASS. El gate productivo, el probe de media y 7G.7 ya están cerrados. Se ha registrado una posible mejora de UX para `/aprende-a-jugar` (no bloqueante).

7F (Producción), Fase 7G y el MVP están cerrados. La release estable `v0.1.0`
está publicada y producción permanece operativa; las capacidades funcionales
cerradas por flag y las prioridades P1/P2 continúan como trabajo post-MVP.
Se incorpora la **Fase 7F.2** de refinamiento preproducción, re-evaluando capacidades como noticias, foto de usuario, multimedia persistente y rankings.

Antes de iniciar 7F.2A se ha cerrado su prerrequisito de dominio: el reparto base de rankings es `3-0` cuando quien pierde suma menos de 8 juegos y `2-1` cuando suma 8 o más, siempre con tres puntos totales. Los cuatro cálculos backend y Mi Panel consumen una única regla, con regresión de dobles y generación de copa. Esta corrección no inicia ni completa 7F.2A y no vuelve a sembrar copas ya generadas.

7F.2A está cerrada en staging (aceptación superada el 2026-08-15). 7F.2B está cerrada en staging tras superar las pruebas de persistencia. 7F.2C ha superado todos sus gates secundarios diferidos y está completamente aceptada en staging. 7F.2D está aceptada completamente en staging y cerrada. 7F.2E y 7F.2F han sido cerradas y aceptadas manualmente en staging. El cierre técnico del gap de Copa está implementado, validado localmente y aceptado manualmente en staging. La corrección de reparto de puntos que actuaba como prerrequisito se verificó manualmente en staging el 2026-08-15, sin que esa evidencia se considere aceptación de 7F.2A.

## Fase 7 cerrada — estado operativo

1. **Fase 7F (Producción):** Despliegue productivo y smoke completados (7G.5 y 7G.6 PASS/CLOSED). Producción se encuentra `live` + `indexing=true` con fix SEO validado, autodeploy activo y backup cifrado de DB+media acreditado sobre contenido real. Dominio y correo Resend están configurados. La identidad pública verificable de menores se encuentra operativa. Inscripción de Escuela y Contacto siguen cerrados por sus flags y requieren gates propios si se activan. El rollback rehearsal remoto conserva su excepción humana histórica.
2. **Fase 7F.2 — Refinamiento preproducción:** Todo el bloque de refinamiento ha sido aceptado y la regresión global 7G.2 ha sido aprobada (PASS / CERRADO).
3. **Fase 7G — Validación y cierre del MVP:** 7G.2 = PASS/CERRADO; 7G.3 = CERRADO con la excepción histórica del rollback rehearsal no ejecutado; 7G.4 = GO PRODUCCIÓN/CERRADO; 7G.5 = PASS/CERRADO; 7G.6 = PASS/CERRADO; 7G.7 = PASS/CERRADO. Fase 7G y el MVP están cerrados y `v0.1.0` está publicada.

Las autorizaciones de imágenes para web, redes sociales y archivo histórico
permanecen como un frente independiente posterior, todavía sin numeración
aprobada. No forman parte de 7D.2C2B ni reutilizan la autorización de identidad
deportiva.

Las fases 4, 5, 6 y los bloques 7B, 7C.0–7C.2, 7D.1–7D.3, 7E y 7F.1 están completados.
`/competicion` ofrece el recorrido deportivo; `/aprende-a-jugar` y el Manual
presentan los 40 documentos desde Knowledge; `/escuela` consume la configuración
pública y admite solicitudes anónimas cuando el backend las abre. El cierre de
Escuela queda revalidado sobre proyectos Docker aislados. `Club` funciona como
disclosure, no como landing `/club`; sus cuatro rutas hijas presentan la página
CMS correspondiente cuando está publicada. Aprende agrupa Aprende a jugar,
Manual y Escuela sin fusionar sus fuentes. Home y el footer global ofrecen
destinos estructurales reales. 7D.2A aporta la base interna, 7D.2B resuelve el
endurecimiento técnico y 7D.2C1 publica tres textos controlados desde `legal/`
con rutas y footer. 7D.2C2A añade un aviso de formulario y autorización
verificable de identidad de menores. 7D.2C2B completa después la capacidad
técnica de Contacto, pero mantiene `CONTACT_FORM_ENABLED=false` y
`CONTACT_NOTIFICATION_ENABLED=false` como defaults: no configura proveedor,
credenciales, entrega o activación productiva. 7E añade la misma separación
para Escuela: la capacidad técnica queda preparada y validada, pero
`SCHOOL_ENROLLMENT_ENABLED=false` continúa como default hasta cargar y aprobar
configuración real durante la ejecución manual de 7F. 7F.1 aporta los
preflights y runbooks, pero no conecta proveedores ni activa ninguna flag.
Los borradores permanecen como historia interna no vigente.

La carga editorial local se realizó manualmente y 7C.2 incorpora la interfaz
React condicionada, pero el formulario productivo continúa desactivado hasta
cerrar privacidad, destinatario, correo y operación. Cada entorno productivo
requiere carga y publicación CMS manual; paridad de `/nosotros`, derechos de
imagen y aceptación humana siguen pendientes. Los aliases institucionales ya
tienen canonical y no compiten en el sitemap; el CMS genérico y las superficies
deportivas volátiles permanecen `noindex`. Redirects permanentes, retirada del
legado, metadata por respuesta para bots sin JavaScript, limpieza de código
huérfano y migración de `academy`, Prensa y Federaciones permanecen en bloques
posteriores. El dominio y las URLs canónicas están decididos y centralizados,
el entorno de staging ha sido desplegado y validado, salvo el bloque de backup/restore/rollback (restore aislado validado en 7G.1D, rollback rehearsal no ejecutado por excepción humana). El correo real ha sido validado extremo a extremo en producción con éxito en 7G.6. Railway restringe en este workspace los backups nativos de volúmenes al plan Pro (maxBackupsCount = 0), por lo que la estrategia recae íntegramente en el dump lógico portable y la copia independiente de media.
El despliegue productivo ha sido completado y se encuentra `live` + `indexing=true`. La corrección SEO estática fue desplegada y validada operativamente. El autodeploy de producción desde `main` está activo. La activación de otras funciones operativas reales (Contacto, inscripción) permanece como trabajo post-MVP sujeto a sus gates propios, no al cierre ya completado de 7G.7.

Este programa no altera por sí solo el proceso operativo de revisión y publicación del candidato descrito más abajo. Antes de iniciar un bloque funcional debe reconciliarse su calendario con el candidato y con cualquier corrección P0/P1.

---

# Estado del MVP completo

El núcleo técnico del candidato anterior está implementado y QA-MVP-1,
QA-FIX-1, RC-HARDEN-1 y MVP-RC-1 conservan su valor histórico. La auditoría 7A
amplió el criterio desde “candidato técnico” a “aplicación pública y
funcionalmente completa”; ese criterio está satisfecho y el MVP está
**CERRADO/PUBLICADO** como `v0.1.0`.

El P0 de correo saliente necesario para recuperar contraseñas, la
regresión global integrada 7G.2, los gates productivos de
contenido, imágenes, privacidad y operación, el despliegue
Railway/Vercel/MariaDB y la validación de recorridos críticos han sido completados (7G.2, 7G.4, 7G.5 y 7G.6 están CERRADOS). Contacto,
inscripción School y scheduler inician cerrados;
activarlos sin su gate sí sería bloqueante. El autodeploy desde `main` a producción ya se encuentra activado. La
definición observable y priorización se encuentran en
`14-mvp-parity-audit.md`; el contrato, las plantillas y gates de implementación
están en `15-mvp-editorial-and-navigation-contract.md`, y la reconciliación
operativa final está en `29-mvp-final-acceptance-and-production-gate.md`
(Fase 7G.7 PASS/CERRADO).

La interfaz React de reprogramación conserva un gap funcional acotado. La
edición avanzada de perfil y el resumen directo de equipo son mejoras de
producto sujetas a decisión explícita; la auditoría vigente de 5.7 no las
clasifica por defecto como deuda P1/P2 de hardening.

---

# Completado

## Base de plataforma y seguridad

- monorepo React + Laravel + panel Blade;
- MariaDB como único motor soportado;
- Docker para desarrollo, integración y E2E;
- registro, login, logout y recuperación/restablecimiento de contraseña;
- tokens Bearer Sanctum para React;
- usuarios activos en API y panel administrativo;
- rate limiting de autenticación y resultados;
- creación de perfil deportivo y edición parcial por API;
- administración de usuarios y jugadores.

## Competición y administración

- temporadas, campeonatos y categorías;
- integridad del CRUD Blade de temporadas para nombre, estado y fechas nullable, con validación cronológica y selección correcta del enum (Fase 2B.1);
- integridad del CRUD Blade de campeonatos para todos los campos no multimedia, con validación de enums e intervalos, persistencia explícita y conservación de `image_path` (Fase 2B.2);
- integridad del CRUD Blade de categorías para nombre, descripción, nivel nullable, género y estado, con relación inmutable al campeonato y conservación de `image_path` (Fase 2B.3);
- base administrativa de `is_public` para temporadas, campeonatos y categorías, con jerarquía explícita, nuevos registros privados y backfill de registros existentes (Fase 2B.4A);
- aplicación jerárquica de la visibilidad efectiva en toda la superficie pública de competición, con scopes locales, `404` seguro, agregados filtrados y preservación de Mi Panel y administración (Fase 2B.4B);
- API administrativa de temporadas, campeonatos y categorías endurecida con Form Requests, Resources administrativos, persistencia explícita, permisos de administrador activo y gestión jerárquica de `is_public` (Fase 2B.5);
- solicitudes de inscripción, aprobación/rechazo, pago manual y asignación administrativa;
- equipos y participantes competitivos de individuales y dobles;
- generación de liga, copa, final y tercer puesto;
- flujo completo de Copa con stages explícitos, resultados compartidos,
  cuadro público y campeón derivado del ganador validado de la Final
  (CUP-FLOW-1, aceptación humana completada en staging);
- gestión Blade de pistas y seeder explícito no destructivo (VENUE-1);
- generación reproducible con pistas configuradas, capacidad controlada y rollback atómico (SCHEDULE-1);
- rankings de categoría, campeonato, temporada e histórico;
- desempates deterministas y porcentaje histórico en escala `0–100` (RANK-1);
- edición administrativa de partidos dentro de cada categoría;
- workflow backend de reprogramación entre participantes.

## Resultados y Mi Panel

- Mi Panel con perfil, inscripciones, partidos, calendario y rankings;
- detalle React unificado de partido y resultados (MATCH-1);
- contrato público/participante aislado mediante Resources mínimos (SEC-MATCH-1);
- reporte único e inmutable por lado, confirmación, conflicto y transacciones (MATCH-2);
- acciones pendientes `submit_result`, `confirm_result` y aviso `under_review` (PANEL-1);
- listado, detalle y resolución Blade de conflictos con trazabilidad (ADMIN-CONFLICT-1).

## CMS público

- páginas y bloques estructurados sin HTML libre (CMS-1);
- gestión Blade de páginas (CMS-2);
- gestión Blade de bloques (CMS-3);
- detalle público React (CMS-4);
- índice de contenidos publicados (CMS-5);
- navegación institucional y seeder no destructivo (CMS-6).
- flujo editorial endurecido con creación en borrador, contenido mínimo, programación derivada, protección del último bloque y feedback administrativo (CMS-EDITORIAL-1 / Fase 2A).

## Frontend, despliegue y calidad

- URL API por `VITE_API_BASE_URL`, fallback local de desarrollo y `/api/v1` en producción (DEPLOY-1);
- Vitest, React Testing Library y 601 tests en 86 archivos, incluidos Noticias, pipeline y páginas legales, SEO/canonical, identidad pública, sesión mínima, Escuela, formularios, navegación agrupada, Home/footer, Knowledge, los cuatro ámbitos de Rankings, Competición, cuenta, foco, landmarks, 404, preflight y contrato Vercel;
- smoke Playwright completo: 66 escenarios Chromium con stack temporal aislado, incluido el lifecycle editorial/multimedia de Noticias y las regresiones SEO, Escuela, Club, cuenta, Sponsor y avatar;
- auditoría y actualización compatible de npm/Composer sin vulnerabilidades conocidas pendientes en la instantánea de cierre (DEPS-1);
- documentación técnica 00–08 reconciliada con el código (DOC-1);
- corrección de los bloqueantes QA del calendario público y de la navegación responsive, con revalidación dirigida en 1440 × 900, 1280 × 720 y 390 × 844 (QA-FIX-1).
- endurecimiento menor previo al candidato con 168 tests Laravel, 1.088 aserciones y validaciones frontend/E2E ampliadas (RC-HARDEN-1).
- navegación pública progresiva con configuración única, cuenta separada, landing mínima de Competición, fallback 404 y rutas heredadas conservadas (PUBLIC-NAVIGATION-1 / Fase 3B).
- sistema común de landings desacoplado de fuentes de contenido, con semántica, metadatos básicos, enlaces accesibles y responsive aplicado a Competición sin abrir nuevas rutas (PUBLIC-LANDING-SYSTEM-1 / Fase 3C).
- landing dinámica de Competición basada en una única respuesta pública de temporadas y campeonatos, con estados locales, detalle contextual, accesibilidad y responsive sin duplicar el filtrado backend (COMPETITION-LANDING-DATA-1 / Fase 4A).
- preview independiente del ranking histórico, límite visual de cinco sin reordenar, enlace a la vista completa y navegación contextual de categorías sobre las URLs existentes (COMPETITION-RANKING-NAVIGATION-1 / Fase 4B).
- cierre compositivo y funcional de la rama pública de Competición con navegación determinista, estados recuperables, jerarquía y tablas accesibles sin ampliar el dominio (COMPETITION-UX-CLOSURE-1 / Fase 4C).
- contrato y compilador determinista de `knowledge/`, con 40 documentos en cuatro colecciones, artefacto de esquema v1 y 32 tests dirigidos sin publicar rutas (KNOWLEDGE-COMPILER-1 / Fase 5A).
- corpus canónico preparado para 5B con los ocho Reglamentos aprobados, 40 documentos vigentes, headings normalizados y grafo publicable, validado mediante 44 tests dirigidos sin crear proyección pública, páginas o rutas (KNOWLEDGE-PUBLICATION-READINESS-1 / Fase 5A.1).
- proyección pública versionada con 40 documentos vigentes, parser seguro, repositorio y renderer frontend, landing de Aprende, Manual, referencias internas, Navbar y 404 validados sin backend o API (KNOWLEDGE-PUBLIC-CONSUMER-1 / Fase 5B).
- cierre de Aprende a jugar con resumen derivado, accesos de colección, contexto local, índice documental, anterior/siguiente sin cruces, fragmentos estables y Knowledge fuera del chunk inicial (KNOWLEDGE-EXPERIENCE-CLOSURE-1 / Fase 5C).
- identidad deportiva pública minimizada y fail-closed, perfil autenticado sólo en memoria con bootstrap `/me`, y recursos tipográficos/administrativos locales sin peticiones automáticas a los proveedores retirados (PRIVACY-HARDENING-PUBLIC-IDENTITY-1 / Fase 7D.2B).
- preparación reproducible de Vercel/Railway, liveness mínima, preflights frontend/backend, CORS exacto, headers, proxy, admin bootstrap y runbooks forward-only de operación sin despliegue ni activación externa (PRODUCTION-READINESS-1 / Fase 7F.1).
- centro público de Rankings con cuatro ámbitos y navegación Competición agrupada, jerárquica, accesible y responsive sobre los endpoints existentes, validado sólo en `develop` (COMPETITION-RANKINGS-HUB-1 / Fase 7F.2A).
- inventario, instalación limpia, regresión, auditoría, notas de versión y runbook del candidato preparados sin publicar ni etiquetar (MVP-RC-1).

---

# Release estable y continuidad post-MVP

MVP-RC-1 queda como instantánea histórica. La autorización humana fue
concedida y la release estable
[`v0.1.0`](https://github.com/robertSpacecraft/Galotxas/releases/tag/v0.1.0)
se publicó con el tag anotado remoto en
`30a22844697e403d699926c2a5a0193f78a5bc71`. El hash
`0b78552612231a9bfd450e96bf258f66c3192586` sigue siendo únicamente el baseline
técnico histórico de 7G.3. Los commits documentales posteriores a la
publicación no forman parte del contenido de `v0.1.0`.

Las prioridades de las secciones siguientes constituyen continuidad post-MVP
y no reabren Fase 7G ni bloquean la release publicada.

---

# Plan definitivo de implementación post-MVP

Este plan fue aprobado el 2026-08-29. Ordena capacidades futuras de menor a
mayor complejidad o riesgo y respeta sus dependencias. Una gate arquitectónica
aprobada no equivale a una funcionalidad implementada, y ningún bloque se
considera cerrado únicamente porque funcione en local.

## Capacidades fuera del backlog independiente

- **5.5 — Multimedia persistente:** ya está implementada y validada. Los
  bloques futuros deben reutilizar o extender esa infraestructura; no se
  reabre como una implementación nueva.
- **6.E — 404:** ya existe un fallback React. Sólo volverá al backlog si se
  aprueba expresamente su rediseño; la respuesta HTTP de hosting continúa como
  una cuestión distinta donde corresponda.

## Orden oficial de implementación

### 1. 6.B — Hero fotográfico de Home (IMPLEMENTADO / CERRADO / PASS)

**Estado 2026-08-29:** 6.B fue aceptado humanamente en local y en staging,
promovido mediante fast-forward a `main` y validado en producción con smoke
desktop 1440 × 900 y mobile 390 × 844. El deployment productivo de Vercel para
`c9fd7bda8f4128420ae94a282bc2c8755cb90db2` quedó `READY`; Railway omitió
correctamente el build al no existir cambios en `backend/**`.

Este fue el **primer bloque oficial de implementación post-MVP**. Antes de
modificar código se realizó una auditoría específica para determinar:

- qué imagen hero existe actualmente en el repositorio y dónde está ubicada;
- si Home la referencia realmente mediante import, URL, `background-image` u
  otro mecanismo;
- si existe un asset o enlace roto y si Vite lo incluye en el build;
- si el comportamiento observado se debe a ruta, importación, estilos, caché o
  a que la imagen existente no es la correcta;
- qué variantes y assets relacionados existen;
- qué sucede en local, en el build y en producción;
- si hay diferencias entre source y `dist`;
- si el asset actual debe conservarse, sustituirse o eliminarse;
- qué imagen será finalmente la canónica del hero.

No se asumió que el asset existente fuera correcto. Tras la auditoría, la
selección definitiva fue una decisión humana con el usuario. El recorrido
cerrado fue:

1. definir con el usuario la imagen correcta;
2. implementar el hero en local;
3. preservar fotografía real, integración en el fondo azul actual, tratamiento
   CSS u overlay cuando proceda, zona de texto despejada, responsive,
   accesibilidad y rendimiento;
4. validar localmente;
5. commit;
6. push a `develop`;
7. validar en staging;
8. obtener aceptación humana;
9. push o merge a `main`;
10. ejecutar smoke en producción;
11. cerrar con reconciliación documental.

La implementación usa `<picture>` con variantes WebP responsive desktop y
mobile, mantiene el tratamiento azul mediante overlay CSS, preserva el H1
`Galotxes en Monóvar` y los dos CTA existentes, y retira los PNG y el componente
`Hero` heredados que habían quedado huérfanos. 6.B no adelanta el rediseño
global Liquid Glass; el hero resultante será una de las superficies de
referencia del piloto posterior de 5.6.

Tras 6.B se ejecutó 6.A, que también queda cerrado según el apartado
siguiente.

### 2. 6.A — Agrupar CMS/Páginas y Navegación CMS en admin (CERRADO / PASS)

Cambio pequeño y localizado del panel Blade, completado en el commit funcional
`a46a406e03741e08f3d3931a5fc552063efe8c4e`. El menú agrupa `Páginas` y
`Navegación` bajo el desplegable `CMS`, sin ruta propia para el padre y sin
alterar las rutas ni los comportamientos existentes. Las familias
`admin.cms-pages.*` y `admin.cms-navigation.*` mantienen estados activos
accesibles mediante `aria-expanded` y `aria-current="page"`.

No se añadieron modelos, controladores, API, lógica de dominio ni migraciones.
La suite backend segura pasó con 571 tests y 4.524 assertions, y la aceptación
humana fue PASS en local, staging y producción. 6.A queda formalmente cerrado.
No está relacionado con Liquid Glass ni i18n y no modifica la frontera visual
o lingüística de `/admin`.

Con 6.A cerrado se inició **6.F — Campeones de Liga y Copa**.

### 3. 6.F — Campeones de Liga y Copa (CLOSED / PASS)

Definir primero el backend como fuente de verdad. Antes de representar el
campeón en React se cerrarán cuándo existe, Liga, Copa, categorías, estados
incompletos y contrato público. React no lo inferirá de forma inconsistente.

#### 6.F.2 — Jerarquía de `/competicion` (CLOSED / PASS)

El commit `1cf5e687e482b31c7bfedd3e6f97ae2e87c2ccd4` prioriza las temporadas
`active`, muestra directamente sus campeonatos, presenta las `planned` como
bloque secundario y limita el histórico compacto a tres `finished` enlazadas
mediante `/torneos?season_id={id}`. `/torneos` conserva su URL y función de
explorador/archivo, sincroniza el filtro con la query y preserva parámetros
ajenos. La terminología pública principal se normaliza a `Campeonatos`.

El bloque superó validación local, staging con datos y aceptación humana, y
despliegue productivo. La regresión global de aquel ciclo fue 67/68 por un
dropdown Blade del admin CMS que intercepta `Crear bloque`; es una deuda
independiente y permanece abierta. Producción carece actualmente de datos
deportivos, por lo que el smoke dependiente de temporada, campeonato,
categoría, clasificación, calendario y Copa queda diferido hasta disponer de
dataset real. Esta limitación no constituye un defecto conocido de 6.F.2.

#### P1-UX-MIPANEL-NAV-MOBILE (CLOSED / PASS)

El commit `09dc4b51f2eecd8155f31b1bbd3e8d880af285a7` hace visibles los cinco
destinos de Mi Panel sin scroll horizontal oculto: 2+2+1 hasta 480 px, 3+2
entre 481–900 px y una fila desde 901 px cuando cabe. La navegación aplica el
patrón accesible de pestañas, `roving tabindex`, foco visible y activación
manual, preservando lazy loading, rutas y endpoints. Staging y producción
quedaron validados automática y humanamente. Los smokes productivos
interceptaron las APIs privadas y no realizaron mutaciones reales, por diseño
no destructivo.

#### 6.F.3A — Ciclo de vida de temporada activa única (CLOSED / PASS)

El commit funcional `dc517f1635817ad63c60dd9ab8e0e1b493ff1624`
alinea `SeasonStatus` y el default de persistencia con `planned`, `active`,
`finished` y `cancelled`. `SeasonService` centraliza las escrituras Blade y API
administrativa; MariaDB garantiza mediante `active_slot` generado e índice
único que cero o una temporada activa son estados válidos y dos o más no lo
son. React no aplica esta integridad y puede conservar el fallback defensivo de
6.F.2.

Los estados `finished` y `cancelled` de `Season` y `Championship` son
administrativos/operativos: no equivalen a un resultado oficial, no crean un
snapshot y no exigen que todos los resultados existan. La migración manual,
backup/restore, smoke y aceptación humana pasaron en staging y producción. El
dataset productivo real permanece en cero temporadas; no se crearon datos
artificiales y esa limitación no bloquea el cierre.

#### 6.F.3B — Persistencia/versionado de resultados oficiales (CLOSED / PASS)

El commit funcional `bf698708712a6682fa4a7faf6b8ce22defa1fd98` incorpora el
agregado `CategoryOfficialResult` y sus snapshots de clasificación de Liga,
campeón de Copa y partidos. Las versiones son independientes por categoría y
parte, usan `official`/`reopened`, conservan historia inmutable y limitan a una
sola versión oficial vigente por parte mediante una columna generada y un
índice único. No existe estado `draft` ni backfill: ausencia de versión vigente
significa que la parte no está oficializada.

La persistencia minimiza y separa la identidad histórica de su proyección
pública, conserva las fuentes sólo como evidencia escalar y protege el
historial frente a borrados destructivos. La migración fail-closed fue aplicada
manualmente una vez en staging y producción después de backup y restore
verificados; ambas dejaron las cuatro tablas a cero. Las suites local y
dirigida, la regresión backend completa, el smoke y la aceptación humana fueron
PASS en ambos entornos. La ausencia de datos deportivos en producción limitó
allí las comprobaciones destructivas, sin bloquear el cierre porque no se
fabricaron datos y las constraints se validaron en MariaDB aislada y staging.

6.F.3B no incorpora servicios de oficialización/reapertura, cálculo de digest,
readiness, mutation guards, acción de anonimización, administración, API ni
React.

#### 6.F.3C — Locking común y mutation guards (CLOSED / PASS)

El commit funcional `82d5c35b3c1b20fe6595c4d25f775298b765a154`
establece un mutex por categoría y un orden determinista de locks sobre la
categoría, los oficiales vigentes —Liga antes que Copa—, rondas, partidos,
entradas y equipos. Los writers de resultados, estructura y participantes
aplican una matriz común: Liga queda protegida ante un oficial de Liga o Copa,
las fases decisivas de Copa ante un oficial de Copa y los participantes ante
cualquiera de las dos partes. Los casos ambiguos fallan cerrados, el tercer
puesto inequívoco permanece fuera de v1 y los borrados combinan precheck con
`RESTRICT`, sin bypass administrativo.

Las suites focal, dirigida y completa, las comprobaciones de calidad y la
aceptación automática y humana pasaron localmente, en staging y en producción.
No hubo migración. Producción conserva a cero las nueve tablas deportivas
implicadas y no se fabricaron fixtures; esa limitación no bloquea un guard
condicionado acreditado en MariaDB aislada. 6.F.3C no oficializa, no reabre, no
calcula el digest y no incorpora UI ni contrato público de resultado oficial.

#### 6.F.3D — Oficialización y reapertura de Liga (CLOSED / PASS)

El commit funcional `04231bd1368c10303476efd4b76f4edddf1bb437` incorpora
readiness fail-closed, cálculo deportivo compartido, snapshots de clasificación
y partidos, digest canónico, identidad minimizada a fecha de oficialización,
actor, motivo de reapertura y lifecycle versionado de Liga sobre el mutex común
por `Category`. Las suites focales, 126 tests/1.067 aserciones dirigidos,
675/5.160 de backend, siete carreras E2E MariaDB y la validación humana local
fueron PASS.

Staging y producción desplegaron el SHA exacto, superaron migraciones sin
pendientes, preflights, smoke, logs y aceptación humana. No hubo migración ni
muestra PRE remota; las muestras POST fueron estables y no se ejecutaron
seeders, fixtures u operaciones lifecycle. Producción carece de dataset
deportivo, por lo que los guards y el lifecycle remoto no se probaron con datos
reales. El bloque permanece service-only, sin UI o API.

#### 6.F.3D.1 — Exportación PDF de competición por categoría (CLOSED / PASS)

El commit funcional `903eefce4d573f2447a0891dde914bf2a43ff6a9` incorpora
una descarga administrativa directa del estado `live` de Liga y Copa en un
PDF A4 portrait de exactamente una página. La exportación usa identidad pública
sin PII, muestra tanteo sólo para resultados `validated` coherentes, prueba
tres presets y falla cerrada ante overflow sin recortar contenido. No persiste
PDFs, no consume snapshots oficiales y no añade migración, cola, API pública o
React.

Las suites focal, dirigida y completa, la inspección independiente del fixture
10 participantes/45 Liga/4 Copa, el benchmark y las aceptaciones humanas local,
staging y producción fueron PASS.

**Mejora visual pendiente no bloqueante:** reforzar la agrupación por jornadas
y fases en categorías densas mediante un borde superior más marcado,
separación de fase o solución equivalente de coste vertical casi nulo. La
mejora deberá conservar exactamente una A4, todo el contenido, el fixture
10/45+4 y los mínimos de legibilidad; no se implementa en este cierre.

#### 6.F.3E — Oficialización y reapertura de Copa (CLOSED / PASS)

El commit funcional `cb38f43b7b968e8df936b93a9412ed997b78fd23` extiende
a Copa el lifecycle oficial versionado sobre el agregado y mutex comunes.
Readiness valida seeds Top 4 deportivos sobre la Liga viva bloqueada, cruces
1.º–4.º y 2.º–3.º, semifinales y Final decisivas, integridad de tanteos y
ganadores y coherencia de finalistas. Los desempates técnicos nunca justifican
un seed oficial.

La oficialización congela un único campeón, exactamente dos semifinales y la
Final, identidad minimizada y digest `cup-source-v1`. El tercer puesto queda
fuera de readiness, snapshots y digest y permanece editable. Reabrir preserva
evidencia y libera el slot para una nueva versión contigua; Liga y Copa
mantienen slots e historia independientes sin cascadas entre lifecycles.

Local: 727 tests / 5.624 aserciones en suite backend completa, 167 / 1.086 en
regresión dirigida y 8 / 76 en carreras Cup, además de recorrido humano
`v1 official → v1 reopened → v2 official`. Staging técnico y humano: PASS.
Producción técnica y humana: PASS. No hubo migración, fixture remota, UI, API
pública ni React.

#### 6.F.3F — Administración Blade e histórico de resultados oficiales (CLOSED / PASS)

El commit funcional `a3c4cae6b0f07e08d9afd0f8900169a763a8d918` incorpora
la card «Resultados oficiales» al detalle administrativo de categoría. Liga y
Copa se gestionan de forma independiente: current official presenta versión,
fecha, actor snapshot, detalle y reapertura; sin versión vigente, la UI consume
la readiness real del backend. READY ofrece el POST de oficialización y NOT
READY muestra motivos seguros en español con el control visual y
funcionalmente deshabilitado.

El histórico reúne todas las versiones. Los detalles read-only consumen el
ranking y partidos persistidos de Liga o el campeón y los tres partidos
decisivos persistidos de Copa, sin reconstrucciones desde datos vivos. La
reapertura exige confirmación y motivo de hasta 2.000 caracteres, comprueba
ownership y que la versión solicitada siga siendo el current official. Las
acciones delegan en los servicios existentes; no se duplican guards en Blade
ni se añade migración, API pública o React.

La focal final tras la corrección UI pasó 21 tests y 320 aserciones; la suite
backend completa, la validación humana local, staging técnico/humano y
producción técnica/humana fueron PASS. En staging se oficializaron Liga y Copa
de un campeonato finalizado; producción se validó sin modificar datos reales.

#### 6.F.3G — API pública de resultados oficiales (CLOSED / PASS)

El commit funcional `527cc4873fbd3565c000ce4dd5967801c7f9768f` incorpora
`GET /api/v1/categories/{category}/official-results` como lectura pública de
los snapshots vigentes. Aplica la visibilidad efectiva completa, publica Liga
y Copa de forma independiente y devuelve `null` para una parte ausente o
`reopened`, sin histórico ni fallback a rankings, partidos o identidades
vivas.

La Liga expone versión, fecha y ranking persistido completo; la Copa, versión,
fecha y campeón. La identidad usa el nombre público congelado y proyecta
`Participante` de forma fail-closed. Resources con allowlists excluyen fuentes,
digest, actores y metadatos internos; un agregado oficial incompleto falla
cerrado con `500` genérico.

Local: 9 tests/84 aserciones focales, 205/2.048 en regresión dirigida y
757/6.028 en backend completo, además de `php -l`, Pint afectado y
`git diff --check` PASS. La aceptación humana local comprobó Liga v2 y Copa v2.
Staging técnico y humano fue PASS con Liga/Copa v1 en categoría 2 y ambas
partes nulas en categoría 3. Producción desplegó el SHA exacto en Railway y
Vercel, mantuvo `/up` y las rutas frontend operativas y recibió aceptación
humana. Al no existir categorías públicas productivas, no se inventó un smoke
dependiente de datos; el comportamiento queda respaldado por local, staging y
el despliegue técnico. No hubo migraciones.

#### 6.F.3 — Dominio y publicación de resultados oficiales (CLOSED / PASS)

Con 6.F.3G quedan cerrados y validados los subbloques 6.F.3A–G, incluida la
exportación 6.F.3D.1: ciclo de temporada, persistencia versionada, mutex y
guards, lifecycles de Liga y Copa, administración e histórico Blade y contrato
público read-only. El backend conserva la fuente de verdad y React no calcula
oficialidad, rankings ni campeones.

#### 6.F.4 — Presentación React del resultado final oficial (CLOSED / PASS)

El commit funcional `2897a547dc564367891cfbe7a447a9360d5e96a8` incorpora el
consumidor React de `official-results` sin cambios backend, migraciones, Blade,
rutas o dependencias. La clasificación oficial usa exclusivamente
`league.ranking`; sin Liga oficial conserva los standings vivos como
«Clasificación actual». Copa proclama campeón sólo desde `cup.champion`,
mientras `CupBracket` limita `winner_entry` a «Ganador» del partido validado.
Los estados `null` y los errores del endpoint nunca activan fallback oficial.

El resumen de categoría presenta el Top 3 de Liga en el orden y `position`
recibidos, sin recalcularlo, y la etiqueta «Ganador» con el campeón snapshot de
Copa. La UI omite versión, fecha, actor, digest, reapertura, motivo y demás
metadatos técnicos. Local cerró con 692/692 tests frontend, lint, build,
`git diff --check` y E2E Copa 1/1 PASS. Staging y producción recibieron
aceptación humana; producción no disponía de categorías públicas y, por tanto,
no se atribuye un smoke dependiente de datos.

Con 6.F.4, **6.F — Campeones de Liga y Copa** queda completado y cerrado.

**Deuda visual abierta e independiente:** normalizar el fondo y la apariencia
de Clasificación, Calendario y resultados y Copa, que conservan el fondo oscuro
heredado frente al Resumen claro. Su propietario canónico es 5.6 — Sistema
visual Liquid Glass; no forma parte del cierre funcional 6.F.4 ni de 5.7. El
dark mode permanece separado en 6.G.

### 4. 6.C — Imágenes de Temporadas, Campeonatos y Categorías (CLOSED / PASS)

6.C.1 añadió una portada opcional e independiente a `Season`, `Championship` y
`Category`, reutilizando la multimedia persistente y el perfil `banner`.
`seasons.image_path` se incorporó mediante una migración nullable sin backfill;
los campos existentes de Campeonato y Categoría se conservaron como keys
opacas. Administración cubre subida, preview privado, sustitución y retirada;
la API pública sólo entrega un descriptor de ruta estable o `null`, sin
herencia entre niveles ni referencias de storage.

6.C.2 presenta esas portadas en la temporada principal, próxima e histórica de
`/competicion`; en las tarjetas de Campeonatos de `/competicion` y `/torneos`;
en el detalle de Campeonato; y en las tarjetas y resumen de Categoría. Las
vistas de Clasificación, Calendario y resultados y Copa no muestran portada.
El componente común mantiene layout estable, carga lazy por defecto y fallo
silencioso ante una imagen inválida o no disponible.

Los commits funcionales `744b10eb98cf13098f1e68706b372fe52526a866` y
`97d11a52acc9aa5143d706d2acae9c0af4c8d4f8` fueron aceptados localmente, en
staging y en producción. La aceptación productiva queda limitada por la falta
de datos representativos para todos los recorridos dependientes de
competición; no se fabricaron escenarios. En el cierre de 6.C, la optimización
automática mediante variantes responsive, compresión y mejoras de entrega se
difirió al programa P1 independiente. Su implementación y la maquinaria de
backfill quedaron cerradas después con P1.D; un APPLY productivo futuro es una
operación separada, no deuda de implementación.

### 5. 5.7 — Hardening P1/P2 vigente (AUDITORÍA CERRADA / 5.7-E CERRADO)

P1.D — backfill de masters legacy — queda completado mediante P1.D.2 cerrado
hasta producción y P1.D.3 aceptado en staging. D3 ejecutó un único canary APPLY
autorizado sobre `news#1`, bajo mantenimiento y freeze auditado: el run
`cf2a56f9-6af0-400d-8af6-55304aa2544b` terminó correctamente, publicó cuatro
variantes y un manifest y recibió aceptación visual humana. Fue una aceptación
del camino normal, no un backfill completo de staging o producción. No hubo
APPLY ni reconciliación mutante en producción, y ninguna mutación productiva es
necesaria para el cierre de P1.D. Una migración productiva futura será una
actividad operacional separada, con nueva autorización, inventario, freeze y
gates; no altera el orden del roadmap.

La auditoría CURRENT-STATE está completada y aprobada. No encontró ningún P0,
pero sí riesgos P1 creíbles de corrección, privacidad/seguridad e integridad de
datos. 5.7 es un programa risk-first dividido en microbloques, no una bolsa
heredada: esos riesgos preceden a gaps funcionales, y el cleanup P3 no bloquea
el cierre del tranche P1/P2 salvo que resulte necesario para un bloque de mayor
prioridad. No se reabren tareas absorbidas por el MVP.

**5.7-A queda CLOSED / PASS.** La administración valida antes de construir
Carbon una fecha real y canónica `Y-m-d`, con mínimo técnico `1000-01-01` y
máximo funcional dinámico `today() + 2` años naturales sin desbordamiento. Las
fechas históricas válidas siguen permitidas; el Form Request ofrece mensajes
explícitos en castellano y los formularios repetidos de Liga y Copa reflejan
los límites y muestran un aviso no bloqueante por debajo de `today() - 5` años.
No cambió la hora, pista, semántica de resultado, controlador, esquema, API
pública, React ni workflow de reprogramaciones.

La evidencia final fue 14 tests/132 aserciones focales, 54/286 en regresión
dirigida y 1.709/17.331 en la suite backend oficial sobre MariaDB aislada,
además de `php -l`, Pint afectado y `git diff --check` en PASS. Staging superó
la aceptación manual completa y el código fue promovido a `main`. Producción
carece de datos representativos para repetir esos casos dependientes de
partidos; por decisión humana no se fabricaron datos ni se atribuye un smoke
manual productivo no realizado. Esta limitación no reabre 5.7-A ni cierra el
programa 5.7.

**5.7-B queda CLOSED / PASS.** El commit funcional
`1a628f2120e911daaea6f36bbc9003471c600271`
(`fix(api): minimizar recursos de partidos de participante`) sustituye el
`MatchResource` amplio por `ParticipantMatchResource` en `GET /api/v1/me/matches`
y en los partidos de `GET /api/v1/me/calendar`, con allowlists exactas. Ambas
respuestas dejan de incluir `result_reports`, comentarios y email del
reportante, `submitted_by`/`validated_by` y sus objetos de usuario, claves
foráneas internas, timestamps y metadatos editoriales exclusivos del Resource
heredado. La consulta de participante ya no carga `resultReports.user`,
`resultReports.player.user`, `submittedBy` ni `validatedBy`, y
`pending-actions` carga por sí solo `resultReports`. Los tanteos y el ganador
siguen la semántica validada de `ParticipantMatchResource`: un tanteo
almacenado en un partido `submitted` —estado que la administración puede
producir— deja de exponerse hasta que el partido está `validated`, mientras los
tanteos validados siguen visibles. `MatchResource` y `MatchResultReportResource`
administrativos, `PublicMatchResource` —los resultados públicos validados se
publican exactamente como antes— y los endpoints de reprogramación permanecían
sin cambios en aquel cierre; 5.7-C los endureció posteriormente. No hubo
migración, cambio de configuración ni cambio de código React, y
`03-api-contract.md` recoge el
contrato.

La evidencia automatizada es una instantánea fechada, no un total fijo:
`ParticipantMatchPrivacyTest` con 10 tests y 155 aserciones tras un
endurecimiento final exclusivamente de tests (10 y 152 antes de él), regresión
backend dirigida de 115 tests y 1.269 aserciones, suite backend oficial sobre
MariaDB aislada de 1.719 tests y 17.482 aserciones, y 21 tests frontend
dirigidos, todos en PASS, además de `php -l`, Pint sobre archivos afectados y
`git diff --check`. Las ejecuciones dirigida y completa son anteriores a ese
endurecimiento final, que añadió `season.status` a las rutas prohibidas y
sustituyó la comparación de claves sensible al orden por una de conjunto
exacto; la suite completa no se repitió por tratarse de un cambio sólo de
tests. La deuda global de Pint no se reparó.

Staging desplegó el SHA exacto con healthcheck correcto y la aceptación humana
fue PASS: la revisión manual de las superficies de Mi Panel y del flujo de
resultados fue correcta y no se reportó ninguna anomalía. El caso de un partido
`submitted` con tanteos almacenados por la administración está cubierto por
tests automatizados y no se atribuye a esa revisión manual. El código se
promovió a `main` por fast-forward, sin merge commit. Producción desplegó el
mismo SHA con estado SUCCESS, arranque y readiness correctos y tráfico HTTP de
salud con `200`, pero no dispone de datos de competición representativos para
un smoke funcional de privacidad de partidos de participante; no se fabricaron
datos y su evidencia es exclusivamente de despliegue y salud. Esa limitación
no reabre 5.7-B ni cierra el programa 5.7.

**5.7-C queda CLOSED / PASS.** El commit funcional
`2df9da1263fa4b12e98a4f15b1a761d607046f3d`
(`fix(api): endurecer reprogramaciones de partidos`) añade Form Requests
dedicados y validación estricta de fecha `Y-m-d` entre `1000-01-01` y el máximo
dinámico de hoy más dos años, hora `H:i`, pista existente, comentario acotado y
mensajes explícitos en castellano. Las fechas históricas válidas siguen
admitidas. El workflow y la confirmación usan `ParticipantMatchResource`; la
solicitud visible se limita a lado, fecha propuesta, estado, comentario y pista
básica, sin IDs técnicos, timestamps, email ni actor, y se retiraron eager
loads innecesarios.

El estado de propuesta propia `submitted` sin rival queda alineado con el
servicio: `can_submit=true`, `can_confirm=false` y `blocked_reason=null`, sin
reabrir el flujo tras la validación. Los dos `POST` comparten el limiter
`match.reschedules`, diez intentos/minuto por usuario/IP, con envelope `429` y
cabeceras estándar; el `GET` no consume esa cuota. Se preservan la resolución
singles/doubles, locks y transacciones, unicidad partido/lado, bloqueo del
compañero, confirmación rival, colisión exacta dentro del mismo campeonato,
recheck al confirmar, `OfficialResultMutationGuard` y estados existentes.

La evidencia final fue focal post-Pint de 44 tests/443 aserciones,
`ApiRateLimitingTest` 7/57, `OfficialResultMutationGuardTest` 27/87, regresión
dirigida 116/1.091 y suite backend completa 1.764/17.946 sobre MariaDB aislada
en 134,14 segundos, todo PASS, además de `php -l`, Pint focal, checks de diff y
auditoría humana exacta. La dirigida y la completa precedieron a una corrección
exclusivamente estilística de un test nuevo; después se repitió únicamente la
focal 44/443, que siguió en PASS. No se atribuye una suite completa posterior.

Staging desplegó el SHA exacto con SUCCESS, arranque/readiness, caches,
healthcheck y HTTP `200`; el usuario aceptó el build y autorizó su promoción,
pero no se ejecutó ni se atribuye un walkthrough manual paso a paso de la API.
`main` recibió el commit por fast-forward, sin merge commit. Producción desplegó
el mismo SHA con SUCCESS, build/push, caches de rutas y Blade, PHP-FPM ready,
`/up` y HTTP `200`; la evidencia productiva es sólo
despliegue/readiness/salud, sin smoke funcional de reprogramaciones ni datos
fabricados. Esta limitación no reabre el bloque.

No hubo migración ni cambio frontend/React, resultado público,
`MatchResource` administrativo o `ParticipantMatchResource`. Tampoco se
añadieron estados, notificaciones, cambio de autenticación ni split genérico de
`MatchController`: C confirmó que ese split era innecesario para mantener las
fronteras del bloque. 5.7-F conserva la ocupación física compartida entre
competiciones y su protección concurrente; 5.7-D conserva la UI React; la
identidad privada/de menores mantiene su gate separada.

Permanecen abiertos, fuera de 5.7-B y 5.7-C: la gate de producto/privacidad
sobre la identidad privada que `ParticipantMatchResource` conserva
deliberadamente (nombre, apellidos y alias de los participantes, rival incluido)
y sobre el trato de la identidad de menores en contextos autenticados, frente a
un `public_display_name` fail-closed; y la hidratación innecesaria de
`resultReports.user` y `resultReports.player.user` en `confirmResult()`, que no
se serializa y queda como higiene diferida.

**5.7-E queda CERRADO.** Las reglas decididas son: identidad
exacta `player` XOR `team` con tipo coherente con su origen; unicidad
`(category_id, player_id)` y `(category_id, team_id)` con independencia de
`status`; modalidad del campeonato en escritura; bloqueo del cambio de `type`
mientras existan inscripciones, entradas o equipos; guard y locks también para
las altas y bajas de inscripción de dobles; y la API administrativa heredada
convertida en un escritor validado que crea entradas `approved`. Un único
`CategoryEntryService` concentra la disciplina, y una migración forward-only
añade un `CHECK` y dos `UNIQUE` con preflight fail-closed, sin reparar datos.
Las acciones `ON DELETE` y el estado `status` no cambian. La evidencia local
está en `05-testing.md`. Evidencia final verificada:

- revisión humana completada;
- suite backend completa tras Review Fix 1: PASS;
- preflight P0-P21 en staging: PASS;
- migración en staging aplicada con éxito;
- staging preservó 11 filas de `CategoryEntry`;
- aceptación humana en staging: PASS;
- preflight P0-P21 en producción: PASS;
- migración en producción aplicada con éxito;
- producción verificó el `CHECK` y ambos índices `UNIQUE`;
- producción preservó 78 filas de `CategoryEntry`.

Deuda de seguimiento: la
regla funcional de inscripción vigente —un jugador no puede estar asignado a dos
categorías del mismo campeonato— se comprueba sólo en la aplicación y su
serialización concurrente entre las categorías del campeonato sigue sin
resolverse.

#### Tranche canónico P1/P2

El orden siguiente es canónico. Sólo podrá reordenarse cuando un bloque cerrado
descubra una dependencia:

| Bloque | Alcance cerrado | Gate, migración o dependencia |
| --- | --- | --- |
| **5.7-A — Validación estricta de fecha en administración de partidos** | Fecha real/canónica, mínimo técnico, máximo funcional dinámico, mensajes en castellano y aviso histórico no bloqueante antes de Carbon o mutación. | **CLOSED / PASS**. Backend/admin; sin migración ni cambio de API pública. |
| **5.7-B — Privacidad del recurso de partidos de participante** | Minimizar los payloads autenticados de partidos/reportes y retirar campos personales o internos innecesarios, incluido el email del reportante cuando la UX no lo requiera. | **CLOSED / PASS**. Backend/API autenticada; sin migración ni cambio de código React; staging PASS y producción con despliegue/salud PASS, sin smoke funcional por falta de datos representativos. |
| **5.7-C — Hardening de la API de reprogramaciones** | Form Requests dedicados, fecha estricta, Resources mínimos, throttling y tests de autorización, privacidad y validación. Conserva el workflow vigente. | **CLOSED / PASS**. Sin migración ni cambio frontend; staging aceptado sin walkthrough manual de API y producción con despliegue/readiness/salud PASS, sin smoke funcional. |
| **5.7-E — Integridad de `CategoryEntry`** | Preflight y garantías para impedir identidad ambos/ninguno, asociaciones incoherentes y duplicados. Añadirá garantías DB cuando sean seguras. | **CLOSED / PASS**. Reglas de identidad/duplicado decididas y aplicadas; preflights y migración aplicados en staging y producción con éxito. |
| **5.7-F — Ocupación global y planificación de Liga/Copa** | F1: ocupación física global y concurrencia; F2: `Venue.court_number`; F3: `Category.age_group`; F4: Liga atómica por campeonato; F5: Copa programada por categoría. | **CLOSED / PASS**. Regresión local, staging y aceptación productiva PASS; rollout selectivo completado bajo congelación continua de writers. |
| **5.7-J — Hardening de sesión de autenticación** | Bloque de arquitectura de seguridad separado para el riesgo del Bearer durable en `localStorage`. | **CLOSED / PASS**. J1 (revocación), J2 (sesión SPA de doble modo), J3 (React a cookie HttpOnly) y J4 (retirada controlada del Bearer legacy y purga de PAT) cerrados. Estado final: staging y producción con sesión SPA y Bearer `false/false`, 0 PAT de usuario tras la purga; sin migración de esquema (ADR-059, ADR-060, ADR-061). |
| **5.7-G — Normalización `Round.phase/stage` de Liga** | Normalizar escrituras nuevas y datos legacy al contrato documentado `league`/`matchday`, preservando Copa. | **EN CURSO / OPEN**. Writer canónico desplegado en ambos entornos; G3 acreditado; **G4 staging CLOSED / PASS**, **G4 production CLOSED / PASS**, **G4 global CLOSED / PASS**. **G5 PENDING**, siguiente bloque: retirada controlada de tolerancia legacy. |
| **5.7-H — Unicidad DB del nombre de pista** | Preflight de duplicados, garantía DB y manejo seguro de carreras. | Gate de normalización/case-sensitivity antes de migrar. |
| **5.7-D — Interfaz React de reprogramaciones** | Ver estado, proponer y confirmar una propuesta compatible usando exclusivamente el workflow backend actual. | Dependencia backend satisfecha por 5.7-C; conserva su posición canónica posterior, sin cancelación, rechazo, notificaciones, rediseño de estados ni migración. Exige la [evaluación previa de Roberto](#notificaciones-y-57-d). |
| **5.7-Q1 — Reparación E2E del dropdown CMS admin** | Corregir la interceptación concreta de `Crear bloque` y validar el recorrido dirigido. | P2 QA/UI; no se convierte en rediseño de navegación ni Liquid Glass. |

#### 5.7-G — G1–G2: contrato y writer de Liga

`GenerateLeagueScheduleService` persiste explícitamente cada ronda nueva con
`type=league`, `phase=league` y `stage=matchday`, tanto en generación inicial
como en regeneración y para todas las categorías del campeonato. La regla está
en el `Round::create` del servicio, sin hooks ni inferencia desde nombre,
orden o categoría. `RoundFactory` y `E2ESmokeSeeder` ya generaban esa
clasificación y no se modifican. Copa conserva `cup/cup` y los stages
`semifinal`, `final` y `third_place`.

El único legacy reconocido por el contrato temporal es `league/NULL/NULL`.
Readiness conserva su lectura y rechaza otras combinaciones ambiguas; no se
modifica. La tolerancia de `assertReplaceable` también se conserva: la auditoría
detectó que comprueba phase y stage de forma independiente y permite además
`league/NULL/matchday` y `league/league/NULL`. Esa permisividad preexistente
queda pendiente de revisión al abordar la retirada de compatibilidad; no amplía
el contrato legacy reconocido.

G1–G2 no auditan ni normalizan datos remotos, no añaden migraciones,
restricciones DB, Resources ni cambios frontend. La API ya documentaba la
clasificación canónica y su consumidor React la admite; `knowledge/` no es
fuente de esta clasificación deportiva. G3–G4 se detallan a continuación;
G5 permanece pendiente.
Pruebas y evidencia local: `05-testing.md`.

#### 5.7-G — G3 acreditado y G4 global CLOSED / PASS

G3 auditó staging en modo read-only sobre **MariaDB 11.4.12**: **12 rondas**,
**9 `league/NULL/NULL`**, **0 Liga canónica**, **3 Copa canónicas** y
**0 formas ambiguas o desconocidas**. Las nueve legacy se concentran en
`category_id=2`, jornadas 1–9. Son hechos del dataset auditado, nunca
precondiciones ni constantes de la migración. Las ejecuciones posteriores de
G4 en staging y producción se resumen al final de este apartado.

G4 incorpora únicamente
`2026_11_05_000000_normalize_league_round_metadata.php`, una migración de
datos forward-only posterior a todas las anteriores. En una transacción:

- El preflight acepta sólo Liga canónica, legacy exacto y las tres fases
  canónicas de Copa. Usa `<=>` de MariaDB y comparaciones binarias para
  rechazar también variantes de mayúsculas o espacios. Cualquier otra forma
  aborta antes del UPDATE con conteo y hasta diez IDs de muestra ordenados;
  la migración no repara ni infiere clasificaciones ambiguas.
- Registra el número de legacy exactas y actualiza exclusivamente su `phase`
  y `stage` a `league/matchday`. El número actualizado debe coincidir con el
  detectado. `type`, nombres, órdenes, categorías y timestamps se preservan;
  Liga canónica y Copa no cambian.
- El postflight exige cero legacy exactas y cero formas ambiguas antes del
  commit. Un conteo discordante o cualquier fallo provoca rollback de datos.
  `down()` siempre rechaza el retroceso con `RuntimeException` y
  `forward-only` en el mensaje.

**G4 staging: CLOSED / PASS.** Staging desplegó el commit
`221688fa628983f52be727e2a7f392a8588063fe` y aplicó la migración por su path
exacto (`Pending` → `[15] Ran`), con maintenance mode activo y dump lógico
previo más copia cifrada externa verificada por checksum. El postflight
conservó 12 rondas: **9 Liga canónicas, 0 legacy, 3 Copa canónicas y
0 ambiguas**. Los IDs 10–18 quedaron normalizados y Copa se preservó sin
cambios. Tras validar se restauró la aplicación live, Maintenance Mode `OFF`.

**G4 production: CLOSED / PASS.** Producción desplegó el merge
`3e41e1beef0db5bad7c7ef029b134add21838e68` con SUCCESS y SHA runtime exacto,
tras auditoría read-only independiente, freeze continuo de writers, preflight
final y backup lógico con copia cifrada externa verificada por checksum.
El mantenimiento compartido en MariaDB sobrevivió al reemplazo del contenedor,
con G4 todavía `Pending`. Sólo se aplicó su path exacto (`DONE`, `[12] Ran`).
El postflight conservó las mismas 69 filas de nueve categorías: **69 Liga
canónicas, 0 legacy, 0 Copa y 0 ambiguas**, preservando IDs, nombres, órdenes,
categorías y timestamps. `deploy:check --allow-live-features` dio PASS antes
de reabrir; después, Maintenance Mode `OFF`, smoke `/up` HTTP/2 200 y Railway
Online con 1/1 réplica running y sin warnings, criticals ni trabajo pendiente.

**G4 global: CLOSED / PASS.** El writer canónico y la normalización de datos
legacy están desplegados en staging y producción. Las condiciones de datos
para abordar G5 están acreditadas: **staging legacy = 0**, **production
legacy = 0**, **staging ambiguous = 0**, **production ambiguous = 0**.

**G5: PENDING; siguiente bloque de 5.7-G.** Falta implementar la retirada
controlada de la tolerancia legacy `league/NULL/NULL` de readiness/regeneración,
incluida la revisión de la permisividad parcial de `assertReplaceable` descrita
arriba. Cumplir las condiciones de datos habilita G5, no acredita su
implementación. **5.7-G completo: EN CURSO / OPEN** hasta cerrar G5.
G4 no añade restricciones de esquema ni cambios en modelos, writer, API o
frontend; la tolerancia legacy sigue presente en código. Evidencia de G3,
pruebas locales y ejecuciones de G4 en ambos entornos: `05-testing.md`.

#### Retiradas de jugadores (G0)

Objetivo: registrar la retirada de un jugador o pareja con trazabilidad y
preservar la historia en calendarios, resultados y rankings. El contrato de
[dominio](01-domain.md#retirada-competitiva-de-participantes-persistencia-g02a)
aplica en backend. La [evidencia local](05-testing.md#retiradas-estado-de-validación)
corresponde a los estados de código ensayados.

| Bloque | Implementación y validación | Pendiente o dependencia |
| --- | --- | --- |
| G0.1 — Protección del histórico | Cerrado localmente. Blade/API de borrado de participantes conservan partidos, autoría y evidencia oficial, incluidos snapshots reabiertos. Hay cobertura de concurrencia y rechazo atómico. | Reutilizar las guardas. E6 cubre las cascadas y regeneraciones en servicios distintos. |
| G0.2a — Persistencia | Cerrada localmente. Estado de entrada y tablas de retirada y evidencia previa, unicidad, CHECK/FK y preflight de migración. El servicio verifica la correspondencia estado/evidencia entre tablas. | Aplicar migraciones con pre/postflight en G0.5. |
| G0.2b — Motor | Cerrado localmente. Preview de solo lectura y confirmación transaccional con huella, administrador, motivo, confirmación íntegra, verificación especial y reintento idempotente. Individual por entrada y dobles por pareja íntegra. Conserva partidos genuinos y documenta cada cancelación o anulación legacy explícita. | Integrar el servicio en G0.4. Resolver solicitudes pendientes y reportes huérfanos con evidencia y sin fabricar resultados. |
| G0.2c — Escritores | Guardas locales de inscripciones, equipos, partidos, resultados, reportes, reprogramación y generación. El cierre M2/N1 registró 2.585 pruebas y 23.012 aserciones satisfactorias. Stage 2 añadió revisiones de los partidos modificados por la retirada. | Conservar el orden de locks y la frontera transaccional. Verificar los recorridos al integrar y ampliar únicamente ante una brecha concreta. |
| G0.3-B1 — Rankings | Cobertura local de categoría/campeonato: excluir la entrada retirada y el partido completo de ambos rivales. Temporada/general mantienen los resultados genuinos y sus pesos. | Verificar conjuntamente API y presentación en G0.4/G0.5. |
| G0.3-B2.a–b — Oficialización de Liga | Bloqueo v1 ante evidencia de retirada y clasificador interno de solo lectura. Pruebas sobre digest v1, integridad, clasificación y concurrencia. | Conservar el bloqueo hasta validar v2. c4 añade un cargador interno para los siguientes bloques. |
| G0.3-B2.c1–c2b — Procedencia y revisiones | Diseño c1, esquema vacío c2, tabla de revisiones c2b etapa 1 y writers etapa 2 con validación local histórica. Revisión append-only, precondición administrativa y conservación de autoría para cambios sólo de horario. | Acreditar compatibilidad en el despliegue. Llevar a c3–c6 sólo la procedencia y evidencia que exige el contrato aprobado. |
| G0.3-DM-2 — Archivo de categorías | D1–D3 aprobadas. Implementación de archivo y reactivación, con liberación atómica de reservas, protección E6 y exclusión de archivadas en D07. | **PASS local de DM-2 y Gate H-1.** [Evidencia](05-testing.md#dm-2--archivo-administrativo-de-categorías). Aceptado en staging en G0.5e y desplegado en producción en [G0.5f](05-testing.md#g05f--despliegue-y-cierre-en-producción). |
| G0.3-B2.c3+c4 — Procedencia operacional | Aceptado en `9784fce` con genesis, D07 con calendario y manifests atómicos, E4, retirada v3, observaciones, revisiones y loader con locks. La corrección focal de cobertura de revisiones registró 21 pruebas y 112 aserciones. | Reutilizar el loader dentro de su unidad transaccional. [Contrato operativo](36-league-provenance-and-official-evidence.md#b2c3c4--implementación-local). |
| G0.3-B2.c5+c6 — Evidencia oficial Liga v2 | **PASS local** del DDL, writer interno, mínimo de dos elegibles, evidencia inmutable y verificación deportiva independiente. El vector y el digest v1 conservan sus bytes. | Revisión del bloque antes de activar B3. [Contrato y vectores](36-league-provenance-and-official-evidence.md#b2c5c6--contrato-de-evidencia-oficial-liga-v2). |
| G0.3-B3 — Activación Liga v2 | **GO local para revisión del checkpoint** desde `c988421`. [Validación operacional](05-testing.md#g03-b3--activación-operacional-de-liga-v2). | Revisar el checkpoint local antes de iniciar B4. La aceptación integrada de E6 sigue pendiente. |
| G0.3-B4 — Copa con retiradas | **GO local y cierre funcional completo.** B4.3c activa la generación acreditada, renuncias, retiradas, oficialización, reapertura y lectores en Blade, API y React. [Contrato](41-cup-withdrawals.md#79-activación-operacional-b43c) y [validación](05-testing.md#g03-b43c--activación-operacional-de-copa-v2). | Checkpoint consolidado en `99201d7`. La aceptación integrada de E6 corresponde a G0.5. |
| G0.3-B5 — Cierre integrado | **GO local. G0.3 cerrado en su lógica competitiva.** Matriz B1–B4 y recorrido sintético retirada de Liga → Liga v2 → Copa v2 con renuncia y retirada, sin defectos de aplicación. [Validación](05-testing.md#g03-b5--cierre-integrado-de-la-lógica-competitiva). | Continúa G0.4. E6 integrada sigue **NOT_VALIDATED** hasta G0.5. |
| G0.3-E6 — Operaciones destructivas | D01–D06 integradas con evidencia local histórica. D08/D09/D10 y D07 completaron la validación local con servicio, HTTP, rollback y carreras, bajo los controles W2/P-2 y HIGH-1 del runner ordinario. D07 aplicó DP-1 (A-H1) hasta el relevo local de c3. | Nivel 2 local [acreditado](05-testing.md#g05c--cierre) y nivel 3 en staging [acreditado](05-testing.md#g05e--migración-y-aceptación-en-staging). Nivel 4 en producción [acreditado](05-testing.md#g05f--despliegue-y-cierre-en-producción). **E6 integrada VALIDATED** en ese alcance. [Estado individual D01–D10](39-competitive-history-deletion-guards.md#estado-por-operación). |
| G0.4 — Administración y frontend | **GO local.** Resolución auditada de incidencias (`league_incident_resolutions`, append-only) incorporada a `league-source-v2` con vector nuevo; retirada de Liga desde Blade con preview/confirmación íntegra, atestación especial y anulación legacy explícita; estado de retirada en API, React, Mi Panel y exportación. [Contrato](42-league-incidents-and-withdrawal-administration.md) y [validación](05-testing.md#g04--incidencias-de-liga-retirada-administrativa-y-presentación). | Consolidado en `12f7937`. La adopción legacy sigue excluida por E1/E2. E6 integrada quedó **VALIDATED** en G0.5f. |
| G0.5 — Validación y puesta en funcionamiento | **G0.5a: GO técnico local.** Se cierra la atomicidad del writer de incidencias y la matriz E6 integrada, con una brecha cubierta. La regresión integral pasa en dos particiones (`Unit` + `Feature`, 5.428 / 108.739) bajo el runtime oficial de 256 MB. El usuario aceptó la partición como regresión oficial el 2026-12-20, con cobertura verificada. [Validación](05-testing.md#g05a--validación-técnica-integral-local), [regla de particiones](05-testing.md#regresión-backend-completa-por-particiones) y [matriz E6](39-competitive-history-deletion-guards.md#g05a--matriz-integrada-e6-sobre-el-checkpoint-g04). **G0.5b-FIX: GO técnico local para revisión independiente.** Se corrigen los siete hallazgos de la auditoría global (H01, H02, M01, M02, M03, L01 y L02) sin cambiar el esquema, el formato canónico ni los vectores. Hay reproducción antes y después, 784 pruebas de regresión dirigida y 157 carreras W2/P-2. [Registro](05-testing.md#g05b-fix--remediación-de-la-auditoría-global). La revisión diferencial G0.5b-R cerró seis hallazgos. **G0.5b-FIX2: GO técnico local hacia la regresión integral.** Corrige los tres pendientes: ancla sin dependencia de reloj, captura segura del enlace de identidad y «Fecha reservada» de Copa solo con reserva acreditada. Sin migraciones ni formatos nuevos. [Registro](05-testing.md#g05b-fix2--correcciones-finales-de-la-revisión-diferencial). **G0.5b-CLOCK: GO técnico local.** La observación de retirada y la raíz oficial dejan de depender del reloj: el orden causal procede de los writers bajo bloqueo y el reloj solo emite diagnóstico. Las comparaciones de Copa se conservan como rechazo transitorio. La prueba previa de `ResultRevisionStage2Test` incompatible con H02 queda alineada sin tocar código productivo. [Registro](05-testing.md#g05b-clock--integridad-histórica-ante-discontinuidades-del-reloj). **G0.5b-FINAL: GO técnico local hacia G0.5c** sobre `4d6f048`, con 5.464 pruebas backend en tres particiones exhaustivas, Vitest 848, ESLint, build y Playwright 10/10. HIGH-1, W2/P-2 y los diez vectores quedan acreditados. [Registro final](05-testing.md#g05b-final--regresión-integral-definitiva). | **G0.5c completado el 2026-12-24, con aceptación local de nivel 2 acreditada** ([cierre](05-testing.md#g05c--cierre)). **G0.5c.1 completado:** backup de producción recuperado y verificado en local ([registro](05-testing.md#g05c1--recuperación-verificada-del-backup-de-producción)). **G0.5c.2 completado:** copia restaurada y neutralizada en el entorno aislado, con el estado inicial validado ([registro](05-testing.md#g05c2--restauración-real-y-validación-del-estado-inicial)). **G0.5c.3 completado:** diez migraciones aplicadas y validadas en la copia real aislada ([registro](05-testing.md#g05c3--migración-real-en-el-entorno-aislado)). **G0.5c.4 completado:** convivencia con el histórico y aceptación v2 ([registro](05-testing.md#comprobación-definitiva)). **G0.5d completado** ([registro](05-testing.md#g05d4--validación-definitiva-y-candidato)). **G0.5e completado el 2026-12-25, GO de nivel 3 en staging** ([registro](05-testing.md#g05e--migración-y-aceptación-en-staging)). **G0.5f completado el 2026-12-25, GO de nivel 4 en producción** ([registro](05-testing.md#g05f--despliegue-y-cierre-en-producción)). **G0.5 cerrado y E6 integrada VALIDATED** en el [alcance acreditado](05-testing.md#alcance-de-e6-validated). [Pendientes](#pendientes-tras-g05f). Regularizar casos reales por el flujo aprobado, sin efecto retroactivo (E1). |

Las decisiones E1–E6 están identificadas en el
[contrato de procedencia](36-league-provenance-and-official-evidence.md#e1e6-decisiones-aprobadas).
E1–E5 están aprobadas desde el 2026-12-14 ([registro](07-decisions.md#g03--continuidad-de-liga-v2-dp-1-dm-2-y-e1e5)).
E6 incluye la contención temporal aprobada de D01–D06. La política final
DE-1/DR-1/DE-2 y DM-1/DM-3 requieren sus decisiones propias.
E3 mantiene la protección de revisiones escritas frente al reemplazo destructivo.

##### Orden de continuación

1. **Completar integración competitiva.** D07 opera bajo raíz de campeonato.
   Secuencia:
   1. **DM-2:** archivo preservador implementado y validado localmente, con evidencia de Gate H-1.
   2. **c3+c4:** generación instrumentada desde D07 con calendario y manifests en la misma unidad. Alta con genesis atómica,
      retirada v3 con observación atómica y cargador con locks. Aceptado
      con la corrección de cobertura del checkpoint `9784fce`.
   3. **c5+c6:** evidencia persistente v2, reconstrucción y compatibilidad
      v1 byte a byte. [Validación local](05-testing.md#g03-b2c5c6--evidencia-oficial-y-reconstrucción-de-liga-v2).
   4. **B3:** la oficialización ordinaria usa v2 en local. v1 se conserva para
      las versiones históricas.
   5. **B4:** cierre funcional local de la [activación de Copa v2](41-cup-withdrawals.md#79-activación-operacional-b43c), consolidado en `99201d7`.
   6. **B5:** [cierre integrado](05-testing.md#g03-b5--cierre-integrado-de-la-lógica-competitiva) con GO local. La lógica competitiva de G0.3 queda cerrada.
2. **Entregar el flujo de aplicación.** Preparar Blade y su autorización
   usando el motor existente. Incluir la resolución auditada de incidencias,
   la presentación de identidad y estados con los Resources correspondientes
   y las vistas React. La activación queda condicionada a la integración
   competitiva y a la validación integral.
3. **Cierre técnico local completado en G0.5b.** La auditoría global,
   su remediación y la regresión oficial de Liga, Copa, retiradas,
   historial, concurrencia e interfaz constan en el
   [registro final](05-testing.md#g05b-final--regresión-integral-definitiva).
4. **G0.5c y aceptación por entorno.** Completar primero los recorridos
   locales de nivel 2 con datos representativos. Después, ensayar las
   migraciones, permisos, historial y rollback operativo en staging antes
   del rollout autorizado. Secuencia de partida:
   1. **G0.5c.1, completado:** [recuperación verificada](05-testing.md#g05c1--recuperación-verificada-del-backup-de-producción)
      del dump y del manifiesto de producción.
   2. **G0.5c.2, completado:** [restauración, neutralización y validación](05-testing.md#g05c2--restauración-real-y-validación-del-estado-inicial)
      del estado inicial en el [entorno aislado](13-docker-environment-isolation.md#entorno-de-aceptación-de-g05c).
   3. **G0.5c.3, completado:** [aplicación y validación](05-testing.md#g05c3--migración-real-en-el-entorno-aislado)
      de las diez [migraciones](13-docker-environment-isolation.md#migraciones-pendientes)
      en la copia real aislada.
   4. **G0.5c.4, completado:** [aceptación funcional de nivel 2](05-testing.md#comprobación-definitiva)
      sobre la copia migrada. [Cierre de G0.5c](05-testing.md#g05c--cierre).

   Las diez migraciones están aplicadas en staging y en producción, con el
   [procedimiento supervisado](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate).
   Para migraciones futuras, mantener backup verificado,
   pre/postflight, secuencia compatible con migraciones forward-only y
   control de writers.
   Los niveles de validación y sus reglas de datos están en el
   [registro de pruebas](05-testing.md#niveles-de-validación-de-retiradas).
   Por E1, el campeonato finalizado se conserva sin regularización
   retroactiva. Antes de desplegar, confirmar que su Liga y su Copa están
   cerradas. La copia del 2026-12-23 [lo acredita](05-testing.md#compatibilidad-con-e1)
   para esa fecha; repetir la confirmación en producción justo antes del
   despliegue. Las retiradas de campeonatos futuros se registran por el flujo
   trazable, preservando resultados genuinos. Verificar evidencias,
   calendarios y rankings después de cada operación.
   ###### Dependencias de G0.5d

   G0.5d tiene tres subbloques:

   - **G0.5d.2, implementado localmente:** [admisión, comando y generador](05-testing.md#g05d2--procedimiento-de-migración-remota);
   - **G0.5d.3, completado localmente:** [compatibilidad](05-testing.md#g05d3--compatibilidad-del-procedimiento-remoto)
     con MariaDB 11.4.12, permisos, backup con triggers y recuperación;
   - **G0.5d.4, completado localmente:** [regresión integral y candidato](05-testing.md#g05d4--validación-definitiva-y-candidato)
     y [runbook canónico](27-production-readiness-and-deployment-runbook.md#migraciones-de-retiradas-withdrawalsmigrate).

   **G0.5e, completado el 2026-12-25:** [migración y aceptación en staging](05-testing.md#g05e--migración-y-aceptación-en-staging),
   GO de nivel 3.

   **G0.5f, completado el 2026-12-25:** [despliegue y cierre en producción](05-testing.md#g05f--despliegue-y-cierre-en-producción),
   GO de nivel 4. **G0.5 queda cerrado.**

   ###### Pendientes tras G0.5f

   Ninguno está autorizado ni bloquea producción.

   - **Decisiones de producto:** DE-1, DR-1, DE-2, DM-1 y DM-3, sin cambios.
   - **Mejoras de administración:** [UX-1 y UX-2](#mejoras-de-administración-detectadas-en-staging).
   - **Rankings:** [precisión fija](#precisión-fija-en-puntuaciones-ponderadas) y
     cobertura de temporada e histórico, que no tienen orden de acumulación explícito
     ni figuran en la sonda.
   - **Evidencias de producción:** falta el manifiesto final y la protección de los
     archivos.
   - **Entorno local habitual:** su restauración (punto 5).
   - **Copias temporales, copia original y `galotxas-g05c`:** su retirada posterior.
     No se elimina nada automáticamente.
   - **Permisos locales:** unos 510 archivos de la copia de trabajo quedaron en `0600`,
     probablemente por el `umask 077` de la ventana. Git no lo registra. Hay que
     restaurarlos; mientras tanto, los scripts afectados se lanzan con `bash`.
5. **Entorno local habitual único, posterior al cierre de G0.5.** Evaluar y,
   si procede, ejecutar la consolidación de un solo entorno local con datos
   representativos de producción. Exige copia de seguridad previa del entorno
   habitual y autorización expresa. La excepción de anonimización de G0.5c no
   se extiende a ese entorno permanente: el tratamiento de los datos requiere
   su propia decisión.

##### Simplificación futura de reportes de resultado

**Cerrada: desplegada en producción el 2026-12-26** con `9dcc672`.

Decisión de producto aprobada el 2026-12-14 para un bloque posterior al cierre
de retiradas.

- **R0, análisis:** cerrado con GO y decisiones D1–D9 aprobadas.
- **R1, backend, API y trazabilidad:** cerrado y aprobado el 2026-12-26
  (`80f3ebf`). [ADR-064](07-decisions.md) y
  [validación](05-testing.md#r1--validación-directa-de-resultados).
- **R2, frontend:** cerrado y aprobado el 2026-12-26 (`66a3197`). Consume el
  [contrato de R1](03-api-contract.md) y es compatible con el backend anterior.
  [Validación](05-testing.md#r2--frontend-de-la-validación-directa).
- **R3, aceptación funcional local:** satisfactoria el 2026-12-26 (`2826b8e`), con dos ajustes
  menores de UX: visibilidad de «Comunicar discrepancia» y un único aviso de estado.
  [Registro](05-testing.md#r3--aceptación-funcional-local).
- **Publicación:** completada en staging y producción el 2026-12-26.
  [Registro](05-testing.md#r5--publicación-y-cierre).
- **Auditoría global:** GO, realizada después del despliegue.
  [Dictamen y defectos no bloqueantes](05-testing.md#auditoría-global-retrospectiva).
- **Deuda técnica, resuelta el 2026-12-27:** los specs E2E `cms-navigation`, `profile-photo` y
  `sponsors` se pusieron al día en [6.D-G1](05-testing.md#6d-g1--regresión-integral-previa-a-la-auditoría).

No se avisa al rival de un resultado validado: queda fuera de R1 (D4).

Condiciones aprobadas:

El resultado introducido por un único jugador autorizado de cualquiera de los
lados, incluidos los miembros autorizados de una pareja de dobles, podrá
quedar validado sin confirmación del contrario. El bloque deberá:

- mantener autenticación, pertenencia al partido y validación deportiva del
  tanteo;
- conservar la autoría real y las revisiones append-only, sin atribuir al
  contrario una confirmación inexistente;
- integrarse con rankings, oficialización, retirada y la frontera E4;
- conservar la rectificación administrativa y ofrecer una vía de reclamación
  al participante afectado para resolver discrepancias posteriores;
- definir el tratamiento de reportes pendientes y conflictos legacy;
- adaptar API, Blade y React cuando corresponda.

Validar un partido no equivale a oficializar una versión de Liga o Copa.

##### Mejoras de administración detectadas en staging

Registradas al cerrar G0.5e, el 2026-12-25. **No bloquean G0.5f** y quedan para un
bloque posterior.

**UX-1. Resolver incidencias desde la retirada de Liga.** Hoy hay que volver al panel
de retiradas y escribir otra vez el motivo. La mejora debe:

- permitir resolver las distintas incidencias desde la misma previsualización;
- conservar el motivo de la retirada;
- actualizar la previsualización después de cada resolución;
- mantener operaciones auditables y la protección frente a cambios concurrentes.

**UX-2. Mensaje de contraseña demasiado corta.** En la administración de usuarios
aparece el texto «minstring». Debe mostrarse un mensaje como «La contraseña debe
contener al menos X caracteres», con X tomado de la regla efectiva de validación,
definida en `StoreUserRequest` y `UpdateUserRequest`. No cambia la política de
contraseñas.

##### Precisión fija en puntuaciones ponderadas

Mejora futura independiente, registrada el 2026-12-25 por la
[incidencia de G0.5f](05-testing.md#g05f--estabilidad-del-ranking-de-campeonato). **Sin
aprobar ni implementar.**

Los rankings agregados suman puntos ponderados en coma flotante, así que un empate
exacto puede decidirse por el redondeo. Evaluar una aritmética de precisión fija que:

- cubra campeonato, temporada e histórico con el mismo criterio;
- haga que el resultado no dependa del orden de los partidos;
- mantenga el reparto base, los pesos de dobles y los multiplicadores de nivel;
- **conserve los resultados históricos**: puede cambiar posiciones ya publicadas, y
  hay que medirlo y decidirlo antes. Los resultados oficiales no se recalculan.

El diagnóstico M4.3 encontró en staging un caso real: dos jugadores empatados a 19,2 puntos exactos, separados por el error de la suma.
[ADR-070](07-decisions.md#adr-070--redondeo-de-presentación-en-los-rankings-agregados) solo corrige la presentación, no este orden.

#### 5.7-F — Contrato implementado y cierre productivo

Los commits funcionales son F1 `ace03f4`, F2 `343ee8f`, F3 `0d4e367`,
F4 `a8e0f37` y F5 `276636b`. `50bca1e` aisló tests de pistas;
`c8e4c26` alineó exclusivamente fixtures de imágenes con la clasificación
obligatoria, sin cambiar producción.

- Ocupación global de una hora entre categorías, campeonatos y temporadas:
  `scheduled`, `submitted`, `under_review`, `validated` ocupan;
  `postponed`/`cancelled` liberan. Nuevas adquisiciones/movimientos exigen
  HH:00:00; legacy aislado no canónico se preserva. Aplicación detecta
  intervalos solapados y MariaDB protege el slot exacto con
  `game_matches_venue_occupancy_unique` sobre
  `(venue_id, scheduled_date, occupancy_guard)`.
- `court_number` positivo y único, y `age_group=open|youth`, permanecen
  nullable para legacy, sin inferencia ni backfill. Admin exige metadatos
  explícitos al crear/editar. Los planificadores sólo usan pistas numeradas 1–6.
- Liga: una operación por Championship, todas sus categorías con 2–10 entradas
  aprobadas, round-robin y descansos sin placeholders, una ronda por fin de
  semana, viernes/sábado 17/18/19/20. Reserva los últimos dos anclajes viernes
  inclusivos de la ventana para Copa. Asignación global determinista de coste
  mínimo; pista 6 sólo overflow con prioridad estructural. Primera masculina
  abierta de nivel 1: singles sólo 4/5, doubles sólo 1; ninguna otra categoría
  usa 1. Regeneración atómica únicamente de Liga programada sin historia,
  resultados, informes, reprogramaciones, oficialidad histórica ni Copa dependiente.
- Copa continúa por Category desde el ranking (1v4, 2v3). Semifinales el primer
  viernes reservado 17/18/19/20; tercer puesto el segundo a las 17. Final
  juvenil/abierta mixta 18, abierta femenina 19, abierta masculina 20.
  Primera masculina sólo en la Final: singles pista 4, doubles pista 1;
  semifinales/tercer puesto usan 2–5 y 6 overflow. Finales requieren ambas
  semifinales validadas y sin empate. Se conserva historia y oficialidad.

Regresión local final: **2047 PASS / 19457 aserciones / 159,86 s**.
Staging aceptó tres escenarios sintéticos privados: saturación singles
(360 partidos, 72 rondas, regeneración determinista), Copa singles y doubles;
cero colisiones. F2/F3 se aplicaron selectivamente, la identidad de pistas fue
asignada por una persona, y F1 se aplicó en batch 14 tras preflight limpio.
Una colisión DB directa fue rechazada con 1062 por el índice nombrado sin
cambiar las 459 filas. El dataset `STAGING-F57` se eliminó por completo;
la asignación de números a pistas reales se retuvo. Evidencia detallada en
[05-testing.md](05-testing.md#57-f--ocupación-global-y-planificación-producción-pass--closed).

**Producción completada; 5.7-F CLOSED / PASS.** Bajo mantenimiento persistente
y congelación continua de writers se aplicaron F2 (batch 9) y F3 (batch 10),
clasificación humana explícita, remediación autorizada de exactamente dos
informes legacy y regeneración mediante `GenerateLeagueScheduleService`.
La auditoría registró 69 rondas / 311 partidos programados y cero colisiones,
inicios inválidos o incumplimientos de pistas. El preflight final tuvo sus
cuatro conteos en cero y F1 se aplicó por path exacto (batch 11). El probe DB
operacional revertido fue rechazado con SQLSTATE 23000/1062 por el índice
nombrado, sin cambiar las 311 filas. Se levantó mantenimiento y la aceptación
humana fue PASS; el resultado descartado se reintrodujo por el workflow normal.
Detalle en testing y procedimiento seguro reutilizable en
[el runbook](27-production-readiness-and-deployment-runbook.md#57-f--rollout-selectivo-de-ocupación-y-metadatos).
**5.7-J CLOSED / PASS** (J1, J2, J3 y J4 CLOSED / PASS; staging y producción con sesión SPA y Bearer legacy `false/false`, 0 PAT de usuario). El siguiente bloque canónico es **5.7-G**.
El orden restante es G → H → D → Q1. F no absorbe unicidad del nombre
de Venue (H), normalización `Round.phase/stage` (G) ni UI React (D).

#### Gates pendientes de producto, dominio y arquitectura

No se implementarán hasta recibir una decisión explícita:

- edición avanzada/completa de perfil y semántica de sus campos;
- resumen directo de equipo;
- borrado, archivo o soft delete de datos competitivos fuera de E6 y del
  archivo de categorías DM-2;
- resultados sin tanteo por walkover, abandono o descalificación;
- terminología o política de `official_ranking`;
- cancelación, rechazo, expiración o corrección de reprogramaciones;
- rectificación administrativa de reportes, modelo de evento de auditoría y
  obligatoriedad del motivo de resolución de conflicto;
- retirada compatible de `SeasonResource.slug`;
- reglas exactas de identidad/duplicado de `CategoryEntry` (decididas y aplicadas en 5.7-E, cerrado);
- normalización y case-sensitivity del nombre de pista;
- identidad privada de participantes y trato de la identidad de menores en
  contextos autenticados (`ParticipantMatchResource`).

El vaciado explícito de campos nullable del perfil se conserva como defecto
pequeño conocido, pero queda dentro de la gate de perfil mientras no se pruebe
un impacto superior de privacidad o corrección.

#### Deuda no bloqueante de 5.7

No son requisitos para cerrar el tranche P1/P2: las 23 incidencias actuales de
Pint, una matriz de navegadores sin defecto concreto, expansión genérica de
smoke, OpenAPI, normalización genérica de envelopes, limpieza del árbol frontend
no usado, división de `Dashboard.jsx` y mantenimiento general. 5.7-C confirmó
que no era necesario dividir `Api\V1\MatchController` para mantener sus
fronteras de seguridad y validación; el split genérico permanece P3 no bloqueante.
No existirá una fase genérica de “limpiarlo todo”.

#### Límites de propiedad

Permanecen fuera de 5.7: Knowledge (5.1), navegación/páginas y rutas de
compatibilidad (5.4), Manual (5.2), Escuela (5.3), Liquid Glass y las superficies
oscuras heredadas de competición (5.6), dark mode (6.G), Valenciano/i18n (6.H)
y notificaciones/correo general (6.D). Un APPLY/backfill responsive productivo
futuro es operación autorizada sobre P1.D cerrado, no deuda de implementación.

### 6. 5.1 — Consolidación restante de Knowledge

Toda ampliación respetará la gate i18n: castellano canónico y traducción
valenciana vinculada. No es necesario implementar primero todo 6.H, pero no se
adoptarán estructuras que hagan inviable ese modelo.

### 7. 5.4 — Arquitectura final de navegación y páginas

Consolidará páginas y navegación pública todavía pendientes. Será compatible
con la futura rama `/va/`, pero no introducirá el selector de idioma salvo que
6.H se adelante mediante decisión explícita.

### 8. 5.2 — Evolución del Manual interactivo

El Manual ya existe y no se reconstruirá desde cero. Evolucionarán experiencia,
contenido y multimedia sobre la arquitectura Knowledge vigente, preservando
desde el diseño el futuro contrato bilingüe.

### 9. 5.3 — Evolución de Escuela de Galotxas

Escuela ya dispone de dominio, administración y experiencia pública
significativa. El bloque evolucionará el sistema existente; no se tratará como
una sección nueva.

### 10. 5.6 — Sistema visual Liquid Glass

Aplicará ADR-047 y `frontend/FRONTEND_STYLE.md` desde la rama
`feature/liquid-glass`, con piloto previo en Home/Navbar/hero,
Competición/clasificación y Mi Panel/navegación móvil. No tocará `/admin` y no
implementará dark antes de que exista aceptación humana de la dirección Light.

### 11. 6.G — Dark mode

Se construirá sobre los tokens consolidados por 5.6. Ofrecerá exactamente
`system`, `light` y `dark`, sólo en React. El panel Blade continuará sin cambios.

### 12. 6.H — Valenciano / i18n

Implementará ADR-046 en el frontend React. `/admin` seguirá en castellano, sin
selector y sin rediseño. Antes de fijar tablas, contratos o proyecciones se
auditarán UI, rutas, CMS, Noticias, Knowledge, Legal y SEO para servir
traducciones vinculadas sin duplicar fuentes.

### 13. 6.D — Sistema general de correo y notificaciones

**Estado: CERRADO el 2026-12-28. 6.D.3 y 6.D.4 desplegados en producción con `fc64be7` y aceptados por Roberto**
([evidencias](05-testing.md#6d-g8--despliegue-en-producción-y-cierre-de-6d)). Prioriza las
notificaciones internas de la aplicación. Las decisiones están en
[ADR-065](07-decisions.md#adr-065--sistema-de-notificaciones-interno-progresivo-y-separado-por-canales)
y el alcance funcional en el [documento 43](43-notifications-strategy.md).

No queda ninguna fase activa. Lo aplazado requiere su propia autorización de inicio. Fases completadas:

1. **6.D.1 — Consolidación documental:** cerrada el 2026-12-26.
2. **6.D.2 — Auditoría técnica y de privacidad:** cerrada el 2026-12-27, con las
   [decisiones aprobadas](43-notifications-strategy.md#1211-decisiones-aprobadas).
3. **6.D.3 — Notificaciones privadas internas:**
   - **6.D.3-a:** núcleo, avisos de resultados y API personal. Implementado y
     [validado en local](05-testing.md#6d3-a--núcleo-de-notificaciones) el 2026-12-27.
     Aceptado.
   - **6.D.3-b:** restantes acontecimientos privados aprobados y limpieza manual.
     Implementado y [validado en local](05-testing.md#6d3-b--acontecimientos-privados-y-retención)
     el 2026-12-27. Aceptado.
   - **6.D.3-c:** campana, contador, panel, historial personal y acceso a partidos propios
     no públicos. Implementado y
     [validado en local](05-testing.md#6d3-c--interfaz-de-notificaciones-y-partidos-propios)
     el 2026-12-27. Aceptado.
   - **6.D.3-d:** aislamiento entre cuentas y cierre del bloque privado, con la
     [validación funcional](05-testing.md#6d3-d--consolidación-de-notificaciones-privadas)
     de Roberto, el 2026-12-27. Aceptado.
4. **6.D.4 — Notificaciones generales internas** (antes, «públicas»)**:**
   - **6.D.4-a:** novedades públicas, backend, con la fecha de publicación de
     campeonatos y categorías (H6). Implementado y
     [validado en local](05-testing.md#6d4-a--novedades-públicas-backend) el 2026-12-27.
     Aceptado.
   - **6.D.4-b:** acceso reservado a cuentas activas, por
     [rectificación aprobada](07-decisions.md#adr-065--sistema-de-notificaciones-interno-progresivo-y-separado-por-canales),
     y sección «Novedades del club» en la campana. Implementado y
     [validado en local](05-testing.md#6d4-b--notificaciones-generales-en-la-campana) el
     2026-12-27. Aceptado, con validación funcional de Roberto.
   - **6.D.4-c:** indicador de novedades generales pendientes, con una referencia de consulta
     por cuenta. Surge de esa validación. Implementado y
     [validado en local](05-testing.md#6d4-c--indicador-de-novedades-pendientes) el 2026-12-27.
     Aceptado, con validación funcional de Roberto.

**Requisito obligatorio antes de la auditoría global y de integrar en `develop`:**
la [asociación entre peticiones y sesión](#asociación-entre-peticiones-y-sesión-del-cliente) está
corregida en AUTH-1, aceptado, y ampliada en AUTH-2, aceptado provisionalmente.

**Requisito previo a producción, cumplido:** Roberto ratificó, en representación del Club, los criterios de bases
jurídicas (J1), retención (J2), menores y política `1.3.0` (J3), sin revisión jurídica profesional.

#### Ampliaciones de notificaciones aplazadas

Sin fase ni fecha. Sustituyen a las antiguas 6.D.5 y 6.D.6, retiradas del plan
activo:

- recordatorios programados de partidas;
- Web Push;
- cambios de fecha o pista hechos por la organización;
- movimientos de ranking, resúmenes competitivos y otros hitos.

#### Privacidad de las notificaciones, pendientes

Cuestiones independientes, sin fase ni fecha. Las dos primeras son
[limitaciones que deben resolverse](43-notifications-strategy.md#limitaciones-de-privacidad-que-deben-resolverse):

- un mecanismo para cumplir una oposición procedente a las novedades o a los avisos de retirada;
- el nombre automático de las parejas, que puede publicar el nombre y los apellidos de un menor sin autorización;
- la gestión de cuentas de menores: edad desconocida, menores de 14 años y papel de sus representantes;
- preferencias y desactivación selectiva de notificaciones, como posible mejora.

**Revisión futura independiente.** Roberto tiene previsto un bloque específico de seguridad, privacidad, cumplimiento
legal y gestión del consentimiento de cookies. Sin alcance cerrado, fecha ni inicio autorizado.

#### Notificaciones y 5.7-D

Los avisos de solicitud y confirmación de reprogramación se incorporarán con la
evolución de 5.7-D, cuyo backend cerró 5.7-C. Ahora no se implementa ningún
mecanismo específico. Antes de implementar completamente 5.7-D, Roberto evaluará:

- la utilidad real para los jugadores y su adopción;
- la experiencia de usuario, el flujo de propuesta y confirmación y la
  interacción requerida;
- el riesgo de reproducir las fricciones del anterior sistema de confirmación de
  resultados.

#### Zona horaria de los plazos de inscripción

Defecto separado, detectado en 6.D.2 y sin corregir. Las fechas de inicio y fin de
inscripción se introducen sin zona y se interpretan en UTC, por lo que el plazo
cambia una o dos horas después de la hora de Madrid prevista. Debe resolverse antes
de introducir avisos que dependan de esos plazos. Por eso 6.D.4-a no anuncia aperturas
ni cierres de inscripción.

Intervención necesaria, en un bloque propio:

1. **Entrada:** interpretar los dos campos del formulario como hora de `Europe/Madrid` y
   guardarlos en UTC, en la validación compartida por Blade y la API administrativa. Definir
   qué ocurre con las horas inexistentes o repetidas de los cambios de hora, y si la API
   acepta fechas con desplazamiento explícito. La comparación entre inicio y fin debe hacerse
   ya convertida.
2. **Presentación:** mostrar en hora de Madrid el valor del formulario y el periodo del panel.
   Si no se cambia a la vez que la entrada, cada edición desplazaría el plazo.
3. **Lectura:** `registrationIsOpen()` compara instantes y no necesita cambios. La API ya
   publica la fecha en UTC con su zona.
4. **Datos existentes:** los valores guardados son la hora de Madrid escrita como si fuera UTC.
   Conservarlos sin convertir mantiene el instante real de cierre, pero muestra una o dos horas
   más. Convertirlos corrige la intención, pero adelanta plazos vigentes y podría cerrar uno
   abierto. Hay que inventariarlos y decidir, sin repetir la conversión.
5. **Límite técnico:** `Championship.php` está en la huella de `ScheduleGenerationPrerequisites`.
   Cambiar el modelo, por ejemplo el texto del periodo, exige revisar esa guarda.

#### Asociación entre peticiones y sesión del cliente

**AUTH-1, implementado y [validado en local](05-testing.md#auth-1--aislamiento-de-peticiones-por-sesión)
el 2026-12-27.** Aceptado, con validación manual de Roberto. Era obligatorio antes de la auditoría global y de la
integración en `develop`. Decisión en
[ADR-067](07-decisions.md#adr-067--peticiones-ligadas-a-su-sesión-y-sin-reintentos-automáticos).
Corrige tres defectos del cliente HTTP de React:

- un `401` tardío de una sesión anterior podía invalidar la sesión nueva;
- el reintento tras un `419` podía ejecutar una escritura con una identidad distinta;
- en `TournamentDetail.jsx`, una operación pendiente de una sesión de la cuenta A podía afectar a
  una sesión posterior de la misma cuenta A, tras pasar por B. El identificador de la cuenta no
  equivale al de la sesión.

#### Hallazgos de la auditoría 6.D-G2

Dictamen original NO-GO sobre `15fe500`. La
[descripción, las pruebas de cierre y las evidencias exigibles](05-testing.md#6d-g2--auditoría-global-independiente) están en
el registro de la auditoría. Estado posterior a
[6.D-G3](05-testing.md#6d-g3--resolución-de-hallazgos), aceptado, y verificado en
[6.D-G4](05-testing.md#6d-g4--validación-integral-definitiva), con las decisiones de
[6.D-G7](05-testing.md#6d-g7--cierre-de-staging-y-preparación-de-producción) y el despliegue de
[6.D-G8](05-testing.md#6d-g8--despliegue-en-producción-y-cierre-de-6d):

| Hallazgo | Estado | Cuándo |
|---|---|---|
| G2-B1, bloqueante | Corregido en [AUTH-2](05-testing.md#auth-2--token-propio-para-entrar-y-registrarse), aceptado provisionalmente | — |
| G2-N3, continuaciones obsoletas | Corregido en AUTH-2 | — |
| G2-N1, primera fecha de lectura | Corregido en 6.D-G3 | — |
| G2-N4, indicador ante una confirmación obsoleta | Corregido en 6.D-G3 | — |
| G2-N6, destinatarios de generaciones consecutivas | Corregido en 6.D-G3 | — |
| G2-N2, primera publicación concurrente | Evaluado y corregido en 6.D-G3, sin cambiar guardas ni invertir órdenes de bloqueo | — |
| G2-N5, solicitud tras reasignar un jugador | **Aplazado, no corregido.** Aceptado por Roberto como mejora futura independiente de Mi Panel | Sin fecha |
| Riesgo residual de lecturas entre sesiones | **Aceptado por Roberto** para esta versión, [no corregido](43-notifications-strategy.md#1223-cierre-previo-a-producción). Ratificado en representación del Club. Deuda técnica | Sin fecha |
| G2-P1, esquema antes del tráfico | Cerrado en el despliegue | — |
| G2-P2, recuperación compatible con los datos | Cerrado con el límite escrito: hacia delante desde la reapertura | — |
| G2-P3, fotos y CORS por entorno | Plantilla de aceptación corregida en 6.D-G3. Aceptación general en producción, sin evidencia específica de driver, foto ni CORS real | Comprobación recomendada, sin fecha |
| G2-P4, validación jurídica J1 a J3 | [Criterios R1 a R5](43-notifications-strategy.md#1210-privacidad) ratificados por Roberto en representación del Club, sin revisión jurídica profesional | — |

La regresión integral de backend y la E2E completa se han repetido en 6.D-G4 sobre `4ca6f55`, en verde.

#### Correo aplazado

El orden anterior de 6.D incluía estas funciones de correo. Quedan aplazadas,
sin fase ni fecha:

- verificación de registro y bienvenida;
- confirmación de participación por correo;
- newsletter.

El correo operativo existente se conserva. Resend sigue siendo la
infraestructura de entrega para cuando se retome, sin que ello equivalga a un
sistema funcional completo.

### 14. N — Editor de noticias por bloques

**Estado: CERRADO el 2026-12-30. Desplegado en producción con `52857f3` y aceptado por Roberto en staging y producción.**
[Evidencias y límites del cierre](05-testing.md#n43-y-n44--despliegue-aceptación-y-cierre).
Bloque aprobado por Roberto fuera del orden del 2026-08-29. Las decisiones están en
[ADR-068](07-decisions.md#adr-068--noticias-por-bloques-y-open-graph-en-el-html-inicial).

**Alcance:** encabezado H2–H4, texto enriquecido, imagen, galería, lista, botón y documento enlazado. Solo
para noticias nuevas. Las existentes permanecen intactas, con su formato, su edición y sus reglas actuales.

1. **N1 — Persistencia, multimedia y editor Blade (cerrado):**
   - migración aditiva: formato y versión de edición en `news_articles`, y las tablas `news_blocks` y
     `news_article_images`;
   - guardado atómico, validación por tipo y proyección de los bloques en `body`;
   - imágenes interiores que se añaden, sustituyen y retiran también en noticias publicadas, con limpieza de
     las que queden sin uso;
   - alta reducida que crea el borrador y abre el editor. Las noticias tradicionales conservan su formulario;
   - pruebas: noticias existentes sin cambios, proyección con y sin texto, tipos y límites, enlaces y
     texto hostiles, guardado desfasado, imágenes ajenas o sin derechos, edición de imágenes en una noticia
     publicada, compensación y limpieza, y novedades sin duplicados.
2. **N2 — API, React y compatibilidad (cerrado):**
   - `content_format` y `blocks` en el detalle, con `body` siempre presente. Home y el listado no cambian;
   - rutas de imagen interior condicionadas a la publicación efectiva y al uso en la noticia;
   - representación React de ambos formatos;
   - pruebas: contrato de ambos formatos, 404 de imágenes pendientes o no públicas, bloques desconocidos y E2E.
3. **N3 — Open Graph y previsualizaciones (cerrado):**
   - etiquetas generales con la fotografía hero en `index.html` y específicas para cada noticia;
   - versión JPEG de la portada para redes;
   - vista previa del último contenido guardado y previsualización social orientativa en Blade;
   - pruebas: HTML inicial sin JavaScript, escapado, API caída o lenta y navegación entre rutas.
4. **N4 — Cierre (cerrado):**
   - **N4.1:** [regresión integral y dependencias](05-testing.md#n41--regresión-integral-y-dependencias);
   - **N4.2:** auditoría global independiente, con cuatro hallazgos
     [corregidos en N4.2.1](05-testing.md#n421--corrección-de-los-hallazgos-de-la-auditoría), confirmados en N4.2.2 y con la
     [regresión final](05-testing.md#n42--regresión-final-y-cierre) en verde;
   - **N4.3:** integración en `develop` (`3ff2693`) y `main` (`52857f3`), y aceptación de staging y producción;
   - **N4.4:** cierre documental.

**Decidido por Roberto para N3 (2026-12-29):** la imagen general es la fotografía hero de Home, y las páginas que no son
noticias comparten el título y la descripción generales del Club.

**Vuelta atrás:** en una versión anterior, las noticias por bloques se verían como texto. Mientras dure, no editarlas ni
eliminarlas desde el panel, y no revertir la migración.

**Pendiente tras el cierre, sin bloque ni fecha:**

- acreditar de forma específica el [middleware en Vercel](27-production-readiness-and-deployment-runbook.md#comprobación-de-open-graph-en-vercel),
  la entrega de imágenes desde S3 real y las vistas previas en WhatsApp y Facebook;
- probar el editor y la web en otros navegadores y con un lector de pantalla.

**Fuera de alcance:** rediseño del CMS, conversión de noticias, biblioteca multimedia, subida de documentos,
autoguardado, historial, colaboración, columnas, SSR general y remediación SEO general. El diagnóstico de
Ahrefs está cerrado: Health Score 100, con 488 de 490 URLs sin errores.

### 15. Mantenimiento tecnológico

**Bloque cerrado. Desplegado en producción y aceptado por Roberto el 2026-12-31,** con `53f3cc2`: PHP 8.5.14 y Laravel 12.78.0.
Decisiones: [ADR-069](07-decisions.md#adr-069--mantenimiento-tecnológico-php-85-y-plataforma-de-construcción) y [ADR-070](07-decisions.md#adr-070--redondeo-de-presentación-en-los-rankings-agregados).

| Checkpoint | Alcance | Estado |
| --- | --- | --- |
| M0 y M1 | Análisis y decisiones | Completados |
| M2.1 | PHP 8.5.14, Composer 2.11.4 y construcción de imágenes, con las dependencias y el código sin cambios | Aceptado y consolidado en `dfe21ca` ([evidencias](05-testing.md#m21--php-85-y-plataforma-de-construcción)) |
| M2.2 | Laravel 12.78.0, con las huellas de calendario originales | Aceptado y consolidado en `ec16e8b` ([evidencias](05-testing.md#m22--laravel-12780)) |
| M3 | Sustitución individual de las dos huellas, revalidación de E6 y regresión integral | Aceptado y consolidado en `dd7395f` ([evidencias](05-testing.md#m3--revalidación-de-e6-y-regresión-integral)) |
| M4.1 | Auditoría independiente | GO, sin hallazgos bloqueantes |
| M4.2 | Primer despliegue en staging | Desplegado con `c7ec0b6`. Detectado un cambio de redondeo |
| M4.3-R | Diagnóstico y corrección del redondeo | Aceptado y consolidado en `49b509a` ([evidencias](05-testing.md#m4--auditoría-staging-y-corrección-del-redondeo)) |
| M4.3 | Segundo despliegue en staging (`175651d`) y aceptación, con D01–D10 | Cerrado. PASS y GO para preparar M5 ([evidencias](05-testing.md#m43--aceptación-funcional-en-staging)) |
| M5 | Producción, con copia verificada y medición de latencia antes y después | Desplegado con `53f3cc2`. Aceptado ([evidencias](05-testing.md#m5--producción-y-cierre-del-mantenimiento)) |

#### Seguimiento tras el cierre

Comprobaciones no bloqueantes. Ninguna reabre el bloque.

- **2027-01-01:** revisar los registros de producción. La aceptación solo cubre seis minutos y 245 peticiones.
- **2027-01-01, 04:00 CET:** confirmar que la siguiente copia automática termina bien. Será la primera con la versión nueva en servicio.

#### Mantenimiento posterior

Cada punto es independiente. Solo está decidida la revisión mensual; el resto está sin autorizar.

- **Laravel 13:** evaluarlo durante enero de 2027, como mantenimiento propio. Laravel 12 deja de recibir correcciones de seguridad el 2027-02-24, y
  actualizarlo exige [reauditar las guardas de calendario](02-architecture.md#12-gestión-de-dependencias).
- **Imágenes, digests y dependencias:** [revisión mensual](27-production-readiness-and-deployment-runbook.md#revisión-mensual-de-imágenes-y-dependencias), y
  también ante avisos de seguridad relevantes. Incluye la versión efectiva de MariaDB en Railway. No implica actualizaciones automáticas.
- **Cuentas de prueba antiguas en staging:** 28 anteriores a M4 siguen activas, sin sesiones ni rol de administrador. Valorar desactivarlas desde el panel. No
  borrar por SQL los datos `[M4-1]`.

#### Deuda técnica del mantenimiento

No bloqueante. H01, H02, H03 y H06 proceden de la auditoría M4.1.

- **H01:** un exponente extremo en la edad de un nivel escolar responde `500` en vez de un error de validación, al crear o al editar. No
  escribe. La actualización de Laravel evita el cálculo desproporcionado, pero puede haber introducido este `500`.
- **H02:** crear un equipo sin enviar el campo `name` responde `500` y no guarda nada. Es anterior al bloque, y el formulario siempre lo envía.
- **H03:** si la guarda de calendario rechaza un alta o una baja, `CategoryRegistrationController`, `CategoryTeamController` y la API de
  inscripciones responden `500` en vez de un mensaje controlado, como el que ya da la generación. No escriben nada. Puede reaparecer si
  cambia un archivo protegido, por ejemplo al actualizar Laravel, o si falla otro requisito del entorno.
- **H06:** `backend/.dockerignore` no excluye los medios locales, las cachés ni otros archivos ignorados por Git. Hasta corregirlo,
  construir solo [desde una copia limpia](27-production-readiness-and-deployment-runbook.md#construcción-de-la-imagen-y-requisitos-de-plataforma).
- **Consultas del detalle de categoría en el panel:** crecen con los partidos, 641 con 49 en producción. Allí tardaba alrededor de 1 s, medido dentro
  del contenedor; en staging, hasta 26 s. Valorar agrupar las lecturas en el [bloque de rendimiento](#17-rendimiento-general), porque pasan por las
  comprobaciones de escritura y retirada.
- **Latencia irregular en staging:** entre 4 y 225 ms por consulta, [sin causa demostrada](05-testing.md#observaciones-de-la-aceptación). No aparece en
  [producción](05-testing.md#rendimiento).
- **Puntuaciones y empates exactos:** el orden puede depender de la suma en coma flotante. Está en
  [precisión fija](#precisión-fija-en-puntuaciones-ponderadas).
- **Doble redondeo en React:** la media por partido puede diferir en una centésima del panel a partir de 50 partidos por jugador. El máximo actual en
  producción es 11.
- **HSTS:** la API no lo envía, tampoco antes del bloque. La web sí. Sigue
  [aplazado](27-production-readiness-and-deployment-runbook.md#riesgos-y-trabajo-post-mvp).
- **`X-Forwarded-Prefix`:** Railway lo deja pasar. [Aceptado provisionalmente](05-testing.md#infraestructura-medios-y-rankings).
- **Cobertura:** el alta admitida por API en una categoría con calendario está acreditada en local, no en staging. Es una inscripción, no la creación de una
  cuenta.

### 16. A1 — Archivo de categorías con reportes ya resueltos

**Bloque cerrado. Desplegado en producción y aceptado por Roberto el 2026-12-31,** con `5d0f4ab`. Corrección independiente del mantenimiento tecnológico.

El archivo tomaba por pendientes los reportes históricos de partidos ya validados y bloqueaba siete categorías de producción. El cambio se limita a ese
criterio, sin migraciones ni cambios en los datos. [Defecto, pruebas y límites](05-testing.md#a1--archivo-de-categorías-con-reportes-ya-resueltos).

- **A2, aceptación en staging:** PASS, con `764fb2e`. [Evidencias y nivel de acreditación](05-testing.md#a2--aceptación-del-archivo-de-categorías-en-staging).
- **A3, producción:** PASS. Roberto archivó desde el panel las ocho categorías que seguían activas, así que las nueve están archivadas. Solo cambiaron
  `archived_at` y los eventos de archivo. [Evidencias y límites](05-testing.md#a3--producción-y-cierre-del-archivo-de-categorías).

Sin trabajo pendiente en este bloque. La copia automática del 2027-01-01, ya prevista en el [seguimiento](#seguimiento-tras-el-cierre), debería ser la primera
que incluya las nueve categorías archivadas.

### 17. Rendimiento general

**Pendiente. Sin iniciar ni autorizar.** Bloque independiente, con una auditoría arquitectónica y optimizaciones ordenadas por prioridad.

- **Observación de partida, sin diagnosticar:** Roberto percibe entre 3 y 5 segundos desde que pulsa «Ver» hasta que aparece el detalle de una categoría en el
  panel. No se atribuye a A1 ni es una [regresión acreditada](05-testing.md#observación-de-rendimiento).
- **Referencia de M5:** 641 consultas con 49 partidos, y 0,80–0,84 s en las tres últimas muestras, [medidos dentro del contenedor](05-testing.md#rendimiento).
- **Relacionado:** las [consultas del detalle de categoría](#deuda-técnica-del-mantenimiento), que crecen con los partidos.

## Gates transversales

### Gate i18n

Cerrada arquitectónicamente el 2026-08-29, no implementada. Condiciona
Knowledge, navegación, CMS público, SEO, Manual y Escuela. Castellano es la
fuente; `/va/` será el prefijo valenciano y ADR-046 conserva el contrato.

### Gate visual

Cerrada arquitectónicamente el 2026-08-29, no implementada. Los valores finales
de blur, opacidad y sombra siguen sujetos al piloto. ADR-047 y
`frontend/FRONTEND_STYLE.md` conservan la decisión.

### Frontera de administración

El panel administrativo queda deliberadamente fuera de ambas gates:

```text
i18n frontend  → no traduce admin
Liquid Glass   → no rediseña admin
Dark mode      → no afecta admin
```

## Workflow obligatorio de cada bloque

El usuario y ChatGPT acuerdan el alcance. El agente implementa y valida en
local. El usuario y ChatGPT consolidan y publican el checkpoint en la rama
`feature/*` correspondiente. ChatGPT revisa directamente la rama publicada.
Reservar una auditoría global independiente para después de completar la
implementación y la validación local, antes de integrar. `develop` queda
reservada para integración y staging, y `main` para producción tras la
aceptación correspondiente. Los gates específicos de migración, despliegue y
operaciones irreversibles se conservan según su contrato.

---

# Backlog complementario post-MVP

Estas capacidades y deudas siguen siendo válidas, pero no sustituyen el orden
oficial anterior ni bloquean la release publicada. El hardening backend de
reprogramaciones quedó cerrado en 5.7-C y su UI permanece en 5.7-D; las
notificaciones pertenecen a 6.D y la edición
avanzada de perfil permanece tras una gate de producto; no se repiten aquí:

- pagos online;
- sugerencia o asignación automática de categoría;
- formularios públicos institucionales o de federación con privacidad y antispam;
- SEO y ordenación editorial avanzados del CMS;
- métricas y filtros administrativos avanzados;
- aplicación móvil y API administrativa consolidada;
- **Patrocinios Contextuales**: asociación de patrocinadores con campeonatos o pistas temporales, manteniendo la identidad física inmutable;
- **Perfil Público Deportivo**: ficha pública opcional (requiere autorización explícita e independiente para foto, alias y palmarés, fail-closed por defecto).
- **Borrado administrativo de páginas CMS**: borrado o retirada con política de integridad, referencias, bloques, navegación, SEO, URLs publicadas, posibles aliases y seguridad (trazabilidad, soft delete vs delete real).

---

# Deuda técnica conocida

## API y seguridad

- 5.7-B (CLOSED / PASS) minimizó los Resources de participante de `/me/matches`
  y `/me/calendar`; 5.7-C (CLOSED / PASS) cerró el hardening acotado de
  reprogramaciones, incluido su Resource y su limiter de escritura. La identidad
  privada de participantes y de menores conserva su gate de producto/privacidad;
- 5.7-J (CLOSED / PASS) retiró el Bearer durable en `localStorage`: React usa
  una cookie de sesión HttpOnly y el Bearer legacy está cerrado por defecto
  (ADR-061). Esto elimina la exposición a XSS causada específicamente por ese
  almacenamiento, sin pretender eliminar todo riesgo XSS/CSRF. Quedan fuera de J
  el prefijo `__Host-` de la cookie y la heurística same-site simple (ADR-059);
- **aislamiento de lecturas entre pestañas:** en un navegador compartido, una lectura puede mostrar datos de otra
  cuenta bajo la identidad anterior. Riesgo [aceptado, no corregido](43-notifications-strategy.md#1223-cierre-previo-a-producción).
  La solución prevista es vincular las respuestas privadas a la identidad que las pidió;
- **metadatos en una imagen pública:** `club-instalaciones.jpg` conserva EXIF con ubicación GPS, ya detectado en la
  [auditoría de privacidad](20-legal-privacy-and-cookies-readiness.md). Actuación independiente del bloque de
  Noticias, sin fecha: retirar los metadatos del archivo publicado y valorar su presencia en el historial de Git;
- normalización genérica de envelopes y OpenAPI son P3 no bloqueante y deberán
  dividirse por contratos concretos si se priorizan;
- `SeasonResource.slug`, la rectificación administrativa y el motivo de
  conflicto permanecen tras sus gates explícitas, no como implementación
  presumida.

## Competición y datos

- 5.7-A ya cerró la fecha estricta de administración; 5.7-E, F, G y H poseen
  respectivamente la integridad de `CategoryEntry`, la ocupación compartida,
  la normalización de rondas de Liga y la unicidad DB del nombre de pista;
- `official_ranking`, las cascadas destructivas y los resultados excepcionales
  sin tanteo permanecen tras gates de producto/dominio;
- la generación concurrente ya está serializada y no es deuda abierta;
- F ya implementa restricciones estructurales de pista por modalidad/nivel y
  clasificación de edad, con staging y producción PASS y cierre canónico;
  restricciones adicionales de actividad/elegibilidad no forman parte del bloque.

## Mantenibilidad

- La división de `Dashboard.jsx`, el árbol frontend no usado y el mantenimiento
  general son P3 no bloqueante. 5.7-C demostró que no era necesario dividir
  `Api\V1\MatchController` para preservar sus fronteras; un split genérico sigue
  siendo P3 y no bloquea el tranche.
- Las rutas/adaptadores de compatibilidad pertenecen a 5.4 y no se retiran en
  5.7.
- Railway Config-as-Code ya está representado y verificado en el repositorio;
  la estrategia DB forward-only ya está documentada. Ninguno es deuda de
  implementación abierta.
- Las limitaciones posteriores a P1.D siguen siendo condiciones operativas: el
  canary no acredita un backfill productivo completo y cualquier APPLY futuro
  exige autorización y gates nuevos. No reabren P1.D ni forman parte de 5.7.

## Calidad

- 5.7-Q1 posee el fallo del dropdown CMS identificado en la instantánea
  histórica 67/68. La auditoría de 5.7 sólo descubrió 69 tests Playwright en 13
  archivos; no los ejecutó ni acredita que pasen.
- `pint --test` informa actualmente 23 archivos no conformes; es P3 no
  bloqueante y no se mezclará con bloques funcionales.
- La suite backend no cabe en un único proceso PHPUnit con el límite oficial
  de 256 MB. En G0.5a, `Feature` alcanzó un pico de 242,5 MB. La regresión
  oficial es particionada desde el 2026-12-20
  ([regla](05-testing.md#regresión-backend-completa-por-particiones)).
  Reducir la huella de memoria de la suite es deuda no bloqueante. No se
  resuelve subiendo el límite ni cambiando el runner sin una decisión propia.
- Dos pruebas de concurrencia fallaron una vez en N4.1 y pasaron al repetir su partición: una por un salto del reloj, ya resuelto
  en el entorno local, y otra por un `GET_LOCK` sin causa demostrada
  ([registro](05-testing.md#fallos-del-primer-intento-de-feature-2)). Varias pruebas siguen usando plazos de reloj de pared.
  No bloquea.
- No se adopta una métrica porcentual genérica de cobertura ni una expansión
  genérica de smoke como deuda. Navegadores o escenarios nuevos exigirán un
  riesgo concreto que justifique su bloque.

---

# Fuera del alcance de este cierre

DOC-1, QA-MVP-1 y MVP-RC-1 no autorizan por sí solos:

- nuevas reglas deportivas;
- cambios globales del contrato API;
- migraciones de autenticación;
- nuevas entidades CMS avanzadas;
- refactors estructurales amplios;
- publicación automática del producto.

---

# Criterio de mantenimiento

Una capacidad solo pasa a “Completado” cuando existen implementación, validación razonable y documentación coherente. Las cifras de tests se mantienen como instantáneas fechadas en `05-testing.md`, no como objetivos inmutables del roadmap.
