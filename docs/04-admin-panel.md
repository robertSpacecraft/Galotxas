# Panel administrativo — Galotxas

## Propósito

Este documento describe el funcionamiento del panel administrativo Blade de Galotxas.

El panel administrativo es la herramienta oficial para gestionar la competición y el contenido administrable desde el backend Laravel.

Describe procesos funcionales, no detalles visuales. Las reglas de estilo se encuentran en `backend/BACKEND_STYLE.md`.

## Tipos de administración

El panel distingue dos responsabilidades:

- **Administración deportiva:** mantiene usuarios, jugadores y datos o procesos del dominio competitivo. Las reglas reutilizables pertenecen a Services y no a las vistas.
- **Administración editorial:** mantiene contenido que debe cambiar sin editar código ni desplegar React. El backend controla permisos, estados, slugs, persistencia y visibilidad pública.

Blade es la interfaz administrativa oficial para ambas responsabilidades. No se prevé un panel administrativo React paralelo.

## Criterio para incorporar una sección

Una sección necesita gestión Blade cuando una persona administradora deba editarla con frecuencia, gestionar borradores o publicación, cargar recursos, mantener información temporal o actualizarla sin Git ni despliegue.

La incorporación futura debe cubrir de forma coordinada Form Requests, autorización, estados de publicación, slugs, persistencia, Resources, filtro público, API, React, tests y documentación según corresponda. El flujo vertical completo se define en `10-content-governance.md`.

No todo contenido público pertenece al panel: Reglamento, Conceptos, Manual y contenido pedagógico estable tienen su fuente editorial en `knowledge/`. Tampoco se debe crear un endpoint solo para suplir una mala separación de responsabilidades en React.

## Estado y auditoría

Las pantallas descritas a continuación son capacidades actuales documentadas. La Fase 1 verificó las rutas, permisos, estados, API, contenido y pruebas del CMS genérico; la Fase 2A ha endurecido su invariancia editorial. La adecuación de ese CMS a cada futura área específica sigue necesitando un bloque propio antes de ampliarlo.

El núcleo operativo de Escuela dispone desde 6B.1 de administración específica para programa, niveles, ubicaciones y horarios. 6B.2 incorpora inscripciones y participantes, 6B.3 añade centros educativos y actividades y 6B.4 aporta su lectura pública sin cambiar Blade. La carga persistente de archivos y el formulario React siguen siendo capacidades futuras.

7D.2C2A añade una cola independiente de autorizaciones de identidad pública de
menores. No convierte la aprobación de Escuela en autorización ni expone un
token desde Blade.

## Vistas Principales

### Dashboard

El panel de inicio actúa como el centro de mando (hub) para la gestión del sistema.

- **Resumen operativo**: Muestra el número total de solicitudes pendientes de revisión y de solicitudes aprobadas pendientes de categoría.
- **Acceso a gestión**: Incluye un enlace claro a la sección específica de solicitudes e inscripciones.
- No contiene formularios de aprobación, rechazo o asignación de categoría; esas acciones se concentran en la pantalla operativa correspondiente.
- Contiene accesos rápidos a la creación y listado de Temporadas, Campeonatos, Usuarios y Jugadores.

### Solicitudes e inscripciones

La ruta `/admin/registration-requests` centraliza la gestión operativa del flujo de inscripción.

- Muestra las últimas 20 solicitudes pendientes y permite aprobarlas o rechazarlas mediante las rutas existentes.
- Muestra las últimas 20 solicitudes aprobadas cuyo jugador todavía no tiene categoría en el campeonato.
- Permite seleccionar una categoría del campeonato y asignar al jugador reutilizando `CategoryRegistrationController@store`.
- Preselecciona la categoría sugerida cuando pertenece al campeonato.
- Si el campeonato no tiene categorías, ofrece enlaces para crearlas o gestionarlas.

### CMS

La navegación administrativa agrupa `Páginas` y `Navegación` bajo el botón
desplegable `CMS`. El padre sólo organiza el menú y no introduce una ruta
nueva. Las rutas existentes se conservan y el hijo correspondiente permanece
activo en toda su familia (`admin.cms-pages.*` o
`admin.cms-navigation.*`). El control comunica el despliegue mediante
`aria-expanded` y el destino activo mediante `aria-current="page"`.

#### Páginas

La ruta `/admin/cms/pages` centraliza la gestión básica de páginas públicas CMS.

- Muestra el listado de páginas con título, `slug`, estado, fecha de publicación y número de bloques.
- Crea cada página como borrador con título, `slug` y metadatos SEO mínimos.
- El flujo editorial es: crear el borrador, añadir al menos un bloque válido y editar la página para publicarla.
- La edición permite modificar título, `slug`, estado, `published_at` y metadatos SEO.
- Una página vacía puede permanecer en borrador, pero no puede pasar a `published`.
- `published` con `published_at = null` significa publicación inmediata y conserva el valor nulo.
- `published` con una fecha futura significa publicación programada y no es todavía visible por API.
- El panel presenta los estados derivados Borrador, Programada y Publicada sin añadir un tercer estado a la base de datos.
- El campo `datetime-local` se interpreta según `config('app.timezone')`, que se muestra en el formulario; no usa una zona horaria hardcodeada.
- Desde el detalle de una página permite gestionar sus bloques CMS.
- Las páginas institucionales recomendadas para el MVP usan los slugs `prensa-media`, `nosotros`, `federaciones`, `academy`, `documentos` y `federarse`.
- En entornos de desarrollo puede crearse una base mínima no destructiva con `php artisan db:seed --class=InstitutionalCmsPageSeeder`.
- **Limitación actual (Deuda P1)**: No existe borrado administrativo de páginas `CmsPage` una vez creadas. Si una página no debe mostrarse, se pasa a borrador o se retira su placement de navegación. La futura solución de borrado deberá auditar integridad referencial, bloques, páginas reservadas y URLs publicadas (soft delete vs hard delete).

Estos slugs y sus enlaces pertenecen a la estructura pública legada. En particular, `academy` no define el nombre público futuro de Escuela de Galotxas. La auditoría decidirá el destino de cada página sin borrar o migrar contenido en esta fase.

#### Navegación

`/admin/cms-navigation` administra placements separados de las páginas. El
único slot del MVP es Club y el índice muestra como referencia inmutable sus
cuatro hijos estructurales, seguidos por etiqueta, página, slug, estado
editorial efectivo, activación y orden de cada placement.

Create permite seleccionar una página elegible, incluso en borrador o
programada, y editar etiqueta, orden e intención activa. El placement nace
inactivo por defecto; activarlo no publica la página. Edit conserva esas mismas
reglas y Delete elimina sólo la configuración, nunca `CmsPage`. No existe
campo de URL, route, target, padre o slot libre.

El backend rechaza etiquetas vacías, HTML, URL o controles; orden negativo;
slot manipulado; duplicidad página/slot y los slugs protegidos `nosotros`,
`contacto`, `federarse` y `documentos`. El selector excluye protegidos y ya
asignados. Sesión, CSRF, `IsAdmin` y la revalidación de administrador activo son
las protecciones existentes; no se crean roles nuevos.

### Bloques CMS

Las rutas `/admin/cms/pages/{cmsPage}/blocks/*` centralizan la gestión básica de bloques de una página CMS.

- Los bloques se muestran dentro del detalle de la página ordenados por `sort_order` e `id`.
- Permite crear, editar y eliminar bloques.
- El orden se edita manualmente mediante `sort_order`.
- El formulario valida el tipo de bloque y los campos mínimos de `data` según el tipo seleccionado.
- La eliminación de un bloque usa confirmación simple y no elimina la página.
- El último bloque de una página con estado `published` no puede eliminarse; antes debe pasarse expresamente la página a borrador.
- El detalle de página muestra el feedback de creación, actualización, eliminación y rechazo de bloques.
- La subida real de imágenes o documentos no forma parte de esta pantalla; los bloques usan URLs o rutas ya existentes.

### Pistas

La ruta `/admin/venues` centraliza la configuración básica de pistas.

- El listado muestra nombre, ubicación, descripción y número de partidos asociados.
- Permite crear y editar los campos reales `name`, `location` y `description`.
- El nombre es obligatorio y único en los formularios; ubicación y descripción son opcionales.
- El modelo actual no incluye estado activo, por lo que la pantalla no ofrece activación o desactivación.
- Una pista sin uso puede eliminarse con confirmación.
- El borrado se deshabilita y se rechaza en backend si existen partidos o solicitudes de reprogramación asociadas.
- La navegación principal del panel incluye el acceso “Pistas”.
- El conjunto mínimo de desarrollo se crea explícitamente con `php artisan db:seed --class=DefaultVenueSeeder`; repetir el comando no duplica ni sobrescribe pistas.

### Escuela de Galotxas

Las rutas `/admin/school/*` agrupan siete áreas bajo un único acceso de navegación:

- **Inscripciones:** listado y filtros, alta manual pendiente, detalle privado,
  corrección administrativa trazada, aprobación, rechazo, baja, reasignación,
  holds y anonimización al vencer, sin eliminación.
- **Programa:** listado, alta, edición, visibilidad, contenido público, apertura
  declarada y efectiva, ubicación, contacto operativo privado, orden y borrado
  conservador. Sólo puede existir un programa público.
- **Niveles:** listado filtrable por programa, alta, edición, edades opcionales, activación, visibilidad, orden y borrado conservador.
- **Ubicaciones:** listado, alta, edición, activación, dirección, localidad, orden, notas administrativas y borrado conservador.
- **Horarios:** listado filtrable por programa y nivel, alta, edición, día ISO, horas, ubicación, activación, orden y borrado.
- **Centros educativos:** listado por estado y localidad, alta, detalle con histórico, edición, activación, contacto y notas privadas.
- **Actividades con centros:** listado por centro, estado e intervalo, alta, detalle, corrección de datos y acciones explícitas de completar o cancelar.

Los registros nuevos son privados o inactivos. Los formularios usan `old()`,
valores ocultos para checkboxes, errores por campo y `validated()`. Declarar
abierto un programa exige contenido, ubicación, correo operativo, nivel y
horario completos; la flag de entorno continúa fuera de Blade y cerrada por
defecto.

La navegación muestra por separado activo, público y disponibilidad efectiva.
El listado explica los requisitos incompletos sin exponerlos en la API.

El listado de inscripciones permite filtrar por programa, nivel y estado, usa `requested_at` e ID como orden estable, presenta contadores y enlaza al detalle. El alta manual registra siempre una solicitud pendiente y nunca expone `user_id`. La edición sólo corrige participante, nacimiento, contacto, representante y notas; programa, nivel, cuenta, estado y fechas quedan fuera.

Las acciones de inscripción son explícitas: una pendiente puede aprobarse con
un nivel activo del mismo programa o rechazarse; una activa puede reasignarse o
darse de baja. Cada acción registra fecha y actor. Rechazadas y bajas conservan
histórico, plazo y hold; al vencer pueden anonimizarse. El aviso aceptado no se
edita y un registro anonimizado no vuelve a corregirse. No existe `destroy`.

Los centros nuevos nacen inactivos. El listado muestra contacto, estado, número de actividades y última fecha; el detalle conserva notas privadas, histórico y acceso a una actividad preseleccionada. Un centro con actividades no puede borrarse.

### Identidad pública de menores

La ruta `/admin/public-identity-authorizations` permite filtrar por estado,
modo, grupo de edad y fechas. El detalle muestra alcance, modo, versión,
evidencia, sujeto, estado técnico del token e historial, nunca el token o su
hash.

Una solicitud pendiente permite vincular de forma explícita un jugador menor
con la misma fecha de nacimiento, registrar conformidad informada entre 14 y 17
años, aprobar, denegar o reenviar. El reenvío está limitado e invalida el token
anterior. La aprobación valida vínculo, confirmación del representante,
versión, modo, revisión y conformidad aplicable. Una aprobada sólo puede
revocarse; estados históricos no se reabren y no existen borrado, exportación o
edición retroactiva. Revocar cambia la API pública a `Participante` sin tocar la
inscripción ni los resultados.

Las actividades nuevas nacen `planned` y el formulario general no acepta `status`. Centro y ubicación deben estar activos al crear o cambiar la relación; si se desactivan después, el registro histórico sigue visible y editable mientras no se cambie esa asociación. Las horas son ambas nullable o ambas obligatorias y la inicial debe preceder a la final. `expected_students` es positivo si se informa y obligatorio al completar.

Las únicas transiciones son `planned → completed` y `planned → cancelled`; no hay reactivación. Sólo se elimina una actividad que continúa planificada. Completadas y canceladas admiten corrección de datos, pero conservan estado e histórico. Las ubicaciones usadas por actividades se incorporan a su protección de borrado.

### Temporadas

La ruta `/admin/seasons` centraliza el CRUD Blade de temporadas.

- El formulario gestiona los campos reales `name`, `status`, `is_public`, `start_date` y `end_date`.
- El nombre y el estado son obligatorios; `SeasonStatus` admite `planned`, `active`, `finished` y `cancelled`, y la creación propone `planned` como default.
- Las fechas de inicio y fin son opcionales y se editan mediante controles HTML `date`.
- Cuando se informan ambas fechas, la fecha de fin debe ser igual o posterior a la fecha de inicio.
- La creación y actualización reciben exclusivamente datos validados, comparten `SeasonService` con la API administrativa y persisten explícitamente los cuatro campos, incluidos los valores nulos al limpiar las fechas.
- Puede no existir ninguna temporada activa o existir una sola. El panel rechaza crear o activar una segunda `active` con un error sobre el estado; editar la activa actual está permitido y pasarla a `planned`, `finished` o `cancelled` libera el slot para otra temporada.
- El precheck del formulario mejora el feedback, mientras la transacción, los locks y la restricción única de MariaDB conservan la integridad final.
- `finished` y `cancelled` son estados administrativos/operativos. No certifican un resultado oficial: cancelar nunca lo exige y finalizar no implica ni garantiza que exista.
- La edición presenta el estado casteado correcto y da prioridad a `old()` después de un error de validación.
- El listado conserva la presentación de estado y fechas, y el acceso requiere una sesión de administrador activo.
- El checkbox «Visible públicamente» se envía siempre como booleano, crea temporadas privadas por defecto y se presenta por separado del estado como Pública o Privada.
- Ocultar una temporada está permitido aunque tenga campeonatos declarados públicos; sus flags no se modifican automáticamente.
- El formulario admite una portada opcional, muestra un preview privado en edición y permite subirla, sustituirla o retirarla. La ausencia de imagen conserva la presentación anterior.

### Campeonatos

Las rutas `/admin/championships` y `/admin/seasons/{season}/championships/create` centralizan el CRUD Blade de campeonatos.

**Borrado de campeonato/temporada — E6-C1.2-B local, no desplegado:** el servicio
común rechaza toda la operación si cualquier descendiente conserva historia o
procedencia protegida, o si aplica la contención temporal N-1 A. No borra
hermanos, no limpia portadas en un rechazo y conserva el guard oficial previo.
El conflicto de campeonato se redirige al listado de campeonatos de su temporada;
el de temporada, al listado de temporadas. Ambos destinos muestran el error.
Si el padre ya no existe o no puede verificarse para navegar, se usa el listado
de temporadas. No se añade flash global al resto del panel.

Los éxitos conservan las redirecciones y mensajes anteriores. Los fallos técnicos
no publican success: conservan los cinco outcomes E6 y, mediante
`ancestor_deletion_diagnostic`, el código de operación, UUID y `retryable=false`.
Las cabeceras `X-Galotxas-Deletion-Outcome` y `X-Galotxas-Incident-Id` permiten
correlación. Un COMMIT confirmado con fallo posterior o un resultado incierto
exigen revisión; no se debe repetir el borrado. Contrato exacto en
`03-api-contract.md` y doc39 §26. No cambia Category DELETE.

- El formulario gestiona los campos reales `season_id`, `name`, `description`, `type`, `status`, `is_public`, `start_date`, `end_date`, `registration_status`, `registration_starts_at` y `registration_ends_at`.
- La temporada se elige entre registros existentes. Nombre, tipo, estado del campeonato y estado de inscripciones son obligatorios; los valores se validan contra los casos admitidos por el dominio actual.
- Descripción, fechas del campeonato y fechas de inscripción son opcionales. Cada fecha final debe ser igual o posterior a la fecha inicial de su mismo intervalo cuando ambas se informan.
- La creación y actualización reciben exclusivamente datos validados y persisten de forma explícita todos los campos administrables, incluidos los valores nulos al limpiar campos opcionales.
- El tipo (`singles` o `doubles`) no puede cambiarse mientras las categorías del campeonato tengan inscripciones, participantes o equipos: el formulario muestra el motivo en el campo Tipo y no modifica, convierte ni elimina ningún dato. Con un resultado oficial vigente sigue rigiendo el bloqueo por resultados oficiales.
- La edición recupera todos los valores persistidos y da prioridad a `old()` después de un error de validación.
- El `slug` continúa derivándose del nombre. Los identificadores y timestamps permanecen gestionados por Laravel.
- El formulario admite una única portada opcional y ofrece preview privado, subida, sustitución y retirada. No expone ni permite escribir directamente `image_path`.
- No existe un booleano de apertura en la tabla. `registration_is_open` continúa calculándose a partir del estado y las fechas de inscripción y no es un campo editable.
- El control modifica la visibilidad declarada; la API pública exige además que la temporada asociada sea pública y filtra las categorías privadas.
- Las opciones de temporada indican si son públicas o privadas. Un campeonato sólo puede marcarse público bajo una temporada pública; mantenerlo privado es válido bajo cualquier temporada.
- Ocultar un campeonato no cambia automáticamente `is_public` en sus categorías.

### Categorías

Las rutas `/admin/championships/{championship}/categories/*` y `/admin/categories/{category}/*` centralizan el CRUD Blade de categorías.

- La creación permanece anidada bajo un campeonato existente y toma `championship_id` exclusivamente del modelo resuelto por la ruta. La edición no permite mover una categoría a otro campeonato.
- El formulario gestiona los campos reales `name`, `description`, `level`, `gender`, `status` e `is_public`.
- Nombre, género y estado son obligatorios. El género se valida contra `CategoryGender` y el estado contra los valores administrativos reales `pending` y `active`.
- Descripción y nivel son opcionales conforme al esquema. La descripción admite hasta 5.000 caracteres y el nivel, cuando se informa, debe estar entre 1 y 10.
- La creación y actualización reciben exclusivamente datos validados y persisten de forma explícita todos los campos administrables, incluidos los valores nulos al limpiar descripción o nivel.
- La edición recupera todos los valores persistidos y da prioridad a `old()` después de un error de validación.
- El `slug` continúa derivándose del nombre y conserva la unicidad por campeonato existente en base de datos.
- El formulario admite una única portada opcional y ofrece preview privado, subida, sustitución y retirada. No expone ni permite escribir directamente `image_path`.
- Las relaciones con inscripciones, participantes, equipos, rondas y partidos no forman parte del formulario y permanecen intactas durante una actualización ordinaria.
- El control modifica la visibilidad declarada; la API pública exige además que campeonato y temporada sean públicos.
- El formulario muestra la visibilidad del campeonato y de su temporada. Una categoría sólo puede marcarse pública cuando ambos padres son públicos; puede mantenerse privada bajo cualquier combinación.

### Semántica común de visibilidad competitiva

- Estado operativo y visibilidad son dimensiones independientes. El panel usa Pública o Privada, no Publicada.
- Los tres formularios incluyen un checkbox accesible y un valor oculto para persistir `false` cuando queda desmarcado; `old()` prevalece tras un error.
- Los nuevos registros son privados por defecto.
- Activar un campeonato exige una temporada pública. Activar una categoría exige campeonato y temporada públicos.
- Ocultar una temporada o un campeonato siempre está permitido y no propaga cambios a los flags de sus descendientes.
- Los listados y detalles muestran conjuntamente estado operativo y visibilidad declarada para evitar que el administrador los confunda.
- La API pública aplica la conjunción de la rama: ocultar un padre oculta efectivamente sus descendientes sin alterar sus flags. Al restaurarlo reaparecen los descendientes que continúan declarados públicos.
- Administración, generación y áreas personales no quedan limitadas por esta política pública.

### Correspondencia con la API administrativa

Los formularios Blade no cambiaron en la Fase 2B.5. La API administrativa de temporadas, campeonatos y categorías reutiliza sus mismas reglas de campos, enums, fechas y jerarquía de visibilidad mediante Form Requests. Ambos canales persisten únicamente atributos validados y asignan `is_public` de forma explícita. Desde 6.F.3A, las escrituras de temporadas comparten además `SeasonService` y el mismo rechazo de una segunda temporada activa. Desde 6.F.3C, Blade y API comparten también los guards de evidencia oficial y la protección de borrado de la jerarquía.

La API mantiene acceso a registros privados y no aplica scopes públicos. Los Form Requests compartidos habilitan `image` y `remove_image` sólo para las rutas Blade; la API administrativa JSON no gestiona ficheros y nunca acepta ni serializa `image_path`. La creación API plana de una categoría exige el campeonato existente; las actualizaciones, igual que Blade, no permiten cambiar esa relación.

### Ciclo común de portadas de competición

Temporadas, Campeonatos y Categorías poseen una portada opcional propia, sin
galería ni fallback entre niveles. Los tres formularios reutilizan el perfil
multimedia `banner`; la vista de edición obtiene el preview por las rutas
autorizadas `/admin/seasons/{season}/image`,
`/admin/championships/{championship}/image` y
`/admin/categories/{category}/image`.

Subir y retirar a la vez se rechaza. Una sustitución confirma primero la nueva
referencia de dominio y sólo después limpia el objeto anterior; un fallo de la
mutación compensa el objeto recién almacenado. La retirada y el borrado de la
entidad siguen el mismo criterio post-commit. Las referencias legadas inválidas
no se sirven ni se borran como objetos gestionados, pero pueden sustituirse o
limpiarse desde el formulario.

En el borrado ancestral C1.2-B, una clave compartida con cualquier propietario
gestionado superviviente se conserva y genera un warning de servidor. Las
consultas incluyen las referencias de otros dominios multimedia y noticias
eliminadas lógicamente. Los errores SQL de ownership abortan la unidad E6; no
se ocultan para continuar el COMMIT. No hay cleanup con rollback o COMMIT
incierto. Esta protección no cambia el comportamiento de media del DELETE
directo de Category ni el lifecycle global; la reasignación concurrente de
referencias mediante SQL privilegiado queda fuera del contrato operacional.

La actualización manual de pago relee y bloquea la solicitud por ID y campeonato
en una transacción corta. Si desapareció devuelve ausencia estándar; repetir el
mismo valor válido sigue siendo éxito. No cambia validación ni política de pago.
`approve`, `reject` y `markAsPending` conservan su patrón previo de modelo
enlazado; su manejo de desaparición concurrente es un seguimiento LOW separado.

### Inventario de pantallas implementadas

El panel web actual dispone de estas áreas reales:

| Área | Pantallas y acciones |
|---|---|
| Autenticación | login y logout de administrador |
| Dashboard | contadores de solicitudes, asignaciones pendientes y conflictos; accesos rápidos |
| Solicitudes | listado operativo, aprobación, rechazo y asignación rápida de categoría |
| Temporadas | listado, alta, detalle, edición, borrado y campeonatos de la temporada |
| Campeonatos | listado, alta dentro de temporada, detalle, edición, borrado, solicitudes y pago manual |
| Categorías | listado, alta, detalle, edición, borrado, asignaciones, equipos, liga, copa y finales |
| Partidos | edición dentro del detalle de categoría; no existe un índice Blade independiente de todos los partidos |
| Conflictos | listado, detalle comparativo y resolución de partidos `under_review` |
| Pistas | listado, alta, edición y borrado seguro |
| Escuela | programa, niveles, ubicaciones, horarios, inscripciones, centros y actividades; gestión operativa, ciclos explícitos y borrado conservador |
| Jugadores | listado, alta, detalle, edición y borrado |
| Usuarios | listado, alta, detalle, edición y borrado |
| Rankings | vista del ranking histórico; los demás rankings aparecen en los contextos de temporada, campeonato o categoría |
| CMS | listado/alta/detalle/edición de páginas y alta/edición/borrado de bloques |

No existen actualmente pantallas Blade específicas para una cola de solicitudes de reprogramación, métricas avanzadas o formularios públicos. La fecha y pista de un partido pueden editarse desde la categoría y los conflictos de resultados tienen su flujo propio.

En la gestión de Usuarios, un cambio de contraseña o la desactivación de la cuenta (`active=false`) revocan inmediatamente todos los tokens de acceso personal y sesiones de base de datos del usuario afectado. Si un administrador cambia su propia contraseña o se desactiva a sí mismo, su sesión Blade actual se termina explícitamente y debe iniciar sesión de nuevo.

La edición administrativa de un partido exige una fecha real y canónica
`Y-m-d`, con mínimo técnico `1000-01-01` y máximo funcional dinámico igual a la
fecha actual de la aplicación más dos años naturales, además de una hora `H:i`.
Las fechas históricas dentro de ese intervalo siguen permitidas. Cuando la
fecha indicada es anterior a la fecha actual menos cinco años, todos los
formularios de partido muestran dinámicamente un aviso no bloqueante para que
la persona administradora compruebe si se trata de un registro histórico; el
aviso desaparece al volver a una fecha que ya no cumple esa condición. Los
atributos `min` y `max` del control de fecha reflejan los límites del backend.

Las fechas ausentes, malformadas, inexistentes o fuera de esos límites se
rechazan con mensajes explícitos en castellano dentro del Form Request, antes
de construir el valor Carbon o ejecutar cualquier lógica o mutación de negocio.

---

# 1. Naturaleza del panel

El panel administrativo es una interfaz web Blade independiente del frontend React.

Forma parte oficial de la arquitectura del proyecto y permite gestionar el dominio de competición sin depender de la API pública.

En pantallas estrechas, la barra superior se contrae detrás de un botón con nombre accesible «Abrir menú de administración». El control identifica la navegación mediante `aria-controls` y expone su estado abierto o cerrado con `aria-expanded`, actualizado por el componente Collapse de Bootstrap.

---

# 2. Acceso y seguridad

El panel requiere:

- usuario autenticado;
- rol de administrador;
- usuario activo.

Si un administrador es desactivado mientras mantiene una sesión abierta, el sistema debe invalidar la sesión y expulsarlo del panel.

---

# 3. Responsabilidades principales

El administrador puede gestionar:

- usuarios;
- jugadores;
- temporadas;
- campeonatos;
- categorías;
- solicitudes de inscripción;
- asignaciones a categorías;
- participantes competitivos;
- equipos de dobles;
- calendarios;
- partidos;
- resultados;
- rankings;
- páginas públicas CMS;
- pistas;
- programa, niveles, ubicaciones, horarios, inscripciones, centros y actividades de la Escuela.

---

# 4. Ciclo de vida de la competición

1. Crear temporada.
2. Crear campeonatos.
3. Crear categorías.
4. Revisar solicitudes.
5. Asignar jugadores mediante `CategoryRegistration`.
6. Crear equipos cuando proceda.
7. Crear participantes competitivos (`CategoryEntry`).
8. Generar liga.
9. Generar copa.
10. Gestionar partidos.
11. Validar resultados.
12. Revisar clasificaciones y rankings.

---

# 5. Ciclo de vida del jugador

Desde el punto de vista administrativo un jugador pasa por:

1. Usuario registrado.
2. Perfil de jugador creado.
3. Solicitud presentada.
4. Solicitud pendiente.
5. Solicitud aprobada o rechazada.
6. Asignación administrativa mediante `CategoryRegistration`.
7. Creación del participante competitivo (`CategoryEntry`).
8. Participación en partidos.

Una solicitud aprobada no implica competir automáticamente.

La asignación administrativa y la creación del participante competitivo son pasos independientes.

En individuales el `CategoryEntry` referencia a un jugador.

En dobles referencia a un equipo.

---

# 6. Solicitudes de inscripción

Las solicitudes representan la intención de un jugador de participar en un campeonato.

El panel debe diferenciar claramente:

- solicitudes pendientes;
- solicitudes aprobadas;
- solicitudes rechazadas;
- estado del pago.

La aprobación y el pago son procesos independientes.

Actualmente el pago puede gestionarse manualmente.

---

# 7. Asignación a categorías

Una vez aprobada una solicitud el administrador asigna al jugador mediante `CategoryRegistration`.

La asignación puede realizarse desde la vista de una categoría o desde la sección específica de solicitudes e inscripciones. Ambos formularios reutilizan la misma ruta y el mismo controlador, por lo que aplican idénticas validaciones, creación de participantes competitivos y reglas de exclusividad dentro del campeonato.

La pantalla de solicitudes solo ofrece categorías pertenecientes al campeonato de la solicitud y mantiene el enlace a la gestión completa de categorías.

Reglas funcionales:

- solo jugadores con solicitud aprobada;
- un jugador no puede quedar asignado a dos categorías del mismo campeonato;
- `CategoryRegistration` representa la asignación administrativa;
- `CategoryEntry` representa la unidad competitiva final;
- en individuales el `CategoryEntry` referencia al jugador;
- en dobles referencia al equipo;
- debe respetarse la estructura del campeonato;
- en individuales la inscripción crea exactamente un `CategoryEntry` `approved`. Si el jugador ya tiene en la categoría una entrada exactamente coherente —tipo `player`, ese jugador, sin equipo y `approved`— se reutiliza; cualquier otra entrada existente (`pending`, `rejected`, otro estado o incoherente) aborta la inscripción con un error controlado, sin modificarla, sustituirla ni crear otra, y la inscripción recién creada se revierte;
- la inscripción y la retirada en dobles pasan por el mismo guard de resultados oficiales y los mismos locks que en individuales;
- no puede retirarse la inscripción de un jugador que pertenece a un equipo de la categoría; la comprobación se hace dentro de la transacción bloqueada.

---

# 8. Equipos de dobles

En campeonatos de dobles el administrador crea equipos con jugadores aprobados.

Posteriormente se crean los correspondientes `CategoryEntry` que competirán en la categoría.

El equipo, sus dos miembros (delantero y zaguero) y su `CategoryEntry` `approved` se crean en una única transacción protegida por el guard de resultados oficiales; los dos jugadores deben tener inscripción aprobada en la categoría y no pertenecer ya a otro equipo de ella. Eliminar el equipo elimina también su entrada. El estado `status` de una entrada no dispone de ciclo de vida administrativo.

## Retirada competitiva de un jugador o pareja (pendiente)

El flujo Blade debe pasar de la entrada existente a previsualización y
confirmación autorizadas, con motivo, huella vigente, conjunto íntegro de no
disputados y acreditación adicional para propuestas pasadas o sin fecha.
Debe exponer los bloqueos con información accionable, resolver solicitudes
pendientes y reportes huérfanos con evidencia y mostrar el resultado de la
confirmación. El estado se proyecta desde backend a calendarios e históricos,
con la identidad original de ambos rivales. Véanse
[dominio](01-domain.md#flujo-futuro-y-presentación-g04) y
[plan de activación](06-roadmap.md#retiradas-de-jugadores-g0).

---

# 9. Calendario y fases

Las acciones existentes en Blade son generar Liga por campeonato, generar
semifinales, eliminar Copa y generar final/tercer puesto por categoría.
Requieren administrador activo, sesión y CSRF. D08–D10 usan el adaptador de
resultados de E6, con validación operacional pendiente. D07 conserva su
recorrido anterior hasta integrar su preflight E6 y DP-1.

Los mensajes de protección oficial y las validaciones deportivas mantienen su
precedencia aprobada. El adaptador distingue no iniciada, revertida, rollback
sin confirmar, commit incierto y cambio confirmado con fallo posterior. Los
resultados inciertos requieren comprobar el estado antes de reintentar. El 404
exige procedencia acreditada de la raíz ausente. El mensaje de pista exige
rollback limpio y conflicto de ocupación acreditado en el esquema y el driver.
El [contrato E6](39-competitive-history-deletion-guards.md#estado-por-operación)
recoge los detalles y el alcance de cada acción.

## Liga

Fase base de la competición.

**Retiradas de Liga** (en la cabecera de la sección Liga de la categoría)
lista las inscripciones. Las retiradas aparecen como «Retirado», junto con el
historial interno: autor, fecha, integrante y motivo.

**Registrar retirada** abre una previsualización de solo lectura con:

- los resultados genuinos que se conservan, con una anulación legacy explícita
  opcional que vuelve a previsualizar;
- los partidos propuestos como no disputados por retirada;
- las cancelaciones existentes;
- los bloqueos.

Para confirmar hay que declarar que ninguno de los partidos propuestos se
disputó y, si hay partidos con fecha pasada o sin fecha, hacer además la
atestación especial. En dobles se puede indicar el integrante que abandona,
pero la retirada afecta a la pareja completa.

Una solicitud de reprogramación pendiente o los reportes huérfanos se resuelven
desde el propio bloqueo, con **Resolver la solicitud pendiente** o **Cerrar los
reportes como incidencia**. Hay que indicar un motivo, y la evidencia original
se conserva.

Una **cancelación ordinaria sin causa de retirada** de un partido de la entrada
también bloquea la retirada (G0.5b-FIX). Tras la retirada, la guarda
congelaría el partido y la Liga no podría oficializarse. El bloqueo enlaza la
fila del partido en el calendario de Liga: allí se devuelve a «Programado» o
«Aplazado» con la edición administrativa auditada y se vuelve a previsualizar.
El panel no convierte la cancelación ni infiere un resultado. Las
cancelaciones causadas por una retirada anterior se conservan.

Una incidencia cerrada no vuelve a abrirse desde el panel. Una resolución cuya
ancla causal no coincide con el diario de revisiones no vale como cierre:
bloquea la retirada con «Una resolución de incidencia no coincide con su
evidencia» y la oficialización como fallo técnico de integridad. Requiere
revisión técnica.
[Contrato](42-league-incidents-and-withdrawal-administration.md#7-remediación-g05b-fix).

Con Copa generada, la retirada se gestiona desde Participación en Copa. Las
categorías sin procedencia instrumentada no admiten la retirada desde el panel
(E1/E2). Los partidos protegidos por una retirada se consultan en solo lectura.
[Contrato](42-league-incidents-and-withdrawal-administration.md).

## Copa

Para una nueva Copa, oficializa primero la Liga v2. **Participación en Copa**
muestra los elegibles en orden oficial y permite previsualizar y confirmar
su renuncia irrevocable. Con cuatro disponibles, **Generar copa** constituye
los cruces 1.º–4.º y 2.º–3.º y acredita la versión de Liga que los originó.

Una vez generado el cuadro, **Participación en Copa** muestra los efectos de
la retirada de un jugador o una pareja. Permite comprobar partidos, avance
por retirada, posiciones, reportes pendientes y dobles retiradas. El motivo
y el autor forman parte del historial administrativo. El bloqueo impide
confirmar y obliga a volver a previsualizar cuando cambia el estado.

**Generar finales** usa semifinales genuinamente validadas o resueltas.
La final y el tercer puesto se generan juntos. Una resolución ya conocida
puede determinar un enfrentamiento sin reserva. Si existía una reserva al
confirmar la retirada, la tabla conserva su fecha, hora y pista. Esa fila
muestra la resolución y se consulta sin formulario de resultado.

**Oficializar Copa** requiere las cuatro posiciones en v2. El detalle de la
versión muestra el ordinal, el formato de evidencia, campeón, subcampeón,
tercero y cuarto, junto con los resultados genuinos. **Reabrir** cambia el
lifecycle y conserva la evidencia. La reapertura de Liga sigue condicionada
por la existencia del cuadro acreditado. Una Copa v1 histórica conserva la
generación de fases posteriores, oficialización, reapertura y consulta de
campeón según su contrato.
[Contrato de Copa](41-cup-withdrawals.md#79-activación-operacional-b43c).

## Configuración de pistas

El administrador debe crear al menos una pista antes de generar una liga. El generador utiliza todas las pistas existentes en orden estable y no depende de sus nombres ni de que se haya ejecutado el seeder.

Si no existen pistas, el panel muestra: “No hay pistas configuradas. Crea al menos una pista desde el panel de administración antes de generar la liga.” No se crean jornadas ni partidos.

Una pista puede reutilizarse en los distintos horarios de una jornada sin colisiones. Si el número de cruces supera los siete huecos disponibles por pista y jornada, el panel informa de que no hay suficientes pistas configuradas y la operación completa se revierte.

---

# 10. Ciclo de vida del partido

1. Generado.
2. Programado.
3. Disputado.
4. Resultado enviado.
5. Resultado confirmado o en conflicto.
6. Resultado validado.
7. Cierre para efectos de rankings.

Estas etapas representan el ciclo funcional del partido y no implican necesariamente una correspondencia directa con un único campo o enum del modelo.

---

# 11. Resultados

Solo los partidos validados afectan a los cálculos deportivos vivos. Resolver o
validar uno no crea por sí solo una versión oficial de categoría.

El panel permite:

- revisar envíos;
- detectar conflictos;
- resolver discrepancias;
- validar resultados;
- mantener trazabilidad.

Desde R1 un participante valida directamente el resultado y el lado contrario puede discrepar. El panel no cambia: la discrepancia llega a **Conflictos** como cualquier otra, y se resuelve conservando el primer tanteo, aceptando el segundo o fijando un tercero. Cualquier corrección administrativa del resultado cierra la posibilidad de discrepar; editar solo fecha o pista no la cierra.

Cuando dos lados reportan tanteos diferentes, el partido queda `under_review` sin resultado validado. Solo un administrador puede resolverlo indicando un tanteo deportivo válido. La resolución establece `home_score`, `away_score`, ganador, estado `validated` y administrador validador.

Los dos reportes originales permanecen en estado `conflict`, con sus autores, comentarios y tanteos intactos. Esta trazabilidad permite auditar qué comunicó cada lado; la resolución no falsifica una confirmación que nunca ocurrió. Tras validarse el partido, el resultado pasa a rankings y demás cálculos vivos, sin crear un `CategoryOfficialResult`.

La sección **Conflictos** de la navegación administra este flujo mediante:

- `GET /admin/match-conflicts`: listado exclusivo de partidos `under_review`, con competición, categoría, jornada, participantes, fecha, pista y los dos reportes;
- `GET /admin/match-conflicts/{gameMatch}`: detalle de contexto y comparación de tanteos, autores y comentarios originales;
- `POST /admin/match-conflicts/{gameMatch}/resolve`: resolución mediante tanteo validado local y visitante.

El formulario muestra el objetivo deportivo calculado por el backend —10 en individuales y 12 en dobles— y exige confirmación antes del envío. Los valores negativos, empates, tanteos que incumplen el objetivo y partidos que ya no estén `under_review` se rechazan sin producir cambios parciales. La resolución se ejecuta con transacción y bloqueo de fila para impedir dobles validaciones concurrentes.

El dashboard muestra el número de conflictos pendientes y enlaza al listado. Las vistas no exponen correos electrónicos ni identificadores internos. El modelo actual no dispone de un campo de motivo administrativo, por lo que la trazabilidad se compone del administrador guardado en `validated_by` y de los dos reportes originales inmutables.

## Resultados oficiales de categoría

6.F.3C protege desde los flujos Blade actuales la evidencia asociada a un
resultado oficial vigente. Quedan bloqueados, según la parte oficial afectada:

- marcador, ganador, estado, validación, fecha, hora y pista de partidos;
- generación, regeneración o eliminación de estructura de Liga y de las fases
  decisivas de Copa;
- altas, bajas y composición de inscripciones, participantes, equipos y sus
  miembros;
- cambio de tipo de campeonato y borrados de categoría, campeonato o temporada
  que afecten historia oficial.

El panel vuelve a la pantalla anterior sin aplicar cambios y muestra el mensaje
de dominio: «No se puede modificar este dato porque la categoría tiene un
resultado oficial vigente. Reabre primero el resultado oficial
correspondiente.». No hay bypass administrativo ni force-delete.

Continúan permitidos los estados administrativos de temporada y campeonato,
`is_public`, nombres y demás metadatos editoriales, el nombre vivo de equipo y
la identidad, perfil o fotografía actuales del jugador. Esos cambios no
alteran el snapshot oficial. El tercer puesto queda fuera de v1 y sólo se
modifica cuando el backend lo identifica inequívocamente.

La resolución administrativa de conflictos de partido descrita arriba sigue
siendo un flujo distinto y no crea automáticamente una versión oficial de
categoría. Desde 6.F.3D existen servicios backend para evaluar readiness,
oficializar y reabrir una Liga, calcular su digest y congelar snapshots;
6.F.3E añade el lifecycle equivalente de Copa y 6.F.3F los expone en Blade.

El detalle de categoría contiene la card **Resultados oficiales**, con Liga y
Copa independientes:

- si existe un current official, muestra «Oficial», versión, fecha, actor
  snapshot y acciones para ver el detalle o iniciar la reapertura; no ofrece
  una nueva oficialización;
- sin current official, consulta la disponibilidad v2 de Liga y la
  disponibilidad vigente de Copa.
- la evidencia v2 incoherente bloquea las acciones de Liga y muestra un mensaje
  de integridad.
- READY ofrece el formulario POST «Oficializar Liga/Copa» con confirmación;
- NOT READY muestra los motivos seguros en español y un control visual y
  funcionalmente deshabilitado, sin formulario POST accionable.

Debajo se presenta un histórico compacto con todas las versiones de ambas
partes. El detalle es read-only y usa exclusivamente datos persistidos: Liga
muestra el formato de fuente por separado del ordinal, la clasificación
persistida y la evidencia de partidos. Copa muestra el campeón snapshot y los
tres partidos decisivos con la identidad persistida.

«Reabrir» conduce a una pantalla de confirmación que exige un motivo no vacío
de hasta 2.000 caracteres. La ruta comprueba que el resultado pertenece a la
categoría y sigue siendo el current official de su parte; el servicio
transaccional vuelve a comprobarlo antes de cambiar el estado. Officialize y
reopen delegan en los servicios de dominio existentes, por lo que Blade no
duplica guards deportivos. No existe acción de anonimización ni borrado, y
6.F.3F no añade migraciones, API pública o React.

## Exportación PDF de categoría

El detalle administrativo de una categoría ofrece el botón `Exportar` cuando
existe al menos un partido. Una pulsación descarga directamente el PDF completo
mediante la ruta web `admin.categories.export`: no hay modal, selector de
partes ni alternativa parcial/completa. Si la categoría no tiene partidos, el
control aparece deshabilitado y no contiene enlace.

La descarga reúne las partes de Liga y Copa que existan, muestra el estado
`live` y mantiene la proyección pública de identidad sin PII administrativa.
No oficializa ni reabre resultados, no consulta snapshots oficiales y no
guarda el archivo generado. Una resolución de Copa aparece como retirada o
doble retirada, sin tanteo, y conserva la reserva existente.

El backend rechaza de forma controlada una categoría sin partidos, una
estructura ambigua, participantes inválidos, un resultado `validated`
incoherente o un documento que no cabe en una única página ni siquiera con el
preset `dense`. En overflow no se recortan partidos o nombres y nunca se
entrega una segunda página.

---

# 12. Rankings

Blade muestra información calculada por el backend.

No implementa algoritmos de clasificación.

---

# 13. UX administrativa

Debe priorizar:

- claridad;
- tareas pendientes;
- acciones seguras;
- separación entre estados administrativos y deportivos;
- coherencia visual;
- prevención de errores.

---

# 14. Gestión CMS

El panel administrativo incluye gestión básica de páginas y bloques CMS.

Responsabilidades actuales:

- listar páginas CMS;
- crear páginas siempre como borrador;
- editar título, `slug`, estado, fecha de publicación y campos SEO después del alta;
- cambiar entre borrador y publicada mediante el formulario de edición;
- presentar como Programada una página `published` cuya fecha sea futura;
- impedir la publicación de páginas sin bloques y proteger el último bloque de las páginas `published`;
- interpretar las fechas de edición en la zona configurada por Laravel;
- mantener visible el número de bloques asociados;
- crear, editar, ordenar manualmente y eliminar bloques estructurados.
- mantener los slugs institucionales enlazados desde la navegación pública cuando se quiera editar su contenido.

La subida real de imágenes y documentos se incorporará en una fase posterior.
Los bloques de enlace aceptan rutas internas, `http(s)` y, desde 7C.1, un
`mailto:` con una dirección válida. Imágenes y galerías no aceptan `mailto:`;
`tel:` y los esquemas peligrosos continúan fuera de la allowlist.

La gestión genérica ya ha sido auditada y endurecida. En 7C.1 se confirma que
puede preparar manualmente `nosotros`, `contacto`, `federarse` y `documentos`
como páginas estructuradas, siempre primero en borrador. No existe preview
público de borradores, upload o historial; la guía y los gates se documentan en
`17-club-technical-preparation-and-contact.md`. La existencia del CRUD no
autoriza por sí sola contenido, imágenes o publicación.

## Solicitudes de contacto

La sección `Contacto` lista 25 solicitudes por página, muestra conteos, filtra
por `new`, `read` o `closed` y por estado de notificación, y permite ver el
mensaje original. Un administrador activo puede marcar como leída, cerrar,
reintentar una notificación fallida/desactivada dentro del límite, colocar o
liberar un hold y anonimizar una solicitud cerrada cuyo plazo venció. Las
acciones usan sesión, `IsAdmin`, CSRF y Requests validados.

No se permite editar mensaje, alterar consentimiento/versión, reabrir,
exportar, adjuntar o responder desde Blade. El panel muestra aviso, fechas,
estado de correo e historial sanitizado, pero no la IP ni su hash. Identifica
legados sin versión y datos anonimizados. El
formulario público está desactivado por defecto y la administración no puede
activar flags de entorno.

## Colaboradores institucionales

`/admin/sponsors` es el CRUD Blade, bajo sesión, CSRF, `IsAdmin` y requisito de
administrador activo. La UI usa “Colaboradores”, aunque el modelo de dominio es
`Sponsor`. Permite nombre público, logo obligatorio al crear y opcional al
editar, web HTTPS opcional, orden, activación e inicio/fin opcionales. No admite
descripción comercial, HTML, CTA, placement, target editable o tracking.

El índice presenta miniatura privada, web, orden, ventana y uno de cuatro
estados calculados: Inactivo, Programado, Activo o Expirado. El preview
administrativo puede leer cualquier registro; la ruta pública sólo un Sponsor
efectivo. La URL rechaza esquemas no HTTPS, protocolo relativo, credenciales y
caracteres de control. El nombre constituye el texto alternativo del logo.

Create, replace y destroy siguen el lifecycle de ADR-043: el objeto nuevo se
compensa si falla MariaDB; al reemplazar se bloquea la fila y el objeto viejo
se borra sólo después del commit; al eliminar se confirma primero la fila. Un
fallo de cleanup posterior queda registrado sin restaurar una fila ya
confirmada. No se crean roles nuevos ni una administración publicitaria.

## Foto de perfil de cuentas

7F.2D no crea un gestor administrativo de fotos. El propio usuario gestiona su
foto desde React en Mi Panel. El borrado real de una cuenta desde
`Admin\UserController` captura sólo una key `avatars/` válida, confirma primero
la eliminación de la fila y limpia después el objeto. Un fallo de cleanup se
registra sin PII, key ni restauración artificial de la cuenta. El borrado de un
perfil `Player` no elimina el `User` ni su foto.

El panel no puede publicar, sustituir o consentir fotos en nombre del usuario.
La autorización de identidad deportiva de menores tampoco habilita fotografía.

## Noticias

`/admin/news-articles` es el módulo Blade independiente de `CmsPage`, protegido
por sesión, CSRF, `IsAdmin` y administrador activo. El índice pagina 25
registros y muestra título, estado derivado, fecha, presencia de imagen y
acciones. Create siempre da de alta un borrador; Edit permite guardar borrador,
publicar ahora, programar, volver a borrador, reemplazar imagen, retirarla sólo
en borrador y hacer soft delete.

Los Form Requests permiten únicamente título, slug cuando aún es mutable,
extracto manual, cuerpo de texto plano, portada, alt, crédito, procedencia
privada, confirmación de derechos, SEO, estado y fecha. Para publicar se exige
imagen, alt, procedencia y confirmación expresa de que el Club ya dispone de
derechos suficientes. El panel advierte que el checkbox registra una revisión,
pero no crea consentimiento ni cubre automáticamente personas o menores.

El slug queda inmutable desde la primera asignación de `published_at`, incluso
si la noticia vuelve a borrador. Una publicación ya efectiva conserva su fecha
histórica; una programación futura sí puede reajustarse antes de hacerse
efectiva. Sustituir imagen reinicia alt, crédito, procedencia y confirmación si
no se aportan de nuevo. No hay preview público de borradores, recuperación de
eliminadas, HTML, Markdown, tags, autor público ni roles nuevos.

### Editor por bloques (N1)

Lo anterior describe las noticias de texto, que conservan su formulario. **Crear noticia** pide solo título y resumen,
crea un borrador por bloques y abre su editor, con el contenido a un lado y la publicación, la portada, el slug y el SEO
al otro. Los bloques se añaden entre los existentes, se duplican, se eliminan y se ordenan arrastrando o con los botones
Subir y Bajar.

- Requiere JavaScript (`public/js/news-editor.js`, sin dependencias). Guarda con `fetch`: si el servidor rechaza el
  guardado, el contenido y el archivo de portada elegido siguen en la página.
- Las imágenes interiores se suben de una en una a `POST /admin/news-articles/{id}/images` y quedan pendientes hasta
  guardar. Su vista previa usa una ruta administrativa que comprueba a qué noticia pertenecen.
- Los derechos de una imagen interior se confirman una vez por imagen; los de la portada, en cada guardado como
  publicada, igual que en las noticias de texto.
- No hay autoguardado. El navegador avisa antes de salir con cambios sin guardar.
- **Vista previa** (N3) abre en otra pestaña el último contenido guardado, también en borrador. **Al compartir el enlace**
  muestra el título, la descripción y la imagen que recibirían las redes. Ambas son orientativas, exigen administrador,
  usan rutas de `/admin` y no publican nada. Las noticias de texto no las tienen.

---

# 15. Funcionalidades futuras

- pagos online;
- notificaciones;
- asignación automática de categoría;
- sugerencias de categoría;
- filtros avanzados;
- auditoría ampliada;
- panel de métricas avanzado;
- cola administrativa específica de reprogramaciones;
- coordinación de disponibilidad entre categorías;
- gestión de documentos públicos (subida segura, visibilidad);
- activación productiva del formulario institucional de contacto.

---

## Mantenimiento

Cuando cambie el flujo administrativo este documento deberá actualizarse.
