# Aislamiento de entornos Docker

## 1. Propósito

Este documento define la separación obligatoria entre desarrollo, tests backend y E2E. Su objetivo es impedir que una ejecución o limpieza de pruebas alcance contenedores, redes, volúmenes o datos de otro entorno.

La identidad de un entorno no depende de `APP_ENV` por sí sola. Queda determinada conjuntamente por el proyecto Compose, el archivo Compose, la red, el almacenamiento y la base.

El [procedimiento de recuperación local](#recuperación-del-entorno-local)
aplica al primer caso funcional de Copa y a las regresiones posteriores.
Los apartados 24–26 registran la implementación y la cualificación histórica
del gate compartido. El [resumen del perfil B2](#custodia-histórica-del-perfil-b2-del-host)
delimita sus resultados.

## 2. Entornos

El runner ordinario es el punto de partida. Un worktree puede separar archivos,
pero ambos directorios pueden seguir usando el mismo daemon, proyecto, redes,
volúmenes y rutas montadas.

| Entorno | Proyecto Compose | Archivo | Contenedores generados | Red | Almacenamiento de base | Base | Limpieza |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Desarrollo | `galotxas` | `backend/docker/docker-compose.yml` | `galotxas-app-1`, `galotxas-web-1`, `galotxas-db-1` | `galotxas_galotxas_net` | volumen lógico `galotxas_db_data`, físico `galotxas_galotxas_db_data` | `galotxas` | exclusivamente manual, con proyecto y archivo explícitos; nunca desde runners de test |
| Tests backend | `galotxas-test` | `backend/docker/docker-compose.test.yml` | `galotxas-test-test-db-1` y runner efímero prefijado | `galotxas-test_test` | `tmpfs`, sin volumen Docker | `galotxas_testing` | automática mediante `safe-compose-down.sh` |
| E2E | `galotxas-e2e` | `backend/docker/docker-compose.e2e.yml` | `galotxas-e2e-app-1`, `galotxas-e2e-web-1`, `galotxas-e2e-db-1` y runner efímero prefijado | `galotxas-e2e_e2e` | `tmpfs`, sin volumen Docker | `galotxas_e2e` | automática mediante `safe-compose-down.sh` |
| Aceptación G0.5c | `galotxas-g05c` | `backend/docker/docker-compose.acceptance.yml` | `galotxas-g05c-db-1` | `galotxas-g05c_data`, interna | volumen `galotxas-g05c_db_data` | `galotxas` | manual, con `acceptance-db.py real destroy` |

Los nombres físicos reflejan el comportamiento actual de Compose. La propiedad `name:` de cada archivo y los runners con `--project-name` fijan la misma identidad de forma redundante.

## 3. Proyecto Compose de desarrollo

`docker-compose.yml` contiene únicamente `app`, `web` y `db`. Declara `name: galotxas` y ya no contiene perfiles ni servicios de test. Los comandos documentados pasan además `--project-name galotxas`.

Durante 6C.1 no se levantó este proyecto, no se creó su volumen y no se ejecutaron migraciones o seeders sobre él.

## 4. Proyecto de tests backend

`docker-compose.test.yml` contiene únicamente `test-db` y `test`, declara `name: galotxas-test` y utiliza una MariaDB temporal. El punto de entrada oficial desde la raíz es:

```bash
backend/scripts/run-tests.sh
backend/scripts/run-tests.sh --filter=School
```

`GALOTXAS_TEST_DB_PATCH=11.4.12` ejecuta esas pruebas con un parche exacto de
MariaDB. Sin la variable se usa la etiqueta `11.4`. El aislamiento no cambia.

El runner admite un proyecto vacío. Etiqueta los contenedores y la red con
la sesión del gate, comprueba el destino antes de PHPUnit y retira por ID
los recursos acreditados de esa sesión, incluso si la suite falla.

### Imagen de PHP

Desarrollo, tests y E2E construyen la misma imagen, `backend/docker/app/Dockerfile`. Desde M2.1:

| Componente | Referencia |
| --- | --- |
| PHP | `php:8.5.14-fpm-alpine3.25@sha256:5773ad51c021843cfb14c27c52b65ac090eb246ff49e46431379dee1b4cefe9c` |
| Composer | `composer:2.11.4@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e` |
| Configuración | `backend/docker/app/php.ini`: 256 MB, subidas de 10 y 12 MB, y JIT desactivado |

- El usuario `laravel` conserva el UID y el GID 1000. Las guardas, los montajes y las redes no cambian.
- Son los digests de los índices multiarquitectura. Al cambiarlos, actualizar también `backend/Dockerfile`
  ([diseño](02-architecture.md#runtime-de-php-y-construcción-de-imágenes)).
- **El runner reconstruye la imagen de tests en cada ejecución. El contenedor de desarrollo no:** conserva su versión de PHP hasta
  recrearlo con el [comando de desarrollo](#10-comandos-permitidos), `up -d --build`, que conserva el volumen de la base.
- **No crear contenedores auxiliares desde `galotxas-test-test` durante una ejecución.** Heredan de la imagen la etiqueta del
  proyecto Compose. La guarda los trata como recursos ajenos, rechaza la ejecución y deja el gate pendiente de `reconcile`.
- **Ejecutar Composer siempre con `--user`,** como en [`backend/README.md`](../backend/README.md#recuperar-una-instalación-local-existente).
  Si `vendor` tiene archivos de `root`, ese comando no puede reemplazarlos. Se corrige solo la propiedad, y solo en `vendor`:
  `docker exec galotxas-app-1 find /var/www/vendor -xdev -user root -exec chown -h 1000:1000 {} +`.

## 5. Proyecto E2E

`docker-compose.e2e.yml` declara `name: galotxas-e2e`. `frontend/scripts/run-e2e.sh` fija el mismo proyecto, valida la configuración, levanta el stack, migra y siembra sólo la base efímera, ejecuta Playwright y desmonta exclusivamente ese proyecto.

```bash
cd frontend
npm run e2e
```

## 6. Contenedores

Ningún archivo Compose usa `container_name`. Compose genera todos los nombres con el prefijo del proyecto, lo que permite ejecutar los tres entornos sin colisiones de nombre.

La guarda rechaza cualquier `container_name` en las configuraciones de test y, de forma expresa, los nombres locales históricos `galotxas_app`, `galotxas_web` y `galotxas_db`.

## 7. Redes

Cada archivo declara una red lógica distinta:

- desarrollo: `galotxas_net`;
- tests backend: `test`;
- E2E: `e2e`.

Compose antepone el proyecto al nombre físico. Ningún test referencia `galotxas_net`, y la guarda aborta si esa referencia aparece en una configuración resuelta.

## 8. Volúmenes

Sólo desarrollo declara un volumen Docker persistente de base de datos,
`galotxas_db_data`. Tests backend y E2E montan `/var/lib/mysql` mediante tmpfs
y no admiten volúmenes de DB persistentes. E2E sí dispone del volumen propio
`e2e-media` para fixtures multimedia, retirado por su cleanup; no almacena
MariaDB ni sirve como journal de migración. El journal E2E usa su tmpfs
independiente en app. PHPUnit monta en solo lectura el código y vendor, y
escribe en tmpfs privados de su contenedor. Su MariaDB y su red llevan la
etiqueta de sesión del gate.

La guarda rechaza tanto el nombre lógico de desarrollo como el nombre físico histórico `docker_galotxas_db_data`. La limpieza de pruebas puede solicitar `--volumes`, pero en esos proyectos no existe un volumen de base persistente que compartir.

## 9. Bases de datos

Las bases son distintas:

- desarrollo: `galotxas`;
- tests backend: `galotxas_testing`;
- E2E: `galotxas_e2e`.

La configuración PHPUnit fuerza MariaDB, el host `test-db` y `galotxas_testing`. El E2E exige simultáneamente `APP_ENV=e2e` y `galotxas_e2e`; `E2ESmokeSeeder` conserva además su propia defensa. Ninguna de estas comprobaciones sustituye el aislamiento del proyecto Compose.

B2.c2 comprueba además driver, host, puerto, base y usuario de la conexión,
rechaza URL/socket y topologías alternativas, y contrasta la base/usuario
autenticado de su PDO dedicado. En E2E el único destino admitido es
`db:3306`, base y usuario `galotxas_e2e`; no se permite reutilizar la base
persistente de desarrollo cambiando sólo APP_ENV. La guarda exige
`/var/lib/mysql` en tmpfs **del servicio de base**, sin volúmenes persistentes:
un tmpfs del journal de app no sirve como prueba del almacenamiento de MariaDB.
Antes de levantar o migrar también comprueba host/puerto/usuario, y E2E exige
DB_URL y DB_SOCKET explícitamente vacíos para impedir redirecciones desde .env.

El journal E2E vive en `/var/lib/galotxas-migration-journal`, tmpfs de app
configurado explícitamente y separado de los journals de PHPUnit/desarrollo.
Después de `migrate --force`, una comprobación de bootstrap verifica que el
Migrator registró c2 una vez, que existen las tres tablas vacías con su esquema
esperado y que el journal y los seis hashes SQL corresponden al artefacto
final. Sus bytes y el patch MariaDB se imprimen antes de seed/Playwright.
La caducidad del journal con este stack sólo es admisible por tratarse de
fixtures sintéticos desechables. La configuración local persistente para
`composer setup` y `artisan migrate` está en `backend/README.md`.

## 10. Comandos permitidos

Desarrollo, sólo cuando el operador autorice trabajar con la instalación local:

```bash
docker compose --project-name galotxas --file backend/docker/docker-compose.yml up -d --build
docker compose --project-name galotxas --file backend/docker/docker-compose.yml exec app php artisan migrate --force
```

Tests:

```bash
backend/scripts/run-tests.sh
cd frontend && npm run e2e
```

Inspección y regresión de guardas:

```bash
docker compose --project-name galotxas-e2e --file backend/docker/docker-compose.e2e.yml config
backend/docker/test-compose-isolation-guard.sh
```

## 11. Comandos prohibidos

No se admiten:

```text
docker compose down --volumes
docker compose down -v
docker system prune
docker volume prune
```

Tampoco se permite ejecutar `down`, `rm -v`, migraciones destructivas o seeders sin proyecto, archivo y entorno resueltos explícitamente. No deben usarse coincidencias amplias de nombres para eliminar recursos.

## 12. Guardas

`compose-isolation-guard.sh` usa `docker compose config` y verifica antes de limpiar:

- proyecto exacto `galotxas-test` o `galotxas-e2e`;
- archivo Compose canónico del entorno;
- `name:` resuelto coincidente;
- `APP_ENV` esperado;
- base esperada;
- almacenamiento `tmpfs`;
- ausencia del volumen y red de desarrollo;
- ausencia de nombres fijos de contenedor;
- prefijo correcto de cualquier contenedor, red o volumen ya etiquetado para el proyecto.

`safe-compose-down.sh` exige entorno, proyecto y archivo como tres argumentos
obligatorios. En PHPUnit vuelve a validar el Compose y comprueba la etiqueta
de sesión y la pertenencia de cada recurso antes de retirar contenedores y
red por ID. Los residuos de otra sesión, los volúmenes o una atribución
incierta bloquean la limpieza. E2E conserva su `down --volumes --remove-orphans`.

`test-compose-isolation-guard.sh` acredita configuraciones seguras y fallos ante proyecto de desarrollo, volumen local, base incorrecta, entorno incorrecto, nombres fijos, archivo inesperado y cleanup sin proyecto.

## 13. Flujo E2E

1. Resolver rutas absolutas y el proyecto `galotxas-e2e`.
2. Validar configuración y recursos existentes.
3. Limpiar, mediante el helper seguro, sólo residuos del mismo proyecto.
4. Levantar y esperar app, web y MariaDB E2E.
5. Ejecutar migraciones y `E2ESmokeSeeder` en la base temporal.
6. Ejecutar Playwright desde el runner oficial.
7. Validar de nuevo antes del cleanup.
8. Desmontar sólo `galotxas-e2e`.
9. Eliminar informes únicamente tras un resultado correcto.

## 14. Flujo de tests backend

1. Resolver `docker-compose.test.yml` y `galotxas-test`.
2. Comprobar el socket Unix local, entrar en el gate y validar el Compose
   resuelto. Exigir proyecto vacío y mantener E2E fuera de ejecución.
3. Iniciar `test-db` sobre `tmpfs`. Comprobar salud, red efectiva, pertenencia
   de la instancia, ausencia de puertos y filesystem de datos.
4. En el mismo contenedor que ejecutará PHPUnit, comprobar rutas y montajes,
   vendor frente al lock y la identidad de Laravel y del PDO de Copa sobre
   el esquema vacío. Sólo entonces ejecutar `php artisan test`.
5. Validar de nuevo y retirar únicamente los IDs de la sesión. El gate
   conserva el resultado del runner y el de la limpieza por separado.

## 15. Limpieza segura

Los runners no invocan `docker compose down` directamente. La única ruta automática es:

```bash
backend/docker/safe-compose-down.sh e2e galotxas-e2e backend/docker/docker-compose.e2e.yml
backend/docker/safe-compose-down.sh test galotxas-test backend/docker/docker-compose.test.yml
```

El helper resuelve la ruta real antes de actuar. Un archivo alternativo, un
proyecto modificado o una guarda fallida impiden la limpieza.

## 16. Verificación previa

Antes de una regresión integral se inspeccionan, sin credenciales:

```bash
docker compose ls --all
docker ps -a
docker volume ls
docker network ls
```

En la revalidación de 6C.1 no apareció ningún proyecto o recurso Galotxas antes de las pruebas. El volumen de desarrollo perdido no había reaparecido.

## 17. Verificación posterior

Después de PHPUnit y E2E deben quedar vacías las consultas por etiquetas de `galotxas-test` y `galotxas-e2e` para contenedores, redes y volúmenes. También deben faltar `frontend/test-results`, `frontend/playwright-report` y `frontend/blob-report` después de una ejecución correcta.

La prueba 6C.1 observó durante E2E cuatro contenedores prefijados, la red `galotxas-e2e_e2e`, cero volúmenes y `tmpfs` en la base. Después del cleanup no quedó ningún recurso de test.

## 18. Incidente de 6C

Durante la limpieza posterior a una validación de 6C se ejecutó:

```bash
docker compose --file backend/docker/docker-compose.yml --profile test down --volumes --remove-orphans
```

El archivo reunía entonces desarrollo y tests backend. Como el comando no fijaba proyecto, Compose derivó `docker` del directorio del archivo y consideró todos los servicios y volúmenes del mismo archivo parte del mismo proyecto.

## 19. Recursos eliminados

La operación detuvo y eliminó:

- `galotxas_web`;
- `galotxas_app`;
- `galotxas_db`;
- el contenedor temporal `docker-test-db-1`;
- la red `docker_galotxas_net`;
- el volumen `docker_galotxas_db_data`.

Los nombres fijos de los contenedores de desarrollo ocultaban visualmente el prefijo real del proyecto, pero no cambiaban la propiedad Compose del volumen y la red.

## 20. Impacto

Se perdió el volumen persistente de la base local de desarrollo. No se demostró impacto en el código fuente ni en los cambios pendientes de 6C. El repositorio y los artefactos de Knowledge permanecieron intactos.

## 21. Recuperación

No se intentó reconstruir la base durante 6C.1.

- **Datos reproducibles:** migraciones y seeders explícitos podrían regenerarlos en una reconstrucción futura autorizada.
- **Datos únicos sin backup:** se consideran no recuperables mientras no aparezca una copia; no deben inventarse.
- **Dump encontrado:** debe inventariarse, verificarse y restaurarse sólo con autorización humana sobre un volumen nuevo.
- **Reconstrucción limpia:** requiere autorización explícita para crear el proyecto de desarrollo, el volumen, migrar y ejecutar únicamente los seeders acordados.

## 22. Prevención

La prevención combina:

- archivos separados;
- nombres de proyecto declarados y pasados por CLI;
- redes y bases diferentes;
- `tmpfs` en pruebas;
- ausencia de `container_name`;
- runners únicos;
- configuración resuelta validada;
- cleanup encapsulado;
- regresiones negativas;
- inventario antes, durante y después.

No se vuelve a atribuir seguridad a una sola variable de entorno.

## 23. Criterios de aceptación

DOCKER-ENVIRONMENT-ISOLATION-1 queda aceptado cuando:

- las tres configuraciones resueltas son disjuntas;
- las guardas positivas y negativas pasan;
- un recurso centinela ajeno sobrevive al cleanup E2E;
- las suites backend, frontend y E2E finalizan correctamente;
- Knowledge conserva sus hashes;
- no se reconstruye desarrollo;
- no quedan recursos o informes temporales.

La revalidación del 30 de julio de 2026 cumplió estos criterios. Una red centinela temporal sin volumen ni datos permaneció presente después del cleanup E2E y se eliminó después de verificar la no destrucción.


## 24. A0-RG — Control local del stack de tests

**A0-RG y A0-RG-C: cierre sintético auditado (2026-12-03), incorporado al
baseline `8e95e3e` (2026-12-04), sin despliegue. LOCAL ONLY / NOT DEPLOYABLE.** Las
auditorías independientes de implementación y diferencial, referenciadas con
SHA-256 en [testing](05-testing.md#auditorías-del-cierre-sintético), acreditan
el alcance sintético. A0-RG-F incorpora sus cuatro notas documentales, sin
cambios funcionales ni nuevas pruebas. No hay cualificación operacional:
Docker real y PHPUnit siguen NOT_RUN para este bloque. A0-R sigue detenido,
A0-RG-Q y el contrato A0-R2 pendientes; HIGH-1 abierto y P2-2, W2–W6 y
D07–D10/B3–B5 bloqueados. D07–D10/B2 conserva el bloqueo de ejecución;
su implementación estática posterior y pendiente de checkpoint es NOT VALIDATED
([doc39 §32](39-competitive-history-deletion-guards.md#32-e6-d07d10-b2--integración-copa-estática--not-validated)), sin modificar este cierre histórico ni sus restricciones.

El protocolo añade exclusión a los puntos de entrada de §4 y §15. Antes de
registrar traps destructivos o llamar Compose, run-tests.sh entra en
`test-stack-gate.py` mediante `/usr/bin/python3 -I -B`. El gate abre
`$HOME/.local/state/galotxas-test-stack-control/stack.lock` sin truncarlo y
adquiere flock exclusivo no bloqueante. HOME se contrasta con passwd para
el UID efectivo; no se acepta otro HOME ni XDG_STATE_HOME como sustitución.
La ruta debe ser canónica, privada y local Linux; se rechazan symlinks,
ancestros modificables por terceros, enlaces múltiples y archivos/modos
incompatibles. Se usa openat encadenado y se coteja pathname/FD tras adquirir.

**Nota RGI-L5 — remedio de configuración:** si `$HOME/.local` o
`$HOME/.local/state` permiten escritura de grupo (por ejemplo con umask 002),
se rechazan con 73/DIRECTORY_UNSAFE aunque el grupo sea privado. El propietario
debe revisar modos, titularidad y ACL y obtener autorización para retirar la
escritura de terceros en los ancestros; el directorio de control exige 0700
y sus archivos 0600. El gate no hace chmod/chown correctivos. Si un componente
del home es symlink, la cadena tampoco está admitida: hay que acordar con el
administrador un home canónico registrado en passwd y una cadena sin enlaces,
o dejar la integración bloqueada. Cambiar solo HOME/XDG, seguir los enlaces
o relajar el guard no es un remedio. A0-RG-F no cambia permisos ni home alguno.

**Nota RGI-L6 — intérprete:** se requiere `/usr/bin/bash`, ruta absoluta del
exec del gate. Tener bash en otra ruta de PATH no satisface esa dependencia.
El alcance auditado es Linux/WSL con `/usr/bin/python3` y `/usr/bin/bash`
disponibles; otros sistemas o layouts requieren provisión/cualificación
separada, sin fallback ni garantía de portabilidad adicional.

El estado mutable (`state.json`, temporal `state.json.next`) vive junto al
lock, fuera del repositorio y de la custodia P-2. Escritura bajo lock con
reemplazo atómico y fsync de archivo/directorio; esquema y vocabulario cerrados.
Los archivos nuevos usan 0600 y el directorio 0700. No se modifica la propiedad
ni los permisos de archivos existentes; el lock nunca se elimina/reemplaza.

El proceso admitido hace exec de Bash: conserva PID/starttime, pgid, sid y los
tres descriptores estándar. No hay setsid/setpgid, transferencia de terminal
ni supervisor que duplique Ctrl-C. Bash es el supervisor persistido y su
cliente foreground conserva la OFD de bloqueo, incluso si muere Bash por
SIGKILL. Los clientes de inspección internos también reciben el FD mediante
pass_fds explícito. No se llama LOCK_UN; se cierra cada copia al terminar.
La terminación del cliente no acredita la desaparición de contenedores.

A0-RG-C (RGI-M1) restaura inmediatamente antes de exec las disposiciones
SIG_DFL de SIGPIPE/SIGXFSZ y SIGXFZ si está definida: CPython las ignora al
arrancar y execve no las restaura por sí solo. No cambia SIGINT/SIGTERM ni las
disposiciones en las rutas inspect/reconcile/verify. Se observa SigIgn después
del exec, además de conservar las regresiones de TTY, grupos y bloqueo.

safe-compose-down.sh valida sus tres argumentos antes del gate (64 si faltan).
Solo su rama exacta `test` adquiere/reutiliza el lock: e2e mantiene la política
anterior. La invocación anidada necesita FD de archivo regular 0600, dev/inode
correctos, registro kernel FLOCK WRITE de esa OFD en fdinfo, sesión activa y
supervisor vivo de la misma generación. No llama flock sobre el heredado ni
acepta un booleano de entorno. Reapertura, FD cerrado, otro inodo o sesión
falsa rechazan. No se añade un subcomando down desprotegido.

**Nota RGI-L7 — tabla frente a código:** la tabla siguiente describe el flujo
ordinario esperado y la persistencia bajo lock, no una lista exhaustiva de
predecesores impuesta por el código. `phase` admite cualquier origen ACTIVE
(ACQUIRED/RUNNING/CLEANING), incluidas repeticiones RUNNING → RUNNING o
CLEANING → CLEANING; no exige la adyacencia estricta sugerida por las filas.
Mantiene la validación de capacidad y el requisito de titular runner para
RUNNING. Además, pasar a ORPHANED sustituye el motivo previo por OWNER_LOST:
result/cleanup se conservan, pero puede perderse el diagnóstico anterior.
Ambas limitaciones siguen presentes; esta nota no es una corrección de código.

Flujo ordinario esperado:

| Origen | Condición / operación autorizada | Destino y retorno |
| --- | --- | --- |
| Ausente / IDLE / COMPLETED | Lock adquirido, propietario previo terminado, inventario conocido sin cualificados ni ordinarios activos | ACQUIRED antes de ejecutar el cuerpo |
| ACQUIRED | Guard ordinario válido, antes del down inicial | CLEANING |
| CLEANING | Cleanup inicial correcto y runner titular | RUNNING antes del run original |
| RUNNING | Entrada al cleanup final con capacidad válida | CLEANING |
| ACQUIRED / RUNNING / CLEANING | Cleanup cero e inventario independiente vacío, incluso con resultado de interrupción | COMPLETED, conservando el resultado del cuerpo; INTERRUPTED para 129/130/143 |
| Cualquier sesión activa | Cleanup fallido o recursos restantes, con independencia del resultado del cuerpo | INCOMPLETE; no aceptación implícita |
| Activo / INCOMPLETE / ERROR | Nueva admisión observa supervisor perdido | ORPHANED y 76; sin cleanup |
| Sesión activa | No puede observarse el estado de recursos al finalizar | ERROR y fallo no cero |
| No terminal ordinario / ausencia / COMPLETED | reconcile exclusivo, sin supervisor, atribución suficiente y sin recursos activos/cualificados | IDLE; solo reconciliación de estado |
| Desconocido/incompatible | Validación de esquema, capacidad o rutas falla | Rechazo 73/78, sin sobrescribirlo |

Un fallo de guard previo a cualquier limpieza termina con su código y sin
down. Un down inicial parcialmente fallido deja INCOMPLETE y no se repite
por EXIT. Cleanup final fallido convierte 0 a 1 y conserva r si ya era no
cero; los campos result/cleanup/reason distinguen procedencia. Un cierre que
no pueda comprobarse después de r=0 no se presenta como PASS.

RGI-M2 separa resultado del cuerpo, cleanup, inventario y estado persistente:
un COMPLETED con result=130 y reason=INTERRUPTED no es PHPUnit PASS. Permite
la siguiente admisión ordinaria sin reconcile cuando ya se acreditó cierre
seguro; la nueva admisión inventaría otra vez. Un exit cero del cleanup no
basta. Inventario desconocido produce ERROR, recursos restantes o cleanup
fallido producen INCOMPLETE y siguen requiriendo recuperación verificada.
El helper directo que comunica un cleanup no cero mantiene su política
conservadora (RGI-L3); no se amplía recuperación cualificada ni inspect/reconcile.

La admisión inventaría contenedores, redes y volúmenes mediante propiedades
permitidas; no lee logs, env, credenciales ni cmdline. Los recursos deben
atribuirse por proyecto y nombres coherentes. Recurso ordinario vivo,
cualificado (incluso detenido) o identidad dudosa rechazan con 76. Un modo o
proyecto desconocido en el JSON persistente se rechaza con 78. El namespace
cualificado reservado solo se detecta para bloquear; no existe launcher ni
contrato del override/preflight implementado.

`inspect` y `reconcile`, comandos y códigos están descritos en
[testing A0-RG](05-testing.md#a0-rg--protección-local-del-runner).
inspect es no mutante sobre archivos/estado/Docker: sondea una OFD independiente
y, si está libre, conserva el lock durante la observación para evitar una
instantánea IDLE incoherente; si está ocupado no espera. No es la verificación
de una capacidad heredada. Su listado de titulares mediante /proc puede ser parcial
por permisos y lo declara con holder_attribution_complete. PID+starttime+boot
identifican al supervisor; comm sirve solo para identificar posibles clientes
Docker, no prueba ausencia de otros. La salida es una instantánea temporal,
no una garantía global ni autorización para limpiar.

**Nota RGI-L8 — efecto sobre otras admisiones:** cuando el lock estaba libre,
inspect lo retiene durante hasta tres inventarios de 20 s cada uno (hasta
60 s). Puede causar 75/LOCK_BUSY en un runner concurrente aunque no haya una
suite activa. Con un titular que está persistiendo, puede observar un
ATOMIC_PENDING transitorio bajo lock ocupado; no equivale por sí solo a
corrupción permanente. No se debe borrar estado/lock para evitar ese rechazo.
El comportamiento se registra y no se modifica.

La recuperación ordinaria segura consiste en inspeccionar, resolver fuera del
gate cualquier recurso pendiente mediante intervención expresamente autorizada
por ID y volver a reconcile. Este comando no detiene ni elimina recursos:
los ordinarios detenidos atribuidos pueden dejarse para el siguiente cleanup
normal, tras pasar a IDLE; cualquier resto cualificado bloquea. Un `.next`
residual se trata bajo lock y con hechos de propietario/recursos completos;
un estado desconocido sin predecesor verificable no se reconstruye por intuición.
Nunca se propone rm de lock/estado ni recuperación por antigüedad.

La comprobación de exclusión no puede proteger entradas no cooperativas.
Antes de cada sesión cualificada se deberá acreditar quiescencia de main,
otros checkouts sin gate, otros UID, Docker manual/API, Windows y otras WSL
que compartan daemon. No es un lock global de Docker Desktop ni una barrera
contra root o el mismo UID. Su éxito sintético no cualifica el montaje real,
el cierre normal de productores ni P4. El cierre sintético ya auditado no
sustituye la cualificación del CLI real ni la regresión del runner autorizado
antes del uso operacional. El guard cualificado pertenece a A0-RG-Q, condicionado
al contrato posterior A0-R2; compose-isolation-guard.sh permanece intacto.

A0-RG-C corrige además RGI-M3: RG08/RG27 conservan sus casos, pero usan homes
y estados temporales privados, incluidos ausente, válido, INCOMPLETE y corrupto.
La validación de ruta/permisos y la primitiva kernel son las productivas; la
inyección de passwd/home queda en el shim de pruebas, sin nuevos overrides
CLI/env. La suite se repite en secuencias distintas y no modifica el estado
operacional del usuario. A0-RG-C cuenta con auditoría diferencial favorable
para ese alcance sintético; Docker real continúa NOT_RUN y A0-R permanece detenido.
La regresión correctiva pasa 54 casos en orden normal y 54 en inverso, sin
omisiones; las 19 comprobaciones del guard se repiten con su doble de Compose.
Son 54 casos únicos ejecutados dos veces, no 108 casos distintos; no se repiten
en A0-RG-F. RGC-L1 a RGC-L4 permanecen como limitaciones aceptadas del alcance
sintético, sin corrección, detalladas en [testing](05-testing.md#limitaciones-conocidas-aceptadas-del-cierre-sintético).
RGC-L5 queda atendido mediante las cuatro notas de registro anteriores. El
controlador posterior tiene su propio estado de implementación y revisión (§25).
El cierre del gate no habilita producción, despliegues ni las fases bloqueadas.

## 25. A0-RG-O1-C — Controlador y candidato a smoke `exclusion`

**2026-12-04. Estado histórico: implementación sintética auditada y cerrada
con condiciones; cualificación operacional pendiente. Docker activo continúa prohibido.
LOCAL ONLY / NOT DEPLOYABLE.** La auditoría independiente O1-C, referenciada
con ruta relativa y SHA completo en [testing](05-testing.md#auditoría-independiente-o1-c-y-cierre-documental-o1-c-f),
acepta B-1 y H-1 a H-4 dentro de su frontera declarada. Condiciona el positivo
real de H-4 a O1C-M2; no acredita la matriz Docker. O1-C-F actualiza solo
documentación e integridad y conserva íntegros los dos Python auditados.
El cierre operacional posterior, limitado a `exclusion/docker` con fuentes
S1, se registra en §26 y no amplía las garantías de este cierre sintético.
El controlador
`backend/docker/qualify-test-stack-gate.py` prepara seis contratos cerrados:
`exclusion`, `inheritance`, `supervisor-kill`, `survivors`, `tty` y `recovery`.
Solo `exclusion` con cliente `docker` puede superar la política operacional
de esta versión; los otros casos devuelven `2/SCENARIO_NOT_QUALIFIED` cuando
sus comprobaciones anteriores son concluyentes. No hay flag para habilitarlos.
La costura Python de fixtures permite probarlos sintéticamente; no autoriza
su uso operacional. Resultados y limitaciones en
[testing O1-C](05-testing.md#a0-rg-o1-c--corrección-del-controlador).

El controlador carga el gate original por ruta y SHA. Reutiliza `main` con
`repository=fixture` para el cuerpo inocuo, `verify`, `phase`, `finish`,
`inventory`, `inspect`, `reconcile`, identidad PID y `Control.acquire`.
No modifica el gate ni invoca runner/helper/guard ordinarios. No implementa
otro flock ni otra máquina de estados. El baseline TTY usa `Control.acquire`
fuera de `main` y sigue pendiente de cualificación real.

### Frontera de procesos y preflight por escenario

Antes de operaciones del gate/daemon, la CLI compara los namespaces PID y
usuario, boot, distribución y mapa UID locales con una referencia obtenida
por el servicio Windows WSL: ejecutable fijo
`/mnt/c/Windows/System32/wsl.exe`, distribución fija `Ubuntu`, programa fijo
de solo lectura. Esa referencia se obtiene fuera del namespace evaluado;
no se deduce de PID1 local ni de la longitud de NSpid. Referencia inaccesible,
desajuste o fallo produce `78/OPERATIONAL_NAMESPACE_UNVERIFIED`. No hay
override operacional por argumentos o entorno. La confianza se limita al
WSL/Windows instalado y su distribución Ubuntu; no protege frente al mismo
UID modificando código o un administrador Windows hostil. Otra distribución
requiere una decisión de código y revisión separadas. Tampoco cubre la
evasión deliberada por el mismo UID mediante montajes `bind` de un lanzador
falso o datos falsos sobre `/proc` (O1C-L3). La protección frente a entrar
accidentalmente en un namespace privado no es una frontera contra ese actor.

Para `inheritance`, `supervisor-kill` y `recovery`, el preflight adquiere con
`Control` original un lock privado nuevo fuera del repositorio y del control
operacional. Ejecuta `holders` original y valida la OFD/fdinfo y generación
propia. Una atribución parcial, permiso denegado o lectura inconcluyente
produce `2/PROC_ATTRIBUTION_INCOMPLETE` antes de preparar cuerpos o crear
contenedores. Se registra la observación técnica, sin argumentos ni entorno
de procesos. La inspección de un gate libre no acredita esta capacidad.
La sonda privada se cierra y retira; no cambia estado operacional.

`exclusion` comprueba gate terminal, lock libre al admitir, namespace Docker
vacío y ventana cooperativa. No necesita atribuir todos los fd del host:
durante la contención la información incompleta se conserva como observación,
sin convertirla en ausencia de titulares. TTY y supervivientes tampoco se
habilitan operacionalmente por carecer de este requisito adicional.

Limitaciones conocidas de la auditoría:

- **O1C-M1:** en el host, `test_13/56/57` no llegan a verificar exclusividad
  de identificadores/sobrescritura, fallo de limpieza ni fallo parcial porque
  el rig usa `inheritance` por defecto. Son propiedades independientes de la
  atribución global, pero quedan sin acreditar aquí. Junto a los cuatro
  casos que sí requieren `/proc` completo mantienen el resultado de host en
  **73 PASS, 2 FAIL, 5 ERROR, exit 1**, sin reclasificar los siete. No bloquea
  el commit ni el candidato `exclusion`; no habilita casos con contenedores.
- **O1C-M2:** falta evidencia positiva de `operational_namespace()` real
  completando la comparación local en el host. `test_73` no discrimina entre
  desajuste detectado e interop/referencia inaccesible: ambos devuelven 78 y
  fallan cerrado. El positivo es condición previa al smoke, no una garantía
  ya acreditada. Un dato de referencia aislado no sustituye esa comparación.

Además, `SCENARIO_NOT_QUALIFIED` se evalúa al final del preflight (O1C-L2),
después de lecturas del daemon, `image save`, inspección real del gate y la
sonda privada para los casos PROC. El rechazo no demuestra ausencia de
efectos previos. Los cinco casos no autorizados no deben invocarse para
comprobar su rechazo contra el entorno operacional.

La selección Docker ambiental (`DOCKER_HOST`, `DOCKER_CONTEXT`, configuración
o TLS alternativos) se rechaza como ambigua. El contexto activo y su endpoint
se consultan sin `--host` ni `DOCKER_HOST`; después se conecta explícitamente
al endpoint autorizado y se coteja el ID real de Engine/Linux. Un contexto
con otro nombre sobre el mismo daemon no aporta aislamiento.

Cada ejecución repite autorización vigente, fuentes, herramientas, gate,
inventario original, censo de IDs, colisiones y prueba estática de imagen.
La guarda de creación repite las condiciones relevantes. Los recursos propios
requieren ID ausente del baseline, recibo CID o barrera adjunta, nonce, caso,
nombre exacto, imagen y daemon. El timestamp del daemon se conserva inmutable
en el recibo; no se compara con el reloj del host para autorizar retirada.

### Retirada, interrupción y terminal

El cuerpo es el único propietario de la limpieza normal. Registra inicio y
resultado. El observador envía TERM solo a generaciones propias, espera el
fin del cuerpo y comprueba ausencia de supervisor y OFD retenida antes de
asumir una retirada no iniciada. No repite una limpieza fallida o incierta;
solo puede verificar ausencia por inventario. Los casos con omisión deliberada
o supervisor muerto usan una única tentativa del observador, registrada.
Si quedan clientes o recursos, falla cerrado y conserva evidencia pendiente.
No hay limpieza global, `down` ni eliminación por coincidencia de nombre.

Los supervisores no TTY tienen sesión/grupo separados del observador. El
controlador atiende INT/TERM y registra las señales recibidas durante la
recuperación sin abandonar su recibo. SIGKILL no admite cleanup automático:
la recuperación futura exige generaciones/IDs propios y hechos verificables.
Un fallo original no se convierte en éxito por una retirada posterior.

En TTY se capturan atributos en la pty antes del fork. Tras la operación se
comparan antes de restaurar, se restaura y se comprueba por separado la
restauración. Una alteración intencionada produce
`1/TERMINAL_CHANGED_BY_CLIENT` incluso si la restauración tiene éxito.
La pty conserva sesión, grupo foreground y los tres descriptores del cuerpo;
esto sigue siendo evidencia local con cliente doble, no TTY Docker real.

### Condiciones de una autorización posterior

El smoke propuesto no crea contenedores: admisiones inocuas, contendientes
runner/helper `75/75` sin lanzamientos y admisiones posteriores `0/0`.
Sí usa el estado real del gate: crearía o sustituiría `state.json` mediante
las transiciones originales y lo dejaría COMPLETED de la última sesión
`helper`. Cambiarían los tiempos del directorio de control. Ese resultado no
se borra ni equivale a una ejecución ordinaria de PHPUnit (O1C-L7).
Requiere cumplir las condiciones de la auditoría, checkpoint del usuario
limpio y autorización corta ligada a HEAD/fuentes/contexto/daemon/raíz e
imagen, con `cases=["exclusion"]`. La escritura persistente real requiere
aceptación expresa; el GO de cierre sintético o commit no la autoriza.

Antes de autorizar el smoke, deberá superar **en el host, fuera de un
namespace privado**, un `--preflight-only` específico para `exclusion` y
cliente `docker`, autorizado separadamente. No se lo considera no destructivo
solo por el nombre del argumento. Primero deben revisarse la ruta efectiva
del código auditado, sus hashes, argumentos, destinos y efectos previstos.
La lectura estática distingue estas operaciones:

- `main` valida namespace, autorización y repositorio; `Probe` repite las
  comprobaciones de entorno. La rama `--preflight-only` crea un journal y
  llama a `Probe.preflight`; no llama a `execute` ni a las admisiones.
- El preflight consulta contexto/endpoint/daemon, inventario/censo e imagen
  (`image inspect/save`, con consumo de memoria); activa subreaper en su
  proceso. Escribe recibos en una raíz nueva y privada de artefactos.
- `inspect` del gate abre el control existente y puede retener temporalmente
  su flock durante el inventario, causando 75 a otro cooperante. Esa ruta
  no llama a `enter`, `phase`, `finish` o `reconcile`, ni crea el control o
  escribe `state.json`. Para `exclusion` tampoco ejecuta la sonda PROC.

Esta lectura estática no acredita por sí sola el camino positivo o los
efectos observados en el host. La comprobación futura debe conservar
metadatos de control antes/después, journal y resultado, verificar que no
hubo escrituras persistentes inesperadas y demostrar la comparación positiva
completa de la referencia WSL con los hechos locales. Debe obtener exit 0,
con identidad de daemon/contexto/endpoint e imagen aprobadas, gate compatible
sin `.next`, censo inicial conservado y frontera externa verificable. Un 78
o cualquier otra salida no cero es NO-GO; no se reintenta automáticamente.

El stack habitual deberá estar parado y no habrá otra actividad Docker
durante la ventana; este bloque no lo detiene ni modifica para lograrlo.
Tras revisar la evidencia del preflight, solo una autorización expresa
posterior permitirá el smoke y sus escrituras reales. `--execute` repetirá
el preflight completo; un resultado anterior no autoriza hechos nuevos.
La recuperación de su sesión propia solo puede usar `inspect/reconcile`
originales con permiso explícito, sin borrar archivos de estado. El estado
incierto de una admisión posterior puede terminar en RECOVERY_PENDING y
requerir revisión manual (O1C-L5). Ninguna de estas operaciones se ejecuta en
O1-C-F. La matriz completa mantiene **NO-GO** y los cinco escenarios restantes
siguen sin autorización operacional.

La receta restante está preparada: imagen local por ID y prueba de archivos,
sin pull/build, mounts, puertos, credenciales, backend o DB; red `none`,
usuario sin privilegios, rootfs RO y límites de memoria/CPU/PID. La duración
de 20 s no está acreditada para latencias reales de inventario/terminación;
el arranque aislado mínimo y formatos/auxiliares reales siguen pendientes.
Esos riesgos mantienen todos los casos con contenedores en NO-GO.

flock solo excluye cooperantes del mismo control WSL. El censo es un centinela
de IDs, no exclusión de Windows, otras WSL/API o cambios en datos ajenos.
Una frontera externa no verificable, un recurso desconocido nuevo o cualquier
cambio de censo obliga a parar; si se necesita exclusividad del daemon debe
usarse uno separado. A0-R permanece detenido, HIGH-1 abierto, y no se autorizan
A0-R2, A0-RG-Q, P2-1a, P2-2–P2-4, W2–W6 ni D07–D10/B3–B5.
La excepción posterior de D07–D10/B2 es exclusivamente de implementación estática
([doc39 §32](39-competitive-history-deletion-guards.md#32-e6-d07d10-b2--integración-copa-estática--not-validated)); sigue NOT VALIDATED y no habilita ejecución ni despliegue.

## 26. A0-RG-O1-S1-C — Recuperación condicionada de la sesión propia

**2026-12-05. S1-C + M1 implementados y auditados favorablemente.
LOCAL ONLY / NOT DEPLOYABLE.** H1–H3 y S1CR-M1 resueltos según las auditorías
referenciadas en [testing](05-testing.md#auditorías-independientes-y-cierre-s1-f).
S1-F atendió documentalmente S1M1R-D1; la implementación está commiteada en
`2c695ee`. El smoke posterior `exclusion/docker` obtuvo **GO WITH CONDITIONS —
PASS operacional limitado**, con el alcance descrito al final de esta sección.
La matriz completa sigue **NO-GO**. A0-R permanece detenido y HIGH-1 abierto.
El cierre documental no crea autorización temporal ni reserva ventana.

La revisión S1-R identificó tres defectos: el identificador de sesión se
adoptaba desde un `inspect` sin cotejar propietario; la comparación previa
a `reconcile` no compartía su sección crítica; y los timeouts de
`subprocess.run` podían enviar SIGKILL implícitamente a auxiliares.

### Atribución anterior a la recuperación

Cada hijo lanzado tiene un recibo PID/start/boot y un rol. Tras `body.ready`,
el controlador exige que el hijo siga vivo, que su identidad completa
coincida antes y después de `inspect`, y que el estado ACTIVE observado
contenga exactamente ese propietario, rol y proyecto ordinario. Solo entonces
registra `session_attested` y conserva la evidencia de sesión/propietario.
Un timeout, hijo terminado, identidad incompleta o propietario distinto no
otorga autoridad para adoptar el estado encontrado. La sesión de una admisión
posterior que no se haya acreditado sigue requiriendo revisión separada.

### Contrato del gate bajo el mismo flock

La CLI conserva `reconcile` sin argumentos para los usos existentes y añade:

```text
reconcile --expected '{"session":"<32 hex>","owner":{"pid":<entero>,"start":<entero>,"boot":"<UUID>"},"mode":"runner","project":"galotxas-test"}'
```

El JSON contiene exactamente esos cuatro campos y admite modo `runner` o
`helper`. Es evidencia presentada por el controlador, no una credencial frente
a un actor del mismo UID. No se amplía la frontera cooperativa del gate.

La modalidad condicionada no crea infraestructura ausente. Adquiere el flock
original, comprueba su OFD, lee el estado y exige coincidencia de sesión,
propietario original, modo y proyecto antes de modificar nada. Un estado
ausente o ajeno falla con 76; esquema corrupto falla con 78. El controlador
utiliza obligatoriamente esta modalidad: otro `inspect` no sustituye la
comparación dentro del lock.

Si existe `state.json.next`, debe ser válido, pertenecer a la misma sesión y
propietario y tener `sequence` igual al predecesor más uno. Un transitorio
corrupto, cualificado, ajeno o de secuencia desconocida se conserva. No se
aplica la tolerancia del `reconcile` genérico a un `.next` corrupto con
predecesor válido. Las discrepancias conservan ambos archivos.

Se mantienen los rechazos de owner vivo, recursos unknown/qualified y
contenedores activos. La modalidad condicionada exige además inventario
completamente vacío, incluidos recursos ordinary detenidos. Solo después puede
retirar el sucesor acreditado y escribir IDLE/RECONCILED mediante el mecanismo
atómico original. No ejecuta operaciones Docker destructivas.

### S1CR-M1 — Diagnóstico de recuperación y fallo del journal

S1CR-M1 detectó que el controlador propagaba el rechazo antes de registrar el
resultado de `reconcile`. M1 registra primero el evento `reconcile`, con
`operation="reconcile --expected"`, sesión esperada, `outcome` REJECTED o
RECONCILED, código, categoría y fase auténticos del gate y los recibos pendientes
disponibles. No registra stdout/stderr crudos, entornos ni mensajes sensibles.

El rechazo continúa propagándose. Si la recuperación falla dentro de
`execute`, el evento `scenario_error` conserva `recovery=PENDING` y añade
`recovery_error={code, category, phase}` y, cuando existe, `recovery_diagnostic`.
La CLI mantiene `RECOVERY_PENDING`/3; el código original del gate no se pierde
en el evento, la excepción ni el contexto. La operación sigue siendo una sola
llamada a `reconcile --expected`: no hay fallback genérico ni reintento para
obtener el diagnóstico. Los estados y transitorios ajenos se conservan conforme
a la comprobación dentro del flock descrita arriba.

| Resultado del gate | Escritura del journal | Diagnóstico y efecto |
| --- | --- | --- |
| A. Rechazado | Correcta | El evento precede al error y conserva código, categoría y fase del rechazo. Si ocurre durante recuperación, el resumen queda PENDING con esa causa. |
| B. Rechazado | Fallida | Se conserva el rechazo original y se añade `gate_result` y `journal_error` separado, con el nombre de clase del error de E/S. Si también falla el resumen, continúa `RECOVERY_PENDING`/3 y la CLI conserva el contexto seguro. |
| C. Aceptado | Fallida | `Probe.reconcile` produce `JOURNAL_WRITE_FAILED`/CONTROL/3, con `gate_result.code=0`. La reconciliación pudo aplicarse —la prueba observa IDLE—; no se repite ni se revierte, y no se devuelve falso éxito. |

En C, al alcanzarse desde `recover()` dentro de `execute`, el resultado externo
es `RECOVERY_PENDING`/3 con `recovery_error` JOURNAL_WRITE_FAILED y constancia
del código 0 del gate en `recovery_diagnostic`. Cuando no puede escribirse el
journal, la CLI emite `diagnostic_context` en stdout técnico capturado y mantiene
el diagnóstico canónico en stderr. No afirma que exista un evento que no pudo
persistir. Se captura `OSError` para el fallo de escritura; las interrupciones
no se absorben mediante un catch general del journal.

### Supervisión de consultas sin SIGKILL implícito

Gate y controlador comparten `bounded_run` del gate, cargado por ruta y SHA.
Todas las consultas alcanzables —WSL, Git, daemon, inventarios y subprocesos
del gate— usan Popen sin context manager ni `subprocess.run(timeout=...)`.
La comunicación conserva los límites de 5/15/20/25/70 segundos según llamada.
Ante timeout o excepción solo puede solicitar SIGTERM al hijo directo propio,
con PID/start/boot comprobados y pidfd abierto y cotejado. La espera adicional
es de dos segundos; no hay escalada a SIGKILL ni espera deliberada indefinida.

Si el hijo no termina, no puede acreditarse su identidad o quedan pipes
heredadas abiertas, la operación falla cerrada con diagnóstico AUXILIARY_* y
recibos `pending_processes`. No se lanzan más consultas desde esa instancia.
Se conservan los handles; las copias heredadas de la OFD retienen el flock
mientras el auxiliar las mantenga abiertas. No se ejecuta LOCK_UN. La muerte
del padre no se presenta como prueba de muerte de sus descendientes. Los
recibos emitidos por un hijo del gate se preservan incluso si sus pipes
obligan a terminar la observación por timeout; nunca autorizan señalar a un
descendiente meramente reportado. Los recibos pendientes también se conservan
en el journal y en stdout técnico capturado; el diagnóstico permanece en stderr.

Un auxiliar que no atiende SIGTERM permanece pendiente: el código no promete
terminarlo sin otra política autorizada. El operador conserva evidencias,
no reintenta ni borra estado/lock/transitorios y solicita intervención
específica. Los únicos SIGKILL admitidos en S1-C son los de fixtures de las
pruebas históricas, autorizados expresamente; no habilitan señales en una
invocación operacional de `exclusion/docker`.

### Limitaciones conservadas y condición de ejecución futura

Se mantienen los LOW S1CR-L1–L6 y S1M1R-L1–L6 de las auditorías, sin nuevas
correcciones exigibles para el commit. Entre ellos: si `invoke_gate` no devuelve
respuesta no hay evento `reconcile` con resultado; un journal ya inservible al
registrar `scenario_failure` puede saltar la recuperación y perder contexto,
con salida de error; una escritura parcial puede dejar un evento truncado.
Los fallos del journal se simulan y algunas combinaciones se acreditan solo
por lectura. Persisten los límites de cobertura y procedencia de recibos, la
validación incompleta de `pending_processes` en el controlador y la semántica
histórica de `reconcile` genérico. No se presentan como resueltos por M1.

La atribución global `/proc` del host sigue incompleta: siete casos históricos
no acreditan sus propiedades. Los 13 casos M1 dirigidos en host no equivalen a
una suite completa satisfactoria. `inheritance`, `supervisor-kill`, `survivors`,
`tty` y `recovery` permanecen en NO-GO; `operational_case` solo admite
`exclusion/docker`, sin autorización de SIGKILL operacional. Resultados y
alcance en [testing S1-C](05-testing.md#a0-rg-o1-s1-c--aislamiento-de-sesiones-y-supervisión).

El preflight histórico con fuentes anteriores no cualificaba el código S1.
Tras el commit del usuario y con árbol limpio se completaron un preflight
actualizado y el smoke separado descrito abajo, con encargos, autorizaciones
y ventanas propios. Sus evidencias no se confunden con los recibos históricos.
Cualquier ejecución futura requiere un encargo y autorización nuevos ligados
a HEAD, hashes e identidades vigentes, además de ventana confirmada; no se
reutilizan los JSON previos. Las auditorías y el cierre documental no otorgan
esa autorización.

### S1 — Cierre operacional limitado de `exclusion/docker`

El primer smoke manual real obtuvo **GO WITH CONDITIONS — PASS operacional
limitado al escenario `exclusion/docker`**. La ejecución satisfactoria, sus
fuentes exactas, el informe de revisión con SHA-256 y las evidencias se
registran en [testing S1](05-testing.md#a0-rg-o1-s1--smoke-operacional-limitado).
El cumplimiento de O1C-M2 para este caso, según la ruta revisada, se documenta
allí con el preflight S1-P1 y el evento 4 del preflight de `--execute`.
Se acredita el recorrido normal de admisión, exclusión y admisiones
posteriores, con estado persistente final `COMPLETED/helper`, conservado en
disco. La evaluación final `IDLE` y la ausencia observada de supervisor y
bloqueo residual no autorizan borrar ni restaurar ese estado.

El censo conserva IDs de contenedores y redes; los volúmenes solo se comparan
por nombre, sin verificar contenido ni identidad inmutable. La atribución
parcial de `/proc` y la falta de stderr individual de contendientes siguen
limitando la observabilidad. No se acredita exclusividad global ni se dispone
de auditoría completa del daemon. Recuperación, señales, interrupciones y
fallos del journal permanecen sin cualificación operacional; sus garantías sintéticas no se
convierten en acreditación real por este PASS.

`inheritance`, `supervisor-kill`, `survivors`, `tty` y `recovery` siguen
**NOT_RUN/NO-GO**. No hay cualificación completa del gate ni del runner, ni
autorización para repetir el smoke, ejecutar la matriz o reanudar A0-R y las
fases bloqueadas. S1-DOC se limitó a actualizar documentación para revisión
independiente; durante su ejecución y auditoría no se crearon commits ni se
alteraron fuentes o estado operacional.
**LOCAL ONLY / NOT DEPLOYABLE.**

## Recuperación del entorno local

Usar Docker Desktop con integración WSL y el cliente Linux conectado al
socket local. El puente interno usa el modo de gateway `isolated`, disponible
desde [Docker Engine 28](https://docs.docker.com/engine/release-notes/28/).
Los apartados 24–26 y el doble de Docker de `test-test-stack-gate.py`
describen el recorrido histórico con limpieza inicial. El 14 de diciembre
de 2026 el caso focal terminó con siete aserciones, sin advertencias de
PHPUnit y con `result=0 cleanup=0 gate=0`. Se verificó la identidad de
Laravel y del PDO instrumental en MariaDB 11.4.10. El alcance acreditado y
las comprobaciones de Copa figuran en el [registro de pruebas](05-testing.md#retiradas-estado-de-validación).

1. **Destino desechable y limpieza acotada (HIGH-1).** Identificar daemon,
   proyecto, archivos Compose resueltos, red, servicio, conexión efectiva de
   Laravel/PDO, base, usuario y almacenamiento. El destino backend esperado
   es `galotxas-test`, `test-db:3306`, `galotxas_testing` y `/var/lib/mysql`
   en tmpfs. Comprobar ausencia de redirección por URL, socket, cache o
   credenciales heredadas. Verificar los recursos y etiquetas que la guarda
   y la limpieza admitirán antes de permitir cualquier acción destructiva.
   El runner exige un proyecto vacío, comprueba que E2E esté inactivo
   durante la admisión y la comprobación de MariaDB, e impide la conexión
   si el contenedor ve rutas ajenas a la subred de pruebas. Mantener E2E
   fuera de ejecución durante toda la prueba.
2. **Código, dependencias y secretos.** El runner monta rutas seleccionadas
   del backend en solo lectura. El único archivo de entorno permitido es
   `.env.testing`, un montaje en solo lectura del archivo vacío
   `backend/docker/phpunit.env`. Compose y PHPUnit suministran las
   variables. El `.env`, las cachés y los datos de desarrollo quedan fuera
   del contenedor. Laravel usa tmpfs privados para almacenamiento, cachés y
   journals. El preflight coteja vendor con `composer.lock` y requiere las
   dependencias de desarrollo.
3. **Salida privada y resultado verificable.** Limitar acceso a logs y
   temporales, impedir volcado de secretos y registrar de forma mínima
   selección, caso realmente ejecutado, aserciones y código de salida.
   Conservar por separado el resultado de aplicación y la disposición de
   recursos. Ante interrupción o identidad dudosa, detenerse y verificar
   propiedad y estado. Aplicar [W2/P-2 o equivalente](39-competitive-history-deletion-guards.md#316-gate-w2-y-riesgos-residuales)
   antes de incluir las carreras que emiten evidencia sensible.
4. **Alternativa y copias reales.** Si el entorno habitual no permite
   acreditar una garantía concreta, evaluar el ajuste mínimo o una VM con
   daemon, código y recursos segregados. Toda restauración de producción
   requiere un destino propio, privado y separado de los stacks desechables
   de PHPUnit y E2E. El Compose y el preflight de contenedor conservados
   pueden servir como referencia de controles, con el perfil host retirado.

Tras [recuperar vendor](../backend/README.md#recuperar-una-instalación-local-existente),
ejecutar desde la raíz con E2E inactivo. El archivo temporal conserva la
salida original con acceso del operador. El resumen de cierre del gate
registra `result`, `cleanup` y `gate` como valores independientes.
Pasa `--without-tty` primero para que Collision conserve las opciones
de PHPUnit. `--fail-on-warning` se aplica a las advertencias contabilizadas
por PHPUnit. Collision puede mostrar también advertencias PHP que el
código emisor suprime con `@`, como la lectura del entorno ausente.

```bash
(
  umask 077
  log="$(mktemp /tmp/galotxas-copa.XXXXXX)" || exit
  result=0
  backend/scripts/run-tests.sh --without-tty --fail-on-warning --fail-on-empty-test-suite --fail-on-skipped \
    --filter='CupProtectedMutationTest::test_pure_cup_builder_deletes_have_exact_physical_counts$' \
    >"${log}" 2>&1 || result=$?
  printf 'Salida privada en %s\n' "${log}"
  rg -o 'test-stack-gate: result=[0-9]+ cleanup=[0-9]+ gate=[0-9]+' "${log}" || :
  exit "${result}"
)
```

Si se necesita reproducir el resultado, comprobar en la salida privada un
caso superado, siete aserciones y ausencia de advertencias de PHPUnit. El gate
comprueba el inventario final de testing. Si informa recursos pendientes,
verificar su titularidad antes de cualquier intervención.

### Aislamiento y custodia de las carreras de Copa

El caso focal D08→D10 de diciembre de 2026 usó el runner ordinario,
Docker Engine 29.10.1 y MariaDB 11.4.10. La guarda hizo la admisión bajo la
sesión del gate, comprobó el proyecto vacío y E2E inactivo, y verificó la
red interna aislada, la pertenencia por etiquetas, la ausencia de puertos
publicados y el tmpfs de MariaDB. El preflight verificó el driver, esquema,
usuario, hostname, ruta de red, montajes, entorno y dependencias antes de
las migraciones. Los workers identificaron sus propios PDO y el observador
abrió una conexión independiente al mismo servidor.

El runner se invocó con `umask 077`, archivo nuevo por intento y
`stdout`/`stderr` redirigidos. La custodia local de los originales usa
directorios 0700 y archivos 0600. Los temporales de los workers viven en el
tmpfs privado del contenedor y el driver de logs de Docker es `none`. Las
capturas heredadas pueden contener vínculos SQL, datos sintéticos o tokens
de sesión de pruebas. Los informes sólo incluyen recuentos, resultados y
propiedades verificadas del bloqueo. El equivalente de W2/P-2 se delimita
en el [registro de validación](05-testing.md#validación-concurrente-de-copa).

La matriz de Copa, la de Liga D07 y sus regresiones acreditaron HIGH-1 para
sus ejecuciones locales con este runner. El cierre del gate y el inventario independiente
dejaron cero contenedores, redes y volúmenes de testing. Los tres
contenedores activos de desarrollo conservaron sus IDs, tiempo de arranque
y contador de reinicios. E2E estaba inactivo en la admisión y al cierre.
La cualificación histórica del gate compartido mantiene su alcance propio.

c5+c6 reutiliza estos controles y el observador de ancestros para probar el
límite de persistencia del loader c4 en MariaDB 11.4.10. La ejecución con
Docker Engine 29.10.2 conservó los inventarios de desarrollo y custodió
los originales en archivos privados. La correspondencia con W2/P-2 y el
resultado HIGH-1 figuran en el
[registro c5+c6](05-testing.md#g03-b2c5c6--evidencia-oficial-y-reconstrucción-de-liga-v2).

## Entorno de aceptación de G0.5c

Destino propio para restaurar la copia autorizada de producción, bajo la
[excepción puntual](07-decisions.md#g05c--excepción-puntual-a-la-anonimización)
de G0.5c. Se maneja solo con `backend/scripts/acceptance-db.py`, que pasa
siempre proyecto y archivo Compose explícitos e ignora `DOCKER_*`,
`COMPOSE_*` y los `.env` habituales.

| Orden | Efecto |
| --- | --- |
| `prepare` | Crea MariaDB sin datos y acredita el aislamiento. |
| `restore` | Importa, registra la referencia 1, neutraliza, registra la 2 y verifica. |
| `check` | Repite guardas y verificación sin escribir. |
| `validate` | Valida el estado inicial (G0.5c.2c) sin escribir. |
| `grant` | Da al usuario de aplicación acceso a la base ya verificada. |
| `destroy` | Elimina por nombre y etiqueta solo los recursos del proyecto. |
| `migrate-preflight` | Acredita el estado previo, el ejecutor y los digests v1, sin escribir datos. |
| `migrate` | Repite el preflight y aplica las migraciones pendientes. |
| `migrate-compare` | Compara con la referencia 2 en solo lectura. |
| `migrate-validate` | Comparación, esquema, integridad, E1/E2 y digests v1. Registra la referencia 3. |
| `app-start` | Acredita la referencia 3, concede permisos y arranca Laravel y Nginx. |
| `app-admin` | Crea el administrador local. |
| `app-open` | Abre los puertos locales mientras la orden siga en marcha. |
| `app-compare` | Busca cambios en las filas históricas y filas nuevas unidas a ellas, sin escribir. |
| `app-scenario` | Crea una vez la competición sintética de la aceptación v2. |
| `app-http` | Acredita D02, D04 y D06 por la API. Solo muestra códigos. |
| `app-evidence` | Comprueba el avance de la aceptación, sin escribir. |
| `app-stop` | Detiene la aplicación y retira sus permisos. Conserva base y referencias. |

### Arquitectura

- Por defecto el Compose solo arranca MariaDB 11.4. Laravel se ejecuta en un
  contenedor de un solo uso durante las órdenes `migrate-*` y como servicio en
  la [aplicación de G0.5c.4](#aplicación-de-g05c4). No hay workers ni
  scheduler.
- Red interna con puerta de enlace aislada, sin IPv6, DNS externo ni puertos
  publicados. Logs de Docker y de consultas desactivados.
- c2, c2b y c5 solo admiten `APP_ENV=local`, `db:3306` y base y usuario
  `galotxas`. Los nombres internos coinciden por eso con los de desarrollo y
  nunca bastan para identificar el destino.
- El dump crea su propia base. El usuario `galotxas` no tiene permisos hasta
  `grant`.
- Secretos aleatorios, estado y referencias viven en `~/.cache/galotxas-g05c`,
  con permisos `0700`. El backup de WSL ya excluye `~/.cache`.
- `backend/docker/acceptance.env.example` fija la configuración de Laravel, con
  `APP_DEBUG=false`, claves propias y efectos externos desactivados. La usan
  el ejecutor de migraciones y la aplicación.

### Guardas

Antes de cada operación sobre la base se cotejan proyecto, etiquetas, archivo
Compose, IDs, imagen, montajes, red, volumen, ausencia de puertos y nombre de
host del servidor. Cualquier diferencia detiene la orden. Además:

- el modo `real` solo admite la ruta y el SHA-256 de la copia autorizada, y
  exige una terminal y una frase de confirmación para escribir;
- `prepare` y `restore` comprueban que las rutas privadas figuran entre las
  exclusiones del backup de WSL;
- sondas de red, con control positivo, comprueban que no hay salida externa ni
  acceso a la base de desarrollo;
- cada orden compara la huella del stack de desarrollo al empezar y al acabar;
- un fallo conserva el entorno e impide reintentar sobre él;
- los errores de MariaDB se reducen a código y línea, porque su texto puede
  contener datos.

### Neutralización

Se aplica en una sola transacción y solo sobre esta lista cerrada:

| Destino | Acción |
| --- | --- |
| `sessions`, `personal_access_tokens`, `password_reset_tokens`, `jobs`, `job_batches`, `failed_jobs`, `cache`, `cache_locks` | Vaciar |
| `users.password` | Hash bcrypt válido en formato, sin contraseña conocida |
| `users.remember_token` | `NULL` |
| `public_identity_authorizations.confirmation_token_hash` | `NULL` |

Poner a `NULL` el hash de confirmación es compatible con el dominio: la
columna es anulable, no tiene `CHECK`, el servicio la anula al consumir o
caducar el enlace y el reenvío genera otra. Estado, fechas y eventos no
cambian. Única diferencia: una solicitud pendiente no pasará a `expired` al
abrir su enlace antiguo, porque este ya no se reconoce.

`contact_requests`, sus eventos y `school_enrollments` se conservan. Una
`APP_KEY` nueva no invalida datos: no hay columnas cifradas y solo se usa en
HMAC de límites de peticiones y en `contact_requests.ip_hash`, que dejará de
ser comparable con peticiones nuevas.

### Referencias de integridad

Dos archivos privados guardan, por tabla, filas y huellas HMAC del esquema y
de cada columna: `reference-1-imported.json`, antes de neutralizar, y
`reference-2-neutralized.json`, antes de migrar. La diferencia entre ambos
debe limitarse a la lista autorizada. La segunda fue la base de comparación
de G0.5c.3.

`reference-3-migrated.json` fija el estado posterior a las migraciones y
anterior a cualquier modificación de la aceptación funcional. **Es una
referencia de integridad, no una copia restaurable:** permite detectar
cambios, pero no deshacerlos. Para volver a ese estado hay que reconstruir
desde el original.

`destroy` borra la clave de las huellas y deja las tres referencias sin uso.

### Migraciones pendientes

Pendientes en producción y staging. En la copia aislada están
[aplicadas y validadas](05-testing.md#g05c3--migración-real-en-el-entorno-aislado).

Respecto a las 54 de producción faltan diez. Todas son forward-only y ninguna
transforma ni rellena datos. En conjunto añaden 18 tablas vacías, 47 claves
foráneas, 74 `CHECK`, 22 triggers y una columna.

| Migración | Crea | Depende de | Ante un fallo parcial |
| --- | --- | --- | --- |
| `2026_11_08_000000` retiradas de Liga | `category_entry_withdrawals`, `category_entry_withdrawal_matches` | Tablas históricas. Se niega si hay entradas `withdrawn`. | Elimina solo las tablas con su marca. |
| `2026_11_14_000000` procedencia (c2) | `league_category_geneses`, `league_generation_manifests`, `category_entry_withdrawal_observations` | La anterior | Journal. Compensa solo ante rechazos conocidos; si duda, se detiene. |
| `2026_11_15_000000` revisiones (c2b) | `game_match_result_revisions` | Las dos anteriores | Journal, sin compensación. |
| `2026_12_15_000000` archivo (DM-2) | `category_archive_events`, `category_archive_event_matches`, cuatro triggers y **`categories.archived_at`** | `categories`, `game_matches` | Journal, sin compensación. La columna es el último paso. |
| `2026_12_16_000000` versión de confirmación | `category_entry_withdrawal_confirmation_versions` | La primera | Una sola sentencia atómica, sin journal. |
| `2026_12_18_000000` Liga oficial v2 (c5) | `category_official_result_sources`, `category_official_result_participants`, cuatro triggers | `category_official_results` | Journal, sin compensación. |
| `2026_12_19_000000` cuadro de Copa | `cup_renunciations`, `cup_draw_sources`, cuatro triggers | La anterior | Igual |
| `2026_12_19_000001` retiradas de Copa | `cup_withdrawals`, `cup_withdrawal_resolutions`, cuatro triggers | La anterior | Igual |
| `2026_12_19_000002` Copa oficial v2 | `cup_official_sources`, `cup_official_participants`, cuatro triggers | La anterior | Igual |
| `2026_12_20_000000` incidencias de Liga | `league_incident_resolutions`, dos triggers | La anterior | Igual |

Cambios admitidos frente a la referencia 2, y ningún otro:

- las 18 tablas nuevas, sin filas y con definición y triggers fijados por
  huella;
- `categories.archived_at`, con su línea exacta del DDL y `NULL` en todas las
  filas; el resto de `categories` se compara completo;
- diez filas nuevas en `migrations`, en orden y en un solo lote; las 54
  anteriores se comparan completas.

Por tanto, no puede aparecer ninguna retirada, incidencia, resolución,
revisión ni procedencia, ni cambiar un 10–0 antiguo (E1 y E2).

### Ejecutor de migraciones

- Contenedor PHP de un solo uso sobre la red interna, sin raíz, privilegios,
  puertos ni escritura salvo el journal. Se inspecciona antes de arrancarlo.
- El código se monta en solo lectura por rutas concretas. No se monta
  `backend/.env`, y el arranque se aborta si existe.
- Una sonda acredita el límite efectivo de 256 MB, el entorno `local`, la
  depuración desactivada, el servidor conectado y la falta de salida externa.
- El usuario `galotxas` recibe permisos solo durante la ejecución y se
  comprueba su retirada. Para migrar tiene lectura, `INSERT` únicamente en
  `migrations`, `ALTER` en `categories` y DDL en las 18 tablas nuevas.
  **Sin `UPDATE` ni `DELETE`, MariaDB impide modificar filas históricas.**
- Ctrl-C no interrumpe un DDL en curso.
- En el modo `real`, las órdenes que conceden permisos exigen terminal y frase
  de confirmación, y el backend debe estar consolidado en Git.

### Digests oficiales v1

Los digests almacenados nunca se recalculan ni se sustituyen: se reproducen y
se comparan. El de Copa incluye el cuadro y las parejas, que no se guardan, y
por eso requiere el evaluador canónico. El código actual consulta tablas que
no existen en el esquema anterior. La alternativa es usar el código exacto de
producción, `origin/main@2d18293`, extraído de Git:

| Momento | Código | Exigencia |
| --- | --- | --- |
| Antes de migrar | Producción | Cada digest y sus filas guardadas se reproducen. |
| Después | Producción | Igual resultado y los mismos rankings. |
| Después | Actual | Igual resultado y rankings; los verificadores vigentes reconocen cada raíz como v1. |

La sonda `backend/scripts/acceptance-probe.php` solo tiene permiso `SELECT` y
omite la comprobación «ya oficial» del evaluador, sin cambiar su algoritmo.

### Recuperación ante fallos

`migrate:rollback` no es una vía de recuperación: las diez migraciones lo
rechazan y el DDL de MariaDB no es transaccional. La herramienta no revierte,
reintenta ni elimina nada.

| Situación | Estado | Procedimiento |
| --- | --- | --- |
| Fallo del preflight | `verified`, sin cambios | Resolver la causa y repetir. |
| Fallo durante una migración o DDL parcial | `migrating`; no admite reintento | Conservar entorno, journal y log. Diagnosticar. Reconstruir con autorización. |
| Cierre de la terminal o del equipo | `migrating` | Comprobar si sigue vivo `galotxas-g05c-migrate-1` y esperar a que termine. Tratar después como el caso anterior. |
| Migración completa con discrepancias | `migrated` | No usar la base. Diagnosticar con `migrate-compare` y reconstruir con autorización. |

Reconstruir es `destroy`, `prepare`, `restore` y `migrate`, cada orden con su
confirmación. `destroy` conserva los directorios `migration-*` del proyecto
real con journal y logs, pero borra la clave de las referencias: solo debe
ejecutarse cuando el diagnóstico haya terminado.

**No hace falta otro checkpoint.** El original verificado, la importación y la
neutralización son repetibles y tardan segundos. Una copia intermedia
duplicaría datos reales sin aportar recuperación. Esto vale solo aquí:
producción exige su propio backup previo
([runbook](27-production-readiness-and-deployment-runbook.md)).

### Ensayo sintético

`backend/docker/test-acceptance-db.py` prueba el conjunto con proyectos
`galotxas-g05c-synthetic*` y bases de origen `galotxas-g05c-fixture*`,
construidas con las migraciones de producción. Admite nueve partes
independientes: `base`, `rechazos`, `fallo`, `migracion`, `discrepancias`,
`habilitacion`, `aplicacion`, `parada` y `escenario`.
No usa datos reales y elimina sus recursos al terminar.
Resultados de [G0.5c.2b](05-testing.md#g05c2b--preparación-y-ensayo-sintético-del-entorno-aislado),
[G0.5c.3a](05-testing.md#g05c3a--preparación-y-ensayo-sintético-de-las-migraciones),
[G0.5c.4a](05-testing.md#g05c4a--habilitación-de-la-aplicación-y-ensayo-sintético)
y [G0.5c.4c](05-testing.md#g05c4c--aceptación-funcional-v2).

### Aplicación de G0.5c.4

```text
navegador ─ 127.0.0.1:8091 / :5184 ─ relé (app-open) ─ sockets Unix privados
                                                          │
                      red interna sin salida:   web (Nginx) ─ app (Laravel) ─ db
```

**Sin segunda red.** Docker Desktop no publica puertos de una red interna. Una
segunda red de publicación, aun sin NAT, daba al contenedor acceso a Internet y a
la MariaDB de desarrollo. Nginx escucha por eso en dos sockets de
`~/.cache/galotxas-g05c/app/run` y `app-open` los une con `127.0.0.1`.
Cerrar esa terminal cierra el acceso.

**Dos orígenes, como en producción.** API y panel usan
`http://127.0.0.1:8091`; React, `http://127.0.0.1:5184`. La sesión SPA exige
`Origin`, que el navegador no envía en los `GET` del mismo origen.

**Contenedores.** Usuario sin privilegios, raíz y código en solo lectura, sin
puertos, reinicio ni logs de Docker. Solo escriben en
`~/.cache/galotxas-g05c/app` (logs, media vacía y sockets), con permisos `0700`
y excluido del backup. PHP-FPM es lo único que se arranca: no hay
migraciones, seeders ni colas.

**Frontend.** `app-start` lo compila en un contenedor sin red y sin montar los
`.env` locales. Rechaza el resultado si cita un destino no revisado.

**Habilitación.** `app-start` se detiene ante la primera condición incumplida:

1. Fase `migration_verified`, o `acceptance` si ya se había habilitado.
2. Exclusión del backup y, en el modo `real`, frase de confirmación en una
   terminal y `backend/` y `frontend/` consolidados en Git.
3. Identidad de proyecto, servidor, contenedor, red y volumen, y aislamiento.
4. Primera vez: esquema y datos iguales a la referencia 3. Después: esquema y
   `migrations` iguales, porque las pruebas ya habrán cambiado los datos. En
   ambos casos, triggers de inmutabilidad conformes.
5. Permisos, arranque e inspección de los contenedores y sondas de red desde
   ambos. Si algo falla, retira contenedores y permisos.

Si la base está detenida, por ejemplo tras apagar el equipo, la arranca antes
de acreditarla.

**Permisos.** `SELECT` en la base e `INSERT`, `UPDATE` y `DELETE` en cada tabla
salvo `migrations`. Sin DDL. En las tablas nuevas con triggers añade `TRIGGER`:
MariaDB lo exige a su definidor, que es esta cuenta, y sin él rechaza toda
escritura. Con él, la cuenta podría eliminar un trigger; `app-start` y
`app-compare` cotejan su definición por huella y lo detectan.

**Navegador.** Nginx envía una política que impide cargar o enviar nada fuera
de los dos orígenes. No cubre los enlaces externos que se pulsan, como los de
redes sociales. Para bloquearlos se usa un perfil propio con un proxy
inexistente, sin tocar el navegador habitual ni el sistema. En PowerShell:

```powershell
& "C:\Program Files\Google\Chrome\Application\chrome.exe" --user-data-dir="$env:TEMP\galotxas-g05c" --no-first-run --disable-sync --disable-extensions --proxy-server="http://127.0.0.1:9" --host-resolver-rules="MAP * ~NOTFOUND, EXCLUDE 127.0.0.1" http://127.0.0.1:5184 http://127.0.0.1:8091/admin
```

No iniciar sesión en Google ni guardar contraseñas. Al terminar, cerrar esa
ventana y borrar `%TEMP%\galotxas-g05c`, porque su caché puede contener datos.

**Uso** (Roberto, desde la raíz del repositorio):

```bash
python3 -I -B backend/scripts/acceptance-db.py real app-start
python3 -I -B backend/scripts/acceptance-db.py real app-admin   # una sola vez
python3 -I -B backend/scripts/acceptance-db.py real app-open    # Ctrl-C para cerrar
python3 -I -B backend/scripts/acceptance-db.py real app-compare
python3 -I -B backend/scripts/acceptance-db.py real app-stop
```

`app-admin` reutiliza `admin:create` con la cuenta fija
`administrador@g05c.example.test`, de dominio reservado. Pide la contraseña sin
mostrarla. No reactiva ni modifica cuentas de producción.

**Privacidad.** La salida de las órdenes es agregada y puede compartirse. El
contenido de `app/logs`, las páginas y las capturas, no.

**Aceptación v2.** `app-scenario`, `app-http` y `app-evidence` se usan con la
aplicación arrancada y según la [guía](05-testing.md#guía-de-ejecución). El
guion PHP entra por la entrada estándar del contenedor y no se instala en él.
`app/scenario.json` guarda solo identificadores y huellas sintéticos. El guion
rechaza producción; su [uso en staging](27-production-readiness-and-deployment-runbook.md#datos-sintéticos-de-staging)
se rige por el runbook.

### Estado

Desde el 2026-12-23 el proyecto `galotxas-g05c` contiene la copia real
neutralizada, con las diez migraciones aplicadas y en fase `acceptance`: la
aplicación se habilitó con `app-start` en
[G0.5c.4b](05-testing.md#g05c4b--aplicación-real-aislada-y-convivencia-con-el-histórico).
`grant` solo admite la fase `verified` y no se usa. Contiene el escenario
sintético v2 de [G0.5c.4c](05-testing.md#ejecución-manual-real).

**G0.5c cerrado el 2026-12-24.** El entorno, su volumen y las tres referencias se
conservan con la aplicación detenida, sin ejecutar `destroy`, hasta decidir su
destino y el de la copia original. Con el cierre termina también la
[excepción a la anonimización](07-decisions.md#g05c--excepción-puntual-a-la-anonimización):
volver a usar la copia exige una decisión nueva.

**G0.5e y G0.5f no cambian este entorno.** Los dumps de staging y de producción se
restauraron en otras instancias aisladas; la de producción era desechable. El destino de `galotxas-g05c`, de la copia original y de las
copias temporales, y la restauración del entorno habitual, siguen
[pendientes](06-roadmap.md#pendientes-tras-g05f). No se elimina nada automáticamente.

Registros de la [restauración](05-testing.md#g05c2--restauración-real-y-validación-del-estado-inicial)
y de la [migración](05-testing.md#g05c3--migración-real-en-el-entorno-aislado).

## Custodia histórica del perfil B2 del host

El perfil pretendía ejecutar un caso focal de Copa sin tocar desarrollo:
admisión de recursos, aislamiento del contenedor, salida privada, ejecución y
retirada por propiedad. La preparación P1/P2 corrigió estáticamente el manejo
de interrupciones, los estados de aplicación y retirada y la conservación del
diagnóstico ante fallos secundarios. Los dictámenes estáticos tuvieron ese
alcance. Se retiró el perfil tras comprobar el coste de reproducir estados
históricos del host y las limitaciones de WSL, incluidas diferencias de
`binfmt_misc`. El caso deportivo se puede validar con un entorno actual seguro.

| Episodio histórico | Resultado acreditado y límite |
| --- | --- |
| S1-R | Recuento comunicado de 38 de 41 métodos sintéticos satisfactorios, con tres fallos del fixture Bash/PATH. Los originales de esa ejecución ya faltaban al consolidar. |
| S1-R2 | **NO-GO / NOT_RUN**, cero métodos ejecutados. |
| Generación del filtro BPF | **PASS de generación**. La carga y la cualificación del filtro quedaron sin acreditar en ese episodio. |
| Readiness manual R1–R5 | Sondas interiores **PASS**. Resultado exterior **NO-GO** por colisión del archivo de resultados. La corrección FIX1 quedó preparada y **NOT_RUN**. |
| CONTEXT-FIX2, primer intento | **NO-GO** de admisión por un directorio histórico vacío. Constructor sin invocar. |
| CONTEXT-FIX2, segundo intento | **PREPARED STATIC**, comprobación P1 **PASS**, RUN y OS **NO-GO** (exit 80 por diferencia de `binfmt_misc`). Operador y R1–R5 **NOT_RUN** en ese intento. |
| Sonda PROC-P0 | **NO-GO**, exit 2. Diagnóstico de atribución de procesos, sin validación del stack funcional. |
| Gate compartido, histórico distinto | Sintéticos en namespace privado **80/80 PASS**. Host: **73 PASS, 5 errores, 2 fallos**, exit 1. Smoke real `exclusion/docker`: **PASS limitado**. Recuperación, señales e interrupciones y el runner con Laravel/MariaDB/PHPUnit quedaron sin cualificar por ese smoke. |

**READINESS NO-GO / S1-R2 NOT_RUN / Copa B2 NOT_VALIDATED / E6 global
NOT_VALIDATED.** La separación por worktrees y la cualificación de un arnés
sintético tienen alcances propios. La validación funcional requiere acreditar
el destino real y ejecutar el caso en Laravel, MariaDB y PHPUnit. La
reproducción forense de estados WSL, los selectores del host y los IDs de
intentos consumidos quedan fuera del plan.

Se cotejaron los SHA-256 del archivo comprimido y su índice y los 1.050
archivos del paquete con los originales disponibles. Permanecen en su lugar
porque el sandbox montó el directorio auxiliar en solo lectura. Tras retirar
los originales, los resultados históricos quedarán respaldados en el proyecto
por este resumen y los registros documentales. Su revisión retrospectiva
perderá el acceso a los logs, manifests y trazas retirados. La validación
funcional futura usa evidencia de su propia ejecución.
