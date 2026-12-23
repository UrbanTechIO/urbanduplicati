"""
db.py — reads Nextcloud config.php and provides a MySQL connection.
"""
import os
import re
import pymysql
import pymysql.cursors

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

    return {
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


# Where MariaDB/MySQL packages put the server socket. PHP finds the socket
# through pdo_mysql.default_socket, which Python cannot read.
_DEFAULT_SOCKETS = (
    '/run/mysqld/mysqld.sock',
    '/var/run/mysqld/mysqld.sock',
    '/var/lib/mysql/mysql.sock',
    '/tmp/mysql.sock',
)


def _connect_target(dbhost):
    """
    Translate Nextcloud's 'dbhost' into PyMySQL connect arguments, the same
    way Nextcloud does (ConnectionFactory::splitHostFromPortAndSocket):

      'db'                        -> TCP db:3306
      'db:3307'                   -> TCP db:3307
      'localhost:/path/to.sock'   -> Unix socket /path/to.sock
      'localhost'                 -> the server's default Unix socket

    PHP treats a bare 'localhost' as "use the Unix socket", PyMySQL treats it
    as TCP to 127.0.0.1. A server that only has a user@localhost account and
    runs with skip_name_resolve then refuses the TCP login with error 1130.

    Returns (kwargs, guessed). guessed is True when the socket path comes
    from _DEFAULT_SOCKETS and not from config.php.
    """
    host, port, socket = dbhost, 3306, None
    m = re.match(r'^(.*):([^\]:]+)$', dbhost)
    if m:
        host = m.group(1) or 'localhost'
        if m.group(2).isdigit():
            port = int(m.group(2))
        else:
            socket = m.group(2)
        return _target_kwargs(host, port, socket), False

    if host == 'localhost':
        socket = next((s for s in _DEFAULT_SOCKETS if os.path.exists(s)), None)
    return _target_kwargs(host, port, socket), socket is not None


def _target_kwargs(host, port, socket):
    if socket:
        return {'unix_socket': socket}
    return {'host': host, 'port': port}


def get_connection():
    global _conn
    if _conn is None or not _conn.open:
        cfg = get_config()
        common = dict(
            user=cfg['user'],
            password=cfg['passwd'],
            database=cfg['db'],
            charset='utf8mb4',
            cursorclass=pymysql.cursors.DictCursor,
            autocommit=True,
        )
        target, guessed = _connect_target(cfg['host'])
        try:
            _conn = pymysql.connect(**target, **common)
        except pymysql.err.OperationalError:
            if not guessed:
                raise
            # The guessed socket did not work: connect over TCP as before.
            _conn = pymysql.connect(host='localhost', port=3306, **common)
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
        cur.execute('SELECT LAST_INSERT_ID() as id')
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
