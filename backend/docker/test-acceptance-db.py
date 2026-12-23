#!/usr/bin/env python3
"""Prueba scripts/acceptance-db.py con datos sintéticos y recursos propios.

Uso: python3 -I -B backend/docker/test-acceptance-db.py
Requiere vendor instalado y las imágenes locales galotxas-app y mariadb:11.4.
"""
import contextlib
import copy
import importlib.util
import io
import json
import os
from pathlib import Path
import pty
import re
import shutil
import subprocess
import sys
import tempfile
import time

BACKEND = Path(__file__).resolve().parent.parent
TOOL = BACKEND / 'scripts/acceptance-db.py'
spec = importlib.util.spec_from_file_location('acceptance_db', TOOL)
tool = importlib.util.module_from_spec(spec)
spec.loader.exec_module(tool)

FIXTURE = 'galotxas-g05c-fixture'
LABEL = f'{tool.LABEL}={FIXTURE}'
ENV = tool.Env('synthetic')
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
    done = subprocess.run([sys.executable, '-I', '-B', str(TOOL), 'synthetic', command, *map(str, args)],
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
    docker('run', '--rm', '--name', FIXTURE + '-php', '--network', FIXTURE, '--label', LABEL, '--user', '1000:1000', '--read-only',
           '--pull', 'never', *mounts, *scratch, *(f'--env={v}' for v in variables), 'galotxas-app:latest', 'php', 'artisan', 'migrate',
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
    dump = docker('exec', FIXTURE + '-db', 'mariadb-dump', '-uroot', '-pfixture', '--single-transaction', '--quick', '--skip-lock-tables',
                  '--routines', '--triggers', '--events', '--hex-blob', '--skip-comments', '--default-character-set=utf8mb4',
                  '--databases', 'galotxas').decode()
    variants = {
        'good': dump,
        'duplicate': dump.replace('/*M!100616 SET NOTE_VERBOSITY=@OLD', "INSERT INTO `users` SELECT * FROM `users` WHERE id=1;\n/*M!100616 SET NOTE_VERBOSITY=@OLD"),
        'other-database': dump + 'CREATE DATABASE `mysql2`;\n',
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
    ENV.secrets.mkdir(mode=0o700, parents=True, exist_ok=True)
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
       and all(example[k] == 'false' for k in example if k.endswith('_ENABLED')), 'ejemplo sin secretos ni efectos externos')


def real_cases(directory):
    before = tool.owned(tool.Env('real'))
    done = subprocess.run([sys.executable, '-I', '-B', str(TOOL), 'real', 'prepare'], capture_output=True, text=True, stdin=subprocess.DEVNULL)
    ok(done.returncode == 1 and 'terminal interactiva' in done.stdout, 'modo real rechazado sin terminal')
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
    ok(tool.owned(tool.Env('real')) == before and not any(before.values()), 'proyecto real sin recursos')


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


def main():
    if any(tool.owned(ENV).values()) or docker('ps', '-aq', '--filter', f'label={LABEL}').strip():
        raise SystemExit('Quedan recursos sinteticos de otra ejecucion; revisarlos antes de continuar.')
    development = tool.development()
    with tempfile.TemporaryDirectory(prefix='galotxas-g05c-') as name:
        directory = Path(name)
        try:
            contract_cases()
            build_fixture(directory)
            real_cases(directory)
            network_case()
            main_cycle(directory)
            failing_cycles(directory)
        finally:
            remove_fixture()
            if any(tool.owned(ENV).values()):
                run('destroy')
    ok(not any(s in text for text in outputs for s in SENTINELS), 'ninguna salida contiene datos centinela')
    ok(not any(tool.owned(ENV).values()) and not docker('ps', '-aq', '--filter', f'label={LABEL}').strip()
       and not docker('network', 'ls', '-q', '--filter', f'label={LABEL}').strip(), 'recursos sinteticos eliminados')
    ok(tool.development() == development, 'desarrollo intacto')
    print(f'{passed} comprobaciones PASS')


if __name__ == '__main__':
    main()
