<?php
namespace OCA\UrbanDuplicati\Controller;

use OCA\UrbanDuplicati\Db\Db;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\IRootFolder;
use OCP\IRequest;
use OCP\IUserSession;

class TaskController extends Controller {
    // The SIGTERM constant comes from the pcntl extension, which PHP-FPM and mod_php do not load.
    private const SIGTERM = 15;
    private Db $db;
    private IUserSession $userSession;
    private IRootFolder $rootFolder;

    public function __construct(
        string $appName, IRequest $request,
        Db $db, IUserSession $userSession, IRootFolder $rootFolder
    ) {
        parent::__construct($appName, $request);
        $this->db = $db;
        $this->userSession = $userSession;
        $this->rootFolder = $rootFolder;
    }

    private function uid(): string {
        return $this->userSession->getUser()->getUID();
    }

    private function getProtectionRules(): array {
        $rules = $this->db->fetchAll(
            'SELECT path, is_recursive FROM oc_ud_protection WHERE user_id = ? OR scope = ?',
            [$this->uid(), 'admin']
        );
        // Get external mount points to resolve paths
        try {
            $mounts = $this->db->fetchAll('SELECT mount_point FROM oc_external_mounts');
            $mountPoints = array_map(fn($m) => rtrim($m['mount_point'], '/'), $mounts);
        } catch (\Exception $e) {
            $mountPoints = [];
        }
        foreach ($rules as &$rule) {
            $rule['resolved_paths'] = $this->resolveProtectionPath($rule['path'], $mountPoints);
        }
        return $rules;
    }

    private function resolveProtectionPath(string $path, array $mountPoints): array {
        $path = '/' . ltrim($path, '/');
        $candidates = [$path, ltrim($path, '/')];
        foreach ($mountPoints as $mount) {
            $mount = '/' . ltrim($mount, '/');
            if (strpos($path, $mount . '/') === 0) {
                $stripped = substr($path, strlen($mount) + 1);
                $candidates[] = $stripped;
                $candidates[] = ltrim($stripped, '/');
            }
        }
        foreach ($candidates as $c) {
            if (strpos($c, 'files/') === 0) {
                $candidates[] = substr($c, 6);
            }
        }
        return array_unique(array_filter($candidates));
    }

    private function isProtected(array $file, array $rules): bool {
        $fp = $file['filepath'] ?? '';
        foreach ($rules as $rule) {
            $recursive = (bool)$rule['is_recursive'];
            $paths = $rule['resolved_paths'] ?? [$rule['path']];
            foreach ($paths as $rp) {
                $rp = rtrim($rp, '/');
                if ($recursive) {
                    if ($fp === $rp || strpos($fp, $rp . '/') === 0) return true;
                } else {
                    if ($fp === $rp) return true;
                }
            }
        }
        return false;
    }

    /**
     * True while the scanner process of a task really exists. Checks the command
     * line so that a recycled PID (e.g. after a server restart) is not mistaken
     * for the scanner.
     */
    private function scannerAlive(int $pid): bool {
        if ($pid <= 0) return false;
        if (!is_dir('/proc')) {
            return function_exists('posix_kill') && @posix_kill($pid, 0);
        }
        $cmdline = @file_get_contents('/proc/' . $pid . '/cmdline');
        return $cmdline !== false && strpos($cmdline, 'main.py') !== false;
    }

    /**
     * A scan that was killed (server restart, OOM) never updates its own row and
     * would show as running forever. Mark such a task as failed.
     */
    private function reapInterrupted(array $row): array {
        $pid = (int)($row['py_pid'] ?? 0);
        if ($pid > 0 && (int)($row['finished_time'] ?? 0) === 0 && !$this->scannerAlive($pid)) {
            $msg = 'Scan interrupted (server restart or process killed). Start it again: files already hashed are cached.';
            $now = time();
            $this->db->execute(
                'UPDATE oc_ud_tasks SET py_pid = 0, finished_time = ?, errors = ? WHERE id = ? AND py_pid = ? AND (finished_time IS NULL OR finished_time = 0)',
                [$now, $msg, $row['id'], $pid]
            );
            $row['py_pid'] = 0;
            $row['finished_time'] = $now;
            $row['errors'] = $msg;
        }
        return $row;
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function index(): JSONResponse {
        $rows = $this->db->fetchAll(
            'SELECT * FROM oc_ud_tasks WHERE user_id = ? ORDER BY created_time DESC',
            [$this->uid()]
        );
        $rows = array_map([$this, 'reapInterrupted'], $rows);
        return new JSONResponse(['tasks' => $rows]);
    }

    /**
     * @NoAdminRequired
     */
    public function run(): JSONResponse {
        $deps = \OCP\Server::get(\OCA\UrbanDuplicati\Service\DependencyChecker::class)->check();
        if (!$deps['ok']) {
            return new JSONResponse([
                'success' => false,
                'error'   => 'Missing required server components: ' . implode(', ', $deps['missing']),
                'missing' => $deps['missing'],
            ], 412);
        }
        $uid      = $this->uid();
        $data     = $this->request->getParams();
        $dirs     = json_decode($data['targetDirectoryIds'] ?? '[]', true) ?: [];
        $settings = json_decode($data['collectorSettings'] ?? '{}', true) ?: [];
        $name     = $data['name'] ?? ('Scan ' . date('Y-m-d H:i'));
        $now      = time();

        $filesTotal = 0;
        $filesTotalSize = 0;
        try {
            $userFolder = $this->rootFolder->getUserFolder($uid);
            $mtype = (int)($settings['target_mtype'] ?? 2);
            $mimes = $mtype === 0 ? ['image'] : ($mtype === 1 ? ['video'] : ['image', 'video']);
            foreach ($dirs as $dirId) {
                $nodes = $userFolder->getById((int)$dirId);
                foreach ($nodes as $node) {
                    if ($node instanceof \OCP\Files\Folder) {
                        $filesTotal += $this->countFiles($node, $mimes);
                        $filesTotalSize += $node->getSize();
                    }
                }
            }
        } catch (\Exception $e) {}

        $this->db->execute(
            'INSERT INTO oc_ud_tasks
             (user_id, name, created_time, target_directory_ids, collector_settings,
              files_scanned, files_total, files_total_size, py_pid, errors)
             VALUES (?, ?, ?, ?, ?, 0, ?, ?, 0, ?)',
            [$uid, $name, $now, json_encode(array_map('intval', $dirs)),
             json_encode($settings), $filesTotal, $filesTotalSize, '']
        );
        $taskId = $this->db->lastInsertId('oc_ud_tasks');

        $appDir     = dirname(dirname(__DIR__));
        $serverRoot = \OC::$SERVERROOT;
        $config     = \OCP\Server::get(\OCP\IConfig::class);
        $dataDir    = $config->getSystemValue('datadirectory', '/var/www/html/data');
        $instanceId = $config->getSystemValue('instanceid', '');
        $logDir     = $dataDir . '/appdata_' . $instanceId . '/urbanduplicati/logs';
        @mkdir($logDir, 0750, true);
        $logFile = $logDir . '/' . date('d-m-Y_H-i-s') . '_task' . $taskId . '.log';

        $cmd = sprintf(
            'SERVER_ROOT=%s UD_LOGLEVEL=INFO nohup %s %s/python/main.py -t %d > %s 2>&1 &',
            escapeshellarg($serverRoot),
            escapeshellarg(\OCA\UrbanDuplicati\Service\DependencyChecker::pythonPath()),
            escapeshellarg($appDir),
            $taskId,
            escapeshellarg($logFile)
        );
        exec($cmd);

        return new JSONResponse(['success' => true, 'task_id' => $taskId]);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function show(int $id): JSONResponse {
        $row = $this->db->fetchOne(
            'SELECT * FROM oc_ud_tasks WHERE id = ? AND user_id = ?',
            [$id, $this->uid()]
        );
        if (!$row) return new JSONResponse(['error' => 'Not found'], 404);
        return new JSONResponse($this->reapInterrupted($row));
    }

    /**
     * @NoAdminRequired
     */
    public function destroy(int $id): JSONResponse {
        $row = $this->db->fetchOne(
            'SELECT id, py_pid FROM oc_ud_tasks WHERE id = ? AND user_id = ?',
            [$id, $this->uid()]
        );
        if (!$row) return new JSONResponse(['error' => 'Not found'], 404);
        $pid = (int)$row['py_pid'];
        if ($pid > 0) posix_kill($pid, self::SIGTERM);
        $this->db->execute('DELETE FROM oc_ud_group_files WHERE task_id = ?', [$id]);
        $this->db->execute('DELETE FROM oc_ud_groups WHERE task_id = ?', [$id]);
        $this->db->execute('DELETE FROM oc_ud_tasks WHERE id = ?', [$id]);
        return new JSONResponse(['success' => true]);
    }

    /**
     * @NoAdminRequired
     */
    public function terminate(int $id): JSONResponse {
        $row = $this->db->fetchOne(
            'SELECT py_pid FROM oc_ud_tasks WHERE id = ? AND user_id = ?',
            [$id, $this->uid()]
        );
        if (!$row) return new JSONResponse(['error' => 'Not found'], 404);
        $pid = (int)$row['py_pid'];
        if ($pid > 0) posix_kill($pid, self::SIGTERM);
        $this->db->execute(
            'UPDATE oc_ud_tasks SET py_pid = 0, finished_time = ?, errors = ? WHERE id = ?',
            [time(), 'stopped by user', $id]
        );
        return new JSONResponse(['success' => true]);
    }

    /**
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function groups(int $id): JSONResponse {
        $row = $this->db->fetchOne(
            'SELECT id FROM oc_ud_tasks WHERE id = ? AND user_id = ?',
            [$id, $this->uid()]
        );
        if (!$row) return new JSONResponse(['error' => 'Not found'], 404);

        $page   = max(0, (int)$this->request->getParam('page', 0));
        $limit  = max(1, min(100, (int)$this->request->getParam('limit', 20)));
        $offset = $page * $limit;
        $filter = $this->request->getParam('filter', '');

        $groups = $this->db->fetchAll(
            "SELECT group_id, hash FROM oc_ud_groups WHERE task_id = ? ORDER BY group_id LIMIT {$limit} OFFSET {$offset}",
            [$id]
        );

        $rules = $this->getProtectionRules();

        foreach ($groups as &$group) {
            $files = $this->db->fetchAll(
                'SELECT id, fileid, filename, filepath, filesize FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?',
                [$id, $group['group_id']]
            );
            // Annotate each file with protection status and filter match
            foreach ($files as &$file) {
                $file['protected'] = $this->isProtected($file, $rules);
                $file['filter_match'] = !empty($filter) ? (stripos($file['filename'], $filter) !== false || fnmatch($filter, $file['filename'])) : false;
            }
            $group['files'] = $files;

            // Count protected files in this group
            $protectedCount = count(array_filter($files, fn($f) => $f['protected']));
            $group['all_protected'] = $protectedCount === count($files);
            $group['has_protected_duplicates'] = $protectedCount >= 2;
            $group['has_filter_match'] = !empty($filter) && count(array_filter($files, fn($f) => $f['filter_match'])) > 0;
        }

        // If filter active, remove groups with no matching files
        if (!empty($filter)) {
            $groups = array_values(array_filter($groups, fn($g) => $g['has_filter_match']));
        }

        $totals = $this->db->fetchOne(
            'SELECT COUNT(DISTINCT g.group_id) as groupstotal,
                    COUNT(f.id) as filestotal,
                    COALESCE(SUM(f.filesize), 0) as filessize
             FROM oc_ud_groups g
             LEFT JOIN oc_ud_group_files f ON f.group_id = g.group_id AND f.task_id = g.task_id
             WHERE g.task_id = ?',
            [$id]
        );

        return new JSONResponse(['groups' => $groups, 'totals' => $totals]);
    }

    /**
     * Returns ALL group IDs for a task (for select-all-across-pages)
     * @NoAdminRequired
     * @NoCSRFRequired
     */
    public function allGroupIds(int $id): JSONResponse {
        $row = $this->db->fetchOne(
            'SELECT id FROM oc_ud_tasks WHERE id = ? AND user_id = ?',
            [$id, $this->uid()]
        );
        if (!$row) return new JSONResponse(['error' => 'Not found'], 404);

        $filter = $this->request->getParam('filter', '');

        if (!empty($filter)) {
            // Return only groups that have at least one file matching the filter
            $allGroups = $this->db->fetchAll(
                'SELECT DISTINCT g.group_id FROM oc_ud_groups g
                 JOIN oc_ud_group_files f ON f.group_id = g.group_id AND f.task_id = g.task_id
                 WHERE g.task_id = ? ORDER BY g.group_id',
                [$id]
            );
            $rules = $this->getProtectionRules();
            $matchingGroups = [];
            foreach ($allGroups as $group) {
                $files = $this->db->fetchAll(
                    'SELECT filename FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?',
                    [$id, $group['group_id']]
                );
                foreach ($files as $file) {
                    if (stripos($file['filename'], $filter) !== false || fnmatch($filter, $file['filename'])) {
                        $matchingGroups[] = $group['group_id'];
                        break;
                    }
                }
            }
            return new JSONResponse(['group_ids' => $matchingGroups]);
        }

        $rows = $this->db->fetchAll(
            'SELECT DISTINCT group_id FROM oc_ud_groups WHERE task_id = ? ORDER BY group_id',
            [$id]
        );
        return new JSONResponse(['group_ids' => array_column($rows, 'group_id')]);
    }

    /**
     * Delete a single file.
     * Pass ?force_delete=1 to bypass protection check (used by conflict resolution).
     *
     * @NoAdminRequired
     */
    public function deleteFile(int $id, int $groupId, int $fileId): JSONResponse {
        $file = $this->db->fetchOne(
            'SELECT f.fileid, f.filepath, f.filename, f.filesize
             FROM oc_ud_group_files f
             JOIN oc_ud_tasks t ON t.id = f.task_id
             WHERE f.id = ? AND f.task_id = ? AND f.group_id = ? AND t.user_id = ?',
            [$fileId, $id, $groupId, $this->uid()]
        );
        if (!$file) return new JSONResponse(['error' => 'Not found'], 404);

        $forceDelete = filter_var($this->request->getParam('force_delete', false), FILTER_VALIDATE_BOOLEAN);
        $rules = $this->getProtectionRules();
        if (!$forceDelete && $this->isProtected($file, $rules)) {
            return new JSONResponse(['error' => 'File is protected'], 403);
        }

        try {
            // Initialize the legacy static Filesystem so files_trashbin can move the
            // file to trash (Trashbin::move2trash relies on Filesystem::getView / getRoot).
            \OC_Util::setupFS($this->uid());
            $userFolder = $this->rootFolder->getUserFolder($this->uid());
            $nodes = $userFolder->getById((int)$file['fileid']);
            if (!empty($nodes)) $nodes[0]->delete();
        } catch (\OCP\Exceptions\AbortedEventException $e) {
            if (str_contains($e->getMessage(), 'live photo')) {
                return new JSONResponse([
                    'error'   => 'live_photo',
                    'message' => 'This file is the video part of a Live Photo and cannot be deleted independently.',
                ], 409);
            }
            return new JSONResponse(['error' => $e->getMessage()], 500);
        } catch (\Exception $e) {
            return new JSONResponse(['error' => $e->getMessage()], 500);
        }

        $this->db->execute('DELETE FROM oc_ud_group_files WHERE id = ?', [$fileId]);
        $this->db->execute(
            'INSERT INTO oc_ud_audit (task_id, group_id, file_path, file_size, action, user_id, reason, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $groupId, $file['filepath'].'/'.$file['filename'], $file['filesize'], 'deleted', $this->uid(), 'manual', time()]
        );

        // Clean up group if ≤1 file remains
        $remaining = $this->db->fetchOne(
            'SELECT COUNT(*) as cnt FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?',
            [$id, $groupId]
        );
        if ((int)$remaining['cnt'] <= 1) {
            $this->db->execute('DELETE FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?', [$id, $groupId]);
            $this->db->execute('DELETE FROM oc_ud_groups WHERE task_id = ? AND group_id = ?', [$id, $groupId]);
        }

        return new JSONResponse(['success' => true]);
    }

    /**
     * Bulk delete with new rules:
     *
     * Rule 1 — All-unprotected group:
     *   Keep the LARGEST file (by filesize), delete all others.
     *
     * Rule 2 — Mixed group (has protected + unprotected):
     *   Delete ALL unprotected files. Keep ALL protected files.
     *
     * Rule 3 — "Delete all but one protected copy" opt-in (deleteProtectedFor):
     *   Keep the single LARGEST protected file, delete ALL others
     *   (all unprotected + all smaller protected files).
     *
     * Rule 4 — Conflict detection (only when Rule 3 applies):
     *   If largest unprotected > largest protected → skip that group,
     *   include it in the returned 'conflicts' array for frontend resolution.
     *
     * @NoAdminRequired
     */
    public function bulkDelete(int $id): JSONResponse {
        try {
        // No execution time limit — large video files can take a long time to delete
        set_time_limit(0);

        // Optionally bypass the trash bin (needed for large video files on network storage
        // to avoid 100+ second trash-copy timeouts). Off by default so files go to trash.
        $bypassTrash = filter_var($this->request->getParam('bypass_trash', false), FILTER_VALIDATE_BOOLEAN);
        if ($bypassTrash && class_exists('\OCA\Files_Trashbin\Events\MoveToTrashEvent')) {
            try {
                $dispatcher = \OC::$server->get(\OCP\EventDispatcher\IEventDispatcher::class);
                $dispatcher->addListener(
                    \OCA\Files_Trashbin\Events\MoveToTrashEvent::class,
                    static function (\OCA\Files_Trashbin\Events\MoveToTrashEvent $event): void {
                        $event->disableTrashBin();
                    }
                );
            } catch (\Exception $e) { /* non-fatal: trash may still be used */ }
        }

        $raw = $this->request->getParam('group_ids', '[]'); $groupIds = is_array($raw) ? $raw : (json_decode($raw, true) ?? []);
        $rawProt = $this->request->getParam('delete_protected_for', '[]'); $deleteProtectedFor = is_array($rawProt) ? $rawProt : (json_decode($rawProt, true) ?? []);
        $deleteUnprotectedKeepOne = (bool)$this->request->getParam('delete_unprotected_keep_one', false);
        $keepFromFolder = (string)$this->request->getParam('keep_from_folder', '');
        $filterPattern = (string)$this->request->getParam('filter_pattern', '');

        if (empty($groupIds)) return new JSONResponse(['error' => 'No groups'], 400);

        $task = $this->db->fetchOne(
            'SELECT id FROM oc_ud_tasks WHERE id = ? AND user_id = ?',
            [$id, $this->uid()]
        );
        if (!$task) return new JSONResponse(['error' => 'Not found'], 404);

        // Initialize the legacy static Filesystem so files_trashbin can move files
        // to trash (Trashbin::move2trash relies on Filesystem::getView / getRoot).
        // Must be called once before any ->delete() in this request context.
        \OC_Util::setupFS($this->uid());

        $rules = $this->getProtectionRules();
        $deleted       = 0;
        $skipped       = 0;
        $livePhotoSkip = 0;
        $conflicts     = [];

        foreach ($groupIds as $gid) {
            $files = $this->db->fetchAll(
                'SELECT id, fileid, filepath, filename, filesize FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?',
                [$id, $gid]
            );

            $protected   = array_values(array_filter($files, fn($f) =>  $this->isProtected($f, $rules)));
            $unprotected = array_values(array_filter($files, fn($f) => !$this->isProtected($f, $rules)));

            $hasFilter     = !empty($filterPattern);
            $hasKeepFolder = $deleteUnprotectedKeepOne && !empty($keepFromFolder);
            $groupOptedIn  = in_array((string)$gid, array_map('strval', $deleteProtectedFor));

            $matchesFilter = function($f) use ($filterPattern) {
                return stripos($f['filename'], $filterPattern) !== false
                    || fnmatch($filterPattern, $f['filename']);
            };

            $resolvedKeep = [];
            if ($hasKeepFolder) {
                $mounts = [];
                try { $mounts = $this->db->fetchAll('SELECT mount_point FROM oc_external_mounts'); } catch (\Exception $e) {}
                $mountPoints  = array_map(fn($m) => rtrim($m['mount_point'], '/'), $mounts);
                $resolvedKeep = $this->resolveProtectionPath($keepFromFolder, $mountPoints);
            }
            $inKeepFolder = function($f) use ($resolvedKeep) {
                $fp = $f['filepath'] ?? '';
                foreach ($resolvedKeep as $rp) {
                    $rp = rtrim($rp, '/');
                    if ($fp === $rp || strpos($fp, $rp . '/') === 0) return true;
                }
                return false;
            };

            $toDelete = [];

            if ($hasFilter) {
                // ── FILTER MODE (unchanged) ────────────────────────────────
                foreach ($unprotected as $f) {
                    if ($matchesFilter($f)) $toDelete[] = $f;
                }
                if ($groupOptedIn && count($protected) >= 1) {
                    if ($hasKeepFolder) {
                        $filterMatched    = array_values(array_filter($protected, $matchesFilter));
                        $filterNotMatched = array_values(array_filter($protected, fn($f) => !$matchesFilter($f)));
                        foreach ($filterMatched as $f) $toDelete[] = $f;
                        $remainInKeep    = array_values(array_filter($filterNotMatched, $inKeepFolder));
                        $remainNotInKeep = array_values(array_filter($filterNotMatched, fn($f) => !$inKeepFolder($f)));
                        if (count($remainInKeep) > 0) {
                            foreach (array_slice($remainInKeep, 1) as $f) $toDelete[] = $f;
                            foreach ($remainNotInKeep as $f) $toDelete[] = $f;
                        } else {
                            foreach (array_slice($filterNotMatched, 1) as $f) $toDelete[] = $f;
                        }
                    } else {
                        foreach ($protected as $f) {
                            if ($matchesFilter($f)) $toDelete[] = $f;
                        }
                    }
                }

            } elseif ($hasKeepFolder) {
                // ── KEEP-FROM-FOLDER MODE (unchanged) ─────────────────────
                $unprotInKeep    = array_values(array_filter($unprotected, $inKeepFolder));
                $unprotNotInKeep = array_values(array_filter($unprotected, fn($f) => !$inKeepFolder($f)));
                foreach ($unprotNotInKeep as $f) $toDelete[] = $f;
                foreach (array_slice($unprotInKeep, 1) as $f) $toDelete[] = $f;

                if ($groupOptedIn && count($protected) >= 1) {
                    $protInKeep    = array_values(array_filter($protected, $inKeepFolder));
                    $protNotInKeep = array_values(array_filter($protected, fn($f) => !$inKeepFolder($f)));
                    foreach ($protNotInKeep as $f) $toDelete[] = $f;
                    foreach (array_slice($protInKeep, 1) as $f) $toDelete[] = $f;
                }

            } else {
                // ── NORMAL MODE (new rules) ────────────────────────────────

                if ($groupOptedIn && !empty($protected)) {
                    // Rule 3: Keep single LARGEST protected, delete all others.
                    // First apply Rule 4 conflict detection.
                    $sortedProt = $protected;
                    usort($sortedProt, fn($a, $b) => (int)$b['filesize'] - (int)$a['filesize']);
                    $largestProt = $sortedProt[0];

                    if (!empty($unprotected)) {
                        $sortedUnprot = $unprotected;
                        usort($sortedUnprot, fn($a, $b) => (int)$b['filesize'] - (int)$a['filesize']);
                        $largestUnprot = $sortedUnprot[0];

                        if ((int)$largestUnprot['filesize'] > (int)$largestProt['filesize']) {
                            // Rule 4: CONFLICT — skip this group, report to frontend
                            $conflicts[] = [
                                'group_id' => (int)$gid,
                                'task_id'  => $id,
                                'files'    => array_map(fn($f) => [
                                    'id'        => (int)$f['id'],
                                    'fileid'    => (int)$f['fileid'],
                                    'filename'  => $f['filename'],
                                    'filepath'  => $f['filepath'],
                                    'filesize'  => (int)$f['filesize'],
                                    'protected' => $this->isProtected($f, $rules),
                                ], $files),
                            ];
                            continue; // skip to next group
                        }
                    }

                    // No conflict: keep largestProt, delete everything else
                    foreach ($files as $f) {
                        if ((int)$f['id'] !== (int)$largestProt['id']) {
                            $toDelete[] = $f;
                        }
                    }

                } elseif (empty($protected)) {
                    // Rule 1: All-unprotected group → keep LARGEST, delete rest
                    $sortedUnprot = $unprotected;
                    usort($sortedUnprot, fn($a, $b) => (int)$b['filesize'] - (int)$a['filesize']);
                    $toDelete = array_slice($sortedUnprot, 1);

                } else {
                    // Rule 2: Mixed group → delete ALL unprotected, keep ALL protected
                    $toDelete = $unprotected;
                }
            }

            // FINAL SAFETY GATE: never delete protected files unless user opted in
            $toDelete = array_values(array_filter($toDelete, function($f) use ($rules, $groupOptedIn) {
                if (!$this->isProtected($f, $rules)) return true;
                return $groupOptedIn;
            }));

            foreach ($toDelete as $file) {
                try {
                    $userFolder = $this->rootFolder->getUserFolder($this->uid());
                    $nodes = $userFolder->getById((int)$file['fileid']);
                    if (!empty($nodes)) $nodes[0]->delete();
                    $this->db->execute('DELETE FROM oc_ud_group_files WHERE id = ?', [$file['id']]);
                    $this->db->execute(
                        'INSERT INTO oc_ud_audit (task_id, group_id, file_path, file_size, action, user_id, reason, created_at)
                         VALUES (?,?,?,?,?,?,?,?)',
                        [$id, $gid, $file['filepath'].'/'.$file['filename'], $file['filesize'], 'deleted', $this->uid(), 'bulk', time()]
                    );
                    $deleted++;
                } catch (\OCP\Exceptions\AbortedEventException $e) {
                    if (str_contains($e->getMessage(), 'live photo')) {
                        // Live Photo video components cannot be deleted independently —
                        // skip silently and report the count to the frontend.
                        $livePhotoSkip++;
                    } else {
                        $skipped++;
                        \OC::$server->getLogger()->error(
                            '[urbanduplicati] bulkDelete aborted for file ' . $file['fileid'] .
                            ' (' . $file['filepath'] . '/' . $file['filename'] . '): ' . $e->getMessage(),
                            ['app' => 'urbanduplicati']
                        );
                    }
                } catch (\Exception $e) {
                    $skipped++;
                    \OC::$server->getLogger()->error(
                        '[urbanduplicati] bulkDelete failed for file ' . $file['fileid'] .
                        ' (' . $file['filepath'] . '/' . $file['filename'] . '): ' . $e->getMessage(),
                        ['app' => 'urbanduplicati']
                    );
                }
            }

            // Clean up group if ≤1 file remains
            $remaining = $this->db->fetchOne(
                'SELECT COUNT(*) as cnt FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?',
                [$id, $gid]
            );
            if ((int)$remaining['cnt'] <= 1) {
                $this->db->execute('DELETE FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?', [$id, $gid]);
                $this->db->execute('DELETE FROM oc_ud_groups WHERE task_id = ? AND group_id = ?', [$id, $gid]);
            }
        }

        return new JSONResponse(['success' => true, 'deleted' => $deleted, 'skipped' => $skipped, 'live_photo_skipped' => $livePhotoSkip, 'conflicts' => $conflicts]);
        } catch (\Exception $e) {
            return new JSONResponse(['error' => $e->getMessage()], 500);
        }
    }

    /**
     * @NoAdminRequired
     */
    public function bulkRemove(int $id): JSONResponse {
        $raw = $this->request->getParam('group_ids', '[]'); $groupIds = is_array($raw) ? $raw : (json_decode($raw, true) ?? []);
        if (empty($groupIds)) return new JSONResponse(['error' => 'No groups'], 400);
        foreach ($groupIds as $gid) {
            $this->db->execute('DELETE FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?', [$id, $gid]);
            $this->db->execute('DELETE FROM oc_ud_groups WHERE task_id = ? AND group_id = ?', [$id, $gid]);
        }
        return new JSONResponse(['success' => true]);
    }

    /**
     * @NoAdminRequired
     */
    public function dryRun(int $id): JSONResponse {
        $raw = $this->request->getParam('group_ids', '[]'); $groupIds = is_array($raw) ? $raw : (json_decode($raw, true) ?? []);
        $rawProt = $this->request->getParam('delete_protected_for', '[]'); $deleteProtectedFor = is_array($rawProt) ? $rawProt : (json_decode($rawProt, true) ?? []);

        $task = $this->db->fetchOne(
            'SELECT id FROM oc_ud_tasks WHERE id = ? AND user_id = ?',
            [$id, $this->uid()]
        );
        if (!$task) return new JSONResponse(['error' => 'Not found'], 404);

        $rules = $this->getProtectionRules();
        $preview = [];

        foreach ($groupIds as $gid) {
            $files = $this->db->fetchAll(
                'SELECT id, fileid, filepath, filename, filesize FROM oc_ud_group_files WHERE task_id = ? AND group_id = ?',
                [$id, $gid]
            );

            $protected   = array_values(array_filter($files, fn($f) => $this->isProtected($f, $rules)));
            $unprotected = array_values(array_filter($files, fn($f) => !$this->isProtected($f, $rules)));

            $toDelete = $unprotected;
            if (in_array((string)$gid, array_map('strval', $deleteProtectedFor)) && count($protected) >= 2) {
                $toDelete = array_merge($toDelete, array_slice($protected, 1));
            }

            $del  = array_map(fn($f) => ['fileid' => $f['fileid'], 'path' => $f['filepath'].'/'.$f['filename'], 'size' => (int)$f['filesize']], $toDelete);
            $skip = array_map(fn($f) => ['fileid' => $f['fileid'], 'path' => $f['filepath'].'/'.$f['filename'], 'size' => (int)$f['filesize'], 'reason' => 'protected'], array_diff_key($protected, array_flip(range(0, count($toDelete)-1))));

            $preview[] = [
                'group_id'               => $gid,
                'delete'                 => $del,
                'skip_protected'         => $skip,
                'has_protected_dupes'    => count($protected) >= 2,
            ];
        }

        return new JSONResponse(['preview' => $preview]);
    }

    private function countFiles(\OCP\Files\Folder $folder, array $mimes): int {
        $count = 0;
        foreach ($folder->getDirectoryListing() as $node) {
            if ($node instanceof \OCP\Files\File) {
                if (in_array($node->getMimePart(), $mimes)) $count++;
            } elseif ($node instanceof \OCP\Files\Folder) {
                $count += $this->countFiles($node, $mimes);
            }
        }
        return $count;
    }
}
