<?php
declare(strict_types=1);

/* ------------------------------------------------------------------
 * SQL snapshots + self-hosted GitHub updater.
 * ------------------------------------------------------------------ */

function sql_literal($v): string {
    if ($v === null) return 'NULL';
    if (is_int($v)) return (string)$v;
    if (is_float($v)) {
        $s = rtrim(rtrim(sprintf('%.10F', $v), '0'), '.');
        return $s === '' || $s === '-' ? '0' : $s;
    }
    return db()->quote((string)$v);
}

function dump_database(): string {
    @set_time_limit(120);
    $driver = db_config()['driver'] ?? 'sqlite';
    $out = "-- TutorSphere database snapshot\n-- Generated: " . date('Y-m-d H:i:s') . "\n-- Driver: $driver\n\n";
    if ($driver === 'mysql') $out .= "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n\n";
    else $out .= "PRAGMA foreign_keys=OFF;\nBEGIN TRANSACTION;\n\n";

    foreach (array_keys(schema_defs()) as $table) {
        $create = '';
        if ($driver === 'mysql') {
            $row = one("SHOW CREATE TABLE $table");
            $create = (string)($row['Create Table'] ?? '');
        } else {
            $create = (string)val("SELECT sql FROM sqlite_master WHERE type='table' AND name=?", [$table]);
        }
        if ($create === '') continue;
        $out .= "DROP TABLE IF EXISTS $table;\n$create;\n";
        $cols = table_columns($table, $driver);
        if (!$cols) continue;
        $colList = implode(', ', array_map(fn($c) => $driver === 'mysql' ? "`$c`" : '"' . $c . '"', $cols));
        $rows = all("SELECT * FROM $table");
        foreach ($rows as $row) {
            $vals = [];
            foreach ($cols as $c) $vals[] = sql_literal($row[$c] ?? null);
            $out .= "INSERT INTO $table ($colList) VALUES (" . implode(', ', $vals) . ");\n";
        }
        $out .= "\n";
    }
    if ($driver === 'mysql') $out .= "SET FOREIGN_KEY_CHECKS=1;\n";
    else $out .= "COMMIT;\n";
    return $out;
}

function backup_dir(): string {
    $d = STORAGE . '/backups';
    if (!is_dir($d)) @mkdir($d, 0775, true);
    return $d;
}

function create_backup(string $label = 'manual'): string {
    $name = 'tutorsphere-' . date('Ymd-His') . '-' . preg_replace('/[^a-z0-9]+/', '-', strtolower($label)) . '.sql';
    $path = backup_dir() . '/' . $name;
    if (@file_put_contents($path, dump_database()) === false) {
        audit('db.backup_failed', ['file' => $name]);
        return '';
    }
    $keep = max(1, (int)setting('backup_keep', '6'));
    $files = glob(backup_dir() . '/*.sql') ?: [];
    usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
    foreach (array_slice($files, $keep) as $old) @unlink($old);
    audit('db.backup', ['file' => $name]);
    return $name;
}

function list_backups(): array {
    $files = glob(backup_dir() . '/*.sql') ?: [];
    usort($files, fn($a, $b) => filemtime($b) <=> filemtime($a));
    return array_map(fn($f) => ['name' => basename($f), 'size' => filesize($f), 'time' => filemtime($f)], $files);
}

function backup_path(string $name): ?string {
    return preg_match('/^[A-Za-z0-9._-]+\.sql$/', $name) ? backup_dir() . '/' . $name : null;
}

function send_download(string $path, string $downloadName, string $mime = 'application/octet-stream'): never {
    if (!is_file($path)) { http_response_code(404); exit('File not found'); }
    header('Content-Type: ' . $mime);
    header('Content-Disposition: attachment; filename="' . str_replace('"', '', $downloadName) . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: no-store');
    readfile($path);
    exit;
}

/* ---------------- GitHub updates ---------------- */

function update_state(): array {
    return [
        'repo' => trim((string)setting('update_repo', '')),
        'branch' => trim((string)setting('update_branch', 'main')) ?: 'main',
        'token' => trim((string)setting('update_token', '')),
        'commit' => trim((string)setting('update_commit', '')),
        'checked' => (string)setting('update_checked', ''),
    ];
}

function github_request(string $url, array $opt = []): array {
    if (!function_exists('curl_init')) return ['data' => null, 'error' => 'PHP cURL is not available.', 'status' => 0];
    $st = update_state();
    $headers = ['Accept: application/vnd.github+json', 'User-Agent: TutorSphere/' . app_version(), 'X-GitHub-Api-Version: 2022-11-28'];
    if ($st['token'] !== '') $headers[] = 'Authorization: Bearer ' . $st['token'];
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => (int)($opt['timeout'] ?? 30),
        CURLOPT_HTTPHEADER => $headers,
    ]);
    if (!empty($opt['save'])) {
        $fh = fopen($opt['save'], 'wb');
        curl_setopt($ch, CURLOPT_FILE, $fh);
    }
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if (!empty($opt['save'])) {
        if (isset($fh) && is_resource($fh)) fclose($fh);
        return ['data' => null, 'error' => $raw === false ? $err : '', 'status' => $status];
    }
    $data = json_decode((string)$raw, true);
    if ($status < 200 || $status >= 300) {
        $msg = $data['message'] ?? ('GitHub returned HTTP ' . $status);
        if ($status === 404) $msg = 'Repository or branch not found. Check the repo name (owner/repo) and branch.';
        if ($status === 401 || $status === 403) $msg .= ' A personal access token may be required.';
        return ['data' => null, 'error' => $msg, 'status' => $status];
    }
    return ['data' => $data, 'error' => '', 'status' => $status];
}

function check_update(): array {
    $st = update_state();
    if ($st['repo'] === '') return ['error' => 'Set the GitHub repository (owner/repo) first.'];
    $r = github_request('https://api.github.com/repos/' . $st['repo'] . '/commits?sha=' . rawurlencode($st['branch']) . '&per_page=1');
    if ($r['error'] !== '') return ['error' => $r['error']];
    $d = is_array($r['data']) ? ($r['data'][0] ?? null) : $r['data'];
    if (!is_array($d)) return ['error' => 'GitHub did not return a commit for this branch.'];
    $sha = (string)($d['sha'] ?? '');
    if ($sha === '') return ['error' => 'GitHub did not return a commit for this branch.'];
    set_setting('update_checked', date('Y-m-d H:i:s'));
    set_setting('update_latest', $sha);
    set_setting('update_latest_at', (string)($d['commit']['committer']['date'] ?? ''));
    set_setting('update_latest_msg', mb_substr((string)($d['commit']['message'] ?? ''), 0, 240));
    return [
        'sha' => $sha,
        'short' => substr($sha, 0, 7),
        'message' => (string)($d['commit']['message'] ?? ''),
        'date' => (string)($d['commit']['committer']['date'] ?? ''),
        'available' => $sha !== $st['commit'],
    ];
}

function update_allowed(string $rel): bool {
    $rel = str_replace('\\', '/', $rel);
    if ($rel === '' || str_contains($rel, '..')) return false;
    if ($rel === 'config/config.php') return true;
    if (str_starts_with($rel, 'config/') || str_starts_with($rel, 'storage/') || str_starts_with($rel, 'assets/uploads/')) return false;
    if (str_starts_with($rel, '.git') || str_starts_with($rel, '.opencode') || str_starts_with($rel, '__MACOSX')) return false;
    if (str_starts_with($rel, 'inc/') || str_starts_with($rel, 'db/')) return true;
    if (str_starts_with($rel, 'assets/')) return (bool)preg_match('/\.(css|js|svg|png|jpg|jpeg|webp|ico|woff2?)$/i', $rel);
    if (!str_contains($rel, '/')) {
        return (bool)preg_match('/\.(php|md|txt)$/i', $rel) || in_array($rel, ['VERSION', '.htaccess'], true);
    }
    return false;
}

function deploy_update(string $sha): array {
    $st = update_state();
    if ($st['repo'] === '') return ['error' => 'Set the GitHub repository first.'];
    if (!preg_match('/^[0-9a-f]{7,40}$/i', $sha)) return ['error' => 'Invalid commit reference.'];
    if (!class_exists('ZipArchive')) return ['error' => 'The PHP zip extension is required for updates.'];
    @set_time_limit(180);
    $dir = STORAGE . '/updates';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $zipFile = $dir . '/update-' . substr($sha, 0, 7) . '.zip';
    $url = 'https://api.github.com/repos/' . $st['repo'] . '/zipball/' . $sha;
    $r = github_request($url, ['save' => $zipFile, 'timeout' => 120]);
    if ($r['error'] !== '' || !is_file($zipFile) || filesize($zipFile) < 100) {
        @unlink($zipFile);
        return ['error' => $r['error'] ?: 'Could not download the update package.'];
    }
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true) { @unlink($zipFile); return ['error' => 'Downloaded update is not a valid ZIP archive.']; }

    $root = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = str_replace('\\', '/', (string)$zip->getNameIndex($i));
        if (str_contains($name, '/')) { $root = substr($name, 0, strpos($name, '/') + 1); break; }
    }
    $copied = 0; $skipped = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = str_replace('\\', '/', (string)$zip->getNameIndex($i));
        if ($root !== '' && str_starts_with($name, $root)) $rel = substr($name, strlen($root));
        else $rel = $name;
        if ($rel === '' || str_ends_with($rel, '/')) continue;
        if (!update_allowed($rel)) { $skipped++; continue; }
        $target = BASE . '/' . $rel;
        $parent = dirname($target);
        if (!is_dir($parent)) @mkdir($parent, 0775, true);
        $data = $zip->getFromIndex($i);
        if ($data === false) continue;
        if (@file_put_contents($target, $data) !== false) $copied++;
    }
    $zip->close();
    @unlink($zipFile);
    if ($copied === 0) return ['error' => 'The update contained no deployable files.'];
    set_setting('update_commit', $sha);
    set_setting('update_checked', date('Y-m-d H:i:s'));
    set_setting('update_latest', $sha);
    audit('system.update', ['commit' => $sha, 'files' => $copied, 'skipped' => $skipped]);
    if (function_exists('opcache_reset')) @opcache_reset();
    return ['ok' => true, 'files' => $copied, 'skipped' => $skipped, 'sha' => $sha];
}
