<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Entorno Galotxas

El backend se ejecuta con Compose en tres proyectos separados: `galotxas` para desarrollo, `galotxas-test` para PHPUnit y `galotxas-e2e` para Playwright. Los tests backend no forman parte del archivo Compose de desarrollo y nunca deben ejecutarse contra su base.

Desde la raíz del monorepo:

```bash
backend/scripts/run-tests.sh
backend/scripts/run-tests.sh --filter=School
```

El runner ordinario comprueba el Compose y la MariaDB aislada antes de
ejecutar PHPUnit. Requiere un proyecto vacío y retira por ID los recursos
de su sesión. El contrato de aislamiento y la recuperación tras el incidente
de 6C se mantienen en [aislamiento Docker](../docs/13-docker-environment-isolation.md).

### Recuperar una instalación local existente

Arranca Docker Desktop con integración WSL. Desde Bash/WSL, confirma el
volumen existente antes de arrancar la base. Si falta o su titularidad
difiere, detén este recorrido para decidir qué datos usar.

```bash
cd /home/robert/galotxas
dev=(docker compose --env-file /dev/null --project-name galotxas --file backend/docker/docker-compose.yml)
(
  set -e
  backend/docker/compose-isolation-guard.sh local-daemon
  test "$(docker volume inspect --format '{{index .Labels "com.docker.compose.project"}} {{index .Labels "com.docker.compose.volume"}}' galotxas_galotxas_db_data)" = 'galotxas galotxas_db_data'
  lock_checksum="$(sha256sum backend/composer.lock)"
  "${dev[@]}" run --rm --build --no-deps --user "$(id -u):$(id -g)" app \
    composer install --no-interaction --prefer-dist
  sha256sum --check <<< "${lock_checksum}"
  python3 - <<'PY'
import json
from pathlib import Path

backend = Path("backend")
lock = json.loads((backend / "composer.lock").read_text())
installed = json.loads((backend / "vendor/composer/installed.json").read_text())
extras = {"laravel/boost", "laravel/mcp", "laravel/roster", "composer/semver", "orchestra/sidekick"}
manifest = (backend / "bootstrap/cache/packages.php").read_text()
if ({(p["name"], p["version"]) for p in installed["packages"]}
        != {(p["name"], p["version"]) for p in lock["packages"] + lock["packages-dev"]}
        or not installed["dev"]
        or any((backend / "vendor" / name).exists() or name in manifest for name in extras)):
    raise SystemExit("Vendor o el manifiesto de Laravel aún difieren del lock.")
print("Vendor coincide con el lock y se retiraron los cinco paquetes adicionales.")
PY
  "${dev[@]}" up -d
)
```

Confirma el montaje real de la base y el destino efectivo de Laravel. La
consulta identifica la instancia antes de pedir el estado de migraciones.

```bash
(
  set -e
  db_id="$("${dev[@]}" ps -q db)"
  test "$(docker inspect --format '{{range .Mounts}}{{if eq .Destination "/var/lib/mysql"}}{{.Type}} {{.Name}}{{end}}{{end}}' "${db_id}")" = 'volume galotxas_galotxas_db_data'
  db_hostname="$(docker inspect --format '{{.Config.Hostname}}' "${db_id}")"
  "${dev[@]}" exec -T --user laravel -e "EXPECTED_LOCAL_DB_HOSTNAME=${db_hostname}" app php <<'PHP'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$config = $app['config'];
$connection = $config->get('database.connections.mariadb');
if (!$app->environment('local') || $config->get('database.default') !== 'mariadb'
    || $connection['driver'] !== 'mariadb' || $connection['host'] !== 'db'
    || (string) $connection['port'] !== '3306' || $connection['database'] !== 'galotxas'
    || !empty($connection['url']) || !empty($connection['unix_socket'])
    || !empty($connection['read']) || !empty($connection['write'])) {
    fwrite(STDERR, "Destino Laravel ajeno a la instalación local.\n");
    exit(1);
}
$db = $app['db']->connection();
$who = $db->getPdo()->query('SELECT DATABASE(), @@hostname, VERSION()')->fetch(PDO::FETCH_NUM);
if ($who[0] !== 'galotxas' || $who[1] !== getenv('EXPECTED_LOCAL_DB_HOSTNAME')
    || !str_contains($who[2], 'MariaDB')) {
    fwrite(STDERR, "MariaDB ajena a la instalación local.\n");
    exit(1);
}
echo "MariaDB local y volumen de desarrollo verificados.\n";
PHP
  "${dev[@]}" exec -T --user laravel app php artisan migrate:status
)
```

Para preparar ambos journals antes de una migración posterior, conserva el
`.env` y su clave. Comprueba cualquier ruta ya declarada antes de añadir
la que falte.

```bash
(
  set -e
  while IFS= read -r setting; do
    key="${setting%%=*}"
    if rg -q "^[[:space:]]*${key}=" backend/.env; then
      rg -qxF "${setting}" backend/.env
    else
      printf '\n%s\n' "${setting}" >> backend/.env
    fi
  done <<'ENV'
LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY=/var/www/storage/logs/league-provenance-migration
RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY=/var/www/storage/logs/result-revision-migration
ENV
  install -d -m 0700 backend/storage/logs/{league-provenance-migration,result-revision-migration}
)
curl -fsS http://localhost:8080/up
(cd frontend && node --version && npm run dev)
```

Vite requiere Node 22.12 o posterior dentro de la rama 22. Abre
`http://localhost:5173` para usar el origen CORS y de sesión local.

## Preparación local del journal de migración B2.c2

Antes de `composer setup` o del primer `php artisan migrate`, configura
`LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY` y crea el directorio. No se
crea automáticamente ni existe fallback. El journal debe sobrevivir al proceso
y al recrear el contenedor local; no lo elimines para reintentar una migración
fallida. Inspección y recuperación: [documento 36](../docs/36-league-provenance-and-official-evidence.md).

Para la instalación Docker de desarrollo autorizada por el operador, desde la
raíz del repositorio:

```bash
install -d -m 0700 backend/storage/logs/league-provenance-migration
```

La variable de `backend/.env.example` apunta a
`/var/www/storage/logs/league-provenance-migration`: corresponde a ese directorio
del host mediante el bind mount existente. Si `.env` ya existía, incorpora la
variable explícitamente. Confirma `APP_ENV=local`, `DB_CONNECTION=mariadb`,
`DB_HOST=db`, `DB_PORT=3306`, `DB_DATABASE=galotxas` y `DB_USERNAME=galotxas`
antes de la migración normal. El usuario que la ejecuta debe poder escribir
en el directorio; usar laravel conserva la propiedad local de los archivos
0600 del journal en el bind mount:

```bash
docker compose --project-name galotxas --file backend/docker/docker-compose.yml exec --user laravel app php artisan migrate
```

Si se usa `composer setup` desde Bash/WSL con PHP, Composer, Node y dependencias
locales disponibles, la ruta del journal debe ser absoluta en WSL y la conexión
debe usar el puerto local publicado por el Compose de desarrollo. Desde backend:

```bash
install -d -m 0700 storage/logs/league-provenance-migration
export LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY="$PWD/storage/logs/league-provenance-migration"
APP_ENV=local DB_CONNECTION=mariadb DB_HOST=127.0.0.1 DB_PORT=3307 DB_DATABASE=galotxas DB_USERNAME=galotxas composer setup
```

`composer setup` instala dependencias, genera clave, migra y construye assets;
no es un comando de pruebas ni se debe ejecutar contra otra instalación. El
ejecutor sólo acepta las conexiones locales anteriores (también localhost:3307)
y los destinos exactos de los runners aislados. Una configuración desconocida,
URL/socket alternativos, usuario/base incorrectos o journal ausente abortan.

PHPUnit suministra un journal temporal por proceso. E2E configura un tmpfs
propio del servicio app para el journal y una base distinta también en tmpfs;
el runner valida el aislamiento y ejecuta la migración con `APP_ENV=e2e`.
Esos journals son fixtures del stack desechable, sin valor operacional remoto.

**Bloqueo remoto vigente:** B2.c2 no puede ejecutarse en Railway staging ni
producción. Un `migrate --force` normal se detendrá en esta migración y no
ejecutará las pendientes posteriores. Se necesita un procedimiento remoto
independientemente revisado y autorizado de forma específica. No hay bypass,
fallback ni autorización remota derivada de la aprobación local.

## Contacto institucional

Laravel incluye la operación de `ContactRequest`: consentimiento versionado,
persistencia local como recepción, POST protegido, configuración fail-closed,
notificación auxiliar con estado y reintento, bandeja Blade, cierre, retención,
hold y anonimización. Se mantiene desactivada por defecto mediante
`CONTACT_FORM_ENABLED=false`; destinatario, remitente, mailer y estados nunca
se exponen en la API. Consulta el contrato histórico en
[`docs/17-club-technical-preparation-and-contact.md`](../docs/17-club-technical-preparation-and-contact.md)
y su consumo público en
[`docs/18-club-public-facades.md`](../docs/18-club-public-facades.md). El entorno
E2E habilita el formulario sólo dentro de su base temporal protegida; el default
de cualquier otro entorno continúa siendo `false`.
La operación vigente y los gates de 7F están en
[`docs/24-contact-operation-and-privacy-layer.md`](../docs/24-contact-operation-and-privacy-layer.md).

## Escuela de Galotxas

La recepción pública de Escuela es fail-closed. Su default es
`SCHOOL_ENROLLMENT_ENABLED=false` y `SchoolEnrollmentAvailabilityService`
combina la flag con programa público, contenido, ubicación, nivel/horario y
aviso vigente. Los contactos de inscripción y del programa son privados y no
se serializan en `GET /api/v1/school`. El comando
`school:purge-expired --dry-run` permite auditar vencimientos sin modificar
datos; no está conectado al scheduler. La preparación y los gates productivos
se documentan en
[`docs/26-school-operational-readiness.md`](../docs/26-school-operational-readiness.md).

## Privacidad técnica

Las respuestas anónimas de competición usan Resources con listas cerradas y
`PublicPlayerIdentityService`: un adulto aparece mediante alias o nombre e
inicial del primer apellido. Un menor sólo usa el modo de una
`PublicIdentityAuthorization` efectiva; sin vínculo, confirmación, revisión,
conformidad 14–17, versión o vigencia produce `Participante`. La fecha de
nacimiento y la evidencia privada no forman parte de esa proyección. Los
contratos autenticados y la administración Blade conservan su información.

Los flags `PUBLIC_IDENTITY_AUTHORIZATION_ENABLED` y
`PUBLIC_IDENTITY_NOTIFICATION_ENABLED` son `false` por defecto. La solicitud
opcional nace desde Escuela, se vincula manualmente con un jugador, usa tokens
hash de un solo uso y se revisa en
`/admin/public-identity-authorizations`. No existe proveedor productivo de
correo configurado. El contrato completo está en
[`docs/23-verifiable-minor-public-identity.md`](../docs/23-verifiable-minor-public-identity.md).

El layout administrativo carga únicamente `public/css/admin.css` y
`public/js/admin.js`. No depende de Google Fonts, Bunny Fonts, jsDelivr ni otro
CDN al renderizarse. El alcance y los riesgos residuales se documentan en
[`docs/21-privacy-hardening-and-public-identity.md`](../docs/21-privacy-hardening-and-public-identity.md).

## Preparación de staging y producción

`Dockerfile`, `railway.json` y `docker/production/` preparan un único servicio
Laravel para Railway con Nginx, PHP-FPM, puerto dinámico, logs a `stderr`,
cachés de configuración/rutas/vistas y liveness mínima en `/up`. El arranque
no ejecuta migraciones: en staging y producción se revisan y aplican
manualmente con `migrate:status` y `migrate --force`.
Esta descripción general está subordinada al bloqueo B2.c2 indicado arriba:
actualmente `migrate --force` no puede superar esa migración en remotos.

Antes de desplegar, completa `.env.staging.example` o
`.env.production.example` fuera de Git y ejecuta:

```bash
php artisan deploy:check
php artisan admin:create
```

El preflight es de sólo lectura, no imprime secretos y bloquea una clave,
URLs, MariaDB, CORS, cookies, proxies, logs, caché, filesystem o flags
inseguros. `--allow-live-features` sólo se usa en una activación posterior para
validar las dependencias de Contacto, Escuela, identidad y correo. El comando
de administrador pide una contraseña robusta de forma oculta y no eleva una
cuenta normal ya existente.

El despliegue, DNS, backups, restore, CMS manual y activación gradual se
documentan en
[`docs/27-production-readiness-and-deployment-runbook.md`](../docs/27-production-readiness-and-deployment-runbook.md).

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).

## Persistencia CREATE-only de revisiones — B2.c2b etapa 1

La migración posterior a c2 requiere además
`RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY`: directorio absoluto existente y
durable, independiente del journal c2, sin fallback ni creación automática.
El ejemplo `.env.example` sólo declara una ruta; no autoriza migrar desarrollo
persistente. En esta etapa las ejecuciones verificadas se limitan a MariaDB
11.4 desechable mediante el runner oficial de pruebas. PHPUnit crea su propio
directorio y E2E declara un tmpfs separado.

El ejecutor es forward-only y no compensa mediante DROP: ante cualquier fallo
tras CREATE conserva esquema/journal y exige recuperación manual autorizada.
No reintentar ni adoptar tablas existentes. Railway sigue bloqueado tanto por
c2 como por el gate propio c2b. No se activa ningún writer ni guard E6.
Contrato y recuperación: [documento 37](../docs/37-result-revision-persistence.md).
