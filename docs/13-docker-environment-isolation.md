# Aislamiento de entornos Docker

## 1. Propósito

Este documento define la separación obligatoria entre desarrollo, tests backend y E2E. Su objetivo es impedir que una ejecución o limpieza de pruebas alcance contenedores, redes, volúmenes o datos de otro entorno.

La identidad de un entorno no depende de `APP_ENV` por sí sola. Queda determinada conjuntamente por el proyecto Compose, el archivo Compose, la red, el almacenamiento y la base.

**Antecedente de D07–D10/B2 — Copa (2026-12-06).** Implementación estática
realizada; auditoría independiente **GO WITH CONDITIONS**, sin defectos de código
bloqueantes conocidos, pendiente de checkpoint local. **NOT VALIDATED / LOCAL
ONLY / NOT DEPLOYABLE**; pruebas operacionales **NOT_RUN**. Contrato y revisión:
[doc39 §32](39-competitive-history-deletion-guards.md#32-e6-d07d10-b2--integración-copa-estática--not-validated), especialmente §32.6. D07–D10/B3–B5 y los demás bloques posteriores
conservan sus estados y no quedan autorizados. Esta precisión no renumera otros B2.

A0-R/HIGH-1 y W2/P-2 mantienen sus restricciones. El PASS operacional limitado
de `exclusion/docker` no cualifica el runner ni autoriza ejecutar PHPUnit o
MariaDB. Las regresiones W2 tampoco se ejecutan indirectamente mediante suites
generales. La implementación estática de Copa no levanta ninguna de estas restricciones.

## 2. Entornos

El protocolo ordinario sigue vigente. El perfil B2 del host ha sido retirado.
Su diagnóstico, implementación y correcciones se conservan como antecedentes
en §§27–29. La validación funcional de B2 requiere cualificar su aislamiento.

| Entorno | Proyecto Compose | Archivo | Contenedores generados | Red | Almacenamiento de base | Base | Limpieza |
| --- | --- | --- | --- | --- | --- | --- | --- |
| Desarrollo | `galotxas` | `backend/docker/docker-compose.yml` | `galotxas-app-1`, `galotxas-web-1`, `galotxas-db-1` | `galotxas_galotxas_net` | volumen lógico `galotxas_db_data`, físico `galotxas_galotxas_db_data` | `galotxas` | exclusivamente manual, con proyecto y archivo explícitos; nunca desde runners de test |
| Tests backend | `galotxas-test` | `backend/docker/docker-compose.test.yml` | `galotxas-test-test-db-1` y runner efímero prefijado | `galotxas-test_test` | `tmpfs`, sin volumen Docker | `galotxas_testing` | automática mediante `safe-compose-down.sh` |
| E2E | `galotxas-e2e` | `backend/docker/docker-compose.e2e.yml` | `galotxas-e2e-app-1`, `galotxas-e2e-web-1`, `galotxas-e2e-db-1` y runner efímero prefijado | `galotxas-e2e_e2e` | `tmpfs`, sin volumen Docker | `galotxas_e2e` | automática mediante `safe-compose-down.sh` |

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

El runner valida el entorno, limpia sólo residuos previos de su propio proyecto, ejecuta PHPUnit y desmonta sus recursos incluso si la suite falla.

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
independiente en app.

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

`safe-compose-down.sh` exige entorno, proyecto y archivo como tres argumentos obligatorios, vuelve a ejecutar la guarda y sólo entonces llama a `down --volumes --remove-orphans`.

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
2. Validar configuración y recursos.
3. Limpiar residuos del mismo proyecto.
4. Iniciar `test-db` sobre `tmpfs`.
5. Ejecutar `php artisan test` con los argumentos recibidos.
6. Validar de nuevo y desmontar sólo `galotxas-test`.

## 15. Limpieza segura

Los runners no invocan `docker compose down` directamente. La única ruta automática es:

```bash
backend/docker/safe-compose-down.sh e2e galotxas-e2e backend/docker/docker-compose.e2e.yml
backend/docker/safe-compose-down.sh test galotxas-test backend/docker/docker-compose.test.yml
```

El helper resuelve la ruta real antes de actuar. Un archivo alternativo, un proyecto modificado o una guarda fallida impiden el `down`.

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

## Custodia histórica del perfil B2 del host

CONTEXT-FIX2, readiness R1–R5 y S1-R2 son infraestructura histórica abandonada.
**READINESS NO-GO / S1-R2 NOT_RUN / B2 NOT_VALIDATED / E6 NOT_VALIDATED.**
El [índice histórico](/home/robert/galotxas-e6-audit/historico/B2-TEST-aislamiento-WSL-indice.md)
identifica el archivo consolidado, sus evidencias y los identificadores
consumidos. Estos identificadores, las autorizaciones y los procedimientos
archivados quedan cerrados. Los resultados estáticos y los resultados
interiores de las sondas conservan exclusivamente su alcance original.
SAN-3C verificó el archivo y conservó los seis originales al comprobar que
WSLg expone los mismos objetos por un montaje alternativo. Su retirada
queda pendiente de resolver esa condición.

Los §§27–29 documentan el perfil B2 retirado y sus comandos históricos. El
par Compose de pruebas y el preflight del contenedor se conservan como piezas
para evaluar. La estrategia operacional sigue pendiente. La VM queda
aplazada como alternativa si el entorno local no acredita el aislamiento
necesario. Se mantienen HIGH-1 y W2/P-2 o equivalente.

## 27. B2-TEST-P1 — Diagnóstico estático previo bloqueado

**Actualización del encargo:** el usuario autoriza continuar P1 y ampliar
exclusivamente guard y cleanup para el par Compose B2 fijo, sin alterar el
recorrido ordinario ni el gate. El diagnóstico siguiente se conserva como
antecedente; el contrato de continuación y su resultado figuran en §28.

**2026-12-06. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** Se detiene la
integración antes de modificar el runner, conforme a la condición de parada
del encargo. No existe todavía perfil B2 ejecutable ni cualificación de
preflight. Este diagnóstico no modifica los contratos de §24–§26.

### Baseline y resolución de rutas

Baseline verificado: rama `feature/withdrawals-e6-cup-b2`, HEAD
`fbd1dd4f52f89eda063a222b24b1e76581949cf2`, árbol e índice inicialmente
limpios. El trabajo se limita al worktree B2; no se modifican ni reutilizan
archivos del worktree de `setup-ia`.

| Componente | Resolución efectiva por inspección estática |
| --- | --- |
| Runner | Deriva `SCRIPT_DIR` de `BASH_SOURCE`, después `PROJECT_ROOT` mediante `../..`; Compose, guard y cleanup se toman de ese worktree. |
| Gate | `Path(__file__).resolve().parents[2]` selecciona el repositorio físico de su propio archivo; `enter runner` hace exec del runner de ese repositorio. No usa Git common dir para elegir código. |
| Control compartido | `effective_home()` exige HOME igual al home de passwd del UID efectivo. `stack.lock`, `state.json` y `state.json.next` residen juntos en `$HOME/.local/state/galotxas-test-stack-control/`, fuera de los worktrees. No hay `.next` independiente por checkout. |
| Sesión | FD heredado con OFD comprobada, `GALOTXAS_TEST_STACK_SESSION`, generación del propietario y estado activo. Una variable sola no acredita sesión. |
| Guard | Deriva su directorio desde su archivo y exige `realpath -e` exactamente igual a `docker-compose.test.yml` para modo `test`. |
| Cleanup | Verifica el gate `test`, llama al guard y ejecuta Compose con un único `--file`, el tercer argumento. No propaga una lista de archivos. |

En el worktree examinado, `.git` es un archivo de enlace administrativo de
Git, no el directorio de trabajo. `git rev-parse --git-common-dir` identifica
el directorio Git del repositorio principal y `--git-dir` su entrada
`worktrees/galotxas-b2`. El backend físico pertenece al worktree B2. Esas
tres ubicaciones tienen funciones distintas; el common dir no debe usarse
como raíz del backend, de evidencias o de un gate nuevo.

Dos worktrees del mismo UID, con el mismo home de passwd y el gate vigente,
comparten el control existente, aunque sus archivos de código sean distintos.
No se necesita ni se permite otro lock por worktree. Ambos pueden dirigirse
al namespace `galotxas-test` del mismo daemon: la exclusión es cooperativa,
no una propiedad de Git. No se ha comprobado el código ni la actividad del
otro worktree. Otros UID, clientes manuales, Windows, otras WSL o checkouts
sin control compatible siguen requiriendo exclusión externa acreditada.

### Bloqueo del contexto Compose

El perfil solicitado necesita un override B2 y la misma selección Compose
en ejecución, validación y cleanup. La interfaz actual no puede expresarlo:

1. `compose-isolation-guard.sh verify test` acepta exclusivamente el archivo
   canónico ordinario y resuelve solo ese archivo. Un archivo B2, una copia
   resuelta o una lista de archivos no satisfacen esa comprobación.
2. `safe-compose-down.sh` recibe un archivo y llama tanto al guard como a
   `docker compose down` con ese único archivo. Argumentos adicionales no
   construyen un contexto de múltiples archivos.
3. El runner ordinario realiza además cleanup inicial y final mediante ese
   helper. No acredita namespace inicial vacío, nonce B2 ni identidad exacta
   de los recursos de la sesión antes de la retirada.

Ejecutar con base+override y validar/limpiar solo con la base incumpliría el
contrato B2. Añadir un `down` directo al runner eludiría §15. Usar variables
ambientales para introducir el override no sustituye una selección explícita
y común. Cambiar el archivo base, crear un gate paralelo o modificar el núcleo
del gate tampoco es una solución autorizada.

El gate compartido resulta compatible **por diseño de rutas** para un mismo
UID/home; no queda cualificado operacionalmente. El bloqueo concreto es la
interfaz cerrada guard/cleanup. Resolverlo requiere autorización específica
para ampliar ambos scripts con un contrato B2 cerrado, que preserve la ruta
ordinaria, seleccione archivos fijos y compruebe sesión/identidades antes de
limpiar. No se ha implementado esa ampliación ni se afirma que esa propuesta
esté auditada. Hasta resolverla, se detiene la integración del perfil completo.

### Dependencias y fuentes pendientes

El UID/GID efectivo del host es 1000:1000; no se ha verificado el del
contenedor. `backend/vendor` está ausente. No hay dependencias instaladas que
puedan cotejarse con `composer.lock`, ni autoload disponible en este worktree.
No se instala Composer ni se copia vendor. El Dockerfile no instala esas
dependencias: construir su imagen por sí solo no subsanaría la ausencia de
vendor del backend montado.

`bootstrap/cache` solo contiene su `.gitignore` versionado y no existe
`storage/logs` en el worktree inspeccionado. No se crean directorios, cachés,
logs ni artefactos de coordinación. El futuro preflight deberá rechazar vendor
ausente, symlinks no autorizados y discrepancias con el lock; comprobar PHP,
extensiones y dependencias de desarrollo dentro del runtime autorizado, sin
instalación o reparación implícitas.

No se han localizado B2-TEST-P0 ni la auditoría específica de Claude sobre
ese perfil en la documentación del worktree. Las referencias de doc39 §32
corresponden al diseño/código deportivo B2 y no sustituyen esas fuentes. Se
solicita su ubicación antes de atribuir conformidad al diseño del perfil.

### Alcance de la entrega y siguientes condiciones

Solo se actualizan este documento, doc05, CURRENT_STATE y la referencia de
doc39 §32. No se crean override, preflights ni tests sintéticos; tampoco se
añaden modos ejecutables al runner. La primera prueba candidata continúa
siendo exclusivamente
`CupProtectedMutationTest::test_pure_cup_builder_deletes_have_exact_physical_counts`,
ya existente, sin modificarla. La cualificación sin PHPUnit y su ejecución
focal deberán ser dos modos cerrados distintos cuando se resuelva el bloqueo.

Estado: preflights, sintéticos del perfil y método candidato **NOT_RUN**;
los sintéticos del perfil todavía **NO PREPARADOS**. No se implementan ni se
acreditan aquí montaje read-only, logs privados escribibles, red internal,
MariaDB aislada, identidad por nonce, mountinfo, cachés aisladas, equivalencia
de dependencias, destino PDO previo a migraciones o cierre seguro de B2.
Estas garantías siguen siendo requisitos, no resultados del diagnóstico.

Verificación estática del diagnóstico: `git diff --check`, allowlist exacta
de cuatro documentos, UTF-8/LF y ausencia de espacios finales en PASS. Índice
vacío y ningún archivo nuevo. Runner y los tres controles coinciden byte a
byte con HEAD; hashes de los controles antes/después:

| Archivo en `backend/docker/` | SHA-256 sin cambios |
| --- | --- |
| `test-stack-gate.py` | `f1e722cd605a14138f14d8aa4b99ef759b64cdaeadf6d1364a4af7e11dcab2c2` |
| `compose-isolation-guard.sh` | `e14f042ae0fa33ef7158a3c38c17ba2e1d6f2e9d4f1c91b3120904b81d4e8ae0` |
| `safe-compose-down.sh` | `bbac66c7ddf2257b2269facc136f26c70e121eb217bf62f936b1e2f50e1a61f3` |

No se ejecutan Docker, Compose, PHPUnit, migraciones, gate, cleanup ni
reconcile. No se abre ni altera el control operacional. Ante interrupción o
estado incierto siguen prohibidos reintentos, borrado de control y cleanup
de recursos no identificados; las evidencias originales se conservan.

**GO para revisión independiente del diagnóstico documental; NO-GO para
considerar implementado B2-TEST-P1 o ejecutar cualquier modo del perfil.**
La diferencia respecto al encargo es explícita: parada en la precondición de
integración, sin implementar la arquitectura del perfil ni afirmar conformidad
con una auditoría no localizada. A0-R/HIGH-1, W2/P-2 y B3–B5 conservan sus
restricciones.

## 28. B2-TEST-P1 — Perfil cerrado implementado estáticamente

**Registro P1 anterior a la auditoría.** P1-FIX (§29) sustituye las reglas de
admisión, resultado/cleanup, señales/plazos y aislamiento de los sintéticos
descritas aquí. Se conservan el registro inicial y sus hashes históricos.

**2026-12-06. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** El usuario
amplía expresamente la allowlist a `compose-isolation-guard.sh` y
`safe-compose-down.sh` para soportar B2 con el par base+override fijo. Se
conserva §27 como diagnóstico anterior; queda superada su parada de integración,
no las restricciones operacionales. No se ejecuta ningún modo ni los sintéticos.

### Fuentes, baseline y límites

La continuación parte de la misma rama y HEAD de §27, con exactamente los
cuatro documentos de aquel diagnóstico modificados y el índice vacío. No se
asume un árbol limpio ni se descartan sus cambios. Los informes recuperados
se leyeron íntegros. Se conservan bajo `B2-TEST-P0/` dentro del
[archivo histórico de este documento](#custodia-histórica-del-perfil-b2-del-host).

| Informe | SHA-256 calculado y cotejado antes/después de su uso |
| --- | --- |
| `galotxas_B2-TEST-P0_analisis_codex_20261206.md` | `29ca5f5fe862f325d6d4d52dcfc59fe718025ddacc946933d95ed72a28ae0641` |
| `galotxas_B2-TEST-P0-REVIEW_auditoria_claude_20261206.md` | `66de6850dd6fd8f3c25e551c7ae04fd6426ecc2643f60add674227e12607e1dd` |

No se proporcionó una huella independiente con la recuperación: el cotejo
acredita estabilidad de los bytes leídos, no autenticidad externa adicional.
Las rutas al checkout principal escritas en los informes son referencias
históricas; se examinan e implementan las fuentes del worktree B2. El estado
`setup-ia` de la revisión no se traslada a este worktree.

El gate mantiene el SHA de §27 y su implementación original. Su control por
UID/home y su selección del worktree físico no cambian. Tampoco se modifican
Dockerfile, Compose base, PHPUnit XML/bootstrap, configuración productiva,
servicios deportivos, modelos, migraciones, frontend ni knowledge. Se revisó
el impacto entre capas: este perfil no cambia dominio, API o contenido.

### Contrato cerrado y contexto único

Los selectores históricos del runner eran `--b2-first-case --preflight-only`
y `--b2-first-case`. El runner actual los rechaza con exit 64. En el diseño
original, el primero correspondía al preflight sin PHPUnit y el segundo fijaba el
archivo `tests/Feature/CupProtectedMutationTest.php` y exclusivamente
`test_pure_cup_builder_deletes_have_exact_physical_counts`, con filtro de clase
y método anclado, `--do-not-cache-result` y JUnit privado. No se aceptan más
argumentos, filtros, archivos, suites, paralelismo o variantes B2. El resultado
JUnit debe contener exactamente ese caso, sin fallos, errores u omitidos.

La rama B2 rechaza antes del inventario de admisión cualquier variable
`DOCKER_*`, `COMPOSE_*`, `BUILDKIT_*`, `GALOTXAS_B2_*` ambiental, así como
`BACKEND_TEST_COMPOSE_PROJECT_NAME` y `LARAVEL_STORAGE_PATH`, incluso vacías.
No hay fallback. El `admission` local no llama al gate ni Docker. Después se
entra por el gate original y se verifica su capacidad runner; no se crea
otro gate, lock ni máquina de estados. Las subherramientas solo reutilizan la
OFD verificada de esa sesión runner y el nonce es su identificador real.

`b2-test-host-preflight.py` concentra la selección Compose para crear,
resolver y volver a verificar antes del cleanup: proyecto `galotxas-test`,
`--project-directory` canónico del directorio docker de B2, `--env-file /dev/null`
y exactamente `docker-compose.test.yml` seguido de `docker-compose.test-b2.yml`.
Rechaza otras rutas, symlinks, proyectos u overrides adicionales. Guarda la
configuración JSON efectiva y su SHA-256; cada fase vuelve a resolverla,
comprueba su esquema cerrado y exige el mismo SHA. No basta el YAML declarado.
Selecciona explícitamente el contexto Docker observado, exige endpoint Unix
local y Engine Linux identificado, comprueba el contexto activo y contrasta
contexto/endpoint/daemon entre fases. Una ambigüedad o cambio bloquea.

La ampliación del guard es necesaria porque la rama ordinaria solo acepta
un archivo canónico. La del helper es necesaria porque su interfaz ordinaria
solo propaga un archivo. Ambas añaden una rama B2 temprana de argumentos
exactos: el resto de sus cuerpos ordinarios permanece byte a byte igual al
baseline. El guard B2 verifica capacidad, configuración efectiva y censo;
el helper B2 exige capacidad existente, lo llama y pasa por CLEANING original.
No admite una sesión helper B2 nueva ni una recuperación directa.

### Aislamiento y secuencia implementados

El override exige dos binds: backend completo read-only y logs read-write,
con `create_host_path: false` en ambos. Fija CLI `1000:1000`, rootfs read-only,
scratch `/tmp` tmpfs privado para las cinco cachés Laravel, vistas y Composer;
red única `internal: true`, sin puertos, redes externas ni volúmenes
persistentes. MariaDB conserva exclusivamente tmpfs `/var/lib/mysql`.
Entorno Laravel/DB/logging/storage/cache/cola/sesión/mail explícito en Compose;
`DB_URL` y `DB_SOCKET` vacíos. `.env` y `.env.testing` reales se rechazan.

Antes de crear recursos, el host exige rama B2, raíz física coherente, árbol
e índice limpios para la futura ejecución, vendor presente sin symlinks y
`installed.json` exactamente equivalente a los paquetes de producción y
desarrollo del lock, incluidos versiones y referencias. El worktree actual
sigue **sin vendor**: no se instala Composer ni se copian dependencias. El
requisito de limpieza es operacional posterior al checkpoint del usuario;
no se finge que el diff actual lo satisface.

El padre `$HOME/.local/state/galotxas-b2-runs` debe estar provisionado y
autorizado previamente: directorio local Linux propio 0700, fuera del repo,
sin symlinks ni ancestros escribibles por terceros. El perfil no repara ni
crea ese padre. Crea una raíz nueva por sesión y su subdirectorio `logs` con
0700, archivos nuevos con 0600 y umask 077; no reutiliza ni borra ejecuciones.

El recorrido futuro prepara:

1. Namespace inicial totalmente vacío, incluidos contenedores detenidos,
   redes y volúmenes; ausencia de recursos cualificados/desconocidos. Guarda
   además censo global de IDs de contenedores/redes y nombres de volúmenes,
   hashes de fuentes y de archivos compartidos, y estado Git con ignorados.
   No se hace cleanup inicial.
2. `compose create` sin build ni pull, ambos contenedores aún detenidos.
   Censa exactamente dos contenedores y una red, sin volúmenes; comprueba
   IDs nuevos, nombres, servicio, nonce, par Compose etiquetado, working dir,
   imágenes, mounts, usuario, puertos y topología. Persiste el recibo admitido.
3. Arranca solo MariaDB mediante el mismo Compose, sin recrear ni construir;
   exige salud, tmpfs real, red interna e identidad conservadas. Escribe el
   permiso privado con sesión, modo, hostname/IP de DB y paquetes esperados.
4. Inicia por ID el contenedor app ya inspeccionado, conservando stdout/stderr
   en archivos privados. Antes de PHP, el shell comprueba UID/GID y mountinfo:
   código RO, logs RW en otro mount, scratch tmpfs y ausencia de mounts hijos
   inesperados. PHP sin vendor verifica permisos, nonce, entorno, ausencia de
   cachés ajenas, EROFS en código y canario privado. Resuelve solo test-db y
   su PDO comprueba hostname/IP, MariaDB 11.4, base/usuario exactos y cero tablas.
5. Composer ya incluido en la imagen valida composer.json/lock y requisitos
   de plataforma, sin instalar, plugins o scripts. Contrasta también
   InstalledVersions. Solo entonces arranca Laravel, comprueba configuración
   efectiva, rutas de caché/logging y su PDO de escritura antes de cualquier
   migración. Vuelve a exigir identidad y base vacía. El modo preflight sale;
   el focal hace exec del único comando PHPUnit fijado.
6. Contrasta canario, recibo, exit del contenedor, JUnit si corresponde,
   censo/identidades, generaciones de arranque y ausencia de cambios en el
   árbol compartido. Solo tras éxito deja recibo habilitante para el helper.

### Cleanup por identidad, custodia e interrupción

La rama B2 no usa `down` por proyecto: esa selección no puede restringir
atómicamente sus objetivos al censo ante un recurso nuevo. El helper verifica
el mismo par y SHA efectivo y revalida el conjunto completo; después retira
**solo los IDs admitidos**: stop de DB con tiempo -1 (sin escalada solicitada
a SIGKILL), captura de logs finales, rm de los dos IDs de contenedor sin
volúmenes ni force y rm del ID de red. Un nuevo endpoint impide retirar la
red. No hay orphan removal, borrados por nombre, patrones ni prune. Los
auxiliares usan el `bounded_run` original del gate, con FD heredado, timeout
70 s y su política TERM/pidfd/supervivientes. Un stop pendiente puede seguir
en el daemon tras expirar el cliente: no se afirma cierre ni se reintenta.

Un recibo `cleanup-attempt.json` creado de forma exclusiva y persistente
precede a la tentativa. Segundo intento rechazado, aunque el primero falle.
Se enmascaran INT/TERM/HUP durante cleanup. Cualquier fallo o interrupción
del cuerpo omite cleanup y comunica cleanup no cero a `finish` original:
INCOMPLETE/ERROR/ORPHANED siguen bloqueando nuevas admisiones hasta resolución
autorizada. Nunca se llama reconcile ni se borra control, evidencia o recursos
inciertos automáticamente. Tampoco se limpia automáticamente tras PHPUnit
fallido, aunque pudiera atribuirse el fallo; se elige conservar el estado.

La evidencia nueva queda privada y fuera del repo: configuración resuelta,
manifiesto, fuentes, censos/identidades de imágenes y recursos, consultas,
stdout/stderr separados, logs de contenedores y Laravel, canario y JUnit.
Tras retirada, exige namespace vacío, censo ajeno e invariantes compartidas
idénticos; sella los archivos existentes con tamaño/SHA-256 en `seals.json`.
El propio sello y el recibo posterior `cleanup-ok.json` quedan fuera de ese
manifiesto para evitar circularidad; el cierre del gate se informa aparte.
Ante fallo previo quedan originales parciales, sin afirmar sello completo.
No se publican logs crudos, SQL, entornos, argv ni credenciales en consola.

### Desviaciones, validación y condiciones pendientes

Desviaciones explícitas respecto a Claude: ampliación de guard/helper
autorizada para verificar la misma configuración; create+inspect+start por ID
en lugar de `run --rm`, para verificar antes de PHP y conservar identidad;
retirada por IDs en lugar de `down`; scratch y rootfs RO explícitos; rechazo
de dotenv; imágenes locales preexistentes requeridas, sin build/pull durante
el perfil; y bloqueo conservador ante cualquier fallo. No se cambia logging
productivo, no se implementa un sistema genérico ni se amplía a HTTP/carreras.

Los tests sintéticos preparados en `test-b2-test-preflights.py` cubren
configuración/entorno, par fijo, paquetes, archivos privados, doble de Docker
con censo correcto y recursos sustituidos/ajenos, cleanup por IDs y rechazo
de reintento, configuración distinta, mountinfo real mediante fixtures del
programa awk, selección JUnit y argumentos extra, además de comparación del
cuerpo ordinario y gate contra el baseline. **TODOS NOT_RUN.** No se atribuye
cobertura ejecutada al PHP embebido, Composer, PDO ni transiciones del gate.

Comprobaciones autorizadas de P1: sintaxis Bash/Python sin ejecutar los
programas, inspección estática de YAML y flujos, diff/allowlist/UTF-8/LF,
comparación del código ordinario y hashes. No se hace lint PHP ni validación
Compose real en este encargo. El gate queda byte a byte intacto; los hashes
anteriores de guard/helper en §27 son históricos, ya no los de esta versión.

Pendientes: auditoría independiente del diff; ejecución sintética autorizada;
provisión de dependencias propias y del padre privado; imágenes locales y
versión Compose que soporte `!reset`/`!override`; formatos efectivos de config
e inspect, paths de Docker Desktop, EROFS, UID/permisos, canario, mounts,
destino/privilegios PDO, JUnit, captura, herencia real de la OFD y cierre normal.
Fallo de formato o identidad produce NO-GO, sin normalización permisiva.
La quiescencia externa sigue siendo precondición: este control cooperativo
no excluye otros UID, Windows/WSL, clientes manuales ni actores del mismo UID.
El censo ajeno es puntual y sus volúmenes solo se comparan por nombre: no
acredita integridad de sus datos ni identidad inmutable. HIGH-1 sigue abierto
operacionalmente; no hay cualificación de interrupción o recuperación.

Resultado estático P1: `bash -n` de los cuatro shell afectados/nuevos,
`ast.parse` de ambos Python sin importarlos ni generar bytecode y parseo
sintáctico YAML de base/override en **PASS**. No es resolución Compose. Los
15 métodos sintéticos definidos siguen **NOT_RUN**. `git diff --check`,
allowlist exacta (siete archivos modificados y cuatro nuevos), UTF-8/LF e
índice vacío comprobados. Los cuerpos ordinarios de runner/guard/helper se
cotejan byte a byte contra HEAD. Gate, Compose base, Dockerfile, phpunit.xml,
tests/bootstrap.php y composer.json/lock permanecen iguales a HEAD. Hashes
finales de los controles ampliados, sin atribuirles cualificación operacional:

| Archivo en `backend/docker/` | SHA-256 P1 |
| --- | --- |
| `compose-isolation-guard.sh` | `8265eafee24c1d9bf8920f279e6c89bd88e48f06f321f866654881d7e4ae388c` |
| `safe-compose-down.sh` | `ab875c7c3d93efe4902d8ae0a1ae66194495bd9074dbabd8e1bd04af90df539e` |
| `test-stack-gate.py` intacto | `f1e722cd605a14138f14d8aa4b99ef759b64cdaeadf6d1364a4af7e11dcab2c2` |

**GO para auditoría independiente del diff estático; NO-GO operacional.**
P1 no autoriza ejecutar ninguno de los modos, Docker/Compose, PHPUnit,
migraciones, gate, cleanup o reconcile. No se han ejecutado. Sin commits,
push, merge, despliegues ni cambios en el worktree de setup-ia. W2/P-2,
A0-R/HIGH-1, D07–D10/B3–B5 y suites generales conservan sus restricciones.

## 29. B2-TEST-P1-FIX — Admisión, resultado y retirada separados

**2026-12-06. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** Corrección estática
de H1, M1–M4 y L1–L6. No se ejecutan sintéticos ni operaciones Docker, Compose,
PHPUnit, migración, gate, cleanup o reconcile. Se conservan los siete archivos
modificados y cuatro nuevos de P1; no se descarta trabajo ni se prepara el índice.
Rama y HEAD permanecen los de §27. El recorrido ordinario y el gate no cambian.
El registro FIX siguiente es histórico; las correcciones FIX2 y el cierre
documental tras FIX2-REVIEW figuran al final de esta sección, seguidos de
B2-TEST-P2, P2-FIX, P2-C y DOC-CLOSE: P2-A/P2-B/P2-C/N1/N2 CLOSED estático
según P2-C-REVIEW: GO STATIC para checkpoint local NOT VALIDATED. NO-GO operacional.

### Fuente y correspondencia

El informe íntegro B2-TEST-P1-CODE-REVIEW se conserva en el
[archivo histórico](#custodia-histórica-del-perfil-b2-del-host), con ruta interna
`B2-TEST-P1/galotxas_B2-TEST-P1-CODE-REVIEW_auditoria_claude_20261206.md` y SHA-256
facilitado por el usuario
`b63e871c6a364feb24c984cff01e42a20893029abfa60f8575cef04a20fee60b`.
Archivo localizado, hash verificado antes de usarlo, leído íntegramente y
cotejado de nuevo sin cambios. Dictamen del original: GO WITH CONDITIONS para
checkpoint local NOT VALIDATED; NO-GO operacional hasta H1/M1/M2/M4, con M3 y
L1/L2 como condiciones de cualificación. Cada incidencia se contrasta con el
código P1 y la corrección. La auditoría diferencial del FIX se registra en FIX2 abajo.

La observación de custodia de §1 del informe se conserva: los directorios de
referencia P0 y P1 tenían modo 0755 y los informes 0644. La expresión histórica
«carpeta privada» de §28 no acredita custodia conforme a §31. No se corrigen
permisos, ACL ni restos Zone.Identifier fuera de la allowlist; esta limitación
no cambia el contrato 0700/0600 de las nuevas evidencias del perfil.

| Incidencia | Corrección preparada / límite |
| --- | --- |
| H1 | `logs_mountpoint()` exige antes de `enter` que `backend/storage/logs` sea directorio real, vacío, propio, sin permisos de escritura ajenos y sin enlaces en la ruta. Se rechazan ausencia, fichero, symlink o contenido. No lo crea el contenedor. Aprovisionamiento manual descrito abajo, todavía pendiente en este worktree. |
| M1 | `LocalChecks` comprueba permisos/directorios, vendor/lock, Git, dotenv, mountpoint y entorno sin importar ni invocar el gate y sin Docker. Se repite después de adquirir para detectar deriva. El intento Docker solo puede empezar tras persistir su intención. Un rechazo local no se presenta por sí solo como cleanup fallido. |
| M2 | Recibo terminal distinto del recibo de éxito. Un exit conocido 1 o 78 puede ser retirado con el mismo guard que un 0, si app terminó y todas las invariantes siguen válidas. Se conserva el resultado original y se comunica cleanup separado a `finish`. |
| M3 | Consultas/operaciones breves: 70 s; ejecución de la aplicación: 600 s explícitos para Composer, bootstrap frío y migrate:fresh de las 57 migraciones del único caso. No es duración medida ni autorización para otros tests. Timeout/terminación dudosa bloquea. |
| M4 | Parser sobre copia controlada, host/gate stubs, HOME/PATH aislados y Docker stub. Nunca se ejecuta el runner del worktree. El guard real se ejercita en proceso con Docker doble; se comprueban rechazo previo a mutación, orden y IDs exactos. Todo NOT_RUN. |
| L1 | `compose create --no-recreate`, además del up ya cerrado sin recreación; el censo sigue rechazando cualquier identidad inesperada. |
| L2 | Ambos tags deben resolver imágenes Linux locales antes del primer create. IDs guardados en el manifiesto, contrastados justo antes de la intención de mutación y con los contenedores después. Compose sigue usando referencias susceptibles de cambio externo; requiere quiescencia del daemon, sin garantía de inmutabilidad. Sin pull/build. |
| L3 | Rechazo de toda variable ambiental `GIT_*`, incluso vacía. Git usa `--no-optional-locks`, fsmonitor desactivado y untrackedCache desactivado, sin escrituras opcionales del índice ni monitor externo. |
| L4 | Captura logs DB al estar lista, antes del attach, y también en fallo de cada ID admitido tras revalidar individualmente daemon, ID, creación, imagen, hostname, nonce, servicio y par Compose. Nunca lee logs ajenos ni adopta recursos nuevos. Auxiliares pendientes impiden nuevas consultas. |
| L5 | Se conserva el núcleo de `bounded_run`. El cliente de cleanup hereda señales ignoradas; TERM puede no terminarlo y el timeout no demuestra cierre del contenedor. Se conserva evidencia y bloqueo, sin SIGKILL, reintento ni recuperación automática. |
| L6 | El positivo de cleanup usa el guard real, con doble que valida todos los IDs, y prueba exits 0/1/78. Las copias sintéticas tienen su propio gate inerte, nunca el original ejecutable. El original solo se lee para comparar bytes. |

### Admisión local y aprovisionamiento del mountpoint

La primera invocación B2 ejecuta exclusivamente `LocalChecks` antes de llamar
a `enter runner`. Lee rutas, permisos, mountinfo local, dependencias y Git;
no abre el control operacional, no importa el gate ni crea evidencias o
contenedores. El hash del gate se lee como archivo, sin ejecutarlo. Git local
usa Popen sin context manager ni kill: `subprocess.run` puede enviar SIGKILL
incluso sin timeout al recibir KeyboardInterrupt. Una espera del filesystem
puede requerir interrupción, todavía fuera del gate; no se acredita por ello
que el hijo Git haya terminado ni se lo señala sin identidad comprobada.
Al reentrar desde el gate se verifica la capacidad existente y se instalan
los traps antes de repetir los checks; un rechazo por deriva tiene salida
separada, no se confunde con un fallo de cleanup.

`backend/storage/logs` es el mountpoint **vacío** dentro del backend RO; no es
la custodia de logs. Los registros siguen en el bind hijo externo y privado
de §28. Docker no puede crear este destino dentro del bind padre RO. Cada
worktree nuevo necesita este aprovisionamiento local, sin copiar logs ajenos.

Procedimiento futuro, manual y local; no ejecutado en P1-FIX:

1. Verificar raíz B2, UID/GID 1000:1000, directorio `backend/storage` real y
   cadena de padres sin symlinks. No tocar el worktree de setup-ia.
2. Solo si `backend/storage/logs` está ausente (incluido rechazo de symlink
   colgante), crearlo como directorio vacío con `mkdir --mode=0700 --
   backend/storage/logs`, sin `-p`. No ejecutar si ya existe un objeto en esa ruta.
3. Si ya existe, inspeccionar tipo, propiedad, permisos y contenido; el perfil
   no borra, vacía ni repara nada. Directorio no vacío o ruta enlazada: NO-GO.
4. Verificar vacío y permisos. No añadir `.gitignore`, `.keep` ni canarios en
   ese directorio: el contrato exige cero entradas. No sustituirlo por mkdir
   dentro del contenedor ni por un bind padre RW.

La ausencia actual de mountpoint, vendor o padre privado produce rechazo
antes del gate. No se instalan dependencias ni se cambia el home/control.
La limpieza Git futura sigue siendo requisito operacional posterior al commit
del usuario; la implementación actual mantiene su diff sin preparar.

### Clasificación y contrato real de finish

No se añaden estados al gate. Los nombres de clasificación y los recibos
siguientes son evidencia del perfil, no un gate paralelo ni una liberación.

| Caso | Acción B2 | Resultado comunicado al gate |
| --- | --- | --- |
| 1. Rechazo local previo a adquisición | Exit 78, sin gate, Docker ni control; no `finish`. Parser inválido conserva 64. | Ninguna transición de control. |
| 2. Adquirido, sin intención de mutación ni auxiliar incierto | No cleanup. La disposición local comprueba ruta privada y ausencia de intención/pendientes; exit interno 10. | `finish(r, 0)`: no hubo retirada necesaria. El inventario original decide cierre seguro, recursos restantes o error de observación. |
| 3. Recursos creados y app terminal acreditada | Disposición interna 20 exige después manifest/config/censo/guard; si cumplen, helper bajo la misma OFD, una tentativa por IDs. | `finish(r, 0)` si cierre verificado, aunque r sea 1 o 78. Si retirada falla, cleanup no cero. |
| 4. Integridad desconocida, interrupción del runner o exit host superior a 128, parcial sin censo, identidad distinta o auxiliar pendiente | Sin disposición ni retirada automática, conservando evidencia y control. Exit 79 identifica fallo de control tras posible mutación. P2 protege la clasificación ante fallo de stderr; P2-FIX reserva conservadoramente todo exit superior a 128, aunque exista recibo terminal. No demuestra por sí solo una señal. | Cleanup no cero en ese recorrido; el gate original conserva INCOMPLETE/ERROR y posterior ORPHANED si corresponde. No se fuerza reconcile. |

`finish` original no deriva COMPLETED del éxito funcional: exige cleanup cero
y su propio inventario vacío. Con r distinto de cero puede dejar
COMPLETED/FINISHED con ese resultado; no significa PHPUnit PASS. Ante recursos
restantes produce INCOMPLETE, y ante observación fallida ERROR. No se escribe
estado del gate directamente ni se inventa una transición a IDLE. En el caso 2,
cleanup cero significa «no necesario», no que se haya ejecutado stop/rm.

```mermaid
flowchart TD
  L[Checks locales sin gate ni Docker] -->|rechazo| R[Exit 78; sin finish]
  L -->|válidos| A[Gate original: ACQUIRED]
  A --> P[Rechecks y preparación]
  P -->|sin mutación acreditada| F[finish r, 0; inventario original]
  P --> I[RUNNING; intención durable; create sin recrear]
  I --> T[App terminal; resultado 0, 1 o 78]
  T --> G[Guard real: configuración, censo e invariantes]
  G -->|válido| C[Stop DB-ID; rm IDs; rm red-ID; verificar cierre]
  C -->|cierre verificado| F
  I -->|parcial, timeout, señal al runner o exit host superior a 128| U[Conservar recursos y evidencia]
  G -->|rechazo| U
  C -->|fallo| U
  U --> B[finish r, cleanup no cero; bloqueo original]
```

El diagrama conserva la prohibición de retirada ante incertidumbre. Según
P2-C-REVIEW, P2-A/P2-B/P2-C/N1/N2 están CLOSED estático. P2-C permite conservar
evidencia y logs revalidados sin autorizar retirada; las pruebas siguen NOT_RUN.

### Condiciones de retirada y evidencia en fallo

Se exige el mismo par y SHA efectivo, sesión/OFD vigente, IDs y tiempos de
creación admitidos, ID de imagen registrado y contrastado, conjunto exacto sin residuos
ni endpoints ajenos, invariantes de fuentes/cachés/log habitual y estado Git,
DB saludable con la misma generación de arranque y app **exited**, sin OOM
ni exits superiores a 128 (rechazo conservador), con mismo inicio/fin y exit del recibo
terminal. Un recibo de éxito/JUnit PASS no es precondición de seguridad para
retirar un contenedor cuyo fracaso funcional es conocido.

Se conserva el orden guard → captura de logs → guard → stop ID DB → logs
finales DB → rm de ambos IDs → rm ID red. No hay force, nombres, patrones,
volúmenes, orphan removal ni intento adicional. `cleanup-attempt.json` sigue
creándose de forma exclusiva antes de la tentativa. El inventario ajeno y
las invariantes se comparan al cierre; los límites de censo puntual y de
volúmenes comparados por nombre de §28 permanecen vigentes.

En fallo previo al censo no se buscan contenedores por nombre para leer logs.
Se preserva una captura del ID DB ya listo antes de empezar la aplicación,
para conservar su arranque aun si un timeout posterior impide toda consulta.
Con censo admitido, la captura puede leer esos IDs aun cuando haya otro
recurso inesperado que impida cleanup, siempre tras revalidación individual.
Un ID sustituido o identidad no acreditable se omite; no autoriza leer el
recurso sustituto. Capturas nuevas tienen nombres únicos y no sobrescriben
los stdout/stderr ni originales previos. Un fallo de captura conserva el
error principal y no convierte un resultado desconocido en válido.

Los auxiliares usan los 70 s previos, salvo attach de la aplicación (600 s).
El plazo mayor cubre el camino frío del único método; requiere cualificación
real y no se amplía por reintento. El mecanismo original espera TERM y dos
segundos adicionales sin SIGKILL. Durante cleanup, INT/TERM/HUP están ignorados
y pueden heredarse así por el cliente: `restore_signals` no restaura esas tres
señales. El cliente puede sobrevivir, conservar la OFD y dejar operaciones
pendientes en el daemon. Nunca se equipara timeout del cliente a app terminada.

No se añade `init: true`: ayudaría a reap de descendientes, pero no corrige
señales ignoradas por clientes del host ni acredita por sí solo forwarding
a PHPUnit. El sh/php como PID 1 puede ignorar señales reenviadas por el cliente;
no se promete su terminación al agotar el attach. Añadir init ahora requeriría
nuevas garantías operacionales sin
necesidad demostrada para este método serial. La decisión mantiene el
override y la interpretación actual de señales; no modifica el gate.

### Verificación y límites del cierre estático

La suite preparada incorpora fixtures de mountpoint, admisión local sin
Recipe, Git sin escrituras opcionales, imágenes previas a intención,
disposición sin mutación, resultado 1/78 con recibo terminal y guard real,
timeouts diferenciados, logs por ID en fallo y cleanup con rechazos y orden
exacto. Los tests del parser ejecutan únicamente copias con stubs, ambiente
aislado y HOME privado de fixture. Importan la API copiada con gate inerte;
no importan ni ejecutan el gate original. Sus bytes solo se leen para cotejo.

Todo sintético y operacional permanece **NOT_RUN**. Solo se autorizan sintaxis
Bash/AST Python/YAML, revisión de fuentes, diff/allowlist, invariantes y hashes.
Siguen pendientes preflight y mounts reales, dependencias/imágenes propias,
destino PDO, formatos Compose/inspect, EROFS/permisos, herencia de OFD,
duraciones, señales, retirada normal/fallida y captura operacional. HIGH-1,
A0-R, W2/P-2 y B3–B5 conservan sus restricciones. Sin commits ni despliegue.

En FIX se prepararon **31 métodos sintéticos**, incluidos Git interrumpido sin kill y los flujos reales de
`b2_finish` y dispatch guard/helper sobre copias con stubs: rechazo previo sin
gate, rechazo post-gate sin mutación, resultado 1/78 con cleanup 0 y fallo de
control/guard sin retirada. No se ejecutan. El inventario por AST no importa
la suite ni crea sus fixtures.

Verificación final del FIX: `bash -n`, AST de ambos Python, sintaxis YAML sin
resolver Compose, `git diff --check`, allowlist, UTF-8/LF, ausencia de espacios
finales e índice vacío en **PASS**. Inventario: siete modificados y cuatro
nuevos, sin archivos adicionales. Los cuerpos ordinarios de runner/guard/helper
coinciden byte a byte con HEAD. Gate, Compose base, Dockerfile, PHPUnit y su
bootstrap y composer.json/lock permanecen intactos. Guard/helper conservan
los hashes P1 de §28. Hashes finales de los tres scripts corregidos:

| Archivo | SHA-256 P1-FIX |
| --- | --- |
| `backend/scripts/run-tests.sh` | `b8624b8e9b6261c8b39c9d6abbee909619ac1a0475bad6d77f6b68d7888f5ddd` |
| `backend/docker/b2-test-host-preflight.py` | `ab697a72ba5f763e9e1524e2f8e1e03dd2220cdee08d22933816a78050ebe99f` |
| `backend/docker/test-b2-test-preflights.py` | `f26b29ed45d31a881c26950d32cf1b75876d727549797bc7c3ddf42c8fef6064` |

Cambios del FIX sobre P1: esos tres scripts y los cuatro documentos ya
permitidos (doc13, doc05, CURRENT_STATE y doc39 §32). No se añaden archivos
adicionales ni se alteran guard, helper, override o preflight del contenedor
respecto al P1 recibido. Los cuatro archivos nuevos de P1 siguen sin seguimiento.

**GO para auditoría diferencial independiente del diff; NO-GO operacional.**
Ninguna de estas correcciones acredita Docker real o autoriza cualificación.

### B2-TEST-P1-FIX2 — F1, F2 y F3 corregidos estáticamente

**2026-12-07. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** Se conserva todo
el trabajo P1/FIX, la rama y HEAD de §27, siete modificados y cuatro nuevos sin
seguimiento, con índice vacío. FIX2 modifica exclusivamente el host, los
sintéticos y estos cuatro documentos; no añade archivos. No cambia gate,
runner, guard, helper, override ni preflight del contenedor. Sin impacto en
dominio/API, frontend o conocimiento canónico de `knowledge/`.

Informe aportado como Claude B2-TEST-P1-FIX-REVIEW, localizado en la raíz externa
de auditoría B2.c2b como `galotxas_B2-TEST-P1-FIX-REVIEW_claude_20261207.md`.
SHA-256 calculado antes de leerlo y cotejado después:
`deb7ca1a5826af50507a23e87420ef079858dd26c791e5f51b6db23fd9d9c13d`.
No se facilitó una huella independiente: el cotejo acredita estabilidad de los
bytes leídos, no autenticidad externa adicional. Se lee íntegro y no se modifica.
Su dictamen fue **GO WITH CONDITIONS para checkpoint local NOT VALIDATED;
NO-GO operacional**, con M2 **PARTIAL** por F1. Los demás H1/M1/M3/M4/L1–L6 se
consideraban cerrados estáticamente, con F2/F3 y límites operacionales expresos.

| Incidencia | Corrección FIX2 preparada | Estado |
| --- | --- | --- |
| F1 (MEDIUM) | `bounded()` conserva primero la incertidumbre en memoria y propaga `IntegrityUnknown` aunque falle la persistencia antes del marcador. `require_auxiliary_integrity()` rechaza bandera, recibos pendientes en memoria o disco y errores al consultar ese estado. Se aplica antes de nuevas consultas, retornos funcionales, disposición, guard y cleanup. `collect_logs()` no absorbe esta excepción; el manejador principal la propaga incluso si falla su captura secundaria. La traducción final a exit 79 tiene el límite N2 indicado abajo. | CLOSED estático según FIX2-REVIEW; sintéticos NOT_RUN. |
| F2 (LOW) | Los negativos exigen exactamente `AMBIENT_OVERRIDE_REJECTED`. El positivo satisface UID/GID y SHA de los bytes del gate inerte de fixture, conserva las comprobaciones de rutas reales y no ejecuta el gate. | CLOSED estático según FIX2-REVIEW; sintéticos NOT_RUN. |
| F3 (LOW documental) | Los IDs locales se registran antes de crear recursos y se contrastan con los contenedores después. Compose utiliza referencias susceptibles de cambio externo; el perfil no fija el argumento de creación a un ID inmutable. La quiescencia del daemon sigue siendo precondición operacional. | CLOSED estático según FIX2-REVIEW; sin nueva garantía operacional. |

La corrección F1 propaga `IntegrityUnknown` en el recorrido Python descrito.
El runner existente omite cleanup al recibir 79 y comunica cleanup no cero al
gate; `finish` no se modifica. Un error de captura sin incertidumbre puede
conservar el resultado funcional rojo. Estas comprobaciones no acreditan una
garantía general de cierre seguro: N1 cubre la pérdida del estado en memoria
por señal recibida solo por Python y N2 el fallo adicional de stderr al
traducir la excepción a exit 79. Ambos siguen abiertos y no se corrigen aquí.
El contrato exige conservar recursos y evidencia ante incertidumbre, sin
retry ni reconcile; su cumplimiento operacional aún no está cualificado.

Inventario preparado: **34 métodos sintéticos, todos NOT_RUN**. Se añade el
positivo F2 y dos métodos F1: uno reproduce un auxiliar incierto seguido de
fallo de persistencia antes del marcador, tanto en consulta del engine como
en logs, con resultados 1/78 y una captura que absorbe la excepción para
comprobar la barrera independiente de `execute`; exige `IntegrityUnknown`,
ninguna retirada ni recibos de cierre. El otro rechaza recibos pendientes en
memoria/disco antes de consultas, ejecución, captura, disposición, guard y
cleanup. El escenario rojo compartido conserva las comprobaciones del guard
real y destinos exactos. Todo usa copias/stubs y escrituras bajo `/tmp`; no
importa ni ejecuta el gate original ni Docker real.

Verificación de FIX2: **PASS estático** en Bash `-n` de los cuatro shell,
AST de ambos Python sin importarlos ni generar `.pyc`, sintaxis YAML de
base/override sin resolución Compose, `git diff --check`, allowlist exacta,
índice vacío, UTF-8/LF y ausencia de espacios finales. El inventario por AST
confirma 34 métodos preparados; no importa la suite ni crea fixtures.
Runner/guard/helper/override/preflight contenedor conservan sus hashes de
entrada a FIX2. Gate, Compose base, Dockerfile, PHPUnit XML/bootstrap y
Composer JSON/lock coinciden con HEAD; los cuerpos ordinarios también.
Los hashes P1-FIX anteriores del host y los sintéticos son históricos:

| Archivo | SHA-256 P1-FIX2 |
| --- | --- |
| `backend/docker/b2-test-host-preflight.py` | `531c3fc8a661eead9f5564ce7a1b1591c1f7cc9aad4608cdbcbe17c2222d3fb0` |
| `backend/docker/test-b2-test-preflights.py` | `d978ec048a52867c084ef129b465c680e2f4f3c4ad21e539887c5a25f435a700` |

**FIX2-REVIEW: F1/F2/F3 y M2 CLOSED estático; GO STATIC para checkpoint local
NOT VALIDATED, con N1/N2 OPEN y NO-GO operacional.** Sintéticos, preflight
operacional y PHPUnit/MariaDB **NOT_RUN**. B2 funcional **NOT VALIDATED**;
HIGH-1 sigue sin cierre operacional. Vendor y mountpoint siguen sin provisionar.
Persisten formatos Compose/inspect, RO/EROFS, UID/permisos, tmpfs/red/DNS,
PDO, OFD, señales, duraciones y retirada reales por acreditar. No se declara
el perfil cualificado ni listo para ejecutar; no autoriza la primera
cualificación, A0-R, W2/P-2 o B3–B5. Sin commit ni checkpoint limpio de traspaso.

### B2-TEST-P1-CHECKPOINT-DOC — GO STATIC para checkpoint local

**2026-12-07. NOT VALIDATED / LOCAL ONLY / NOT DEPLOYABLE.** Cierre exclusivamente
documental a partir del dictamen y los hallazgos de la auditoría independiente
**B2-TEST-P1-FIX2-REVIEW**, facilitados por el usuario en este encargo. No se
atribuye lectura ni SHA-256 de un informe íntegro FIX2-REVIEW no localizado en
las raíces de auditoría consultadas. No se realiza una nueva auditoría de
código ni se ejecutan pruebas.

Dictamen registrado: **GO STATIC para checkpoint local NOT VALIDATED**.
**F1, F2, F3 y M2: CLOSED estático**. El cierre de M2 sustituye su estado
pendiente anterior; no implica cualificación operacional ni validación
funcional. **34 sintéticos NOT_RUN; preflight operacional NOT_RUN; PHPUnit y
MariaDB NOT_RUN. HIGH-1 pendiente de cualificación operacional.**

| Incidencia | Estado | Riesgo y condición previa a cualificación operacional |
| --- | --- | --- |
| N1 — Señal recibida únicamente por Python | **OPEN** | El runner podría interpretar 129/130/137/143 como fallos ordinarios si `B2_INTERRUPTED=false`, continuar hacia disposición o cleanup y perder la incertidumbre que solo existía en memoria del auxiliar. Debe tratar esos códigos como interrupción conservadora, sin retirada automática. |
| N2 — Doble fallo de diagnóstico | **OPEN** | Si falla la persistencia de incertidumbre y también la escritura en stderr, el proceso podría terminar con 1 en lugar de 79. Debe protegerse la salida diagnóstica preservando la semántica de `IntegrityUnknown`. |

N1/N2 no bloquean este checkpoint estático, pero **deben corregirse antes de
cualificación operacional**. No es requisito cerrarlos antes de ejecutar
sintéticos aislados y expresamente autorizados; este bloque no autoriza ni
ejecuta esos sintéticos. No se modifica código ni pruebas para resolverlos.

**N3 — Hashes documentales completos.** SHA-256 calculados sobre los archivos
locales, sin usar abreviaturas del informe como valores completos:

| Archivo | SHA-256 íntegro |
| --- | --- |
| `backend/docker/docker-compose.test-b2.yml` | `0da34392895928e8e493d2ae36c39286324ac9b4caa83b4d06003ce26a72fc00` |
| `backend/docker/b2-test-container-preflight.sh` | `f84de7b04a4b9a8e6da9d8fc26d30c468a5cc538d62ad17f6512c90da8e5468a` |
| `backend/docker/test-stack-gate.py` intacto | `f1e722cd605a14138f14d8aa4b99ef759b64cdaeadf6d1364a4af7e11dcab2c2` |

Inventario previo al checkpoint, con índice vacío:

| Estado Git | Archivo |
| --- | --- |
| Modificado | `backend/docker/compose-isolation-guard.sh` |
| Modificado | `backend/docker/safe-compose-down.sh` |
| Modificado | `backend/scripts/run-tests.sh` |
| Modificado | `docs/05-testing.md` |
| Modificado | `docs/13-docker-environment-isolation.md` |
| Modificado | `docs/39-competitive-history-deletion-guards.md` |
| Modificado | `docs/CURRENT_STATE.md` |
| Nuevo sin seguimiento | `backend/docker/b2-test-container-preflight.sh` |
| Nuevo sin seguimiento | `backend/docker/b2-test-host-preflight.py` |
| Nuevo sin seguimiento | `backend/docker/docker-compose.test-b2.yml` |
| Nuevo sin seguimiento | `backend/docker/test-b2-test-preflights.py` |

Este encargo solo actualiza los cuatro documentos; no añade archivos. Se cotejan
antes/después los hashes de los 1.641 archivos versionados o no ignorados
fuera de esa allowlist documental y el hash del índice, además de inventario,
coherencia documental, UTF-8/LF y `git diff --check`. No se atribuyen nuevas
ejecuciones de Bash, Python o YAML del perfil a esta comprobación documental.

**NO-GO operacional.** Se mantienen los bloqueos de A0-R/HIGH-1, W2/P-2,
B3–B5, ejecución de PHPUnit y MariaDB, merge y despliegues. El GO STATIC
no autoriza una primera cualificación ni presenta el aislamiento como
demostrado operacionalmente. No se crea commit ni se modifica el índice;
el checkpoint y la posterior limpieza del árbol siguen pendientes del usuario.

### B2-TEST-P2 — N1 y N2 corregidos estáticamente

Registro histórico de la entrega P2. P2-REVIEW mantuvo **N2 CLOSED estático**
y **N1 PARTIAL**, según los hallazgos aportados por el usuario; P2-FIX al final
corrige P2-A/P2-B y queda pendiente de auditoría diferencial.

**2026-12-07. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** Baseline comprobado:
`feature/withdrawals-e6-cup-b2 @ 368c308`, árbol e índice limpios a la entrada.
Se corrigen exclusivamente N1/N2 de FIX2-REVIEW, según los hallazgos del encargo
y el registro anterior. El informe íntegro FIX2-REVIEW sigue sin localizarse
en las raíces consultadas; no se atribuye lectura íntegra ni SHA del informe.
Los estados OPEN anteriores son históricos: **N1/N2 corregidos estáticamente,
pendientes de auditoría diferencial de Claude**. HIGH-1 sigue sin cualificación
operacional; F1/F2/F3 y M2 conservan su cierre estático previo.

| Incidencia | Corrección y frontera conservada |
| --- | --- |
| N1 | `b2_finish` clasifica 129/130/137/143 como interrupciones conservadoras antes de consultar `local-disposition`, aunque `B2_INTERRUPTED` fuese false y exista `execution-terminal.json`. No consulta disposición ni llama al helper; conserva el resultado y comunica cleanup 1 a `finish`. No reconstruye la memoria de Python a partir de recibos. |
| N2 | `cli` calcula 79 para `IntegrityUnknown` antes del diagnóstico, protege escritura y flush de stderr y, si fallan, desactiva ese stream para evitar que el flush al cerrar Python sustituya 79 por 120. El diagnóstico no inicia consultas, disposición ni cleanup y no genera recibos de cierre. |

Revisión de caminos: antes del recibo terminal (prepare/execute) y después
de él, los exits host de señal omiten disposición y retirada. Las señales
INT/TERM/HUP captadas por el runner conservan sus traps y esa misma barrera.
Durante `b2_finish` siguen ignoradas, con el límite de herencia descrito arriba.
Si una disposición local/remota o el guard retorna un código de señal, no se
alcanza el siguiente paso de retirada y cleanup sigue no cero. Si el proceso
de cleanup retorna ese código, se comunica tal cual como cleanup fallido, sin
segunda tentativa y conservando el resultado funcional anterior (0 pasa a 1
ante fallo de cleanup). No se promete deshacer mutaciones ya iniciadas.
SIGKILL del runner no es atrapable; no permite acreditar cierre y conserva
el contrato original de pérdida de owner/OFD y ORPHANED, sin recuperación nueva.
Resultados ordinarios 0/1/78 y terminaciones limpias mantienen su separación
entre resultado funcional y retirada acreditada; el cuerpo ordinario no cambia.

**38 métodos sintéticos preparados, todos NOT_RUN** (34 previos y cuatro nuevos):

- N1: runner copiado, gate inerte y stubs; cada 129/130/137/143 en prepare,
  execute sin recibo y execute con recibo, sin disposición, guard o cleanup,
  con evidencia retenida y `finish(código, 1)`.
- N1: cada código en disposición local/remota, guard y cleanup; sin avance
  posterior ni reintento, cleanup no cero y resultado funcional conservado.
- N2: fallo de auxiliar y persistencia del marcador, seguido de fallo de
  stderr, tras resultado funcional 1/78; incertidumbre en memoria y exit 79,
  sin consultas adicionales ni recibos de disposición/retirada satisfactorios.
- N2: proceso Python sobre host copiado con seams internos; fallo de write o
  de flush tras persistencia fallida, exigiendo exit real 79 al cerrar Python.

Los sintéticos solo preparan fixtures privados bajo `/tmp`, gate inerte y
Docker stub; no acceden al gate ni Docker reales. **No se ejecutan**. Preflight
operacional, Docker/Compose, PHPUnit/MariaDB, migraciones, gate, cleanup y
reconcile permanecen **NOT_RUN** en P2. No se instala Composer ni se provisiona
vendor o mountpoint. Sin impacto en dominio/API, frontend ni `knowledge/`.

Allowlist: runner, host, sintéticos y estos cuatro documentos (doc13, doc05,
CURRENT_STATE y doc39). Gate y sus hashes, guard/helper, Compose base/override,
Dockerfile y preflight de contenedor intactos; tampoco cambia código deportivo
ni pruebas funcionales de Copa. No se toca el worktree reservado a setup-ia,
no se modifica el índice ni se crea commit, push, merge o despliegue.

Verificaciones estáticas P2 en **PASS**: `bash -n`; AST de host/sintéticos y
probes embebidos sin importarlos ni ejecutarlos; sintaxis YAML por nodos
(conservando tags Compose `!reset`/`!override`, sin resolver Compose);
`git diff --check`; UTF-8/LF y espacios finales; allowlist de siete modificados,
sin altas/bajas y los otros 1.638 archivos sin cambios; índice idéntico;
recorrido ordinario del runner idéntico a HEAD. Hashes protegidos cotejados con
el baseline, incluido el gate de N3. SHA-256 de los tres scripts P2:

| Archivo | SHA-256 P2 |
| --- | --- |
| `backend/scripts/run-tests.sh` | `360eece0c3a5f2422d049e860f260583268d49ddd11bec43d9c2a230b87d92e1` |
| `backend/docker/b2-test-host-preflight.py` | `c0f30ed85a50f4492726bde2d3702dc8dd1f58af42c5316584d0bbc9d9d42697` |
| `backend/docker/test-b2-test-preflights.py` | `491d0b5ab915ec42453f3f628feb7ade9e33231f4c2952420d6c2efce4025273` |

**GO para auditoría diferencial de Claude; NO-GO operacional.** Esta corrección
estática no cualifica HIGH-1 ni habilita A0-R, W2/P-2, B3–B5 o PHPUnit/MariaDB.

### B2-TEST-P2-FIX — P2-A y P2-B corregidos, pendientes de auditoría diferencial

Registro histórico. El dictamen posterior **P2-FIX-REVIEW: GO STATIC**, aportado
por el usuario en P2-C, cierra P2-A/P2-B/N1/N2 estáticamente. La corrección P2-C
al final sustituye únicamente la pérdida innecesaria de evidencia descrita aquí.

**2026-12-07. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** Baseline confirmado:
`feature/withdrawals-e6-cup-b2 @ 368c30866a96633b2f78b1b2e278f5bc4862a3aa`,
siete archivos modificados e índice vacío. Se conserva el trabajo P2.
Fuente: incidencias de **B2-TEST-P2-REVIEW de Claude** facilitadas por el usuario.
El informe íntegro no está localizado en las raíces consultadas; no se atribuye
lectura íntegra ni SHA del informe. Los hallazgos se contrastan con los flujos
de runner, host y helper. **N2 CLOSED estático; N1 PARTIAL hasta revisión de P2-B**.
P2-A y P2-B están corregidos estáticamente, pendientes de auditoría diferencial.

| Hallazgo | Corrección preparada y semántica exacta |
| --- | --- |
| P2-A | Un guard fallido sale del helper por `set -e` con su código; el runner lo recoge como cleanup. El sintético exige `finish(1, code)` en guard y cleanup, y `finish(1, 1)` en disposición local/remota. No acepta cualquier valor no cero. |
| P2-B, host | `b2_finish` considera conservador todo status superior a 128: omite disposición, guard de retirada y cleanup incluso con recibo, conserva resultado/evidencias y comunica `finish(status, 1)`. La convención `128 + señal` no demuestra una señal real. |
| P2-B, aplicación | `require_application_exit` rechaza todo ExitCode superior a 128 como `IntegrityUnknown(APP_TERMINATION_UNCERTAIN)`, antes de recibos terminales o retornos funcionales. Conserva incertidumbre en memoria, bloqueando consultas posteriores incluso en captura secundaria; `main` la propaga y `cli` devuelve 79 al runner. El guard aplica la misma barrera al recibo previo y al estado actual, sin autorizar retirada. |

Los resultados funcionales ordinarios (incluido el borde 128) mantienen la
separación entre resultado y cleanup. No hay recuperación, consulta después
del rechazo, nueva tentativa ni recibo satisfactorio tras la incertidumbre.
Se conservan los límites de señales ignoradas durante cleanup y de SIGKILL
del runner: no se acredita cierre de operaciones ya iniciadas.

**40 métodos sintéticos preparados, todos NOT_RUN**: los 38 de P2 ampliados y
dos nuevos para aplicación/recibo previo. Matrices con 129/130/**134**/137/**139**/
143/192/255 en host, disposición, guard y cleanup; dos métodos verifican
`main`/`cli` con incertidumbre/79, ausencia de consultas posteriores y rechazo
por recibo, estado actual o ambos. Se añade 128 a los positivos funcionales,
guard/cleanup y mapeo del runner. Copias privadas, stubs y gate inerte
conservados; no se ejecuta ninguno ni se accede al control/Docker reales.

Verificación estática P2-FIX en **PASS**: `bash -n`, AST de host/sintéticos y
probes embebidos (sin ejecución ni archivos compilados), sintaxis YAML por
nodos sin resolver Compose, `git diff --check`, UTF-8/LF, allowlist y hashes.
Mismos siete archivos modificados, sin altas/bajas; los otros 1.638 archivos
y el índice conservan sus hashes de entrada. Recorrido ordinario del runner
idéntico a HEAD. SHA-256 actuales (los hashes P2 anteriores son históricos):

| Archivo | SHA-256 P2-FIX |
| --- | --- |
| `backend/scripts/run-tests.sh` | `56a9079d0f543d054e95ee3981dda7de3dd21031dbbeb58ca73cfd5c2795f6b5` |
| `backend/docker/b2-test-host-preflight.py` | `c2a5f0aafc9a838ea21246bb3a950e6550cb95656a0f48618fadf32b78c861ef` |
| `backend/docker/test-b2-test-preflights.py` | `5d77ea2fd75f9d9f33da9ce36dd9fb19439baf9f346c2daf839ce7fa7572a328` |

Misma allowlist de siete archivos; gate y sus hashes, guard, helper, Compose
base/override, Dockerfile, preflight del contenedor, recorrido ordinario del
runner, código deportivo y pruebas funcionales intactos respecto a la entrada.
Sin impacto en frontend o `knowledge/`; no se toca setup-ia, no se instala
Composer ni se provisiona vendor. Índice intacto, sin commits/push/merge/despliegues.
Preflight operacional, Docker/Compose, PHPUnit/MariaDB, migraciones, gate,
cleanup y reconcile **NOT_RUN**. **HIGH-1 sin cualificación operacional;
B2 funcional NOT VALIDATED. GO para auditoría diferencial final; NO-GO
operacional.** Persisten los bloqueos A0-R, W2/P-2 y B3–B5.

### B2-TEST-P2-C — Evidencia ante terminación anómala, sin retirada

Registro histórico de implementación; el cierre documental tras P2-C-REVIEW
figura al final de esta sección y sustituye su estado pendiente de auditoría.

**2026-12-07. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** Baseline confirmado:
`feature/withdrawals-e6-cup-b2 @ 368c30866a96633b2f78b1b2e278f5bc4862a3aa`,
siete archivos modificados e índice vacío. Se conserva el trabajo anterior.
Fuente: dictamen **B2-TEST-P2-FIX-REVIEW de Claude: GO STATIC**, e incidencia
P2-C aportados por el usuario. No se localiza el informe íntegro en las raíces
consultadas; no se atribuye lectura íntegra ni SHA del informe. **P2-A, P2-B,
N1 y N2 CLOSED estático**; P2-C corregida estáticamente, pendiente de auditoría
diferencial limitada a esta incidencia.

Análisis previo a la corrección: `require_application_exit` lanza
`IntegrityUnknown`; `main` conserva esa clasificación aunque fallen el marcador
o la captura secundaria; `cli` devuelve 79 incluso si falla stderr; el runner
omite disposición/guard/cleanup ante 79 y comunica cleanup 1 al gate original.
El marcador durable, cuando puede persistirse, impide nuevas disposiciones.
Por tanto, el bloqueo del runner no depende de fingir un auxiliar pendiente.
Para conservar además el bloqueo en memoria ante fallo del marcador, la
incertidumbre de aplicación se registra separadamente y se comprueba al entrar
en disposición, guard y cleanup. Ninguno alcanza consultas, recibos de
autorización o mutaciones después de ese rechazo. Este análisis no acredita
cualificación operacional ni reconstruye estados inciertos.

Corrección: tras el inspect del ID admitido se intenta persistir
`application-result.json` antes de clasificar el código. Un `finally` conserva
`APP_TERMINATION_UNCERTAIN` para todo ExitCode superior a 128 aunque falle esa
escritura. `application_uncertain` bloquea retirada en memoria, sin activar
`auxiliary_uncertain` por el mero código de aplicación. La intención durable de
mutación, el marcador, `IntegrityUnknown`/79 y el rechazo conservador de códigos
superiores a 128 se conservan; esos códigos no prueban una señal real.

El manejador existente puede ejecutar `collect_logs("control-failure")`, sin
operaciones destructivas: comprueba primero integridad de auxiliares, daemon,
recibo de admisión e identidad individual (ID, creación, imagen, hostname,
nonce, servicio y par Compose). Solo lee logs de los IDs admitidos y
revalidados. No adopta recursos nuevos ni captura los de un ID sustituido.
Un auxiliar realmente incierto o pendiente mantiene la barrera original y
prohíbe nuevas consultas. Si fallan persistencia o captura, `main` conserva la
clasificación original; no hay retry, disposición ni cleanup, ni se emiten
`execution-terminal`, `execution-ok`, `disposition`, `cleanup-ok` o sellos de éxito
después del rechazo. Los recibos que ya existían se conservan como evidencia.

**41 métodos sintéticos preparados, todos NOT_RUN**. Se adaptan los dos métodos
P2-B afectados: observación terminal persistida, clasificación/79, logs de DB/app
con inspect individual previo y bloqueo de retirada. Un método nuevo cubre
134/139 mediante main y CLI con fallos de resultado, marcador, captura, auxiliar
incierto, ID sustituido y fallo combinado. Exige clasificación original,
intención durable, destinos exactos, bloqueo incluso sin marcador y ausencia de
recibos satisfactorios. Los otros 38 métodos, incluidos N1/N2 y P2-A, se
conservan íntegros. Solo copias privadas y stubs; no se ejecuta ningún sintético.

Verificación estática P2-C en **PASS**: AST Python de host/sintéticos y probes
embebidos, Bash `-n`, `git diff --check`, UTF-8/LF, hashes y allowlist. Se
comparan los AST previos: main/CLI, captura, barrera de auxiliares, bounded y
disposición local intactos; disposición/guard/cleanup solo cambian la barrera
de entrada, conservando todos sus pasos anteriores. Predicado superior a 128
y clasificación original intactos; 38 métodos sintéticos sin cambios.
Sin altas/bajas: seis archivos cambian en este bloque y los otros 1.639,
incluido el runner, conservan sus hashes de entrada; índice idéntico.

| Archivo | SHA-256 P2-C |
| --- | --- |
| `backend/docker/b2-test-host-preflight.py` | `89c51975f2fc55685d0fbc1a9063fc53f284619354a22b85c53c6366c2614fef` |
| `backend/docker/test-b2-test-preflights.py` | `74d7d1ef5c2c762f778d2737c46b4535d3c273bfe05f0e2acdebc164bce3cc55` |

Delta P2-C limitado a host, sintéticos y estos cuatro documentos; runner, gate,
guard/helper, Compose base/override, Dockerfile, preflight del contenedor,
código deportivo y pruebas funcionales intactos respecto a la entrada. Sin
impacto en frontend o `knowledge/`; no se toca setup-ia, no se instala Composer
ni se provisiona vendor. Índice intacto, sin commits/push/merge/despliegues.
Docker/Compose, preflight operacional, PHPUnit/MariaDB, migraciones, gate,
cleanup y reconcile **NOT_RUN**. HIGH-1 sin cualificación operacional; B2
funcional **NOT VALIDATED**. Persisten A0-R, W2/P-2 y B3–B5 y sus restricciones.

**GO para revisión diferencial limitada a P2-C; NO-GO operacional.**

### B2-TEST-P2-DOC-CLOSE — GO STATIC para checkpoint local NOT VALIDATED

**2026-12-07. LOCAL ONLY / NOT DEPLOYABLE — NOT VALIDATED.** Cierre exclusivamente
documental tras **B2-TEST-P2-C-REVIEW de Claude: GO STATIC**. Procedencia: dictamen
de la auditoría independiente facilitado por el usuario en el encargo
B2-TEST-P2-DOC-CLOSE. El informe íntegro no se localiza en las raíces consultadas;
no se afirma que esté archivado, no se atribuye lectura íntegra ni se inventa
SHA-256. Se mantienen las referencias anteriores, sus hashes verificados cuando
constan y las limitaciones de custodia registradas en §29, sin subsanarlas aquí.

**P2-A, P2-B, P2-C, N1 y N2: CLOSED estático. P2 preparado para checkpoint local
NOT VALIDATED.** No es un cierre operacional ni una nueva auditoría de código.
Los **41 sintéticos siguen NOT_RUN**; preflight operacional y PHPUnit/MariaDB
**NOT_RUN**. **HIGH-1 pendiente de cualificación operacional**. El aislamiento
no se declara probado operacionalmente ni el perfil listo para ejecutar.

Se conservan como observaciones no bloqueantes para este checkpoint estático
las limitaciones ya documentadas: la evidencia puede faltar si falla su
persistencia, la captura requiere IDs admitidos/revalidados y ausencia de
auxiliares inciertos, las señales ignoradas durante cleanup y SIGKILL del runner
no acreditan cierre, y Compose sigue requiriendo quiescencia externa. Las
precondiciones y comprobaciones operacionales pendientes conservan sus efectos.
No se añaden correcciones funcionales ni se atribuyen al informe no localizado
observaciones adicionales cuyo texto no se ha facilitado.

Baseline confirmado: rama `feature/withdrawals-e6-cup-b2`, HEAD
`368c30866a96633b2f78b1b2e278f5bc4862a3aa`, siete modificados e índice vacío:

| Estado Git | Archivo |
| --- | --- |
| Modificado | `backend/scripts/run-tests.sh` |
| Modificado | `backend/docker/b2-test-host-preflight.py` |
| Modificado | `backend/docker/test-b2-test-preflights.py` |
| Modificado | `docs/13-docker-environment-isolation.md` |
| Modificado | `docs/05-testing.md` |
| Modificado | `docs/CURRENT_STATE.md` |
| Modificado | `docs/39-competitive-history-deletion-guards.md` |

Este bloque solo modifica los cuatro documentos. Se cotejan inventario,
coherencia documental, hashes de los otros 1.641 archivos y del índice,
ausencia de cambios adicionales en Bash/Python/YAML, gate y cuerpo ordinario
del runner, UTF-8/LF y `git diff --check`. No se ejecutan pruebas, sintéticos,
Docker, Compose, PHPUnit, migraciones, gate, cleanup ni reconcile; tampoco se
instala Composer, se provisiona vendor o se modifica setup-ia.

Verificaciones documentales y de integridad anteriores en **PASS**: solo cuatro
documentos cambiados en este bloque; siete modificados en total, sin archivos
nuevos; hashes de código/configuración e índice idénticos a la entrada. Gate
y recorrido ordinario del runner coinciden byte a byte con HEAD.

**GO para checkpoint local NOT VALIDATED; NO-GO operacional.** HIGH-1, A0-R,
W2/P-2 y B3–B5 mantienen sus restricciones. No se autorizan merge ni despliegues.
Sin commit, push ni modificación del índice; el checkpoint y la posterior
limpieza del árbol quedan a cargo del usuario. Este cierre no constituye un
checkpoint limpio de traspaso ni autoriza nuevas ejecuciones.
