#!/usr/bin/env python3
"""Restauración aislada de G0.5c. Solo muestra resultados técnicos y agregados.

Uso: python3 -I -B backend/scripts/acceptance-db.py <real|synthetic> <orden> [dump]

  prepare   crea MariaDB y acredita el aislamiento, sin datos
  restore   importa, toma la referencia 1, neutraliza, toma la 2 y verifica
  check     repite las guardas y la verificación posterior, en solo lectura
  validate  valida el estado inicial (G0.5c.2c), en solo lectura
  grant     concede al usuario de aplicación acceso a la base ya verificada
  destroy   elimina solo los recursos acreditados del proyecto
"""
import contextlib
import fcntl
import hashlib
import hmac
import json
import os
from pathlib import Path
import re
import secrets
import stat
import string
import subprocess
import sys

HERE = Path(__file__).resolve().parent
COMPOSE_FILE = HERE.parent / 'docker' / 'docker-compose.acceptance.yml'
MIGRATIONS = HERE.parent / 'database' / 'migrations'
HOME = Path.home()
EXCLUDES = HOME / '.config/restic/excludes.txt'
LABEL = 'org.galotxas.acceptance'
DATABASE = 'galotxas'
IMAGE = 'mariadb:11.4'
DEV_CONTAINERS = ('galotxas-app-1', 'galotxas-db-1', 'galotxas-web-1')
DEV_VOLUME = 'galotxas_galotxas_db_data'

# Copia autorizada (G0.5c.1). Ninguna otra puede entrar en el proyecto real.
REAL_DUMP = HOME / 'galotxas-backups/production-snapshot-72ce0f84/galotxas.sql'
REAL_SHA256 = '9c1f6ffb5460eb479d0fe39e83feb8f52d6c9e8011cb642e20386593cb9a455f'
# Última migración de origin/main en el momento del backup.
LAST_PRODUCTION_MIGRATION = '2026_11_05_000000_normalize_league_round_metadata'
EXPECTED_TABLES = 49

# Lista cerrada de la neutralización. Nada fuera de ella puede cambiar.
EMPTIED = ('cache', 'cache_locks', 'failed_jobs', 'job_batches', 'jobs',
           'password_reset_tokens', 'personal_access_tokens', 'sessions')
CLEARED = {'users': ('password', 'remember_token'),
           'public_identity_authorizations': ('confirmation_token_hash',)}
# Columnas con nombre sensible revisadas y conservadas a propósito.
REVIEWED = {
    'contact_requests': {'ip_hash', 'ip_hash_expires_at'},
    'media_backfill_items': {'master_key', 'master_key_hash', 'manifest_key'},
    'media_backfill_objects': {'object_key'},
    'media_backfill_reconciliation_events': {'storage_identity_hash'},
    'media_backfill_runs': {'storage_identity_hash'},
    'news_articles': {'image_key'},
    'public_identity_authorizations': {'confirmation_token_expires_at', 'confirmation_token_used_at'},
    'sponsors': {'logo_key'},
}
SENSITIVE = 'token|secret|passw|credential|remember|hash|api_?key|session|cookie|signature|_key'


class Stop(Exception):
    """Condición de parada. El mensaje nunca contiene datos."""


def need(ok, label):
    if not ok:
        raise Stop(label)
    print('  OK  ' + label, flush=True)


class Env:
    def __init__(self, mode):
        if mode not in ('real', 'synthetic'):
            raise Stop('modo desconocido')
        self.real = mode == 'real'
        self.project = 'galotxas-g05c' if self.real else 'galotxas-g05c-synthetic'
        self.state_dir = HOME / '.cache' / self.project
        self.secrets = self.state_dir / 'secrets'
        self.container = f'{self.project}-db-1'
        self.network = f'{self.project}_data'
        self.volume = f'{self.project}_db_data'

    def load(self):
        path = self.state_dir / 'state.json'
        if not path.is_file():
            raise Stop('entorno sin preparar')
        state = json.loads(path.read_text())
        if state.get('project') != self.project:
            raise Stop('el estado pertenece a otro proyecto')
        return state

    def save(self, state):
        write_private(self.state_dir / 'state.json', json.dumps(state, indent=1))


def write_private(path, text, mode=0o600):
    temporary = path.with_name(path.name + '.tmp')
    fd = os.open(temporary, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode)
    with os.fdopen(fd, 'w') as stream:
        os.fchmod(stream.fileno(), mode)
        stream.write(text)
    os.replace(temporary, path)


def clean_env(extra=None):
    # Sin DOCKER_*, COMPOSE_* ni variables heredadas de otros entornos.
    return {'PATH': '/usr/local/bin:/usr/bin:/bin', 'HOME': str(HOME), 'LC_ALL': 'C.UTF-8', **(extra or {})}


def docker(*args, check=True, extra=None, timeout=180):
    done = subprocess.run(['docker', '--host', 'unix:///var/run/docker.sock', *args], env=clean_env(extra),
                          stdin=subprocess.DEVNULL, capture_output=True, text=True, timeout=timeout)
    if check and done.returncode:
        raise Stop(f'docker {args[0]} ha fallado (codigo {done.returncode})')
    return done


def inspect(kind, name):
    done = docker(kind, 'inspect', name, check=False)
    if done.returncode:
        return None
    return json.loads(done.stdout)[0]


def compose(env, *args):
    return docker('compose', '--project-name', env.project, '--file', str(COMPOSE_FILE),
                  '--project-directory', str(COMPOSE_FILE.parent), '--env-file', '/dev/null', *args,
                  extra={'GALOTXAS_ACCEPTANCE_PROJECT': env.project,
                         'GALOTXAS_ACCEPTANCE_SECRETS': str(env.secrets)})


# --- Identidad y aislamiento -------------------------------------------------

def development():
    """Huella del stack habitual. Ninguna orden puede alterarla."""
    result = {}
    for name in DEV_CONTAINERS:
        item = inspect('container', name)
        result[name] = item and [item['Id'], item['State']['Status'], item['State']['StartedAt'],
                                 item['RestartCount'], sorted(m.get('Name') or m['Source'] for m in item['Mounts'])]
    volume = inspect('volume', DEV_VOLUME)
    result['volume'] = volume and volume['CreatedAt']
    return result


def owned(env):
    """Recursos del proyecto por etiqueta de Compose o por nombre previsto."""
    label = f'label=com.docker.compose.project={env.project}'
    found = {
        'container': set(docker('ps', '-a', '--filter', label, '--format', '{{.Names}}').stdout.split()),
        'network': set(docker('network', 'ls', '--filter', label, '--format', '{{.Name}}').stdout.split()),
        'volume': set(docker('volume', 'ls', '--filter', label, '--format', '{{.Name}}').stdout.split()),
    }
    for kind, name in (('container', env.container), ('network', env.network), ('volume', env.volume)):
        if inspect(kind, name):
            found[kind].add(name)
    return found


def verify_config(env, config):
    db = config.get('services', {}).get('db', {})
    network = config.get('networks', {}).get('data', {})
    volume = config.get('volumes', {}).get('db_data', {})
    forbidden = ('ports', 'network_mode', 'links', 'external_links', 'extra_hosts', 'privileged', 'container_name',
                 'devices', 'cap_add', 'pid', 'ipc', 'volumes_from', 'env_file', 'configs', 'build', 'use_api_socket')
    mounts = db.get('volumes') or []
    if not (config.get('name') == env.project and set(config.get('services', {})) == {'db'}
            and set(config.get('networks', {})) == {'data'} and set(config.get('volumes', {})) == {'db_data'}
            and not any(db.get(key) for key in forbidden)
            and db.get('image') == IMAGE and db.get('restart') == 'no'
            and db.get('labels', {}).get(LABEL) == env.project
            and db.get('logging', {}).get('driver') == 'none' and set(db.get('networks', {})) == {'data'}
            and len(mounts) == 1 and (mounts[0]['type'], mounts[0]['source'], mounts[0]['target'])
            == ('volume', 'db_data', '/var/lib/mysql')
            and network.get('name') == env.network and network.get('internal') is True
            and not network.get('external') and not network.get('enable_ipv6')
            and network.get('driver_opts') == {'com.docker.network.bridge.gateway_mode_ipv4': 'isolated'}
            and volume.get('name') == env.volume and not volume.get('external')
            and all(Path(s['file']).parent == env.secrets for s in config.get('secrets', {}).values())):
        raise Stop('la configuracion Compose resuelta no cumple el contrato de aislamiento')


def target(env, state):
    """Acredita el destino antes de cada operación. Devuelve el ID del contenedor."""
    found = owned(env)
    container, network, volume = (inspect(*item) for item in (
        ('container', env.container), ('network', env.network), ('volume', env.volume)))
    if found != {'container': {env.container}, 'network': {env.network}, 'volume': {env.volume}} \
            or not (container and network and volume):
        raise Stop('los recursos Docker no son exactamente los del proyecto')
    labels = container['Config']['Labels']
    host = container['HostConfig']
    mounts = sorted((m['Type'], m.get('Name') or m['Source'], m['Destination'], m['RW']) for m in container['Mounts'])
    expected = sorted([('volume', env.volume, '/var/lib/mysql', True)]
                      + [('bind', str(env.secrets / n), '/run/secrets/' + n, False) for n in ('root_password', 'app_password')])
    checks = (
        container['Id'] == state['container_id'], volume['CreatedAt'] == state['volume_created'],
        network['Id'] == state['network_id'], container['Image'] == state['image_id'],
        labels.get('com.docker.compose.project') == env.project, labels.get('com.docker.compose.service') == 'db',
        labels.get('com.docker.compose.project.config_files') == str(COMPOSE_FILE),
        all(item.get(LABEL) == env.project for item in (labels, network['Labels'], volume['Labels'])),
        container['State']['Running'], mounts == expected, not host['PortBindings'],
        not any((container['NetworkSettings']['Ports'] or {}).values()), not host['Privileged'],
        host['RestartPolicy']['Name'] == 'no', host['LogConfig']['Type'] == 'none',
        set(container['NetworkSettings']['Networks']) == {env.network},
        network['Internal'] is True, not network['EnableIPv6'], set(network['Containers']) == {container['Id']},
    )
    if not all(checks):
        raise Stop('la identidad o el aislamiento del destino no coinciden')
    dev = inspect('container', 'galotxas-db-1')
    if dev and (dev['Id'] == container['Id'] or DEV_VOLUME == env.volume):
        raise Stop('el destino coincide con desarrollo')
    row = sql(container['Id'], 'SELECT @@hostname, VERSION(), @@port;')[0]
    if row[0] != container['Id'][:12] or not re.match(r'11\.4\.\d+-MariaDB', row[1]) or row[2] != '3306':
        raise Stop('el servidor MariaDB no corresponde al contenedor acreditado')
    return container['Id']


CLIENT = ('MYSQL_PWD="$(cat /run/secrets/root_password)" exec mariadb --no-defaults --protocol=socket -uroot '
          '--batch --skip-column-names --default-character-set=utf8mb4')


def failure(stderr):
    """Reduce un error de MariaDB a código y línea: el texto puede contener datos."""
    match = re.search(rb'ERROR (\d+) \((\w+)\)(?: at line (\d+))?', stderr)
    if not match:
        return 'error sin codigo'
    code, state, line = (part.decode() if part else '-' for part in match.groups())
    return f'error {code} ({state}), linea {line}'


def sql(cid, statement, database=''):
    done = subprocess.run(['docker', '--host', 'unix:///var/run/docker.sock', 'exec', '-i', cid, 'sh', '-c',
                           CLIENT + (' ' + DATABASE if database else '')], env=clean_env(),
                          input=statement.encode(), capture_output=True, timeout=300)
    if done.returncode:
        raise Stop('consulta fallida: ' + failure(done.stderr))
    return [line.split('\t') for line in done.stdout.decode().splitlines()]


def number(cid, statement):
    return int(sql(cid, statement, DATABASE)[0][0])


def isolation(cid):
    """Sondas de red desde el contenedor, con control positivo."""
    dev = inspect('container', 'galotxas-db-1')
    addresses = [n['IPAddress'] for n in dev['NetworkSettings']['Networks'].values() if n['IPAddress']] if dev else []
    gateways = [n['Gateway'] for n in dev['NetworkSettings']['Networks'].values() if n['Gateway']] if dev else []
    probes = [('1.1.1.1', 443), ('8.8.8.8', 53), ('192.168.65.254', 3307), ('172.17.0.1', 3307)]
    probes += [(a, 3306) for a in addresses] + [(g, 3307) for g in gateways]
    script = 'p(){ timeout 2 bash -c "exec 3<>/dev/tcp/$1/$2" 2>/dev/null && echo open || echo closed; }; p 127.0.0.1 3306;'
    script += ''.join(f'p {host} {port} & ' for host, port in probes) + 'wait;'
    script += 'awk \'$2=="00000000"{n++} END{print "routes",n+0}\' /proc/net/route;'
    script += 'timeout 3 getent hosts example.com >/dev/null && echo dns || echo nodns'
    lines = docker('exec', cid, 'bash', '-c', script).stdout.split('\n')
    need(lines[0] == 'open', 'sonda de red operativa (control positivo)')
    need(lines[1:1 + len(probes)] == ['closed'] * len(probes) and 'routes 0' in lines and 'nodns' in lines,
         f'sin salida externa ni acceso a desarrollo ({len(probes)} destinos)')
    need(dev is None or bool(addresses) or dev['State']['Status'] != 'running', 'direccion de desarrollo incluida en las sondas')


def excluded(path, excludes=EXCLUDES):
    """La ruta, o un ancestro, figura literalmente entre las exclusiones del backup."""
    if not excludes.is_file():
        return False
    lines = {line.strip() for line in excludes.read_text().splitlines()}
    return any(str(item) in lines for item in (path, *path.parents))


# --- Referencias -------------------------------------------------------------

def reference(cid, key):
    """Recuentos y huellas HMAC por tabla y columna, sin conservar valores."""
    columns, primary = {}, {}
    for table, column in sql(cid, "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema='galotxas' "
                                  'ORDER BY table_name, ordinal_position;'):
        columns.setdefault(table, []).append(column)
    for table, column in sql(cid, "SELECT table_name, column_name FROM information_schema.key_column_usage WHERE table_schema='galotxas' "
                                  "AND constraint_name='PRIMARY' ORDER BY table_name, ordinal_position;"):
        primary.setdefault(table, []).append(column)
    script = ["SET time_zone='+00:00'; START TRANSACTION READ ONLY;"]
    for table, names in columns.items():
        order = ', '.join(f'`{c}`' for c in primary.get(table, names))
        script.append(f"SELECT '#T', '{table}'; SHOW CREATE TABLE `{table}`;")
        script.append('SELECT ' + ', '.join(f'HEX(CAST(`{c}` AS BINARY))' for c in names) + f' FROM `{table}` ORDER BY {order};')
    result, table, digests, schema_line = {}, None, [], False

    def close():
        if table:
            result[table]['columns'] = {c: d.hexdigest() for c, d in zip(columns[table], digests)}

    for row in sql(cid, '\n'.join(script), DATABASE):
        if row[0] == '#T':
            close()
            table, schema_line = row[1], True
            digests = [hmac.new(key, digestmod='sha256') for _ in columns[table]]
            result[table] = {'rows': 0}
        elif schema_line:
            schema_line = False
            ddl = re.sub(r' AUTO_INCREMENT=\d+', '', '\t'.join(row))
            result[table]['schema'] = hmac.new(key, ddl.encode(), 'sha256').hexdigest()
        else:
            result[table]['rows'] += 1
            for digest, value in zip(digests, row, strict=True):
                digest.update(value.encode() + b'\n')
    close()
    if set(result) != set(columns):
        raise Stop('referencia incompleta')
    return result


def differences(before, after):
    """Cambios entre referencias: {tabla: [aspectos]}. Admite columnas nuevas."""
    changes = {}
    for table in sorted(set(before) | set(after)):
        old, new = before.get(table), after.get(table)
        if not old or not new:
            changes[table] = ['tabla nueva' if new else 'tabla ausente']
            continue
        aspects = [name for name in ('rows', 'schema') if old[name] != new[name]]
        aspects += [c for c in sorted(set(old['columns']) | set(new['columns'])) if old['columns'].get(c) != new['columns'].get(c)]
        if aspects:
            changes[table] = aspects
    return changes


def unexpected(before, after):
    result = {}
    for table, aspects in differences(before, after).items():
        if table in EMPTIED:
            aspects = [a for a in aspects if a == 'schema' or a.startswith('tabla')]
        else:
            aspects = [a for a in aspects if a not in CLEARED.get(table, ())]
        if aspects:
            result[table] = aspects
    return result


# --- Neutralización ----------------------------------------------------------

def unusable_hash():
    """Bcrypt con formato válido que no procede de ninguna contraseña."""
    alphabet = './' + string.ascii_uppercase + string.ascii_lowercase + string.digits
    return ('$2y$12$' + ''.join(secrets.choice(alphabet) for _ in range(21)) + secrets.choice('.Oeu')
            + ''.join(secrets.choice(alphabet) for _ in range(31)))


def assert_neutralizable(cid):
    allowed = set(EMPTIED) | set(CLEARED)
    present = {row[0] for row in sql(cid, "SELECT table_name FROM information_schema.tables WHERE table_schema='galotxas' "
                                         "AND table_type='BASE TABLE' AND engine='InnoDB';")}
    need(allowed <= present, 'tablas autorizadas presentes y transaccionales')
    programs = number(cid, "SELECT (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='galotxas') "
                           "+ (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema='galotxas') "
                           "+ (SELECT COUNT(*) FROM information_schema.events WHERE event_schema='galotxas') "
                           "+ (SELECT COUNT(*) FROM information_schema.views WHERE table_schema='galotxas');")
    need(programs == 0, 'sin triggers, rutinas, eventos ni vistas')
    names = ', '.join(f"'{t}'" for t in EMPTIED)
    need(number(cid, "SELECT COUNT(*) FROM information_schema.key_column_usage WHERE referenced_table_schema='galotxas' "
                     f'AND referenced_table_name IN ({names});') == 0, 'vaciar no propaga borrados')
    unknown = sorted(f'{t}.{c}' for t, c in sql(
        cid, "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema='galotxas' "
             f"AND column_name REGEXP '{SENSITIVE}';")
        if t not in EMPTIED and c not in CLEARED.get(t, ()) and c not in REVIEWED.get(t, ()))
    if unknown:
        raise Stop('columnas sensibles sin clasificar: ' + ', '.join(unknown))
    print('  OK  columnas sensibles clasificadas')


def neutralize(cid, password):
    statements = ["SET SESSION sql_mode='STRICT_ALL_TABLES'; START TRANSACTION;"]
    statements += [f'DELETE FROM `{table}`;' for table in EMPTIED]
    statements.append(f"UPDATE `users` SET `password`='{password}', `remember_token`=NULL;")
    statements.append('UPDATE `public_identity_authorizations` SET `confirmation_token_hash`=NULL;')
    # Un error corta el cliente antes de COMMIT y el servidor revierte.
    sql(cid, '\n'.join(statements + ['COMMIT;']), DATABASE)


def verify_neutralized(cid, state, before, after):
    need(all(after[t]['rows'] == 0 for t in EMPTIED), f'{len(EMPTIED)} tablas de sesiones, tokens, colas y cache vacias')
    need(number(cid, f"SELECT COUNT(*) FROM users WHERE BINARY password <> '{state['password']}' OR remember_token IS NOT NULL;") == 0,
         'credenciales de usuario inutilizadas')
    need(number(cid, 'SELECT COUNT(*) FROM public_identity_authorizations WHERE confirmation_token_hash IS NOT NULL;') == 0,
         'enlaces de confirmacion invalidados')
    extra = unexpected(before, after)
    if extra:
        raise Stop('cambios fuera de la lista autorizada: ' + '; '.join(f'{t} ({", ".join(a)})' for t, a in extra.items()))
    kept = sum(1 for t in after if t not in differences(before, after))
    print(f'  OK  sin cambios fuera de la lista autorizada ({kept} de {len(after)} tablas identicas)')


# --- Órdenes -----------------------------------------------------------------

def open_dump(env, path):
    if env.real and Path(path) != REAL_DUMP:
        raise Stop('el proyecto real solo admite la copia autorizada')
    if not env.real and Path(path).resolve().is_relative_to(HOME / 'galotxas-backups'):
        raise Stop('el proyecto sintetico no admite copias de backup')
    stream = os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW), 'rb')
    info = os.fstat(stream.fileno())
    if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
        stream.close()
        raise Stop('el dump debe ser un archivo propio y privado')
    return stream


def scan(stream):
    """SHA-256 y bases citadas por el dump. No conserva ni muestra contenido."""
    stream.seek(0)
    digest, names = hashlib.sha256(), set()
    for line in stream:
        digest.update(line)
        match = re.match(rb'(?:CREATE DATABASE [^`\n]*|USE )`([^`\n]+)`', line)
        if match:
            names.add(match.group(1))
    stream.seek(0)
    return digest.hexdigest(), names


def prepare(env):
    if any(owned(env).values()):
        raise Stop('ya existen recursos del proyecto; no se reutilizan')
    if (env.state_dir / 'state.json').exists():
        raise Stop('existe un estado anterior; revisarlo y ejecutar destroy')
    need(excluded(env.state_dir), 'directorio privado excluido del backup de WSL')
    if env.real:
        need(excluded(REAL_DUMP), 'copia original excluida del backup de WSL')
    env.secrets.mkdir(mode=0o700, parents=True, exist_ok=True)
    for name in ('root_password', 'app_password'):
        # Legible por el usuario mysql del contenedor; en el host lo protege el directorio 0700.
        write_private(env.secrets / name, secrets.token_urlsafe(32), 0o444)
    verify_config(env, json.loads(compose(env, 'config', '--format', 'json').stdout))
    need(True, 'configuracion Compose conforme')
    image = inspect('image', IMAGE)
    if not image:
        raise Stop('falta la imagen local de MariaDB')
    compose(env, 'up', '--detach', '--wait', '--no-build', '--pull', 'never', 'db')
    state = {'project': env.project, 'phase': 'created', 'image_id': image['Id'],
             'container_id': inspect('container', env.container)['Id'], 'network_id': inspect('network', env.network)['Id'],
             'volume_created': inspect('volume', env.volume)['CreatedAt'], 'key': secrets.token_hex(32)}
    env.save(state)
    cid = target(env, state)
    need(True, 'contenedor, red y volumen acreditados, sin puertos')
    isolation(cid)
    settings = sql(cid, 'SELECT @@log_bin, @@general_log, @@slow_query_log, @@local_infile, @@event_scheduler;')[0]
    need(settings == ['0', '0', '0', '0', 'OFF'], 'sin logs de consultas, carga local ni eventos')
    need(sql(cid, "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='galotxas';") == [['0']], 'base inexistente')
    need(privileges(cid) == 0, 'usuario de aplicacion sin permisos')
    state['phase'] = 'isolated'
    env.save(state)


def privileges(cid):
    return int(sql(cid, "SELECT (SELECT COUNT(*) FROM mysql.db WHERE User='galotxas') + (SELECT COUNT(*) FROM "
                        "information_schema.user_privileges WHERE grantee LIKE '\\'galotxas\\'@%' AND privilege_type<>'USAGE');")[0][0])


def load_dump(env, cid, stream, expected):
    digest = hashlib.sha256()
    log = env.state_dir / 'import.err'
    with os.fdopen(os.open(log, os.O_RDWR | os.O_CREAT | os.O_TRUNC, 0o600), 'w+b') as errors:
        client = subprocess.Popen(['docker', '--host', 'unix:///var/run/docker.sock', 'exec', '-i', cid, 'sh', '-c', CLIENT],
                                  env=clean_env(), stdin=subprocess.PIPE, stdout=subprocess.DEVNULL, stderr=errors)
        with contextlib.suppress(BrokenPipeError):
            while block := stream.read(1 << 16):
                digest.update(block)
                client.stdin.write(block)
        with contextlib.suppress(BrokenPipeError):
            client.stdin.close()
        code = client.wait(timeout=600)
        errors.seek(0)
        message = errors.read()
    if code:
        raise Stop('importacion fallida: ' + failure(message))
    log.unlink()
    need(digest.hexdigest() == expected, 'bytes importados iguales al dump')


def restore(env, path):
    state = env.load()
    if state['phase'] != 'isolated':
        raise Stop('restore exige un entorno recien preparado; fase actual: ' + state['phase'])
    with open_dump(env, path) as stream:
        digest, names = scan(stream)
        if env.real:
            need(digest == REAL_SHA256, 'SHA-256 de la copia autorizada')
            need(excluded(REAL_DUMP), 'copia original excluida del backup de WSL')
        elif digest == REAL_SHA256:
            raise Stop('el proyecto sintetico no admite la copia real')
        need(names == {DATABASE.encode()}, 'el dump solo afecta a la base prevista')
        cid = target(env, state)
        isolation(cid)
        need(sql(cid, "SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name='galotxas';") == [['0']], 'base inexistente')
        state.update(phase='importing', dump_sha256=digest)
        env.save(state)
        load_dump(env, cid, stream, digest)
    state['phase'] = 'imported'
    env.save(state)
    key = bytes.fromhex(state['key'])
    before = reference(cid, key)
    write_private(env.state_dir / 'reference-1-imported.json', json.dumps(before, indent=1))
    print(f'  OK  referencia 1 registrada ({len(before)} tablas, {sum(t["rows"] for t in before.values())} filas)')
    assert_neutralizable(target(env, state))
    state.update(phase='neutralizing', password=unusable_hash())
    env.save(state)
    neutralize(cid, state['password'])
    after = reference(cid, key)
    write_private(env.state_dir / 'reference-2-neutralized.json', json.dumps(after, indent=1))
    print(f'  OK  referencia 2 registrada ({len(after)} tablas, {sum(t["rows"] for t in after.values())} filas)')
    verify_neutralized(cid, state, before, after)
    need(privileges(cid) == 0, 'usuario de aplicacion sin permisos')
    with open_dump(env, path) as stream:
        need(scan(stream)[0] == digest, 'copia original sin cambios')
    state['phase'] = 'verified'
    env.save(state)


def references(env):
    return [json.loads((env.state_dir / f'reference-{name}.json').read_text()) for name in ('1-imported', '2-neutralized')]


def verified(env):
    state = env.load()
    if state['phase'] not in ('verified', 'granted'):
        raise Stop('la restauracion no esta verificada; fase actual: ' + state['phase'])
    return state, target(env, state)


def check(env):
    state, cid = verified(env)
    need(True, 'destino acreditado')
    isolation(cid)
    before, after = references(env)
    need(reference(cid, bytes.fromhex(state['key'])) == after, 'datos iguales a la referencia 2')
    verify_neutralized(cid, state, before, after)
    need((privileges(cid) > 0) == (state['phase'] == 'granted'), 'permisos de aplicacion segun la fase')


def grant(env):
    check(env)
    state, cid = verified(env)
    sql(cid, "GRANT ALL PRIVILEGES ON `galotxas`.* TO 'galotxas'@'%';")
    state['phase'] = 'granted'
    env.save(state)
    need(privileges(cid) > 0, 'acceso concedido solo a la base verificada')


def validate(env):
    state, cid = verified(env)
    after = references(env)[1]
    problems = []

    def report(ok, label):
        print(('  OK    ' if ok else '  FALLO ') + label, flush=True)
        if not ok:
            problems.append(label)

    expected = sorted(p.stem for p in MIGRATIONS.glob('*.php') if p.stem <= LAST_PRODUCTION_MIGRATION)
    actual = sorted(row[0] for row in sql(cid, 'SELECT migration FROM migrations;', DATABASE))
    report(len(after) == EXPECTED_TABLES, f'tablas: {len(after)} (previstas {EXPECTED_TABLES})')
    report(actual == expected, f'migraciones: {len(actual)} (previstas {len(expected)}, '
                               f'faltan {len(set(expected) - set(actual))}, sobran {len(set(actual) - set(expected))})')

    # El dump desactiva FOREIGN_KEY_CHECKS: los huérfanos no fallan al importar.
    keys = {}
    for name, table, column, parent, parent_column in sql(
            cid, 'SELECT constraint_name, table_name, column_name, referenced_table_name, referenced_column_name '
                 "FROM information_schema.key_column_usage WHERE table_schema='galotxas' AND referenced_table_name IS NOT NULL "
                 'ORDER BY table_name, constraint_name, ordinal_position;'):
        keys.setdefault((table, name, parent), []).append((column, parent_column))
    orphans = {}
    for (table, name, parent), pairs in keys.items():
        match = ' AND '.join(f'p.`{b}`=c.`{a}`' for a, b in pairs)
        filled = ' AND '.join(f'c.`{a}` IS NOT NULL' for a, _ in pairs)
        orphans[f'{table}.{name}'] = f'(SELECT COUNT(*) FROM `{table}` c WHERE {filled} AND NOT EXISTS (SELECT 1 FROM `{parent}` p WHERE {match}))'
    count_all(cid, orphans, report, 'claves foraneas sin huerfanos')
    clauses = {f'{table}.{name}': f'(SELECT COUNT(*) FROM `{table}` WHERE NOT ({clause}))' for table, name, clause in sql(
        cid, "SELECT table_name, constraint_name, REPLACE(REPLACE(check_clause, '\\n', ' '), '\\t', ' ') "
             "FROM information_schema.check_constraints WHERE constraint_schema='galotxas';")}
    count_all(cid, clauses, report, 'CHECK cumplidos')

    print('  Filas por tabla:')
    for table, item in after.items():
        print(f'    {table}: {item["rows"]}')
    print('  Campeonatos por estado:')
    for row in sql(cid, 'SELECT status, COUNT(*) FROM championships GROUP BY status ORDER BY status;', DATABASE):
        print('    ' + ': '.join(row))
    print('  Oficializacion (categoria, campeonato, partidos validados/total, parte, version, estado, vigente, filas, ganadores, partidos):')
    rows = sql(cid, """
        SELECT c.id, c.championship_id,
            (SELECT CONCAT(COALESCE(SUM(m.status='validated'),0),'/',COUNT(*)) FROM game_matches m JOIN rounds r ON r.id=m.round_id WHERE r.category_id=c.id),
            COALESCE(o.competition_part,'sin oficializar'), COALESCE(o.version,'-'), COALESCE(o.status,'-'), COALESCE(o.current_slot,'-'),
            (SELECT COUNT(*) FROM category_official_league_rows x WHERE x.official_result_id=o.id),
            (SELECT COUNT(*) FROM category_official_cup_winners x WHERE x.official_result_id=o.id),
            (SELECT COUNT(*) FROM category_official_result_match_snapshots x WHERE x.official_result_id=o.id)
        FROM categories c LEFT JOIN category_official_results o ON o.category_id=c.id
        ORDER BY c.championship_id, c.id, o.competition_part, o.version;""", DATABASE)
    for row in rows:
        print('    ' + ' | '.join(row))
    need(reference(cid, bytes.fromhex(state['key'])) == after, 'validacion sin escrituras')
    if problems:
        raise Stop(f'{len(problems)} comprobaciones no superadas')


def count_all(cid, queries, report, label):
    if not queries:
        report(False, f'{label}: 0 encontrados')
        return
    names = list(queries)
    values = [int(v) for v in sql(cid, 'SELECT ' + ', '.join(queries[n] for n in names) + ';', DATABASE)[0]]
    bad = [f'{n}={v}' for n, v in zip(names, values, strict=True) if v]
    report(not bad, f'{label}: {len(names) - len(bad)}/{len(names)}' + (' -> ' + ', '.join(bad) if bad else ''))


def destroy(env):
    found = owned(env)
    expected = {'container': {env.container}, 'network': {env.network}, 'volume': {env.volume}}
    for kind, names in found.items():
        for name in names:
            item = inspect(kind, name)
            labels = (item['Config'] if kind == 'container' else item).get('Labels') or {}
            if name not in expected[kind] or labels.get(LABEL) != env.project \
                    or labels.get('com.docker.compose.project') != env.project:
                raise Stop('hay recursos ajenos al contrato; no se elimina nada')
    for kind, command in (('container', ('rm', '--force')), ('network', ('rm',)), ('volume', ('rm',))):
        for name in found[kind]:
            docker(kind, *command, name)
    need(not any(owned(env).values()), 'recursos Docker del proyecto eliminados')
    if env.state_dir.is_dir():
        for path in [*env.secrets.glob('*'), env.state_dir / 'state.json', env.state_dir / 'import.err']:
            path.unlink(missing_ok=True)
        if not env.real:
            for path in env.state_dir.glob('reference-*.json'):
                path.unlink()
    need(True, 'secretos y estado locales eliminados')


def confirm(env, command):
    """El proyecto real exige a una persona ante una terminal."""
    if not env.real or command in ('check', 'validate'):
        return
    phrase = f'{command} {env.project}'
    if not sys.stdin.isatty() or not sys.stdout.isatty():
        raise Stop('el proyecto real exige una terminal interactiva')
    if input(f'Escribe "{phrase}" para continuar: ') != phrase:
        raise Stop('confirmacion no recibida')


def main(argv):
    commands = {'prepare': prepare, 'check': check, 'validate': validate, 'grant': grant, 'destroy': destroy}
    if len(argv) < 2 or argv[1] not in (*commands, 'restore') or len(argv) != (3 if argv[1] == 'restore' and argv[0] != 'real' else 2):
        print(__doc__, file=sys.stderr)
        return 64
    os.umask(0o077)
    try:
        env = Env(argv[0])
        confirm(env, argv[1])
        env.state_dir.mkdir(mode=0o700, parents=True, exist_ok=True)
        if env.state_dir.is_symlink() or env.state_dir.stat().st_mode & 0o077:
            raise Stop('el directorio privado debe tener permisos 0700')
        with open(env.state_dir / 'lock', 'w') as lock:
            try:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                raise Stop('otra orden esta en curso') from None
            before = development()
            print(f'{argv[1]} [{env.project}]')
            try:
                if argv[1] == 'restore':
                    restore(env, REAL_DUMP if env.real else argv[2])
                else:
                    commands[argv[1]](env)
            finally:
                same = development() == before
                print('  OK  desarrollo intacto' if same else '  FALLO desarrollo ha cambiado durante la orden', flush=True)
            if not same:
                raise Stop('desarrollo ha cambiado durante la orden')
        print('DICTAMEN: GO')
        return 0
    except Stop as error:
        print(f'DETENIDO: {error}\nDICTAMEN: NO-GO. No se corrige ni se elimina nada automaticamente.')
    except KeyboardInterrupt:
        print('DETENIDO: interrumpido\nDICTAMEN: NO-GO. No se corrige ni se elimina nada automaticamente.')
    except Exception as error:  # El detalle podría contener datos.
        print(f'DETENIDO: fallo interno ({type(error).__name__})\nDICTAMEN: NO-GO. No se corrige ni se elimina nada automaticamente.')
    return 1


if __name__ == '__main__':
    sys.exit(main(sys.argv[1:]))
