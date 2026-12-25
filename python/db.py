"""
db.py — reads Nextcloud config.php and connects to MySQL/MariaDB or PostgreSQL.
"""
import os
import re

_conn = None
_config = None


def _parse_config():
    """Parse Nextcloud config.php to extract DB credentials."""
    server_root = os.environ.get('SERVER_ROOT', '/var/www/html')
    config_path = os.path.join(server_root, 'config', 'config.php')

    with open(config_path, 'r') as f:
        content = f.read()

    def get_value(key):
        # Match 'key' => 'value' or 'key' => "value"
        m = re.search(r"'%s'\s*=>\s*'([^']*)'" % key, content)
        if m:
            return m.group(1)
        m = re.search(r"'%s'\s*=>\s*\"([^\"]*)\"" % key, content)
        if m:
            return m.group(1)
        return None

    dbtype = get_value('dbtype') or 'mysql'

    return {
        'dbtype':   dbtype,
        'port':     get_value('dbport') or '',
        'host':     get_value('dbhost') or 'localhost',
        'db':       get_value('dbname') or 'nextcloud',
        'user':     get_value('dbuser') or 'nextcloud',
        'passwd':   get_value('dbpassword') or '',
        'prefix':   get_value('dbtableprefix') or 'oc_',
        'datadir':  get_value('datadirectory') or '/var/www/html/data',
        'base_url': get_value('overwrite.cli.url') or 'http://localhost',
    }


def get_config():
    global _config
    if _config is None:
        _config = _parse_config()
    return _config


def get_app_value(app, key, default=''):
    """Fetch a value from oc_appconfig (Nextcloud app settings)."""
    try:
        conn = get_connection()
        with conn.cursor() as cur:
            cur.execute(
                'SELECT configvalue FROM oc_appconfig WHERE appid = %s AND configkey = %s',
                (app, key)
            )
            row = cur.fetchone()
            return row['configvalue'] if row else default
    except Exception:
        return default

def dbtype():
    return get_config()['dbtype']


def _split_host(cfg):
    """
    Return (host, port, unix_socket) from Nextcloud's dbhost, which may be
    'host', 'host:port', 'host:/path/to/socket' or '/path/to/socket'.
    """
    host, port, sock = cfg['host'], cfg['port'], None
    if host.startswith('/'):
        host, sock = 'localhost', host
    elif host.count(':') == 1 or host.startswith('['):
        head, _, tail = host.rpartition(':')
        if tail.isdigit():
            host, port = head, tail
        elif tail.startswith('/'):
            host, sock = head, tail
    return host.strip('[]'), int(port) if str(port).isdigit() else None, sock


# Where MariaDB/MySQL packages put the server socket. PHP finds the socket
# through pdo_mysql.default_socket, which Python cannot read.
_DEFAULT_SOCKETS = (
    '/run/mysqld/mysqld.sock',
    '/var/run/mysqld/mysqld.sock',
    '/var/lib/mysql/mysql.sock',
    '/tmp/mysql.sock',
)


def _connect_mysql(cfg):
    import pymysql
    import pymysql.cursors

    host, port, sock = _split_host(cfg)
    common = dict(
        user=cfg['user'],
        password=cfg['passwd'],
        database=cfg['db'],
        charset='utf8mb4',
        cursorclass=pymysql.cursors.DictCursor,
        autocommit=True,
    )
    if sock:
        return pymysql.connect(unix_socket=sock, **common)

    # PHP treats a bare 'localhost' as "use the Unix socket", PyMySQL treats it
    # as TCP to 127.0.0.1. A server that only has a user@localhost account and
    # runs with skip_name_resolve then refuses the TCP login with error 1130.
    if host == 'localhost' and port is None:
        guessed = next((s for s in _DEFAULT_SOCKETS if os.path.exists(s)), None)
        if guessed:
            try:
                return pymysql.connect(unix_socket=guessed, **common)
            except pymysql.err.OperationalError:
                pass  # the guessed socket did not work: use TCP as before

    return pymysql.connect(host=host, port=port or 3306, **common)


def _connect_pgsql(cfg):
    """Connect with psycopg (v3) if installed, otherwise psycopg2."""
    host, port, sock = _split_host(cfg)
    if sock:
        # libpq wants the socket *directory*, not the socket file
        host = os.path.dirname(sock) if '.s.PGSQL.' in sock else sock
    params = {'host': host, 'user': cfg['user'], 'password': cfg['passwd'], 'dbname': cfg['db']}
    if port:
        params['port'] = port
    try:
        import psycopg
        from psycopg.rows import dict_row
    except ImportError:
        import psycopg2
        import psycopg2.extras
        conn = psycopg2.connect(cursor_factory=psycopg2.extras.RealDictCursor, **params)
        conn.autocommit = True
        return conn
    return psycopg.connect(row_factory=dict_row, autocommit=True, **params)


def get_connection():
    global _conn
    # pymysql exposes .open; psycopg and psycopg2 expose .closed
    if _conn is None or getattr(_conn, 'closed', False) or not getattr(_conn, 'open', True):
        cfg = get_config()
        if cfg['dbtype'] == 'pgsql':
            _conn = _connect_pgsql(cfg)
        elif cfg['dbtype'] == 'mysql':
            _conn = _connect_mysql(cfg)
        else:
            raise RuntimeError('Unsupported database type: %s (MySQL/MariaDB or PostgreSQL required)' % cfg['dbtype'])
    return _conn


def fetchall(sql, params=()):
    conn = get_connection()
    with conn.cursor() as cur:
        cur.execute(sql, params)
        return cur.fetchall()


def fetchone(sql, params=()):
    rows = fetchall(sql, params)
    return rows[0] if rows else None


def execute(sql, params=()):
    conn = get_connection()
    with conn.cursor() as cur:
        cur.execute(sql, params)
        return cur.rowcount


def lastinsertid():
    conn = get_connection()
    with conn.cursor() as cur:
        cur.execute('SELECT LASTVAL() AS id' if dbtype() == 'pgsql' else 'SELECT LAST_INSERT_ID() AS id')
        return cur.fetchone()['id']


def prefix():
    return get_config()['prefix']


def table(name):
    return prefix() + name


def close():
    global _conn
    if _conn:
        _conn.close()
        _conn = None
