# Preparación productiva, entornos y runbook de despliegue

## Estado y alcance

`PRODUCTION-READINESS-1` preparó el repositorio para staging y producción sin
crear proyectos. Staging quedó desplegado y validado en Vercel, Railway y
MariaDB con recursos y dominios separados. El despliegue productivo de 7G.5 y
el smoke de 7G.6 finalizaron con PASS/CLOSED; 7G.7 también queda PASS/CERRADO.
Fase 7G y el MVP están cerrados y publicados como release estable
[`v0.1.0`](https://github.com/robertSpacecraft/Galotxas/releases/tag/v0.1.0),
cuyo tag anotado remoto apunta a
`30a22844697e403d699926c2a5a0193f78a5bc71`.

Producción se encuentra `live` + `indexing=true`. El fix SEO está desplegado;
el sitemap ofrece 53 URLs; Search Console lo registra como correcto con 53 URLs
descubiertas, sin afirmar que todas estén indexadas; Home está indexada y las
URLs públicas seleccionadas superaron la prueba en vivo y se enviaron a
indexación. `/login` mantiene `noindex,nofollow`, no hay acciones manuales ni
problemas de seguridad registrados y `SportsClub` valida con 0 errores y
0 warnings. PageSpeed obtuvo 96/100/100/100 en móvil y 100/100/100/100 en
escritorio.

Vercel producción despliega automáticamente `main`, Vercel staging despliega
`develop` y Railway `backend-production` despliega automáticamente `main`. Los
Ignored Build Steps de ambos proyectos Vercel impiden generaciones cruzadas.
El push documental `30a228...` fue correctamente `SKIPPED` por Railway al no
contener cambios en `backend/**`. El backup cifrado de DB+media posterior al
contenido productivo y el reset real mediante Resend están acreditados.

El despliegue inicial partió con indexación y capacidades sensibles cerradas.
Tras la apertura aprobada, la indexación está activa; estas capacidades
funcionales continúan cerradas y sólo podrán abrirse con sus gates propios:

- `CONTACT_FORM_ENABLED=false`;
- `CONTACT_NOTIFICATION_ENABLED=false`;
- `SCHOOL_ENROLLMENT_ENABLED=false`;
- `PUBLIC_IDENTITY_AUTHORIZATION_ENABLED=false`;
- `PUBLIC_IDENTITY_NOTIFICATION_ENABLED=false`;
- `DEPLOYMENT_SCHEDULER_ENABLED=false`.

Las secciones de runbook conservan el contrato y el orden histórico; por sí
solas no acreditan una ejecución. Los estados finales y evidencias de cierre
registrados al inicio sí recogen la ejecución aprobada de 7G.5–7G.7.

## Identidad y destinos aprobados

- denominación jurídica literal: `Club Galotxes de Monover`;
- denominación pública: `Club Galotxes Monòver`;
- CIF: `G03912193`;
- domicilio social: `C/ Pierrot, 1, 1.º, 03640 Monóvar, Alicante`;
- instalaciones: `Centro Polideportivo de Monóvar, Av. Novelda, s/n, 03640
  Monòver, Alicante`;
- web canónica prevista: `https://galotxesmonover.es`;
- API prevista: `https://api.galotxesmonover.es`;
- `https://www.galotxesmonover.es` redirige permanentemente al apex conservando
  la ruta;
- dominio y buzones: DonDominio.

El teléfono institucional es privado. No se incorpora a código, datos de
prueba, variables, documentación, metadata ni logs.

## Arquitectura aprobada

Producción separa tres servicios persistentes o desplegables:

```text
galotxesmonover.es                  api.galotxesmonover.es
Vercel / React-Vite       ───────>  Railway / Nginx-PHP-FPM-Laravel
                                               │
                                               └── MariaDB Railway persistente
```

Staging reproduce el límite entre capas con un proyecto Vercel preview o
staging, un servicio Railway backend y otra MariaDB. No reutiliza recursos de
producción. El frontend no aloja Laravel y Railway no construye React.

ADR-041 fija la separación física, las migraciones manuales forward-only y la
ausencia de migraciones en cada arranque.

## Matriz de entornos

| Entorno | Finalidad | Persistencia | Datos y correo | Indexación |
|---|---|---|---|---|
| `local` | Desarrollo manual | MariaDB local `galotxas` y volumen propio | Sólo datos de desarrollo; mailer `log` | Cerrada |
| `testing` | PHPUnit | MariaDB `galotxas_testing` en `tmpfs` | Factories; mailer `array` | No aplica |
| `e2e` | Relato Playwright | MariaDB `galotxas_e2e` en `tmpfs` | `E2ESmokeSeeder` y direcciones `.test` | Dos builds locales controlados |
| `staging` | Ensayo de release | MariaDB staging persistente y separada | Sin datos reales; mailer no real | `noindex, nofollow` |
| `production` | Servicio público | MariaDB productiva persistente | Datos reales revisados; correo HTTPS sólo tras gate | Cerrada en el primer deploy |

Prohibiciones comunes:

- no ejecutar E2E ni sus seeders en staging o producción;
- no copiar producción a staging sin un proceso posterior, explícito y
  anonimizado;
- no experimentar en producción;
- no compartir DB, secrets, dominios de backend ni buckets entre staging y
  producción;
- no ejecutar `migrate:fresh`, `db:wipe` o `migrate:reset` fuera de los
  entornos desechables autorizados.

## Inventario de preparación

| Área | Staging | Producción y cierre |
|---|---|---|
| URL frontend/API | Dominios de staging activos y validados con TLS | Dominios y TLS productivos validados (PASS) |
| Vercel | Proyecto `galotxas-staging` vinculado a `develop` y desplegado | Frontend productivo READY, autodeploy de `main` activo y filtros de build cruzado validados (PASS) |
| Railway | Servicios backend y MariaDB activos para staging | `backend-production` desplegado con autodeploy de `main` activo (PASS) |
| MariaDB | DB de staging operativa, migraciones completadas | DB productiva operativa, migraciones aplicadas manualmente (PASS) |
| CORS | Origen exacto, sin patrones, wildcard o cookies CORS | Validado en producción (PASS) |
| Auth | Sanctum Bearer existente (frontend anterior a J3; en producción J3 usa sesión SPA); contratos 401/403/419 intactos | Registro y reset de password validados extremo a extremo en producción (PASS) |
| Sesión Blade | Cookie Secure/HttpOnly/SameSite y driver DB en ejemplos | Admin productivo login validado (PASS) |
| Proxy/HTTPS | `TRUSTED_PROXIES` y cabeceras Traefik | Validado en producción (PASS) |
| Salud | `/up` mínimo, independiente de DB; readiness CLI | `/up` verificado en producción (PASS) |
| Admin | `admin:create` interactivo e idempotente | Cuenta admin productiva creada (PASS) |
| CMS | Páginas staging recreadas manualmente y aprobadas | Páginas CMS del Club y Noticias recreadas manualmente en producción (PASS) |
| Legal/Knowledge | Hashes validados y activos en staging | Legal y Escuela productivas verificadas (PASS) |
| SEO | Staging validado como no indexable (`robots.txt`) | Producción en `live` + `indexing=true`. Fix SEO validado y desplegado. (PASS) |
| Contacto/Escuela/menores | Capacidades validadas con fail-closed y flag global | Correo real (Resend) validado en producción para reset password |
| Queue/scheduler | Cola síncrona, ningún worker/cron productivo | Diseñar y ensayar purgas antes de activar |
| Logs/storage | `stderr`; `media_s3` y bucket privado de staging validados | `media:probe --temporary-url` PASS en producción |
| Backups/restore/rollback | Restore aislado ensayado en 7G.1D (PASS) | Backup cifrado DB+media acreditado; rollback rehearsal remoto NO EJECUTADO por excepción humana histórica, sin reclasificarlo como PASS |

## Variables y secretos

Los contratos copiables están en:

- `backend/.env.production.example` y `backend/.env.staging.example`;
- `frontend/.env.production.example` y `frontend/.env.staging.example`.

Son plantillas sin secrets. Las variables de plataforma se configuran en sus
paneles, nunca en Git. `APP_KEY`, credenciales de MariaDB y `MAIL_PASSWORD` son
secretos. La clave se genera manualmente una sola vez con `php artisan
key:generate --show`, se guarda directamente en Railway y no se regenera en un
entorno con datos cifrados.

Producción exige como mínimo:

```text
APP_ENV=production
APP_DEBUG=false
APP_URL=https://api.galotxesmonover.es
FRONTEND_URL=https://galotxesmonover.es
CORS_ALLOWED_ORIGINS=https://galotxesmonover.es
TRUSTED_PROXIES=*
SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true
CACHE_STORE=database
QUEUE_CONNECTION=sync
LOG_CHANNEL=stderr
```

`TRUSTED_PROXIES=*` sólo es válido cuando el servicio permanece detrás del
proxy gestionado de Railway; el smoke debe acreditar `X-Forwarded-Proto` y
generación HTTPS. No se acepta `APP_DEBUG=true` en staging.

`POST /admin/login` admite cinco intentos por minuto y combinación de correo
normalizado e IP. El limitador usa la caché compartida de MariaDB
(`CACHE_STORE=database`), que debe estar disponible en todas las réplicas.

## Frontend y Vercel

El proyecto Vercel se crea con Root Directory `frontend`. El contrato tracked
usa `npm ci`, `npm run deploy:build` y `dist`. `deploy:build` ejecuta primero:

```bash
npm run deploy:check
```

El preflight valida `DEPLOYMENT_TARGET`, etapa, API, site URL, HTTPS, ausencia
de localhost/placeholders, `/api/v1`, separación de staging y política de
indexación; después ejecuta `seo:check`. `vercel.json` conserva deep links de
la SPA y la redirección 308 de `www` al apex. No contiene backend ni secrets.

Staging debe configurar:

```text
DEPLOYMENT_TARGET=staging
DEPLOYMENT_RELEASE_STAGE=initial
VITE_API_BASE_URL=https://<backend-staging>/api/v1
VITE_PUBLIC_SITE_URL=https://<frontend-staging>
VITE_PUBLIC_INDEXING_ENABLED=false
```

Producción empieza con:

```text
DEPLOYMENT_TARGET=production
DEPLOYMENT_RELEASE_STAGE=initial
VITE_API_BASE_URL=https://api.galotxesmonover.es/api/v1
VITE_PUBLIC_SITE_URL=https://galotxesmonover.es
VITE_PUBLIC_INDEXING_ENABLED=false
```

Sólo después de aceptación humana se cambia la etapa a `live` y, en un cambio
separado, la indexación a `true`. El primer despliegue debe responder con
robots cerrado y sin sitemap. Tras abrir, deben comprobarse robots, sitemap,
canonical y metadata sobre el dominio real.

## Backend y Railway

El servicio Railway usa Root Directory `backend`, config as code
`/backend/railway.json` e imagen `/backend/Dockerfile`. Es un único contenedor
con Nginx y PHP-FPM; escucha el `PORT` inyectado, oculta la versión PHP y sirve
Laravel. El arranque sólo genera `config:cache`, `route:cache` y `view:cache`.
No ejecuta migraciones, seeders, workers ni scheduler.
El código de `/var/www` pertenece a root y no es escribible por PHP-FPM;
`storage` y `bootstrap/cache` pertenecen a `laravel` para los datos temporales.

### Construcción de la imagen y requisitos de plataforma

**Producción y staging** ejecutan PHP 8.5.14 y Laravel 12.78.0. Producción, desde el 2026-12-31 con `53f3cc2`
([registro](#ejecución-del-31-de-diciembre-de-2026)); staging, desde el 2026-12-30.

**No desplegar `dd7395f`:** cambia valores publicados de los rankings. **No desplegar `ec16e8b`:** bloquea la generación de Liga y Copa. El
[diseño](02-architecture.md#runtime-de-php-y-construcción-de-imágenes) cambia el Dockerfile, pero no el arranque, las
variables, los permisos ni la configuración de Nginx.

La construcción se detiene si falla `composer check-platform-reqs`:

- con `--lock --no-dev`, antes de instalar y sobre el filesystem definitivo;
- con `--no-dev`, sobre los paquetes instalados en ese filesystem.

No usar `--ignore-platform-reqs` ni `config.platform` para superar un fallo.

Tras cambiar el runtime o el framework, comprobar en la consola del servicio:

```bash
# [API]
php -v
php artisan --version
cat /usr/local/share/galotxas/platform-reqs.txt
php -m | grep -E '^(bcmath|exif|gd|intl|mbstring|mysqlnd|pdo_mysql|zip|Zend OPcache)$' | sort -u
php -i | grep -E '^(memory_limit|opcache.enable|opcache.validate_timestamps|opcache.jit|opcache.jit_buffer_size) '
php artisan deploy:check --allow-live-features
```

Se esperan las versiones fijadas en el commit desplegado, ahora PHP 8.5.14 y Laravel 12.78.0, `success` en todas las líneas del informe, las nueve extensiones, 256 MB, OPcache activo sin comprobar
cambios y JIT desactivado con búfer 0. En el registro de construcción debe constar que se ejecutó `platform-check`.

En **staging**, antes de producción, comprobar además con datos sintéticos:

1. D01–D10: generar, regenerar y borrar calendarios de Liga y Copa, finales y tercer puesto, y los borrados permitidos y bloqueados.
2. Un alta y una baja en una categoría con calendario.
3. Acceso, cierre de sesión y cambio de contraseña en React y en Blade. En el primer despliegue en staging, las sesiones abiertas se conservaron y Roberto dio por satisfactorias sus pruebas manuales.
4. Subida de una imagen a S3 y su lectura.
5. HTTPS y cookies `Secure` a través del proxy real, y si Railway deja pasar `X-Forwarded-Prefix`.

En **producción**, comparar con una referencia **tomada justo antes del despliegue**: filas, resultados oficiales, rankings, respuestas de la API y
medios. No usar recuentos de registros anteriores, porque cambian con el uso. Tampoco ejecutar allí las comprobaciones destructivas de staging.

**Los rankings se comparan antes y después de cada despliegue, tanto los valores internos como las respuestas de la API.** Las posiciones y los
totales internos pueden coincidir y aun así cambiar un valor mostrado: así ocurrió en el primer despliegue en staging. Toda diferencia
detiene la aceptación hasta explicarla. En staging, `175651d` recuperó la referencia tomada con PHP 8.2.

#### Medición de latencia

En un cambio de runtime o de framework, medir en producción **antes y después** del despliegue, con el mismo método, a una hora parecida y sin carga
añadida ([medidas de M5](05-testing.md#rendimiento)):

1. conexión TCP de la aplicación a MariaDB y una consulta mínima, con mediana, mínimo y máximo de unas 40 muestras;
2. la carga del detalle de una misma categoría en el panel, tres veces, y su número de consultas;
3. una lectura pública de la API, tres veces.

La medición solo lee y no es una prueba de carga. Si los valores empeoran con claridad, detenerse e informar. En M5, el criterio fue superar 2 s de forma
repetida: motivo para investigar, no para volver atrás automáticamente.

#### Revisión mensual de imágenes y dependencias

Una vez al mes, y además cuando un aviso de seguridad relevante afecte a algo de esta lista:

- **Imágenes y digests:** las de PHP y Composer están fijadas y no avanzan solas. Comprobar si hay parches de PHP, Alpine o Composer.
- **Dependencias:** `composer audit` en backend, `npm audit` en frontend y las versiones nuevas dentro de los rangos admitidos.
- **MariaDB en Railway:** consultar la versión efectiva con `SELECT VERSION();` en staging y en producción, y anotarla. Usa la etiqueta móvil
  `mariadb:11.4`, así que un redespliegue puede traer otro parche.

**La revisión no actualiza nada.** Solo informa. Cada actualización se decide aparte, con su regresión y su aceptación en staging. Para cambiar una imagen
fijada, modificar a la vez la etiqueta y el digest en `backend/Dockerfile` y `backend/docker/app/Dockerfile`.

#### Escrituras con respuesta incierta

Si una operación del panel agota la espera, se desconecta o devuelve `5xx`, no repetirla. Comprobar antes en los registros HTTP y en la aplicación si se completó.

**Acreditado en staging:** la construcción en Railway, incluida la descarga por digest, y las cinco comprobaciones anteriores.

#### Ejecución del 31 de diciembre de 2026

Mantenimiento tecnológico, aceptado por Roberto. Sin migraciones ni modo mantenimiento. [Evidencias](05-testing.md#m5--producción-y-cierre-del-mantenimiento).

| Paso | Registro |
| --- | --- |
| 1. Copia | Repositorio Restic `65327d40`, snapshot `b9a55c96`, de `2026-12-31T03:03:24Z`. Roberto comprobó el SHA-256 del volcado y `restic check`, sin errores |
| 2. Referencia | Repetida antes de integrar, sin cambios desde la copia |
| 3. Integración | `develop` en `beba664`; `main` en `53f3cc27c7b0b1d8964f0d320b40c0a9c05c3b9e`. Los dos árboles son idénticos |
| 4. Despliegue | Railway `e076c74a-cb6d-401e-a376-2d3a70bcb1b8`, SUCCESS. Vercel, publicado desde el mismo commit |
| 5. Comprobación | Runtime, `deploy:check`, datos, API, medios, registros y rendimiento, sin diferencias |
| 6. Aceptación | A las 06:09 CET, con las sesiones anteriores conservadas |

**Recuperación.** Si aparece un fallo grave atribuible a la actualización:

1. Con autorización de Roberto, volver en Railway a `5023abed-53dd-42c1-b51e-bb3b18cfef21` (`52857f3`). Es compatible: M5 no cambió el esquema ni el
   formato de los datos, y es posterior al [límite de `9dcc672`](#runbook-de-rollback-y-maintenance). Comprobar antes que Railway lo sigue ofreciendo.
2. Usarlo solo de forma temporal: recupera PHP 8.2, sin soporte, y los 29 avisos de Laravel 12.69.0. Esta vuelta atrás no se ha ensayado.
3. Restaurar la copia solo si hay datos dañados, primero en un destino aislado. Se perdería lo escrito después de ella.

Esta compatibilidad vale mientras no se despliegue otro cambio de esquema o de formato.

#### Corrección del archivo de categorías (A3)

2026-12-31, aceptada por Roberto. `main` en `5d0f4ab`, Railway `2bbbe607-1c53-4113-b4dd-09a9db3aca51`. Sin migraciones ni copia nueva: se mantuvo la referencia de
`b9a55c96`. [Evidencias](05-testing.md#a3--producción-y-cierre-del-archivo-de-categorías).

**Recuperación.** Ante un fallo grave atribuible a esta corrección:

1. Con autorización de Roberto, volver en Railway a `e076c74a-cb6d-401e-a376-2d3a70bcb1b8` (`53f3cc2`). Conserva PHP 8.5 y Laravel 12.78.0. Es compatible: no
   cambian el esquema ni el formato de los datos, y las categorías siguen archivadas. Solo vuelve el falso bloqueo por reportes. No se ha ensayado.
   Comprobar antes que Railway lo sigue ofreciendo.
2. **No restaurar `b9a55c96` sin valorar la pérdida:** es de las 03:03 UTC, anterior al archivo de las nueve categorías y a sus eventos. Usar una copia posterior si
   está verificada.

**Construcción local:** usar una copia limpia de Git. `.dockerignore` no excluye los archivos locales de `storage/app`, como
las imágenes subidas en desarrollo, que una construcción desde el directorio de trabajo incluiría en la imagen.

Las configuraciones PHP de producción y desarrollo/pruebas desactivan
`session.upload_progress.enabled`. Galotxas no utiliza el seguimiento nativo
de progreso en sesión; las subidas multipart conservan sus límites existentes.

Nginx reserva 16 KiB para la cabecera FastCGI: cubre redirects Blade con
validación y `old input` sin ampliar el tamaño admitido de los cuerpos. La
misma cifra se prueba en el stack local/E2E para evitar discrepancias.

La MariaDB es otro servicio Railway con almacenamiento persistente. Laravel
sólo recibe variables. `DB_CONNECTION=mariadb` es obligatorio; charset y
collation continúan en `utf8mb4`/`utf8mb4_unicode_ci`. Staging usa otra
instancia, no otro schema del servicio productivo.

El filesystem general de la aplicación es efímero. Sólo aloja cachés, sesiones
si se configuraran como archivo local por error y logs transitorios. Producción
usa sesión y caché en MariaDB y logs en `stderr`; los uploads funcionales sólo
pueden usar `MEDIA_DISK=media_s3`, nunca ese filesystem efímero. Los assets
públicos versionados en Git forman parte de la imagen.

Fase 7F.2B añade la infraestructura multimedia persistente S3-compatible:

- `FILESYSTEM_DISK=local` permanece inalterado;
- `MEDIA_DISK=media_local` permite desarrollo privado en
  `storage/app/media`, sin `storage:link` ni URL temporal local;
- `media_s3` acepta únicamente variables `MEDIA_*`, usa visibilidad privada y
  propaga fallos;
- `php artisan media:probe` comprueba escritura, tamaño, existencia y cleanup;
  `--temporary-url` añade la capacidad de URL firmada cuando el adapter la
  ofrece.

El bucket privado de staging, sus secrets Railway, `MEDIA_DISK=media_s3`, probe
con URL temporal y persistencia tras redeploy ya fueron validados para cerrar
7F.2B. Producción sigue sin configurar y debe disponer de bucket/namespace y
credenciales propios. 7F.2C es el primer consumidor: los logos de Sponsor se
sirven por ruta Laravel estable y redirect prefirmado corto. El modo local usa
`MEDIA_LOCAL_ROOT` opcional, ficheros privados `0640`, directorios `0750` y una
ubicación Nginx `internal`; el proceso Nginx debe pertenecer al grupo lector.
No usar `storage:link` ni persistir URLs firmadas.

7F.2D reutiliza la misma infraestructura para la foto privada de `User`. El
backend sólo acepta keys `avatars/<uuid>.(jpg|png|webp)` y entrega la ruta
propia autenticada. En `media_s3`, Laravel lee el objeto privado mediante
stream y devuelve `200 image/*` sin `Location` ni URL prefirmada; en local, el
salto Nginx `internal` conserva el valor
`Access-Control-Allow-Origin` que Laravel ya resolvió contra su allowlist; no
refleja un origen no autorizado. Con la sesión por cookies debe conservar también
`Access-Control-Allow-Credentials`, como hacen desarrollo, E2E y, desde 6.D-G3,
aceptación. La plantilla de producción no lo hace: habría que añadirlo antes de
usar `media_local` en ella.

**G2-P3, sin evidencia específica en producción.** El
[despliegue de notificaciones](#ejecución-del-28-de-diciembre-de-2026) tiene la aceptación funcional
general de Roberto, pero no consta el resultado de estas comprobaciones. Siguen siendo recomendables
y no bloquean el cierre. En cada entorno aplicable:

- el `MEDIA_DISK` efectivo: `media_local` en aceptación, `media_s3` en staging y producción;
- foto y variante con sesión desde el frontend, y sus cabeceras finales de privacidad y CORS;
- que un origen ajeno no recibe cabeceras CORS que lo autoricen;
- que `/_private-media/` no es accesible directamente.

Antes de promover 7F.2D se debe auditar, sin modificar ni sembrar datos, si
existen referencias anteriores:

```sql
SELECT id, profile_photo_path
FROM users
WHERE profile_photo_path IS NOT NULL;
```

Un valor fuera del prefijo/formato aprobado se trata como ausencia: no se
sirve ni se intenta borrar automáticamente.

No se introduce Redis ni worker: los flujos actuales no despachan jobs y las
notificaciones controladas soportan ejecución síncrona. Un worker futuro debe
tener supervisión, reintentos, failed jobs y runbook antes de cambiar
`QUEUE_CONNECTION`.

## CORS, autenticación, sesiones y cabeceras

El frontend de producción usa la cookie de sesión SPA y el Bearer legacy está
retirado por defecto (5.7-J CLOSED / PASS, ADR-061), según "Sesión SPA y Bearer
legacy retirado". `statefulApi()` no se habilita
nunca de forma global; el panel Blade usa su propia sesión. Por ello:

- CORS afecta sólo `api/*`;
- se permite un origen exacto por entorno;
- `supports_credentials` es `true` con `SPA_SESSION_AUTH_ENABLED=true` (estado
  normal de staging y producción) y `false` si esa capacidad se apaga; no hay wildcard;
- `Authorization`, `Accept`, `Content-Type`, `X-CSRF-TOKEN` y
  `X-Galotxas-Auth-Mode` están allowlisted;
- el redirect de `www` evita necesitarlo como origen API; sólo se añadirá si
  una prueba real demuestra una ventana técnica previa al redirect;
- los contratos existentes `401`, `403` y `419` no cambian;
- Blade requiere cookie `Secure`, `HttpOnly`, `SameSite=lax` y sesión DB.

### Sesión SPA y Bearer legacy retirado (5.7-J, CLOSED / PASS)

**Estado operativo normal** de staging y producción (sin secretos):

```
SPA_SESSION_AUTH_ENABLED=true
SPA_SESSION_COOKIE=galotxas-spa-session
LEGACY_BEARER_ISSUANCE_ENABLED=false
LEGACY_BEARER_ACCEPTANCE_ENABLED=false
```

Los gates Bearer son fail-closed: sólo el booleano exacto `true` abre cada uno.
`false/false` es el estado normal y por defecto; `false/true` (parada de emisión
con aceptación aún abierta) y `true/true` (break-glass) son estados
excepcionales y controlados, no valores de despliegue por defecto; `true/false`
es inválido y `deploy:check` lo rechaza. Producción, con funcionalidades públicas
activas, ejecuta `php artisan deploy:check --allow-live-features` cuando
corresponda. Con el flag SPA activo, `deploy:check` exige: CORS con credenciales y
origen exacto, cookie SPA distinta de la de Blade, `Secure`, `HttpOnly`,
`SameSite=lax`, `SESSION_DOMAIN` sin definir (cookie host-only en el host de la
API) y frontend/API en el mismo dominio registrable (heurística simple de dos
etiquetas). Valores previstos: local `APP_URL=http://localhost:8080`,
`FRONTEND_URL=http://localhost:5173`; staging
`https://api-staging.galotxesmonover.es` /
`https://staging.galotxesmonover.es`; producción
`https://api.galotxesmonover.es` / `https://galotxesmonover.es`;
`CORS_ALLOWED_ORIGINS` igual a `FRONTEND_URL`.

Comandos de PAT legacy (sólo se ejecutan por decisión del operador):

```bash
php artisan auth:legacy-pat-report [--since=2026-10-03T14:54:46Z]   # sólo lectura, agregados
php artisan auth:purge-legacy-pats                                  # dry-run por defecto
php artisan auth:purge-legacy-pats --confirm=PURGE-LEGACY-PATS      # eliminación confirmada
```

La purga exige emisión y aceptación como booleanos estrictos `false` (si no, se
niega), la confirmación exacta y sensible a mayúsculas, elimina sólo filas con
`tokenable_type` `App\Models\User` en bloques acotados, conserva otros tipos,
usuarios y sesiones y puede repetirse tras un fallo parcial.

No se recomienda el rollback ordinario devolviendo el frontend a un Bearer
anterior a J3. Si alguna vez se reabre deliberadamente la compatibilidad Bearer,
es una decisión explícita del operador (break-glass) que exige ambos gates en
`true`; los PAT ya purgados no regresan y, si se usa la emisión legacy, se
crearían PAT nuevos.

#### Rollout histórico de J3/J4 (no es el procedimiento operativo vigente)

J2 añadió al backend una sesión de primera parte para la SPA y J3 la consume
desde React (CLOSED / PASS en staging y producción, commit funcional `526cf7f`).
J4 retiró el Bearer legacy (commits `ee6331f`, `4f81553`, `59a4cac`, `5a72a60`,
`bfeac1f`); la evidencia está en `05-testing.md`. Lo que sigue es el registro
histórico del rollout de J3, con el estado que era cierto entonces
(`SPA_SESSION_AUTH_ENABLED=false` inicial y Bearer aceptado en transición).

Rollout de producción de J3 (ejecutado y aceptado; commit final `f7408d5`):

1. Producción ejecutaba el backend J2 con `SPA_SESSION_AUTH_ENABLED=false`.
2. Activar `SPA_SESSION_AUTH_ENABLED=true` y ejecutar `deploy:check`.
3. Verificar que el frontend de producción anterior sigue funcionando con Bearer.
4. Desplegar el frontend J3.
5. Verificar: navegación pública anónima, login, recarga, zona protegida,
   una mutación, logout, registro con perfil, restablecimiento de contraseña y
   la inscripción de Escuela anónima y autenticada.
6. Entonces el backend seguía aceptando Bearer legacy durante la transición J3/J4 (compatibilidad de rollback y de clientes que aún tuvieran un PAT). Una pestaña antigua ya abierta **no** tiene garantizada la continuidad: la limpieza de migración de J3 elimina el `localStorage.token` compartido por todas las pestañas del mismo origen, de modo que si otra pestaña carga J3 la antigua puede perder su token y pedir un nuevo inicio de sesión. Es aceptable e intencionado.
7. La limpieza y retirada de los PAT legacy se resolvió después en J4.

Evidencia de producción (PASS, sin incidencias): backend J2 `84f8b50` promovido antes de forma independiente; con el flag activo `GET /auth/csrf` respondió 200 con `Access-Control-Allow-Origin` exacto, `Access-Control-Allow-Credentials: true` y cookie `galotxas-spa-session` Secure, HttpOnly, SameSite=Lax, Path=/, sin Domain y `Max-Age=7200`; el frontend Bearer anterior se verificó antes y después de activar el flag; Railway SUCCESS y Vercel READY sobre `f7408d56c5f03b497dfe8179a06da846f0ad6655`; smoke manual real de navegación pública, login, Ctrl+F5, zona protegida, mutación reversible, ausencia de `localStorage.token`/`user`, logout, redirección de `/player` y nuevo login. `SCHOOL_ENROLLMENT_ENABLED` sigue en `false` en producción, por lo que no se probó allí la inscripción de Escuela (aceptada en staging).

Rollback histórico de J3 (ya no es el camino normal, ver ADR-061):

1. Devolver primero el frontend (Vercel) a la versión Bearer anterior.
2. Verificar que el frontend anterior funciona.
3. Sólo entonces, si se desea, poner `SPA_SESSION_AUTH_ENABLED=false`.

No apagar el flag mientras el frontend J3 siga activo: un cliente J3 que declara
modo sesión debe fallar cerrado (`403`) y no degradarse en silencio a anónimo.
(Entonces) Bearer seguía válido en el backend durante todo el proceso.

El bucket privado de `media-staging` mantiene CORS de lectura limitado a
`GET`/`HEAD` y al origen exacto `https://staging.galotxesmonover.es`;
producción usará exclusivamente `https://galotxesmonover.es`. La lectura del
avatar ya no depende de ese CORS porque el navegador recibe el binario desde la
API. No añadir `Origin: null`, no usar `*`, no habilitar `PUT` directo y no
configurar credenciales desde el repositorio. Los recursos públicos que usan
redirect prefirmado, como Sponsor, conservan su estrategia actual.

Backend y frontend emiten una base prudente de cabeceras:
`X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`,
`Referrer-Policy: strict-origin-when-cross-origin` y una
`Permissions-Policy` que desactiva cámara, geolocalización y micrófono. No se
añade CSP sin inventariar todos los recursos. HSTS se aplaza hasta verificar
HTTPS real; no se solicita preload.

## Salud, readiness y cachés

`GET /up` devuelve sólo `200`, texto `OK`, `no-store` y cabeceras prudentes. No
abre sesión ni consulta DB y no expone Laravel, motor, entorno, paths o stack.
Railway lo usa exclusivamente como liveness de despliegue; su healthcheck no
sustituye monitorización continua.

La readiness detallada es de consola:

```bash
php artisan deploy:check
```

Es read-only, no imprime valores sensibles y devuelve estado distinto de cero
si fallan entorno/debug/clave, HTTPS, MariaDB o conexión, migraciones, CORS,
sesión, proxy, caché, cola, logs, filesystem, flags o scheduler. En la primera
publicación exige todos los flujos sensibles apagados. Para una activación
posterior controlada:

```bash
php artisan deploy:check --allow-live-features
```

Ese modo comprueba dependencias de Contacto, Escuela, identidad y SMTP cuando
corresponde; no activa nada. La indexación pertenece al build frontend y se
valida con `npm run deploy:check`.

Compatibilidad de release:

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

Se ejecutan al iniciar la imagen. Para diagnóstico manual se puede limpiar y
reconstruir la caché de aplicación, pero no se debe ocultar una variable
incorrecta reiniciando sin corregirla.

## Base de datos, migraciones y primer administrador

La estrategia es incremental y forward-only. El despliegue no migra por sí
solo. *(Nota operativa: Sponsors y News confirmaron en staging que un deploy
exitoso no ejecuta migraciones, y éstas deben verificarse/aplicarse
explícitamente con los comandos inferiores).* En una DB vacía o una release con cambios:

1. ejecutar los dos preflight con flags cerradas; antes de la primera
   migración el backend puede bloquear exclusivamente por repositorio o
   migraciones pendientes, y cualquier otro bloqueo detiene la operación;
2. completar el gate predeploy de snapshot nativo, dump lógico y media cuando
   ya exista información;
3. activar maintenance sólo si la migración o compatibilidad lo exige;
4. ejecutar `php artisan migrate:status`;
5. revisar la lista exacta;
6. ejecutar las migraciones aprobadas desde la release nueva: normalmente
   `php artisan migrate --force`; **5.7-F en legacy requiere el rollout selectivo
   por `--path` descrito debajo, no una ejecución general a ciegas**;
7. repetir `migrate:status` y `deploy:check`;
8. comprobar `/up`, API y smoke;
9. retirar maintenance si se activó.

No se usa `migrate:fresh`, `db:wipe`, `migrate:reset`, rollback automático ni
`E2ESmokeSeeder`. `DatabaseSeeder` contiene credenciales/datos de demo y queda
prohibido. Ante un fallo se prefiere corregir hacia delante; restaurar una DB
requiere decisión humana y el runbook de restore.

### 5.7-F — Rollout selectivo de ocupación y metadatos

**CLOSED / PASS — rollout ejecutado con éxito en producción para esta release.**
El procedimiento siguiente se conserva como historial y guía segura reutilizable
para futuros rollouts legacy; no constituye autorización de operaciones remotas.
Se conservan los gates anteriores de preflight, backup/restore, compatibilidad
código/esquema y mantenimiento cuando corresponda; Git y despliegue permanecen
bajo control humano.

El orden de timestamps es F1 `000000` (ocupación), F2 `000001`
(`court_number`), F3 `000002` (`age_group`). Una migración general en legacy
puede intentar F1 antes de disponer de metadatos para regenerar con seguridad
el calendario antiguo. No debilitar F1 para hacer pasar el despliegue.

**Congelación de writers para producción:** F2/F3 son adiciones nullable
compatibles hacia atrás y pueden instalarse selectivamente bajo los gates
operacionales normales. Si la plataforma exige desplegar la nueva release
para ejecutar sus archivos de migración, no exponerla a escrituras ordinarias
de categorías, pistas o competición mientras falte el esquema F2/F3 requerido:
usar mantenimiento o una congelación equivalente explícitamente verificada.
Antes de cualquier regeneración/remediación remota de Liga, y como muy tarde
inmediatamente antes del **preflight FINAL de F1**, congelar los writers de
competición y mantener esa congelación sin interrupción durante cualquier
remediación/regeneración final autorizada, el preflight final, la migración F1
y la verificación de `migrate:status`/esquema. Sólo pueden escribir las
operaciones de remediación expresamente autorizadas; tras ellas se repite el
preflight final bajo la misma congelación. No puede existir un hueco entre
preflight limpio y DDL donde writers legacy o de una release antigua introduzcan
ocupación. Sin mantenimiento completo, el operador debe demostrar explícitamente
que ninguna release antigua ni worker puede seguir escribiendo competición,
que todos los writers activos ejecutan la nueva política global de ocupación
de Venue y que no hay writers externos/manuales activos; en caso contrario,
**STOP y usar mantenimiento**. Mantenimiento por sí solo no detiene workers,
peticiones en curso ni clientes externos: también deben detenerse o drenarse
los writers correspondientes y verificar su congelación efectiva. Las escrituras
normales sólo se reanudan después de verificar F1. Este requisito de seguridad
productiva no acredita ni presupone uso de mantenimiento durante staging.

1. Inspeccionar producción **read-only**, con autorización, y registrar la
   lista exacta de migraciones pendientes, pistas/categorías sin clasificar,
   datos competitivos e historia, duplicados exactos y solapamientos ocupantes.
   No adivinar números a partir del ID/nombre ni edad desde nombre/nivel.
2. Tras los gates operacionales y autorización de esquema, aplicar **sólo F2
   y F3**, en este orden y por path exacto desde el directorio backend:

   ```bash
   php artisan migrate --force --path=database/migrations/2026_09_27_000001_add_court_number_to_venues_table.php
   php artisan migrate --force --path=database/migrations/2026_09_27_000002_add_age_group_to_categories_table.php
   ```

3. Clasificar explícitamente mediante decisión humana las pistas y categorías
   necesarias; ambas migraciones preservan legacy NULL, sin backfill.
   Toda edición de Category exige `age_group`; la legibilidad de NULL no
   acredita que pueda generarse un calendario con metadatos ausentes.
4. Revisar el calendario legacy y blockers F1. Si hay Liga solapada, verificar
   si es exclusivamente fixture `scheduled` sin resultados, informes,
   reprogramaciones, oficialidad histórica ni Copa/estructura dependiente.
   **Si existe historia o resultados, STOP**: obtener una decisión explícita de
   remediación. No borrar, mover, redondear ni desprogramar automáticamente.
5. Desplegar/usar el planificador global sólo con sus precondiciones satisfechas:
   metadatos, pistas permitidas, 2–10 aprobados por categoría, fechas/capacidad
   y seguridad de reemplazo. Cualquier regeneración/remediación remota requiere
   autorización explícita. F4 permite reemplazo completo atómico sin historia;
   no es una reparación individual ni elimina Copa. F1 puede seguir pendiente
   durante esta fase controlada, como en staging.
6. Obtener y registrar **preflight F1 limpio de duplicados exactos y
   solapamientos físicos ocupantes**, con inventarios de inicios no canónicos
   y slots parciales. Sólo participan `scheduled`, `submitted`, `under_review`,
   `validated` con slot completo. Legacy no canónico aislado es diagnóstico,
   no blocker; no se redondea. `postponed`/`cancelled` y NULL/NULL no ocupan.
7. Aplicar F1 por path exacto, después de esos gates:

   ```bash
   php artisan migrate --force --path=database/migrations/2026_09_27_000000_enforce_game_match_venue_occupancy.php
   ```

8. Verificar `migrate:status`, esquema y garantía: `occupancy_guard` STORED
   dependiente del status, UNIQUE `game_matches_venue_occupancy_unique`
   `(venue_id, scheduled_date, occupancy_guard)`, FK preservada y controles
   de disponibilidad aplicativa. Una prueba DB directa de colisión requiere
   autorización explícita y garantía de no persistencia; no ejecutar escrituras
   productivas como si fueran probes read-only.

La aceptación staging aplicó F2/F3 primero, conservó F1 pendiente durante QA,
asignó números de pista por una persona y aplicó F1 en batch 14 tras los cuatro
conteos de preflight en cero. MariaDB rechazó una colisión directa con
SQLSTATE 23000/1062 por el índice nombrado; filas 459/459, DB sin cambios.
El dataset sintético privado `STAGING-F57` se eliminó completamente; se retuvo
la identidad explícita de pistas reales, sin afirmar clasificación de todas
las categorías legacy. Conteos y escenarios: [05-testing.md](05-testing.md#57-f--ocupación-global-y-planificación-producción-pass--closed).

**Ejecución productiva completada:** congelación continua de writers con
mantenimiento Laravel persistido mediante `APP_MAINTENANCE_DRIVER=cache` y
`APP_MAINTENANCE_STORE=database`, conservado por la nueva release tras redeploy.
No había queue worker, schedule worker ni otro proceso writer en el contenedor
backend. Secuencia por paths exactos: F2 (Ran, batch 9) → F3 (Ran, batch 10) →
clasificación humana explícita de pistas/categorías → descarte guardado y
expresamente autorizado de exactamente dos informes legacy de un partido
restablecido a scheduled → regeneración por `GenerateLeagueScheduleService` →
preflight FINAL de F1 con sus cuatro conteos en cero → F1 (Ran, batch 11).
Las precondiciones sin historia se verificaron tras el descarte; esta decisión
puntual no permite borrar historia automáticamente en futuras operaciones.

La auditoría de producción dio 69 rondas y 311 partidos scheduled, sin
colisiones ni incumplimientos de horarios/pistas y conservando los anclajes de
Copa. Esquema generado e índice único verificados; el probe de duplicado dentro
de una transacción revertida fue rechazado con SQLSTATE 23000/1062 por la
constraint nombrada, filas 311/311 y DB sin cambios por el probe. Después se
levantó mantenimiento, la aceptación humana fue PASS y el resultado real se
reintrodujo por el workflow normal. Evidencia operacional detallada y distinta
de la regresión automatizada en [05-testing.md](05-testing.md#57-f--ocupación-global-y-planificación-producción-pass--closed).

**5.7-F CLOSED / PASS; 5.7-J CLOSED / PASS (J1–J4); 5.7-G NEXT**.
Orden restante G → H → D → Q1.

El administrador inicial se crea en la consola privada del backend:

```bash
php artisan admin:create --email=<correo-verificado> --name=<nombre>
```

La contraseña se solicita dos veces sin eco, exige al menos 12 caracteres con
mayúsculas, minúsculas, números y símbolos, no se registra y queda hasheada. El
comando es idempotente para un admin activo y nunca eleva automáticamente una
cuenta normal o inactiva. No existen password ni admin por defecto.

## CMS de producción

CMS vive en MariaDB. Un redeploy de aplicación no borra páginas. No se crea
`cms:export/import` ni un seeder productivo. Después del bootstrap:

1. entrar en Blade por `/admin`;
2. recrear manualmente `nosotros` como borrador;
3. recrear `contacto` como borrador;
4. recrear `federarse` como borrador;
5. recrear `documentos` como borrador;
6. revisar bloques, links y datos contra la fuente aprobada;
7. comparar `/contenidos/*` y las fachadas `/club/*` en staging;
8. publicar una página cada vez tras aprobación;
9. repetir la carga en producción, sin copiar la DB de staging.

La política en capas de MariaDB protege esta persistencia editorial; el bucket
multimedia se recupera por separado. Ningún deploy debe ejecutar un seeder
general.

## Correo y migración del canal anterior

### Auditoría 7G.1A del reset y del runtime

El flujo actual de recuperación está completo a nivel de aplicación, pero no
dispone de un transporte operativo en Railway Hobby:

1. `POST /api/v1/auth/forgot-password` usa `ForgotPasswordRequest`, normaliza
   el correo y valida `required|email`;
2. `AuthController::forgotPassword()` llama al broker `users` mediante
   `Password::sendResetLink()` y devuelve siempre el mismo `200` para una
   cuenta existente o inexistente;
3. `User` no sobrescribe la notificación: usa
   `Illuminate\Auth\Notifications\ResetPassword`, canal `mail`, sin
   `ShouldQueue` y, por tanto, envío síncrono;
4. `AppServiceProvider` construye
   `FRONTEND_URL/reset-password?token=...&email=...`;
5. el broker guarda en `password_reset_tokens` un hash del token, sustituye el
   anterior para el mismo correo, expira a los 60 minutos y limita la emisión
   de otro token durante 60 segundos;
6. las dos rutas de password comparten además `throttle:auth.password`, cinco
   peticiones por minuto para la clave correo normalizado más IP;
7. `POST /api/v1/auth/reset-password` valida token, correo, contraseña mínima
   de ocho caracteres y confirmación; el broker comprueba usuario/token,
   persiste la contraseña mediante el cast `hashed`, rota `remember_token`,
   elimina el token y emite `PasswordReset`;
8. desde 5.7-J J1, un reset exitoso revoca todos los personal access tokens y las
   filas de `sessions` del usuario (ADR-058); un reset inválido o caducado no revoca nada.

La cobertura existente comprueba respuesta genérica y ausencia de notificación
para un correo desconocido, generación de la notificación estándar, reset
válido, login posterior, token inválido, confirmación y los dos límites HTTP.
No comprueba todavía la URL exacta del mensaje, token expirado, rechazo de
reutilización, contenido/idioma del correo, fallo del transporte ni que el
preflight exija correo aunque las flags opcionales estén cerradas. Tampoco hay
un test React dedicado a `/reset-password`; el smoke E2E sólo visita
`/forgot-password`.

El controlador ignora deliberadamente los estados `INVALID_USER` y
`RESET_THROTTLED`, preservando la respuesta genérica. Una excepción del
transporte, en cambio, se propaga hoy sólo para una cuenta existente y podría
producir un `500` diferenciable; además, el token ya creado queda sujeto al
throttle del broker. La implementación debe fijar y probar una política de
fallo no enumerable, observable mediante logs saneados y sin token, API key o
correo completo.

El mailer `log` tampoco es un baseline seguro para una ruta de reset accesible:
`LogTransport` serializa el mensaje completo a nivel `debug`, incluido el
correo y la URL con token. Staging deberá usar `array` mientras no esté abierta
la ventana Resend y deberá comprobarse que no conserva trazas anteriores con
tokens. Esta auditoría no limpia logs ni modifica el entorno desplegado.

### Transports realmente disponibles antes de 7G.1A

`config/mail.php` enumera más drivers de los que las dependencias instaladas
permiten usar. El inventario de `composer.lock`, clases cargables y la imagen
Alpine de producción da este resultado:

| Transport | Estado real del repositorio |
|---|---|
| `smtp` | Disponible mediante `symfony/mailer`, pero Railway Free/Trial/Hobby bloquea SMTP saliente. |
| `log` y `array` | Disponibles y no entregan correo real. `log` vuelca mensaje y token de reset, por lo que no es seguro para staging; PHPUnit usa `array`, que no escribe el mensaje al log. |
| `sendmail` | La clase Symfony y la entrada de configuración existen, pero la imagen no instala `/usr/sbin/sendmail`; no es operativo. |
| `ses` | El SDK AWS está instalado transitivamente por Flysystem S3 y hay configuración base, pero no existe contrato de credenciales/identidad SES ni evidencia operativa. No se debe convertir una dependencia transitiva en decisión de infraestructura implícita. |
| `resend` | Existen las entradas en `mail.php` y `services.php`; falta `resend/resend-php`, por lo que todavía no es cargable. |
| `postmark` | Existen las entradas de configuración; faltan `symfony/postmark-mailer` y `symfony/http-client`. |
| `mailgun` | Faltan entrada propia en `mailers`, configuración de servicio y `symfony/mailgun-mailer`/`symfony/http-client`. |
| SendGrid | No existe transport, configuración ni SDK. Requeriría `sendgrid/sendgrid` y adaptación propia al canal Mail de Laravel. |
| `failover` / `roundrobin` | La composición está presente, pero no crea capacidad nueva: `failover` termina en `log` si SMTP falla y `roundrobin` referencia Postmark no instalado. Ninguna acredita entrega. |

### Decisión 7G.1A: Resend por API HTTPS

Railway exige servicios transaccionales por API HTTPS en Free, Trial y Hobby y
[señala Resend como opción recomendada](https://docs.railway.com/networking/outbound-networking#email-delivery).
Laravel 12 ofrece un
[transport oficial de Resend](https://laravel.com/docs/12.x/mail#resend-driver)
con una única dependencia, `resend/resend-php`. Frente a las alternativas:

| Opción | Integración y prueba | Coste orientativo auditado | Decisión |
|---|---|---|---|
| **Resend** | Transport oficial Laravel; el repo ya tiene mailer y `RESEND_API_KEY`. Permite key sólo de envío restringida al dominio, SPF/DKIM y destinatarios de prueba. No tiene sandbox de producción: `resend.dev` sólo entrega al propietario hasta verificar dominio. | Free: 3.000 mensajes/mes y 100/día; Pro desde 20 USD/mes. | **Seleccionada** por cambio mínimo, seguridad de credencial, ausencia de aprobación productiva y rollback simple al mailer anterior. |
| **Postmark** | Transport oficial Laravel con dos paquetes; sandbox black-hole, token de test y streams transaccionales. | Free de desarrollo: 100 mensajes/mes sin caducidad; Basic desde 15 USD/mes. | **Alternativa** si la prueba de entrega/operación de Resend no supera el gate. |
| Mailgun | Transport oficial Laravel con dos paquetes y nueva configuración; sandbox limitado a destinatarios autorizados y test mode. | Free: 100/día; Basic desde 15 USD/mes. | Válida, pero añade más configuración que Resend y no mejora el ajuste actual. |
| SendGrid | API HTTPS y SDK PHP oficial, pero Laravel 12 no aporta un transport SendGrid nativo. | Trial: 100/día durante 60 días; Essentials desde 19,95 USD/mes. | Descartada para este P0 por adaptación propia, mayor lock-in y coste de mantenimiento. |

Fuentes de precio y pruebas consultadas el 23-08-2026:
[Resend](https://resend.com/docs/knowledge-base/what-is-resend-pricing),
[Postmark](https://postmarkapp.com/pricing),
[Mailgun](https://www.mailgun.com/pricing/) y
[SendGrid](https://www.twilio.com/en-us/products/email-api/pricing). El precio
no sustituye la prueba de alta, dominio, entrega y condiciones aplicables a la
cuenta real.

La selección no es irreversible: queda condicionada a la prueba de staging.
No se ha creado cuenta, instalado paquete, cambiado DNS, cargado secret ni
enviado correo en 7G.1A. Si Resend no supera el gate, Postmark puede sustituirlo
sin cambiar el broker, los endpoints, la notificación o el frontend.

### Contrato propuesto para la implementación

Variables no secretas comunes:

```text
MAIL_MAILER=resend
MAIL_FROM_ADDRESS=notificaciones@galotxesmonover.es
MAIL_FROM_NAME="Club Galotxes Monòver"
FRONTEND_URL=<origen HTTPS exacto del frontend del entorno>
```

Secret por entorno, almacenado sólo en el panel de Railway:

```text
RESEND_API_KEY=<key distinta por entorno, sending-only y restringida al dominio>
```

`MAIL_SCHEME`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME` y `MAIL_PASSWORD` no
forman parte del contrato Resend. Staging usará `MAIL_MAILER=array` fuera de la
ventana controlada; durante el gate usará `resend`, una key propia, un
remitente aprobado del dominio verificado y sólo buzones controlados. Producción
usará otra key y el remitente institucional. Las DNS exactas serán únicamente
las generadas para el dominio real, con revisión para preservar MX y acreditar
SPF, DKIM y DMARC; no se inventan registros en el repositorio.

Contacto continúa con `CONTACT_FORM_ENABLED=false` y
`CONTACT_NOTIFICATION_ENABLED=false`. Cuando se autorice, su override
`CONTACT_NOTIFICATION_MAILER` deberá ser `resend` o quedar vacío para heredar
el default. Escuela no tiene correo propio de confirmación: sólo el flujo
opcional de identidad de menores usa el mailer por defecto, y sus dos flags
siguen cerradas.

### Implementación local 7G.1B y gates históricos

7G.1B completa localmente los seis primeros pasos: fija
`resend/resend-php` 1.10.0, configura los ejemplos seguros, sustituye el
contrato SMTP del preflight, mantiene el `200` no enumerable ante fallo,
invalida el token no entregado, registra sólo un `failure_code` saneado y
cubre URL, tokens, expiración, reutilización, límites, transport y preflight.
El transport oficial se carga sin envío y la suite completa pasa sobre
MariaDB aislada. Staging usa `MAIL_MAILER=array` fuera de la ventana Resend y
producción no acepta `array` mientras el reset forme parte del MVP.

Al cerrar 7G.1B quedaban dos gates manuales:

1. en staging, solicitar un reset para una cuenta controlada, acreditar API
   HTTPS, aceptación y entrega, From, enlace al frontend de staging, reset,
   login nuevo, invalidez del token usado y logs saneados; probar también el
   fallo/revocación de key sin enumerar cuentas;
2. en producción, ejecutar un único smoke no destructivo con cuenta controlada,
   rotación aprobada y revisión de proveedor/logs.

En aquel bloque no se creó cuenta, cargó secret, cambió DNS, verificó dominio,
modificó Railway ni envió correo real. La integración estaba validada sólo
localmente y el P0 permanecía abierto. Ambos gates se completaron después: la
infraestructura productiva quedó acreditada y el reset real mediante Resend
superó el smoke 7G.6.

### Contrato SMTP anterior, ahora bloqueado

El contrato de 7F.1 usaba Laravel Mail estándar con SMTP DonDominio en puerto
587 y STARTTLS. Se conserva aquí como referencia de rollback para un entorno
que permita SMTP, pero **no es ejecutable en Railway Hobby** ni es el contrato
seleccionado para cerrar el P0:

```text
MAIL_MAILER=smtp
MAIL_SCHEME=smtp
MAIL_HOST=smtp.dondominio.com
MAIL_PORT=587
MAIL_USERNAME=notificaciones@galotxesmonover.es
MAIL_PASSWORD=<secret de Railway>
MAIL_FROM_ADDRESS=notificaciones@galotxesmonover.es
MAIL_FROM_NAME="Club Galotxes Monòver"
```

Buzones y aliases previstos:

- `info@galotxesmonover.es` y `notificaciones@galotxesmonover.es` son buzones;
- `privacidad@galotxesmonover.es` y `escuela@galotxesmonover.es` redirigen a
  `info@galotxesmonover.es`;
- Contacto notifica a `info@`, usa `notificaciones@` como From y el email
  validado del solicitante sólo como Reply-To;
- mensajes a usuarios deben usar el canal institucional apropiado como
  Reply-To, nunca un dato del payload sin validar.

El correo anterior aparece en cuatro clases:

| Clase | Archivos | Tratamiento |
|---|---|---|
| Legal vigente | `legal/aviso-legal.md`, `legal/privacidad.md` y cuatro avisos en `legal/notices/` | No cambiar hasta confirmar buzones/aliases; después, nueva versión legal explícita |
| Proyecciones generadas | JSON Legal de frontend/backend | No editar; regenerar sólo desde Legal versionado |
| Runtime derivado | `seoMetadata.js` y plantilla de confirmación de identidad | Cambiar coordinadamente con la versión legal, no antes |
| Tests, borradores y auditoría histórica | `SeoProvider.test.jsx`, `docs/legal-drafts/`, docs 16 y 20 | Ajustar test al contrato futuro; conservar historia cuando corresponda |

Por tanto, 7F.1 no sustituye `clubgalotxesmonover@hotmail.com`. Primero se
crean buzones/aliases, se prueban recepción, envío, Reply-To, SPF/DKIM/DMARC y
rebotes; después revisión humana aprueba migrar general a `info@`, derechos a
`privacidad@` y Escuela a `escuela@`, con bump de versión y recompilación
determinista de Legal.

## Contacto, Escuela e identidad de menores

En el primer despliegue los tres frentes están apagados. Tras implementar y
probar el correo HTTPS seleccionado y cargar datos reales se activan de uno en
uno:

1. Contacto: aviso vigente, destinatario, persistencia, antispam, From,
   Reply-To, envío y reintento en staging; activar primero formulario y decidir
   separadamente la notificación;
2. Escuela: crear programa, presentación, proceso, ubicación activa, contacto
   privado válido, nivel público, horario y ubicación; validar `unavailable →
   closed → open` antes de activar la flag;
3. identidad de menores: probar token, expiración, confirmación, revisión,
   vinculación, conformidad 14–17, revocación y notificación; activar
   autorización y después notificación.

Ningún flag frontend decide estas reglas. `deploy:check
--allow-live-features` debe pasar antes y después de cada cambio.

## Scheduler y comandos de purga

7F.1 no registra cron. Estos comandos existen y permanecen manuales:

```bash
php artisan contact:purge-abuse-hashes --dry-run
php artisan contact:purge-expired --dry-run
php artisan school:purge-expired --dry-run
```

Frecuencia candidata una vez activados los flujos: revisión diaria, porque
los comandos son idempotentes y se basan en fechas. Antes de programar:

1. confirmar flags y políticas vigentes;
2. tomar/revisar el backup;
3. ejecutar `--dry-run` y registrar sólo conteos;
4. revisar holds y vencimientos desde Blade;
5. ejecutar manualmente sin `--dry-run`;
6. repetir dry-run y validar conteos/errores;
7. ensayar en staging;
8. sólo entonces crear un proceso Railway separado y activar
   `DEPLOYMENT_SCHEDULER_ENABLED` en otro bloque.

No se registran PII, tokens, `Authorization`, credenciales SMTP ni payloads de
formularios. Railway recibe logs de aplicación por `stderr`; Vercel sólo debe
registrar la entrega estática. Los fallos de mail conservan códigos
sanitizados, no destinatarios ni cuerpos completos.

### Limpieza manual de notificaciones

**Objetivo aprobado: seis meses desde la creación (J2).** Limpieza manual, una vez al mes, por el
administrador responsable. El comando no tiene plazo por defecto y no se programa. Todavía no se ha ejecutado en
ningún entorno persistente. En producción, activa desde el 28/12/2026, no habrá nada que eliminar
hasta después del 28 de junio de 2027: la primera limpieza útil es la de julio.

```bash
# [API] en la consola de backend-production
php artisan notifications:purge --before=AAAA-MM-DD                                 # simulacro
php artisan notifications:purge --before=AAAA-MM-DD --confirm=PURGE-NOTIFICATIONS   # eliminación
```

Elimina las notificaciones creadas antes de las 00:00 UTC de ese día, **leídas o no**, y
solo muestra recuentos.

1. **Elegir la fecha.** El mismo día de seis meses antes: el 5 de julio de 2027,
   `--before=2027-01-05`. Hacerlo entre los días 1 y 28 evita fechas inexistentes. Escribirla a
   mano, sin calcularla con otro comando.
2. **Comprobar la copia.** El último backup automático debe haber terminado correctamente.
3. **Simular.** Comprobar el límite que muestra y anotar el total y las no leídas. Si es cero, terminar.
4. **Confirmar.** El administrador responsable revisa los recuentos y repite la orden
   con `--confirm`, con la misma fecha.
5. **Verificar.** Las eliminadas deben coincidir con las previstas, y un nuevo simulacro debe dar cero.
6. **Registrar** fecha, límite, recuentos y quién lo ejecutó, sin datos personales.

Un recuento inesperado detiene el procedimiento antes de confirmar. Borra por lotes: si se
interrumpe, se puede repetir. No necesita mantenimiento.

- **Datos activos:** con una limpieza mensual, un aviso dura entre seis y unos siete meses. Si se omite
  una, más. La [política de privacidad](../legal/privacidad.md) lo indica.
- **Copias de seguridad:** el job conserva 14 diarias, 8 semanales y 12 mensuales, según sus valores por
  defecto y el [contrato vigente](#job-externo-de-backup-en-producción). Lo eliminado puede seguir en ellas
  hasta unos doce meses. No se ha comprobado si producción cambia esos valores con variables propias; hay
  que mirarlo en el servicio `backup-production`. Una copia protegida a mano no caduca sola.
- **Tras restaurar una copia,** y antes de reabrir, reaplicar las supresiones posteriores a su fecha: la
  última limpieza, con simulacro y confirmación, las cuentas eliminadas o desactivadas, las autorizaciones de
  identidad retiradas y las oposiciones atendidas. La copia no las contiene. Para poder hacerlo, el Club
  debe anotarlas fuera de la base de datos con fecha e identificador interno, sin más datos.
- **`club_update_views` no se purga.** Tiene una fila por cuenta, se conserva mientras exista la
  cuenta y se elimina con ella.

Purgar también elimina la protección contra duplicados de esos avisos
([límites](43-notifications-strategy.md#1216-implementación-de-6d3-b)).

## Runbook DNS

No se modifica DNS durante 7F.1. Cuando existan los proyectos:

1. anotar TTL y exportar/capturar la zona actual;
2. copiar exactamente el target que Vercel muestre para el apex;
3. conectar `www` a Vercel y comprobar el redirect permanente al apex;
4. copiar exactamente el target que Railway muestre para `api`;
5. conservar todos los MX de DonDominio al cambiar registros web;
6. configurar SPF según el valor exacto de DonDominio, sin duplicar políticas;
7. habilitar DKIM si DonDominio proporciona selector y valor;
8. publicar DMARC inicialmente en modo de observación según revisión humana;
9. bajar TTL antes de la ventana sólo si se ha planificado y restaurarlo
   después;
10. comprobar resolución, HTTPS, MX, recepción y envío antes de activar flags.

No se inventan IP, CNAME, MX, selector DKIM ni política SPF: se copian del
panel vigente de cada proveedor.

## Capacidades vigentes de Railway para recuperación

Consulta realizada el **2026-08-24** sobre documentación oficial:

- [Backups de volúmenes](https://docs.railway.com/volumes/backups);
- [límites y caveats de volúmenes](https://docs.railway.com/volumes/reference);
- [precios](https://docs.railway.com/pricing);
- [Image Auto Updates](https://docs.railway.com/deployments/image-auto-updates);
- [Storage Buckets](https://docs.railway.com/storage-buckets).

**CORRECCIÓN 2026-08-24:** La verificación operativa demuestra que Railway restringe los backups nativos y PITR al plan Pro (`maxBackupsCount = 0`). La documentación pública era ambigua. Esta restricción cierra la posibilidad de utilizar backups nativos o snapshots en el plan Hobby. El MVP dependerá íntegramente de la recuperación mediante dump lógico portable.

Contrato de Railway verificado para este workspace Hobby:

1. La interfaz indica: "Backups and point-in-time recovery (PITR) are only available for customers on the Pro plan."
2. El límite efectivo del workspace es `maxBackupsCount = 0`.
3. Por tanto, no se pueden crear backups nativos (ni manuales, ni programados) para volúmenes en el plan Hobby.
4. Cualquier mención a `snapshot` o restore nativo dentro del entorno Hobby queda descartada para este proyecto.

## Arquitectura recuperable de Galotxas

Un snapshot del volumen MariaDB no es un backup completo del sistema:

| Capa | Incluye | No incluye / observaciones |
|---|---|---|
| MariaDB | Usuarios, players y tokens; Temporadas, Campeonatos, Categorías, equipos, inscripciones, partidos, resultados y rankings derivados; CMS, bloques y navegación; metadatos de Noticias y Sponsors; Escuela, contacto y autorizaciones; sesiones, password resets, caché y tablas de jobs. | Sólo conserva las object keys de media, no los binarios. Restaurar también puede reintroducir sesiones, tokens o caché antiguos y exige una decisión explícita de invalidación/limpieza antes del cutover. |
| Bucket privado `media_s3` | Avatares, logos de Sponsors, portadas de Noticias, imágenes interiores de Noticias (desde N1) y portadas de Temporadas, Campeonatos y Categorías. | Es independiente del volumen MariaDB. Railway Buckets no ofrece actualmente snapshots/backups, object versioning, object lock ni lifecycle; la ventana de dos días para recuperar un bucket eliminado no recupera un objeto borrado individualmente. |
| Git y configuración de plataforma | Git conserva código, migraciones, `knowledge/`, `legal/`, docs y ejemplos de configuración sin secrets. | Variables reales, secrets, DNS y ajustes de Vercel/Railway requieren inventario operativo separado y no deben copiarse a Git ni al dump. |

La imagen productiva del backend no instala `mariadb-dump`. El dump lógico no
puede darse por disponible dentro del contenedor Laravel. La automatización
versionada usa una imagen efímera separada en `backend/backup/`, con cliente
MariaDB 11.4, restic y rclone, y mantiene las credenciales fuera de argumentos
y logs. El job no forma parte del runtime web ni restaura automáticamente.

### Job externo de backup en producción

La prueba manual de producción acreditó un snapshot restic cifrado con dump y
media, restauración aislada, SHA-256 idéntico para el dump, importación en una
MariaDB 11.4 efímera y `restic check` sin errores. Sobre esa evidencia se
versionó un job no interactivo, desplegado y programado durante 7G.3 en el
servicio Railway `backup-production` ([registro](06-roadmap.md)), con el
siguiente contrato:

- ejecución por defecto: `/usr/local/bin/galotxas-backup backup`;
- comprobación sin snapshot nuevo: `/usr/local/bin/galotxas-backup check`;
- configuración rclone, cliente MariaDB y password-file restic temporales con
  permisos `0600` y limpieza mediante `trap` en éxito, error o señal;
- dump con transacción única, rutinas, triggers, eventos y binarios seguros;
- copia completa del bucket privado, admitiendo inventario vacío;
- manifiesto técnico sin credenciales con fecha UTC, tamaños, recuento de
  media y SHA-256 del dump;
- snapshot y retención con agrupación estable `host,tags`, además de filtros
  por ese host/tag, para que los paths temporales aleatorios formen un único
  conjunto automatizado de 14 diarios, 8 semanales y 12 mensuales;
- `forget --prune` únicamente después de crear el snapshot y fallo observable
  si la retención no concluye;
- el snapshot manual `7G.3-pre-migration` conserva host/tag distintos y queda
  fuera de la selección y retención del job automatizado;
- ninguna operación de restore contra producción.

Los nombres y defaults no sensibles están inventariados en
`backend/backup/.env.example`. Credenciales DB de backup, S3, OAuth de Google y
password restic se cargan exclusivamente como secrets/references del servicio
efímero. 7G.3 registró el despliegue, las referencias, la programación en cron
UTC, las alertas y el primer backup supervisado.

El 2026-12-23 se comprobó que el repositorio contenía snapshots diarios de
producción entre el 19 y el 23 de diciembre, en torno a las 04:00 CET. La
expresión cron exacta no está registrada aquí y debe consultarse en Railway.
Ese día se recuperaron y verificaron en local el dump y el manifiesto de un
snapshot, sin importarlos en MariaDB
([G0.5c.1](05-testing.md#g05c1--recuperación-verificada-del-backup-de-producción)).

La aplicación OAuth propia `Galotxas Backup` pasó de Testing a `In production`
durante 7G.3, con acceso limitado al scope `drive.file`. El paso resolvía la
[caducidad a los siete días](https://developers.google.com/identity/protocols/oauth2#expiration)
de los refresh tokens emitidos en Testing. La configuración de Rclone de cada
equipo de recuperación tiene su propia autorización: si falla, se reautentica
en ese equipo, sin deducir de ello un fallo del job de Railway.

## Estrategia de backup en capas

La combinación mínima propuesta para el MVP es:

### Capa 1 — (Descartada) snapshot nativo del volumen MariaDB

- (No aplicable) Railway Hobby restringe esta capacidad al plan Pro.
- La exigencia de "snapshot nativo predeploy" queda eliminada.

- activar schedules Daily, Weekly y Monthly con la retención propia de Railway;
- crear un backup manual inmediatamente antes de cualquier migración con
  esquema o intervención destructiva, comprobando antes el límite del 50 %;
- registrar entorno, volumen, timestamp, estado completo y tamaño, sin datos o
  credenciales;
- conservar el snapshot como recuperación rápida dentro del mismo project y
  environment, no como copia portable ni como único backup.

### Capa 2 — dump lógico MariaDB portable

- generar diariamente un dump consistente con cliente 11.4 verificado,
  transacción única para tablas transaccionales, triggers, rutinas, eventos y
  binarios seguros;
- comprobar exit code y salida no vacía, comprimir, validar el archivo
  comprimido y generar SHA-256;
- cifrar antes de abandonar Railway y copiar a almacenamiento restringido
  fuera del servicio y del proyecto productivo;
- conservar, como propuesta inicial, 30 copias diarias y tres cierres
  mensuales; eliminar una copia sólo después de acreditar otra reciente;
- alertar por ausencia, fallo, checksum, crecimiento anómalo o falta de espacio.

### Capa 3 — copia independiente de media

- inventariar diariamente las keys referenciadas por MariaDB y los objetos del
  bucket, sin publicar nombres, URLs firmadas ni PII;
- copiar los objetos a un destino independiente con versionado o namespaces
  fechados y retención mínima de 30 días; Railway Buckets no puede aportar por
  sí mismo ese versionado o lifecycle;
- conservar tamaño y SHA-256 cuando la herramienta pueda calcularlo; no tratar
  el ETag de un multipart como checksum criptográfico;
- ensayar la recuperación de al menos un objeto y reconciliar key, bytes,
  tipo, privacidad y ruta Laravel. Si el bucket productivo estuviera vacío,
  registrar el inventario cero y completar el ensayo antes del primer upload
  real.

El gate por defecto exige las tres capas cuando existan objetos. Aceptar
temporalmente el riesgo de media sin copia requiere un `GO` humano explícito,
fechado y limitado; no queda implícito por la durabilidad del bucket.

## RPO, RTO y propiedad propuestos

Valores a aprobar, no SLA de proveedor:

- RPO: **24 horas** para MariaDB y media; backup manual adicional inmediatamente
  antes de una migración con esquema;
- RTO: **4 horas** para recuperar el núcleo en modo controlado/read-only y
  **8 horas** para reabrir todos los flujos de escritura, medidos desde la
  declaración del incidente dentro de una ventana con responsable disponible;
- retención: schedules nativos 6 días/1 mes/3 meses, dump lógico 30 diarios y
  3 mensuales, copia de media mínima de 30 días;
- propiedad: una persona responsable de operación (mantenedor único sin suplente, política de congelación de cambios ante ausencia) revisa el
  último backup, reciben fallos, autorizan restore y registran cada ensayo.

El RPO/RTO sólo pasan de objetivo a evidencia después del drill. El drill 7G.1D arrojó un RTO de 5 min 27 s (cumpliendo el objetivo de 4 h para núcleo read-only). El RTO para reapertura de escrituras sigue sin medirse. Si el tiempo
observado supera el objetivo, se ajusta el procedimiento o se registra un
`NO-GO`; no se corrige la cifra retrospectivamente para declarar éxito.

## Gate predeploy con cambios de esquema

Antes de cualquier `php artisan migrate --force` productivo:

1. fijar hash candidato, entorno, operador, ventana y rollback compatible;
2. ejecutar preflight y `php artisan migrate:status`, guardando sólo salida
   saneada y la lista exacta de migraciones pendientes;
3. comprobar estado, uso y capacidad del volumen (snapshot nativo no aplicable en Hobby);
   manual y esperar a que figure completo;
4. generar el dump lógico con cliente compatible, comprimirlo, validar que es
   legible y no vacío, calcular SHA-256 y cifrarlo;
5. copiar el artefacto fuera del servicio/proyecto y volver a verificar el
   checksum sobre la copia almacenada;
6. registrar timestamp UTC, hash candidato, migraciones, tamaño, checksum,
   retención, ubicación lógica y mantenedor, nunca secrets o contenido;
7. confirmar el último inventario/copia de media cuando la release pueda
   modificar referencias u objetos;
8. obtener aprobación humana. Sólo entonces ejecutar una vez
   `php artisan migrate --force`.

Una DB completamente vacía puede registrar “sin datos que preservar”, pero no
permite saltarse el restore drill previo al Go ni la activación de la política
para los siguientes cambios.

### Despliegue de notificaciones en producción

**Ejecutado en producción el 2026-12-28, con autorización expresa de Roberto**
([registro](#ejecución-del-28-de-diciembre-de-2026)). **No se repite.** Los pasos se conservan como estaban
preparados: describen lo previsto, no prueban por sí solos lo ejecutado. La
[recuperación](#recuperación) sigue vigente. Sustituye para esta versión al [gate genérico](#gate-predeploy-con-cambios-de-esquema). No usa
`withdrawals:migrate`, que se bloquearía.

**Por qué es más sencillo que G0.5.** Roberto aprobó la simplificación. Las tres migraciones solo
añaden columnas y tablas, no transforman el histórico deportivo y ya se aplicaron
[en staging](05-testing.md#6d-g7--cierre-de-staging-y-preparación-de-producción). No hacen falta el
permiso `PROCESS`, las sondas históricas, detener PHP-FPM ni un nuevo ensayo de restauración. Se
mantienen la copia verificada, el mantenimiento y las paradas.

**Candidato.** El `develop` que contenga `db80b6f` y el checkpoint documental de 6.D-G7, desplegado
antes en staging. Respecto a `db80b6f`, en `backend/` y `frontend/` solo puede cambiar la
proyección legal generada, la prueba que fija su versión y un comentario de `PurgeNotifications.php`:

```bash
# [PC]
git fetch origin
git diff --stat db80b6f origin/develop -- backend frontend
```

**Antes de empezar.** Tener registrada la ratificación del Club sobre los
[criterios de privacidad](43-notifications-strategy.md#1210-privacidad), haber revisado los
[nombres de las parejas](43-notifications-strategy.md#limitaciones-de-privacidad-que-deben-resolverse) y
comprobar que la fecha de la política `1.3.0` es la de publicación. Elegir una
hora sin competición y lejos del backup de las 04:00. `[PC]`, `[API]`, `[Panel]` y **CONFIRMAR**
significan lo mismo que en el [procedimiento de retiradas](#migraciones-de-retiradas-withdrawalsmigrate).
Un resultado distinto del esperado detiene el proceso, y no se repite la orden.

| N.º | Acción | Esperado |
| --- | --- | --- |
| 1 | **Identidad y configuración.** **[Panel]** Proyecto, servicio y rama. **[API]** [Comprobaciones previas](#comprobaciones-previas). | `Galotxas Production`, `backend-production`, una réplica, `main`. Entorno `production`, mantenimiento `cache` y `database`, `media_s3`, 64 migraciones y ninguna pendiente. |
| 2 | **Copia.** **[PC]** [Verificar el último backup](#verificar-la-copia). | De menos de 24 horas y con el SHA-256 de su manifiesto. |
| 3 | **Mantenimiento.** **[API]** `php artisan down` | 503 en `/` y en la API; 200 en `/up`. |
| 4 | **CONFIRMAR. Integrar `develop` en `main`** y publicar. **[PC]** `git fetch origin && git diff --stat origin/develop origin/main` | Sin diferencias. |
| 5 | **Despliegues.** **[Panel]** Esperar a Railway y Vercel. **[API]** Reconectar y ejecutar `printenv RAILWAY_GIT_COMMIT_SHA`. | Ambos correctos y del commit integrado. `/` y la API siguen en 503. |
| 6 | **Migraciones.** **[API]** `php artisan migrate:status`. Si coincide, `php artisan migrate --force`. | Antes, solo las [tres pendientes](#las-tres-migraciones). Después, las tres `DONE`. |
| 7 | **Comprobación.** **[API]** `php artisan migrate:status` y `php artisan deploy:check --allow-live-features` | 67 aplicadas, ninguna pendiente y todas las comprobaciones correctas. |
| 8 | **CONFIRMAR la reapertura.** **[API]** `php artisan up` | 200 en `/` y en la API. |
| 9 | **[Comprobaciones funcionales](#comprobaciones-funcionales)** no destructivas. | Según sus criterios. |
| 10 | **Cierre.** Registrar el resultado en la documentación y sincronizar las ramas. | `main` y `develop` con el mismo contenido. |

**Mientras dure el mantenimiento** no ejecutar `cache:clear` ni `optimize:clear`: está guardado en la
tabla `cache`. Si en el paso 5 algo responde 200 en `/` o en la API, ejecutar `php artisan down` y
detenerse. La web de Vercel sigue visible, con errores al cargar datos, hasta la reapertura.

El mantenimiento persistente es lo que cumple G2-P1: ni `/up`, que responde 200 sin mirar el esquema,
ni el orden en que terminen Railway y Vercel abren el tráfico antes de migrar.

#### Comprobaciones previas

```bash
# [API]
printenv RAILWAY_GIT_COMMIT_SHA
php artisan about --only=environment
php artisan config:show app.maintenance
php artisan config:show media.disk
php artisan migrate:status
```

Anotar el commit: es la versión anterior. La última migración debe ser `2026_12_20_000000`.

#### Verificar la copia

El backup automático de producción del 2026-12-28 terminó correctamente a las 04:03, hora española.
El artefacto y su checksum se [verificaron](#ejecución-del-28-de-diciembre-de-2026) antes del despliegue.

```bash
# [PC] Restic pide la contraseña; el dump no se guarda en el equipo
export RESTIC_REPOSITORY=rclone:gdrive-galotxes-backup:galotxes-backup-drivefile/production
restic snapshots --host galotxas-production-backup --tag galotxas-production --latest 1
restic ls <id> | grep -E 'manifest.json|\.sql$'
restic dump <id> <ruta>/manifest.json
restic dump <id> <ruta>/database/galotxas.sql | sha256sum
restic check
```

El SHA-256 calculado debe coincidir con `database_dump_sha256`, y `restic check` debe terminar sin
errores. Anotar el ID del snapshot. No lanzar otro backup el mismo día UTC: la retención conservaría
solo el último. **Lo escrito entre esa copia y el mantenimiento no está en ella.** Si no se acepta,
tomar una copia nueva tras el paso 3 y [protegerla](#copia-previa).

#### Las tres migraciones

```text
2026_12_27_000000_create_notifications_table
2026_12_27_000001_add_published_at_to_competition_tables
2026_12_27_000002_create_club_update_views_table
```

En staging tardaron unos 330 ms en conjunto. Es una referencia, no una garantía.

#### Comprobaciones funcionales

Con una cuenta propia de la organización y sin crear ni modificar datos deportivos:

- del [smoke general](#smoke-no-destructivo-post-deploy): portada, competición, una categoría, las
  tres páginas legales, inicio y cierre de sesión, y navegación por el panel de administración;
- la política de privacidad muestra la versión `1.3.0`;
- sin sesión no hay campana y `GET /api/v1/updates` responde `401`;
- con sesión: la campana, las dos secciones, el historial y Mi Panel cargan sin errores. Abrir
  «Novedades del club» actualiza la referencia de consulta de esa cuenta: es el efecto previsto;
- **G2-P3:** la foto propia y su variante se ven con sesión. Sin ella, su ruta responde `401`;
- los logs no muestran errores repetidos ni datos personales.

```bash
# [PC] G2-P3: origen ajeno y ubicación interna
API=https://api.galotxesmonover.es
curl -s -o /dev/null -D - -H 'Origin: https://origen-ajeno.invalid' "$API/api/v1/seasons" | grep -i '^access-control-allow'
curl -s -o /dev/null -w '%{http_code}\n' "$API/_private-media/prueba"
```

La primera orden puede mostrar `https://galotxesmonover.es`, pero nunca el origen ajeno ni `*`. La
segunda debe dar `404`. En las herramientas del navegador, la respuesta de la foto debe indicar ese
mismo origen, `Access-Control-Allow-Credentials: true` y ninguna URL del bucket.

No se provocan avisos. El primero real se comprobará con la actividad ordinaria.

#### Recuperación

| Momento del fallo | Qué hacer |
| --- | --- |
| Antes del paso 4 | `php artisan up`. No ha cambiado nada. |
| Entre los pasos 4 y 6, sin migrar | Mantener el mantenimiento. Corregir, o revertir la integración y esperar a los dos despliegues antes de reabrir. |
| Migración interrumpida | **Parar**, sin repetir la orden. Comparar `migrate:status` con el esquema real. `000001` hace dos `ALTER` separados: puede existir la primera columna sin que la migración conste como aplicada. |
| Migrado y sin reabrir | Mantener el mantenimiento y corregir hacia delante. |
| Después de reabrir | `php artisan down` si hay que contener el daño, y **corregir hacia delante**. |

**Límite de recuperación (G2-P2).** Una vez reabierto, no se vuelve a una versión anterior de backend
ni de frontend: el código antiguo no borra los avisos al eliminar una cuenta, no fecha publicaciones
y repite escrituras tras un `419`. No se ha ensayado esa convivencia con datos ya guardados, por eso
no es una vía de recuperación. Restaurar la copia queda para un daño irreversible, con decisión de
Roberto, porque pierde todo lo escrito después. Nunca `migrate:rollback`.

#### Ejecución del 28 de diciembre de 2026

Registro de lo comunicado por Roberto y ChatGPT. El agente que lo documenta no accedió a producción.

| Paso | Evidencia registrada |
| --- | --- |
| 1. Identidad y configuración | Entorno `production` y debug desactivado, confirmados en el contenedor nuevo |
| 2. Copia | Repositorio Restic `65327d40`, snapshot `555f309f`, del 28/12/2026 a las 04:03:01, hora local, con menos de 24 horas. El SHA-256 del volcado coincide con el del manifiesto. `restic check`: `no errors were found` |
| 3. Mantenimiento | Persistió durante el despliegue |
| 4. Integración | `develop` en `bd326c0`; `main` en `fc64be712801b7bda03f35ce684d632b87d3f6c2`. Los dos árboles son idénticos |
| 5. Despliegues | Railway `d92e595e-7585-4828-997d-e99cc0715f14`, SUCCESS. Vercel `dpl_3eKgjHXccavzD33sVRuRvkGaAY29`, READY. Ambos de `fc64be7`, rama `main`, entorno de producción, comprobados por ChatGPT con los conectores. El SHA del contenedor nuevo era el correcto |
| 6. Migraciones | Exactamente tres pendientes antes. Aplicadas con `php artisan migrate --force`, en el lote 14 |
| 7. Comprobación | 67 aplicadas y ninguna pendiente. `php artisan deploy:check --allow-live-features`: 24 comprobaciones OK |
| 8 y 9. Reapertura y funcionamiento | Roberto confirma que el servicio funciona correctamente y da su aceptación funcional general |
| 10. Cierre | [6.D-G8](05-testing.md#6d-g8--despliegue-en-producción-y-cierre-de-6d) |

SHA-256 del volcado: `5846aa0d51edbdd685023a1e459c74eb9f8e7b38e108fda1854f7864967ec7ec`.

| Migración | Duración |
| --- | ---: |
| `2026_12_27_000000_create_notifications_table` | 88,28 ms |
| `2026_12_27_000001_add_published_at_to_competition_tables` | 58,20 ms |
| `2026_12_27_000002_create_club_update_views_table` | 71,51 ms |

**Sin evidencia individual.** No se aportaron las respuestas HTTP de cada ruta, la duración del mantenimiento, el
`media.disk` efectivo ni las comprobaciones de foto, CORS, ubicación interna y logs de los pasos previstos.
`deploy:check` valida la configuración de CORS, no las respuestas reales, y no comprueba `media.disk`. Tampoco se
hizo una nueva restauración integral de la copia.

### Migraciones de retiradas: `withdrawals:migrate`

**Procedimiento canónico** de las diez migraciones `2026_11_08`–`2026_12_20` y de
su despliegue. Sustituye para esta release al
[gate genérico](#gate-predeploy-con-cambios-de-esquema) y a su `migrate --force`.

**Ejecutado en staging el 2026-12-24, con aceptación GO el 25**
([registro](05-testing.md#g05e--migración-y-aceptación-en-staging) y
[lecciones para producción](#resultado-en-staging-y-lecciones-para-producción)).
**Ejecutado en producción el 2026-12-25, con cierre GO**
([registro](05-testing.md#g05f--despliegue-y-cierre-en-producción)). Las diez migraciones ya
están en los dos entornos: **no se repite**. Se conserva como registro y para
recuperación.

**Solo funciona con el código de aquella release.** Su lista es cerrada: con cualquier
migración posterior, como la de [notificaciones](43-notifications-strategy.md#1215-implementación-de-6d3-a),
`withdrawals:migrate` se bloquea antes del primer DDL y su postflight deja de ser
aplicable. Las migraciones posteriores siguen el
[gate genérico](#gate-predeploy-con-cambios-de-esquema) o su propio procedimiento, como el de
[notificaciones](#despliegue-de-notificaciones-en-producción).

**No usar `migrate --force` para ellas.** La primera migración no tiene guarda:
fuera del procedimiento se aplica y el proceso se detiene en la segunda, con un
estado parcial.

| Dónde | Qué es |
| --- | --- |
| **[PC]** | Terminal WSL de Roberto, en la carpeta privada de la ventana. |
| **[API]** | Consola del contenedor del backend: `backend-staging` o `backend-production`. |
| **[BD]** | Sesión SQL administrativa. Se abre y se cierra en cada uso. No se graba. |
| **[Panel]** | Railway, Vercel o GitHub en el navegador. |

**Las paradas** marcadas como **CONFIRMAR** necesitan una decisión escrita de
Roberto. Cualquier resultado distinto del esperado es **NO-GO**: no se avanza y no
se repite la orden.

#### Identidad del candidato

`backend/` y `frontend/` deben tener estos árboles Git, en la rama, en `develop`
y en `main`. La fusión crea otro commit, pero no cambia los árboles.

| Directorio | Árbol |
| --- | --- |
| `backend` | `cc09cb9952bc369be6d7373603f9f3955ff04478` |
| `frontend` | `c63a3173e00a8874b96c36aa13a5b125e6d37e4d` |
| `knowledge` | `5f445a5414dabb210a850caf48d541b6978b9e5b` |
| `legal` | `563f98810650b9b6d45c5d29d864c437d6dea17b` |

Candidato validado: `14a0926a81b7529c18c3381562a848769656911a`. Merge en `develop`,
desplegado y aceptado en staging: `af744ce43a9b1f4ad1027bfb0c1a45a2f4b006d4`.
Los commits posteriores que solo cambian `docs/` conservan los árboles.

Hasta la corrección del ranking, `backend` era
`0e6c67371cce038e23be6cc9088da82bd78b54df`: es el árbol de los dos commits anteriores y
de `f1ba9fa`, el primer despliegue en producción. La corrección, `b6d74a0`, solo cambia
ese directorio.

**Definitivo en producción:** `731315b09c99e36adca87fb359afb60c549003e9`. Staging se
acreditó de nuevo con `deploy:check` y `evidence`, sin repetir la aceptación manual.

```bash
# [PC] REF es origin/develop en staging y origin/main en producción
git fetch origin
for d in backend frontend knowledge legal; do echo "$d $(git rev-parse "$REF:$d")"; done
```

Cualquier cambio en esos directorios crea otro candidato: exige revisar qué
pruebas repetir y, si staging ya estaba en GO, volver a acreditarlo.

#### Evidencias

```bash
# [PC] una carpeta por ventana
umask 077; mkdir -p ~/galotxas-ventanas/staging && cd ~/galotxas-ventanas/staging
script -f ventana.log
# dentro de script, conectar con [API]; proyecto y entorno siempre explícitos
railway ssh --project <id> --environment <entorno> --service <servicio>
```

**No ejecutar Git en esa terminal.** Con `umask 077`, los archivos que Git reescribe
quedan en `0600` y los scripts pierden el permiso de ejecución. Usar otra.

La consola web no queda grabada por `script`: si se usa, hay que copiar su salida
completa. No usar `railway ssh --session`: instala tmux en el contenedor y no
está ensayado.

| Evidencia | De dónde sale |
| --- | --- |
| SHA-256 de la copia | **[PC]**, calculado sobre el dump, no copiado de un mensaje. |
| Referencia histórica original | Línea `Referencia histórica` del primer `--check`. Anotarla también aparte: sin ella no se puede reanudar. |
| Journals | Líneas `JOURNAL` de `ventana.log`. Las del contenedor se pierden al reemplazarlo. |
| Migraciones | `migrate:status` antes y después. |
| Sonda | `sonda-antes.json` y `sonda-despues.json`. |
| Cierre continuo | `vigilancia.log`. |
| Identidad | Árboles, commit desplegado e ID de los despliegues de Railway y Vercel. |

Al terminar: `grep -a JOURNAL ventana.log > journal.txt`,
`sha256sum * > SHA256SUMS` y `chmod 400 *`.

Nunca se graban contraseñas, variables de entorno completas, la salida literal de
`SHOW GRANTS`, que incluye el hash de la cuenta, ni las consultas de otras
sesiones. Ninguna de estas evidencias se incorpora a Git.

#### Comandos comunes

**Pegar un guion en la consola.** La versión anterior no incluye la sonda ni el
generador. `/tmp` desaparece con el contenedor.

```bash
# [PC] genera el texto que se pega en [API]
f=acceptance-probe.php
{ echo "base64 -d <<'EOF' | gunzip > /tmp/$f"; gzip -9c backend/scripts/$f | base64 -w76; echo EOF; } > pegar.txt
sha256sum backend/scripts/$f
# [API] después de pegar; debe coincidir
sha256sum /tmp/acceptance-probe.php
```

**Sesiones de la aplicación.** Sin `PROCESS` solo muestra las de la propia cuenta,
que son las de la aplicación.

```bash
# [API] sin otras sesiones solo escribe «fin»
php artisan tinker --execute='foreach (DB::select("SELECT USER, COMMAND, TIME, STATE FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID()") as $s) { echo json_encode($s), PHP_EOL; } echo "fin", PHP_EOL;'
```

**Triggers.** Esperado: `"triggers":22,"propietarios":1,"es_la_cuenta":1`.

```bash
# [API]
php artisan tinker --execute='echo json_encode(DB::selectOne("SELECT COUNT(*) AS triggers, COUNT(DISTINCT DEFINER) AS propietarios, MIN(DEFINER = CURRENT_USER()) AS es_la_cuenta FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()")), PHP_EOL;'
```

**Vigilancia del cierre.** En una terminal aparte, desde que se activa el
mantenimiento hasta que se autoriza la reapertura.

```bash
# [PC] API=https://api-staging.galotxesmonover.es o https://api.galotxesmonover.es
while sleep 2; do
  for ruta in / /api/v1/seasons /up; do
    codigo=$(curl -s -o /dev/null -m 10 -w '%{http_code}' "$API$ruta")
    aviso=''; [ "$ruta" != /up ] && [ "$codigo" = 200 ] && aviso=' ABIERTO: PARAR'
    echo "$(date -u +%FT%TZ) $ruta $codigo$aviso"
  done
done | tee vigilancia.log
```

| Momento | `/` y la API | `/up` |
| --- | --- | --- |
| Mantenimiento activo | 503 | 200 |
| PHP-FPM detenido | 502 | 502 |
| Cambio de contenedor | 502, 503 o sin respuesta | Cualquiera |
| **NO-GO siempre** | **200** | — |

`/up` no pasa por el mantenimiento: su 200 no acredita ni el cierre ni la
apertura. Un 502 tampoco acredita el mantenimiento. El muestreo cada dos segundos
puede no ver una apertura más breve; lo compensan el 503 comprobado antes de
detener PHP-FPM y la referencia histórica. La web de Vercel sigue respondiendo
200 durante toda la ventana, porque es estática: no se vigila aquí.

#### Permiso `PROCESS` temporal

Sin él, las sesiones de otras cuentas son invisibles: el comando se bloquea y no
afirma que no existan.

1. **[API]** Identificar la cuenta efectiva en la línea `Sesión` de `--check`,
   tomada de `CURRENT_USER()`. No deducirla de las variables: `usuario@%` y
   `usuario@host` son cuentas distintas.
2. **[BD]** Con ese valor exacto:

   ```sql
   SHOW GRANTS FOR 'cuenta'@'host';
   GRANT PROCESS ON *.* TO 'cuenta'@'host';
   ```

   Antes de concederlo, `SHOW GRANTS` debe mostrar solo `USAGE` global y
   `ALL PRIVILEGES` sobre su base.
3. **Cerrar la sesión [BD].** El comando bloquea ante cualquier otro cliente
   conectado, también el del backup o el visor de datos de Railway.
4. **[BD]** Al terminar, `REVOKE PROCESS ON *.* FROM 'cuenta'@'host';` y repetir
   `SHOW GRANTS`: debe coincidir con el inicial.

Los triggers pertenecen a la cuenta que migra. **Debe conservar `TRIGGER` y no
eliminarse**, tampoco al rotar credenciales.

#### Staging: preparación

**Completada el 2026-12-24, salvo el segundo ensayo de P8**, que Roberto decidió no
hacer. Las dos tablas de staging se conservan como
procedimiento: no se repiten allí, donde ya hay 64 migraciones, y producción las
reutiliza con sus diferencias.

Antes de integrar nada en `develop`, con la versión actual desplegada.

| N.º | Acción | GO |
| --- | --- | --- |
| P1 | **[Panel]** Confirmar proyecto `Galotxas Staging`, servicio `backend-staging`, una sola réplica, rama `develop` y si el despliegue es automático. | Todo coincide. |
| P2 | **[API]** `printenv RAILWAY_GIT_COMMIT_SHA` y `php artisan about --only=environment`. | El commit es el desplegado y el entorno, `staging`. |
| P3 | **[Panel]** Definir `APP_MAINTENANCE_DRIVER=cache` y `APP_MAINTENANCE_STORE=database`, y redesplegar **la versión actual**. | Despliegue correcto del mismo commit. |
| P4 | **[API]** `php artisan config:show app.maintenance` | `driver` es `cache` y `store`, `database`. |
| P5 | **[API]** `php artisan down`, comprobar 503 en `/`; redesplegar la misma versión, comprobar 503 otra vez; `php artisan up`. | El cierre sobrevive al redespliegue. |
| P6 | **[API]** `php artisan migrate:status` | 54 aplicadas, la última `2026_11_05_000000`, ninguna pendiente. |
| P7 | **[BD]** Confirmar que la cuenta administrativa puede conceder: `SHOW GRANTS` propio con `GRANT OPTION` global. Cerrar. | Puede conceder y revocar `PROCESS`. |
| P8 | [Ensayo de la consola](#ensayo-de-la-consola-de-railway). | Comportamiento anotado. |
| P9 | [Histórico oficial v1](#datos-sintéticos-de-staging). | El generador añade cinco versiones: cuatro oficiales y una reabierta. Anotar el recuento total. |
| P10 | **[API]** Pegar la sonda y ejecutar `php /tmp/acceptance-probe.php`. Guardar como `sonda-antes.json`. | `total`, `digest` y `rows` iguales en Liga y en Copa, e `issues` vacío. |

**CONFIRMAR** el inicio de la ventana con P1–P10 en GO.

#### Staging: ventana

| N.º | Acción | GO |
| --- | --- | --- |
| 1 | **[PC]** Iniciar `ventana.log`. **[API]** `printenv RAILWAY_GIT_COMMIT_SHA` y `php artisan migrate:status`. | Versión anterior y 54 migraciones. |
| 2 | **[API]** `php artisan down`. **[PC]** Iniciar la vigilancia. | 503 en `/` y en la API; 200 en `/up`. |
| 3 | **[API]** `kill -QUIT "$(pgrep -o php-fpm)"`. Termina las peticiones en curso y no admite más. **Solo después del 503.** | 502 en todas las rutas. |
| 4 | **[API]** Consulta de sesiones de la aplicación. | Solo `fin`. |
| 5 | [Copia previa de staging](#copia-previa). | Verificada y restaurada en local. |
| 6 | **[API]** Repetir el paso 4. | Solo `fin`. |
| 7 | **CONFIRMAR** la integración. Fusionar en `develop` y publicar. **[PC]** Comprobar los [árboles](#identidad-del-candidato). | Los cuatro coinciden. |
| 8 | **[Panel]** Esperar a Railway y Vercel. | Ambos correctos y del commit fusionado. |
| 9 | **[API]** Reconectar. `printenv RAILWAY_GIT_COMMIT_SHA` | Es el commit fusionado. |
| 10 | **[PC]** Revisar la vigilancia. | 503 en `/` y en la API con la versión nueva, 200 en `/up` y ningún aviso. |
| 11 | **[API]** `php artisan withdrawals:migrate --check` | Solo bloquean `PROCESS` y las conexiones no concluyentes. Anotar `Sesión`. |
| 12 | **[BD]** [Conceder `PROCESS`](#permiso-process-temporal) y cerrar la sesión. | Concedido a la cuenta exacta. |
| 13 | **[API]** `php artisan withdrawals:migrate --check` | Todo `OK`. Anotar la referencia histórica. |
| 14 | **CONFIRMAR.** **[API]** `php artisan withdrawals:migrate --backup-sha256=<sha> --history-sha256=<ref>` y escribir la frase que pide. | «Migraciones aplicadas. El mantenimiento sigue activo.» |
| 15 | **[API]** `php artisan withdrawals:migrate --check --history-sha256=<ref>`, `php artisan migrate:status` y la consulta de triggers. | Postflight `OK`, 64 migraciones y 22 triggers de la cuenta. |
| 16 | **[BD]** Revocar `PROCESS` y cerrar. | `SHOW GRANTS` como al principio. |
| 17 | **[API]** `php artisan deploy:check` y `php scripts/acceptance-probe.php`. Guardar como `sonda-despues.json`. | `deploy:check` correcto. `rankings`, `total`, `digest` y `rows` iguales que antes, y `schema` igual a `total`. |
| 18 | **CONFIRMAR** la reapertura. Detener la vigilancia. **[API]** `php artisan up`. | 200 en `/` y en la API. |
| 19 | [Smoke](#smoke-no-destructivo-post-deploy) y [aceptación](#aceptación-de-nivel-3-en-staging). | Según sus criterios. |

**Dependencias del orden.** El paso 3 va después de comprobar el 503, porque
detener PHP-FPM lo oculta. La copia va antes de integrar, porque publicar la rama
puede desplegar automáticamente. `PROCESS` se concede después del despliegue y se
revoca antes de abrir. Si la migración falla, se revoca al terminar el
diagnóstico.

**Anular la ventana antes del paso 7.** **[API]** `php-fpm --daemonize`, comprobar
503 en `/` y, con la aprobación de Roberto, `php artisan up`. No queda ningún
cambio.

**Prohibido entre los pasos 2 y 18:** `cache:clear` y `optimize:clear`, porque el
mantenimiento vive en la tabla `cache`; `migrate`, cualquier otro despliegue,
cambios de variables, el visor de datos de Railway y toda escritura.

**Durante el paso 14:** no cerrar la terminal, no pulsar `Ctrl+C` ni `Ctrl+S` y no
suspender el equipo.

#### Copia previa

`--backup-sha256` solo registra el valor declarado. **No demuestra** la integridad
del archivo, su destino ni que se pueda restaurar. Eso se acredita aquí.

**Staging.** No tiene job de backup. Los datos son sintéticos. El 2026-12-24 el dump
se transfirió por Railway SSH, sin publicar un proxy TCP; los comandos siguientes
son la alternativa por TCP.

```bash
# [PC] host y puerto del acceso TCP de la base de staging; la contraseña no se ve ni se graba
read -rs MYSQL_PWD; export MYSQL_PWD
docker run --rm -e MYSQL_PWD mariadb:11.4.12 mariadb-dump --host=<host> --port=<puerto> --user=<cuenta> \
  --single-transaction --quick --skip-lock-tables --routines --triggers --events --hex-blob \
  --skip-comments --default-character-set=utf8mb4 --databases galotxas_staging > previo.sql
echo "salida $?"; unset MYSQL_PWD
sha256sum previo.sql
# restauración en una base vacía, sin red y desechable
docker run -d --name galotxas-restauracion --network none --tmpfs /var/lib/mysql \
  -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 mariadb:11.4.12
until docker exec galotxas-restauracion healthcheck.sh --connect --innodb_initialized; do sleep 1; done
docker exec -i galotxas-restauracion mariadb < previo.sql && echo importado
docker exec galotxas-restauracion mariadb galotxas_staging -Ne \
  "SELECT COUNT(*), MAX(migration) FROM migrations; SELECT COUNT(*) FROM category_official_results"
docker rm -f galotxas-restauracion
```

GO: salida 0, importado, 54 migraciones y el mismo recuento de resultados oficiales y
reabiertos que en el origen.

**Producción.** La toma el job acreditado `backup-production`, cifrada y con la
media.

1. **[Panel]** Lanzar una ejecución manual de `backup-production` y esperar
   «Encrypted database and media backup completed successfully».
2. **[PC]** Localizarla y verificarla. Restic pide la contraseña.

   ```bash
   export RESTIC_REPOSITORY=rclone:gdrive-galotxes-backup:galotxes-backup-drivefile/production
   restic snapshots --host galotxas-production-backup --tag galotxas-production --latest 1
   restic ls <id> | grep -E 'manifest.json|\.sql$'
   restic dump <id> <ruta>/manifest.json
   restic dump <id> <ruta>/database/galotxas.sql | sha256sum
   ```

   GO: la fecha es posterior al paso 4 y el SHA-256 calculado coincide con
   `database_dump_sha256`. El dump no se guarda en el equipo.
3. **[PC] Protegerla de la retención.** Sin este paso, el siguiente backup del
   mismo día UTC la elimina.

   ```bash
   restic tag --set galotxas-pre-g05f <id>
   restic snapshots --tag galotxas-pre-g05f
   ```

   **El ID del snapshot cambia**: anotar el nuevo y repetir con él el SHA-256.
4. **[PC]** `restic check` sin errores.
5. **CONFIRMAR** cómo se acredita la restauración. Importar datos reales en local
   exige una autorización nueva de Roberto: la excepción de G0.5c terminó. Sin
   ella, la evidencia es el mismo job, restaurado en G0.5c.2, y el ensayo de
   staging.

La copia protegida no caduca sola. Roberto decide cuándo retirarla.

#### Producción

Mismo procedimiento que staging, con estas diferencias.

**Antes de la ventana**

- **Autorización expresa de Roberto para G0.5f.**
- **Staging en GO**, acreditado el 2026-12-25, y los mismos árboles en el
  candidato.
- Carpeta de evidencias propia, `~/galotxas-ventanas/production`. Las de staging no
  se tocan.
- Leer las [lecciones de staging](#resultado-en-staging-y-lecciones-para-producción).
- **[Panel]** `Galotxas Production`, `backend-production`, una sola réplica, rama
  `main`. Railway y Vercel despliegan `main` automáticamente.
- **[API]** P2, P4 y P6 con `production`. La persistencia ya está configurada,
  según lo comunicado por Roberto; se vuelve a comprobar.
- **[BD]** P7 con la cuenta administrativa de producción.
- Ventana lejos del backup programado, en torno a las 04:00 CET, y sin
  competición en curso.

**Prohibido en producción:** el generador de escenarios, cualquier dato
sintético y toda modificación, regularización, reapertura o borrado de
resultados reales. La sonda es de solo lectura y sí se usa.

**Cambios en la ventana**

| Paso | En producción |
| --- | --- |
| Después del 4 | **Reconfirmar E1**, ya con las escrituras congeladas, y ejecutar la sonda previa. |
| 5 | Copia de producción, protegida de la retención. |
| 7 | Fusionar en `main`. |
| 14 | La frase empieza por `MIGRAR production`. |
| 17 | `php artisan deploy:check --allow-live-features`. Producción tiene funcionalidades públicas activas: sin la opción, la comprobación las rechaza aunque la configuración sea correcta. `withdrawals:migrate` ya la aplica por dentro. |
| 19 | Solo smoke de lectura, revisión del histórico v1 en la web y `media:probe` si procede. No se crean retiradas de prueba. |

**Orden de la ventana de producción**

1. Verificación previa: P1, P2, P4, P6 y P7 con los valores de producción.
2. Congelación de escrituras: pasos 1 a 4.
3. E1 y sonda histórica previa.
4. Copia protegida de la retención y acreditación de la recuperación.
5. Merge controlado en `main` y comprobación de árboles y despliegues: pasos 6 a 10.
6. `withdrawals:migrate`: pasos 11 a 14.
7. Postflight, revocación de `PROCESS` y comprobación histórica: pasos 15 a 17.
8. Reapertura y smoke de lectura: pasos 18 y 19.

**Consulta de E1**

```bash
# [API] solo identificadores, estados y recuentos
php artisan tinker --execute='foreach (DB::select("SELECT c.id AS categoria, h.status AS campeonato, (SELECT COUNT(*) FROM rounds r JOIN game_matches m ON m.round_id = r.id WHERE r.category_id = c.id) AS partidos, (SELECT COUNT(*) FROM rounds r JOIN game_matches m ON m.round_id = r.id WHERE r.category_id = c.id AND m.status NOT IN (\"validated\", \"cancelled\")) AS abiertos, (SELECT COUNT(*) FROM category_official_results o WHERE o.category_id = c.id AND o.status = \"official\" AND o.competition_part = \"league\") AS liga, (SELECT COUNT(*) FROM category_official_results o WHERE o.category_id = c.id AND o.status = \"official\" AND o.competition_part = \"cup\") AS copa FROM categories c JOIN championships h ON h.id = c.championship_id ORDER BY c.id") as $f) { echo json_encode($f), PHP_EOL; } echo "fin", PHP_EOL;'
```

- **GO:** cada categoría con partidos tiene `liga` 1, `copa` 1 y `abiertos` 0, y
  la sonda reproduce todos los digests.
- **NO-GO:** cualquier otra combinación, aunque el campeonato figure como
  `finished`. Ese estado es administrativo y **no** acredita la oficialización.
  Se anula la ventana y Roberto decide; no se corrige nada durante ella.

#### Resultado en staging y lecciones para producción

La migración, el postflight y la revocación de `PROCESS` terminaron correctamente.
[Registro completo](05-testing.md#g05e--migración-y-aceptación-en-staging).

| Observado en staging | Qué hacer en producción |
| --- | --- |
| Al cortar la consola, el proceso no llegó al final. No hubo segundo ensayo. | Contar con que un corte puede terminar el proceso cliente, **sin que eso cancele necesariamente el DDL ya iniciado en MariaDB**. Equipo enchufado, sin suspensión y con red estable. Si ocurre, el [estado es incierto](#interrupciones-y-recuperación). |
| Antes del merge, 502 pasó a 503 sin causa conocida. | Si reaparece, PHP-FPM vuelve a responder, aunque el 503 mantiene el cierre. Averiguar si cambió el contenedor y repetir la consulta de sesiones **antes de la copia y antes del merge**. Un 200 sigue siendo NO-GO. |
| Ningún 200 en el muestreo. | No es una garantía absoluta. La conservación la acreditan la referencia histórica y las sondas. |
| Había siete resultados oficiales o reabiertos, no los cinco del generador. | Comparar siempre con el recuento del origen, no con una cifra fija. |
| `develop` local tenía 34 commits sin publicar. | Antes de la ventana, comparar `main` y `develop` locales con `origin` y confirmar que no hay divergencia. |

#### Interrupciones y recuperación

**Siempre primero:** mantener el mantenimiento, conservar `ventana.log`, no
repetir la orden y esperar a que terminen las sesiones. Después, **[API]**
`php artisan withdrawals:migrate --check` y contrastarlo con la última línea
`JOURNAL`.

**Perder la consola no equivale a cancelar la migración.** Son dos cosas distintas:

- **El proceso cliente** (`php artisan`) puede terminar al desconectarse la consola, o
  seguir trabajando.
- **El DDL ya iniciado en MariaDB** puede continuar y completarse aunque ese proceso
  haya terminado.

Por eso el estado es **incierto** hasta diagnosticarlo. Es obligatorio mantener el
mantenimiento, preservar las evidencias y aplicar el caso que corresponda **antes de
cualquier reanudación**.

**1. Fallo antes del primer DDL.** `--check` sale en `OK` y sin migraciones
aplicadas. Corregir la causa y repetir desde el paso 13, con otra confirmación.
Si la causa exige tocar código, es otro candidato.

**2. Fallo parcial de una migración.** `--check` muestra objetos sin registrar,
una definición distinta o un journal sin resolver. **Parar.** No hay reparación
automática, y no se borra ni se registra nada a mano. Roberto decide entre una
corrección revisada hacia delante y la restauración.

**3. Interrupción o pérdida de conexión.** Reconectar y diagnosticar:

| Diagnóstico | Actuación |
| --- | --- |
| Ninguna aplicada y todo conforme | Caso 1. |
| Tramo inicial exacto y nada sin registrar | `--resume --check --history-sha256=<ref>`. Si es `OK`, **CONFIRMAR** y repetir sin `--check` y con `--backup-sha256`. |
| Diez aplicadas | Ejecutar el paso 15. |
| Cualquier otro | Caso 2. |
| Referencia original perdida | **Parar.** No se sustituye por otra tomada después. |

Si el contenedor se ha reemplazado, sus journals ya no existen. Decide el
esquema, junto con `ventana.log`.

**4. Migración completa con postflight incorrecto.** No reabrir.

| Línea en `BLOQUEO` | Actuación |
| --- | --- |
| Tablas, triggers o `archived_at` | Caso 2. |
| Histórico o referencia | Hubo una escritura o un cambio de datos. Parar y localizarlo comparando con la copia en una base separada. |
| Tablas nuevas con filas | Alguien ha escrito. Comprobar si el servicio llegó a abrirse. |
| `deploy:check` | Corregir la configuración. Se puede redesplegar el mismo commit, porque el cierre persiste. |

**5. Fallo del backend.** Si el despliegue nuevo no arranca **antes de migrar**,
volver a desplegar el commit anterior: el esquema no ha cambiado. Si falla
**después de migrar**, mantener el cierre y corregir hacia delante.
`2d18293` [lee bien](05-testing.md#código-anterior-sobre-el-esquema-migrado) el
esquema nuevo vacío, pero no tiene modo de solo lectura y las ligas que cree
quedan sin procedencia. **No se autoriza reabrir normalmente con el código anterior
sobre el esquema migrado.** Solo sirve de contención, con el mantenimiento activo.

**6. Fallo del frontend.** **[Panel]** Mantener o restaurar en Vercel el despliegue
anterior. Antes de abrir la API, la ventana puede quedarse cerrada mientras se
corrige. La web anterior no está ensayada con datos v2: después de crearlos, se
corrige hacia delante.

**Una huella de ranking distinta en el paso 17, con el histórico intacto.** No
reabrir ni revertir migraciones. Seguir el procedimiento de la
[incidencia de G0.5f](#incidencia-de-g05f-ranking-de-campeonato).

**7. Incidencia después de reabrir.** `php artisan down`, vigilancia y **una copia
nueva** antes de cualquier decisión, porque ya puede haber datos legítimos. Con
datos v2 no se vuelve al código anterior. Restaurar la copia previa pierde todo lo
escrito después: solo ante un daño irreparable y con aprobación expresa.

**Restauración de la copia previa.** Siempre con decisión humana.

1. Importarla en una **base vacía, separada y sin tráfico**. Nunca encima de la
   migrada: conservaría las tablas y los triggers nuevos.
2. Importar con la cuenta propietaria de los triggers; con otra hace falta
   `SET USER`. Si el dump es posterior a la migración, esa cuenta debe existir y
   tener `TRIGGER`.
3. Comprobar 54 migraciones, los recuentos, la sonda y, con el código nuevo,
   `--check` con la referencia original.
4. **CONFIRMAR** el cambio de base, qué versión del código la acompaña y qué
   hacer con sesiones y tokens restaurados. Conservar la base dañada.

**Nunca, en entornos persistentes:** `migrate:rollback`, `migrate:fresh`,
`migrate:reset` ni `db:wipe`.

#### Incidencia de G0.5f: ranking de campeonato

**Resuelta el 2026-12-25**, con la huella original recuperada
([registro](05-testing.md#g05f--despliegue-y-cierre-en-producción)). Después de migrar, la sonda dio otra huella para el ranking
del campeonato. Los datos no han cambiado: el código nuevo recupera los partidos en
otro orden y eso altera los últimos decimales, que deciden algunos desempates.
[Diagnóstico, corrección y pruebas](05-testing.md#g05f--estabilidad-del-ranking-de-campeonato).

**Procedimiento de recuperación, sin revertir migraciones ni restaurar la copia:**

1. Mantener el mantenimiento y la vigilancia. Conservar las sondas.
2. **CONFIRMAR** el despliegue de la corrección. Es la única excepción a la prohibición
   de desplegar entre los pasos 2 y 18.
3. **[PC]** Publicarla en `main` y comprobar los [árboles](#identidad-del-candidato).
4. **[Panel]** Esperar a Railway y Vercel. **[API]** Reconectar y comprobar el commit.
   Debe seguir el 503 en `/` y en la API: el cierre persiste, pero PHP-FPM vuelve a
   arrancar.
5. **[API]** `php artisan withdrawals:migrate --check --history-sha256=<ref>`, con la
   referencia original. Con las diez migraciones aplicadas solo hace el postflight: no
   migra ni necesita `PROCESS`.
6. **[API]** `php artisan deploy:check --allow-live-features`.
7. **[API]** `php scripts/acceptance-probe.php`, guardada con otro nombre, sin
   sobrescribir las anteriores.

**GO:** postflight y `deploy:check` correctos; el ranking del campeonato recupera
`8f1a5a9370216e923d9251744d4e5f746191fa103020fe26366c5cb6cb454e63`;
los nueve de categoría y los resultados oficiales siguen iguales. Después, pasos 18
y 19.

**NO-GO:** cualquier otra huella. Se mantiene el cierre y se vuelve a diagnosticar. No
se corrigen datos ni se acepta la huella nueva como referencia.

#### Ensayo de la consola de Railway

Inocuo: no usa la base ni la aplicación. Se ejecuta **solo en staging, en P8**.
Nunca se provoca una desconexión durante la migración.

**Resultado del 2026-12-24.** En el primer ensayo el proceso terminó sin completar
las 60 iteraciones. El segundo no se hizo, por decisión de Roberto. La continuidad
tras un corte **no está acreditada**.

```bash
# [API] un minuto; escribe en la pantalla y en /tmp
php -r '$f="/tmp/consola.log"; for ($i = 1; $i <= 60; $i++) { file_put_contents($f, gmdate("H:i:s")." $i\n", FILE_APPEND); echo "tic $i\n"; sleep(1); } file_put_contents($f, "fin\n", FILE_APPEND);'
```

Hacia el segundo 15, cerrar la terminal de golpe. Reconectar pasado un minuto y
ejecutar `tail -2 /tmp/consola.log; pgrep -af consola.log`. Repetirlo cortando la
red en vez de cerrar la ventana y, si se va a usar, con la consola web. Borrar
después `/tmp/consola.log`.

| Resultado | Significado |
| --- | --- |
| Termina en `fin` | El proceso siguió. Tras un corte real, **esperar y diagnosticar**; puede seguir trabajando. |
| Se detiene en torno al segundo 15 | El corte termina el proceso cliente, no necesariamente un DDL en curso. Tras un corte real, diagnosticar con el caso 3. |
| Sigue vivo sin avanzar | Quedó bloqueado escribiendo. Parar y consultar antes de terminarlo. |

Ningún resultado permite reanudar sin `--check`. En Docker local el proceso
siguió hasta el final; eso no predice el comportamiento de Railway.

#### Datos sintéticos de staging

`scripts/acceptance-scenario.php` rechaza siempre producción. En staging exige el
destino escrito en `target`. Se usó con la autorización de G0.5e, ya cerrado;
volver a usarlo exige otra.

**Histórico oficial v1, antes de migrar.** Se crea con la versión desplegada, sin
adelantar el candidato: el guion se [pega en la consola](#comandos-comunes) y envía
peticiones a las rutas ordinarias del panel. No inserta filas. Crea Liga y Copa
oficiales de Individual y Dobles, con una versión reabierta.

```bash
# [API] con acceptance-scenario.php pegado y su SHA-256 comprobado
SCENARIO='{"action":"official-v1","admin":"<cuenta>","target":"staging galotxas_staging@<host>"}' \
  php /tmp/acceptance-scenario.php
```

Se ejecuta **una vez**. Si falla a medias, no se borra ni se repite sin revisar:
otra ejecución crea otro conjunto. Alternativa: crear lo mismo a mano en el panel.

**Escenario v2, después de abrir.** El candidato ya incluye los guiones.

```bash
# [API] guardar la salida: es el valor de "scenario"
SCENARIO='{"action":"prepare","admin":"<cuenta>","target":"<destino>"}' php scripts/acceptance-scenario.php
SCENARIO='{"action":"deletions","admin":"<cuenta>","target":"<destino>","scenario":<salida>}' php scripts/acceptance-scenario.php
SCENARIO='{"action":"evidence","admin":"<cuenta>","target":"<destino>","scenario":<salida>,"rankings":<rankings de sonda-antes>}' php scripts/acceptance-scenario.php
```

Las cuentas se crean con una contraseña aleatoria que no se muestra. Para entrar
en Mi Panel, se cambia antes desde el panel administrativo.

#### Aceptación de nivel 3 en staging

**GO el 2026-12-25**, con D01–D10 y DM-2 acreditados
([registro](05-testing.md#aceptación-funcional-del-2026-12-25)).

Con datos sintéticos **persistentes**: se conservan después de aceptar. No se usa
una copia de producción, anonimizada o no. Los recorridos son los de la
[guía de G0.5c.4](05-testing.md#guía-de-ejecución), pasos 1 a 8.

| Área | Cómo se acredita |
| --- | --- |
| Histórico v1 conservado | Sonda antes y después, y revisión visual. |
| Liga v2 y procedencia | `prepare` y `evidence`. |
| Incidencias y retiradas de Liga | Guía, pasos 2 y 3. |
| Oficialización y reapertura | Guía, pasos 4 y 5c. |
| Copa: renuncia, cuadros y retirada | Guía, paso 5. |
| Archivo DM-2 y D07 | Guía, pasos 1 y 6. |
| D08, D09 y D10 | Guía, pasos 5a y 5b. |
| D01, D03 y D05 | Guía, paso 7. |
| D02, D04 y D06 | `deletions`: nueve comprobaciones. |
| Rankings y Mi Panel | Guía, paso 8, y `evidence`. |
| Triggers | 22, de la cuenta y activos sin `PROCESS`: los recorridos se hacen después de revocarlo. |
| Permisos y recuperación | `SHOW GRANTS` final, copia restaurada y ensayo de la consola. |

**GO:** `evidence` sin pasos pendientes, `deletions` completo, smoke correcto y
aceptación escrita de Roberto. Cumplido el 2026-12-25.

## Restore drill obligatorio en staging

Se comparan dos ensayos, siempre sin E2E seeders, `migrate:fresh`, `db:wipe` o
`migrate:reset`:

| Opción | Procedimiento seguro | Verificación y vuelta atrás |
|---|---|---|
| Restore nativo Railway | (No aplicable en Hobby) | (No aplicable en Hobby) |
| Restore lógico aislado | Tomar un dump de staging, copiarlo con checksum a una MariaDB temporal separada y sin tráfico, importar con cliente compatible y nunca cambiar `DB_*` del servicio activo. | Verificar checksum, migraciones, constraints, conteos agregados por dominio, object keys sin descargar media, `deploy:check` y smoke de lectura controlado. Registrar duración y destruir sólo el destino temporal y sus credenciales. |

El **restore lógico aislado es el ensayo obligatorio antes del Go**: acredita
el contenido real del artefacto portable y evita que la restricción nativa de
mismo environment obligue a intervenir la DB activa. El ensayo nativo sobre
servicio desechable se recomienda en la misma ventana para acreditar el flujo
staged, el redeploy y la recuperación del volumen anterior, pero no sustituye
al lógico.

Un backup no queda acreditado hasta que el drill lógico termine con checksum,
conteos, migraciones, seguridad de sesiones/tokens, duración y responsable. No
se promueve el destino temporal. Un restore productivo posterior exige además
preservar el estado actual, bloquear escrituras cuando corresponda y decisión
humana explícita.

## Runbook de rollback y maintenance

Rollback de aplicación, restore de datos y corrección de esquema son acciones
distintas:

| Superficie | Trigger y acción | Evidencia | Riesgo, responsable y límite objetivo |
|---|---|---|---|
| Frontend Vercel | Defecto crítico sólo cliente: promover el deployment inmutable anterior y repetir smoke. | Hash/deployment anterior, hora, rutas y resultado del smoke. | Incompatibilidad con API o caché; operación con revisión frontend, 30 min. |
| Backend Railway | Error crítico de API/admin: redeploy anterior sólo si sigue siendo compatible con el esquema **y con los datos ya escritos**; si no, forward fix. | Hash/deployment, `migrate:status`, logs saneados y smoke. | Código anterior incompatible; operación + responsable técnico, 60 min. |
| DB sin migración | Corrupción o borrado: congelar escrituras, preservar el estado actual, restaurar primero en destino aislado y decidir cutover. | Snapshot/dump/checksum, conteos, RPO perdido y RTO observado. | Pérdida de cambios posteriores y sesiones/tokens revividos; decisión conjunta, objetivo 4 h. |
| DB tras migración forward-only | Priorizar release compatible o migración correctiva. Sólo ante daño irreversible coordinar artefacto anterior con restore del dump lógico predeploy. Nunca ejecutar `migrate:rollback` por reflejo. | Matriz código/esquema, dump lógico predeploy, migraciones y aprobación. | Pérdida de escrituras posteriores; técnico + operación + producto, decisión durante la ventana y recuperación objetivo 4–8 h. |
| Media | Objeto ausente/corrupto: restaurar sólo la versión afectada desde la copia independiente y reconciliarla con su key DB. | Inventario, SHA-256 si existe, tipo, privacidad y serving Laravel. | Desalineación DB/objeto o exposición; operación + dueño editorial/privacidad, objetivo 4 h por objeto. |

**Backend desde `9dcc672` (validación directa).** No cambió el esquema, pero no se debe
volver a un backend anterior: en cuanto existe una validación directa, aquel código rechaza
su cadena de revisiones. Recuperar siempre avanzando
([límite](38-result-revision-writers.md#formas-admitidas-desde-r1)). Volver al frontend
anterior tampoco sirve: no puede introducir resultados contra este backend.

**Orden entre servicios.** Un único merge a `main` lanza Vercel y Railway a la vez y no
garantiza cuál termina antes. Si el orden importa, publicar primero la parte compatible en un
merge propio y esperar a que esté activa.

`php artisan down` se usa sólo cuando una migración incompatible o una
intervención exige bloquear escrituras. `/up` continúa disponible para la
plataforma. Antes se valida acceso de consola; después se ejecutan preflight y
smoke, y sólo entonces `php artisan up`.

El parte registra release, migraciones, timestamp, trigger, decisor, acción,
duración, pérdida asumida, resultado y próximos pasos, sin secrets, dumps,
object keys ni datos personales.

## Observabilidad mínima

Sin añadir SaaS ni analytics, la operación revisa:

- disponibilidad continua de web/API desde una comprobación externa futura;
- `/up` durante el despliegue;
- errores y latencia en Railway/Vercel sin payloads;
- espacio, conexiones y crecimiento de MariaDB;
- estado y antigüedad del último backup;
- resultado del último restore test;
- estados de notificación `failed` y reintentos desde Blade;
- capacidad de disco efímero y cachés;
- expiración de dominio, TLS, SPF, DKIM y DMARC.

La ausencia de un monitor externo persistente es un gate manual de 7F, no una
capacidad que 7F.1 finja resolver.

## Aceptación de staging (Ejecución real de 7F)

Los siguientes pasos ya se han validado en staging:
1. recursos físicamente separados sin datos reales (Vercel/Railway) creados;
2. secrets cargados por panel y confirmado `APP_DEBUG=false`;
3. preflight frontend y backend superados;
4. MariaDB vacía migrada exitosamente;
5. admin de prueba seguro creado;
6. CMS recreado manualmente en borrador, publicado y comprobado (`nosotros`, `contacto`, `federarse`, `documentos`);
7. Legal, Knowledge y hashes validados con scripts en staging;
8. API, CORS exacto, proxy, HTTPS, auth y administración validados sobre dominio real;
9. robots `noindex, nofollow` y ausencia de sitemap confirmados en staging;
10. Contacto y Escuela probados en ventana controlada con `log`, validando persistencia y fail-closed; el SMTP real desde Railway está BLOQUEADO por el plan Hobby, por lo que la notificación de Contacto y el ciclo de identidad pública de menores siguen pendientes (el reset de contraseña fue validado exitosamente a posteriori en producción 7G.6).

Pasos **Pendientes / Aplazados** en staging:
11. **Ensayar el rollback coordinado.** El rollback rehearsal remoto (7G.3) **NO FUE EJECUTADO** por decisión humana explícita del mantenedor (excepción aceptada para la primera publicación). La fase 7G.1D ejecutó y validó con éxito el restore lógico aislado de staging con RTO de 5m27s, cerrando el P0 de recuperación de base de datos para este entorno.
12. **Ejecutar smoke completo global y aceptación humana para cerrar la fase 7F staging (COMPLETADO).** *(Nota: Se ha registrado una observación de UX no bloqueante en `/aprende-a-jugar` para 7G o posterior).*

La aceptación humana de staging queda completada. Staging ha quedado devuelto a un estado seguro (`CONTACT_FORM_ENABLED=false`, `SCHOOL_ENROLLMENT_ENABLED=false`, etc.). Nunca se enviaron correos a usuarios reales.

## Primer despliegue y aceptación de producción (EJECUTADO)

*ESTADO FINAL: DESPLIEGUE CONTROLADO (7G.5), SMOKE (7G.6) Y CIERRE
DOCUMENTAL (7G.7) COMPLETADOS Y CERRADOS (PASS). La autorización humana fue
concedida y `v0.1.0` se publicó en
`30a22844697e403d699926c2a5a0193f78a5bc71`. El autodeploy de producción desde
`main` está activo en Vercel y Railway; staging despliega `develop` en Vercel.*

Orden manual histórico de ejecución:

1. crear Vercel (pendiente), Railway backend (creado, 0 deploys) y MariaDB (creada 11.4) sin conectar todavía el dominio;
   *Nota 7G.3: `APP_KEY` de producción ha sido corregida operativamente a una clave Laravel válida (formato base64, adecuada para AES-256) sin deployment. Estado: RESUELTA a nivel de configuración/formato; pendiente de validación runtime mediante preflight tras el primer deployment. `APP_FAKER_LOCALE` ausente (no bloqueante). `SESSION_DOMAIN` ausente (fallback host-only). `CONTACT_NOTIFICATION_MAILER` ausente (fallback global). Variables `MEDIA_*` configuradas en Railway pero P1 de documentar en `.env.production.example`.*
2. cargar variables/secrets con todos los interruptores cerrados;
3. ejecutar preflight y construir artefactos; aceptar antes de migrar sólo el
   bloqueo backend esperado por esquema pendiente;
4. acreditar previamente el restore drill de staging y, si ya existe
   información productiva, completar el gate predeploy con dump lógico consistente,
   compresión, checksum y cifrado;
5. migrar MariaDB manualmente;
6. crear administrador;
7. validar `/up`, API y admin en URLs de proveedor;
8. configurar DNS sin alterar MX y esperar TLS válido;
9. desplegar frontend noindex y validar canonical/metadata/robots;
10. recrear CMS en borrador y publicar tras revisión;
11. activar schedules nativos, verificar la copia lógica/media y registrar su
    responsable;
12. ejecutar smoke no destructivo;
13. obtener aceptación humana;
14. activar indexación en una release separada;
15. activar Contacto, Escuela, identidad/notificaciones y scheduler, uno por
    uno y sólo después de sus gates.

Este orden histórico no consideraba 7F cerrada hasta completar y evidenciar
esas acciones. Los gates de despliegue y smoke quedaron satisfechos en
7G.5–7G.7; las capacidades que permanecen tras flags cerradas conservan sus
gates propios como trabajo post-MVP.

## Gate de staging de Noticias 7F.2E

7F.2E ha superado su aceptación funcional manual en staging. Su checklist se
ejecutó con la salvedad de recuperación que se explicita en el punto 1:

1. preflight completado; el backup previo permaneció aplazado bajo la premisa
   entonces vigente y no se acepta retrospectivamente como evidencia de
   recovery;
2. revisar `php artisan migrate:status` antes de cambiar el esquema;
3. ejecutar explícitamente `php artisan migrate --force`;
4. repetir `migrate:status` y confirmar la nueva migración;
5. ejecutar `php artisan deploy:check`;
6. crear una noticia borrador desde Blade;
7. confirmar que borrador, detalle e imagen no son públicos;
8. subir una portada de prueba sin personas a `media-staging`;
9. publicar dos noticias efectivas;
10. comprobar destacada, cards y orden cronológico en `/noticias`;
11. comprobar detalle, fecha, cuerpo, alt y crédito;
12. verificar el redirect y render de portada pública S3;
13. confirmar que JSON/API/HTML no exponen `image_key` ni procedencia/derechos;
14. programar una noticia futura y confirmar que permanece oculta;
15. reemplazar una portada y acreditar cleanup del objeto anterior;
16. eliminar una noticia y acreditar 404 y cleanup;
17. hacer redeploy y confirmar persistencia de filas y objetos vigentes;
18. revisar índice y detalle a 320 px sin overflow;
19. recorrer Navbar, listado y detalle sólo con teclado;
20. verificar canonical, Open Graph article, JSON-LD y limpieza en 404;
21. revisar logs saneados sin key, URL firmada, procedencia o PII;
22. comprobar sin regresión `/contenidos/prensa-media`, CMS, Sponsor y avatar;
23. obtener aprobación editorial y de derechos de las imágenes de prueba.

Un deploy marcado como `SUCCESS` no acredita que la migración se haya
ejecutado (como evidenció el error 500 inicial por la ausencia de la tabla `news_articles`, resuelto al aplicar `migrate --force`). Este gate y la aceptación humana de 7F.2E se consideran completados.
La salvedad del backup no reabre la feature, pero permanece dentro del P0
transversal de recuperación que debe ensayarse antes del Go.

## Despliegue de las noticias por bloques (N)

**En producción desde el 2026-12-30.** `develop` en `3ff2693` y `main` en `52857f3`, con árboles idénticos. Roberto comunicó
la aceptación de staging y de producción. [Evidencias y límites](05-testing.md#n43-y-n44--despliegue-aceptación-y-cierre).

- **Sin registro en el repositorio:** identificadores de los despliegues, copia previa, salida de la migración y
  `deploy:check`.
- **Migración:** `2026_12_29_000000_add_block_content_to_news_articles`, aditiva. No revertirla. La reversión se niega si hay
  noticias por bloques.
- **Vuelta atrás:** una versión anterior mostraría las noticias por bloques como texto. Mientras dure, no editarlas ni
  eliminarlas desde el panel.

## Comprobación de Open Graph en Vercel

**Sin evidencia específica de su ejecución.** La aceptación general de Roberto no detalla estos pasos. Sigue siendo el
procedimiento para acreditarlos o repetirlos tras un cambio del middleware.

`frontend/middleware.js` se despliega con el frontend. No necesita variables nuevas: usa `VITE_API_BASE_URL` y
`VITE_PUBLIC_SITE_URL`, que deben estar disponibles también en ejecución, no solo en el build. Requiere Node.js 22 o
superior en el proyecto. Desplegar antes el backend: sin `social_image`, el middleware no interviene.

Con cambios nuevos, primero en staging, con una noticia de texto y otra por bloques publicadas:

1. En el despliegue, confirmar que aparece el middleware y que el build termina sin avisos sobre él.
2. Pedir la noticia con un único `GET` y revisar en esa misma respuesta el estado `200`, las cabeceras de seguridad de
   `vercel.json` y, sin JavaScript, el título, `og:*` y `twitter:*`. No usar `curl -I`: envía `HEAD`, que el middleware no
   atiende, y sus cabeceras no serían las de la página que recibe el visitante. Con Deployment Protection, añadir la
   cabecera `x-vercel-protection-bypass` sin registrar su valor:

   ```bash
   RESPUESTA="$(mktemp -d)"
   curl -sS -D "$RESPUESTA/cabeceras.txt" -o "$RESPUESTA/pagina.html" "$SITE/noticias/<slug>"
   grep -iE '^(HTTP/|content-type|x-content-type-options|x-frame-options|referrer-policy|permissions-policy)' \
     "$RESPUESTA/cabeceras.txt"
   sed -n '/galotxas-head:start/,/galotxas-head:end/p' "$RESPUESTA/pagina.html"
   rm -r "$RESPUESTA"
   ```

3. Comprobar que `og:url` y `og:image` son HTTPS, que la imagen responde `200 image/jpeg` a 1200 × 630 px y menos de
   600 KB, y que staging conserva `noindex`.
4. Repetir con Home, `/noticias`, un slug inexistente, un borrador y una programada: etiquetas generales, sin datos de la
   noticia.
5. Confirmar en un navegador que la SPA carga y navega.
6. Sustituir la portada: `og:image` cambia y la URL anterior responde `404`.
7. Con la API de staging detenida, solo si se autoriza: la página carga con las etiquetas generales en unos dos segundos.
8. Revisar en los logs de Vercel que no hay errores ni agotamientos de tiempo.

WhatsApp y Facebook necesitan una URL accesible sin protección:

- **Facebook:** pasar la URL por el [depurador de contenido compartido](https://developers.facebook.com/tools/debug/) y
  pedir una nueva lectura si ya la había guardado.
- **WhatsApp:** enviar el enlace en un chat propio y revisar título, descripción e imagen. Conserva la vista previa
  anterior; para repetir la prueba, añadir un parámetro como `?v=2`.

Si el middleware fallara, basta retirarlo del frontend: la web sigue funcionando con las etiquetas generales.

## Gate de staging de Navegación CMS 7F.2F

Este checklist queda documentado para la futura promoción. Se ha ejecutado
con éxito en staging sobre datos temporales y sin seeders editoriales:

1. ejecutar `php artisan migrate:status`;
2. ejecutar `php artisan migrate --force`;
3. repetir `php artisan migrate:status` y confirmar la nueva migración;
4. crear una `CmsPage` temporal;
5. añadir contenido válido y publicarla;
6. crear un placement del slot Club;
7. activarlo;
8. verificar el item en API y Navbar;
9. comprobar el orden con dos items CMS temporales si procede;
10. navegar y verificar padre Club activo y `aria-current="page"` exacto;
11. pasar la página a borrador y comprobar que desaparece;
12. republicarla y comprobar que reaparece;
13. desactivar el placement y comprobar que desaparece;
14. reactivarlo y comprobar que reaparece;
15. eliminar el placement y comprobar que desaparece sin borrar la página;
16. verificar que una asignación de slug reservado es rechazada;
17. revisar el flujo a 320 px;
18. revisar teclado, Escape y retorno de foco;
19. comprobar intactos los cuatro hijos estructurales de Club;
20. comprobar intactos Noticias, Competición y Aprende;
21. comprobar degradación structural-first con API vacía/error cuando pueda
    hacerse sin alterar infraestructura;
22. hacer redeploy y confirmar persistencia de página y placement vigentes;
23. revisar logs saneados sin payloads, sesiones o datos editoriales privados;
24. eliminar placements y devolver/eliminar páginas temporales según las
    capacidades seguras disponibles.

`deploy SUCCESS != migrations applied`: 7F.2F ha acreditado explícitamente los
pasos de migración y el recorrido funcional en staging. Este gate y la
aceptación humana de 7F.2F se consideran completados.

## Smoke no destructivo post-deploy

- `/`, `/competicion`, Aprende, Manual y un documento Knowledge;
- `/escuela` visible pero inscripción cerrada;
- cuatro fachadas Club y Contacto cerrado;
- tres páginas Legal;
- `/up` mínimo y una lectura API pública;
- registro/login/logout/reset, Mi Panel y contratos 401/403/419;
- login Blade y navegación administrativa sin escrituras innecesarias;
- robots, ausencia/presencia esperada de sitemap, canonical y metadata;
- apex, redirect `www`, API y HTTPS sin mixed content;
- ninguna carga automática de recursos remotos retirada;
- Contacto, Escuela, identidad de menores y scheduler cerrados;
- logs sin PII/secrets y sin errores repetidos;
- cuando 7F.2B configure staging: `media:probe --temporary-url` correcto y sin
  objeto residual;
- para aceptar 7F.2C: crear dos Sponsors de prueba, comprobar orden, HTTPS y
  rejilla pre-footer; reemplazar logo y verificar cleanup; probar fechas,
  desactivación y 320 px; redeploy y confirmar persistencia; borrar ambos y
  verificar objetos ausentes; (Aceptación superada y bloque cerrado).
- para aceptar 7F.2D: ejecutar primero la consulta legacy; iniciar sesión con
  una cuenta sin depender de `Player`; subir una imagen real y comprobar
  objeto privado, `/me` sin key y foto visible mediante `200` desde la API, sin
  `302` ni `Location`; sustituir y verificar cleanup;
  borrar y verificar cleanup/fallback; repetir tras redeploy, a 320 px y por
  teclado; comprobar que ninguna API o vista pública publica la foto y que los
  logs no contienen key, token o PII;
- para aceptar 7F.2E: ejecutar íntegramente el gate anterior, incluida la
  migración explícita, publicación/orden, serving S3, programación,
  replace/delete con cleanup, redeploy, privacidad, SEO, 320 px, teclado y
  aprobación editorial;
- para aceptar 7F.2F: ejecutar íntegramente su checklist de 24 pasos, incluida
  migración explícita, publicación efectiva, orden structural-first,
  active/draft/republish, reserved, fail-soft, redeploy, 320 px, teclado y
  cleanup temporal;
- estado del último backup.

Las escrituras de aceptación se realizan primero en staging. Producción no usa
E2E, seeders ni cuentas con password por defecto.

## Riesgos y trabajo post-MVP

No quedan P0 abiertos para `v0.1.0`. Permanecen como riesgos aceptados o trabajo
posterior, sin bloquear la release publicada:

- el rollback rehearsal remoto de 7G.3 NO FUE EJECUTADO por excepción humana
  histórica; esta excepción no es un PASS y la estrategia DB sigue siendo
  forward-only;
- Contacto, inscripción de Escuela, identidad pública de menores y scheduler
  permanecen cerrados y requieren gates propios antes de activarse;
- HSTS/CSP, otros uploads, worker y scheduler continúan aplazados;
- la SPA mantiene metadata client-side y la respuesta HTTP de rutas React no
  constituye SSR;
- el frontend de producción no guarda Bearer desde J3 (ADR-060) y el Bearer legacy está retirado y purgado (0 PAT de usuario, ADR-061); `HasApiTokens` y la tabla permanecen intencionadamente;
- las prioridades P1/P2 de
  `29-mvp-final-acceptance-and-production-gate.md` permanecen post-MVP.

## Criterio de cierre de 7F.1

7F.1 sólo podía marcarse técnicamente completada cuando tests backend/frontend,
lint, builds normal y production-like noindex, SEO, Legal, Knowledge, hashes,
estatutos, E2E, imagen Railway, cachés, Pint, `php -l` y `git diff --check`
pasaran sin modificar `frontend/dist`, `knowledge/`, `legal/`, datos locales o
servicios externos. Ese cierre técnico no equivalía por sí solo a un
despliegue. El despliegue, 7G.7 y el MVP quedaron cerrados posteriormente; esta
reconciliación documental post-release no forma parte del contenido etiquetado
como `v0.1.0`.
