# Dominio funcional — Galotxas

## Propósito

Este documento describe el funcionamiento funcional del sistema Galotxas.

Su objetivo es explicar cómo se desarrolla una competición desde el punto de vista del negocio, independientemente de su implementación técnica.

Las entidades se definen en `00-glossary.md`. Este documento se centra en los procesos.

---

# 1. Principios del dominio

El dominio deportivo ejecutable de Galotxas se basa en los siguientes principios:

- El backend constituye la fuente de verdad de las reglas ejecutables y los datos funcionales del sistema.
- Las reglas deportivas nunca se implementan en el frontend.
- La organización de las competiciones corresponde al administrador.
- La participación de un jugador siempre está supervisada mediante un flujo administrativo.
- Los rankings vivos únicamente utilizan partidos validados; eso no crea ni
  sustituye una versión oficial persistida de categoría.
- La estructura deportiva debe ser consistente y trazable.

---

# 2. Actores

## Usuario

Persona con una cuenta autenticada en la plataforma.

Puede acceder a funcionalidades privadas según su rol.

## Jugador

Perfil deportivo asociado a un usuario.

Es la persona que puede solicitar participar en campeonatos y competir cuando la administración lo autoriza.

`nickname` es un apodo deportivo opcional, no un nombre de pila. Cuando existe
se normaliza a NFC, elimina espacios exteriores y colapsa los interiores; su
valor no vacío es único bajo la collation de MariaDB. `license_number` también
es opcional y único, pero es un dato informativo no verificado: no acredita
federación, elegibilidad ni edad. El `slug` se asigna al crear el perfil y queda
estable aunque cambien el apodo o la cuenta asociada.

## Administrador

Responsable de gestionar la competición.

Entre sus funciones se encuentran:

- crear temporadas;
- crear campeonatos;
- crear categorías;
- revisar solicitudes;
- asignar jugadores;
- crear equipos de dobles;
- generar calendarios;
- validar resultados;
- gestionar incidencias.

---

# 3. Flujo principal

El flujo habitual de una competición es el siguiente:

1. El administrador crea una temporada.
2. Dentro de la temporada crea uno o varios campeonatos.
3. Cada campeonato contiene una o varias categorías.
4. Un usuario se registra en la plataforma.
5. Si desea competir, crea su perfil de jugador.
6. El jugador solicita la inscripción a un campeonato abierto.
7. El administrador aprueba o rechaza la solicitud.
8. Si la solicitud es aprobada, el administrador asigna al jugador a una categoría mediante `CategoryRegistration`.
9. En campeonatos de dobles se crean los equipos correspondientes.
10. Se crean los participantes competitivos (`CategoryEntry`).
11. Se generan las fases de competición.
12. Los partidos enfrentan participantes competitivos.
13. Los resultados se validan.
14. Se actualizan clasificaciones y rankings.

---

# 4. Modalidades deportivas

Actualmente el sistema contempla dos modalidades:

## Singles

La unidad competitiva final es un participante competitivo que referencia a un jugador.

## Doubles

La unidad competitiva final es un participante competitivo que referencia a un equipo.

Aunque ambas modalidades comparten gran parte del flujo, algunos procesos son específicos de dobles.

---

# 5. Organización de la competición

La jerarquía deportiva es:

Temporada
→ Campeonato
→ Categoría
→ Participante competitivo (`CategoryEntry`)
→ Fase (Liga / Copa)
→ Partido

Esta estructura constituye la organización oficial del dominio.

## Clasificación estructural de categorías

`Category.age_group` usa `CategoryAgeGroup`: `open` (Abierta) y `youth`
(Juvenil). Clasifica la categoría, no la edad de cada participante; nunca se
infiere del nombre, nivel, género, modalidad, ID u orden de creación. El campo
DB es nullable para preservar legacy sin backfill; NULL se muestra como
«Sin clasificar» y continúa legible. Crear o editar por administración exige
clasificación explícita. Género y nivel conservan sus dimensiones propias.

## Ciclo de vida de temporada y oficialidad

`SeasonStatus` admite `planned`, `active`, `finished` y `cancelled`. Las nuevas temporadas nacen `planned`; el default histórico `pending` ya no forma parte de este contrato. El dominio admite cero o una temporada `active`, pero nunca dos o más. Backend y MariaDB son la fuente de verdad de esta invariante: React no la impone y puede conservar el fallback defensivo de presentación introducido en 6.F.2 sin convertirlo en una regla deportiva del cliente.

Los estados `finished` y `cancelled`, tanto en `Season` como en `Championship`, describen el ciclo administrativo u operativo. No certifican un resultado, no crean un snapshot oficial y no exigen que todos los resultados deportivos existan. En particular, una entidad `cancelled` nunca requiere resultado oficial; `finished` tampoco implica ni garantiza oficialidad y no sustituye el dominio de resultados oficiales persistido desde 6.F.3B.

## Visibilidad pública de la competición

Temporadas, campeonatos y categorías disponen de una visibilidad pública declarada mediante `is_public`. Esta propiedad representa la intención administrativa de que la entidad pueda formar parte de la experiencia pública y es independiente de su estado operativo, sus fechas, la apertura de inscripciones, el calendario o los resultados.

Los nuevos registros son privados por defecto. La incorporación inicial del campo conserva como públicos los registros que ya existían para no alterar su accesibilidad previa.

La declaración respeta la jerarquía Temporada → Campeonato → Categoría:

- una temporada puede marcarse pública o privada libremente;
- un campeonato sólo puede marcarse público si su temporada es pública;
- una categoría sólo puede marcarse pública si su campeonato y la temporada del campeonato son públicos.

La visibilidad efectiva es la conjunción de la rama completa: una temporada exige su propio flag; un campeonato, su flag y el de su temporada; una categoría, su flag y los de campeonato y temporada. Partidos, calendarios, clasificaciones, rankings e inicio de inscripciones públicas heredan el requisito de la entidad de la que dependen. Las consultas públicas aplican esta regla sin inferirla del estado operativo.

Ocultar una temporada o un campeonato no modifica automáticamente los flags de sus descendientes. La rama queda efectivamente privada por su padre, pero los valores propios se conservan. Al restaurar el padre reaparecen únicamente los descendientes que continúan declarados públicos.

### Fecha de publicación

Crear, editar y publicar son hechos distintos. `published_at`, en campeonatos y categorías, es la **primera vez que la entidad se declaró pública** estando su rama publicada ([ADR-066](07-decisions.md#adr-066--fecha-de-primera-publicación-y-novedades-públicas-por-consulta)). No es `created_at` ni `updated_at`.

- Editar, ocultar o volver a publicar conserva la primera fecha, igual que en Noticias.
- Ocultar un padre no la modifica en sus descendientes. Mientras la rama está oculta no hay novedad; al restaurarla reaparece con su fecha original.
- Sin fecha significa «desconocida». La entidad es pública con normalidad, pero no se anuncia como novedad.
- La fecha no concede visibilidad: la decide siempre la jerarquía vigente.

### Novedades públicas

Una novedad es la proyección de algo que es público ahora: una noticia efectivamente publicada, un campeonato o una categoría con fecha de publicación, o un resultado oficial vigente de Liga o Copa. No se guarda ni se dirige a nadie en particular, y desaparece cuando su origen deja de ser público o se reabre. Validar un partido no es oficializar un resultado y no genera novedad. Los comunicados del club son noticias.

### Notificaciones generales y personales

| Perfil | Generales | Personales |
|---|---|---|
| Visitante sin sesión | No | No |
| Usuario registrado activo | Sí | Según destinatario |
| Usuario con perfil de jugador | Sí | Según destinatario |

- **Generales:** las novedades anteriores, iguales para todas las cuentas activas. No tienen lectura individual, contador ni historial.
- **Personales:** avisos dirigidos a quienes afecta un acontecimiento. Dependen de sus reglas de destinatarios, no de tener perfil de jugador.

Una cuenta tiene **novedades pendientes** si hay alguna vigente posterior a la más reciente que se le ha mostrado. Se guarda esa única fecha por cuenta, no una lectura por novedad:

- sin consulta previa, cualquier novedad vigente está pendiente;
- mostrar «Novedades del club» las da todas por consultadas, sin abrirlas una a una; la referencia nunca retrocede;
- republicar algo con una fecha ya consultada no vuelve a avisar; oficializar de nuevo un resultado reabierto sí, porque es otro acontecimiento;
- es independiente de los avisos personales y de su lectura.

Solo se reserva a las cuentas el servicio que reúne las novedades. Las noticias, competiciones, calendarios y resultados anunciados siguen siendo públicos sin cuenta ([ADR-065](07-decisions.md#adr-065--sistema-de-notificaciones-interno-progresivo-y-separado-por-canales)).

## Portadas opcionales de competición

Cada `Season`, `Championship` y `Category` puede tener una única portada
opcional propia. Las tres referencias son independientes: no existe galería ni
herencia o fallback automático de Temporada a Campeonato o de Campeonato a
Categoría. La ausencia de portada no cambia el dominio deportivo, la
visibilidad ni la presentación previa sin imagen.

`seasons.image_path`, `championships.image_path` y `categories.image_path` son
nullable y conservan una object key opaca de la multimedia gestionada. La
incorporación del campo de Temporada fue aditiva y sin backfill. Estas imágenes
son contenido visual administrativo: no afectan a resultados, rankings,
snapshots oficiales ni reglas de reapertura.

---

# 6. Gestión de resultados

Los resultados forman parte del dominio deportivo.

Solo los partidos validados afectan a los cálculos deportivos vivos. Esa
validación no crea por sí sola un `CategoryOfficialResult`.

El flujo vigente desde R1 ([ADR-064](07-decisions.md)) es el siguiente:

1. **Validación directa.** Un participante de cualquiera de los dos lados introduce el resultado de un partido `scheduled` sin reportes y lo confirma expresamente. Su reporte y el partido quedan `validated`, con tanteo y ganador. El autor figura en `submitted_by` y en `validated_by`: no se simula ninguna confirmación del rival.
2. **Discrepancia.** Un participante del lado contrario puede comunicar un tanteo diferente. Ambos reportes pasan a `conflict` y el partido queda `under_review`, sin tanteo, ganador ni autoría vivos. Es una opción, no una acción pendiente.
3. **Resolución.** Un administrador fija el resultado mientras el partido está `under_review`: conserva el primero, acepta el segundo o establece un tercero válido. Se vuelven a validar las reglas deportivas y queda registrado en `validated_by`.

La discrepancia solo se admite mientras el resultado procede íntegramente de la validación directa del rival. Deja de admitirse si la organización ha intervenido en el resultado, si ya se resolvió una discrepancia, si existe resultado oficial, si la categoría está archivada, si hay una retirada que protege el partido o si ya existen la final o el tercer puesto derivados de esa semifinal, también en Copas antiguas sin sorteo acreditado. No hay otro plazo.

El **tercer puesto** depende de la versión oficial de la Copa. En v1 queda fuera del resultado oficial, así que conserva su edición histórica y sigue admitiendo discrepancia con la Copa oficializada, sin alterar la versión emitida. En v2 forma parte del resultado oficial y queda protegido, igual que las semifinales y la final, hasta la reapertura.

Cambiar solo la fecha o la pista no la impide.

El autor no puede corregir su propio resultado: la rectificación corresponde a la organización.

**Presentación.** Antes de enviar el primer resultado, la pantalla del partido pide confirmarlo mostrando participantes y tanteo. Con el partido validado muestra el resultado registrado y, aparte, las declaraciones originales como histórico: tras una resolución administrativa pueden no coincidir. La interfaz habla de «resultado validado», nunca de resultado oficial, porque la oficialización es otra operación.

**Compatibilidad histórica.** Los reportes que ya estaban pendientes antes de R1 (partido `submitted`, un único reporte del rival y ningún resultado) terminan por el flujo anterior: el rival confirma el mismo tanteo o comunica otro. No se validan automáticamente y ningún partido nuevo puede entrar en ese estado. Un resultado provisional de la organización sin reportes, o los reportes de un partido que la organización devolvió a `scheduled`, no habilitan a los participantes: decide la organización.

La resolución administrativa es atómica: bloquea el partido, fija tanteo y ganador, y lo mueve a `validated`. Los dos reportes originales permanecen inmutables en estado `conflict`, incluidos sus autores, comentarios y tanteos, como trazabilidad del desacuerdo. El modelo actual no dispone de un campo adicional para un motivo administrativo.

Cada lado dispone de un único reporte inmutable por partido. En dobles, cualquiera de los miembros representa al lado: una vez que uno ha reportado, su compañero no puede sustituir el reporte ni confirmar el del rival. Tampoco el mismo jugador puede reenviar y sobrescribir su reporte.

Los tanteos son enteros no negativos, no admiten empate y deben respetar el objetivo de la modalidad: 10 juegos en individuales y 12 en dobles. El comentario es opcional y tiene un máximo de 2.000 caracteres.

Los estados `validated`, `cancelled`, `postponed` y `under_review` están cerrados al envío o confirmación de reportes. La discrepancia sobre un partido `validated` es una operación distinta y explícita: un segundo envío simultáneo nunca se convierte en discrepancia. El proceso de envío, comparación y cambio de estado se ejecuta atómicamente para no dejar reportes o estados parciales ante un error.

Mi Panel resume la intervención que corresponde al jugador en cada partido. Un partido programado sin reportes genera la acción de introducir el resultado. Un reporte rival pendiente, anterior a R1, genera la acción de confirmarlo o revisarlo desde el workflow. Un resultado validado directamente no genera ninguna. Cuando el partido está `under_review`, puede aparecer como aviso informativo, pero nunca como acción editable. Los estados `validated`, `cancelled` y `postponed` no generan acciones pendientes.

## Resultado oficial versionado de categoría

6.F.3B incorpora el agregado persistente `CategoryOfficialResult`. Cada versión
pertenece a una categoría y exactamente una parte de la competición, `league`
o `cup`:

```text
Category
└── CategoryOfficialResult versión N [league | cup]
    ├── filas de Liga
    ├── campeón de Copa
    ├── snapshots de partidos
    └── fuente y participantes históricos (Liga v2)
```

El lifecycle sólo admite `official` y `reopened`; no existe estado `draft`.
La ausencia de una versión vigente significa que esa parte todavía no es
oficial. Reabrir una versión conserva su historial y libera el slot vigente
para que una versión posterior pueda oficializarse: por ejemplo,
`v1 official → v1 reopened → v2 official`. Liga y Copa son partes
independientes, por lo que una categoría puede mantener simultáneamente una
versión oficial de cada una, pero nunca dos versiones oficiales de la misma
parte.

Una versión de Liga congela la clasificación oficial, que en v2 corresponde
a los elegibles E. Incluye posición, referencias
de origen, tipo e identidad de la entrada, partidos jugados, victorias,
derrotas, puntos, juegos a favor, juegos en contra y diferencia de juegos,
incluidos valores negativos. Una versión de Copa congela exclusivamente el
campeón y su entrada, jugador o equipo, partido Final e identidad; 6.F.3B no
modela subcampeón ni tercer puesto. Ambas partes conservan snapshots de los
partidos fuente con ronda, `stage`, lados local/visitante, tanteos y ganador.
Estas fotografías no se recalculan en lectura aunque después cambien los datos
vivos.

La identidad histórica minimizada se guarda como `display_name_snapshot`; la
proyección pública separada usa `public_display_name` y queda preparada para
marcar una anonimización futura mediante `public_anonymized_at`. Los snapshots
no incorporan DNI, correo, teléfono, dirección, nacimiento, licencia,
representante, tokens de autenticación, evidencias, notas privadas ni
fotografía. La acción de anonimizar no forma parte todavía del dominio
ejecutable.

Los identificadores `source_*` aportan trazabilidad probatoria, no una
dependencia destructiva con los registros vivos. El historial impide borrar su
categoría —y, transitivamente, sus ancestros—; eliminar una cuenta de actor
conserva la versión y el nombre snapshot aunque el identificador pase a
`NULL`. Los hijos de 6.F.3B usan `CASCADE` respecto de la eliminación técnica
de su propia versión. Las FK de la fuente y participantes v2 usan `RESTRICT`. No existe una operación normal de borrado de resultados
oficiales y 6.F.3B no afirma haber corregido todas las cascadas heredadas del
dominio competitivo.

La persistencia nace vacía: no hay backfill ni conversión automática de
partidos validados, rankings dinámicos o estados `finished` en historia
oficial. La oficialidad tampoco depende de que `Season.status` o
`Championship.status` sean `finished`: esos estados continúan siendo
administrativos y `Category` no dispone de un estado `finished` implícito.

### Oficialización y reapertura de Liga

B3 activa `league-source-v2` para toda nueva oficialización ordinaria de
Liga. La disponibilidad exige una generación acreditada, correspondencia
entre el calendario original acreditado y los emparejamientos conservados,
revisiones completas y observaciones causales para las retiradas. El mínimo
es de dos participantes elegibles. Con cero o uno la Liga sigue sin
oficializarse. Las cancelaciones causales acreditadas y las anulaciones legacy
probadas se conservan como evidencia histórica. Un calendario incompleto,
ambiguo o discordante, un partido pendiente o un empate deportivo residual
impide emitir. La mera existencia de un manifest no acredita el conjunto.

La preparación comprueba las mismas reglas deportivas que la emisión. Distingue
la Liga vigente, la categoría archivada, los impedimentos deportivos, la
procedencia insuficiente y las incoherencias de integridad. La confirmación
revalida con los locks de la categoría y exige administrador activo.

La clasificación oficial comprende los elegibles E. La evidencia conserva el
conjunto histórico P y los snapshots de todos los resultados genuinos, también
ante retirados. Un retirado conserva su identidad histórica, sin posición
oficial. El digest SHA-256 cubre la fuente deportiva canónica. La identidad
pública, resuelta al emitir, se conserva en las proyecciones persistidas. Las
versiones históricas `league-source-v1` conservan sus bytes y sus snapshots.

Reabrir exige el resultado vigente esperado, administrador activo, categoría
sin archivar y motivo normalizado. Se verifican los hijos v2 antes y después
del cambio. La raíz pasa a `reopened`, libera el slot vigente y guarda el
instante, actor y motivo de reapertura. Se conservan la evidencia y la
auditoría de emisión. La próxima oficialización crea el ordinal consecutivo
con fuente v2. También es posible reabrir una versión histórica v1. Cuando la
procedencia para la siguiente versión es insuficiente, la operación se
rechaza y el histórico queda intacto.

La Copa vigente y la Liga mantienen slots e historiales propios. Copa
conserva los vetos que afectan a sus fuentes deportivas después de reabrir
Liga. [Contrato B3](36-league-provenance-and-official-evidence.md#b3--activación-operacional).

**B4.1 — Copa desde la Liga oficial.** Una reapertura ordinaria de Liga se
rechaza mientras exista un cuadro de Copa vivo generado desde su clasificación
oficial. Las renuncias de Copa previas al sorteo no modifican la Liga y
sobreviven a su reapertura. [Contrato B4](41-cup-withdrawals.md).

### Oficialización y reapertura de Copa

6.F.3E extiende el lifecycle oficial versionado a la Copa. La fuente de verdad
para el seeding es la clasificación de Liga viva calculada sobre el estado
bloqueado en la propia transacción; no se exige que exista una versión oficial
de Liga y tampoco se reutiliza como autoridad un ranking que vuelva a consultar
la base de datos fuera de esos locks.

La readiness exige al menos cuatro entradas aprobadas y coherentes con la
modalidad, cuatro seeds deportivos inequívocos y una estructura de Copa
inequívoca: exactamente una ronda de semifinales con dos partidos y una ronda
Final con un partido. Los cruces deben ser 1.º contra 4.º y 2.º contra 3.º,
todos los partidos decisivos deben estar `validated`, con tanteo y ganador
válidos, y los finalistas deben coincidir exactamente con los ganadores de las
semifinales. Un empate no resuelto que afecte al Top 4 o al corte 4.º/5.º
impide oficializar; los desempates técnicos por nombre o ID nunca deciden un
seed oficial.

El tercer puesto es opcional y sólo se reconoce cuando existe como una única
ronda estructural `third_place`. No decide el campeón, no forma parte de la
readiness deportiva, no se incluye en snapshots ni en el digest y puede seguir
editándose aunque exista una Copa oficial vigente. Una estructura ambigua o
duplicada sí hace fallar la readiness.

Al oficializar se crea una nueva versión `cup` con un único campeón
minimizado, exactamente tres snapshots —dos semifinales y Final—, actor y un
`source_digest` SHA-256 canónico `cup-source-v1`. El digest incluye reglas,
seeds, composición fuente, partidos decisivos y campeón; excluye nombres,
proyección de identidad, actor, fecha de oficialización, pista, fecha
programada, metadatos editoriales y tercer puesto.

Reabrir modifica únicamente estado y metadatos de reapertura, libera
`current_slot` y conserva intactos digest, campeón y snapshots. Una nueva
oficialización crea la siguiente versión contigua. Una Copa oficial bloquea
semifinales, Final y las mutaciones de Liga o participantes de las que depende
su seeding; reabrir Copa libera sus partidos decisivos, salvo cualquier bloqueo
independiente que continúe imponiendo una Liga oficial. Liga y Copa conservan
historial y slot propios y no se reabren en cascada.

### Administración e histórico Blade

6.F.3F expone el agregado oficial existente en el detalle administrativo de
categoría mediante la card «Resultados oficiales». Liga y Copa se presentan y
gestionan de forma independiente. Cuando una parte conserva una versión
`official` vigente, el panel muestra su estado, versión, fecha, actor snapshot
y accesos al detalle y a la reapertura; no ofrece una nueva oficialización.

Si no existe una versión vigente, el panel consulta la readiness real del
backend. El estado READY ofrece una acción POST de oficialización con
confirmación. El estado NOT READY muestra los motivos seguros traducidos a
mensajes administrativos en español y un control visual y funcionalmente
deshabilitado, sin formulario POST accionable. Blade no calcula reglas
deportivas ni duplica los guards del dominio.

El histórico compacto reúne todas las versiones de Liga y Copa. Cada detalle
es read-only y consume únicamente evidencia persistida: la Liga presenta su
ranking snapshot y sus partidos; la Copa, el campeón snapshot y los tres
partidos decisivos. No se inventan subcampeón o tercero ni se reconstruyen
identidades históricas desde entidades vivas.

La reapertura usa una pantalla de confirmación y exige un motivo de hasta 2.000
caracteres. El resultado debe pertenecer a la categoría y continuar siendo la
versión `official` vigente de su parte; esta última condición también se
verifica dentro del servicio transaccional. Las acciones delegan en los
servicios de dominio de officialize/reopen existentes. 6.F.3F no añade
migraciones, API pública, React, anonimización ni borrado de historia.

### Lectura pública del resultado oficial vigente

6.F.3G incorpora
`GET /api/v1/categories/{category}/official-results` como lectura pública sin
autenticación. La categoría debe ser efectivamente pública junto con su
campeonato y temporada; una rama privada o inexistente responde `404`. Los
estados operativos de esas entidades no crean, sustituyen ni ocultan la
oficialidad.

Liga y Copa se proyectan de forma independiente y exclusivamente desde su
versión `official` vigente. Una parte sin versión vigente o cuya última versión
está `reopened` devuelve `null`, aunque exista clasificación o cuadro vivo. El
endpoint no publica histórico, no reconstruye resultados desde partidos y no
recalcula el ranking.

La Liga expone el ordinal, fecha de oficialización y filas persistidas de
clasificación, que corresponden a E en v2. Las ordena por `position` e incluye
tipo, identidad pública congelada y estadísticas del snapshot. La evidencia
v2 se verifica íntegra antes de publicarlas. La Copa expone versión, fecha y únicamente el campeón persistido. La
identidad procede siempre de `public_display_name`; si el snapshot está
anonimizado o el nombre público es nulo o vacío, la salida es exactamente
`Participante`, sin recurrir al `display_name_snapshot` interno.

**Identidad histórica y autorización efectiva (G0.5b-FIX).** La identidad
congelada es la histórica y nunca se reescribe ni se sustituye por otra más
reciente. Su publicación depende además de la autorización efectiva en el
momento de la lectura. Un menor solo conserva su identidad congelada mientras
su autorización vigente produzca exactamente esa identidad. Revocada,
caducada, sustituida o con el flag desactivado, se publica `Participante`.
También se publica `Participante` cuando el jugador no existe o no consta su
fecha de nacimiento. Las entidades vivas solo se leen para esa decisión, nunca
como fuente del nombre. Se aplica igual a Liga y Copa, v1 y v2.
[Regla](21-privacy-hardening-and-public-identity.md#identidad-histórica-y-autorización-efectiva-en-resultados-oficiales-g05b-fix).

Los identificadores y metadatos internos, fuentes, digest, actores, reapertura
y evidencia de partidos quedan fuera del contrato mediante Resources públicos
con allowlists. Si una versión oficial vigente carece de las filas de Liga o
del campeón de Copa obligatorios, la lectura falla cerrada con un `500`
genérico para todo el agregado y nunca fabrica un payload parcial o un fallback
vivo.

### Presentación React del resultado oficial

6.F.4 consume exclusivamente esta lectura para atribuir oficialidad en React.
El resumen de categoría proyecta las tres primeras filas disponibles del
`league.ranking` persistido, respetando su orden y `position`, y el nombre de
`cup.champion`; el Top 3 es una decisión de presentación y no una nueva regla
deportiva ni un ranking calculado por el cliente. La vista de clasificación usa
la tabla snapshot completa cuando existe Liga oficial, y la vista de Copa
presenta como campeón únicamente el snapshot vigente.

Los standings, el schedule y el `winner_entry` de una Final validada continúan
representando estado vivo. Si `league` es `null`, la clasificación viva puede
mostrarse como «Clasificación actual», nunca como oficial; si `cup` es `null`,
el cuadro puede mostrar el ganador de la Final, pero no proclama campeón. Un
fallo de `official-results` es fail-soft para las vistas vivas y tampoco las
convierte en fallback oficial. React no presenta versión, fecha, actor, digest,
reapertura, motivo ni otros metadatos administrativos de oficialidad.

## Exportación PDF operativa de categoría

6.F.3D.1 permite descargar desde administración una representación operativa
del estado `live` actual de una categoría. Liga y Copa se incluyen como partes
independientes en el mismo PDF; puede existir sólo una de ellas, mientras una
categoría sin partidos no ofrece la exportación.

El documento sólo muestra tanteo cuando el partido está `validated` y sus
valores, ganador y modalidad son coherentes con las reglas deportivas.
`scheduled`, `submitted` y `under_review` no publican marcador;
`postponed` muestra «Aplazado» y `cancelled`, «Cancelado». La identidad se
proyecta mediante `PublicPlayerIdentityService` y excluye la PII
administrativa.

Esta descarga no lee `CategoryOfficialResult` ni sus snapshots, no se
persiste y no constituye un certificado histórico. Refleja los datos vivos en
el instante de la petición y puede cambiar tras una rectificación posterior;
el resultado oficial versionado descrito arriba sigue siendo la única evidencia
histórica persistida.

## Protección de la evidencia oficial vigente

6.F.3C protege los datos vivos que sirven de fuente a un resultado oficial
vigente. Un resultado histórico ya `reopened` no congela las mutaciones
ordinarias, aunque continúa impidiendo el borrado de su categoría y ancestros
por la integridad histórica.

La matriz de protección es deliberadamente asimétrica:

- un cambio de resultado o estructura de Liga se bloquea si la categoría tiene
  un resultado oficial vigente de Liga o de Copa, porque el cuadro de Copa
  depende del ranking y del seeding de Liga;
- una mutación de semifinal o Final de Copa se bloquea cuando existe un
  resultado oficial vigente de Copa; un oficial únicamente de Liga no impide
  construir la Copa;
- altas, bajas y cambios en participantes, inscripciones, equipos o miembros se
  bloquean ante un oficial vigente de cualquiera de las dos partes;
- el tercer puesto no forma parte del resultado oficial v1 y puede cambiar sólo
  cuando se identifica estructuralmente de forma inequívoca; cualquier partido
  cuya clasificación sea ambigua falla de forma cerrada ante un oficial
  vigente.

La protección abarca marcador, ganador, estado y validación del partido,
fecha, hora, pista, rondas y estructura, generación o regeneración de Liga y
Copa cuando corresponda, composición de participantes, borrados de la
jerarquía y cambios del tipo de campeonato que alteren sus reglas. No existe
bypass administrativo, force-delete de un oficial ni reapertura en 6.F.3C.

Los estados administrativos de temporada y campeonato —incluidos `finished` y
`cancelled`—, la visibilidad pública, el contenido editorial, el nombre vivo de
equipos y la identidad, perfil o fotografía actuales de jugadores permanecen
separados de la evidencia snapshot y pueden seguir modificándose. Estas
ediciones no oficializan, reabren ni recalculan un resultado deportivo.


## Particularidades de Copa

La Copa utiliza el mismo `GameMatch`, workflow de reportes y resolución de
conflictos que la Liga. No existe una segunda lógica de resultados para las
eliminatorias.

El flujo implementado tiene dos pasos manuales:

1. tras completar operativamente la Liga, se generan las semifinales desde las
   cuatro primeras posiciones: 1.º contra 4.º y 2.º contra 3.º;
2. cuando existen exactamente dos semifinales validadas, con ambos tanteos
   oficiales y sin empate, se generan la Final con sus ganadores y el partido
   por el tercer y cuarto puesto con sus perdedores.

Las rondas quedan identificadas estructuralmente como `phase=cup` y con
`stage=semifinal`, `stage=final` o `stage=third_place`; el nombre visible no es
la autoridad para la experiencia pública. Desde 5.7-F5, `GenerateCupService`
crea partidos `scheduled` con fecha y Venue reales, sujetos a ocupación global.
`ChampionshipCalendarWindow` comparte con Liga los dos últimos anclajes viernes
inclusivos entre `start_date` y `end_date`; Copa sólo usa viernes, nunca sábado:

- semifinales el primer viernes reservado, 17/18/19/20; pistas 2–5 antes de
  pista 6 overflow, incluso para primera masculina;
- tercer puesto el segundo viernes a las 17, con la misma política general;
- Final juvenil (cualquier género/nivel) y abierta mixta a las 18; abierta
  femenina a las 19; abierta masculina a las 20. NULL `age_group` aborta;
- sólo la Final de abierta masculina nivel 1 exige una pista especial:
  singles pista 4 y doubles pista 1, sin fallback si falta o está ocupada.
  Las demás Finales usan 2–5 y 6 overflow, nunca 1.

`CupSchedulePolicy` usa únicamente metadatos estructurales. No cambia ranking,
scoring ni crea placeholders. Cada generación es atómica. La regeneración de
semifinales reemplaza Copa sólo sin historia; regenerar Final/tercer puesto
reemplaza únicamente esa pareja y conserva las semifinales validadas. Estados
distintos de `scheduled`, tanteos, ganador, actores de resultados, informes,
reprogramaciones o historial oficial de Copa bloquean el reemplazo de las
filas afectadas y el borrado. Un fallo de planificación/persistencia restaura
la estructura previa. Los guards de oficialidad siguen vigentes; un oficial
únicamente de Liga no impide generar Copa.

Un resultado administrativo sólo admite tanteos con estado `submitted` o
`validated`; combinar tanteos con `scheduled`, `postponed`, `cancelled` o
`under_review` se rechaza en validación en vez de descartarlos silenciosamente.
El ganador vivo de la Final de Copa es su `winner_entry` cuando está validada;
este dato describe ese partido, no certifica al campeón oficial y nunca se
convierte en tal mediante un cálculo de React.

La experiencia pública separa las dos fases sin alterar este dominio común:
`/categories/{id}/schedule` presenta exclusivamente las rondas de Liga y
`/categories/{id}/cup` presenta el cuadro de Copa. Una ronda sólo pertenece a
la vista de Copa cuando declara conjuntamente `type=cup`, `phase=cup` y un
`stage` admitido; ni el nombre ni el orden permiten inferir una Copa legada.
## Reprogramación

El backend dispone de un workflow independiente para proponer y confirmar reprogramaciones:

1. un participante propone fecha, hora y pista;
2. el lado rival confirma la propuesta existente en lugar de crear otra;
3. al confirmar, ambas solicitudes quedan `validated` y se actualizan la fecha y la pista del partido;
4. la operación usa transacción y bloqueo del partido;
5. se rechazan colisiones exactas de pista y fecha/hora dentro del mismo campeonato.

La restricción única es por partido y lado. La implementación actual permite que el mismo jugador actualice su propuesta mientras no exista una rival; su compañero de dobles no puede sustituirla. Los partidos `validated`, `cancelled`, `postponed` o `under_review` no admiten reprogramación.

Este contrato existe en la API, pero no tiene interfaz React en el MVP. El endurecimiento adicional del workflow y su rate limiting quedan para una fase posterior.

Entre otros procesos permiten:

- determinar clasificaciones;
- alimentar rankings;
- generar fases posteriores;
- resolver posiciones finales.

Las incidencias pueden requerir intervención administrativa.

---

# 7. Rankings

El sistema mantiene distintos niveles de ranking.

Actualmente existen:

- ranking de categoría;
- ranking de campeonato;
- ranking de temporada;
- ranking histórico.

Cada uno utiliza criterios propios definidos por el dominio.

Los algoritmos concretos pertenecen a la implementación del backend.

## Reparto base de puntos

Todo partido validado distribuye exactamente tres puntos de clasificación. Si quien pierde suma menos de 8 juegos, el reparto es `3-0`; si alcanza 8 o más, el reparto es `2-1`. La regla es simétrica respecto al lado local o visitante y se aplica tanto a individuales como a dobles. Los empates no son resultados deportivos válidos y el cálculo falla explícitamente si recibe uno.

Los rankings de categoría aplican esos puntos a la entrada competitiva. Los rankings agregados de campeonato, temporada e histórico parten del mismo reparto base, lo distribuyen entre jugadores según la contribución ya definida para individuales o roles de dobles y aplican después el multiplicador del nivel de categoría para obtener los puntos ponderados. Mi Panel reutiliza el ranking de categoría y no mantiene una fórmula propia.

El alcance de rondas no cambia con esta regla: categoría agrega únicamente rondas de liga, mientras campeonato, temporada e histórico agregan partidos validados de todas las rondas de su ámbito, sujetos a la elegibilidad por retirada descrita a continuación. Estos rankings vivos se calculan dinámicamente desde `game_matches`, por lo que reflejan la regla vigente en la siguiente consulta y no requieren migración ni backfill. Los snapshots de `CategoryOfficialResult` son otra fuente histórica y nunca se recalculan de este modo.

Por tanto, una Copa validada no altera la clasificación de categoría ni Mi
Panel, que reutiliza ese cálculo de Liga, pero sí contribuye a los agregados de
campeonato, temporada e histórico. Semifinal, Final, tercer puesto y título de
campeón no conceden bonus: se conserva exactamente el reparto base, la
contribución individual o de dobles y el multiplicador de nivel ya definidos.

### Redondeo de presentación

En los rankings agregados, los puntos ponderados, su media por partido y el porcentaje de victorias se muestran **redondeados al valor más próximo; un empate exacto se resuelve hacia arriba**. Así, 1,725 se muestra como 1,73 y 0,77625, con cuatro decimales, como 0,7763.

La regla solo afecta a lo que se muestra. Posiciones, desempates y cálculos usan los valores sin redondear, y los resultados oficiales no intervienen.

Se redondea una sola vez, desde el valor exacto. Es posible porque los puntos base son enteros, los multiplicadores de nivel tienen dos decimales y los pesos son cuartos: todo total ponderado es un múltiplo exacto de 1/400. **Un multiplicador o un peso con más precisión exige revisar esa escala** ([ADR-070](07-decisions.md#adr-070--redondeo-de-presentación-en-los-rankings-agregados)).

La generación de semifinales de copa consume el orden actual del ranking de categoría. Los cruces ya generados están persistidos y no se vuelven a sembrar automáticamente cuando cambia el cálculo; cualquier regeneración debe ser una decisión operativa explícita.

### Clasificación desde la Liga oficial (G0.3-B4.1)

B4.1 añade una generación de semifinales que parte de la versión oficial
vigente de Liga con evidencia v2, no de la clasificación viva. Los cuatro
primeros disponibles por orden oficial juegan 1 contra 4 y 2 contra 3. Una
renuncia previa al sorteo cede la plaza al siguiente disponible y no altera la
posición de Liga. Con menos de cuatro disponibles no hay Copa. Esta generación
aún no está conectada a Blade; la ruta ordinaria conserva el flujo descrito
arriba hasta activar B4.3. [Contrato B4](41-cup-withdrawals.md).

### Retiradas tras constituir el cuadro de Copa (G0.3-B4.2)

En semifinal pendiente el adversario pasa a la final y el retirado cede el
tercer puesto. Si la semifinal fue disputada y validada, se conserva su
resultado y la retirada afecta a la fase posterior pendiente. En final se
acreditan campeón y subcampeón por retirada, y en tercer puesto se acreditan
tercero y cuarto. La retirada de un integrante afecta a toda la pareja.
Las plazas del cuadro constituido conservan sus participantes.

El administrador resuelve primero cualquier reporte pendiente. La segunda
retirada de un enfrentamiento abierto conserva la resolución inicial y
acredita un impedimento para oficializar, incluido el tercer puesto.
Una resolución individual de semifinal se cierra al generar y conservar
las fases posteriores. En final y tercer puesto la frontera es la
oficialización. Quien ya terminó su participación conserva lo obtenido.

La posición por retirada queda acreditada en Copa. Los rankings conservan
los partidos genuinamente disputados y sus reglas de puntuación. Las
resoluciones no asignan tanteo, juegos, partidos jugados ni puntos por
partido. La clasificación y la evidencia de Liga conservan sus bytes.
[Contrato de retiradas de Copa](41-cup-withdrawals.md#5-b42--retiradas-tras-el-sorteo).

### Clasificación oficial de Copa v2 (G0.3-B4.3)

La clasificación exige campeón, subcampeón, tercero y cuarto. La final y el
tercer puesto se resuelven mediante validación genuina o retirada acreditada.
Un impedimento en cualquiera de ellos bloquea las cuatro posiciones. La
evidencia conserva tanto el origen de la posición como la trayectoria desde
semifinal. La reapertura libera el slot oficial y debe preservar la frontera
de cierre de las resoluciones, la versión anterior y la fuente de Liga.
La preparación, la reconstrucción, la emisión persistente, el verificador
histórico y la reapertura de v2 están activos desde Blade (B4.3c). La versión v2 continúa el ordinal de Copa de la categoría y nunca
convierte una resolución por retirada en tanteo. Con una versión v2 vigente
quedan protegidos las dos semifinales, la final y el tercer puesto; en Copa
v1 el tercer puesto conserva su edición histórica. La reapertura no permite
retiradas posteriores ni rectifica resoluciones oficializadas. La consulta
pública muestra las cuatro posiciones de v2. Los cuadros históricos v1
conservan sus fases posteriores y la consulta de su campeón.
[Contrato de Copa](41-cup-withdrawals.md#7-b43b--agregado-oficial-de-copa-v2).

## Elegibilidad competitiva tras retirada (G0.3-B1)

`CompetitiveRankingEligibilityService` excluye una entrada cuando su estado es
`withdrawn` **o** existe su registro en `category_entry_withdrawals`. Se aplica
exclusivamente en los lectores vivos de categoría y campeonato. Categoría
mantiene además su filtro previo `approved`; campeonato conserva su tratamiento
anterior de los demás estados, sin introducir una exigencia nueva de aprobación.

Categoría selecciona ambos rivales entre sus entradas elegibles antes de pasar
los partidos al calculador existente. Campeonato exige que ambos rivales estén
libres de retirada en su consulta de partidos. Si cualquiera está retirado se
excluye el partido completo: puntos, juegos, partidos jugados, victorias,
derrotas, contribuciones individuales, categorías contabilizadas y ordenación.
El retirado no recibe fila ni posición competitiva; sus rivales conservan sólo
las aportaciones de los demás partidos elegibles. Mi Panel hereda categoría.

Los partidos genuinos validados se conservan íntegros, incluidos ganador,
autoría y reportes. Temporada e histórico siguen computándolos para ambos lados
y mantienen pesos de dobles (`back=0.75`, `front=0.25`, fallback `0.50`) y
multiplicadores de nivel existentes. Una cancelación por retirada o anulación
legacy explícita queda fuera de todos estos rankings por su estado `cancelled`;
su evidencia previa no se utiliza como resultado deportivo.

Estado y evidencia discordantes se excluyen conservadoramente del cómputo
competitivo sin reparar datos. B1 no cambia la readiness. G0.3-B2.a bloquea
después cualquier retirada en la fuente v1, como se detalla a continuación.
**G0.3-B2.b** distingue internamente calendario observado, elegibles,
resultados genuinos, cancelaciones acreditadas e inconsistencias, sin fuente
oficial v2. B2.c1 documenta su arquitectura propuesta en
[36-league-provenance-and-official-evidence.md](36-league-provenance-and-official-evidence.md);
La activación ordinaria se describe en [oficialización y reapertura de Liga](#oficialización-y-reapertura-de-liga).
B1 no cambia snapshots oficiales, esquema ni generación o
elegibilidad de Copa; el bloqueo de generación con retiradas de G0.2c continúa.
No activa ningún flujo de retirada ni define resultados por incomparecencia.

### Procedencia de Liga y cambios de cohorte (G0.3-B2.c3+c4)

El alta operacional de una categoría registra su genesis en la misma
transacción. Las generaciones guardan por valor la cohorte, las rondas y los
cruces acreditados. El calendario de una categoría previa puede adquirir
procedencia desde una nueva generación instrumentada. La historia anterior
sigue limitada a la evidencia conservada.

El primer resultado validado fija la composición, también si se resetea
después. Antes de esa frontera, un cambio de cohorte con Liga reemplazable
regenera el campeonato en la misma transacción. Después se conserva la vía de
retirada, con observación causal ligada al calendario que pueda acreditarse.
Las categorías archivadas quedan fuera de la generación y se preservan como
historia. [Contrato operativo](36-league-provenance-and-official-evidence.md#b2c3c4--implementación-local).

### Cierre de la vía insegura de oficialización v1 (G0.3-B2.a)

Este apartado registra el recorrido histórico B2.a. B3 usa el
[evaluador y el writer v2](#oficialización-y-reapertura-de-liga). El guard
`withdrawals_require_v2` se conserva en el cálculo de compatibilidad v1.

La readiness compartida de Liga añade el código estable
`withdrawals_require_v2` si cualquier entrada de la categoría tiene estado
`withdrawn`, si existe su registro en `category_entry_withdrawals` aunque siga
`approved`, o si existe evidencia en `category_entry_withdrawal_matches`
vinculada a cualquiera de sus partidos o a una entrada local como ganador
previo. Se consideran todas las entradas y todas las rondas de la categoría,
incluidas las de Copa; no se confía en el propietario de la retirada ni en el
estado vivo del partido. Una evidencia con retirada de otra categoría, un
partido cancelado, programado o restaurado a validado y una referencia previa
discordante también bloquean. Una retirada sin fixtures bloquea igualmente,
aunque las otras tres entradas aprobadas formen una Liga completa.

El mensaje administrativo es: «La categoría contiene retiradas o evidencia de
retirada. No se puede oficializar la Liga hasta disponer de la oficialización
compatible con retiradas (v2).» No se devuelve `LeagueOfficializationSource`
cuando hay incidencias. El mínimo vigente sigue siendo **tres entradas
aprobadas**; su incidencia puede coexistir con el nuevo código. Las categorías
sin retirada conservan la elegibilidad y el digest `league-source-v1` previos.

La presentación usa la misma regla, pero sólo la revalidación operacional es
autoridad: el POST Blade y la invocación directa de
`OfficializeLeagueResultService::officialize` pasan por `evaluateLocked`
antes de obtener fuente, identidad, digest o insertar snapshots. Conservan el
orden categoría → resultados oficiales vigentes → rondas/partidos →
entradas/equipos/miembros → evidencia de retirada. Entradas y partidos ya se
leen con locks; los registros y la evidencia se consultan con `FOR UPDATE`,
sin reutilizar el snapshot de una transacción externa REPEATABLE READ. Las
consultas separadas fuerzan los índices existentes por entrada, partido y
ganador previo para acotar el acceso; **eso no elimina los locks de hueco de
REPEATABLE READ**, incluso si la consulta no devuelve filas. No siguen esas
referencias hacia locks de categorías, participantes ni retiradas extranjeras.
El mutex de categoría serializa con la confirmación interna de retirada.

Remediación M-1: cuando `officialize` abre una **transacción raíz**, establece
`SET TRANSACTION ISOLATION LEVEL READ COMMITTED` **antes de BEGIN**, sólo para
esa transacción, sin cambiar el default de sesión. Así las búsquedas negativas
de evidencia no retienen los gap/next-key locks de REPEATABLE READ que podían
bloquear una retirada ajena y formar un ciclo con el administrador o jugador
compartido. Se mantienen las lecturas actuales, locks deterministas y toda la
escritura del agregado dentro de una única transacción, sin reintentos.
READ COMMITTED no implica independencia completa entre categorías: identidades
compartidas, integridad referencial y otros writers pueden requerir esperas.

En raíz, sólo los códigos MariaDB **1213/1205** se traducen, tras rollback, a
`OfficialResultConcurrencyConflictException`, que el controlador ya convierte
en redirect con mensaje administrativo controlado. También se conserva la
traducción de 1062 para los dos índices oficiales conocidos. Otros errores SQL
se propagan sin convertirlos en conflictos. La causa original se conserva.

Si existe transacción externa, no se emite `SET TRANSACTION` ni se altera su
aislamiento. Una externa REPEATABLE READ conserva sus locks de hueco y puede
reproducir M-1; los índices explícitos no son una garantía de aislamiento entre
categorías. Ante 1213/1205, incluido el wrapper `DeadlockException` de Laravel,
el servicio ejecuta explícitamente `rollBack(0)` y lanza
`OfficialResultTransactionInvalidatedException` (`RuntimeException`), fuera
del catch recuperable del controlador. El propietario debe abortar la unidad
externa completa y propagar el fatal; no continuar ni reintentar sólo el
servicio. Un savepoint no garantiza rollback completo: 1213 puede abortar ya
todo InnoDB y 1205 sólo la sentencia; se normalizan el estado PDO y el contador
de Laravel. Ignorar el fatal permitiría nuevas escrituras en autocommit: no
existe una barrera de escritura posterior en la conexión. Los rechazos normales
de dominio mantienen su semántica previa de rollback del servicio/savepoint.
No se promete ausencia universal de deadlocks ni protección frente a SQL
arbitrario que omita el protocolo de locks.

B2.a **sólo cierra la vía insegura v1**. No modifica persistencia ni snapshots
oficiales existentes, fórmulas, puntos, clasificación o generación de Copa,
ni activa retiradas operacionales. La implementación del payload y la
serialización v1 se conservan íntegros; un vector fijo de dobles en
`tests/Fixtures/official-results/league-source-v1.json` congela sus bytes y
SHA-256 sin depender de IDs autogenerados.

**Dirección B2.c documentada; implementación y aprobaciones pendientes:**

[G0.3-B2.c1](36-league-provenance-and-official-evidence.md) separa genesis,
manifests append-only, observaciones de retirada y revisiones de resultado;
propone una fuente canónica inmutable por versión y participantes relacionales.
En la propuesta v2, las filas oficiales existentes representarán elegibles y
los snapshots conservarán todos los resultados genuinos, incluidos los
excluidos de standings. Una adopción legacy sólo acredita estado observado,
no necesariamente el calendario histórico original. **E6 APPROVED** por ADR-063
(2026-11-14), pendiente de implementación. E1–E5 están aprobadas como
decisiones de producto desde el 2026-12-14, sin implementación. E1 excluye la
adopción legacy de este alcance.
B2.c2 incorpora localmente las tres tablas vacías de procedencia, sin writers,
bajo autorización expresa; DDL, journal y pruebas en el documento 36.
B2.c2b conserva la protección necesaria frente a regeneración después de
revisiones de resultado.

C1 fue revisado independientemente y commiteado en `a2af5d9`. La
secuencia limita c2 al esquema local de procedencia autorizado y verificado
en MariaDB 11.4, sin conformidad operacional E6;
c2b a persistencia de revisiones append-only, writer y protección de regeneración;
c3 a writers de genesis atómica con alta de categoría, generación, observaciones
de retirada y preview/confirmación v3; c4 a snapshot bloqueado, validación de
procedencia e integración del clasificador; c5 a persistencia oficial v2,
payload canónico y participantes, tras aprobar formato y decisiones relevantes;
c6 a reconstrucción histórica, integridad y compatibilidad. B3 conserva
oficialización operacional de Liga, B4 política de Copa y G0.4 activación
administrativa y adopción auditada. Las FK de c2 se contrastan con el DDL
revisado en MariaDB 11.4; las fases posteriores conservan su revisión propia.
ADR-063 sustituye sólo la consecuencia de borrado de ADR-062; el código conserva todavía las cascadas anteriores.
C2b implementará los guards administrativos E6 de historia legacy y revisiones
antes de c3; el núcleo legacy no depende de aprobar E3. C3 extenderá protección
y concurrencia para manifests/observaciones operacionales y c5 integrará oficial v2
en la protección histórica, sin ampliar el esquema vacío de c2 ni aprobar E3.

Permanecen pendientes de implementación y validación:

- Representación y discriminación persistida de la fuente v2, manteniendo la
  lectura y verificación de todas las fuentes v1 históricas.
- Representación separada de la cohorte acreditada y los elegibles, con su
  relación con las filas oficiales; distinguir generación instrumentada de
  estado legacy adoptado, sin afirmar un original histórico no demostrado.
- Evidencia oficial de retiradas, resultados genuinos conservados y
  cancelaciones/anulaciones acreditadas; referencias tipadas, minimización y
  conservación de sus valores previos.
- Contrato de completitud y clasificación fail-closed de referencias ajenas,
  estados discordantes y evidencia incoherente, sin reparación implícita.

El guard se mantiene hasta que B3 implemente y valide independientemente la
oficialización v2. El clasificador read-only B2.b se describe a continuación;
writer, activación, corrección histórica y acreditación administrativa siguen
pendientes. La subdivisión vigente es B2.a (cierre legacy y regresión v1),
B2.b (clasificador interno), B2.c (diseño de persistencia/esquema v2) y B3
(implementación y validación independiente de oficialización v2).

L-1 queda registrado como cobertura focal a considerar antes del refactor B3:
el vector fijo congela el payload/serialización del servicio de digest, pero
construye su fuente desde el propio fixture; no congela de extremo a extremo
la fuente generada por readiness. No se amplía esa cobertura en M-1 ni se
cierran por inferencia otros LOW de la auditoría. Los límites previos de
writers y fixtures legacy documentados en G0.2c permanecen vigentes.


### Clasificador interno de Liga (G0.3-B2.b)

`LeagueCompetition\ClassifyLeagueCompetitionService::classify(CompetitionSnapshot)`
es puro y no tiene llamador operacional. No habilita oficialización con
retiradas ni sustituye la readiness v1. No genera filas oficiales, snapshots,
puntos, digest ni payload versionado; no repara datos.

**Entrada:** `CompetitionSnapshot` readonly contiene categoría, modalidad enum y
las diez listas explícitas de la proyección de dominio descrita a continuación.
Cada lista debe tener índices contiguos desde 0, filas array e IDs enteros únicos.
Todas las columnas enumeradas son obligatorias, aunque el clasificador aún no
lea su valor. `?int` y `?string` permiten un valor `null`, nunca omitir la clave.
No se sustituyen columnas ausentes por `null` ni se convierten strings numéricos.

Todas las filas requieren además `id: int`:

| Grupo | Columnas requeridas y tipos |
| --- | --- |
| `entries` | `category_id: int`, `status: string`, `entry_type: string`, `player_id: ?int`, `team_id: ?int` |
| `rounds` | `category_id: int`, `name: string`, `order: int`, `type: string`, `phase: ?string`, `stage: ?string` |
| `matches` | `round_id: int`, `venue_id: ?int`, `scheduled_date: ?string`, `home_entry_id: ?int`, `away_entry_id: ?int`, `status: string`, `home_score: ?int`, `away_score: ?int`, `winner_entry_id: ?int`, `submitted_by: ?int`, `validated_by: ?int` |
| `withdrawals` | `category_entry_id: int`, `actor_user_id: int`, `affected_player_id: ?int`, `reason: string`, `confirmed_digest: string`, `withdrawn_at: string` |
| `withdrawalMatches` | `withdrawal_id: int`, `game_match_id: int`, `action: string`, `previous_status: string`, `previous_home_score: ?int`, `previous_away_score: ?int`, `previous_winner_entry_id: ?int`, `previous_submitted_by: ?int`, `previous_validated_by: ?int` |
| `teams` | `category_id: ?int`, `name: string` |
| `members` | `team_id: int`, `player_id: int`, `role_in_team: ?string` |
| `players` | `user_id: ?int` |
| `reports` | `game_match_id: int`, `user_id: int`, `player_id: int`, `side: string`, `home_score: int`, `away_score: int`, `status: string`, `comment: ?string` |
| `requests` | `game_match_id: int`, `user_id: int`, `player_id: int`, `side: string`, `requested_scheduled_date: string`, `requested_venue_id: int`, `status: string`, `comment: ?string` |

Es una proyección de dominio, no una copia del esquema completo: no exige
columnas editoriales/de perfil ni timestamps de mantenimiento fuera del
contrato. Se permiten columnas adicionales escalares `int|string|null` y se
conservan sin mutación. No se admiten modelos, relaciones, objetos, floats ni
booleanos. El validador genérico recorre las formas declaradas una sola vez,
sin DB/Eloquent, y no duplica validaciones deportivas ni restricciones SQL.

El constructor lanza `InvalidCompetitionSnapshot` antes de devolver cualquier
desenlace. Su `issue` estructurada reutiliza `LeagueOfficializationIssue` con
`code` estable y contexto `group`, `row_index`, `column`, tipos esperado/recibido
o ID según corresponda. Códigos: `snapshot_invalid_list`,
`snapshot_invalid_row`, `snapshot_missing_column`,
`snapshot_invalid_column_type`, `snapshot_duplicate_id`,
`snapshot_invalid_scalar`. El primer error sigue el orden declarado de grupos,
filas y columnas; el mensaje es el código, sin exponer valores de evidencia ni
requerir parsearlo. La columna ausente se rechaza aunque admita `null`, incluidos
`validated_by`, `affected_player_id`, actores previos y `comment`.

Las formas validan tipos, no intentan modernizar valores legacy: se conservan
estados textuales, rondas `league/null/null`, autoría histórica anulable,
`role_in_team: null`, equipo sin categoría y jugador sin usuario. Que una fila
sea estructuralmente válida no declara coherente su identidad o resultado;
esas comprobaciones y bloqueos corresponden al clasificador.

**Alcance de rondas (M-2):** se suministran **todas las rondas de la categoría**,
incluidas vacías, ambiguas y no reconocidas. No es válido precargarlas filtrando
por `type=league`, `phase=league` ni por la firma normalizada. El clasificador
revisa su metadata antes de excluir del calendario de Liga únicamente las
rondas locales con firma exacta `cup/cup/semifinal|final|third_place`, igual que
la readiness v1. Las rondas de Liga reconocidas son `league/null/null` o
`league/league/matchday`; las restantes se conservan y bloquean como
`invalid_round`, incluso sin partidos. La propiedad `rounds` no significa
«sólo Liga». Copa reconocida no cuenta en jornadas, órdenes ni completitud de
Liga; esto no modifica su lógica deportiva ni su oficialización.

`matches` contiene todos los fixtures de las rondas de Liga y de las rondas
ambiguas/no reconocidas, sin eliminarlos por estados, lados o evidencia.
Los fixtures de Copa reconocida quedan fuera del contrato de clasificación de
Liga; sólo pueden excluirse tras revisar la firma completa de su ronda.
Si se suministran por error, reciben `invalid_fixture_round` e `inconsistent`,
nunca un resultado competitivo aceptable. Cada fixture suministrado conserva
un único desenlace. La evidencia incidente no se descarta por referencias
incoherentes; los grupos vacíos son explícitos.

No se implementa loader en este bloque. El futuro loader debe garantizar el
alcance completo, incluidas referencias discordantes y evidencia incidente
ajena, sin eliminarlas mediante joins de identidad válida. Debe tomar categoría
primero y respetar oficiales → rondas/partidos → participantes/evidencia,
con lecturas actuales y sin reutilizar una vista REPEATABLE READ anterior.
No debe perseguir referencias ajenas tomando locks en otra categoría. El
clasificador no puede detectar filas que el llamador omita; su salida no prueba
que el snapshot se haya obtenido bajo locks. `isNotWithdrawn` es la contraparte
pura del criterio de `CompetitiveRankingEligibilityService`; no consulta DB.

**Salida:** `CompetitionState` readonly devuelve `scheduledCohort` (S),
`eligibleEntries` (E), un `ClassifiedFixture` por ID de partido con enum e
incidencias, `structurallyComplete`, `structuralIssues`, `blockingIssues` y
`rankingMatches` (filas originales genuinas entre elegibles). Las incidencias
reutilizan `LeagueOfficializationIssue`: `code` estable y `context` estructurado;
no se inspeccionan textos de excepciones. `hasMinimumEligibleEntries()` informa
del mínimo de tres y `insufficient_eligible_entries` lo bloquea descriptivamente;
no existe método que autorice oficializar.

Desenlaces exclusivos, con precedencia de inconsistencia:

| Enum / código | Regla |
| --- | --- |
| `Inconsistent / inconsistent` | Identidad, coordenadas, resultado o evidencia contradictorios; prevalece sobre cualquier estado terminal o pendiente. |
| `GenuineEligible / genuine_eligible` | `validated`, tanteo válido por `MatchScoreRulesService`, ganador correcto y ambos lados en E, sin incidencias relevantes. |
| `GenuineWithdrawn / genuine_withdrawn` | Resultado genuino igual de válido, con al menos un lado retirado; se conserva pero se excluye entero de `rankingMatches`. |
| `NotPlayed / not_played` | `cancelled`, sin resultado ni actores actuales y evidencia única `not_played`, causal válida, previa `scheduled/postponed` sin resultado ni actores. |
| `LegacyAnnulled / legacy_annulled` | Cancelación vacía con evidencia única explícita `legacy_annulled`, causal válida y previa `validated` con tanteo y ganador válidos. |
| `Pending / pending` | `scheduled`, `postponed`, `submitted` o `under_review`, sin contradicciones; nunca aporta ranking. |
| `Ambiguous / ambiguous` | Cancelación ordinaria sin evidencia, reportes sin resolver o reprogramación pendiente que impiden aceptar un aparente terminal. |

Los reportes históricos de un validado o legacy anulado pueden conservarse,
incluso si reflejan un conflicto adjudicado: la autoría debe corresponder al
jugador/usuario del lado y no puede haber lados duplicados. En los demás casos
bloquean como `unresolved_reports`. Una solicitud `submitted` bloquea como
`pending_reschedule`; no se exige que una solicitud pendiente solitaria tenga
contraparte. Una historia de reprogramación totalmente validada requiere dos
lados, misma fecha/pista y autorías válidas. Formas/estados/autorías inválidos
son `inconsistent_reschedule`. Pendiente no equivale a resolución administrativa.

Integridad bloqueante adicional:

- `withdrawal_status_mismatch`: estado `withdrawn` iff existe exactamente una
  retirada. `foreign_withdrawal` e `invalid_withdrawal_member` detectan referencias
  ajenas o miembro causal incompatible. `invalid_entry_identity`,
  `duplicate_entry_identity` y `player_in_multiple_entries` verifican categoría,
  modalidad, fuente y composición/identidad de parejas. Sus fixtures son
  `inconsistent_fixture_entry` y se excluyen; no se reparan.
- `invalid_withdrawal_cause`, `duplicate_withdrawal_evidence`,
  `withdrawal_evidence_live_result`, `unknown_withdrawal_action`,
  `invalid_not_played_previous_state` e `invalid_legacy_previous_state` impiden
  aceptar evidencia cruzada, duplicada o contradictoria. Dos retiradas de ambos
  lados conservan un único desenlace y la evidencia causal original.
- `invalid_validated_result`, `cancelled_result_present`,
  `pending_result_present`, `inconsistent_pending_result` y
  `unknown_fixture_status` detectan contradicciones del resultado vivo.
  `inconsistent_reports` y `foreign_fixture_evidence` conservan visibles los
  defectos de reportes o referencias a fixtures fuera del snapshot.
- `unresolved_fixture` y `ordinary_cancellation_unresolved` mantienen bloqueados
  los estados pendientes y cancelaciones sin evidencia de retirada.

No hay fórmula deportiva nueva: individuales a 10, dobles a 12 se validan por
el servicio existente. `rankingMatches` se entrega a los calculadores existentes
para puntos, desempates, pesos y niveles. Ni un 10-0 ni un 12-0 acreditan
artificialidad; sólo la evidencia legacy explícita permite anular. Temporada,
histórico, Copa, frontend y el guard B2.a no cambian.

**Completitud y procedencia son independientes.** S se infiere de lados locales
presentes en fixtures de rondas de Liga reconocidas (legacy `null/null` o
normalizadas `league/matchday`); E exige `approved`, identidad coherente y
ninguna retirada por estado ni registro. Contra S se comprueba round robin de
una vuelta: cada pareja exactamente una vez, `n-1` jornadas para n par o n para
impar, órdenes contiguos desde 1, `floor(n/2)` fixtures por jornada y ninguna
repetición de participante en ella. No se exige una rotación concreta ni orden
de rivales diferente del generador existente.

Códigos estructurales: `missing_scheduled_cohort`, `invalid_fixture_round`,
`foreign_or_missing_entry`, `self_pairing`, `duplicate_pairing`,
`entry_repeated_in_round`, `invalid_round_count`, `invalid_round`,
`incomplete_round`, `duplicate_round_order`, `missing_round_order`,
`missing_pairing`, `eligible_entry_absent_from_calendar`. Una contradicción
atribuible a fixtures los marca inconsistentes a todos, incluido el primer
fixture de un duplicado. Un cruce ausente o jornada incompleta bloquea la
estructura global sin invalidar otros resultados genuinos.

`provenanceStatus()` devuelve siempre `original_cohort_unproven` y añade ese
bloqueo, incluso si la estructura observada es completa. No existe prueba
persistida de que S sea toda la cohorte original. Una retirada sin fixtures
produce además `withdrawn_entry_without_fixtures`, sin incorporarse por ello a
S ni acreditarse como anterior al calendario. El calendario de los restantes
puede ser estructuralmente completo y seguir sin procedencia demostrada. Ni
fechas, ausencia de cruces ni digest de preview resuelven esa limitación. No se
inventa ni persiste una acreditación administrativa.

**B2.c pendiente en sus fases posteriores al esquema local c2:** el contrato documental
[B2.c1](36-league-provenance-and-official-evidence.md) define la propuesta v2,
compatibilidad v1 byte por byte, tipos de procedencia y límites de adopción,
relación S/A/E/P, evidencia oficial, loader bloqueado y responsabilidades de
integridad. No acredita retrospectivamente el calendario original ni autoriza
ninguna fase posterior a B2.c2 local. E1–E5 están aprobadas desde el
2026-12-14; P1/P2 están
aprobadas en el registro E6-A posterior de `07-decisions.md`. E6
está aprobada por ADR-063, sin implementación operacional completa. C2 crea
sólo tres tablas vacías: no hay atestación ni procedencia retroactiva nueva.
B3 debe validar independientemente el contrato persistido antes de retirar el
guard B2.a; G0.4 conserva la resolución administrativa auditada.

**Criterio de aceptación obligatorio del loader B2.c4:** bajo el lock de
categoría y mediante lecturas actuales, debe entregar toda la metadata de
rondas, incluidas vacías. Una regresión de integración debe añadir una ronda
ambigua a una Liga completa y comprobar que su ID llega al snapshot y produce
un bloqueo antes de cualquier aceptación/persistencia oficial. Debe probar
además firmas parciales de Copa y Liga, ronda no reconocida vacía y Copa
reconocida; sólo esta última se excluye. No basta un test del clasificador con
arrays: debe cubrir la consulta real para detectar pérdidas anteriores a la
clasificación. La validez de la estructura nunca acredita procedencia.

**LOW conservados como consideraciones futuras, sin ampliación de B2.b:**

- Cronología causal de cancelaciones cuando ambos lados se retiraron: B2.b
  verifica pertenencia y evidencia única, sin probar orden temporal ni reasignar
  la causa. B2.c1 delimita la futura observación serializada vinculada al manifest;
  no acredita cronología legacy perdida ni modifica esa limitación de B2.b.
- Tolerancia de autoría legacy: un resultado deportivo válido puede conservar
  actores nulos. Exigir autoría completa o verificar actores históricos requiere
  una decisión explícita de compatibilidad; no se endurece aquí.
- Normalización de escalares en el loader: deberá especificar y probar los tipos
  de PDO/MariaDB y normalizar antes del DTO cuando corresponda. El DTO no
  convierte silenciosamente IDs/tanteos string ni fechas/estados objeto.
- Entradas legacy `pending` fuera del calendario: hoy conservan el bloqueo
  conservador `invalid_entry_identity`; una política distinta para entradas no
  competitivas ausentes exige decisión futura, sin inferir pertenencia a S.
- Robustez del dispatch de desenlaces: considerar un dispatch exhaustivo por
  acción tipada al ampliar el contrato. Hoy las acciones desconocidas bloquean
  como `unknown_withdrawal_action` y prevalece `inconsistent`; no se amplía el
  enum ni se cambia esa política en esta remediación.

## Desempates del ranking de categoría

El ranking de categoría conserva este orden:

1. puntos, de mayor a menor;
2. si exactamente dos participantes están empatados a puntos, enfrentamiento directo entre ambos;
3. diferencia de juegos, de mayor a menor;
4. juegos a favor, de mayor a menor;
5. nombre y, si todavía existe igualdad total, `entry_id` ascendente como criterio técnico estable.

Cuando tres o más participantes empatan a puntos, no se comparan enfrentamientos directos por parejas. Se aplican directamente diferencia de juegos, juegos a favor, nombre e identificador. El identificador solo garantiza un resultado reproducible y no concede una ventaja deportiva adicional.

La regla se aplica por igual a entradas individuales y de equipo. Los participantes aprobados y sin retirada que no tienen partidos elegibles aparecen con estadísticas numéricas a cero.

## Porcentaje del ranking histórico

`win_rate` representa el porcentaje de victorias sobre partidos jugados y se expresa siempre en escala `0–100`. Por ejemplo, una victoria en dos partidos equivale a `50`, que las interfaces muestran como `50 %`.

El backend evita la división por cero. En el ranking histórico solo se crean filas para jugadores con contribuciones en partidos validados; en rankings de categoría, las entradas sin partidos mantienen estadísticas a cero.

---

# 8. Responsabilidades del administrador

El administrador mantiene la coherencia de la competición.

Entre otras tareas:

- configurar competiciones;
- admitir participantes;
- organizar categorías;
- supervisar resultados;
- resolver incidencias.

---

# 9. Responsabilidades del jugador

El jugador puede:

- gestionar su cuenta;
- crear su perfil deportivo, consultar sus datos y editar desde Mi Panel el
  apodo deportivo, la mano dominante, el número de licencia y, con las
  restricciones aplicables, la fecha de nacimiento;
- solicitar inscripciones;
- consultar calendarios;
- consultar rankings;
- consultar resultados.

La API mantiene además el soporte heredado de notas, aunque la edición mínima
de React no lo expone. El payload de edición es cerrado: nombre civil,
apellidos, correo, DNI, género, nivel, rol, activación, `user_id`, `slug` y
campos de autorización no son autogestionables.

La creación autogestionada de un `Player` exige siempre una fecha de nacimiento
anterior al día actual, su confirmación específica y la versión vigente de
`NOTICE-ACCOUNT-PROFILE`. El nivel es opcional en esa creación y, si se omite o
se envía nulo, se persiste explícitamente el valor histórico por defecto `1`;
continúa sin ser editable desde Mi Panel. Una cuenta sin perfil no necesita
fecha de nacimiento y los `Player` heredados con fecha nula no se rellenan ni
se alteran automáticamente.

`Player.birth_date` continúa siendo la única fuente de edad para identidad
pública. Una fecha desconocida puede declararse una vez como adulta o menor y
una persona adulta puede corregirla por otra fecha adulta. Una fecha conocida
no puede borrarse; una persona conocida como menor no puede cambiarla y una
persona adulta no puede pasar a menor desde Mi Panel. Un cambio real queda
bloqueado si existe una `PublicIdentityAuthorization` pendiente o aprobada. La
mutación se decide en backend dentro de una transacción con bloqueo del jugador
y de las autorizaciones relevantes; no exige ni modifica DNI.

La declaración general de exactitud y la confirmación específica de fecha de
nacimiento usan el aviso versionado `NOTICE-ACCOUNT-PROFILE`. Su evidencia
mínima separa actor y jugador sujeto y no copia fecha, nombre, correo, IP,
agente de usuario ni texto de la casilla. Estas declaraciones no verifican la
edad ni crean una autorización pública de menor. Una fecha previamente nula
puede seguir sustituida por una fecha adulta falsa: es un riesgo residual
aceptado, no un estado de «adulto verificado».

No modifica directamente la estructura deportiva.

---

# 10. Reglas generales del dominio

Las siguientes reglas forman parte del comportamiento esperado del sistema:

- un usuario puede existir sin ser jugador;
- todo jugador pertenece a un único usuario;
- la inscripción siempre se solicita al campeonato;
- la asignación administrativa se representa mediante `CategoryRegistration`;
- la unidad competitiva se representa mediante `CategoryEntry`;
- en individuales, `CategoryEntry` referencia a un jugador;
- en dobles, `CategoryEntry` referencia a un equipo;
- los partidos se disputan entre participantes competitivos;
- la asignación a categoría siempre la realiza un administrador;
- la aprobación de la solicitud y el pago son procesos independientes;
- los rankings vivos utilizan únicamente partidos validados y no sustituyen los
  resultados oficiales versionados;
- el frontend representa el dominio, pero no lo determina.

## Integridad de la identidad competitiva (`CategoryEntry`)

5.7-E (CLOSED / PASS) fija estas reglas como invariantes:

- un `CategoryEntry` referencia exactamente una identidad:
  `entry_type='player'` exige `player_id` y `team_id` nulo;
  `entry_type='team'` exige `team_id` y `player_id` nulo. No existen entradas
  sin identidad, con ambas ni con un tipo que no coincida con su origen;
- una identidad aparece como máximo una vez por categoría, con independencia de
  `status`. No hay unicidad por estado: una fila heredada `pending` o
  `rejected` sigue impidiendo una entrada nueva de la misma identidad. La
  unicidad de base de datos es por categoría (`(category_id, player_id)` y
  `(category_id, team_id)`) y no sustituye la regla funcional de
  `CategoryRegistration`, vigente y sin cambios: un jugador no puede estar
  asignado a dos categorías del mismo campeonato;
- la modalidad del campeonato decide el tipo: las categorías de individuales
  sólo admiten entradas de jugador y las de dobles sólo de equipo;
- una entrada de jugador exige una inscripción `approved` en esa categoría; una
  de equipo exige un equipo de la misma categoría formado por dos jugadores
  distintos —delantero y zaguero— con inscripción `approved` en ella;
- toda escritura de entradas pasa por `CategoryEntryService`, que exige el
  guard de resultados oficiales y el orden de locks canónico. Las entradas
  nuevas de los flujos administrativos nacen `approved`; `status` no recibe
  `CHECK`. Su único ciclo de vida es la retirada `approved` → `withdrawn`
  (ADR-062); G0.2b lo ejecuta sólo como servicio interno sin llamador operacional;
- cambiar el `type` de un campeonato se rechaza mientras cualquiera de sus
  categorías tenga inscripciones, entradas o equipos; nunca se convierten,
  eliminan ni reparan datos;
- las altas y bajas de inscripción de dobles usan el mismo guard y los mismos
  locks que las de individuales, y no puede retirarse la inscripción de un
  jugador que pertenece a un equipo de la categoría;
- MariaDB refuerza la identidad con un `CHECK` y dos `UNIQUE` por categoría. La
  migración es forward-only y aborta con diagnóstico, sin reparar nada, si
  existen datos heredados incoherentes;
- las acciones `ON DELETE` de las claves foráneas no cambian. G0.1 protege los
  borrados administrativos de participantes con historia, según el apartado
  siguiente y rechaza borrar a un jugador que pertenece a un equipo de una
  categoría, por lo que ese flujo ya no deja equipos de un solo miembro;
  `invalid_team_composition` sigue siendo el respaldo fail-closed de la
  readiness para datos escritos por otras vías;
- la regla funcional de `CategoryRegistration` —un jugador no puede estar
  asignado a dos categorías del mismo campeonato— sigue vigente y continúa
  comprobándose sólo en la aplicación al inscribir. No existe garantía DB a ese
  nivel y 5.7-E no serializa de forma concurrente esa comprobación entre las
  categorías del campeonato: es deuda de seguimiento explícita, fuera de 5.7-E.

## Borrado administrativo de participantes con historia (G0.1)

`CompetitiveHistoryDeletionGuard` impide eliminar una entrada o un equipo si
aparece como local, visitante o ganador en cualquier partido, incluidos los
programados, aplazados y cancelados. La comprobación se integra en
`CategoryEntryService::deleteForPlayer()` y `deleteForTeam()`, por lo que también
protege la eliminación administrativa de inscripciones individuales y equipos.
El borrado de un equipo revisa todas sus entradas, incluso referencias legacy
incoherentes en otra categoría.

La protección de calendarios generados es deliberadamente estricta. Que
`GenerateLeagueScheduleService` pueda sustituir una Liga cuyos partidos siguen
intactos (`scheduled`, sin tanteo, ganador, actores, reportes ni
reprogramaciones) es una capacidad técnica de regeneración, no una autorización
para borrar participantes: una entrada referenciada por cualquier partido
generado, aunque esté intacto, no puede eliminarse. G0.1 no borra ni regenera
calendarios automáticamente. Corregir un calendario generado por error requiere
un flujo controlado separado, fuera de G0.1.

`PlayerController::destroy()` mantiene primero el guard de oficiales y los locks
de categoría → oficiales → rondas/partidos → entradas/equipos/miembros → jugador.
Después comprueba los partidos de sus entradas y equipos, la autoría de reportes
y reprogramaciones y las referencias históricas oficiales. Usa READ COMMITTED
en su transacción raíz; si aparece una categoría nueva durante la adquisición
de locks, aborta con feedback controlado para reintentar, sin invertir el orden
de bloqueos. Los llamadores con transacción propia deben respetar la misma
visibilidad; el flujo HTTP administrativo abre su propia transacción.

Sin historia, el borrado de un jugador también se rechaza mientras pertenezca a
un equipo que conserve su categoría o tenga alguna entrada, para no dejarlo con
un solo miembro. El administrador elimina antes el equipo con su flujo protegido
y después el jugador. La comprobación se ejecuta tras los mismos locks, que ya
cubren los equipos y miembros de sus categorías, y después de las de historia,
de modo que el mensaje indica el motivo que el borrado del equipo no resolvería.
Un equipo huérfano por el borrado de su categoría y sin entradas no bloquea:
no es competitivo ni dispone de flujo de eliminación.

También se conservan las referencias de identidad y partidos en snapshots
oficiales reabiertos. El guard de un oficial vigente conserva precedencia. El
rechazo devuelve flash `error` en Blade y HTTP `409` con `message` y `data: null`
cuando se solicita JSON. No modifica el participante ni borra partidos,
reportes, reprogramaciones o miembros parcialmente.

El borrado de usuarios sin jugador asociado se revalida bajo el lock del usuario
en `ProfilePhotoService::deleteUser()`: también se rechaza si conserva autoría de
reportes o reprogramaciones, por ejemplo tras una revinculación del jugador, o
si figura como `submitted_by` o `validated_by` de algún partido, ya que esas
claves usan `SET NULL` y el borrado eliminaría la autoría del resultado. Estos
partidos no guardan un snapshot del nombre del actor, a diferencia de los
resultados oficiales.
Las eliminaciones de registros sin uso y la limpieza de avatares tras un borrado
permitido siguen disponibles.

Esta protección pertenece a los servicios administrativos: no añade estados de
retirada, sustituciones, snapshots de alineación ni migraciones. No cambia los
borrados de categoría/campeonato/temporada. SQL directo, borrados Eloquent que
omitan estos servicios y las cascadas de esas otras operaciones conservan sus
acciones FK previas y quedan fuera de esta garantía.

## Archivo administrativo de categorías (DM-2)

Archivar y reactivar requieren un administrador activo, previsualización y
confirmación con motivo. La categoría se conserva con sus participantes,
identidades, resultados, retiradas, procedencia, clasificación y oficialidad.
Se aplazan atómicamente los partidos futuros programados cuya modificación
esté autorizada. Un impedimento, reporte pendiente, conflicto o reprogramación
abierta impide el archivo. La reactivación conserva las fechas, pistas y
estados resultantes. La corrección deportiva vuelve a estar disponible con las
guardas vigentes después de reactivar.

**Cuándo un reporte es trabajo pendiente para el archivo.** Lo decide el partido,
no solo el estado del reporte. Un reporte `submitted` o `conflict` está pendiente
mientras su partido no esté `validated` ni una resolución de incidencia lo haya
cerrado. Un resultado validado resuelve sus reportes, que se conservan sin cambios
como historia, aunque su tanteo no coincida con el del resultado o el partido sea
anterior al diario de revisiones. Si el partido vuelve a otro estado, sus reportes
sin cerrar vuelven a impedir el archivo. Un partido `submitted` o `under_review`
lo impide siempre, y una reprogramación abierta también, aunque el resultado esté
validado.

El archivo es independiente de `CategoryStatus` e `is_public`. Las categorías
visibles siguen consultables como historia. Los recorridos de participación
activa las excluyen. La historia de archivo impide el borrado ordinario
aunque se reactive la categoría. D07 genera exclusivamente las categorías no
archivadas del campeonato. [Contrato y evidencia](40-category-administrative-archive.md).

## Borrado de categoría, ancestros y calendarios (E6)

ADR-063 sustituye la consecuencia de ADR-062 que permitía perder evidencia de
retirada al borrar categoría, campeonato o temporada. P1/P2 permiten borrar
configuración preparatoria y calendarios intactos en sus ámbitos aprobados.
Una genesis aislada es preparatoria. Un manifest append-only, un oficial
vigente o reabierto, una revisión incluso de sólo estado o historia deportiva
real protegen la evidencia. La ausencia de procedencia en legacy no demuestra
ausencia de histórico. Una retirada protege aunque carezca de partidos.

- Categoría, campeonato y temporada se evalúan bajo locks. La historia de
  cualquier categoría descendiente impide borrar el conjunto y limpiar media.
  DE-1, DR-1 y DE-2 se contienen temporalmente mediante rechazo controlado
  cuando el evaluador devuelve `DEFER_PRODUCT`, según la opción A aprobada.
- Copa preserva los partidos y evidencias fuera del conjunto sustituido.
  D08 sustituye toda Copa. D09 sólo elimina la Copa intacta y conserva la
  posibilidad de un no-op con categoría existente. D10 sustituye final y
  tercer puesto y conserva semifinales, reportes y revisiones. La integridad
  interna se comprueba para toda la categoría. La procedencia de Liga ajena
  queda fuera del veto de Copa.
- Liga se genera por campeonato y debe preservar toda evidencia afectada.
  DP-1 añade para D07 una contención temporal por cualquier genesis de sus
  categorías, incluida la generación inicial. La genesis sola sigue siendo
  eliminable con su contenedor si se cumplen P1/P2.

D01–D10 usan E6 y tienen validación local; D07 incluye el gate DP-1. E6
global sigue pendiente de aceptación integrada. El
[contrato y estado por operación](39-competitive-history-deletion-guards.md#estado-por-operación)
recogen precedencias, errores, transacciones y pruebas.

### Composición, regeneración y Liga v2 (decisiones aprobadas)

Aprobadas el 2026-12-14 como decisiones de producto, todavía sin
implementación ([registro](07-decisions.md#g03--continuidad-de-liga-v2-dp-1-dm-2-y-e1e5)):

- **Frontera de composición (E4):** el primer resultado validado de la
  categoría. Antes, se pueden incorporar y quitar participantes y (re)generar
  Liga sin destruir evidencia ni dejar cohorte y calendario incoherentes.
  Después, no hay altas ordinarias ni bajas destructivas: se usa la retirada.
  Un reset posterior no elimina la frontera. Igual para individuales y
  parejas.
- **Regeneración (E3):** se veta si los fixtures afectados tienen revisiones
  o evidencia protegida, aunque hayan vuelto a `scheduled`. Las correcciones
  auditadas siguen disponibles.
- **Liga v2:** mínimo de dos participantes elegibles para oficializar, también
  tras retiradas. Con cero o uno no hay oficialización automática. Los
  retirados no tienen posición oficial (E5). Copa conserva sus requisitos
  hasta B4.
- **Archivo de categoría (DM-2):** salida administrativa no destructiva y
  reversible. Diseño en el [documento 40](40-category-administrative-archive.md).

## Retirada competitiva de participantes: persistencia (G0.2a)

Contrato completo: ADR-062. G0.2a está implementado y verificado localmente,
sin desplegar. G0.2b aporta el servicio interno sin llamador operacional y
G0.2c protege los writers existentes. Ambos tienen validación local histórica.
Los [rankings vivos](#elegibilidad-competitiva-tras-retirada-g03-b1) ya aplican
la retirada. Quedan pendientes la integración competitiva restante, la
gestión administrativa, la presentación y la validación del recorrido completo.

Reglas aprobadas:

- la retirada es un estado de la participación, no un borrado: se conservan
  entrada, inscripciones, equipo, miembros, partidos, reportes y reprogramaciones;
- en individuales se retira la entrada del jugador; en dobles, el abandono de
  cualquier miembro retira la entrada completa del equipo, sin sustituciones;
- se mantiene la regla de una categoría por jugador y campeonato;
- los resultados jugados reales no cambian y cuentan en los rankings de
  temporada e histórico; los partidos contra un retirado no cuentan en
  categoría ni campeonato para ninguno de los dos lados; los no disputados por
  la retirada no tienen tanteo, ganador ni aportación;
- un 10-0 artificial heredado sólo se anula si el administrador lo identifica
  expresamente; un 10-0 real se conserva;
- la retirada es irreversible por el flujo normal; la evidencia previa permite
  una rectificación auditada futura.

Persistencia:

- `category_entries.status` admite `withdrawn` (`CategoryEntryService::WITHDRAWN`),
  sin cast a enum y sin fecha duplicada en la entrada;
- `category_entry_withdrawals`: una fila por entrada (`UNIQUE`), con
  administrador, miembro afectado opcional, motivo no vacío, huella SHA-256 de
  la previsualización confirmada y fecha;
- `category_entry_withdrawal_matches`: una fila por partido modificado (`UNIQUE`),
  con la acción `not_played` (sólo desde `scheduled`/`postponed` sin tanteo,
  ganador ni actores) o `legacy_annulled` (sólo desde `validated` con tanteo no
  empatado y ganador) y los valores previos tipados;
- la evidencia sigue en cascada a su entrada y a su partido; el actor, los
  actores de resultado preservados y el miembro afectado usan `RESTRICT`;
- el invariante «entrada `withdrawn` ⇔ exactamente una retirada» es del
  servicio, no de la base de datos: ningún `CHECK` puede garantizarlo entre
  tablas. La migración aborta, sin reparar, si encuentra entradas `withdrawn`
  sin evidencia.

`CompetitiveHistoryDeletionGuard` trata la evidencia de retirada como historia
protegida: una entrada `withdrawn`, con fila de retirada o citada como ganador
previo no puede borrarse por inscripción, equipo, jugador ni entrada, aunque no
tenga partidos; tampoco un jugador citado como miembro afectado ni un usuario
que figure como actor de la retirada o como `submitted_by`/`validated_by`
preservado. El rechazo es el `409`/flash controlado de G0.1 y precede a las
claves `RESTRICT`. La excepción del equipo huérfano sin categoría ni entradas sigue vigente.
E6 protege las bajas de categoría, campeonato y temporada también frente a
la pérdida de esta evidencia por cascada.

### Recuperación de una migración G0.2a interrumpida

Cada `CREATE TABLE` incluye atómicamente un comentario
`galotxas:g02a:entry-withdrawals:<token aleatorio de ejecución>`. No se usa un
`ALTER` posterior para establecer la propiedad. Ante una excepción, la limpieza
recorre las tablas iniciadas en orden hijo → padre y sólo elimina las que
conserven el token exacto del intento actual. Una tabla preexistente, sin
marcador o de otro intento nunca se elimina automáticamente. El preflight
rechaza también tablas parciales de intentos anteriores.

MariaDB confirma cada DDL de forma independiente: ni una transacción ni el
`down()` forward-only deshacen la secuencia. Una caída del proceso, una pérdida
de conexión, un fallo de `DROP` o una propiedad que no pueda acreditarse puede
dejar tablas parciales; no se promete limpieza en esos casos.

Procedimiento manual, sujeto a autorización expresa y al gate de ADR-041:

1. Detener los reintentos y congelar los escritores del entorno. Confirmar la
   identidad de la base de datos y conservar el error original y el de limpieza.
2. Inspeccionar `migrate:status` y la fila de esta migración en `migrations`,
   `SHOW CREATE TABLE` de cada tabla existente, sus `TABLE_COMMENT` en
   `information_schema.TABLES`, sus conteos y las FK entrantes. Revisar también
   las entradas `withdrawn`. No ejecutar `down()`, `fresh`, seeders ni desactivar
   las FK.
3. Acreditar con la evidencia operacional la procedencia de las tablas y hacer
   el backup/dump correspondiente. El prefijo del comentario, o incluso dos
   tokens iguales, no autoriza por sí solo un borrado. Si hay filas, dependencias
   inesperadas, una migración ya registrada o procedencia ambigua, detenerse y
   preparar una corrección forward revisada que preserve los datos; no marcar
   manualmente la migración como completada por inferencia.
4. Sólo si se acredita que son restos vacíos del intento fallido, no hay
   dependencias ajenas y se autoriza expresamente su retirada, eliminar
   manualmente primero `category_entry_withdrawal_matches` y después
   `category_entry_withdrawals`, únicamente las tablas acreditadas. Si son
   ajenas o no están marcadas, requieren una decisión específica, nunca la
   limpieza automática de esta migración.
5. Repetir las sondas y el preflight, ejecutar únicamente el path de esta
   migración mediante el procedimiento remoto autorizado y comprobar las dos
   tablas, índices, FK, `CHECK`, conteos y registro final en `migrations` antes
   de liberar los escritores.

### Servicio interno transaccional (G0.2b)

`CategoryEntryWithdrawalService` es el único escritor de retiradas. No está
conectado a usuarios de producción y no cambia los lectores, rankings ni la
oficialización. Usa exclusivamente el esquema G0.2a, sin migración nueva.

Contrato interno:

- `preview(categoryId, entryId, affectedPlayerId = null, legacyAnnulledIds = [])`
  sólo lee. Verifica pertenencia a categoría, identidad y modalidad, entrada
  aprobada sin retirada previa, inscripciones aprobadas y composición de la
  pareja (dos jugadores distintos, delantero/zaguero y equipo en la misma
  categoría). El miembro afectado opcional debe pertenecer a la entrada;
  `null` conserva el desconocimiento de quién inició el abandono.
- Devuelve `preserved`, `proposed_not_played`, `proposed_legacy_annulled`,
  `cancelled`, `blocked`, `eligible` y `digest`, junto con categoría, entrada,
  miembro afectado y selección legacy. Cada partido incluye sus coordenadas,
  estado, fecha/pista, tanteos, ganador, actores, reportes y reprogramaciones;
  cada bloqueo incluye un motivo estable. Es información interna, no un nuevo
  contrato público ni un recurso serializable directamente al participante.
- Se proponen automáticamente **todos** los `scheduled`/`postponed` elegibles,
  sin tanteos, ganador, autoría de resultado, reportes, solicitudes sin resolver
  ni evidencia contradictoria, independientemente de su fecha. Ni una fecha
  futura/pasada/ausente ni la ausencia de tanteo acreditan que no se disputara.
  La declaración administrativa colectiva es obligatoria para todo el conjunto.
  `submitted`, `under_review`, coordenadas o participantes incoherentes,
  resultados parciales, ganador incompatible y evidencia inconsistente bloquean.
- `scheduled_date` conserva el valor crudo de base de datos en **hora civil
  Europe/Madrid**, no UTC; `scheduled_at` usa el formateador de competición y
  devuelve ISO con offset CET/CEST. `schedule_timing` distingue `future`, `past`
  (incluye el instante exacto de inicio) y `undated`, comparando con un único
  instante de evaluación. La raíz devuelve `schedule_timezone`,
  `requires_special_verification` y `special_verification_match_ids`. Cada
  propuesta pasada/sin fecha incluye además `requires_special_verification`
  verdadero y un `verification_notice` explícito para la futura UI. Son avisos
  de verificación administrativa especial, no bloqueos por fecha.
- Los resultados `validated` coherentes se preservan por defecto, incluidos
  10-0 reales. Sus reportes históricos se conservan aunque reflejen un conflicto
  que fue resuelto posteriormente mediante validación administrativa. Los
  reportes en partidos sin resolver bloquean; la autoría debe corresponder al
  lado registrado. Una solicitud pendiente bloquea incluso si hay resultado;
  una pareja coherente de solicitudes `validated` es historia que se conserva.
- Sólo `legacyAnnulledIds` identifica resultados artificiales heredados: deben
  ser partidos validados coherentes de esa entrada. No hay inferencia por tanteo.
  La selección forma parte de la previsualización y de su digest.
- Cualquier ronda de Copa de la categoría o resultado oficial activo de Liga
  o Copa rechaza la operación mediante los guards existentes. No hay bypass.
- La huella SHA-256 usa JSON canónico versionado: claves de objetos ordenadas,
  filas ordenadas por ID, valores crudos de persistencia y decisión completa.
  Cubre categoría/campeonato, entradas, equipos/miembros, inscripciones,
  identidades de jugadores, rondas, fixtures, tanteos, ganadores y actores,
  reportes/reprogramaciones completos y retiradas/evidencia existentes. Incluye
  también filas de la categoría que pueden invalidar conservadoramente un
  preview aunque no cambien el conjunto final. El estado oficial se revalida
  separadamente mediante el guard al confirmar.
  La versión 2 incluye la clasificación temporal y los requisitos de
  verificación. No incorpora la hora de evaluación como valor volátil: el
  digest cambia al cambiar una clasificación, por ejemplo al alcanzar la hora
  programada, pero es estable mientras se mantengan los hechos y la decisión.
- `confirm(categoryId, entryId, actor, reason, expectedDigest,
  confirmAllNotPlayed, confirmedNotPlayedIds, affectedPlayerId = null,
  legacyAnnulledIds = [], attestPastOrUndatedNotPlayed = false)` exige
  administrador activo, motivo no vacío, digest y `confirmAllNotPlayed = true`:
  declaración explícita de que **todos** los partidos propuestos no se jugaron.
  Exige también la devolución íntegra de los IDs de `proposed_not_played`,
  incluso si el conjunto está vacío: es una devolución del conjunto completo,
  no una selección mediante casillas por partido. El servicio vuelve a derivar
  el conjunto y rechaza omisiones, IDs adicionales, duplicados y selección
  legacy distinta de la previsualizada.
- Si hay propuestas pasadas o sin fecha, exige adicionalmente
  `attestPastOrUndatedNotPlayed = true`: acreditación expresa, tras verificación
  administrativa especial, de que tampoco se disputaron esos partidos. Una
  declaración no sustituye a la otra. Ninguna permite saltar bloqueos por
  reportes, resultados o reprogramaciones. Si el tiempo o una escritura cambian
  la clasificación/digest, se requiere una nueva previsualización y confirmación.

La confirmación usa `DB::transaction` y `lockForParticipantMutation`: categoría
→ resultados oficiales vigentes → rondas/partidos → entradas/equipos/miembros.
Después relee con locks las filas de competición y evidencia, inscripciones y
jugadores; revalida el administrador, la elegibilidad y la huella. Escribe una
única retirada y, **antes** de limpiar cada partido cambiado, la evidencia
tipada con todos sus valores previos. Cambia a `cancelled` tanto los
`not_played` como los `legacy_annulled`, con tanteos, ganador y actores vivos
nulos. Finalmente marca la entrada `withdrawn`; cualquier fallo revierte todo.
No toca reportes, reprogramaciones, inscripciones, equipos ni miembros. Stage 2 añade en la misma transacción
una revisión append-only `withdrawal_not_played` o
`withdrawal_legacy_annulled` por partido realmente modificado. Una retirada
histórica sin revisiones conserva esa condición. Véase el
[contrato de revisiones](38-result-revision-writers.md).

Una cancelación preexistente coherente se conserva sin evidencia nueva,
incluida una anulación legacy documentada por una retirada anterior, con sus
reportes históricos. Un reintento con el mismo digest, actor, motivo normalizado,
miembro y ambos conjuntos devuelve la retirada original sin escribir. Un
reintento diferente, o una discrepancia entre estado de entrada y existencia de
su retirada, se rechaza; no se repara historia implícitamente.
La acreditación especial sigue siendo obligatoria en reintentos que la
requirieron. Su requisito se evalúa usando `withdrawn_at`, guardado como el
instante original de decisión: un partido entonces futuro no exige una nueva
acreditación sólo porque el reintento llegue días después. La huella confirmada
vincula los avisos y requisitos originales; no se añade columna ni migración.

**Bloqueos sin resolución administrativa actual:** una solicitud de
reprogramación pendiente (`pending_reschedule`) puede impedir la retirada; el
flujo actual permite su acuerdo entre participantes, pero no ofrece una
resolución administrativa auditada. Un reporte huérfano que persiste en un
partido `scheduled`/`postponed` o cancelado sin anulación legacy documentada
también bloquea (`unresolved_reports`): los reportes son evidencia inmutable y
el flujo de conflictos sólo resuelve partidos `under_review` con un resultado
real. No existe un flujo administrativo seguro que cierre estos reportes
huérfanos como incidencia sin jugar. No se promete que todos los bloqueos puedan
resolverse hoy. G0.2b mantiene el rechazo conservador y nunca fabrica un tanteo
ni elimina reportes para permitir una retirada.

**Dependencia obligatoria G0.4:** antes de activar el flujo de retiradas, debe
existir un mecanismo administrativo auditado para resolver solicitudes
pendientes y reportes huérfanos, preservando su evidencia y sin resultados
fabricados. Debe distinguir resolución de incidencia y partido genuinamente
jugado; no se implementa ese mecanismo en G0.2b.

**Límite de aislamiento:** se recomienda invocar `confirm` como transacción
propia. En una transacción externa MariaDB `REPEATABLE READ`, el llamador debe
adquirir el lock de categoría antes de su primera lectura consistente. Los
savepoints no renuevan ese snapshot. La modalidad/campeonato se lee sin lock
para no invertir el orden del writer de campeonato (campeonato → categorías);
un snapshot externo previo puede observar esa información antigua. Las filas
mutables de competición/evidencia sí se releen con lecturas actuales `FOR
UPDATE`, también en reintentos; eso no elimina el límite de la modalidad.

### Protección de writers tras la retirada (G0.2c)

**Ampliación local G0.3-B2.c2b etapa 2:** los writers de resultados, reportes y
retirada añaden revisión atómica y los consumidores administrativos exigen D1;
D2 preserva autoría en calendario puro. `updateFromAdmin` exige raíz RC propia.
El wrapper compartido comprueba continuidad del PDO tras BEGIN, superando para
sus llamadores la limitación de reconnect histórica descrita más abajo. Otros
errores SQL anidados invalidan ahora la unidad externa y los fallos de conexión
conservan su incertidumbre; no se presentan como conflicto deportivo. No cambia
el contrato de los otros writers que conservan wrappers propios. Contrato
vigente, cobertura, límites y pruebas: [documento 38](38-result-revision-writers.md).
La retirada continúa sin llamador operacional y no se activan E6/P1/P2 ni c3.

Implementada localmente, pendiente de revisión independiente. La retirada sigue
sin ruta, API, comando, job ni llamador operacional. No hay migraciones nuevas
ni cambios de lectores, rankings o presentación.

Auditoría de invocaciones reales:

| Escritura | Llamador actual | Protección |
| --- | --- | --- |
| `MatchResultService::updateFromAdmin` | Blade `Admin\GameMatchController::update` | Guard común antes de calendario, estado, tanteos, ganador o actores. |
| `validateExistingResult` | `Api\V1\Admin\MatchController::validateResult` | Mismo guard; tampoco permite revalidar un resultado genuino y sustituir su autor. |
| `resolveConflict` | Blade `Admin\MatchConflictController::resolve` y API admin | Mismo guard antes de resolver. |
| `MatchResultReportService::submitReport` | API `MatchController::submitResult` y `confirmResult` | Mismo guard antes de crear reportes o cambiar reportes/resultados. `submitReport` no pertenece a `MatchResultService`. |
| `MatchRescheduleRequestService::submitRequest` / `confirmRequest` | API `MatchController::requestReschedule` / `confirmReschedule` | Ambos serializan por categoría y aplican el guard de retirada antes de tocar solicitudes o partido. |
| `GenerateLeagueScheduleService::generate` | Blade `ChampionshipController::generateLeague` | Entradas aprobadas obtenidas bajo locks y sin registro de retirada; no reemplaza partidos con evidencia de retirada. |
| `GenerateCupService::generateSemifinals` / `generateFinals` | Blade `CategoryController::generateCup` / `generateFinals` | Bloqueo conservador si la categoría tiene una entrada retirada o registro de retirada. G0.3 definirá la elegibilidad y clasificación definitivas. |
| `GenerateCupService::deleteCup` y reemplazos | Blade `CategoryController::deleteCup` y generación | No destruyen evidencia tipada, aunque el estado vivo del partido sea incoherente. Se mantienen las barreras previas de resultados, reportes y solicitudes. |
| `CategoryEntryService::create*` / `ensureForPlayer` | Blade `CategoryRegistrationController::store` y `CategoryTeamController::store` | Alta siempre aprobada, unicidad independiente del estado y reutilización sólo de una entrada ya aprobada y coherente. `ensureForPlayer` relee ahora con lock. No hay writer normal que cambie `status` de una entrada existente salvo retirada. |
| Bajas de entrada, equipo, inscripción y jugador | Controladores admin y `CompetitiveHistoryDeletionGuard` | Conservan G0.1. Las consultas de estado/evidencia de retirada y los IDs de entrada en bajas individuales/de equipo usan lecturas actuales, incluso sin fixtures. |
| Borrado de usuario y sus cascadas/`SET NULL` | `Admin\UserController::destroy` → `ProfilePhotoService::deleteUser` | Categorías y competición antes de User; referencias actuales impiden borrar autores de resultados genuinos preservados, reportes y evidencia, aunque no existieran en el snapshot del llamador. |
| Equipos y miembros | `CategoryTeamController::store` / `destroy` | Sólo alta de pareja nueva o borrado protegido; no existe edición/sustitución de miembros ni de sus roles. Los miembros retirados siguen asignados y no pueden formar otra pareja en la categoría. La consulta de asignados usa locks y `createForTeam` rechaza miembros de entradas retiradas también sin la comprobación del controlador. |

Se revisaron también modelos, rutas, servicios de mutación de categoría y
campeonato, inscripciones de campeonato, seeders y comandos. La aprobación de
una solicitud de campeonato no crea/reactiva entradas. El cambio de modalidad
rechaza dependencias, incluidas entradas retiradas. Las bajas de categoría y
ancestros mantienen en el código la política en cascada documentada por G0.1/ADR-062;
ADR-063/E6 exige cambiar la consecuencia de pérdida de historia, aún sin implementar.
`DatabaseSeeder` crea entidades de ejemplo nuevas; `E2ESmokeSeeder` escribe
fixtures deterministas directamente, pero su gate exige simultáneamente
`APP_ENV=e2e` y `galotxas_e2e`: no es un writer operacional de competición ni
puede ejecutarse en producción. Factories y escrituras SQL arbitrarias no son
superficies de dominio protegidas por estos servicios.

`CompetitionWithdrawalGuard` compone el guard oficial y centraliza las lecturas
actuales de entradas, registros de retirada y evidencia por partido. Rechaza
si **cualquiera de los dos lados** está `withdrawn`, tiene registro de retirada,
o el partido tiene evidencia tipada. Las condiciones son independientes y
fallan cerradas también ante discrepancias del estado vivo. Se rechaza toda
mutación, incluso una revalidación o edición aparentemente idéntica: los
resultados genuinos previos conservan exactamente tanteos, ganador, autoría,
reportes y calendario. Una cancelación ordinaria sin retirada conserva su
comportamiento anterior, incluida la edición administrativa.

El orden de locks de los writers de partido es categoría → resultados
oficiales vigentes → ronda → partido → entradas → registros/evidencia de
retirada; después, reportes/solicitudes y pistas cuando corresponda. La
categoría se obtiene antes del partido, también en `submitRequest`, que antes
bloqueaba sólo el partido. Generadores mantienen campeonato → categorías
ordenadas → resultados oficiales → rondas/partidos → entradas/equipos/miembros;
las comprobaciones nuevas no adquieren categorías adicionales después.
El borrado de usuario toma **todas** las categorías ordenadas, resultados
oficiales y rondas/partidos antes de User. Se evita descubrir sólo categorías
a partir de referencias que un snapshot externo antiguo podría ocultar. Es una
operación administrativa destructiva poco frecuente: se acepta la contención
global adicional para proteger las cascadas y `SET NULL`, sin adquirir categorías
después de User/partidos. Sus referencias se verifican con lecturas actuales.
La confirmación de retirada conserva íntegramente su protocolo, digest y
escrituras de G0.2b. El mutex de categoría serializa ambas operaciones antes de
adquirir los locks subordinados; no hay nuevo orden partido → categoría.

Las comprobaciones decisivas usan `FOR UPDATE`, no modelos recibidos, relaciones
precargadas ni lecturas consistentes previas. Reportes y solicitudes existentes
también se releen con locks; la actualización de propuesta propia reutiliza la
fila actual y no `updateOrCreate`, cuyo SELECT podía usar el snapshot antiguo.
La propuesta preliminar conserva su política previa respecto a resultados
oficiales: adquiere sus locks pero sólo la confirmación aplica el bloqueo
oficial de mutación; **ambas** aplican siempre el guard de retirada.
Los duplicados del índice exacto partido/lado conservan su traducción
controlada. Reportes y reprogramaciones usan `MatchParticipantTransaction`:
cuando abren la transacción raíz fijan **sólo esa transacción** a READ COMMITTED,
como los generadores existentes. Se conservan todos los `FOR UPDATE`: siguen
siendo lecturas actuales y mantienen el mutex de categoría y las filas
existentes bloqueadas hasta terminar. Se evitan así los gap locks sobre lados
ausentes de partidos independientes, cuyos IDs se intercalan entre categorías.
No se modifica el aislamiento por defecto de la sesión ni de la aplicación.

Se ha preferido READ COMMITTED a reintentos acotados: elimina la causa conocida
en la invocación operacional raíz; repetir REPEATABLE READ mantendría el patrón
de huecos y podría volver a agotar los intentos. No hay reintento automático.
En transacciones externas no se ejecuta `SET TRANSACTION`, no se renueva su
snapshot y se conserva el aislamiento del propietario. Una externa REPEATABLE
READ aún puede sufrir contención de huecos entre categorías. MariaDB 1213
(deadlock) y 1205 (timeout), incluidos los envueltos por Laravel al anidar,
abortan **toda** la transacción y normalizan el nivel de transacción a cero
antes de lanzar la excepción correspondiente al propietario de la unidad:

- En raíz, `InvalidArgumentException` mantiene el mensaje de concurrencia y
  la respuesta habitual **422** de los controladores, con `message` y
  `data: null`; no se cambia el contrato global a 409.
- Si ya había una transacción externa al entrar en `run`, se lanza
  `MatchParticipantTransactionInvalidatedException`, que hereda de
  `RuntimeException`, **no** de `InvalidArgumentException`. Conserva la causa
  SQL y declara invalidada toda la transacción externa. Los handlers de
  errores de dominio de los controladores no deben absorberla como 422.
  No existe hoy un llamador operacional que envuelva estos servicios en una
  transacción externa; las invocaciones actuales mantienen el contrato raíz.

Esta distinción corrige M2: la primera remediación M1 usaba también
`InvalidArgumentException` al anidar y permitía confundir un rollback total
con un error de dominio recuperable. El propietario externo debe propagar el
fatal fuera de su unidad y abortar la operación completa; sólo puede capturarlo
en una frontera que dé la operación por abortada. No debe continuar escribiendo,
confirmar trabajo anterior ni reintentar sólo el servicio. Un error de dominio
ordinario sí revierte únicamente el savepoint del servicio y conserva la
transacción del llamador.

**El tipo de excepción no es una barrera de escritura.** Si un llamador ignora
el fatal y continúa después del rollback total, las sentencias posteriores
pueden persistir en autocommit. No se envenena la conexión ni se impide ese uso
incorrecto; abortar sigue siendo responsabilidad explícita del llamador.
Esto es necesario también para 1205, que puede revertir sólo la sentencia en
InnoDB. Los demás fallos SQL conservan su excepción y rollback ordinarios;
no se ocultan FK inválidas, errores de esquema ni fallos de conexión.

Límite de reconnect/aislamiento (observación de auditoría, sin ampliar alcance):
`SET TRANSACTION` configura la siguiente transacción en la conexión física
actual. Si se pierde esa conexión después del SET y Laravel reconecta al
iniciar BEGIN, la conexión nueva puede abrir con el aislamiento por defecto,
sin repetir READ COMMITTED. Este patrón existente no garantiza el aislamiento
a través de esa ventana de reconexión; no se han añadido hooks de reconnect,
reintentos ni un cambio global de aislamiento. Los fallos de concurrencia
siguen teniendo los contratos anteriores, y los fallos de conexión no se
disfrazan de errores de dominio. Las carreras de tests no simulan ese reconnect.

Revisión del mismo patrón en los otros writers protegidos: los guards de
retirada leen huecos en sus tablas de evidencia, pero no insertan en ellas;
los writers de resultados sólo actualizan el partido y reportes existentes.
Los generadores de Liga/Copa ya usan READ COMMITTED cuando son raíz.
**N1 — altas individuales:** el lookup `FOR UPDATE` de `ensureForPlayer`
fue introducido por G0.2c; no se atribuye a código anterior. Sí existían
los locks de rango de `lockEntriesAndTeams`, sobre las mismas tablas. Ambos
pueden bloquear huecos de categorías distintas bajo REPEATABLE READ antes de
insertar una entrada. `CategoryRegistrationController::store`, propietario de
la unidad inscripción + entrada, ahora elige READ COMMITTED sólo si abre raíz,
antes de `DB::transaction`. Conserva el lookup actual, los guards, el orden de
locks y la atomicidad de ambas altas. No intenta cambiar una transacción
externa: ésta debe aportar el aislamiento adecuado para evitar ese patrón.
No se extiende `MatchParticipantTransaction` a inscripciones ni se cambia el
contrato de sus errores SQL. La corrección no rediseña inscripciones, alta de
equipos ni unicidad entre categorías; no garantiza ausencia universal de
deadlocks en esas altas, en transacciones externas o en SQL arbitrario.
Los borrados no realizan el INSERT sobre los huecos consultados y el borrado
de usuario mantiene sus mutexes globales. No se rediseñan estas operaciones.

Si la retirada confirma primero, los writers esperan y rechazan después sin
escrituras. Si confirma primero el writer, la retirada relee los hechos y
rechaza el preview anterior (o la estructura de Copa). Los savepoints de un
llamador no renuevan su snapshot `REPEATABLE READ`: las lecturas actuales
acreditan esta protección de retirada, pero no eliminan el límite de modalidad/
campeonato de G0.2b ni los requisitos de aislamiento de ocupación de pistas ya
documentados. Un llamador debe respetar el orden antes de invocar el servicio;
no puede tomar primero locks de partido/evidencia y pedir después categoría.

Las solicitudes pendientes y reportes huérfanos siguen bloqueando retirada;
no se borran ni se cierran implícitamente. G0.4 debe aportar su resolución
administrativa auditada. G0.3 ya adapta los rankings vivos. Quedan la oficialización compatible
y la política de Copa con retiradas. Ambas dependencias son obligatorias antes de activar el
flujo. Pruebas y límites de concurrencia: `05-testing.md`, G0.2c.

Hallazgos LOW de la auditoría independiente de G0.2c, tras remediar M1:

| Hallazgo | Estado y límite conservado |
| --- | --- |
| L1 — Borrado de usuario con bloqueo global | Deuda aceptada para una operación administrativa rara. `deleteUser` bloquea todas las categorías, resultados oficiales, rondas y partidos; los locks de rango también pueden impedir altas. No se encontraron ciclos en el orden auditado, pero puede paralizar writers y agotar `innodb_lock_wait_timeout` al coincidir con una generación de Liga larga. La auditoría considera prescindible `lockRoundsAndMatches(todas)` porque el guard rechaza antes del `SET NULL`; no se optimiza en este bloque. |
| L2 — Tipo de excepción de miembros retirados | Deuda conservada, fail-closed: un equipo legacy sin entrada que incluya un miembro retirado puede provocar `InvalidArgumentException` desde `assertTeamPlayersWritable` y HTTP 500 en `Api\V1\Admin\CategoryController::storeEntry`, que no la captura, en lugar del 422 de `CategoryEntryIntegrityException`. No se habilita esa alta ni se amplía esta remediación a datos legacy. |
| L3 — Cambio de contrato de errores SQL | Corregido para M1 y endurecido en M2: 1213/1205 en reportes y reprogramaciones mantienen 422 en raíz; si invalidan una transacción externa se propaga el fatal diferenciado, siempre tras rollback íntegro. Los demás `QueryException`, salvo el 1062 del índice esperado, siguen propagándose y pueden producir HTTP 500. Es deliberado: no se disfraza una FK inválida u otro fallo de base de datos de conflicto funcional. |
| L4 — Fixtures legacy entre categorías | Deuda conservada, detectada por análisis. Un partido de ronda A con entradas de B puede invertir partido → entradas frente a una retirada de B, cuyo snapshot también busca partidos por las entradas. Puede producir deadlock/rollback; la retirada ya clasifica la fixture como `inconsistent_fixture`. No se corrigen ni normalizan esos datos en G0.2c. |
| L5 — Reproducibilidad documental | Corregido: los comandos de `05-testing.md` no requieren el bootstrap temporal eliminado; Compose de tests y PHPUnit fijan `SPA_SESSION_AUTH_ENABLED=false`. Es una fragilidad previa de pruebas, no una regresión funcional de G0.2c. |
| L6 — Robustez de las carreras originales | Deuda de tests conservada: `CompetitionWithdrawalWriterConcurrencyTest::race` identifica la consulta por su texto en `SHOW FULL PROCESSLIST`, sin filtrar la conexión del worker ni acreditar `INNODB_TRX.trx_state = 'LOCK WAIT'`; además comprueba fragmentos de mensaje. Serían más estrictos la conexión/espera real y mensajes exactos. Las nuevas carreras entre categorías añaden barreras explícitas antes del INSERT, pero no se presenta ese cambio como cierre de L6. |
| L7 — Lecturas consistentes en el guard de borrado | Informativo, heredado de G0.1: `assertEntriesCanBeDeleted` conserva `exists()` sobre `game_matches` y snapshots oficiales, mientras que las comprobaciones de retirada son actuales. Los llamadores operacionales bloquean antes de su primera lectura consistente; una transacción externa con snapshot previo puede leer historia obsoleta. Es distinto del límite de modalidad/campeonato de G0.2b. |

El snapshot externo antiguo de modalidad/campeonato sigue siendo una limitación
heredada de G0.2b, descrita arriba y en ADR-062; no es un LOW nuevo de esta
auditoría. La observación N1 sobre altas tampoco se atribuye a un identificador
LOW de Claude. M2/N1 y el límite de reconnect se documentan
separadamente, sin borrar el rastro de L1–L7. No se rediseñan bajas ni datos
legacy para cerrar estas correcciones.

### Flujo y presentación (G0.4)

Implementado localmente en G0.4 ([contrato](42-league-incidents-and-withdrawal-administration.md)).
El administrador elige «Registrar
retirada» sobre un jugador o una pareja; la previsualización propone cerrar
como «no disputado por retirada» los partidos no resueltos y sin reportar y se
confirma una sola vez el conjunto completo. Un partido sin resultado no es
necesariamente no jugado: `submitted`, `under_review`, incoherentes o ambiguos
bloquean la confirmación. En Blade y React se mantienen ambos rivales y la
identidad original de la pareja, el retirado figura como «Retirado», los
partidos futuros como «No se disputará · Retirada de [participante/equipo]»,
las cancelaciones registradas como «No disputado por retirada», sin tanteos
artificiales, y las entradas retiradas siguen visibles en listas históricas y
calendarios pese a los filtros `approved`.

**Incidencias sin resultado (G0.4).** Una solicitud de reprogramación pendiente
o los reportes huérfanos de un partido sin resultado bloquean la retirada y la
oficialización. El administrador puede cerrarlos con una resolución auditada.
La resolución es irrevocable, se registra en una tabla append-only y conserva
la evidencia original, la autoría, el motivo y el ancla causal. Cerrar una
incidencia no crea un resultado ni acredita que el partido no se disputara.
Tampoco impide registrar un resultado genuino por la vía administrativa. Los
reportes `submitted` y `under_review` siguen la resolución ordinaria de
conflictos.

**Remediación G0.5b-FIX.**

- Una cancelación ordinaria, sin causa de retirada, de un partido de la
  entrada bloquea la retirada (`ordinary_cancellation`). La retirada la
  congelaría irresoluble. Se recupera devolviendo el partido al calendario por
  la edición administrativa auditada.
- Una resolución solo cierra su incidencia si su ancla causal es coherente
  con el diario de revisiones de su partido: existe, coincide en categoría y
  digest, contiene el reporte cerrado y precede a la retirada que consumió el
  partido. El writer la captura como cabeza bajo el bloqueo del partido. Desde
  G0.5b-FIX2 la aceptación no depende del reloj.
- Los flujos del participante no ofrecen acciones sobre evidencia cerrada ni
  republican reportes de partidos resueltos por retirada.
- Un partido de Liga no disputado por retirada queda `cancelled` y libera su
  pista. Su fecha se presenta como «Fecha prevista», no como reservada. La
  Copa conserva su política de ocupación.
- G0.5b-FIX2: un partido de Copa resuelto por retirada solo se presenta con
  «Fecha reservada» mientras ocupa realmente su pista según
  `VenueOccupancyPolicy` (programado, con pista y fecha). Resuelto en estado
  aplazado o cancelado conserva la fecha, pero no ocupa pista y se presenta
  con la etiqueta neutra «Fecha». La política de ocupación, las reglas
  deportivas y las resoluciones no cambian.

[Contrato](42-league-incidents-and-withdrawal-administration.md#7-remediación-g05b-fix).

---

# 11. Pistas

Una pista (`Venue`) representa el espacio físico donde se programa un partido.

Reglas actuales:

- el administrador puede listar, crear y editar pistas desde el panel Blade;
- el nombre es obligatorio y no puede repetirse a través de los formularios administrativos;
- la ubicación y la descripción son opcionales;
- el modelo actual no dispone de estado activo, por lo que VENUE-1 no incorpora activación ni desactivación;
- una pista asociada a un partido o a una solicitud de reprogramación no puede eliminarse desde el panel, preservando el calendario y su trazabilidad;
- una pista sin relaciones puede eliminarse;
- `DefaultVenueSeeder` crea por nombre el conjunto mínimo `Pista 1` a `Pista 5` sin sobrescribir registros existentes, pero el generador no depende de ese seeder ni de esos nombres;
- `court_number` es la identidad física estructural, positiva y única cuando
  no es NULL. Admin exige el número al crear/editar, sin máximo artificial de 6.
  Legacy NULL permanece legible, sin inferencia/backfill de nombres o IDs;
  el seeder por nombre no clasifica esas pistas;
- Liga/Copa sólo consideran números canónicos 1–6; NULL o números extra no
  aportan capacidad automática. Nombres e IDs nunca expresan elegibilidad;
- falta de una pista obligatoria, metadatos, ventana o capacidad aborta la
  generación sin dejar datos parciales.

## Ocupación física global (5.7-F1)

Cada partido ocupante usa una hora de Venue, globalmente entre todas las
categorías, campeonatos y temporadas que comparten la tabla. `scheduled`,
`submitted`, `under_review`, `validated` ocupan cuando fecha/pista están
completas; `postponed` y `cancelled` liberan aunque conserven ambas para
trazabilidad. Slots incompletos o NULL/NULL no ocupan.

Adquirir o mover ocupación exige HH:00:00; administración/reprogramación pueden
usar cualquier día/hora entera, no sólo el grid automático. Conservar el mismo
slot legacy ocupante permite actualizaciones ajenas al horario sin redondear
minutos/segundos; liberarlo también se permite. Reactivarlo o moverlo exige
horario canónico. Propuestas de reprogramación no reservan, y la confirmación
revalida de forma autoritativa.

`VenueOccupancyService` detecta intervalos solapados de una hora, incluidos
legacy no canónicos; la adyacencia es válida. Se serializan Venues en un lote
ordenado después de los locks de competición/partido, sin orden inverso.
MariaDB añade el backstop exacto `game_matches_venue_occupancy_unique`
`(venue_id, scheduled_date, occupancy_guard)`; no es un constraint DB de
intervalos ni CHECK de hora entera. El preflight bloquea duplicados/solapamientos
ocupantes antes de DDL; legacy aislado no canónico y slots parciales sólo se
diagnostican, sin reparación. El borrado de Venue comprueba relaciones dentro
de una transacción bajo lock, sin locks inversos a GameMatch.

## Liga global de campeonato (5.7-F4)

`GenerateLeagueScheduleService::generate(Championship)` reemplaza el trigger
por categoría: una operación atómica abarca todas las categorías, cada una con
2–10 `CategoryEntry` aprobadas y `age_group` explícito. No hay generador
productivo de Liga por categoría. Round-robin a una vuelta: N par genera N−1
rondas; N impar, N rondas con descanso sin partido placeholder.

`ChampionshipCalendarWindow` toma los viernes `>= start_date` y `<= end_date`:
si empieza viernes usa ese día, si no el siguiente viernes. Reserva los últimos
dos para Copa; la ventana debe contener el máximo de rondas de Liga + 2.
Cada ordinal de ronda comparte fin de semana entre categorías; viernes y
sábado tienen 17/18/19/20, sin festivos. El anclaje viernes determina
elegibilidad del fin de semana. Fechas ausentes/insuficientes abortan.

`LeagueWeekendAllocator` resuelve globalmente cada fin de semana mediante flujo
de coste mínimo determinista sobre disponibilidad externa. `LeagueCourtPolicy`
define primera masculina como abierta/male/nivel 1: singles sólo 4/5 y nunca
1; doubles sólo 1, exclusiva. Las demás categorías usan 2–5 y 6 overflow.
Minimiza cantidad de partidos en 6 y luego prioriza juvenil, abierta nivel 6,
5, 4, 3, nivel 2 femenina, nivel 2 masculina, nivel 1 femenina; primera
masculina no es elegible para 6. Abiertas que no encajan (p.ej. mixed nivel
1/2 o nivel ausente/no soportado) sólo usan capacidad normal.

Regeneración sustituye la Liga completa únicamente si sigue `scheduled`, sin
tanteos/ganador/actores de resultados, informes, reprogramaciones, historial
oficial ni Copa/otra estructura dependiente. Se preserva todo por rollback
ante fallo; no se elimina Copa ni se reparan partidos individuales. Se
considera ocupación externa a la Liga sustituida, incluso de otras temporadas.
La operación raíz usa READ COMMITTED y el orden Championship → Category/
oficialidad → rounds/matches → participantes/dependencias → Venues.

El contrato está implementado y aceptado en staging y producción;
5.7-F está CLOSED / PASS. Unicidad DB de nombres (5.7-H), normalización de
`Round.phase/stage` (5.7-G) y UI React (5.7-D) no se absorben aquí.

---

# 12. Contenidos públicos CMS

El sistema incorpora una primera base técnica para páginas públicas gestionables mediante CMS.

Conceptos:

- Página CMS: contenido público identificado por `slug`, con título, estado y metadatos SEO mínimos.
- Estado de página: una página puede estar en borrador (`draft`) o publicada (`published`).
- Bloque CMS: unidad estructurada de contenido asociada a una página.

Reglas:

- Solo las páginas publicadas pueden leerse desde la API pública.
- Las páginas en borrador no son visibles públicamente.
- Una página `published` sin `published_at` se publica inmediatamente y conserva la fecha nula.
- Una página `published` con fecha futura queda programada y todavía no es visible públicamente.
- Los borradores pueden estar vacíos, pero una página necesita al menos un bloque válido para pasar a `published`.
- El último bloque de una página con estado `published` no puede eliminarse hasta que la página vuelva a borrador.
- Los bloques se devuelven ordenados por el backend.
- El contenido de los bloques se almacena como datos estructurados, no como HTML libre.
- Los bloques pertenecen siempre a una única página CMS.
- El panel administrativo permite crear, editar, ordenar manualmente y eliminar bloques.

Tipos iniciales de bloque:

- `heading`: `text` obligatorio y `level` controlado entre 1 y 6;
- `text`: `text` obligatorio;
- `list`: `items` como lista de textos;
- `image`: `url` obligatoria y `alt` opcional;
- `gallery`: `urls` como lista simple de URLs o rutas internas;
- `button`: `label` y `url` obligatorios;
- `document_link`: `label` y `url` obligatorios.

El panel administrativo crea cada página CMS como borrador con título, `slug` y metadatos SEO mínimos. Tras añadir contenido, la edición permite elegir el estado y `published_at`: una fecha vacía publica inmediatamente y una futura programa la publicación según `config('app.timezone')`. También permite gestionar sus bloques estructurados. La subida de documentos o imágenes todavía no forma parte de esta base técnica; los bloques de imagen, galería y documento trabajan con URLs o rutas ya existentes.

---

# 13. Ámbitos de contenido y responsabilidades públicas

La arquitectura pública aprobada distingue ámbitos que se relacionan con el dominio, pero no comparten necesariamente su persistencia ni sus responsables de edición.

## Dominio competitivo

Incluye temporadas, campeonatos, categorías, participantes, inscripciones, partidos, calendarios, resultados y rankings. Laravel decide sus reglas y React consume sus contratos API. Esta es la responsabilidad funcional principal descrita en las secciones anteriores.

## Conocimiento normativo

El Reglamento es la formulación editorial canónica de las reglas y reside en `knowledge/reglamento/`. Sirve de referencia al dominio ejecutable, pero un cambio editorial con impacto funcional exige revisar el backend y sus pruebas; el frontend nunca interpreta por sí mismo una regla para convertirla en comportamiento.

## Contenido conceptual

Los Conceptos reúnen vocabulario y definiciones canónicas en `knowledge/conceptos/`. No son registros CMS ni reglas deportivas calculadas por React.

## Contenido pedagógico

El Manual será un consumidor público del conocimiento estable de `knowledge/`. Su función será organizar y explicar Reglamento y Conceptos, no duplicarlos. La landing Aprende a jugar será una puerta de entrada divulgativa y no debe confundirse con el Manual.

La Escuela de Galotxas es una sección distinta del Manual. Su metodología, ejercicios y recursos docentes estables podrán proceder de una futura colección de `knowledge/`; los datos operativos y personales pertenecen a Laravel y se administran desde Blade cuando su bloque está implementado. El CMS genérico sólo podrá conservar piezas simples no estructuradas. El contrato funcional y el estado de cada bloque se documentan en `12-school-of-galotxas.md`.

Ese dominio tendrá dos subdominios independientes:

1. **Escuela permanente:** `SchoolProgram`, niveles `SchoolLevel`, horarios semanales, ubicaciones escolares y `SchoolEnrollment`. Admite participantes menores y adultos; la solicitud pública no exige cuenta, comienza pendiente y requiere aprobación. Un menor necesita representante, mientras teléfono y correo son obligatorios en todos los casos.
2. **Centros y actividades educativas:** `EducationalCenter` registra cada centro una sola vez y `EducationalActivity` sus actividades planificadas, completadas o canceladas. Sólo se conserva el número previsto de alumnos, nunca asistentes nominales.

El participante individual de la Escuela no es un `Player`, un centro educativo no es un usuario o equipo y una actividad con un centro no genera inscripciones individuales. `SchoolLevel` tampoco reutiliza las categorías de campeonatos. La inscripción deportiva y la escolar comparten únicamente patrones técnicos.

Desde 6B.1 existe el núcleo operativo de la Escuela permanente:

- `SchoolProgram` conserva configuración, visibilidad, apertura declarada,
  presentación pública, explicación del proceso, contacto operativo privado,
  ubicación habitual y orden. Los registros nacen privados y cerrados. MariaDB
  garantiza como máximo un programa público mediante una ranura generada
  nullable e índice único; el servicio de persistencia añade transacción,
  bloqueo y feedback administrativo.
- `SchoolLevel` pertenece a un programa, admite edades mínima y máxima opcionales, distingue activación y visibilidad y no utiliza slug.
- `SchoolLocation` pertenece exclusivamente al dominio escolar, exige nombre y localidad y admite dirección, activación, orden y notas administrativas privadas. No reutiliza `Venue`, que continúa reservado a pistas competitivas.
- `SchoolSchedule` pertenece a un nivel y una ubicación, usa día ISO 1–7, exige hora inicial anterior a la final y bloquea únicamente duplicados exactos. Los solapamientos parciales continúan permitidos.

La visibilidad efectiva está centralizada en backend: un programa exige `is_public`; un nivel exige programa público y sus propios flags activo y público; un horario exige además horario y ubicación activos. Ocultar o desactivar un padre no modifica flags hijos.

Desde 6B.2, `SchoolEnrollment` registra solicitudes y participantes sin crear `Player`. Pertenece siempre a un programa, puede tener nivel y cuenta opcionales, y conserva nombre, nacimiento, teléfono, correo, representante condicional, estado, fechas del ciclo y notas privadas. El estado nace `pending` y sólo admite `pending → active`, `pending → rejected` y `active → withdrawn`; una baja conserva `activated_at` y una reinscripción futura crea otro registro.

La minoría de edad se calcula de forma determinista con nacimiento y `requested_at`, nunca con la fecha de consulta ni mediante edad persistida. Quien cumple 18 años el día de la solicitud ya se considera adulto; para nacimientos del 29 de febrero se usa la fecha equivalente sin desbordamiento. Un menor exige nombre y relación del representante. En adultos esos campos se normalizan a `null`; teléfono y correo siguen siendo obligatorios.

Las claves foráneas usan borrado restrictivo para programas y niveles. Una restricción compuesta garantiza que el nivel asignado pertenezca al programa; eliminar una cuenta deja `user_id = null` y conserva el histórico. El flujo administrativo no ofrece eliminación normal de inscripciones y los servicios transaccionales asignan estados y fechas.

Desde 6B.3, el segundo subdominio dispone de persistencia y administración propias. `EducationalCenter` exige nombre y localidad, admite contacto opcional, nace inactivo y conserva múltiples `EducationalActivity`. Los centros homónimos son válidos y su orden administrativo es localidad, nombre e ID.

`EducationalActivity` pertenece siempre a un centro y opcionalmente a `SchoolLocation`, usa nombre libre, fecha obligatoria, horas emparejadas, alumnado previsto positivo nullable y el enum `planned`, `completed` o `cancelled`. Toda alta nace planificada. Sólo se admite `planned → completed` o `planned → cancelled`; completar exige alumnado previsto positivo y no existe reactivación. Un centro o ubicación inactivos no admiten asociaciones nuevas, pero las relaciones históricas continúan editables si no se cambian.

Los borrados son conservadores: un centro o ubicación con actividades no se elimina; sólo una actividad planificada creada por error puede borrarse. Una actividad completada o cancelada conserva su histórico. Este subdominio no registra alumnos nominales, no crea `SchoolEnrollment` y no tiene API pública o administrativa.

La lectura pública `GET /api/v1/school` resuelve el único programa público y
proyecta mediante Resources cerrados su contenido administrado, estado
`open|closed|unavailable`, aviso vigente, ubicación habitual activa, niveles
activos/públicos y horarios efectivos. Teléfono y correo permanecen privados.
Si no existe programa público, responde `200` con `data: null`.

`POST /api/v1/school/enrollments` exige disponibilidad centralizada y la flag
`SCHOOL_ENROLLMENT_ENABLED`, cerrada por defecto. Admite nivel opcional, toma
la cuenta exclusivamente de una sesión Sanctum opcional y crea una solicitud
pendiente con aviso versionado, retención inicial de seis meses, rate limit y
honeypot. Desde 6C, `/escuela` consume la lectura y escritura públicas: React
adapta el formulario, pero el backend decide disponibilidad y edad. No existe
seguimiento por ID ni API administrativa.

Desde 7D.2C2A, la inscripción conserva por separado la versión de Privacidad
aceptada y puede originar una `PublicIdentityAuthorization` opcional para el
único alcance `public_competition_identity`. La autorización usa los estados
`pending`, `approved`, `denied`, `revoked` y `expired`, y los modos `alias`,
`name_initial` y `anonymous`. Cuando se solicita en Escuela, nace ligada a la
inscripción, no al jugador: la vinculación sólo se completa
administrativamente cuando `Player.birth_date` coincide exactamente.
Confirmación del representante, revisión y, entre 14 y 17 años, conformidad
registrada son requisitos acumulativos. Sin cualquiera de ellos, con flag
desactivado o tras revocación, la proyección es `Participante`. Al alcanzar 18
años deja de aplicarse la autorización del representante y rige la política
adulta vigente.

MINOR-PUBLIC-IDENTITY-DIRECT-1 añade un segundo origen sin cambiar ese
lifecycle: administración puede iniciar la autorización desde un `Player`
menor ya existente. En ese caso nace con `player_id`, sin inscripción de
Escuela, y el sujeto no admite revinculación. Este origen sólo permite las
solicitudes afirmativas `alias` y `name_initial`; ausencia o rechazo mantienen
`Participante` sin crear un expediente `anonymous` desde administración. El
administrador registra una declaración previa del representante sobre patria
potestad o tutela, no la formula en nombre propio; el instante queda en
`guardian_authority_declared_at` y el evento `REQUESTED` identifica al admin
que realizó el registro. DOB ausente o adulta, datos no proyectables para el
modo, aviso no vigente, evidencia incompleta, flags incompatibles y otra
autorización pendiente o aprobada fallan antes de crear el expediente. Los
estados históricos denegado, revocado o caducado no bloquean una nueva
solicitud.

Desde 7E, `SchoolEnrollment` registra actores y fechas de corrección,
activación, rechazo y baja. Pendientes no formalizadas y rechazadas vencen a
los seis meses; una inscripción activa no vence y una baja vence a los dos
años. Holds motivados suspenden la anonimización. `school:purge-expired`
admite `--dry-run`, es idempotente y elimina PII sin borrar el histórico de
programa, nivel, estado, aviso o transiciones. No está programado en producción.

Los únicos datos sembrados de Escuela se limitan al escenario aislado `E2ESmokeSeeder`, protegido por `APP_ENV=e2e` y la base desechable `galotxas_e2e`; no son datos de desarrollo o producción.

## Contenido institucional

El área Club agrupará Nosotros, Federarse, Federaciones, Prensa y medios y Contacto. El contenido que deba modificar un administrador tendrá como fuente el backend CMS. Debe resolverse previamente la duplicidad actual entre la página estática de Nosotros y su posible versión CMS.

Desde 7C.1, el contenido de Contacto y la recepción de mensajes se mantienen en
ámbitos separados. Títulos, dirección, canales, enlaces y copy pertenecen a
`CmsPage`/`CmsBlock`; una solicitud enviada pertenece al dominio funcional
`ContactRequest` y no es contenido editorial. Conserva nombre, correo, asunto,
mensaje, estado `new|read|closed`, aviso/versión, instante de consentimiento,
estado de notificación y un HMAC temporal de la IP. No conserva IP en claro,
teléfono, archivos, DNI, user agent o cookies.

La solicitud se persiste antes de intentar una notificación auxiliar; por ello
la persistencia acredita recepción. El formulario nace desactivado y aplica
gates fail-closed. Cerrar inicia 12 meses de retención. Blade permite leer,
cerrar, reintentar, colocar un hold y anonimizar al vencer, sin editar el
original ni falsificar consentimiento. El HMAC es purgable a 30 días. Esta
capacidad no crea contenido editorial ni activa producción.

## Contenido editorial temporal

Noticias, actividades, talleres, jornadas, convocatorias, galerías y documentos administrables requieren persistencia, permisos y publicación segura. No deben hardcodearse en React ni mantenerse como copia paralela en `knowledge/`.

Desde 7F.2E, Noticias es la primera capacidad de este grupo implementada de
extremo a extremo. `NewsArticle` es un agregado editorial cronológico separado
de `CmsPage`/`CmsBlock`: persiste título, slug, extracto manual, cuerpo de texto
plano, imagen, metadata SEO, estado y fecha de publicación. Los únicos estados
persistidos son `draft` y `published`; “Programada” se deriva de una fecha
futura y la consulta pública exige publicación efectiva. La primera asignación
de `published_at` reserva de forma permanente el slug, y el soft delete conserva
esa reserva.

La imagen es obligatoria al publicar y requiere alt, procedencia privada y una
confirmación administrativa de derechos preexistentes. Esa confirmación no
crea consentimiento, no reutiliza el avatar privado ni amplía la autorización
de identidad deportiva. Actividades, galerías y documentos siguen siendo
arquitectura objetivo. La matriz de fuentes y el flujo editorial se detallan
en `10-content-governance.md`.

### Noticias por bloques

Las noticias nuevas usan bloques; las anteriores conservan el formato de texto y sus reglas.
[ADR-068](07-decisions.md#adr-068--noticias-por-bloques-y-open-graph-en-el-html-inicial).

- `NewsArticle.content_format` (`text` o `blocks`) se fija al crear y no cambia. `edit_version` aumenta en cada
  guardado de una noticia por bloques; un guardado hecho sobre otra versión se rechaza.
- `NewsBlock` guarda tipo, orden y datos. El documento se sustituye completo, en la misma transacción que la noticia.
  `NewsBlockDocument` define la forma cerrada de los siete tipos: `heading`, `text`, `image`, `gallery`, `list`,
  `button` y `document_link`.
- `NewsArticleImage` es una imagen interior propiedad de una sola noticia. Está pendiente hasta que la cite el
  contenido guardado. Cada guardado retira las que no se usen, y eliminar la noticia las retira todas.
- `body` contiene una proyección generada con encabezados, párrafos y listas, de hasta 20.000 unidades UTF-16. Sin ese
  texto, contiene el resumen. Los pies y las etiquetas de botones y documentos no se proyectan.
- Para publicar o programar se exige, además de lo anterior para la portada, al menos un bloque, y alt, procedencia y
  derechos confirmados en cada imagen usada. Un borrador puede tener esos datos incompletos.

Límites: 512 KB y 100 bloques por documento, 20.000 caracteres por bloque de texto, 100 elementos por lista,
20 imágenes por galería y 60 imágenes por noticia, incluidas las pendientes.

---

# 14. Funcionalidades previstas

Las siguientes capacidades forman parte del roadmap y no deben considerarse implementadas salvo que se indique expresamente:

- pagos online;
- asignación automática de categorías;
- sugerencias inteligentes de categoría;
- notificaciones automáticas, salvo los avisos internos privados ([6.D.3](43-notifications-strategy.md#1224-cierre-definitivo), en producción desde el 2026-12-28);
- mejoras avanzadas de rankings;
- gestión de documentos públicos;
- activación productiva del formulario institucional de contacto.

---

## Mantenimiento

Cuando cambie el flujo funcional de una competición, este documento deberá actualizarse antes o junto con la implementación correspondiente.
