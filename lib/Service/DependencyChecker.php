<?php
namespace OCA\UrbanDuplicati\Service;

/**
 * Checks the server-side runtime dependencies of the Python scanner.
 * The Nextcloud App Store package cannot install these, so the app has to
 * detect them and tell the admin what is missing.
 */
class DependencyChecker {
    private const DEFAULT_PYTHON = '/usr/bin/python3';

    /**
     * Interpreter used for the scanner. Only settable in config.php / occ (never
     * from the web UI, as it is executed on the server):
     *   occ config:system:set urbanduplicati.python_path --value=/path/to/venv/bin/python
     */
    public static function pythonPath(): string {
        return \OCP\Server::get(\OCP\IConfig::class)
            ->getSystemValueString('urbanduplicati.python_path', self::DEFAULT_PYTHON);
    }

    /** id => [label, import module, required, link] */
    private const PY_MODULES = [
        'pillow'      => ['Pillow',      'PIL',         true,  'https://pypi.org/project/pillow/'],
        'numpy'       => ['NumPy',       'numpy',       true,  'https://pypi.org/project/numpy/'],
        'imagehash'   => ['ImageHash',   'imagehash',   true,  'https://pypi.org/project/ImageHash/'],
        'pillow_heif' => ['pillow-heif', 'pillow_heif', false, 'https://pypi.org/project/pillow-heif/'],
    ];

    public function check(): array {
        $items = [];
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        $canExec = function_exists('exec') && !in_array('exec', $disabled, true);

        $python = self::pythonPath();
        $dbType = \OCP\Server::get(\OCP\IConfig::class)->getSystemValueString('dbtype', 'sqlite');
        $pythonOk = $canExec && is_executable($python);
        $items[] = [
            'id' => 'python3', 'name' => 'Python 3', 'required' => true, 'installed' => $pythonOk,
            'url' => 'https://www.python.org/downloads/',
            'detail' => !$canExec ? 'PHP exec() is disabled' : ($pythonOk ? null : $python . ' not found'),
        ];

        foreach (self::PY_MODULES as $id => [$label, $module, $required, $url]) {
            $installed = false;
            if ($pythonOk) {
                $out = [];
                exec(sprintf('%s -c %s 2>&1', escapeshellarg($python), escapeshellarg('import ' . $module)), $out, $code);
                $installed = ($code === 0);
            }
            $items[] = ['id' => $id, 'name' => $label, 'required' => $required, 'installed' => $installed, 'url' => $url, 'detail' => null];
        }

        // Database driver: depends on the database Nextcloud itself uses
        [$label, $modules, $url] = match ($dbType) {
            'mysql' => ['PyMySQL', ['pymysql'], 'https://pypi.org/project/PyMySQL/'],
            'pgsql' => ['psycopg (PostgreSQL driver)', ['psycopg', 'psycopg2'], 'https://pypi.org/project/psycopg/'],
            default => ['MySQL/MariaDB or PostgreSQL database', [], 'https://github.com/UrbanTechIO/urbanduplicati#requirements'],
        };
        $installed = false;
        foreach ($pythonOk ? $modules : [] as $module) {
            $out = [];
            exec(sprintf('%s -c %s 2>&1', escapeshellarg($python), escapeshellarg('import ' . $module)), $out, $code);
            if ($code === 0) {
                $installed = true;
                break;
            }
        }
        $items[] = ['id' => 'db_driver', 'name' => $label, 'required' => true, 'installed' => $installed, 'url' => $url,
                    'detail' => $modules ? null : $dbType . ' is not supported'];

        $ffmpeg = false;
        if ($canExec) {
            $out = [];
            exec('command -v ffmpeg 2>&1', $out, $code);
            $ffmpeg = ($code === 0);
        }
        $items[] = ['id' => 'ffmpeg', 'name' => 'FFmpeg (video scanning)', 'required' => false, 'installed' => $ffmpeg,
                    'url' => 'https://ffmpeg.org/download.html', 'detail' => null];

        $missingRequired = array_values(array_filter($items, fn($i) => $i['required'] && !$i['installed']));
        $missingOptional = array_values(array_filter($items, fn($i) => !$i['required'] && !$i['installed']));

        return [
            'ok'              => count($missingRequired) === 0,
            'items'           => $items,
            'missing'         => array_column($missingRequired, 'name'),
            'missingOptional' => array_column($missingOptional, 'name'),
            'installCommand'  => 'apt-get update && apt-get install -y python3-pip python3-pil python3-numpy '
                               . ($dbType === 'pgsql' ? 'python3-psycopg2' : 'python3-pymysql')
                               . ' ffmpeg && python3 -m pip install --break-system-packages imagehash pillow-heif',
            'docsUrl'         => 'https://github.com/UrbanTechIO/urbanduplicati#requirements',
        ];
    }
}
