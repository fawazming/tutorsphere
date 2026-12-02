<?php
declare(strict_types=1);
if (role() !== 'admin') { http_response_code(403); exit('Admin only'); }
require __DIR__ . '/inc/backup.php';
$a = get('a', 'view');
$cfg = db_config();
$b = '';

function write_db_config(array $c): void {
    file_put_contents(BASE . '/config/db.local.php', "<?php\nreturn " . var_export($c, true) . ";\n");
    @chmod(BASE . '/config/db.local.php', 0600);
}

/* ---------------- backups ---------------- */
if ($a === 'dump') {
    $name = create_backup('download');
    if ($name === '') { flash('The server could not write to storage/backups. Check folder permissions.', 'bad'); redirect('migrate'); }
    send_download(backup_dir() . '/' . $name, $name, 'application/sql');
}
if ($a === 'snapshot') {
    $name = create_backup('manual');
    flash($name !== '' ? 'Snapshot created: ' . $name : 'Could not create the snapshot. Check storage/backups permissions.', $name !== '' ? 'ok' : 'bad');
    redirect('migrate');
}
if ($a === 'backup_download') {
    $path = backup_path(get('file'));
    if (!$path) { http_response_code(404); exit('Not found'); }
    send_download($path, basename($path), 'application/sql');
}
if ($a === 'backup_delete') {
    $path = backup_path(get('file'));
    if ($path) { @unlink($path); audit('db.backup_delete', ['file' => basename($path)]); flash('Snapshot deleted.'); }
    redirect('migrate');
}
if ($a === 'sqlite_file') {
    $f = STORAGE . '/app.sqlite';
    if (!is_file($f)) { http_response_code(404); exit('No SQLite file'); }
    try { db()->exec('PRAGMA wal_checkpoint(FULL)'); } catch (Throwable $e) {}
    audit('db.download_sqlite');
    send_download($f, 'tutorsphere-' . date('Ymd-His') . '.sqlite', 'application/x-sqlite3');
}

/* ---------------- updates ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'update_settings') {
    set_setting('update_repo', post('repo'));
    set_setting('update_branch', post('branch', 'main'));
    if (post('token') !== '') set_setting('update_token', post('token'));
    if (isset($_POST['clear_token'])) set_setting('update_token', '');
    audit('update.settings');
    flash('Update source saved.');
    redirect('migrate');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'check_update') {
    if (post('repo') !== '') set_setting('update_repo', post('repo'));
    if (post('branch') !== '') set_setting('update_branch', post('branch'));
    if (post('token') !== '') set_setting('update_token', post('token'));
    $r = check_update();
    if (!empty($r['error'])) flash('Update check failed: ' . $r['error'], 'bad');
    elseif ($r['available']) flash('Update available: ' . $r['short'] . ' — ' . mb_substr(trim($r['message']), 0, 120));
    else flash('You are already on the latest commit (' . $r['short'] . ').');
    redirect('migrate');
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'deploy_update') {
    $sha = post('sha', (string)setting('update_latest', ''));
    if ($sha === '') { flash('Check for an update first.', 'bad'); redirect('migrate'); }
    $backup = create_backup('pre-update');
    $r = deploy_update($sha);
    $backupNote = $backup !== '' ? ' Pre-update backup: ' . $backup . '.' : ' Warning: the pre-update snapshot could not be created.';
    if (!empty($r['error'])) flash('Update failed: ' . $r['error'] . $backupNote, 'bad');
    else flash('Update deployed: ' . $r['files'] . ' files updated to ' . substr($sha, 0, 7) . '.' . $backupNote);
    redirect('migrate');
}

/* ---------------- MySQL migration ---------------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($a === 'test' || $a === 'run')) {
    $m = ['host' => post('host', '127.0.0.1'), 'port' => (int)post('port', '3306'), 'name' => post('name'), 'user' => post('user'), 'pass' => (string)($_POST['pass'] ?? '')];
    $mdb = null;
    try {
        $dsn = "mysql:host={$m['host']};port={$m['port']};dbname={$m['name']};charset=utf8mb4";
        $mdb = new PDO($dsn, $m['user'], $m['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        if ($a === 'test') {
            flash('MySQL connection successful. You can now run the migration.');
            redirect('migrate');
        }
        $tables = array_keys(schema_defs());
        foreach ($tables as $t) $mdb->exec(create_sql($t, 'mysql'));
        if (($cfg['driver'] ?? 'sqlite') === 'sqlite') { try { db()->exec('PRAGMA wal_checkpoint(FULL)'); } catch (Throwable $e) {} }
        @copy(STORAGE . '/app.sqlite', STORAGE . '/app.sqlite.bak');
        create_backup('pre-mysql-migration');
        $mdb->beginTransaction();
        $rows = 0;
        foreach ($tables as $t) {
            $mdb->exec("DELETE FROM $t");
            foreach (all("SELECT * FROM $t") as $row) {
                $cols = array_keys($row);
                $st = $mdb->prepare("INSERT INTO $t (" . implode(',', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")");
                $st->execute(array_values($row));
                $rows++;
            }
        }
        $mdb->commit();
        write_db_config(['driver' => 'mysql', 'mysql' => $m]);
        audit('db.migrate', ['driver' => 'mysql', 'rows' => $rows]);
        flash("Migrated $rows rows to MySQL. The app is now using MySQL.");
    } catch (Throwable $e) {
        if ($mdb && $mdb->inTransaction()) $mdb->rollBack();
        flash('Migration failed: ' . $e->getMessage(), 'bad');
    }
    redirect('migrate');
}

if ($a === 'sqlite') {
    write_db_config(['driver' => 'sqlite']);
    audit('db.switch', ['driver' => 'sqlite']);
    flash('Switched back to the local SQLite database.');
    redirect('migrate');
}

$driver = $cfg['driver'] ?? 'sqlite';
$st = update_state();
$latest = (string)setting('update_latest', '');
$latestShort = $latest !== '' ? substr($latest, 0, 7) : '';
$installedShort = $st['commit'] !== '' ? substr($st['commit'], 0, 7) : 'not deployed yet';
$updateAvailable = $latest !== '' && $latest !== $st['commit'];

$b .= '<div class="grid two"><div class="card"><div class="cardhead"><h2>' . icon('database', 18) . ' Current database</h2>' . badge(strtoupper($driver), 'brand') . '</div><div class="stack">';
$b .= '<div class="kv"><span>Active driver</span><b>' . e($driver) . '</b></div>';
$b .= '<div class="kv"><span>SQLite file</span><b>storage/app.sqlite</b></div>';
$b .= '<div class="kv"><span>SQLite size</span><b>' . (is_file(STORAGE . '/app.sqlite') ? round(filesize(STORAGE . '/app.sqlite') / 1024) . ' KB' : 'not created') . '</b></div>';
if ($driver === 'mysql') $b .= '<div class="kv"><span>MySQL</span><b>' . e(($cfg['mysql']['user'] ?? '') . '@' . ($cfg['mysql']['host'] ?? '') . '/' . ($cfg['mysql']['name'] ?? '')) . '</b></div>';
$b .= '<div class="kv"><span>App version</span><b>' . e(app_version()) . '</b></div>';
$b .= '<div class="tablewrap"><table><thead><tr><th>Table</th><th>Rows</th></tr></thead><tbody>';
foreach (array_keys(schema_defs()) as $t) $b .= '<tr><td>' . e($t) . '</td><td>' . (int)val("SELECT COUNT(*) FROM $t") . '</td></tr>';
$b .= '</tbody></table></div></div></div>';

$b .= '<div class="card"><div class="cardhead"><div><h2>' . icon('download', 18) . ' Backups & snapshots</h2><span class="muted small">Download a full SQL dump of this instance at any time.</span></div><div class="row"><a class="btn sm primary" href="' . u('migrate', ['a' => 'dump']) . '">' . icon('download', 14) . ' Download SQL dump</a><a class="btn sm" href="' . act('migrate', ['a' => 'snapshot']) . '">' . icon('save', 14) . ' Create snapshot</a>';
if ($driver === 'sqlite') $b .= '<a class="btn sm" href="' . u('migrate', ['a' => 'sqlite_file']) . '">' . icon('database', 14) . ' Raw SQLite file</a>';
$b .= '</div></div>';
$backups = list_backups();
if (!$backups) $b .= '<div class="stack"><div class="hint">No stored snapshots yet. The download button generates a fresh dump on demand. Updating the app automatically creates a pre-update snapshot.</div></div>';
else {
    $b .= '<div class="tablewrap"><table><thead><tr><th>Snapshot</th><th>Created</th><th>Size</th><th></th></tr></thead><tbody>';
    foreach ($backups as $bk) {
        $b .= '<tr><td class="mono small">' . e($bk['name']) . '</td><td class="muted small">' . e(date('d M Y, H:i', $bk['time'])) . '</td><td>' . e(round($bk['size'] / 1024, 1)) . ' KB</td><td class="actions-cell"><a class="btn sm" href="' . u('migrate', ['a' => 'backup_download', 'file' => $bk['name']]) . '">' . icon('download', 14) . ' Download</a><a class="btn sm ghost" href="' . act('migrate', ['a' => 'backup_delete', 'file' => $bk['name']]) . '" onclick="return confirm(\'Delete this snapshot?\')" aria-label="Delete">' . icon('trash', 14) . '</a></td></tr>';
    }
    $b .= '</tbody></table></div>';
}
$b .= '</div></div>';

$b .= '<div class="card"><div class="cardhead"><div><h2>' . icon('git-branch', 18) . ' App updates</h2><span class="muted small">Fetch a GitHub release of this app and deploy it without losing local data.</span></div>' . badge('v' . app_version(), 'info') . '</div>';
$b .= '<div class="stack"><form method="post" action="' . u('migrate', ['a' => 'update_settings']) . '" class="stack tight">' . csrf_field();
$b .= '<div class="grid three"><label class="field"><span>GitHub repository (owner/repo)</span><input name="repo" value="' . e($st['repo']) . '" placeholder="yourname/tutorsphere"></label><label class="field"><span>Branch</span><input name="branch" value="' . e($st['branch']) . '"></label><label class="field"><span>Access token (private repos only)</span><input type="password" name="token" value="" placeholder="' . ($st['token'] ? '•••• saved — leave blank to keep' : 'optional') . '"></label></div>';
$b .= '<label class="check"><input type="checkbox" name="clear_token" value="1"> Remove the saved GitHub token</label>';
$b .= '<div class="row"><button class="btn sm">' . icon('save', 14) . ' Save source</button></div></form>';
$b .= '<form method="post" action="' . u('migrate', ['a' => 'check_update']) . '" class="row">' . csrf_field() . '<button class="btn" name="go" value="1">' . icon('refresh', 15) . ' Check for updates</button><span class="muted small">Last checked: ' . e($st['checked'] ?: 'never') . '</span></form>';
$b .= '<div class="kv"><span>Installed commit</span><b class="mono">' . e($installedShort) . '</b></div>';
if ($latest !== '') $b .= '<div class="kv"><span>Latest on GitHub</span><b class="mono">' . e($latestShort) . ' · ' . e((string)setting('update_latest_at', '')) . '</b></div>';
if ($latest !== '' && setting('update_latest_msg')) $b .= '<div class="kv"><span>Latest message</span><b class="small">' . e((string)setting('update_latest_msg')) . '</b></div>';
if ($updateAvailable) {
    $b .= '<form method="post" action="' . u('migrate', ['a' => 'deploy_update']) . '" onsubmit="return confirm(\'Create a snapshot and deploy this update now?\')">' . csrf_field() . '<input type="hidden" name="sha" value="' . e($latest) . '"><button class="btn primary">' . icon('cloud', 15) . ' Deploy update ' . e($latestShort) . '</button></form>';
    $b .= '<div class="hint">Deployment copies application code only. Your database, uploads and local configuration are preserved. A SQL snapshot is created first.</div>';
} elseif ($latest !== '') {
    $b .= '<div class="hint">' . icon('check-circle', 14) . ' This instance is up to date.</div>';
}
$b .= '</div></div>';
$b .= '</div><div class="card"><div class="cardhead"><h2>Database storage</h2></div><div class="stack"><div class="kv"><span>SQLite database</span><b>storage/app.sqlite</b></div><div class="kv"><span>Snapshots</span><b>storage/backups/</b></div><div class="hint">SQL dumps include schema and all rows, and can be imported into MySQL or SQLite with any standard client.</div></div></div>';

/* ---------------- MySQL migration ---------------- */
$b .= '<div class="card"><div class="cardhead"><h2>Migrate to MySQL</h2>' . ($driver === 'mysql' ? badge('Active', 'ok') : '') . '</div><form method="post" action="' . u('migrate', ['a' => 'run']) . '" class="stack pad">' . csrf_field();
$b .= '<div class="hint">Create an empty MySQL database first. Migration copies every table and row, saves a snapshot, then switches the active driver. Both databases are kept intact.</div>';
$mm = $cfg['mysql'] ?? [];
$b .= '<div class="grid two"><label class="field"><span>Host</span><input name="host" value="' . e($mm['host'] ?? '127.0.0.1') . '" required></label><label class="field"><span>Port</span><input name="port" value="' . e($mm['port'] ?? 3306) . '"></label></div>';
$b .= '<label class="field"><span>Database name</span><input name="name" value="' . e($mm['name'] ?? '') . '" required></label>';
$b .= '<div class="grid two"><label class="field"><span>User</span><input name="user" value="' . e($mm['user'] ?? '') . '" required></label><label class="field"><span>Password</span><input type="password" name="pass" value="' . e($mm['pass'] ?? '') . '"></label></div>';
$b .= '<div class="actions"><button class="btn" name="go" value="test" formaction="' . u('migrate', ['a' => 'test']) . '">' . icon('server', 14) . ' Test connection</button><button class="btn primary">Migrate data & switch</button></div></form>';
if ($driver === 'mysql') $b .= '<form method="post" action="' . u('migrate', ['a' => 'sqlite']) . '" class="pad">' . csrf_field() . '<button class="btn">Switch back to SQLite</button></form>';
$b .= '<div class="hint">Switching back keeps both databases intact — no data is deleted.</div></div>';

page('Database & Updates', $b);
