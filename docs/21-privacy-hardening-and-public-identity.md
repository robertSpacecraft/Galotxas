# Endurecimiento de privacidad e identidad pública

## 1. Propósito

Este documento registra `PRIVACY-HARDENING-PUBLIC-IDENTITY-1`, la Fase 7D.2B.
Describe el contrato técnico aplicado antes de publicar textos legales o
activar Contacto. No constituye validación jurídica.

## 2. Alcance

El bloque minimiza la identidad deportiva anónima, elimina la persistencia del
perfil React, retira recursos remotos automáticos, reaudita almacenamiento y
añade pruebas backend, frontend y E2E.

## 3. Fuera de alcance

No se crean rutas ni enlaces legales, banner, consentimiento, proveedor de
correo, despliegue, contenido CMS, imágenes, cambios en Knowledge o activación
de Contacto. La migración de Bearer a cookies queda fuera de este bloque.

Seguimiento 7D.2C1: esa fase posterior crea la fuente `legal/`, tres rutas y
los enlaces de footer sin modificar el endurecimiento aquí descrito. No
reactiva terceros, no persiste `localStorage.user`, no cambia Resources y no
habilita Contacto. Consentimientos verificables, imágenes, correo y despliegue
siguen pendientes.

Seguimiento 7D.2C2A: la regla fail-closed se amplía con una autorización
explícita de menores para el único alcance competitivo. Sin evidencia efectiva
se conserva `Participante`; con ella, backend aplica exactamente `alias` o
`name_initial`. La API mantiene las mismas allowlists y React no reconstruye la
decisión. El dominio, seguridad y pruebas se detallan en
`23-verifiable-minor-public-identity.md`.

Seguimiento PROFILE-SELF-SERVICE-1: Mi Panel permite editar un subconjunto
cerrado del perfil y muestra a la propia cuenta el nombre público efectivo y un
estado grueso. Esa proyección privada reutiliza el servicio backend y nunca
expone autorización, representante, motivo, correo, nacimiento o timestamps.
Registro y primer write relevante exigen una declaración de transparencia y
exactitud bajo `NOTICE-ACCOUNT-PROFILE`; aportar o cambiar DOB exige además una
confirmación específica. La evidencia contiene sólo actor, sujeto opcional,
tipo, aviso, versión y fecha de servidor. No es consentimiento genérico, prueba
de edad ni autorización de identidad pública de menores.

Seguimiento MINOR-PUBLIC-IDENTITY-DIRECT-1: administración puede iniciar la
misma autorización para un `Player` menor ya existente, sin crear ni depender
de una inscripción de Escuela. El expediente nace con `player_id`, conserva
`school_enrollment_id = null`, reutiliza aviso, token, confirmación, revisión,
conformidad 14–17, revocación y proyección fail-closed, y no admite
revinculación a otro jugador. Sólo admite `alias` o `name_initial`; la ausencia
de autorización y el rechazo conservan `Participante`. El admin registra una
declaración previa del representante y queda como actor del evento de solicitud,
sin atribuirse patria potestad o tutela. Antes de decidir, la página muestra el
aviso específico compilado y falla cerrada si su versión no coincide con la del
expediente.

## 4. Hallazgos de 7D.2A

Las APIs deportivas públicas serializaban IDs y objetos de jugador con alias,
nombre y apellidos; React podía reconstruir el nombre completo. Además,
`localStorage.user` podía conservar el perfil autenticado y las cargas
automáticas incluían Google Fonts, Bunny Fonts y Bootstrap desde jsDelivr.

## 5. Endpoints auditados

Se revisaron listados y detalles de temporadas, campeonatos y categorías;
`GET /categories/{category}/standings`, `GET /categories/{category}/schedule`,
`GET /matches/{gameMatch}`, los rankings de campeonato, temporada e histórico,
el fallback público del workflow de partido y los contratos autenticados y
administrativos. No existe un buscador público de personas ni una ruta pública
de jugador/equipo.

## 6. Contrato público

Laravel produce una única propiedad de presentación:
`public_display_name`. React la muestra literalmente y sólo aplica
`Participante` cuando falta o está vacía; nunca combina campos privados. Los
Resources públicos son allowlists y no serializan modelos completos.

## 7. Allowlist

- La entrada pública de competición contiene sólo `entry_type` y
  `public_display_name`.
- Clasificación de categoría contiene posición, proyección y métricas
  deportivas; no contiene `entry_id`, `entry`, jugador o equipo anidado.
- Rankings agregados contienen posición, proyección, métricas y listas de
  contexto deportivo; no contienen `player_id`, `player` o `name` heredado.
- Calendario conserva datos de ronda y partido necesarios para navegación y
  presentación; cada participante usa la entrada pública cerrada.
- Partido conserva su ID de ruta, estado, fecha, tanteo publicable, contexto de
  ronda/categoría/campeonato/temporada y nombre de pista; elimina IDs técnicos
  de entradas, jugador, equipo, ganador y pista que React no necesita.

Los Resources de cuenta, participante y administración conservan sus campos
privados. `ParticipantMatchResource` añade la misma proyección pública para que
el marcador visible no vuelva a reconstruir identidad después de una acción
autenticada.

## 8. Adultos

`PublicPlayerIdentityService` exige una fecha de nacimiento conocida y mayoría
de edad en la fecha de consulta. Para una persona adulta devuelve el alias
deportivo normalizado si existe; en otro caso, nombres de pila normalizados más
la inicial Unicode del primer apellido. Si falta alias y el nombre civil está
incompleto, falla a `Participante`.

## 9. Menores

En el cierre histórico de 7D.2B, `Player.birth_date` permitía distinguir edad
cuando existía, pero el dominio aún no disponía de autorización explícita de
identidad pública. Por ello aquella fase devolvía `Participante` para todo menor
y toda fecha ausente. 7D.2C2A añadió después la autorización verificable
descrita en el documento 23, sin exponer edad, nacimiento o motivo ni inferir
identidad por categoría o participación.

La autogestión posterior conserva esa regla cerrada. Una fecha nula declarada
como menor sigue mostrando `Participante` salvo autorización efectiva. Una
persona ya conocida como menor no puede alterar su DOB, y un DOB real no puede
cambiar mientras exista autorización pendiente o aprobada. Si el menor tiene
esa evidencia viva tampoco puede modificar el apodo; el expediente no se
revoca, religa ni reescribe. Alcanzar 14 o 18 años se sigue evaluando en runtime
con las reglas existentes.

La solicitud administrativa directa sólo se ofrece para un `Player` con fecha
de nacimiento conocida que todavía sea menor. Un expediente pendiente o
aprobado para el mismo jugador y alcance bloquea otra solicitud; los estados
históricos `denied`, `revoked` y `expired` permiten iniciar una nueva. Los modos
directos `alias` y `name_initial` exigen además un dato realmente proyectable y
el canal de notificación activo. No existe creación directa `anonymous`: sin
autorización efectiva o tras rechazo se conserva `Participante`. El correo
privado identifica al menor mediante su nombre registrado, sin añadir esa
referencia ni otro dato personal a lookup, confirmación o rechazo.

## 10. Junta

La Junta institucional no utiliza esta proyección deportiva. Cuando su página
CMS sea aprobada podrá presentar nombre y apellidos más cargo conforme a su
propio registro de fuentes y autorizaciones.

## 11. Identificadores

React no necesitaba IDs de jugador, equipo o entrada para rankings, tablas o
tarjetas públicas, por lo que se retiraron. Se mantienen sólo IDs de entidades
deportivas que sostienen rutas o contexto. No se crean slugs personales ni
URLs nuevas.

## 12. Frontend

Clasificación, rankings, preview de Competición, calendario y detalle público
consumen `public_display_name`. Un helper fail-closed centraliza el único
fallback. Los componentes privados de workflow mantienen su contrato
autenticado y no convierten esa forma privada en fuente pública.

## 13. Almacenamiento

La abstracción `authSession` es el único acceso al almacenamiento de sesión.
`localStorage.user` deja de escribirse o leerse. Cualquier valor legado se
elimina sin parsearlo ni migrarlo. Formularios de Escuela y Contacto siguen sin
persistir sus campos en URL o web storage. No se observa uso runtime de
`sessionStorage`, IndexedDB, Cache Storage o service worker.

## 14. Token

La arquitectura actual conserva exclusivamente el Bearer en
`localStorage.token`. Login y registro almacenan el token y mantienen el perfil
sólo en memoria. Logout, `401` y `419` limpian token, dato legado y estado
React. Un `403` de autorización ordinario conserva Cuenta y propaga el error;
la excepción explícita es `El usuario está inactivo.`, porque
`EnsureUserIsActive` revoca todos los tokens y sesiones del usuario en el servidor antes de responder `403`.
El `419` se reserva para expiración de sesión/CSRF cuando aplique; las rutas API
Bearer actuales no lo emiten de forma ordinaria.
El token legible por JavaScript mantiene un riesgo XSS residual: este bloque no
lo presenta como resuelto.

Este apartado describe el contrato anterior. React usa hoy la cookie de sesión SPA y su
aislamiento entre sesiones está en
[ADR-067](07-decisions.md#adr-067--peticiones-ligadas-a-su-sesión-y-sin-reintentos-automáticos).

- **Garantía:** una escritura autenticada lleva el token de la cuenta que muestra la pestaña. Si las
  cookies son de otra, el servidor la rechaza. Desde AUTH-2 tampoco lo altera un login o un registro
  rechazado.
- **Limitación:** no hay un aislamiento visual absoluto. En un navegador compartido, una lectura puede
  mostrar datos de otra cuenta si las cookies han cambiado y el aviso entre pestañas no ha llegado.
  Su [alcance y mitigaciones](43-notifications-strategy.md#1223-cierre-previo-a-producción) están documentados.
  Roberto lo acepta técnicamente para esta versión, sin corregirlo, y lo ratificó en representación del Club.

## 15. Sanctum

`config/sanctum.php` mantiene `expiration = null`; no se inventa caducidad.
`POST /auth/logout` revoca el token de acceso actual. El bootstrap con token
consulta `GET /me`; una respuesta que acredita credencial o sesión inválida
limpia la autenticación. Un `403` ordinario no redirige a login ni elimina el
perfil en memoria. Un fallo remoto inesperado no persiste ni registra el
perfil.

## 16. Recursos externos

La revisión estática y E2E no localiza scripts, estilos, iframes, analítica,
píxeles, mapas o vídeos externos automáticos en las superficies revisadas.
Los enlaces a Facebook, Instagram y FedPiVal siguen siendo destinos activados
por el usuario y no widgets embebidos.

## 17. Fuentes

El frontend retira el import de Google Fonts y utiliza una pila de sistema. La
vista Laravel raíz retira Bunny Fonts. No se descargan ni versionan ficheros de
fuente y no se introduce otro proveedor.

## 18. Blade

El layout administrativo sustituye Bootstrap/jsDelivr por
`public/css/admin.css` y `public/js/admin.js`. Los recursos locales cubren
layout, formularios, tablas, feedback, navegación responsive, disclosure de
Escuela, Escape, foco y atributos ARIA sin dependencia nueva.

## 19. Cookies

Se mantienen la sesión Laravel de primera parte para Blade y el token CSRF
ligado a formularios. React continúa con Bearer en web storage y no introduce
cookie propia. El nombre, dominio, flags y duración efectivos deben verificarse
en despliegue; el estado técnico no decide por sí solo qué información legal o
mecanismo corresponde.

## 20. Terceros

Google Fonts, Bunny Fonts y jsDelivr dejan de recibir peticiones por la carga
del código versionado. Hosting, MariaDB gestionada, correo, backups, logs y sus
condiciones continúan sin proveedor productivo acreditado. Las redes sociales
son enlaces externos voluntarios.

## 21. Imágenes

No se modifica ninguna imagen. Los assets existentes siguen bloqueados para
publicación productiva hasta completar procedencia, derechos, personas,
menores, metadatos, alcance y proceso de retirada.

## 22. Contacto

`CONTACT_FORM_ENABLED=false` continúa siendo el default. No se crean primera
capa, consentimiento real, destinatario, notificación ni ruta adicional. La
activación E2E permanece limitada al entorno temporal de prueba.

Seguimiento 7D.2C2B: ese estado describe el cierre histórico de 7D.2B. El
bloque posterior incorpora primera capa versionada, consentimiento trazable,
destinatario configurable, notificación auxiliar, retención y anonimización,
pero conserva el mismo default y no activa producción.

## 23. Testing

Los Feature tests cubren adultos con y sin alias, nombres compuestos, espacios,
datos incompletos, menores, edad ausente, allowlists de partido, calendario y
rankings, equipos, prevención de lazy loading y regresión de `/me` y Blade.
Vitest cubre proyección fail-closed, login, bootstrap `/me`, legado, logout,
`401`, `419`, `403` ordinario, `403` de usuario inactivo, continuidad del Bearer,
errores sin payload privado y ausencia de perfil persistido.

La extensión directa añade cobertura de servicio y administración para DOB,
minoría, modos, aviso, evidencia del representante, flags, duplicados,
históricos, hash del token, fallo de correo recuperable, payload cerrado,
sujeto no revinculable, confirmación pública sin PII y lifecycle completo de
menores de 14 y de 14–17 años. La suite histórica de Escuela continúa siendo la
regresión del origen basado en inscripción.

## 24. E2E

Playwright verifica identidad minimizada en respuesta y UI, partido,
clasificación, equipo, login real, recarga, ausencia de `localStorage.user`,
logout, 401, Cuenta, Club, Contacto oculto, 404 legal y ausencia de peticiones a
los hosts remotos retirados. También verifica que un `403` ordinario muestra su
estado de error sin cerrar Cuenta y que la petición autenticada posterior
conserva el Bearer. Todos los datos son ficticios.

## 25. Bundle

La compilación temporal debe conservar Knowledge, Club y School en chunks
diferidos, no generar warnings Vite ni incorporar fuentes remotas o recursos
grandes nuevos. `frontend/dist` permanece ignorado e inalterado.

## 26. Riesgos residuales

Permanecen el Bearer accesible a JavaScript, Sanctum sin expiración global,
tokens anteriores no revocados automáticamente al iniciar otra sesión,
ausencia de CSP versionada, operación productiva y purga de autorizaciones de
menores pendientes, y proveedores productivos sin
definir. La revisión del repositorio no sustituye auditoría de red del
despliegue final ni validación jurídica.

También permanece que una persona con DOB nula puede declarar falsamente una
fecha adulta. La casilla, el correo y la cuenta no permiten probar la edad; el
sistema no presenta esa mayoría como verificada. Este bloque no introduce
documentos, comprobación manual rutinaria ni relación de guardianes.

## 27. Gates transferidos a 7D.2C

Antes de publicar legal o activar Contacto se requieren aprobación profesional
de textos y primera capa; responsables, bases, derechos, conservación,
destinatarios, encargados y transferencias confirmados; decisión operativa de
menores; registro de imágenes; configuración real de cookies/HTTPS; proveedor
de correo y destinatario; pruebas de entrega, borrado y atención; auditoría del
despliegue y aceptación humana.

7D.2C1 resuelve la publicación de los tres textos y su conservación versionada.
7D.2C2A resuelve la autorización verificable de identidad de menores. La
primera capa y operación de Contacto continúan en 7D.2C2B y los gates de
producción en 7F. Las imágenes permanecen como frente independiente posterior,
todavía sin numeración aprobada.

## 28. Criterios de cierre

7D.2B queda técnicamente cerrada cuando pasan backend, frontend, lint, build,
Pint, PHP lint, Knowledge, hashes y E2E; no hay recursos remotos conocidos,
`localStorage.user` ni campos privados en respuestas anónimas; en el cierre
histórico de ese bloque Contacto y legal no se publicaron. CMS, imágenes,
estatutos, Knowledge y `frontend/dist` permanecen intactos. Tras 7D.2C1,
Tras 7D.2C2B, la capacidad técnica de Contacto y 7D.2 quedan cerradas. 7D.3 se
implementa después y sus 61 escenarios E2E cierran 7D. Fase 7, despliegue y MVP
continúan pendientes.

## Publicación de posiciones oficiales de Copa v2

La API verifica el agregado histórico y prepara una proyección independiente.
La identidad congelada de un menor se publica cuando coincide con la que
permite su autorización efectiva actual. Ante una identidad no publicable,
el resultado usa la etiqueta neutra `Participante`. La versión oficial
histórica conserva sus datos acreditados. El contrato minimizado publica
posición, tipo, nombre público y origen deportivo.

## Identidad histórica y autorización efectiva en resultados oficiales (G0.5b-FIX)

Desde G0.5b-FIX, la regla anterior se aplica a todos los lectores públicos de
`GET /api/v1/categories/{category}/official-results`: clasificación oficial de
Liga v1 y v2, campeón de Copa v1 y posiciones de Copa v2. Antes, la
clasificación de Liga y el campeón v1 publicaban la identidad congelada aunque
la autorización se hubiera revocado.

- **Identidad histórica.** `public_display_name` congelado en
  `category_official_league_rows`, `category_official_cup_winners` y las
  fuentes canónicas. Nunca se reescribe. Los snapshots, las fuentes, los
  digests y los verificadores no cambian.
- **Autorización efectiva.** La decide en cada lectura
  `OfficialResultPublicIdentityPolicy`, que delega en
  `PublicPlayerIdentityService` y `PublicIdentityAuthorizationService` sin
  duplicar sus reglas.

| Caso | Nombre publicado |
| --- | --- |
| Pareja (`team`) | Identidad congelada |
| Jugador adulto | Identidad congelada, aunque hoy tenga otro alias |
| Menor cuya autorización efectiva produce hoy exactamente la identidad congelada | Identidad congelada |
| Menor revocado, caducado, con el flag desactivado o con otra autorización que produce otra identidad | `Participante` |
| Jugador inexistente o sin fecha de nacimiento | `Participante` |
| Identidad congelada anonimizada o vacía | `Participante` |

Nunca se publica la identidad actual en lugar de la histórica: la proyección
solo puede conservar o neutralizar. La forma JSON y los campos deportivos no
cambian. Si un menor cambia de alias después de la oficialización, su alias
histórico deja de publicarse, porque la autorización vigente ya no lo produce.
Se publica `Participante`, no el alias nuevo.
[Contrato API](03-api-contract.md#identidad-en-resultados-oficiales-g05b-fix).

## Enlace de confirmación de identidad pública (G0.5b-FIX2)

El token del enlace `#token=...` solo vive en la memoria de la página de
confirmación y en el cuerpo de los POST. No se escribe en almacenamiento web,
cookies, parámetros de consulta ni logs. La página retira el fragmento después
de confirmar su montaje y antes del lookup. Un render descartado por React ya
no consume el enlace ni lo inutiliza, y el historial no lo conserva una vez
montada la página. Las respuestas obsoletas se ignoran y la cancelación aborta
el lookup.
[Captura segura](23-verifiable-minor-public-identity.md#10-tokens).

## Retiradas de Liga e incidencias (G0.4)

`league_withdrawal` y `withdrawn` solo publican el estado deportivo y el lado
retirado. El nombre del retirado sigue la identidad pública resuelta (E5), con
protección de menores. El motivo, el administrador, los reportes, sus
comentarios, las resoluciones de incidencia y las huellas no salen de Blade.
Las pruebas de G0.4 comprueban que el calendario, el partido, el flujo del
participante y los resultados oficiales no los contienen.
[Contrato](42-league-incidents-and-withdrawal-administration.md#3-api-y-react).

## Notificaciones internas (6.D)

Los avisos guardan referencias, no nombres ni comentarios: la identidad se resuelve al leer, con la regla
pública vigente. El aviso de retirada nombra a quien se retira solo en categorías públicas, y nunca indica el
motivo. En individuales, los menores sin autorización efectiva figuran como `Participante`. En dobles se muestra el
nombre de la pareja, que puede [contener el nombre de un menor](43-notifications-strategy.md#limitaciones-de-privacidad-que-deben-resolverse).
El tratamiento, sus bases y la conservación están en el [documento 43](43-notifications-strategy.md#1210-privacidad).
