#!/usr/bin/env python3
"""Prueba scripts/acceptance-db.py con datos sintéticos y recursos propios.

Uso: python3 -I -B backend/docker/test-acceptance-db.py [parte]
Partes independientes, ejecutables a la vez: base, rechazos, fallo, migracion,
discrepancias, habilitacion, aplicacion, parada y escenario. `aplicacion` ocupa los puertos locales 8091 y 5184 y
usa el Chromium de Playwright ya instalado.
Sin argumento ejecuta todas en serie.
Requiere vendor y node_modules instalados y las imágenes locales galotxas-app,
mariadb:11.4, nginx:1.27-alpine y node:24-bookworm-slim.
"""
import contextlib
import copy
import http.client
import importlib.util
import io
import json
import os
from pathlib import Path
import pty
import re
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import urllib.parse

BACKEND = Path(__file__).resolve().parent.parent
TOOL = BACKEND / 'scripts/acceptance-db.py'
spec = importlib.util.spec_from_file_location('acceptance_db', TOOL)
tool = importlib.util.module_from_spec(spec)
spec.loader.exec_module(tool)

PART = sys.argv[1] if len(sys.argv) > 1 else 'todas'
MODE = {'todas': 'synthetic', 'base': 'synthetic', 'rechazos': 'synthetic-b', 'fallo': 'synthetic-c', 'migracion': 'synthetic-d',
        'discrepancias': 'synthetic-e', 'habilitacion': 'synthetic-f', 'aplicacion': 'synthetic-g', 'parada': 'synthetic-h', 'escenario': 'synthetic-i'}[PART]
FIXTURE = MODE.replace('synthetic', 'galotxas-g05c-fixture')
LABEL = f'{tool.LABEL}={FIXTURE}'
ENV = tool.Env(MODE)
PASSWORD = 'Sentinel-Password-1'
SENTINELS = ('SENTINEL', 'sentinel', PASSWORD)
passed = 0
outputs = []


def ok(condition, label, detail=''):
    global passed
    if not condition:
        raise SystemExit(f'FALLO: {label}\n{detail}')
    passed += 1
    print(f'ok {passed} - {label}', flush=True)


def docker(*args, data=None, check=True):
    done = subprocess.run(['docker', *args], input=data, capture_output=True)
    if check and done.returncode:
        raise SystemExit(f'docker {args[0]}: {done.stderr.decode()[-600:]}')
    return done.stdout


def run(command, *args):
    done = subprocess.run([sys.executable, '-I', '-B', str(TOOL), MODE, command, *map(str, args)],
                          capture_output=True, text=True, stdin=subprocess.DEVNULL)
    outputs.append(done.stdout + done.stderr)
    return done.returncode, done.stdout + done.stderr


def go(command, *args):
    code, text = run(command, *args)
    ok(code == 0 and 'DICTAMEN: GO' in text, f'{command}: GO', text)
    return text


def stops(label, reason, command, *args):
    code, text = run(command, *args)
    ok(code == 1 and reason in text and 'DICTAMEN: NO-GO' in text and 'DICTAMEN: GO' not in text, label, text)
    return text


def raises(label, reason, function, *args):
    try:
        with contextlib.redirect_stdout(io.StringIO()):
            function(*args)
    except tool.Stop as error:
        return ok(reason in str(error), label, str(error))
    ok(False, label, 'no se detuvo')


def query(statement):
    return tool.sql(ENV.load()['container_id'], statement, tool.DATABASE)


def build_fixture(directory):
    """Esquema de las migraciones de producción, filas centinela y mariadb-dump como en backup.sh."""
    paths = sorted(p for p in tool.MIGRATIONS.glob('*.php') if p.stem <= tool.LAST_PRODUCTION_MIGRATION)
    docker('network', 'create', '--internal', '--label', LABEL, FIXTURE)
    docker('run', '-d', '--name', FIXTURE + '-db', '--network', FIXTURE, '--network-alias', 'test-db', '--label', LABEL,
           '--tmpfs', '/var/lib/mysql', '--log-driver', 'none', '--pull', 'never', '-e', 'MARIADB_DATABASE=galotxas',
           '-e', 'MARIADB_USER=galotxas', '-e', 'MARIADB_PASSWORD=fixture', '-e', 'MARIADB_ROOT_PASSWORD=fixture', tool.IMAGE)
    for _ in range(60):
        if subprocess.run(['docker', 'exec', FIXTURE + '-db', 'healthcheck.sh', '--connect', '--innodb_initialized'],
                          capture_output=True).returncode == 0:
            break
        time.sleep(1)
    mounts = [f'--volume={BACKEND / d}:/var/www/{d}:ro' for d in
              ('app', 'config', 'database', 'routes', 'resources', 'vendor', 'public', 'artisan', 'composer.json',
               'bootstrap/app.php', 'bootstrap/providers.php')]
    scratch = [f'--tmpfs={d}:uid=1000,gid=1000' for d in ('/tmp', '/var/www/storage', '/var/www/bootstrap/cache')]
    variables = ['APP_ENV=testing', 'APP_KEY=base64:' + 'A' * 43 + '=', 'DB_CONNECTION=mariadb', 'DB_HOST=test-db',
                 'DB_DATABASE=galotxas', 'DB_USERNAME=galotxas', 'DB_PASSWORD=fixture', 'CACHE_STORE=array',
                 'LOG_CHANNEL=null', 'HOME=/tmp']
    php = ['run', '--rm', '--name', FIXTURE + '-php', '--network', FIXTURE, '--label', LABEL, '--user', '1000:1000', '--read-only', '--pull', 'never']
    docker(*php, *mounts, *scratch, *(f'--env={v}' for v in variables), 'galotxas-app:latest', 'php', 'artisan', 'migrate',
           '--force', *(f'--path=database/migrations/{p.name}' for p in paths))
    hashed = docker('run', '--rm', '--network', 'none', '--pull', 'never', 'galotxas-app:latest', 'php', '-r',
                    f"echo password_hash('{PASSWORD}', PASSWORD_BCRYPT, ['cost' => 12]);").decode()
    rows = f"""
INSERT INTO users (id,name,email,password,role,remember_token) VALUES
 (1,'SENTINEL Ñandú','sentinel1@example.test','{hashed}','admin','SENTINEL-remember'),
 (2,'SENTINEL Dos','sentinel2@example.test','{hashed}','user',NULL),
 (3,'SENTINEL\\tTab\\nLinea','sentinel3@example.test','{hashed}','user','SENTINEL-r3');
INSERT INTO players (id,user_id,slug,nickname,birth_date,gender) VALUES
 (1,1,'p1','SENTINEL-a','1980-01-01','male'),(2,2,'p2','SENTINEL-b','1990-01-01','male'),(3,3,'p3','SENTINEL-c','2014-01-01','female');
INSERT INTO seasons (id,name) VALUES (1,'T');
INSERT INTO championships (id,season_id,name,slug,type,status) VALUES (1,1,'C','c','singles','finished');
INSERT INTO categories (id,championship_id,name,slug,gender) VALUES (1,1,'K','k','male'),(2,1,'L','l','male');
INSERT INTO category_entries (id,category_id,entry_type,player_id) VALUES (1,1,'player',1),(2,1,'player',2);
INSERT INTO rounds (id,category_id,name) VALUES (1,1,'J1');
INSERT INTO game_matches (id,round_id,home_entry_id,away_entry_id,home_score,away_score,winner_entry_id,status) VALUES (1,1,1,2,10,4,1,'validated');
INSERT INTO category_official_results (id,category_id,competition_part,version,status,officialized_at,officialized_by_user_id,officialized_by_name_snapshot,source_digest)
 VALUES (1,1,'league',1,'official','2026-12-01 10:00:00',1,'SENTINEL Ñandú',REPEAT('a',64));
INSERT INTO category_official_result_match_snapshots (official_result_id,source_game_match_id,home_entry_id,away_entry_id,home_score,away_score,winner_entry_id) VALUES (1,1,1,2,10,4,1);
INSERT INTO public_identity_authorizations (id,player_id,scope,mode,state,guardian_email,guardian_name,guardian_relationship,guardian_authority_declared_at,notice_id,notice_version,requested_at,confirmation_token_hash,confirmation_token_expires_at)
 VALUES (1,3,'public_competition_identity','alias','pending','sentinel-g@example.test','SENTINEL Tutor','tutor','2026-12-01','n','1','2026-12-01',REPEAT('b',64),'2027-01-01');
INSERT INTO public_identity_authorization_events (public_identity_authorization_id,type,occurred_at) VALUES (1,'requested','2026-12-01');
INSERT INTO contact_requests (id,name,email,consent_at,ip_hash) VALUES (1,'SENTINEL','sentinel-c@example.test','2026-12-01',REPEAT('c',64));
INSERT INTO contact_request_events (contact_request_id,type,occurred_at) VALUES (1,'received','2026-12-01');
INSERT INTO school_programs (id,name) VALUES (1,'E');
INSERT INTO school_enrollments (id,school_program_id,requested_at) VALUES (1,1,'2026-12-01');
INSERT INTO sessions VALUES ('SENTINEL-session',1,'203.0.113.9','ua','SENTINEL',1);
INSERT INTO personal_access_tokens (tokenable_type,tokenable_id,name,token) VALUES ('App\\\\Models\\\\User',1,'t',REPEAT('d',64));
INSERT INTO password_reset_tokens VALUES ('sentinel1@example.test','SENTINEL-reset',NOW());
INSERT INTO jobs (queue,payload,attempts,available_at,created_at) VALUES ('default','SENTINEL',0,1,1);
INSERT INTO job_batches (id,name,total_jobs,pending_jobs,failed_jobs,failed_job_ids,created_at) VALUES ('SENTINEL','b',1,1,0,'[]',1);
INSERT INTO failed_jobs (uuid,connection,queue,payload,exception) VALUES ('u','c','q','SENTINEL','SENTINEL');
INSERT INTO cache VALUES ('SENTINEL','v',1); INSERT INTO cache_locks VALUES ('SENTINEL','o',1);
"""
    docker('exec', '-i', FIXTURE + '-db', 'mariadb', '-uroot', '-pfixture', '--default-character-set=utf8mb4', 'galotxas', data=rows.encode())
    export = ['exec', FIXTURE + '-db', 'mariadb-dump', '-uroot', '-pfixture', '--single-transaction', '--quick', '--skip-lock-tables',
              '--routines', '--triggers', '--events', '--hex-blob', '--skip-comments', '--default-character-set=utf8mb4',
              '--databases', 'galotxas']
    dump = docker(*export).decode()
    # Competición oficializada por los escritores v1 de producción.
    docker('exec', '-i', FIXTURE + '-db', 'mariadb', '-uroot', '-pfixture', 'galotxas',
           data=b'DELETE FROM category_official_result_match_snapshots; DELETE FROM category_official_results;')
    code = directory / 'code'
    code.mkdir()
    archive = tool.git('archive', '--format=tar', tool.PRODUCTION_COMMIT, *(f'backend/{d}' for d in tool.RUNTIME))
    subprocess.run(['tar', '-x', '-C', str(code)], input=archive, check=True)
    old = [f'--volume={code / "backend" / d}:/var/www/{d}:ro' for d in tool.RUNTIME] + [f'--volume={BACKEND / "vendor"}:/var/www/vendor:ro']
    counts = docker(*php, *old, f'--volume={BACKEND / "docker/acceptance-fixture.php"}:/fixture.php:ro', *scratch,
                    *(f'--env={v}' for v in variables), 'galotxas-app:latest', 'php', '/fixture.php')
    ok(counts == b'4 18\n', 'fixture: cuatro resultados oficiales v1 y 18 snapshots, sin los terceros puestos', counts)
    official = docker(*export).decode()
    digest = docker('exec', FIXTURE + '-db', 'mariadb', '-uroot', '-pfixture', '-N', '-e',
                    "SELECT source_digest FROM galotxas.category_official_results WHERE competition_part='cup' LIMIT 1").decode().strip()
    collation = 'COLLATE utf8mb4_uca1400_ai_ci */'
    ok(official.count(collation) == 1 and official.count(digest) == 1, 'variantes de la fixture sustituibles')
    variants = {
        'good': dump,
        'duplicate': dump.replace('/*M!100616 SET NOTE_VERBOSITY=@OLD', "INSERT INTO `users` SELECT * FROM `users` WHERE id=1;\n/*M!100616 SET NOTE_VERBOSITY=@OLD"),
        'other-database': dump + 'CREATE DATABASE `mysql2`;\n',
        'official': official,
        'collation': official.replace(collation, 'COLLATE utf8mb4_unicode_ci */'),
        'digest': official.replace(digest, 'f' * 64),
        'withdrawn': official + "UPDATE `category_entries` SET `status`='withdrawn' WHERE `id`=1;\n",
        'trigger': dump + 'CREATE TRIGGER x BEFORE DELETE ON sessions FOR EACH ROW SET @x=1;\n',
    }
    for name, text in variants.items():
        (directory / f'{name}.sql').write_text(text)
        (directory / f'{name}.sql').chmod(0o600)


def remove_fixture():
    for kind, listing, command in (('container', ('ps', '-aq'), ('rm', '-f')), ('network', ('network', 'ls', '-q'), ('network', 'rm'))):
        for item in docker(*listing, '--filter', f'label={LABEL}').decode().split():
            docker(*command, item)


def contract_cases():
    ok(tool.excluded(ENV.state_dir) and tool.excluded(tool.Env('real').state_dir) and tool.excluded(tool.REAL_DUMP),
       'directorios privados y copia real excluidos del backup de WSL')
    ok(not tool.excluded(tool.HOME / 'galotxas-backups/otro.sql') and not tool.excluded(tool.REAL_DUMP, Path('/nonexistent')),
       'una ruta no excluida se detecta')
    ENV.state_dir.mkdir(mode=0o700, parents=True, exist_ok=True)
    ENV.secrets.mkdir(mode=0o700, exist_ok=True)
    for name in ('root_password', 'app_password'):
        tool.write_private(ENV.secrets / name, 'x')
    config = json.loads(tool.compose(ENV, 'config', '--format', 'json').stdout)
    tool.verify_config(ENV, config)
    raises('configuracion de otro proyecto rechazada', 'contrato', tool.verify_config, tool.Env('real'), config)
    for label, change in {
        'puerto publicado': lambda c: c['services']['db'].update(ports=[{'target': 3306}]),
        'socket Docker montado': lambda c: c['services']['db']['volumes'].append({'type': 'bind', 'source': '/var/run/docker.sock', 'target': '/s'}),
        'red no interna': lambda c: c['networks']['data'].update(internal=False),
        'volumen de desarrollo': lambda c: c['volumes']['db_data'].update(name=tool.DEV_VOLUME),
        'servicio adicional': lambda c: c['services'].update(app={}),
        'reinicio automatico': lambda c: c['services']['db'].update(restart='always'),
    }.items():
        changed = copy.deepcopy(config)
        change(changed)
        raises(f'{label}: rechazado', 'contrato', tool.verify_config, ENV, changed)
    shutil.rmtree(ENV.secrets)
    example = dict(line.split('=', 1) for line in (BACKEND / 'docker/acceptance.env.example').read_text().splitlines()
                   if line and not line.startswith('#'))
    ok(all(example[k] == '' for k in example if re.search('KEY|PASSWORD|SECRET|URL$', k) and not k.endswith(('APP_URL', 'FRONTEND_URL')))
       and example['APP_DEBUG'] == 'false' and example['MAIL_MAILER'] == 'array' and example['QUEUE_CONNECTION'] == 'sync'
       and all(example[k] == 'false' for k in example if k.endswith('_ENABLED') and k != 'SPA_SESSION_AUTH_ENABLED'), 'ejemplo sin secretos ni efectos externos')


def real_trace():
    """Identidad del proyecto real por metadatos, sin leer su base ni sus archivos."""
    env = tool.Env('real')
    container, volume, state = tool.inspect('container', env.container), tool.inspect('volume', env.volume), env.state_dir / 'state.json'
    return (sorted(map(sorted, tool.owned(env).values())), container and [container['Id'], container['State']['StartedAt']],
            volume and volume['CreatedAt'], state.exists() and state.stat().st_mtime_ns)


def real_cases(directory):
    before = real_trace()
    for command in ('prepare', 'migrate-preflight', 'migrate', 'migrate-validate', 'app-start', 'app-admin', 'app-open', 'app-stop'):
        done = subprocess.run([sys.executable, '-I', '-B', str(TOOL), 'real', command], capture_output=True, text=True, stdin=subprocess.DEVNULL)
        ok(done.returncode == 1 and 'terminal interactiva' in done.stdout, f'modo real rechazado sin terminal: {command}')
    pid, fd = pty.fork()
    if pid == 0:
        os.execv(sys.executable, [sys.executable, '-I', '-B', str(TOOL), 'real', 'prepare'])
    os.write(fd, b'prepare galotxas\n')
    text = b''
    with contextlib.suppress(OSError):
        while block := os.read(fd, 4096):
            text += block
    status = os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1])
    ok(status == 1 and b'confirmacion no recibida' in text, 'modo real rechazado con otra frase')
    raises('modo real rechaza otro dump', 'copia autorizada', tool.open_dump, tool.Env('real'), directory / 'good.sql')
    raises('modo sintetico rechaza el directorio de backups', 'no admite', tool.open_dump, ENV, tool.HOME / 'galotxas-backups/x.sql')
    ok(real_trace() == before, 'proyecto real sin cambios')


def network_case():
    docker('network', 'connect', 'bridge', FIXTURE + '-db')
    raises('contenedor con salida externa detectado', 'sin salida externa', tool.isolation, FIXTURE + '-db')
    docker('network', 'disconnect', 'bridge', FIXTURE + '-db')


def main_cycle(directory):
    stops('restore sin preparar', 'sin preparar', 'restore', directory / 'good.sql')
    go('prepare')
    stops('segundo prepare', 'ya existen recursos', 'prepare')
    state = ENV.load()
    dev = tool.inspect('container', 'galotxas-db-1')
    if dev:
        raises('contenedor de desarrollo como destino', 'no coinciden', tool.target, ENV, {**state, 'container_id': dev['Id']})
    raises('volumen recreado', 'no coinciden', tool.target, ENV, {**state, 'volume_created': 'x'})
    docker('network', 'connect', ENV.network, FIXTURE + '-db')
    stops('contenedor ajeno en la red', 'no coinciden', 'restore', directory / 'good.sql')
    docker('network', 'disconnect', ENV.network, FIXTURE + '-db')
    stops('dump con otra base', 'base prevista', 'restore', directory / 'other-database.sql')
    (directory / 'good.sql').chmod(0o644)
    stops('dump legible por otros', 'privado', 'restore', directory / 'good.sql')
    (directory / 'good.sql').chmod(0o600)
    (directory / 'link.sql').symlink_to(directory / 'good.sql')
    stops('dump mediante enlace simbolico', 'fallo interno (OSError)', 'restore', directory / 'link.sql')
    ok(ENV.load()['phase'] == 'isolated', 'los rechazos previos no cambian la fase')
    stops('validate antes de verificar', 'no esta verificada', 'validate')
    stops('grant antes de verificar', 'no esta verificada', 'grant')

    go('restore', directory / 'good.sql')
    stops('segundo restore', 'recien preparado', 'restore', directory / 'good.sql')
    before, after = tool.references(ENV)
    changed = tool.differences(before, after)
    ok(set(changed) == set(tool.EMPTIED) | set(tool.CLEARED), 'solo cambian las tablas autorizadas', changed)
    ok(changed['users'] == ['password', 'remember_token'] and changed['public_identity_authorizations'] == ['confirmation_token_hash'],
       'solo cambian las columnas autorizadas', changed)
    ok(all(before[t]['rows'] for t in tool.EMPTIED), 'las tablas vaciadas tenian datos')
    ok(query("SELECT state, confirmation_token_expires_at FROM public_identity_authorizations;") == [['pending', '2027-01-01 00:00:00']]
       and query('SELECT (SELECT COUNT(*) FROM contact_requests),(SELECT COUNT(*) FROM contact_request_events),(SELECT COUNT(*) FROM school_enrollments);') == [['1', '1', '1']],
       'autorizaciones, contacto y Escuela conservados')
    stored = query('SELECT DISTINCT password FROM users;')
    verdict = docker('run', '--rm', '-i', '--network', 'none', '--pull', 'never', 'galotxas-app:latest', 'php', '-r',
                     "$h=trim(fgets(STDIN)); echo password_get_info($h)['algoName'], password_verify('" + PASSWORD + "',$h)?'si':'no', password_needs_rehash($h,PASSWORD_BCRYPT,['cost'=>12])?'si':'no';",
                     data=stored[0][0].encode()).decode()
    ok(len(stored) == 1 and verdict == 'bcryptnono', 'contrasena original inutil y hash compatible con Laravel', verdict)
    login = ['exec', ENV.load()['container_id'], 'sh', '-c',
             'MYSQL_PWD="$(cat /run/secrets/app_password)" mariadb --no-defaults -h127.0.0.1 -ugalotxas -N -e "SELECT COUNT(*) FROM $1.$2"', '_']
    ok(docker(*login, 'galotxas', 'users', check=False) == b'', 'usuario de aplicacion sin acceso antes de grant')
    text = go('validate')
    ok('migraciones: 54 (previstas 54, faltan 0, sobran 0)' in text and '1 | 1 | 1/1 | league | 1 | official | 1 | 0 | 0 | 1' in text
       and '2 | 1 | 0/0 | sin oficializar' in text and 'sin huerfanos: 74/74' in text and 'CHECK cumplidos: 25/25' in text,
       'validacion agregada completa', text)
    go('check')
    go('grant')
    ok(docker(*login, 'galotxas', 'users') == b'3\n' and docker(*login, 'mysql', 'user', check=False) == b'',
       'usuario de aplicacion limitado a su base')
    go('check')

    query("UPDATE users SET email='SENTINEL-cambio' WHERE id=2; SELECT 1;")
    stops('cambio no autorizado detectado', 'referencia 2', 'check')
    cid, key = state['container_id'], bytes.fromhex(state['key'])
    ok(tool.unexpected(before, tool.reference(cid, key)) == {'users': ['email']}, 'columna no autorizada identificada')
    query('SET foreign_key_checks=0; DELETE FROM players WHERE id=2; SELECT 1;')
    text = stops('huerfanos detectados', 'validacion sin escrituras', 'validate')
    ok('FALLO claves foraneas' in text and 'category_entries.' in text, 'clave foranea afectada identificada', text)

    docker('volume', 'create', '--label', f'com.docker.compose.project={ENV.project}', ENV.project + '_ajeno')
    try:
        stops('destroy con un recurso ajeno', 'no se elimina nada', 'destroy')
        ok(bool(tool.inspect('container', ENV.container)), 'el rechazo de destroy no elimina nada')
    finally:
        docker('volume', 'rm', ENV.project + '_ajeno')
    go('destroy')


def failing_cycles(directory):
    go('prepare')
    text = stops('error de importacion', 'error 1062 (23000), linea', 'restore', directory / 'duplicate.sql')
    ok('Duplicate' not in text, 'error de importacion reducido a codigo y linea', text)
    ok((ENV.state_dir / 'import.err').stat().st_mode & 0o777 == 0o600, 'detalle del error en archivo privado')
    stops('sin reintento tras un fallo', 'fase actual: importing', 'restore', directory / 'good.sql')
    ok(bool(tool.inspect('volume', ENV.volume)), 'el fallo conserva el entorno')
    go('destroy')

    go('prepare')
    stops('trigger inesperado', 'sin triggers', 'restore', directory / 'trigger.sql')
    raises('neutralizacion fallida', 'consulta fallida: error 1406', tool.neutralize, ENV.load()['container_id'], 'x' * 300)
    ok(query('SELECT (SELECT COUNT(*) FROM sessions),(SELECT COUNT(*) FROM users WHERE remember_token IS NOT NULL);') == [['1', '2']],
       'neutralizacion fallida revertida por completo')
    query('DROP TRIGGER x; ALTER TABLE players ADD api_token varchar(9) NULL; SELECT 1;')
    raises('columna sensible sin clasificar', 'players.api_token', tool.assert_neutralizable, ENV.load()['container_id'])
    go('destroy')


def call(function, *args):
    """Ejecuta una orden dentro del proceso para poder provocar fallos."""
    text = io.StringIO()
    try:
        with contextlib.redirect_stdout(text):
            function(ENV, *args)
        reason = ''
    except tool.Stop as error:
        reason = str(error)
    outputs.append(text.getvalue() + reason)
    return reason, text.getvalue()


def migration_rejections(directory):
    """Condiciones de parada anteriores a la ejecución."""
    stops('migrate sin preparar', 'sin preparar', 'migrate')
    go('prepare')
    stops('migrate sin restaurar', 'fase actual: isolated', 'migrate')
    go('restore', directory / 'digest.sql')
    text = stops('digest oficial no reproducible', 'digests y filas oficiales de Copa v1', 'migrate-preflight')
    ok('Copa v1 reproducidos con el codigo de produccion: 1/2' in text and 'Liga v1 reproducidos con el codigo de produccion: 2/2' in text,
       'solo falla la oficializacion alterada', text)
    ok(ENV.load()['phase'] == 'verified' and tool.privileges(ENV.load()['container_id']) == 0, 'preflight fallido sin permisos residuales')
    stops('migrate con preflight fallido', 'digests y filas', 'migrate')
    ok(ENV.load()['phase'] == 'verified', 'un preflight fallido no inicia la migracion')
    go('destroy')
    go('prepare')
    go('restore', directory / 'withdrawn.sql')
    stops('retirada previa sin evidencia', 'sin retiradas previas', 'migrate')
    go('destroy')


def migration_failure(directory):
    """Fallo real a mitad de la cuarta migración: falta un permiso para sus triggers."""
    go('prepare')
    go('restore', directory / 'official.sql')
    cid = ENV.load()['container_id']
    query("INSERT INTO migrations (migration,batch) VALUES ('x',1); SELECT 1;")
    stops('cambio posterior a G0.5c.2 detectado', 'referencia 2', 'migrate')
    query("DELETE FROM migrations WHERE migration='x'; SELECT 1;")
    pending = dict(tool.PENDING)
    tool.PENDING.pop('2026_12_20_000000_create_league_incident_resolutions')
    ok('exactamente las previstas' in call(tool.migrate_preflight)[0], 'migracion versionada fuera de la lista detectada')
    tool.PENDING.clear()
    tool.PENDING.update(pending)
    docker('create', '--name', ENV.runner, '--label', f'{tool.LABEL}={ENV.project}', '--network', 'none', '--pull', 'never', 'galotxas-app:latest', 'true')
    stops('ejecutor de otro intento', 'no son exactamente', 'migrate')
    docker('rm', ENV.runner)

    with tool.access(cid, tool.MIGRATE):
        login = 'MYSQL_PWD="$(cat /run/secrets/app_password)" mariadb --no-defaults -h127.0.0.1 -ugalotxas galotxas -e "$1"'
        denied = [subprocess.run(['docker', 'exec', cid, 'sh', '-c', login, '_', statement], capture_output=True).stderr for statement in (
            'UPDATE game_matches SET away_score=1', 'DELETE FROM category_official_results', "INSERT INTO rounds (category_id,name) VALUES (1,'x')",
            'DROP TABLE users', 'ALTER TABLE users ADD x INT', "UPDATE migrations SET batch=9", 'CREATE TABLE x (id INT)',
            'CREATE TRIGGER x BEFORE UPDATE ON users FOR EACH ROW SET @x=1')]
    ok(all(b'ERROR 1142' in text for text in denied), 'el motor niega al migrador ocho cambios fuera de su cometido', denied)

    grants = tool.MIGRATE
    tool.MIGRATE = tuple(g.replace(', TRIGGER ', ' ') if '`category_archive_events`' in g else g for g in grants)
    reason, text = call(tool.migrate)
    tool.MIGRATE = grants
    ok('migracion fallida (42000/1142)' in reason and '3/10 migraciones registradas, 8/18 tablas nuevas' in text, 'fallo con DDL parcial comunicado sin detalle', reason + text)
    state = ENV.load()
    evidence = ENV.state_dir / state['migration']
    journal = [json.loads(p.read_text().splitlines()[-1]) for p in (evidence / 'revisions').glob('*.jsonl')]
    ok(state['phase'] == 'migrating' and tool.privileges(cid) == 0 and not tool.inspect('container', ENV.runner), 'permisos y ejecutor retirados tras el fallo')
    ok(any(j['migration'].endswith('archive') and j['state'] == 'ddl_in_flight' for j in journal)
       and (evidence / 'migrate.log').stat().st_mode & 0o777 == 0o600, 'journal y log privados conservados', journal)
    stops('sin reintento de la migracion', 'fase actual: migrating', 'migrate')
    stops('sin validacion tras el fallo', 'no han terminado', 'migrate-validate')
    ok(bool(tool.inspect('volume', ENV.volume)), 'el fallo conserva el entorno')
    # Recuperación: reconstruir desde el dump y repetir la neutralización.
    go('destroy')
    go('prepare')
    go('restore', directory / 'official.sql')
    go('migrate')
    go('migrate-validate')
    go('destroy')


def migration_success(directory):
    # Otra collation de base: la real no se conoce y no debe influir.
    go('prepare')
    go('restore', directory / 'collation.sql')
    go('validate')
    text = go('migrate-preflight')
    ok('Liga v1 reproducidos con el codigo de produccion: 2/2' in text and 'Copa v1 reproducidos con el codigo de produccion: 2/2' in text,
       'digests v1 reproducidos antes de migrar', text)
    text = go('migrate')
    ok('10/10 migraciones registradas, 18/18 tablas nuevas' in text, 'migracion completa', text)
    stops('segundo migrate', 'fase actual: migrated', 'migrate')
    stops('grant sobre un esquema migrado', 'no esta verificada', 'grant')
    go('migrate-compare')
    text = go('migrate-validate')
    for expected in ('49 tablas previas identicas', 'Liga v1 reproducidos con el codigo actual: 2/2', 'Copa v1 reproducidos con el codigo actual: 2/2',
                     'Copa v1 reproducidos con el codigo de produccion: 2/2', 'rankings identicos con el codigo actual', '8 journals completos'):
        ok(expected in text, 'validacion: ' + expected, text)
    ok(ENV.load()['phase'] == 'migration_verified', 'fase final registrada')
    go('destroy')
    ok(not list(ENV.state_dir.glob('migration-*')) and not (ENV.state_dir / 'baseline').exists(), 'evidencias sinteticas eliminadas')


def migration_discrepancies(directory):
    """Cada alteración posterior a migrar se detecta y se identifica."""
    go('prepare')
    go('restore', directory / 'official.sql')
    go('migrate')
    ok(call(tool.migrate_compare)[0] == '', 'sin discrepancias antes de alterar')

    match = "UPDATE game_matches SET away_score={} WHERE home_score=10 AND away_score={} AND status='validated' LIMIT 1"
    for label, reason, statement, undo in (
            ('resultado 10-0 reinterpretado', 'game_matches (away_score)', match.format(1, 0), match.format(0, 1)),
            ('digest sustituido', 'category_official_results (source_digest)', "UPDATE category_official_results SET source_digest=REVERSE(source_digest) WHERE id=2",
             "UPDATE category_official_results SET source_digest=REVERSE(source_digest) WHERE id=2"),
            ('columna adicional', 'categories (schema, extra)', 'ALTER TABLE categories ADD extra INT', 'ALTER TABLE categories DROP extra'),
            ('indice no previsto', 'migrations (schema)', 'ALTER TABLE migrations ADD KEY x (batch)', 'ALTER TABLE migrations DROP KEY x'),
            ('tabla adicional', 'extra (tabla nueva)', 'CREATE TABLE extra (id INT)', 'DROP TABLE extra'),
            ('categoria archivada', 'archived_at presente y vacia', "UPDATE categories SET archived_at='2026-12-01' WHERE id=1", 'UPDATE categories SET archived_at=NULL'),
            ('migracion posterior', '11 migraciones aplicadas', "INSERT INTO migrations (migration,batch) VALUES ('x',9)", "DELETE FROM migrations WHERE migration='x'"),
            ('version de confirmacion fabricada', 'tablas nuevas sin filas',
             'SET foreign_key_checks=0; INSERT INTO category_entry_withdrawal_confirmation_versions VALUES (1,3)', 'DELETE FROM category_entry_withdrawal_confirmation_versions')):
        query(statement + '; SELECT 1;')
        found, text = call(tool.migrate_compare)
        ok('comprobaciones no superadas' in found and 'FALLO' in text and reason in text, f'{label}: detectado', text)
        query(undo + '; SELECT 1;')
    query('DROP TRIGGER dm2_events_delete; SELECT 1;')
    found, text = call(tool.migrate_validate)
    ok('no superadas' in found and 'conformes -> category_archive_events' in text, 'trigger de inmutabilidad ausente: detectado', text)
    go('destroy')


ADMIN_PASSWORD = 'Local-Acceptance-7!'
PLAYER_PASSWORD = 'Jugadora-Acceptance-7!'


def request(port, method, path, body=None, headers=None):
    connection = http.client.HTTPConnection('127.0.0.1', port, timeout=20)
    try:
        connection.request(method, path, body, headers or {})
        response = connection.getresponse()
        return response.status, response, response.read().decode(errors='replace')
    finally:
        connection.close()


def terminal(command, answers):
    """Ejecuta una orden con terminal y responde a sus preguntas sin eco."""
    pid, fd = pty.fork()
    if pid == 0:
        os.execv(sys.executable, [sys.executable, '-I', '-B', str(TOOL), MODE, command])
    text = b''
    with contextlib.suppress(OSError):
        while block := os.read(fd, 4096):
            text += block
            if answers and answers[0][0] in text.decode(errors='replace'):
                time.sleep(0.5)
                os.write(fd, answers.pop(0)[1].encode() + b'\n')
    outputs.append(text.decode(errors='replace'))
    return os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1]), text.decode(errors='replace')


@contextlib.contextmanager
def opened():
    relay = subprocess.Popen([sys.executable, '-I', '-B', str(TOOL), MODE, 'app-open'], stdin=subprocess.DEVNULL,
                             stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
    try:
        for line in relay.stdout:
            outputs.append(line)
            if 'Ctrl-C' in line:
                break
        ok(relay.poll() is None, 'acceso local abierto')
        yield
    finally:
        relay.send_signal(signal.SIGINT)
        outputs.append(relay.communicate(timeout=20)[0])


def closed(port):
    try:
        request(port, 'GET', '/')
    except ConnectionRefusedError:
        return True
    return False


def http_cases():
    code, response, text = request(5184, 'GET', '/')
    policy = response.getheader('Content-Security-Policy') or ''
    ok(code == 200 and '<div id="root">' in text and "connect-src 'self' http://127.0.0.1:8091;" in policy, 'frontend servido con politica restrictiva')
    ok(request(5184, 'GET', '/una/ruta')[0] == 200 and request(5184, 'GET', '/assets/no.js')[0] == 404, 'rutas de React y recursos ausentes')
    code, response, text = request(8091, 'GET', '/api/v1/championships', headers={'Origin': 'http://127.0.0.1:5184', 'Accept': 'application/json'})
    ok(code == 200 and response.getheader('Access-Control-Allow-Origin') == 'http://127.0.0.1:5184'
       and response.getheader('Access-Control-Allow-Credentials') == 'true' and json.loads(text), 'API disponible para el frontend local')
    foreign = request(8091, 'GET', '/api/v1/championships', headers={'Origin': 'https://galotxesmonover.es'})[1]
    ok(foreign.getheader('Access-Control-Allow-Origin') in (None, 'http://127.0.0.1:5184'), 'CORS no autoriza otro origen')
    ok(request(8091, 'GET', '/up', headers={'Host': 'example.test'})[0] == 421 and request(5184, 'GET', '/', headers={'Host': 'example.test'})[0] == 421,
       'otro nombre de host rechazado')
    ok(all(request(8091, 'GET', path)[0] in (403, 404) for path in ('/.env', '/_private-media/x', '/x.php')), 'rutas internas no accesibles')
    code, response, text = request(8091, 'GET', '/admin/login')
    cookies = [value for name, value in response.getheaders() if name.lower() == 'set-cookie']
    session = next((c for c in cookies if c.startswith('galotxas-g05c-session=')), '')
    ok(code == 200 and 'httponly' in session.lower() and 'samesite=lax' in session.lower() and 'domain' not in session.lower(),
       'cookie de sesion propia, HttpOnly y SameSite=Lax', cookies)
    jar = '; '.join(c.split(';')[0] for c in cookies)
    form = {'Content-Type': 'application/x-www-form-urlencoded', 'Cookie': jar}
    data = {'email': tool.ADMINISTRATOR, 'password': ADMIN_PASSWORD}
    ok(request(8091, 'POST', '/admin/login', urllib.parse.urlencode(data), form)[0] == 419, 'login administrativo sin CSRF rechazado')
    token = re.search(r'name="_token" value="([^"]+)"', text).group(1)
    code, response, _ = request(8091, 'POST', '/admin/login', urllib.parse.urlencode({**data, '_token': token}), form)
    ok(code == 302 and response.getheader('Location') == 'http://127.0.0.1:8091/admin', 'login administrativo con CSRF aceptado', response.getheader('Location'))
    data = {'email': 'sentinel1@example.test', 'password': PASSWORD, '_token': token}
    location = request(8091, 'POST', '/admin/login', urllib.parse.urlencode(data), form)[1].getheader('Location') or ''
    ok(not location.endswith('/admin'), 'credencial original inutil para acceder', location)
    code, _, text = request(8091, 'GET', '/api/v1/no-existe', headers={'Accept': 'application/json'})
    ok(code == 404 and 'trace' not in text and '/var/www' not in text, 'errores sin detalle de depuracion', text[:200])


def browser_case():
    done = subprocess.run(['node', str(BACKEND / 'docker/acceptance/browser.cjs'), tool.ADMINISTRATOR, ADMIN_PASSWORD],
                          capture_output=True, text=True, timeout=180)
    ok(done.returncode == 0, 'recorrido con navegador completado', done.stderr[-800:])
    result = json.loads(done.stdout)
    ok(result['home'] and result['login'] == 200 and result['me'] == 200, 'frontend, login SPA y sesion autenticada', result)
    ok(result['redirected'] == '/admin/login' and result['dashboard'] == '/admin' and not result['failures'], 'panel administrativo operativo', result)
    ok(result['hosts'] == ['127.0.0.1:5184', '127.0.0.1:8091'] and not result['violations'], 'el navegador solo contacta con los dos origenes locales', result)
    ok(result['external'] == result['navigation'] == 'blocked', 'peticion y navegacion externas bloqueadas', result)
    ok(result['cookies'] == [['XSRF-TOKEN', False, 'Lax', '127.0.0.1'], ['galotxas-g05c-session', True, 'Lax', '127.0.0.1'],
                             ['galotxas-g05c-spa-session', True, 'Lax', '127.0.0.1']], 'cookies propias del entorno', result['cookies'])


def application_rejections(directory):
    """Nada se habilita sin la referencia 3 ni sobre otro destino."""
    reference = ENV.state_dir / 'reference-3-migrated.json'
    go('prepare')
    stops('app-start sin restaurar', 'no esta validada', 'app-start')
    go('restore', directory / 'official.sql')
    stops('app-start sin migrar', 'fase actual: verified', 'app-start')
    go('migrate')
    stops('app-start sin validar la migracion', 'fase actual: migrated', 'app-start')
    go('migrate-validate')
    stops('app-open sin aplicacion', 'fase actual: migration_verified', 'app-open')
    state = ENV.load()
    cid, key = state['container_id'], bytes.fromhex(state['key'])

    original = reference.read_text()
    altered = json.loads(original)
    altered['game_matches']['columns']['away_score'] = '0' * 64
    for label, reason, text in (('referencia 3 alterada', 'iguales a la referencia 3', json.dumps(altered)),
                                ('referencia 3 de otro esquema', 'no corresponde', (ENV.state_dir / 'reference-2-neutralized.json').read_text())):
        reference.write_text(text)
        stops(label, reason, 'app-start')
    reference.unlink()
    stops('referencia 3 ausente', 'falta la referencia 3', 'app-start')
    tool.write_private(reference, original)
    query("UPDATE users SET name='SENTINEL-x' WHERE id=2; SELECT 1;")
    stops('datos posteriores a la referencia 3', 'iguales a la referencia 3', 'app-start')
    query("UPDATE users SET name='SENTINEL Dos' WHERE id=2; SELECT 1;")
    docker('network', 'connect', ENV.network, FIXTURE + '-db')
    stops('contenedor ajeno en la red', 'no coinciden', 'app-start')
    docker('network', 'disconnect', ENV.network, FIXTURE + '-db')
    ENV.save({**state, 'container_id': docker('inspect', '-f', '{{.Id}}', FIXTURE + '-db').decode().strip()})
    stops('otro servidor como destino', 'no coinciden', 'app-start')
    ENV.save(state)
    ok(ENV.load()['phase'] == 'migration_verified' and tool.privileges(cid) == 0 and not tool.inspect('container', ENV.app['app']),
       'los rechazos no conceden permisos ni arrancan servicios')
    tool.PORTS['backend'] = 1
    ok('no previstos' in call(tool.app_start)[0] and tool.privileges(cid) == 0, 'frontend con otra API rechazado antes de conceder permisos')
    go('destroy')


def application(directory):
    """Habilitación posterior a las migraciones, uso y parada."""
    reference = ENV.state_dir / 'reference-3-migrated.json'
    go('prepare')
    go('restore', directory / 'official.sql')
    go('migrate')
    go('migrate-validate')
    cid, people = ENV.load()['container_id'], query('SELECT COUNT(*) FROM users;')
    database = tool.inspect('container', ENV.container)['State']['StartedAt']
    text = go('app-start')
    for expected in ('iguales a la referencia 3', 'servicio app sin salida externa', 'servicio web sin salida externa', 'arranque sin migraciones'):
        ok(expected in text, 'arranque: ' + expected, text)
    ok(tool.inspect('container', ENV.container)['State']['StartedAt'] == database and tool.target(ENV, ENV.load(), tuple(ENV.app.values())) == cid,
       'la base no se recrea al arrancar la aplicacion')
    ok(closed(8091) and closed(5184), 'sin acceso local hasta app-open')
    stops('ordenes de migracion con la aplicacion en marcha', 'fase actual: acceptance', 'migrate')

    login = 'MYSQL_PWD="$(cat /run/secrets/app_password)" mariadb --no-defaults -h127.0.0.1 -ugalotxas galotxas -e "$1"'
    account = lambda statement: subprocess.run(['docker', 'exec', cid, 'sh', '-c', login, '_', statement], capture_output=True).stderr
    denied = [account(s) for s in ('CREATE TABLE x (id INT)', 'DROP TABLE users', 'ALTER TABLE users ADD x INT', 'TRUNCATE sessions',
                                   "INSERT INTO migrations (migration,batch) VALUES ('x',9)", 'DELETE FROM migrations', 'SELECT * FROM mysql.user',
                                   'CREATE USER x', 'CREATE TRIGGER x BEFORE UPDATE ON users FOR EACH ROW SET @x=1')]
    ok(all(re.search(rb'ERROR 1(142|044|227)', text) for text in denied), 'el motor niega nueve operaciones ajenas a la aplicacion', denied)
    artisan = subprocess.run(['docker', 'exec', ENV.app['app'], 'sh', '-c', 'DB_PASSWORD="$(cat /run/secrets/app_password)" php artisan migrate:fresh --force'], capture_output=True)
    ok(artisan.returncode != 0 and query('SELECT COUNT(*) FROM users;') == people, 'migrate:fresh fallido sin efecto')
    archive = ("START TRANSACTION; INSERT INTO category_archive_events (category_id,action,actor_user_id,actor_name_snapshot,reason,confirmed_digest,"
               "operation_id,recorded_at) VALUES (1,'archived',1,'x','x',REPEAT('a',64),UUID(),NOW(6)); DELETE FROM category_archive_events; ROLLBACK;")
    error = account(archive)
    ok(b'ERROR 1644 (45000)' in error, 'los triggers de inmutabilidad funcionan con los permisos concedidos', error)
    query(f'REVOKE TRIGGER ON galotxas.category_archive_events FROM {tool.ACCOUNT}; SELECT 1;')
    ok(b'ERROR 1142' in account(archive), 'sin TRIGGER el motor impide escribir en esas tablas: el permiso es necesario')
    query(f'GRANT TRIGGER ON galotxas.category_archive_events TO {tool.ACCOUNT}; SELECT 1;')

    code, text = terminal('app-admin', [('Contrase', ADMIN_PASSWORD), ('Repite', ADMIN_PASSWORD)])
    ok(code == 0 and 'DICTAMEN: GO' in text and ADMIN_PASSWORD not in text, 'administrador local creado sin mostrar la contrasena', text)
    ok(query(f"SELECT role, active FROM users WHERE email='{tool.ADMINISTRATOR}';") == [['admin', '1']]
       and query("SELECT COUNT(DISTINCT password) FROM users WHERE email LIKE 'sentinel%';") == [['1']], 'credenciales restauradas sin cambios')
    with opened():
        http_cases()
        browser_case()
        windows = shutil.which('curl.exe')
        if windows:
            done = subprocess.run([windows, '-s', '-m', '10', '-o', 'NUL', '-w', '%{http_code}', 'http://127.0.0.1:8091/up'], capture_output=True, text=True)
            ok(done.stdout == '200', 'acceso desde Windows', done.stdout + done.stderr)
    ok(closed(8091) and closed(5184), 'acceso local cerrado al terminar app-open')
    text = go('app-compare')
    ok('users: +1' in text and 'filas historicas y esquema iguales' in text, 'historico intacto tras el uso', text)
    ok(query('SELECT COUNT(*) FROM migrations;') == [['64']] and query('SELECT COUNT(*) FROM jobs;') == [['0']], 'sin migraciones ni colas tras el uso')
    files = [p for p in ENV.files.rglob('*') if p.is_file() and 'frontend' not in p.parts]
    ok(ENV.files.stat().st_mode & 0o077 == 0 and tool.excluded(ENV.files), 'logs y media en directorio privado excluido del backup', files)

    go('app-stop')
    go('destroy')


def scenario_cycle(directory):
    """Preparación, guion HTTP, guía manual completa y comparación final."""
    go('prepare')
    go('restore', directory / 'official.sql')
    go('migrate')
    go('migrate-validate')
    go('app-start')
    stops('escenario sin administrador', 'administrador local', 'app-scenario')
    terminal('app-admin', [('Contrase', ADMIN_PASSWORD), ('Repite', ADMIN_PASSWORD)])
    stops('guion HTTP sin escenario', 'falta preparar', 'app-http')
    code, text = terminal('app-scenario', [('Contrasena para', 'corta'), ])
    ok(code == 1 and 'no se ha creado nada' in text and query("SELECT COUNT(*) FROM seasons WHERE name LIKE '[G05C%';") == [['0']], 'contrasena corta rechazada', text)
    code, text = terminal('app-scenario', [('Contrasena para', PLAYER_PASSWORD), ('Repite', PLAYER_PASSWORD)])
    detail = (ENV.files / 'logs/scenario.err').read_text()[:1500] if code else ''
    ok(code == 0 and 'historico intacto tras preparar' in text and PLAYER_PASSWORD not in text, 'escenario preparado', text + detail)
    stops('segundo escenario', 'ya esta preparado', 'app-scenario')
    text = go('app-evidence')
    ok('Pasos pendientes: 12' in text and 'FALLO' not in text, 'evidencias iniciales: invariantes correctas y pasos pendientes', text)
    code, text = terminal('app-http', [('Contrasena de', 'Equivocada-123!')])
    ok(code == 1 and 'HTTP 4' in text, 'guion HTTP con otra contrasena rechazado', text)
    code, text = terminal('app-http', [('Contrasena de', ADMIN_PASSWORD)])
    ok(code == 0 and text.count('HTTP 409') == 3 and text.count('HTTP 204') == 3 and text.count('HTTP 401') == 3 and 'FALLO' not in text, 'guion HTTP D02, D04 y D06', text)

    source = (BACKEND / 'docker/acceptance/walkthrough.php').read_text().replace('<?php', '', 1)

    def guide(name, corrected):
        failed = []
        for label, done, message in tool.run_scenario(ENV, {'action': 'walkthrough', 'corrected': corrected, 'scenario': tool.scenario(ENV)}, source):
            print(('    ' if done else '    FALLO ') + f'{label}: {message}')
            if not done:
                failed.append(label)
        ok(not failed, name, failed)

    guide('guia manual completa', False)
    text = go('app-evidence')
    ok('Todos los pasos' in text, 'evidencias finales completas', text)
    code, text = terminal('app-http', [('Contrasena de', ADMIN_PASSWORD)])
    ok(code == 0, 'guion HTTP repetible al final', text)

    def enter(number):
        api = tool.Api(ENV)
        api.call('GET', '/auth/csrf')
        code, _ = api.call('POST', '/auth/session/login', {'email': f'jugadora{number}.r1@{tool.DOMAIN}', 'password': PLAYER_PASSWORD})
        return api, code

    ids = tool.scenario(ENV)
    player, login = enter(1)
    rows = player.call('GET', '/me/rankings')[1]['data']
    ok([(r['category']['id'], r['played'], r['points']) for r in rows] == [(ids['categories']['archive'], 0, 0)],
       'Mi Panel de la retirada: solo la categoria reactivada, con cero partidos y puntos', rows)
    third, _ = enter(3)
    ranked = {r['category']['id'] for r in third.call('GET', '/me/rankings')[1]['data']}
    ok(ranked == {ids['categories'][k] for k in ('singles', 'doubles', 'sister')}, 'Mi Panel de una activa: sus tres categorias', ranked)
    sister = query("SELECT m.id, m.status, h.player_id, a.player_id FROM game_matches m JOIN rounds r ON r.id=m.round_id JOIN category_entries h ON h.id=m.home_entry_id "
                   f"JOIN category_entries a ON a.id=m.away_entry_id WHERE r.category_id={ids['categories']['sister']};")
    ok(len(sister) == 1 and sister[0][1] == 'scheduled' and set(sister[0][2:]) == {str(ids['players'][n]) for n in '34'}
       and f'"id":{sister[0][0]},' in json.dumps(third.call('GET', '/me/matches')[1], separators=(',', ':')), 'partido pendiente J3-J4 de la Hermana en Mi Panel', sister)
    ok((login, player.call('GET', '/me/player-profile')[0]) == (200, 200), 'jugadora sintetica retirada accede a su perfil')
    ok(player.call('DELETE', '/admin/seasons/1')[0] == 403, 'jugadora sin permisos de administracion')

    # Segundo escenario: renuncia omitida y registrada tras el tercer cuadro.
    (ENV.files / 'scenario.json').unlink()
    code, text = terminal('app-scenario', [('Contrasena para', PLAYER_PASSWORD), ('Repite', PLAYER_PASSWORD)])
    ok(code == 0 and '[G05C-2]' in text, 'escenario del recorrido corregido', text)
    guide('recorrido corregido con cuatro cuadros', True)
    text = go('app-evidence')
    ok('Todos los pasos' in text, 'evidencias completas del recorrido corregido', text)
    cases = tool.run_scenario(ENV, {'action': 'draws', 'scenario': tool.scenario(ENV)}, source)
    ok(all(cases['admitidas'].values()) and len(cases['rechazadas']) == 12 and not any(cases['rechazadas'].values()),
       'solo se admiten las dos historias de cuadros', cases)
    text = go('app-compare')
    ok('ninguna fila nueva depende' in text and 'identificadas como sinteticas' in text, 'comparacion final', text)

    # Alteraciones que la comparación debe detectar.
    query("INSERT INTO rounds (category_id,name) VALUES (1,'x'); SELECT 1;")
    stops('fila nueva unida a una categoria historica', 'rounds.category_id=1', 'app-compare')
    query("DELETE FROM rounds WHERE category_id=1 AND name='x'; UPDATE users SET email='ajeno@example.test' WHERE email LIKE 'jugadora7.r1@%'; SELECT 1;")
    stops('cuenta nueva sin identificar', 'identificadas como sinteticas', 'app-compare')
    go('app-stop')
    go('destroy')


def application_stop(directory):
    """Comparación del histórico, parada y nuevo arranque sobre datos ya usados."""
    reference = ENV.state_dir / 'reference-3-migrated.json'
    go('prepare')
    go('restore', directory / 'official.sql')
    go('migrate')
    go('migrate-validate')
    go('app-start')
    cid = ENV.load()['container_id']
    query("INSERT INTO users (name,email,password,role) VALUES ('SENTINEL','sentinel-new@example.test','x','user'); SELECT 1;")
    people = query('SELECT COUNT(*) FROM users;')
    text = go('app-compare')
    ok('users: +1' in text, 'las filas nuevas no cuentan como cambios historicos', text)
    query("UPDATE game_matches SET away_score=away_score+1 WHERE status='validated' ORDER BY id LIMIT 1; SELECT 1;")
    text = stops('cambio historico detectado', 'filas historicas modificadas: game_matches (away_score', 'app-compare')
    query("UPDATE game_matches SET away_score=away_score-1 WHERE status='validated' ORDER BY id LIMIT 1; SELECT 1;")

    go('app-stop')
    ok(tool.privileges(cid) == 0 and not tool.inspect('container', ENV.app['web']) and query('SELECT COUNT(*) FROM users;') == people
       and reference.is_file(), 'parada sin permisos residuales; base y referencias conservadas')
    stops('app-open tras la parada', 'no esta en marcha', 'app-open')
    # Equipo apagado: la base queda detenida y app-start la recupera.
    docker('stop', ENV.container)
    text = go('app-start')
    ok('arrancada de nuevo' in text and 'esquema y migraciones iguales a la referencia 3' in text, 'segundo arranque sobre datos ya modificados', text)
    trigger = query("SELECT action_timing, event_manipulation, action_statement FROM information_schema.triggers WHERE trigger_name='dm2_events_delete';")[0]
    query('DROP TRIGGER dm2_events_delete; SELECT 1;')
    stops('trigger de inmutabilidad eliminado durante el uso', 'inmutabilidad', 'app-compare')
    query(f"CREATE DEFINER={tool.ACCOUNT} TRIGGER dm2_events_delete {trigger[0]} {trigger[1]} ON category_archive_events FOR EACH ROW {trigger[2]}; SELECT 1;")
    go('app-compare')
    query('ALTER TABLE users ADD x INT; SELECT 1;')
    stops('esquema alterado', 'esquema y migraciones iguales', 'app-start')
    ok(tool.privileges(cid) == 0 and not tool.inspect('container', ENV.app['app']), 'el rechazo deja la aplicacion detenida y sin permisos')
    go('destroy')
    ok(not ENV.files.exists(), 'logs y media eliminados con destroy')


def main():
    if any(tool.owned(ENV).values()) or docker('ps', '-aq', '--filter', f'label={LABEL}').strip():
        raise SystemExit('Quedan recursos sinteticos de otra ejecucion; revisarlos antes de continuar.')
    development, real = tool.development(), real_trace()
    with tempfile.TemporaryDirectory(prefix='galotxas-g05c-') as name:
        directory = Path(name)
        try:
            contract_cases()
            build_fixture(directory)
            if PART in ('todas', 'base'):
                real_cases(directory)
                network_case()
                main_cycle(directory)
                failing_cycles(directory)
            for part, cycle in (('rechazos', migration_rejections), ('fallo', migration_failure), ('migracion', migration_success),
                                ('discrepancias', migration_discrepancies), ('habilitacion', application_rejections),
                                ('aplicacion', application), ('parada', application_stop),
                                ('escenario', scenario_cycle)):
                if PART in ('todas', part):
                    cycle(directory)
        finally:
            remove_fixture()
            if any(tool.owned(ENV).values()):
                run('destroy')
    ok(not any(s in text for text in outputs for s in SENTINELS), 'ninguna salida contiene datos centinela')
    ok(not any(tool.owned(ENV).values()) and not docker('ps', '-aq', '--filter', f'label={LABEL}').strip()
       and not docker('network', 'ls', '-q', '--filter', f'label={LABEL}').strip(), 'recursos sinteticos eliminados')
    ok(tool.development() == development and real_trace() == real, 'desarrollo y proyecto real intactos')
    print(f'{passed} comprobaciones PASS')


if __name__ == '__main__':
    main()
