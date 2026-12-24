#!/usr/bin/env python3
"""Restauración aislada de G0.5c. Solo muestra resultados técnicos y agregados.

Uso: python3 -I -B backend/scripts/acceptance-db.py <real|synthetic[-b..-i]> <orden> [dump]

  prepare   crea MariaDB y acredita el aislamiento, sin datos
  restore   importa, toma la referencia 1, neutraliza, toma la 2 y verifica
  check     repite las guardas y la verificación posterior, en solo lectura
  validate  valida el estado inicial (G0.5c.2c), en solo lectura
  grant     concede al usuario de aplicación acceso a la base ya verificada
  destroy   elimina solo los recursos acreditados del proyecto

  migrate-preflight  acredita el estado previo, el ejecutor y los digests v1
  migrate            repite el preflight y aplica las migraciones pendientes
  migrate-compare    compara con la referencia 2, en solo lectura
  migrate-validate   comparacion, esquema, integridad, E1/E2 y digests v1

  app-start    acredita la referencia 3, concede permisos y arranca la aplicacion
  app-admin    crea el administrador local; la contrasena se pide sin mostrarla
  app-open     abre 127.0.0.1:8091 y :5184 mientras la orden siga en marcha
  app-compare  busca cambios en las filas historicas, en solo lectura
  app-scenario prepara la competicion sintetica de la aceptacion v2
  app-http     acredita D02, D04 y D06 por la API; solo muestra codigos
  app-evidence comprueba el avance de la aceptacion, en solo lectura
  app-stop     detiene la aplicacion y retira sus permisos; conserva la base
"""
import asyncio
import base64
import contextlib
import fcntl
import getpass
import hashlib
import hmac
import http.client
import http.cookies
import io
import json
import os
from pathlib import Path
import re
import secrets
import shutil
import signal
import socket
import stat
import string
import subprocess
import sys
import tarfile
import time

HERE = Path(__file__).resolve().parent
COMPOSE_FILE = HERE.parent / 'docker' / 'docker-compose.acceptance.yml'
BACKEND = HERE.parent
MIGRATIONS = BACKEND / 'database' / 'migrations'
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
# --- Migraciones pendientes (G0.5c.3) ---
# Código de producción: el único capaz de reproducir los digests v1 sobre el
# esquema anterior, porque el actual consulta tablas que aún no existen.
PRODUCTION_COMMIT = '2d1829359fbc59f49dff3b0e30f7b842cb36cfb4'
APP_IMAGE = 'galotxas-app:latest'
# Lista cerrada: cada migración, en orden, con las tablas que crea.
PENDING = {
    '2026_11_08_000000_create_category_entry_withdrawals_tables': ('category_entry_withdrawals', 'category_entry_withdrawal_matches'),
    '2026_11_14_000000_create_league_provenance_tables': (
        'league_category_geneses', 'league_generation_manifests', 'category_entry_withdrawal_observations'),
    '2026_11_15_000000_create_game_match_result_revisions_table': ('game_match_result_revisions',),
    '2026_12_15_000000_add_category_administrative_archive': ('category_archive_events', 'category_archive_event_matches'),
    '2026_12_16_000000_create_withdrawal_confirmation_versions': ('category_entry_withdrawal_confirmation_versions',),
    '2026_12_18_000000_create_league_official_evidence': ('category_official_result_sources', 'category_official_result_participants'),
    '2026_12_19_000000_create_cup_draw_evidence': ('cup_renunciations', 'cup_draw_sources'),
    '2026_12_19_000001_create_cup_withdrawal_evidence': ('cup_withdrawals', 'cup_withdrawal_resolutions'),
    '2026_12_19_000002_create_cup_official_evidence': ('cup_official_sources', 'cup_official_participants'),
    '2026_12_20_000000_create_league_incident_resolutions': ('league_incident_resolutions',),
}
NEW_TABLES = tuple(table for tables in PENDING.values() for table in tables)
# Único cambio admitido en una tabla existente, con su definición literal.
ADDED_COLUMN = ('categories', 'archived_at', '  `archived_at` datetime(6) DEFAULT NULL,\\n')
# La primera y la quinta migración no escriben journal.
JOURNALED = tuple(name for name in PENDING if name[:10] not in ('2026_11_08', '2026_12_16'))
JOURNALS = {'league': '/var/lib/galotxas-migration-journal', 'revisions': '/var/lib/galotxas-result-revision-journal'}
# SHOW CREATE TABLE y triggers de cada tabla nueva, sin el identificador
# aleatorio de ejecución. Obtenidos y revisados en el ensayo sintético.
SCHEMA_SHA256 = {
    'category_entry_withdrawals': 'a982cb96970edbd28d179c8f8ee1c402c234fade487b6cb05439bc4bd9bff3d8',
    'category_entry_withdrawal_matches': 'df0981f3949491097a570020a13fa2151009c9a4f90a9b07e5938ebc4b96d626',
    'league_category_geneses': '23ecc04c8a19a42c02e312073a1ca250f9c1abf2089522c29be7c1b52a8c0d75',
    'league_generation_manifests': 'd62eb983be9f98ab7bb8333c94c4f50c5e67d82a2950dc6d81bad47b8a3be4f9',
    'category_entry_withdrawal_observations': '9af6ea30ef0f48a4dabcad051f03123175dbbe47a0597435080d05e42628956e',
    'game_match_result_revisions': '59e306e823ac4566ad35047205238a5ec65c723e98f3402d67badc83bab394e4',
    'category_archive_events': '98a5fc608fe7915d05c18eeb3d7a8385c9b7f3a2a80b8332ea357b449237a951',
    'category_archive_event_matches': '676c16d479480e59f54d5f230beeeae8689e88b5cebcffe9cb82e81157307dbf',
    'category_entry_withdrawal_confirmation_versions': 'd4c41a6ad69812176e32bc233cee70d5ecf656b085d3cf467e64a89a14bac9fb',
    'category_official_result_sources': '2ea7f0a3b99a718c293690b095dea7a19bd58bf5ebb5a5376f98588a7f138c7f',
    'category_official_result_participants': 'c0c0d387e8f1f1a904a9ed2a78e36bb0c246b4407b9c87df1c400b1c9232abd4',
    'cup_renunciations': '6cd01daee93500d53df06e459c0aa6f8454c6eb2e09558d9e5161f0bf0e27968',
    'cup_draw_sources': '670a152f5730a2fbe4372b90d9f2f73898f4876094585ea452df04c3a2c44f6c',
    'cup_withdrawals': 'f55f1c9d4437c0323a6027ac9be308c2785fe0b44f5f998d02573d5cb8374040',
    'cup_withdrawal_resolutions': '6f180115ef73b0056082f597cbb32332698140449b97cb331db92b62930fb35c',
    'cup_official_sources': 'b1fbca3e3f493298f6a3aa94fc970e882840ab7e754d5865497e853d240fa116',
    'cup_official_participants': 'da62a277afc2f8be25332949659d2378094b1976f45d9f48f9d652436cdc10be',
    'league_incident_resolutions': 'f8047e2baa9e16cb81469d1e7680bf8e2d82c6c598f41004e9501cdb1d3f7bbf',
}
FINAL_KEYS, FINAL_CHECKS = 121, 99
SENSITIVE = 'token|secret|passw|credential|remember|hash|api_?key|session|cookie|signature|_key'

# Los sintéticos adicionales solo sirven para ensayar en paralelo.
MODES = ('real', 'synthetic', 'synthetic-b', 'synthetic-c', 'synthetic-d', 'synthetic-e', 'synthetic-f', 'synthetic-g', 'synthetic-h', 'synthetic-i')


class Stop(Exception):
    """Condición de parada. El mensaje nunca contiene datos."""


def need(ok, label):
    if not ok:
        raise Stop(label)
    print('  OK  ' + label, flush=True)


class Env:
    def __init__(self, mode):
        if mode not in MODES:
            raise Stop('modo desconocido')
        self.real = mode == 'real'
        self.project = 'galotxas-g05c' if self.real else 'galotxas-g05c-' + mode
        self.state_dir = HOME / '.cache' / self.project
        self.secrets = self.state_dir / 'secrets'
        self.container = f'{self.project}-db-1'
        self.runner = f'{self.project}-migrate-1'
        self.app = {name: f'{self.project}-{name}-1' for name in ('app', 'web')}
        self.files = self.state_dir / 'app'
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
                         'GALOTXAS_ACCEPTANCE_SECRETS': str(env.secrets), 'GALOTXAS_ACCEPTANCE_STATE': str(env.state_dir),
                         'GALOTXAS_ACCEPTANCE_USER': f'{os.getuid()}:{os.getgid()}'})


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
    for kind, name in (('container', env.container), *(('container', name) for name in (env.runner, *env.app.values())), ('network', env.network), ('volume', env.volume)):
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


def target(env, state, services=()):
    """Acredita el destino antes de cada operación. Devuelve el ID del contenedor.

    Solo admite en la red, además de la base, los servicios de aplicación indicados.
    """
    found = owned(env)
    container, network, volume = (inspect(*item) for item in (
        ('container', env.container), ('network', env.network), ('volume', env.volume)))
    guests = {name: inspect('container', name) for name in services}
    if not all(guests.values()):
        raise Stop('la aplicacion no esta en marcha')
    if found != {'container': {env.container, *guests}, 'network': {env.network}, 'volume': {env.volume}} \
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
        network['Internal'] is True, not network['EnableIPv6'], set(network['Containers']) == {container['Id'], *(item['Id'] for item in guests.values())},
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


def outside():
    """Destinos que nunca deben ser accesibles, incluida la base de desarrollo."""
    dev = inspect('container', 'galotxas-db-1')
    addresses = [n['IPAddress'] for n in dev['NetworkSettings']['Networks'].values() if n['IPAddress']] if dev else []
    gateways = [n['Gateway'] for n in dev['NetworkSettings']['Networks'].values() if n['Gateway']] if dev else []
    probes = [('1.1.1.1', 443), ('8.8.8.8', 53), ('192.168.65.254', 3307), ('172.17.0.1', 3307)]
    need(dev is None or bool(addresses) or dev['State']['Status'] != 'running', 'direccion de desarrollo incluida en las sondas')
    return probes + [(a, 3306) for a in addresses] + [(g, 3307) for g in gateways]


def isolation(cid):
    """Sondas de red desde el contenedor, con control positivo."""
    probes = outside()
    script = 'p(){ timeout 2 bash -c "exec 3<>/dev/tcp/$1/$2" 2>/dev/null && echo open || echo closed; }; p 127.0.0.1 3306;'
    script += ''.join(f'p {host} {port} & ' for host, port in probes) + 'wait;'
    script += 'awk \'$2=="00000000"{n++} END{print "routes",n+0}\' /proc/net/route;'
    script += 'timeout 3 getent hosts example.com >/dev/null && echo dns || echo nodns'
    lines = docker('exec', cid, 'bash', '-c', script).stdout.split('\n')
    need(lines[0] == 'open', 'sonda de red operativa (control positivo)')
    need(lines[1:1 + len(probes)] == ['closed'] * len(probes) and 'routes 0' in lines and 'nodns' in lines,
         f'sin salida externa ni acceso a desarrollo ({len(probes)} destinos)')


def excluded(path, excludes=EXCLUDES):
    """La ruta, o un ancestro, figura literalmente entre las exclusiones del backup."""
    if not excludes.is_file():
        return False
    lines = {line.strip() for line in excludes.read_text().splitlines()}
    return any(str(item) in lines for item in (path, *path.parents))


# --- Referencias -------------------------------------------------------------

def reference(cid, key, previous_migrations=None, limits=None):
    """Recuentos y huellas HMAC por tabla y columna, sin conservar valores.

    Con previous_migrations devuelve la vista del esquema anterior: omite solo
    las tablas nuevas, la columna añadida con su línea exacta del DDL y las
    filas de `migrations` posteriores a ese número. El resto se lee completo.
    limits acota las filas leídas por tabla, en orden de clave primaria.
    """
    limits = limits or ({'migrations': previous_migrations} if previous_migrations is not None else {})
    past = previous_migrations is not None
    added_table, added_column, added_line = ADDED_COLUMN
    columns, primary = {}, {}
    for table, column in sql(cid, "SELECT table_name, column_name FROM information_schema.columns WHERE table_schema='galotxas' "
                                  'ORDER BY table_name, ordinal_position;'):
        if past and (table in NEW_TABLES or (table, column) == (added_table, added_column)):
            continue
        columns.setdefault(table, []).append(column)
    for table, column in sql(cid, "SELECT table_name, column_name FROM information_schema.key_column_usage WHERE table_schema='galotxas' "
                                  "AND constraint_name='PRIMARY' ORDER BY table_name, ordinal_position;"):
        primary.setdefault(table, []).append(column)
    script = ["SET time_zone='+00:00'; START TRANSACTION READ ONLY;"]
    for table, names in columns.items():
        order = ', '.join(f'`{c}`' for c in primary.get(table, names))
        script.append(f"SELECT '#T', '{table}'; SHOW CREATE TABLE `{table}`;")
        script.append('SELECT ' + ', '.join(f'HEX(CAST(`{c}` AS BINARY))' for c in names) + f' FROM `{table}` ORDER BY {order}'
                      + (f' LIMIT {limits[table]}' if table in limits else '') + ';')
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
            if past and table == added_table and ddl.count(added_line) == 1:
                ddl = ddl.replace(added_line, '')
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
    return int(sql(cid, "SELECT (SELECT COUNT(*) FROM mysql.db WHERE User='galotxas') + (SELECT COUNT(*) FROM mysql.tables_priv "
                        "WHERE User='galotxas') + (SELECT COUNT(*) FROM mysql.columns_priv WHERE User='galotxas') + (SELECT COUNT(*) FROM "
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
    problems, report = reporter()

    expected = sorted(p.stem for p in MIGRATIONS.glob('*.php') if p.stem <= LAST_PRODUCTION_MIGRATION)
    actual = sorted(row[0] for row in sql(cid, 'SELECT migration FROM migrations;', DATABASE))
    report(len(after) == EXPECTED_TABLES, f'tablas: {len(after)} (previstas {EXPECTED_TABLES})')
    report(actual == expected, f'migraciones: {len(actual)} (previstas {len(expected)}, '
                               f'faltan {len(set(expected) - set(actual))}, sobran {len(set(actual) - set(expected))})')

    integrity(cid, report)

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


def integrity(cid, report):
    """Huérfanos y CHECK incumplidos. Devuelve cuántas restricciones existen."""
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
    return len(keys), len(clauses)


def count_all(cid, queries, report, label):
    if not queries:
        report(False, f'{label}: 0 encontrados')
        return
    names = list(queries)
    values = [int(v) for v in sql(cid, 'SELECT ' + ', '.join(queries[n] for n in names) + ';', DATABASE)[0]]
    bad = [f'{n}={v}' for n, v in zip(names, values, strict=True) if v]
    report(not bad, f'{label}: {len(names) - len(bad)}/{len(names)}' + (' -> ' + ', '.join(bad) if bad else ''))


# --- Migraciones (G0.5c.3) ---------------------------------------------------

RUNTIME = ('app', 'config', 'database', 'routes', 'resources', 'public', 'artisan', 'composer.json',
           'bootstrap/app.php', 'bootstrap/providers.php')
ACCOUNT = "'galotxas'@'%'"
READ = ('GRANT SELECT ON `galotxas`.*',)
# Sin UPDATE ni DELETE en ninguna tabla e INSERT solo en `migrations`: el motor
# impide modificar filas históricas. DROP solo alcanza a las tablas nuevas, por
# la compensación de las dos primeras migraciones.
MIGRATE = ('GRANT SELECT, REFERENCES, LOCK TABLES ON `galotxas`.*', 'GRANT INSERT ON `galotxas`.`migrations`',
           'GRANT ALTER ON `galotxas`.`categories`',
           *(f'GRANT CREATE, ALTER, INDEX, DROP, REFERENCES, TRIGGER ON `galotxas`.`{table}`' for table in NEW_TABLES))


@contextlib.contextmanager
def access(cid, grants):
    """Concede permisos solo mientras dura el bloque y acredita su retirada."""
    if privileges(cid):
        raise Stop('el usuario de aplicacion ya tenia permisos')
    try:
        sql(cid, '\n'.join(f'{grant} TO {ACCOUNT};' for grant in grants))
        yield
    finally:
        sql(cid, f'REVOKE ALL PRIVILEGES, GRANT OPTION FROM {ACCOUNT};')
        if privileges(cid):
            raise Stop('no se han retirado los permisos del usuario de aplicacion')


@contextlib.contextmanager
def uninterrupted():
    """Ctrl-C no corta un DDL en curso."""
    previous = signal.signal(signal.SIGINT, signal.SIG_IGN)
    try:
        yield
    finally:
        signal.signal(signal.SIGINT, previous)


def git(*args):
    done = subprocess.run(['git', '-C', str(BACKEND.parent), *args], env=clean_env(), stdin=subprocess.DEVNULL, capture_output=True)
    if done.returncode:
        raise Stop(f'git {args[0]} ha fallado')
    return done.stdout


def baseline(env):
    """Código de producción extraído de Git. Las dependencias son las mismas."""
    if git('show', f'{PRODUCTION_COMMIT}:backend/composer.lock') != (BACKEND / 'composer.lock').read_bytes():
        raise Stop('las dependencias difieren de las de produccion')
    root = env.state_dir / 'baseline'
    if root.exists():
        shutil.rmtree(root)
    root.mkdir(mode=0o700)
    data = git('archive', '--format=tar', PRODUCTION_COMMIT, *(f'backend/{path}' for path in RUNTIME))
    with tarfile.open(fileobj=io.BytesIO(data)) as archive:
        archive.extractall(root, filter='data')
    return root / 'backend'


def settings():
    lines = (BACKEND / 'docker/acceptance.env.example').read_text().splitlines()
    pairs = [line.split('=', 1) for line in lines if line and not line.startswith('#')]
    return {name: value.strip('"') for name, value in pairs if name not in ('APP_KEY', 'DB_PASSWORD')}


# La contraseña se lee del secreto montado y la clave es efímera: ninguna queda
# en la definición del contenedor.
ENTRY = ('test ! -e /var/www/.env || exit 97; DB_PASSWORD="$(cat /run/secrets/app_password)"; '
         'APP_KEY="base64:$(head -c 32 /dev/urandom | base64)"; export DB_PASSWORD APP_KEY; exec "$@"')


def run_laravel(env, code, journal, command, output, errors):
    """Ejecuta un proceso Laravel de un solo uso en la red aislada. Devuelve su código."""
    image = inspect('image', APP_IMAGE)
    if not image:
        raise Stop('falta la imagen local de PHP')
    mounts = {f'/var/www/{path}': (code / path, False) for path in RUNTIME}
    mounts['/var/www/vendor'] = (BACKEND / 'vendor', False)
    mounts['/run/secrets/app_password'] = (env.secrets / 'app_password', False)
    mounts['/acceptance-probe.php'] = (HERE / 'acceptance-probe.php', False)
    for name, path in JOURNALS.items():
        mounts[path] = (journal / name, True)
    values = {**settings(), 'HOME': '/tmp', 'LEAGUE_PROVENANCE_MIGRATION_JOURNAL_DIRECTORY': JOURNALS['league'],
              'RESULT_REVISION_MIGRATION_JOURNAL_DIRECTORY': JOURNALS['revisions']}
    user = f'{os.getuid()}:{os.getgid()}'
    created = docker(
        'create', '--name', env.runner, '--label', f'{LABEL}={env.project}', '--network', env.network, '--dns', '127.0.0.1',
        '--sysctl', 'net.ipv6.conf.all.disable_ipv6=1', '--user', user, '--read-only', '--cap-drop', 'ALL',
        '--security-opt', 'no-new-privileges:true', '--restart', 'no', '--log-driver', 'none', '--pull', 'never', '--workdir', '/var/www',
        *(f'--tmpfs={path}:uid={os.getuid()},gid={os.getgid()}' for path in ('/tmp', '/var/www/storage', '/var/www/bootstrap/cache')),
        *(f'--mount=type=bind,source={source},target={target}' + ('' if write else ',readonly') for target, (source, write) in mounts.items()),
        *(f'--env={name}={value}' for name, value in values.items()),
        image['Id'], 'sh', '-c', ENTRY, 'runner', *command).stdout.strip()
    try:
        item = inspect('container', created)
        host = item['HostConfig']
        actual = {m['Destination']: (Path(m['Source']), m['RW']) for m in item['Mounts']}
        if not (item['Name'] == '/' + env.runner and item['Image'] == image['Id'] and item['Config']['User'] == user and os.getuid() != 0
                and set(item['NetworkSettings']['Networks']) == {env.network} and host['NetworkMode'] == env.network
                and host['ReadonlyRootfs'] and host['CapDrop'] == ['ALL'] and not host['CapAdd'] and not host['Privileged']
                and not host['PortBindings'] and not host['ExtraHosts'] and host['LogConfig']['Type'] == 'none'
                and host['RestartPolicy']['Name'] == 'no' and actual == mounts):
            raise Stop('el ejecutor creado no cumple el contrato de aislamiento')
        with uninterrupted():
            subprocess.run(['docker', '--host', 'unix:///var/run/docker.sock', 'start', '--attach', created], env=clean_env(),
                           stdin=subprocess.DEVNULL, stdout=output, stderr=errors, start_new_session=True)
        state = inspect('container', created)['State']
        if state['Status'] != 'exited':
            raise Stop('el ejecutor no ha terminado; revisarlo antes de continuar')
        return state['ExitCode']
    finally:
        item = inspect('container', created)
        if item and item['State']['Status'] in ('created', 'exited'):
            docker('container', 'rm', created)


def private(path):
    return os.fdopen(os.open(path, os.O_RDWR | os.O_CREAT | os.O_TRUNC, 0o600), 'w+b')


def probe(env, state, cid, code, directory, label):
    """Configuración efectiva, digests v1 y rankings, con permiso solo de lectura."""
    destinations = [f'{host}:{port}' for host, port in outside()]
    with private(directory / f'probe-{label}.json') as output, private(directory / f'probe-{label}.err') as errors:
        with access(cid, READ):
            status = run_laravel(env, code, directory, ['php', '/acceptance-probe.php', *destinations], output, errors)
        output.seek(0)
        text = output.read()
    target(env, state)
    if status:
        raise Stop(f'la sonda de Laravel ha fallado (codigo {status}); detalle en el directorio privado')
    result = json.loads(text)
    need(result['memory_limit'] == '256M' and result['peak_mb'] < 256, f'PHP {result["php"]} con limite de 256 MB (pico {result["peak_mb"]} MB)')
    need(result['environment'] == 'local' and result['debug'] is False and result['env_file'] is False, 'entorno local, sin depuracion ni .env')
    need(result['target'] == ['mariadb', 'db', '3306', DATABASE, 'galotxas'] and result['server'] == cid[:12], 'Laravel conectado al servidor acreditado')
    need(result['effects'] == ['array', 'sync', 'array', None], 'correo, colas, cache y logs sin efectos externos')
    need(result['open'] == 0 and result['destinations'] == len(destinations) and not result['dns'],
         f'ejecutor sin salida externa ni acceso a desarrollo ({len(destinations)} destinos)')
    return result


def official(result, code):
    """Exige reproducir cada digest almacenado y sus filas. Nunca lo sustituye."""
    if result['issues']:
        raise Stop(f'evidencia oficial no reproducible con el codigo {code}: '
                   + ', '.join(f'{name}={count}' for name, count in result['issues'].items()))
    for part, name in (('league', 'Liga'), ('cup', 'Copa')):
        item = result['official'][part]
        expected = item['total'] if result['current_code'] else 0
        need(item['total'] > 0 and item['digest'] == item['rows'] == item['total'] and item['schema'] == expected,
             f'digests y filas oficiales de {name} v1 reproducidos con el codigo {code}: {item["digest"]}/{item["total"]}')


def previous_migrations():
    return sorted(path.stem for path in MIGRATIONS.glob('*.php') if path.stem <= LAST_PRODUCTION_MIGRATION)


def original_intact(env):
    if env.real:
        need(excluded(REAL_DUMP), 'copia original excluida del backup de WSL')
        with open_dump(env, REAL_DUMP) as stream:
            need(scan(stream)[0] == REAL_SHA256, 'copia original sin cambios')


def migrate_preflight(env):
    """Devuelve estado, contenedor y directorio de evidencias de este intento."""
    state = env.load()
    if state['phase'] != 'verified':
        raise Stop('migrar exige la restauracion verificada y sin permisos; fase actual: ' + state['phase'])
    cid = target(env, state)
    need(True, 'proyecto, contenedor, servidor, red y volumen acreditados')
    need(excluded(env.state_dir), 'directorio privado excluido del backup de WSL')
    isolation(cid)
    if env.real:
        need(not git('status', '--porcelain', '--', 'backend').strip(), 'codigo del backend consolidado en Git')
    versioned = sorted(path.stem for path in MIGRATIONS.glob('*.php'))
    need(versioned == previous_migrations() + list(PENDING), f'{len(PENDING)} migraciones pendientes, exactamente las previstas')
    before = references(env)[1]
    need(reference(cid, bytes.fromhex(state['key'])) == before, 'datos y esquema iguales a la referencia 2')
    need([row[0] for row in sql(cid, 'SELECT migration FROM migrations ORDER BY migration;', DATABASE)] == previous_migrations(),
         f'{len(previous_migrations())} migraciones registradas, las de produccion')
    need(privileges(cid) == 0, 'usuario de aplicacion sin permisos')
    need(number(cid, "SELECT COUNT(*) FROM category_entries WHERE status='withdrawn';") == 0, 'sin retiradas previas sin evidencia')
    original_intact(env)
    directory = env.state_dir / time.strftime('migration-%Y%m%dT%H%M%SZ', time.gmtime())
    directory.mkdir(mode=0o700)
    for name in JOURNALS:
        (directory / name).mkdir(mode=0o700)
    result = probe(env, state, cid, baseline(env), directory, 'before')
    official(result, 'de produccion')
    need(privileges(cid) == 0 and reference(cid, bytes.fromhex(state['key'])) == before, 'preflight sin escrituras y permisos retirados')
    return state, cid, directory


def progress(cid):
    names = ', '.join(f"'{name}'" for name in PENDING)
    tables = ', '.join(f"'{table}'" for table in NEW_TABLES)
    done = number(cid, f'SELECT COUNT(*) FROM migrations WHERE migration IN ({names});')
    created = number(cid, f"SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='galotxas' AND table_name IN ({tables});")
    return f'{done}/{len(PENDING)} migraciones registradas, {created}/{len(NEW_TABLES)} tablas nuevas'


def migrate(env):
    state, cid, directory = migrate_preflight(env)
    state.update(phase='migrating', migration=directory.name, code=git('rev-parse', 'HEAD').decode().strip())
    env.save(state)
    paths = [f'--path=database/migrations/{name}.php' for name in PENDING]
    with private(directory / 'migrate.log') as log:
        with access(cid, MIGRATE):
            status = run_laravel(env, BACKEND, directory, ['php', 'artisan', 'migrate', '--force', '--no-interaction', *paths], log, log)
        log.seek(0)
        codes = sorted(set(re.findall(rb'SQLSTATE\[(\w+)\][^\n]{0,40}?: (\d{4})\b', log.read())))
    target(env, state)
    print('  ' + progress(cid))
    if status:
        detail = ', '.join(f'{a.decode()}/{b.decode()}' for a, b in codes) or 'sin codigo SQL'
        raise Stop(f'migracion fallida ({detail}); entorno, journal y log conservados, sin reintento posible')
    state['phase'] = 'migrated'
    env.save(state)
    need(True, 'Laravel ha terminado sin errores y los permisos estan retirados')
    print('  Siguiente orden: migrate-validate')


def migrated(env):
    state = env.load()
    if state['phase'] not in ('migrated', 'migration_verified'):
        raise Stop('las migraciones no han terminado; fase actual: ' + state['phase'])
    return state, target(env, state)


def schema_hashes(cid):
    """Huella del DDL efectivo y de los triggers de cada tabla nueva existente."""
    present = {row[0] for row in sql(cid, "SELECT table_name FROM information_schema.tables WHERE table_schema='galotxas';")}
    charset, collation = sql(cid, 'SELECT @@character_set_database, @@collation_database;', DATABASE)[0]
    result = {}
    for table in (t for t in NEW_TABLES if t in present):
        ddl = '\t'.join(sql(cid, f'SHOW CREATE TABLE `{table}`;', DATABASE)[0])
        ddl = re.sub(r"(COMMENT='galotxas:[\w:.-]+:)[0-9a-f]{32}'", r"\1TOKEN'", re.sub(r' AUTO_INCREMENT=\d+', '', ddl))
        if table == 'category_entry_withdrawal_confirmation_versions':
            # Solo numérica y sin collation propia: hereda la de la base.
            ddl = ddl.replace(f'DEFAULT CHARSET={charset} COLLATE={collation}', 'DEFAULT CHARSET=DATABASE')
        triggers = sql(cid, 'SELECT trigger_name, action_timing, event_manipulation, action_orientation, definer, action_statement '
                            f"FROM information_schema.triggers WHERE trigger_schema='galotxas' AND event_object_table='{table}' ORDER BY trigger_name;")
        result[table] = hashlib.sha256(json.dumps([ddl, triggers], ensure_ascii=False).encode()).hexdigest()
    return result


def compare(env, state, cid, report):
    """Cotejo con la referencia 2: igualdad total salvo la lista autorizada, que se exige entera."""
    before = references(env)[1]
    known = before['migrations']['rows']
    changes = differences(before, reference(cid, bytes.fromhex(state['key']), known))
    report(not changes, f'{len(before)} tablas previas identicas en filas, columnas y esquema, salvo la columna autorizada'
           + (' -> ' + '; '.join(f'{table} ({", ".join(items)})' for table, items in changes.items()) if changes else ''))
    table, column, _ = ADDED_COLUMN
    present = number(cid, f"SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='galotxas' AND table_name='{table}' AND column_name='{column}';")
    report(present == 1 and number(cid, f'SELECT COUNT(*) FROM `{table}` WHERE `{column}` IS NOT NULL;') == 0,
           f'{table}.{column} presente y vacia en todas las filas')
    added = sql(cid, f'SELECT migration, batch - (SELECT MAX(batch) FROM (SELECT batch FROM migrations ORDER BY id LIMIT {known}) p) '
                     f'FROM migrations ORDER BY id LIMIT 1000 OFFSET {known};', DATABASE)
    report(added == [[name, '1'] for name in PENDING], f'{len(added)} migraciones aplicadas (previstas {len(PENDING)}, en orden y en un solo lote)')
    hashes = schema_hashes(cid)
    missing = [t for t in NEW_TABLES if t not in hashes]
    report(not missing, f'{len(hashes)} tablas nuevas (previstas {len(NEW_TABLES)})' + (' -> faltan ' + ', '.join(missing) if missing else ''))
    filled = [t for t in hashes if number(cid, f'SELECT COUNT(*) FROM `{t}`;')]
    report(not filled, 'tablas nuevas sin filas: ni retiradas, ni incidencias, ni procedencia fabricada'
           + (' -> ' + ', '.join(filled) if filled else ''))
    return hashes


def reporter():
    problems = []

    def report(ok, label):
        print(('  OK    ' if ok else '  FALLO ') + label, flush=True)
        if not ok:
            problems.append(label)
    return problems, report


def migrate_compare(env):
    state, cid = migrated(env)
    problems, report = reporter()
    compare(env, state, cid, report)
    if problems:
        raise Stop(f'{len(problems)} comprobaciones no superadas')


def migrate_validate(env):
    state, cid = migrated(env)
    isolation(cid)
    problems, report = reporter()
    hashes = compare(env, state, cid, report)
    wrong = [t for t, value in hashes.items() if value != SCHEMA_SHA256.get(t)]
    report(not wrong, 'definicion y triggers de las tablas nuevas conformes' + (' -> ' + ', '.join(wrong) if wrong else ''))
    others = number(cid, "SELECT (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema='galotxas') "
                         "+ (SELECT COUNT(*) FROM information_schema.events WHERE event_schema='galotxas') "
                         "+ (SELECT COUNT(*) FROM information_schema.views WHERE table_schema='galotxas') + (SELECT COUNT(*) FROM "
                         "information_schema.triggers WHERE trigger_schema='galotxas' AND event_object_table NOT IN ("
                    + ', '.join(f"'{t}'" for t in NEW_TABLES) + '));')
    report(others == 0, 'sin vistas, rutinas, eventos ni triggers ajenos')
    report(integrity(cid, report) == (FINAL_KEYS, FINAL_CHECKS), f'restricciones previstas: {FINAL_KEYS} claves foraneas y {FINAL_CHECKS} CHECK')
    directory = env.state_dir / state['migration']
    last = [json.loads(path.read_text().splitlines()[-1]) for name in JOURNALS for path in sorted((directory / name).glob('*.jsonl'))]
    report(sorted(item['migration'] for item in last) == sorted(JOURNALED)
           and all(item['state'] == 'schema_verified_awaiting_laravel_record' for item in last), f'{len(last)} journals completos (previstos {len(JOURNALED)})')
    if problems:
        raise Stop(f'{len(problems)} comprobaciones no superadas')
    before = json.loads((directory / 'probe-before.json').read_text())
    for code, path, label in (('de produccion', baseline(env), 'after-production'), ('actual', BACKEND, 'after-current')):
        result = probe(env, state, cid, path, directory, label)
        official(result, code)
        need({k: v['total'] for k, v in result['official'].items()} == {k: v['total'] for k, v in before['official'].items()},
             'mismo numero de resultados oficiales que antes de migrar')
        need(result['rankings'] == before['rankings'], f'{len(result["rankings"])} rankings identicos con el codigo {code}')
    key = bytes.fromhex(state['key'])
    need(not differences(references(env)[1], reference(cid, key, len(previous_migrations()))) and privileges(cid) == 0,
         'validacion sin escrituras y permisos retirados')
    write_private(env.state_dir / 'reference-3-migrated.json', json.dumps(reference(cid, key), indent=1))
    need(True, 'referencia 3 registrada')
    original_intact(env)
    state['phase'] = 'migration_verified'
    env.save(state)


# --- Aplicación (G0.5c.4) ----------------------------------------------------

# Puerto local de cada socket. Coinciden con acceptance.env.example y nginx.conf.
PORTS = {'backend': 8091, 'frontend': 5184}
NODE_IMAGE = 'node:24-bookworm-slim'
SOURCES = ('src', 'public', 'scripts', 'index.html', 'vite.config.js', 'package.json', 'node_modules')
# Únicos destinos externos del frontend: enlaces de navegación e identificadores
# de formato o documentación. Uno nuevo obliga a revisarlo.
LINKS = {'www.w3.org', 'schema.org', 'github.com', 'react.dev', 'reactrouter.com', 'www.aepd.es', 'www.facebook.com',
         'www.instagram.com', 'localhost', 'localhost:8080', 'i.test', '127.0.0.1:8091'}


def stage(env, phases):
    state = env.load()
    if state['phase'] not in phases:
        raise Stop('la base no esta validada tras las migraciones; fase actual: ' + state['phase'])
    return state


def wake(env, state):
    """Arranca la base si está detenida, por ejemplo tras apagar el equipo."""
    item = inspect('container', env.container)
    if not item or item['Id'] != state['container_id'] or item['Config']['Labels'].get(LABEL) != env.project:
        raise Stop('la identidad o el aislamiento del destino no coinciden')
    if item['State']['Status'] != 'exited':
        return
    docker('container', 'start', item['Id'])
    for _ in range(60):
        if inspect('container', item['Id'])['State'].get('Health', {}).get('Status') == 'healthy':
            print('  OK  base detenida arrancada de nuevo')
            return
        time.sleep(1)
    raise Stop('la base no ha arrancado')


def shutdown(env, state):
    """Elimina los dos contenedores de aplicación y retira los permisos. La base queda en marcha."""
    for name in env.app.values():
        item = inspect('container', name)
        if item:
            labels = item['Config']['Labels']
            if labels.get(LABEL) != env.project or labels.get('com.docker.compose.project') != env.project:
                raise Stop('hay un contenedor ajeno con el nombre de la aplicacion')
            docker('container', 'rm', '--force', item['Id'])
    cid = target(env, state)
    sql(cid, f'REVOKE ALL PRIVILEGES, GRANT OPTION FROM {ACCOUNT};')
    need(privileges(cid) == 0, 'aplicacion detenida y sin permisos')
    return cid


def third_reference(env):
    """La referencia 3 debe existir y ser la del esquema migrado completo."""
    path = env.state_dir / 'reference-3-migrated.json'
    if not path.is_file():
        raise Stop('falta la referencia 3')
    data = json.loads(path.read_text())
    if len(data) != EXPECTED_TABLES + len(NEW_TABLES) or data['migrations']['rows'] != len(previous_migrations()) + len(PENDING):
        raise Stop('la referencia 3 no corresponde al esquema migrado')
    return data


def historical(cid, key, before):
    """Esquema actual y solo las primeras filas de cada tabla, tantas como tenía la referencia."""
    return differences(before, reference(cid, key, limits={table: item['rows'] for table, item in before.items()}))


def application_grants(cid):
    """Lectura y escritura de filas. Sin DDL y sin escribir en `migrations`."""
    tables = [row[0] for row in sql(cid, "SELECT table_name FROM information_schema.tables WHERE table_schema='galotxas' ORDER BY table_name;")]
    # MariaDB exige TRIGGER al definidor de cada trigger, que es esta cuenta: sin
    # él, toda escritura en esas tablas falla.
    guarded = {row[0] for row in sql(cid, "SELECT DISTINCT event_object_table FROM information_schema.triggers WHERE trigger_schema='galotxas';")}
    if not guarded <= set(NEW_TABLES):
        raise Stop('hay triggers en tablas no previstas')
    return ('GRANT SELECT ON `galotxas`.*',
            *(f"GRANT INSERT, UPDATE, DELETE{', TRIGGER' if t in guarded else ''} ON `galotxas`.`{t}`" for t in tables if t != 'migrations'))


def build_frontend(env):
    """Compila React sin red y sin los .env locales, que no se montan."""
    if not inspect('image', NODE_IMAGE):
        raise Stop('falta la imagen local de Node')
    output = env.files / 'frontend'
    front = BACKEND.parent / 'frontend'
    values = {'HOME': '/tmp', 'VITE_API_BASE_URL': f"http://127.0.0.1:{PORTS['backend']}/api/v1", 'VITE_PUBLIC_SITE_URL': '',
              'VITE_PUBLIC_INDEXING_ENABLED': 'false'}
    done = docker('run', '--rm', '--label', f'{LABEL}={env.project}', '--network', 'none', '--pull', 'never', '--log-driver', 'none',
                  '--user', f'{os.getuid()}:{os.getgid()}', '--read-only', '--cap-drop', 'ALL', '--security-opt', 'no-new-privileges:true',
                  '--tmpfs', '/tmp', '--workdir', '/work', *(f'--env={k}={v}' for k, v in values.items()),
                  *(f'--mount=type=bind,source={front / name},target=/work/{name},readonly' for name in SOURCES),
                  f'--mount=type=bind,source={output},target=/out', NODE_IMAGE, 'node', 'node_modules/vite/bin/vite.js', 'build',
                  '--configLoader', 'runner', '--outDir', '/out', '--emptyOutDir', '--logLevel', 'error', check=False)
    if done.returncode or not (output / 'index.html').is_file():
        raise Stop('el frontend no ha compilado')
    text = '\n'.join(p.read_text(errors='replace') for p in output.rglob('*') if p.suffix in ('.js', '.css', '.html', '.svg', '.txt', '.json'))
    hosts = set(re.findall(r'(?:https?:)?//((?:[a-z0-9-]+\.)+[a-z]{2,}|localhost(?::\d+)?|\d+(?:\.\d+){3}(?::\d+)?)', text))
    if values['VITE_API_BASE_URL'] not in text or hosts - LINKS:
        raise Stop('el frontend compilado cita destinos no previstos: ' + ', '.join(sorted(hosts - LINKS)))
    need(True, 'frontend compilado sin red; solo usa la API local')


def verify_services(env):
    """Inspecciona los contenedores creados antes de abrir ningún acceso."""
    for service, name in env.app.items():
        item = inspect('container', name)
        host, writable = item['HostConfig'], {m['Source'] for m in item['Mounts'] if m['RW'] and m['Type'] == 'bind'}
        allowed = {str(env.files / d) for d in (('media', 'logs') if service == 'app' else ('logs', 'run'))}
        image = inspect('image', APP_IMAGE if service == 'app' else 'nginx:1.27-alpine')
        if not (item['State']['Running'] and image and item['Image'] == image['Id']
                and item['Config']['Labels'].get(LABEL) == env.project and item['Config']['User'] == f'{os.getuid()}:{os.getgid()}'
                and set(item['NetworkSettings']['Networks']) == {env.network} and host['ReadonlyRootfs'] and host['CapDrop'] == ['ALL']
                and not host['CapAdd'] and not host['Privileged'] and not host['PortBindings'] and not host['ExtraHosts']
                and not any((item['NetworkSettings']['Ports'] or {}).values())
                and host['LogConfig']['Type'] == 'none' and host['RestartPolicy']['Name'] == 'no' and writable == allowed
                and not any('docker.sock' in m['Source'] or m['Source'].endswith('/.env') for m in item['Mounts'])):
            raise Stop(f'el servicio {service} no cumple el contrato de aislamiento')
    need(True, 'Laravel y Nginx sin puertos, privilegios ni escritura fuera del directorio privado')
    probes = outside()
    for service, control in (('app', ('db', 3306)), ('web', ('app', 9000))):
        script = f'p(){{ timeout 3 nc -z -w 2 $1 $2 2>/dev/null && echo open || echo closed; }}; p {control[0]} {control[1]};'
        script += ''.join(f'p {h} {p} & ' for h, p in probes) + 'wait;'
        script += 'awk \'$2=="00000000"{n++} END{print "routes",n+0}\' /proc/net/route;'
        script += 'timeout 5 getent hosts example.com >/dev/null && echo dns || echo nodns'
        lines = docker('exec', env.app[service], 'sh', '-c', script).stdout.split('\n')
        need(lines[0] == 'open' and lines[1:1 + len(probes)] == ['closed'] * len(probes) and 'routes 0' in lines and 'nodns' in lines,
             f'servicio {service} sin salida externa ni acceso a desarrollo ({len(probes)} destinos)')


def app_start(env):
    state = stage(env, ('migration_verified', 'acceptance'))
    need(excluded(env.state_dir), 'directorio privado excluido del backup de WSL')
    if env.real:
        need(not git('status', '--porcelain', '--', 'backend', 'frontend').strip(), 'codigo consolidado en Git')
    wake(env, state)
    cid = shutdown(env, state)
    need(True, 'proyecto, contenedor, servidor, red y volumen acreditados')
    isolation(cid)
    before, key = third_reference(env), bytes.fromhex(state['key'])
    if state['phase'] == 'migration_verified':
        need(reference(cid, key) == before, 'datos y esquema iguales a la referencia 3')
    else:
        # Tras las primeras pruebas los datos ya difieren; el esquema no puede.
        now = reference(cid, key)
        need({t: i['schema'] for t, i in now.items()} == {t: i['schema'] for t, i in before.items()} and now['migrations'] == before['migrations'],
             'esquema y migraciones iguales a la referencia 3')
    need(schema_hashes(cid) == SCHEMA_SHA256, 'definicion y triggers de inmutabilidad conformes')
    for name in ('frontend', 'media', 'logs', 'run'):
        (env.files / name).mkdir(mode=0o700, parents=True, exist_ok=True)
    for path in (env.files / 'run').glob('*.sock'):
        path.unlink()
    if not (env.secrets / 'app_key').exists():
        write_private(env.secrets / 'app_key', 'base64:' + base64.b64encode(secrets.token_bytes(32)).decode(), 0o444)
    build_frontend(env)
    state['phase'] = 'acceptance'
    env.save(state)
    try:
        sql(cid, '\n'.join(f'{grant} TO {ACCOUNT};' for grant in application_grants(cid)))
        need(True, 'permisos concedidos: filas de la aplicacion, sin DDL ni escritura en migraciones')
        compose(env, '--profile', 'app', 'up', '--detach', '--no-deps', '--no-recreate', '--no-build', '--pull', 'never', 'app', 'web')
        for _ in range(30):
            if health(env) == 200:
                break
            time.sleep(1)
        need(health(env) == 200, 'Laravel responde a traves de Nginx')
        target(env, state, tuple(env.app.values()))
        verify_services(env)
        need(number(cid, 'SELECT COUNT(*) FROM migrations;') == before['migrations']['rows'], 'arranque sin migraciones')
    except BaseException:
        shutdown(env, state)
        raise
    print('  Siguiente orden: app-admin (una vez) y app-open')


def health(env):
    path = env.files / 'run/backend.sock'
    done = subprocess.run(['curl', '--silent', '--max-time', '5', '--output', '/dev/null', '--write-out', '%{http_code}', '--unix-socket',
                           str(path), f"http://127.0.0.1:{PORTS['backend']}/up"], env=clean_env(), stdin=subprocess.DEVNULL, capture_output=True, text=True)
    return int(done.stdout or 0)


def running(env):
    state = stage(env, ('acceptance',))
    return state, target(env, state, tuple(env.app.values()))


# Dominio reservado: no puede coincidir con una cuenta real ni recibir correo.
DOMAIN = 'g05c.example.test'
ADMINISTRATOR = f'administrador@{DOMAIN}'
MARKER = '[G05C-'


def app_admin(env):
    running(env)
    print(f'  Cuenta: {ADMINISTRATOR}', flush=True)
    script = ('DB_PASSWORD="$(cat /run/secrets/app_password)"; APP_KEY="$(cat /run/secrets/app_key)"; export DB_PASSWORD APP_KEY; '
              'exec php artisan admin:create --email="$1" --name=Administrador --lastname=G0.5c')
    code = subprocess.run(['docker', '--host', 'unix:///var/run/docker.sock', 'exec', '--interactive', '--tty', env.app['app'],
                           'sh', '-c', script, 'admin', ADMINISTRATOR], env=clean_env({'TERM': 'xterm'})).returncode
    if code:
        raise Stop('administrador no creado')
    need(True, 'administrador exclusivamente local disponible')


async def relay(env):
    """Une cada puerto local con su socket. Termina con Ctrl-C o al cerrar la terminal."""
    async def pipe(reader, writer):
        with contextlib.suppress(OSError):
            while data := await reader.read(1 << 16):
                writer.write(data)
                await writer.drain()
        with contextlib.suppress(OSError, RuntimeError):
            writer.write_eof()

    def handler(path):
        async def handle(reader, writer):
            with contextlib.suppress(OSError):
                back_reader, back_writer = await asyncio.open_unix_connection(path)
                try:
                    await asyncio.gather(pipe(reader, back_writer), pipe(back_reader, writer))
                finally:
                    back_writer.close()
            writer.close()
        return handle

    servers = [await asyncio.start_server(handler(str(env.files / f'run/{name}.sock')), '127.0.0.1', port) for name, port in PORTS.items()]
    print(f"  Abierto. Web: http://127.0.0.1:{PORTS['frontend']}  Administracion: http://127.0.0.1:{PORTS['backend']}/admin\n"
          '  Ctrl-C cierra el acceso; la aplicacion sigue en marcha hasta app-stop.', flush=True)
    await asyncio.gather(*(server.serve_forever() for server in servers))


def app_open(env):
    """Se ejecuta sin el bloqueo de órdenes para que app-stop siga disponible."""
    running(env)
    if health(env) != 200:
        raise Stop('la aplicacion no responde')
    try:
        asyncio.run(relay(env))
    except KeyboardInterrupt:
        print('\n  OK  acceso local cerrado')
    except OSError:
        raise Stop('puerto local ocupado') from None


def app_compare(env):
    """Evidencia agregada: tablas y columnas con filas históricas distintas, sin valores."""
    state = stage(env, ('acceptance',))
    services = tuple(name for name in env.app.values() if inspect('container', name))
    cid = target(env, state, services)
    before, key = third_reference(env), bytes.fromhex(state['key'])
    totals = {row[0]: int(row[1]) for row in sql(cid, ' UNION ALL '.join(f"SELECT '{t}', COUNT(*) FROM `{t}`" for t in before) + ';', DATABASE)}
    print('  Filas nuevas por tabla:')
    for table, item in before.items():
        if totals[table] != item['rows']:
            print(f"    {table}: {totals[table] - item['rows']:+d}")
    need(schema_hashes(cid) == SCHEMA_SHA256, 'definicion y triggers de inmutabilidad conformes')
    changes = historical(cid, key, before)
    if changes:
        raise Stop('filas historicas modificadas: ' + '; '.join(f'{t} ({", ".join(a)})' for t, a in changes.items()))
    need(True, f'filas historicas y esquema iguales a la referencia 3 ({len(before)} tablas)')
    synthetic_only(cid, before)


def synthetic_only(cid, before):
    """Toda fila nueva es sintética: ninguna clave foránea une una fila nueva con una histórica, salvo las pistas."""
    limits = {}
    for table, item in before.items():
        if not item['rows']:
            limits[table] = 0  # Tabla vacía en la referencia: todas sus filas son nuevas.
        elif 'id' in item['columns'] and table not in ('sessions', 'job_batches'):
            limits[table] = number(cid, f"SELECT id FROM `{table}` ORDER BY id LIMIT 1 OFFSET {item['rows'] - 1};")
    links = {}
    for name, table, column, parent in sql(
            cid, "SELECT constraint_name, table_name, column_name, referenced_table_name FROM information_schema.key_column_usage "
                 "WHERE table_schema='galotxas' AND referenced_table_name NOT IN ('venues') AND referenced_column_name='id';"):
        if table not in limits or parent not in limits:
            raise Stop(f'relacion sin comprobar: {table}.{name}')
        fresh = f'c.id > {limits[table]}' if before[table]['rows'] else 'TRUE'
        links[f'{table}.{column}'] = f'(SELECT COUNT(*) FROM `{table}` c WHERE {fresh} AND c.`{column}` <= {limits[parent]})'
    names = list(links)
    values = sql(cid, 'SELECT ' + ', '.join(links[n] for n in names) + ';', DATABASE)[0]
    mixed = [f'{n}={v}' for n, v in zip(names, values, strict=True) if v != '0']
    need(not mixed, f'ninguna fila nueva depende de entidades historicas ({len(names)} relaciones)' + (' -> ' + ', '.join(mixed) if mixed else ''))
    need(number(cid, f"SELECT (SELECT COUNT(*) FROM users WHERE id > {limits['users']} AND email NOT LIKE '%@{DOMAIN}') "
                     f"+ (SELECT COUNT(*) FROM seasons WHERE id > {limits['seasons']} AND name NOT LIKE '{MARKER}%');") == 0,
         'cuentas y temporadas nuevas identificadas como sinteticas')


def run_scenario(env, payload, extra=''):
    """Envía el guion por la entrada estándar. El detalle de un fallo queda en el directorio privado."""
    entry = ('IFS= read -r SCENARIO; DB_PASSWORD="$(cat /run/secrets/app_password)"; APP_KEY="$(cat /run/secrets/app_key)"; '
             'export SCENARIO DB_PASSWORD APP_KEY; exec php')
    source = (HERE / 'acceptance-scenario.php').read_text() + extra
    payload = {'admin': ADMINISTRATOR, 'domain': DOMAIN, 'marker': MARKER, **payload}
    with private(env.files / 'logs/scenario.err') as errors:
        done = subprocess.run(['docker', '--host', 'unix:///var/run/docker.sock', 'exec', '--interactive', env.app['app'], 'sh', '-c', entry],
                              env=clean_env(), input=(json.dumps(payload) + '\n' + source).encode(), stdout=subprocess.PIPE, stderr=errors)
    if done.returncode:
        raise Stop('el guion ha fallado; detalle en app/logs/scenario.err, que no debe compartirse')
    return json.loads(done.stdout)


def scenario(env):
    path = env.files / 'scenario.json'
    if not path.is_file():
        raise Stop('falta preparar el escenario con app-scenario')
    return json.loads(path.read_text())


def app_scenario(env):
    state, cid = running(env)
    if (env.files / 'scenario.json').exists():
        raise Stop('el escenario ya esta preparado')
    if env.real:
        need(not git('status', '--porcelain', '--', 'backend', 'frontend').strip(), 'codigo consolidado en Git')
    need(number(cid, f"SELECT COUNT(*) FROM users WHERE email='{ADMINISTRATOR}' AND role='admin' AND active=1;") == 1, 'administrador local disponible')
    before = third_reference(env)
    need(not historical(cid, bytes.fromhex(state['key']), before), 'historico intacto antes de preparar')
    password = getpass.getpass('Contrasena para las jugadoras sinteticas (minimo 12 caracteres): ')
    if len(password) < 12 or password != getpass.getpass('Repite la contrasena: '):
        raise Stop('contrasena corta o distinta; no se ha creado nada')
    result = run_scenario(env, {'action': 'prepare', 'password': password})
    write_private(env.files / 'scenario.json', json.dumps(result))
    need(True, 'temporada, campeonatos, categorias y siete jugadoras sinteticas creados por los recorridos del panel')
    need(not historical(cid, bytes.fromhex(state['key']), before), 'historico intacto tras preparar')
    synthetic_only(cid, before)
    web, panel = (f'http://127.0.0.1:{PORTS[name]}' for name in ('frontend', 'backend'))
    print(f"  Prefijo: {MARKER}{result['run']}]")
    for label, key in (('Individual', 'singles'), ('Dobles', 'doubles'), ('Para archivar', 'archive'), ('Hermana', 'sister'), ('Vacia', 'empty')):
        print(f"  {label}: {panel}/admin/categories/{result['categories'][key]}  {web}/categories/{result['categories'][key]}")
    print(f"  Jugadoras: jugadora1.r{result['run']}@{DOMAIN} a jugadora7.r{result['run']}@{DOMAIN}")


def app_evidence(env):
    state, _ = running(env)
    baseline_rankings = json.loads((env.state_dir / state['migration'] / 'probe-after-current.json').read_text())['rankings']
    pending = failed = 0
    for kind, label, done in run_scenario(env, {'action': 'evidence', 'scenario': scenario(env), 'rankings': baseline_rankings}):
        failed += kind == 'invariante' and not done
        pending += kind != 'invariante' and not done
        print(('  OK         ' if done else '  FALLO      ' if kind == 'invariante' else '  PENDIENTE  ') + label)
    if failed:
        raise Stop(f'{failed} invariantes incumplidas')
    print(f'  Pasos pendientes: {pending}' if pending else '  Todos los pasos con evidencia estan acreditados')


class Api:
    """Cliente de la API por el socket privado: el destino solo puede ser este proyecto."""

    def __init__(self, env):
        self.path, self.cookies, self.token = str(env.files / 'run/backend.sock'), http.cookies.SimpleCookie(), None

    def call(self, method, path, data=None):
        connection = http.client.HTTPConnection('127.0.0.1', PORTS['backend'], timeout=60)
        connection.sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        connection.sock.connect(self.path)
        headers = {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Galotxas-Auth-Mode': 'session',
                   'Origin': f"http://127.0.0.1:{PORTS['frontend']}", 'Cookie': '; '.join(f'{k}={m.value}' for k, m in self.cookies.items())}
        if self.token:
            headers['X-CSRF-TOKEN'] = self.token
        try:
            connection.request(method, '/api/v1' + path, json.dumps(data) if data is not None else None, headers)
            response = connection.getresponse()
            for name, value in response.getheaders():
                if name.lower() == 'set-cookie':
                    self.cookies.load(value)
            body = response.read()
        finally:
            connection.close()
        with contextlib.suppress(ValueError):
            body = json.loads(body)
            if isinstance(body, dict) and isinstance(body.get('data'), dict) and body['data'].get('csrf_token'):
                self.token = body['data']['csrf_token']
        return response.status, body if isinstance(body, dict) else {}


def app_http(env):
    """D02, D04 y D06: rechazo con historia y borrado de entidades vacías creadas aquí."""
    state, cid = running(env)
    ids, key = scenario(env), bytes.fromhex(state['key'])
    marked = number(cid, f"SELECT COUNT(*) FROM categories c JOIN championships h ON h.id=c.championship_id JOIN seasons s ON s.id=h.season_id WHERE c.id={ids['categories']['singles']} "
                         f"AND h.id={ids['championships']['singles']} AND s.id={ids['season']} AND s.name LIKE '{MARKER}%';")
    need(marked == 1 and ids['season'] > number(cid, f"SELECT id FROM seasons ORDER BY id LIMIT 1 OFFSET {third_reference(env)['seasons']['rows'] - 1};"),
         'destino local y entidades sinteticas acreditados')
    problems, report = reporter()

    def expect(label, status, *call):
        code, body = api.call(*call)
        report(code == status, f'{label}: HTTP {code} (previsto {status})')
        return body

    def stored():
        return {t: i for t, i in reference(cid, key).items() if t != 'sessions'}

    api = Api(env)
    targets = (('D02', f"/admin/categories/{ids['categories']['singles']}"), ('D04', f"/admin/championships/{ids['championships']['singles']}"),
               ('D06', f"/admin/seasons/{ids['season']}"))
    for label, path in targets:
        expect(f'{label} sin sesion', 401, 'DELETE', path)
    password = getpass.getpass(f'Contrasena de {ADMINISTRATOR}: ')
    expect('token CSRF', 200, 'GET', '/auth/csrf')
    code, _ = api.call('POST', '/auth/session/login', {'email': ADMINISTRATOR, 'password': password})
    if code != 200:
        raise Stop(f'inicio de sesion rechazado: HTTP {code}')
    try:
        before = stored()
        for label, path in targets:
            body = expect(f'{label} con historia', 409, 'DELETE', path)
            report(bool(body.get('message')) and body.get('data', '') is None, f'{label}: rechazo de dominio con mensaje')
        expect('D02 inexistente', 404, 'DELETE', '/admin/categories/999999999')
        report(stored() == before, f'rechazos sin efecto ({len(before)} tablas identicas)')

        def create(label, path, data):
            body = expect(label, 201, 'POST', path, data)
            if problems:
                raise Stop('no se continua con los borrados')
            return body

        season = create('temporada vacia creada', '/admin/seasons', {'name': f"{MARKER}{ids['run']}] HTTP", 'status': 'planned', 'is_public': False})
        championship = create('campeonato vacio creado', '/admin/championships', {
            'season_id': season['data']['id'], 'name': f"{MARKER}{ids['run']}] HTTP", 'type': 'singles', 'status': 'pending', 'is_public': False, 'registration_status': 'closed'})
        category = create('categoria vacia creada', '/admin/categories', {
            'championship_id': championship['data']['id'], 'name': f"{MARKER}{ids['run']}] HTTP", 'gender': 'female', 'age_group': 'open', 'status': 'pending', 'is_public': False})
        expect('D02 vacia', 204, 'DELETE', f"/admin/categories/{category['data']['id']}")
        expect('D04 vacio', 204, 'DELETE', f"/admin/championships/{championship['data']['id']}")
        expect('D06 vacia', 204, 'DELETE', f"/admin/seasons/{season['data']['id']}")
        report(stored() == before, 'borrados limitados a las entidades vacias del guion')
    finally:
        api.call('POST', '/auth/session/logout', {})
    if problems:
        raise Stop(f'{len(problems)} comprobaciones no superadas')


def app_stop(env):
    state = stage(env, ('acceptance',))
    wake(env, state)
    shutdown(env, state)


def destroy(env):
    found = owned(env)
    expected = {'container': {env.container, env.runner, *env.app.values()}, 'network': {env.network}, 'volume': {env.volume}}
    for kind, names in found.items():
        for name in names:
            item = inspect(kind, name)
            labels = (item['Config'] if kind == 'container' else item).get('Labels') or {}
            if name not in expected[kind] or labels.get(LABEL) != env.project \
                    or (name != env.runner and labels.get('com.docker.compose.project') != env.project):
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
            for path in env.state_dir.glob('migration-*'):  # En el real se conservan como evidencia.
                shutil.rmtree(path)
        if (env.state_dir / 'baseline').is_dir():
            shutil.rmtree(env.state_dir / 'baseline')
        if env.files.is_dir():  # Logs y media de las pruebas: pueden contener datos.
            shutil.rmtree(env.files)
    need(True, 'secretos y estado locales eliminados')


def confirm(env, command):
    """El proyecto real exige a una persona ante una terminal."""
    if not env.real or command in ('check', 'validate', 'migrate-compare', 'app-compare', 'app-evidence'):
        return
    phrase = f'{command} {env.project}'
    if not sys.stdin.isatty() or not sys.stdout.isatty():
        raise Stop('el proyecto real exige una terminal interactiva')
    if input(f'Escribe "{phrase}" para continuar: ') != phrase:
        raise Stop('confirmacion no recibida')


def main(argv):
    commands = {'prepare': prepare, 'check': check, 'validate': validate, 'grant': grant, 'destroy': destroy,
                'migrate-preflight': migrate_preflight, 'migrate': migrate, 'migrate-compare': migrate_compare,
                'migrate-validate': migrate_validate, 'app-start': app_start, 'app-admin': app_admin, 'app-open': app_open,
                'app-compare': app_compare, 'app-scenario': app_scenario, 'app-http': app_http, 'app-evidence': app_evidence,
                'app-stop': app_stop}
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
        if argv[1] == 'app-open':
            print(f'app-open [{env.project}]', flush=True)
            app_open(env)
            return 0
        with open(env.state_dir / 'lock', 'w') as lock:
            try:
                fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            except BlockingIOError:
                raise Stop('otra orden esta en curso') from None
            before = development()
            print(f'{argv[1]} [{env.project}]', flush=True)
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
