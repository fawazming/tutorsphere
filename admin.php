<?php
declare(strict_types=1);
require_perm('users');
$u = user();
$sub = explode('/', get('r', 'admin/users'))[1] ?? 'users';
$b = '';

function scale_text(?string $j): string {
    $s = json_decode((string)$j, true) ?: [['A', 75], ['B', 65], ['C', 55], ['D', 45], ['F', 0]];
    return implode("\n", array_map(fn($x) => $x[0] . ' = ' . $x[1], $s));
}
function parse_scale(string $t): string {
    $o = [];
    foreach (preg_split('/\R/', $t) as $line) {
        if (trim($line) === '') continue;
        $p = preg_split('/\s*[=,]\s*/', trim($line), 2);
        if (count($p) === 2 && trim($p[0]) !== '' && is_numeric($p[1])) $o[] = [trim($p[0]), (float)$p[1]];
    }
    return json_encode($o ?: [['A', 75], ['B', 65], ['C', 55], ['D', 45], ['F', 0]]);
}

/* ---------------- settings ---------------- */
if ($sub === 'settings') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $keys = ['brand', 'tagline', 'contact', 'timezone', 'login_note', 'welcome', 'footer', 'active_term', 'exam_weight', 'currency', 'payment_methods', 'payment_instructions', 'ai_base', 'ai_model', 'ai_temperature'];
        foreach ($keys as $k) set_setting($k, post($k));
        if (post('ai_base') === '') set_setting('ai_base', 'https://api.groq.com/openai/v1');
        if (post('ai_model') === '') set_setting('ai_model', 'llama-3.3-70b-versatile');
        set_setting('ai_provider', 'groq');
        foreach (['primary', 'secondary', 'accent'] as $colorKey) {
            $color = post($colorKey);
            if (preg_match('/^#[0-9a-fA-F]{6}$/', $color)) set_setting($colorKey, strtolower($color));
        }
        set_setting('restrict_overdue', isset($_POST['restrict_overdue']) ? '1' : '0');
        set_setting('ai_enabled', isset($_POST['ai_enabled']) ? '1' : '0');
        $newKey = trim((string)($_POST['ai_api_key'] ?? ''));
        if ($newKey !== '') set_setting('ai_api_key', $newKey);
        if (isset($_POST['clear_ai_key'])) set_setting('ai_api_key', '');
        if (($l = upload_file('logo')) !== null) set_setting('logo', $l);
        if (($f = upload_file('favicon')) !== null) set_setting('favicon', $f);
        audit('settings.update');
        if (isset($_POST['test_ai'])) {
            if (!ai_ready()) flash('AI test failed: ' . ai_unavailable_reason(), 'bad');
            else {
                $r = ai_chat([['role' => 'system', 'content' => 'Reply with exactly: TutorSphere AI connected.'], ['role' => 'user', 'content' => 'Connection test.']], ['max_tokens' => 30, 'temperature' => 0]);
                if ($r['error'] !== '') flash('Groq connection failed: ' . $r['error'], 'bad');
                else flash('Groq connected successfully. Response: “' . mb_substr($r['text'], 0, 120) . '”');
            }
        } else flash('Settings saved.');
        redirect('admin/settings');
    }
    $tzs = ['UTC', 'Africa/Lagos', 'Africa/Cairo', 'Africa/Johannesburg', 'Europe/London', 'Europe/Paris', 'America/New_York', 'America/Toronto', 'Asia/Dubai', 'Asia/Karachi', 'Asia/Kolkata', 'Asia/Kuala_Lumpur', 'Australia/Sydney'];
    $b .= '<form method="post" enctype="multipart/form-data" class="stack">' . csrf_field();
    $b .= '<div class="grid two"><div class="card"><div class="cardhead"><h2>' . icon('palette', 18) . ' Brand identity</h2></div><div class="stack">';
    $b .= '<label class="field"><span>Brand name</span><input name="brand" value="' . e(setting('brand')) . '" required></label>';
    $b .= '<label class="field"><span>Tagline</span><input name="tagline" value="' . e(setting('tagline')) . '"></label>';
    $b .= '<label class="field"><span>Contact email / phone</span><input name="contact" value="' . e(setting('contact')) . '"></label>';
    $b .= '<div class="row"><div class="field grow"><span>Logo</span><input type="file" name="logo" accept="image/*"></div><div class="field grow"><span>Favicon</span><input type="file" name="favicon" accept="image/*"></div></div>';
    if (setting('logo')) $b .= '<div class="preview"><img src="' . e(setting('logo')) . '" alt="logo"></div>';
    $b .= '<label class="field"><span>Footer text</span><input name="footer" value="' . e(setting('footer')) . '"></label>';
    $b .= '</div></div>';
    $b .= '<div class="card"><div class="cardhead"><h2>' . icon('sliders', 18) . ' Theme & locale</h2></div><div class="stack">';
    foreach ([['primary', 'Primary'], ['secondary', 'Secondary'], ['accent', 'Accent']] as $c) $b .= '<label class="field color"><span>' . $c[1] . '</span><input type="color" name="' . $c[0] . '" value="' . e(setting($c[0])) . '"></label>';
    $b .= '<label class="field"><span>Timezone</span><select name="timezone">';
    foreach ($tzs as $tz) $b .= '<option' . (setting('timezone') === $tz ? ' selected' : '') . '>' . e($tz) . '</option>';
    $b .= '</select></label>';
    $b .= '<label class="field"><span>Login page message</span><textarea name="login_note" rows="2">' . e(setting('login_note')) . '</textarea></label>';
    $b .= '<label class="field"><span>Portal welcome text</span><textarea name="welcome" rows="2">' . e(setting('welcome')) . '</textarea></label>';
    $b .= '</div></div></div>';

    $b .= '<div class="card"><div class="cardhead"><h2>' . icon('graduation', 18) . ' Academic & billing policy</h2></div><div class="grid three">';
    $b .= '<label class="field"><span>Active term / session</span><input name="active_term" value="' . e(setting('active_term')) . '"></label>';
    $b .= '<label class="field"><span>Exam weight in report (%)</span><input type="number" min="0" max="100" name="exam_weight" value="' . e(setting('exam_weight')) . '"></label>';
    $b .= '<label class="field"><span>Currency label</span><input name="currency" value="' . e(setting('currency')) . '"></label>';
    $b .= '</div><label class="check"><input type="checkbox" name="restrict_overdue" value="1"' . (setting('restrict_overdue') === '1' ? ' checked' : '') . '> Restrict new exams and reports while a student has overdue balances</label></div>';

    $b .= '<div class="card"><div class="cardhead"><div><h2>' . icon('wallet', 18) . ' Manual payment verification</h2><span class="muted small">No gateway — parents notify you, staff verify.</span></div></div><div class="stack">';
    $b .= '<label class="field"><span>Payment methods (comma separated)</span><input name="payment_methods" value="' . e(setting('payment_methods')) . '" placeholder="Bank transfer, Cash, Mobile money, Wise, Zelle"></label>';
    $b .= '<label class="field"><span>Instructions shown to parents</span><textarea name="payment_instructions" rows="4">' . e(setting('payment_instructions')) . '</textarea></label>';
    $b .= '<div class="hint">Parents submit an amount, method and reference (with optional proof). The claim lands in the staff verification queue. Only a verified claim creates a payment and updates the invoice.</div>';
    $b .= '</div></div>';

    $b .= '<div class="card ai-card"><div class="cardhead"><div><h2>' . icon('sparkles', 18) . ' AI assistant — Groq</h2><span class="muted small">Used for question setting, messy CSV repair, onboarding cleanup and report design.</span></div>' . (ai_ready() ? badge('Connected', 'ok') : badge('Setup needed', 'warn')) . '</div><div class="stack">';
    $b .= '<div class="card sub"><div class="cardhead"><h3>' . icon('key', 17) . ' Get a free Groq API key</h3><span class="badge ok">free tier</span></div><div class="stack"><ol class="steps">';
    $b .= '<li>Go to <a href="https://console.groq.com" target="_blank" rel="noopener"><b>console.groq.com</b></a> and create an account with Google, GitHub or email. The free tier does not require a credit card.</li>';
    $b .= '<li>Open <a href="https://console.groq.com/keys" target="_blank" rel="noopener"><b>API Keys</b></a>, click <b>Create API Key</b>, name it <code>TutorSphere</code>, then copy the key. It starts with <code>gsk_</code> and is shown only once.</li>';
    $b .= '<li>Paste the key below. Keep the base URL <code>https://api.groq.com/openai/v1</code> and a supported model such as <code>llama-3.3-70b-versatile</code> (check <a href="https://console.groq.com/docs/models" target="_blank" rel="noopener">current model IDs</a>).</li>';
    $b .= '<li>Save settings, then click <b>Test Groq connection</b>. Free keys are rate-limited, so use a separate key for each customer instance and never publish it.</li>';
    $b .= '</ol><div class="row"><a class="btn sm primary" href="https://console.groq.com/keys" target="_blank" rel="noopener">' . icon('external', 14) . ' Open Groq API keys</a><a class="btn sm" href="https://console.groq.com/docs/models" target="_blank" rel="noopener">' . icon('list', 14) . ' Model IDs</a><a class="btn sm ghost" href="https://console.groq.com/docs/quickstart" target="_blank" rel="noopener">' . icon('help', 14) . ' Quick start</a></div></div></div>';
    $b .= '<label class="check"><input type="checkbox" name="ai_enabled" value="1"' . (setting('ai_enabled', '1') !== '0' ? ' checked' : '') . '> Enable AI features</label>';
    $b .= '<div class="grid two"><label class="field"><span>Groq API key</span><input type="password" name="ai_api_key" value="" placeholder="' . (setting('ai_api_key') ? '•••••••••• saved — leave blank to keep' : 'gsk_...') . '" autocomplete="off"><small class="muted">Never share this key. It is stored on this server only.</small></label>';
    $b .= '<label class="field"><span>Model ID</span><input name="ai_model" value="' . e(setting('ai_model', 'llama-3.3-70b-versatile')) . '" placeholder="llama-3.3-70b-versatile"><small class="muted">Use an exact model ID from the Groq console.</small></label></div>';
    $b .= '<div class="grid two"><label class="field"><span>API base URL</span><input name="ai_base" value="' . e(setting('ai_base', 'https://api.groq.com/openai/v1')) . '"></label><label class="field"><span>Temperature (0–1)</span><input type="number" step="0.1" min="0" max="1" name="ai_temperature" value="' . e(setting('ai_temperature', '0.4')) . '"></label></div>';
    $b .= '<label class="check"><input type="checkbox" name="clear_ai_key" value="1"> Remove the saved API key</label>';
    $b .= '<div class="row"><button class="btn" name="test_ai" value="1">' . icon('send', 15) . ' Test Groq connection</button><span class="muted small">Requests are made server-side only; the key is never sent to the browser.</span></div>';
    $b .= '<div class="hint">Groq is optional. If no key is configured, every core feature still works: manual CSV import, onboarding, report design, payments, backups and updates.</div>';
    $b .= '</div></div>';
    $b .= '<div class="actions"><button class="btn primary">' . icon('save', 16) . ' Save settings</button><a class="btn" href="' . u('dashboard') . '">Cancel</a></div></form>';
}

/* ---------------- users ---------------- */
if ($sub === 'users') {
    $a = get('a', 'list');

    if ($a === 'toggle') {
        $id = (int)get('id');
        if ($id !== (int)$u['id']) { $t = one('SELECT * FROM users WHERE id=?', [$id]); if ($t) upd('users', ['active' => (int)!$t['active']], 'id=?', [$id]); audit('user.toggle', ['id' => $id]); }
        flash('Account status updated.'); redirect('admin/users');
    }

    if (in_array($a, ['import', 'import_done', 'import_reset', 'import_csv'], true)) {
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('step') === 'parse') {
            $raw = post('raw');
            if (!empty($_FILES['listfile']['tmp_name']) && !($_FILES['listfile']['error'] ?? 1)) {
                $raw = (string)file_get_contents($_FILES['listfile']['tmp_name']);
            }
            if (trim($raw) === '') { flash('Paste a list or choose a CSV file.', 'bad'); redirect('admin/users', ['a' => 'import']); }
            $rows = [];
            $usedAi = false;
            $aiError = '';
            if (isset($_POST['ai_parse']) && ai_ready()) {
                try { $rows = ai_parse_roster($raw); $usedAi = true; }
                catch (Throwable $ex) { $aiError = 'Groq cleanup failed, so the standard CSV parser was used: ' . $ex->getMessage(); }
            }
            if (!$rows) $rows = parse_roster_csv($raw);
            $preview = normalize_roster($rows);
            if (!$preview && $usedAi) {
                $rows = parse_roster_csv($raw);
                $preview = normalize_roster($rows);
                $aiError = 'Groq returned no usable people, so the standard CSV parser was used.';
            }
            if (!$preview) { flash('No usable people were found in that list.', 'bad'); redirect('admin/users', ['a' => 'import']); }
            $_SESSION['roster_preview'] = $preview;
            flash(count($preview) . ' records ready' . ($usedAi ? ' (cleaned by Groq)' : '') . '.' . ($aiError !== '' ? ' ' . $aiError : ''), $aiError !== '' ? 'bad' : 'ok');
            redirect('admin/users', ['a' => 'import']);
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST' && post('step') === 'commit') {
            $rows = $_SESSION['roster_preview'] ?? [];
            if (!$rows) { flash('The preview expired. Upload the list again.', 'bad'); redirect('admin/users', ['a' => 'import']); }
            $created = []; $links = []; $skipped = 0;
            foreach ($rows as $r) {
                if (($r['exists'] ?? false)) { $skipped++; continue; }
                $role = in_array($r['role'], ['admin', 'staff', 'student', 'parent'], true) ? $r['role'] : 'student';
                if ((bool)val('SELECT id FROM users WHERE email=?', [$r['email']])) { $skipped++; continue; }
                $id = ins('users', [
                    'role' => $role, 'name' => $r['name'], 'email' => $r['email'], 'phone' => $r['phone'] ?? '',
                    'pass' => password_hash($r['password'], PASSWORD_DEFAULT), 'active' => 1,
                    'perms' => $role === 'staff' ? json_encode(['exams', 'scores', 'students']) : '',
                    'tz' => setting('timezone', 'UTC'), 'created' => now(),
                ]);
                $created[] = ['name' => $r['name'], 'email' => $r['email'], 'role' => $role, 'password' => $r['password']];
                if ($role === 'student' && !empty($r['parent_email'])) $links[] = ['student' => $id, 'parent_email' => $r['parent_email']];
            }
            foreach ($links as $l) {
                $pid = (int)val('SELECT id FROM users WHERE role=? AND email=?', ['parent', $l['parent_email']]);
                if ($pid && !(bool)val('SELECT 1 FROM links WHERE parent_id=? AND student_id=?', [$pid, $l['student']])) {
                    ins('links', ['parent_id' => $pid, 'student_id' => $l['student']]);
                }
            }
            audit('user.bulk_import', ['created' => count($created), 'skipped' => $skipped]);
            $_SESSION['roster_done'] = $created;
            unset($_SESSION['roster_preview']);
            flash(count($created) . ' users imported.' . ($skipped ? ' ' . $skipped . ' duplicates skipped.' : ''));
            redirect('admin/users', ['a' => 'import_done']);
        }

        if ($a === 'import_done') {
            $created = $_SESSION['roster_done'] ?? [];
            $b .= '<div class="card"><div class="cardhead"><h2>Import complete</h2><div class="row"><a class="btn sm" href="' . u('admin/users') . '">' . icon('users', 14) . ' All users</a><a class="btn sm" href="' . act('admin/users', ['a' => 'import_reset']) . '">Finish</a></div></div>';
            if (!$created) $b .= '<div class="stack"><div class="hint">No users were created in this import.</div></div>';
            else {
                $b .= '<div class="stack"><div class="hint">Share these temporary passwords securely. Users should change them after signing in.</div><a class="btn sm" href="' . u('admin/users', ['a' => 'import_csv']) . '">' . icon('download', 14) . ' Download credentials CSV</a></div>';
                $b .= '<div class="tablewrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Temporary password</th></tr></thead><tbody>';
                foreach ($created as $c) $b .= '<tr><td>' . e($c['name']) . '</td><td>' . e($c['email']) . '</td><td>' . badge(ucfirst($c['role']), 'brand') . '</td><td class="mono">' . e($c['password']) . '</td></tr>';
                $b .= '</tbody></table></div>';
            }
            $b .= '</div>';
            page('Bulk import complete', $b);
            exit;
        }

        if ($a === 'import_reset') { unset($_SESSION['roster_done'], $_SESSION['roster_preview']); flash('Import closed.'); redirect('admin/users'); }

        if ($a === 'import_csv') {
            $created = $_SESSION['roster_done'] ?? [];
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="new-users-credentials.csv"');
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Name', 'Email', 'Role', 'Temporary password'], ',', '"', '');
            foreach ($created as $c) fputcsv($out, [$c['name'], $c['email'], $c['role'], $c['password']], ',', '"', '');
            fclose($out);
            exit;
        }

        $preview = $_SESSION['roster_preview'] ?? [];
        if ($preview) {
            $new = count(array_filter($preview, fn($r) => empty($r['exists'])));
            $b .= '<div class="card"><div class="cardhead"><div><h2>Review import</h2><span class="muted small">' . count($preview) . ' records parsed · ' . $new . ' new · ' . (count($preview) - $new) . ' existing</span></div><a class="btn sm ghost" href="' . act('admin/users', ['a' => 'import_reset']) . '">Discard</a></div>';
            $b .= '<div class="tablewrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Parent link</th><th>Password</th><th>Status</th></tr></thead><tbody>';
            foreach ($preview as $r) {
                $b .= '<tr><td>' . e($r['name']) . '</td><td>' . e($r['email']) . ($r['generated_email'] ? ' ' . badge('generated', 'warn') : '') . '</td><td>' . badge(ucfirst($r['role']), 'brand') . '</td><td class="muted small">' . e($r['parent_email'] ?: '—') . '</td><td class="mono small">' . e($r['password']) . '</td><td>' . ($r['exists'] ? badge('Exists — skip', 'info') : badge('New', 'ok')) . '</td></tr>';
            }
            $b .= '</tbody></table></div><form method="post" class="actions">' . csrf_field() . '<input type="hidden" name="step" value="commit"><button class="btn primary">' . icon('user-plus', 15) . ' Import ' . $new . ' new users</button><a class="btn" href="' . act('admin/users', ['a' => 'import_reset']) . '">Cancel</a></form></div>';
        }
        $b .= '<div class="card ai-card"><div class="cardhead"><div><h2>' . icon('sparkles', 18) . ' Smart bulk onboarding</h2><span class="muted small">Paste CSV, Excel columns, a WhatsApp list or messy notes — Groq structures it.</span></div><span class="badge brand">AI</span></div><form method="post" action="' . u('admin/users', ['a' => 'import']) . '" class="stack" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="step" value="parse">';
        $b .= '<label class="field"><span>Upload CSV (optional)</span><input type="file" name="listfile" accept=".csv,text/csv,text/plain"></label>';
        $b .= '<label class="field"><span>…or paste the list</span><textarea name="raw" rows="7" class="mono" placeholder="Name, Email, Role, Parent email\nAmina Bello, amina@example.com, student, parent@example.com\nYusuf Bello, parent@example.com, parent,"></textarea></label>';
        $b .= '<label class="check"><input type="checkbox" name="ai_parse" value="1"' . (ai_ready() ? ' checked' : '') . '> Clean, detect roles and repair messy data with Groq</label>';
        $b .= '<div class="hint">Standard CSV headers: <code>name, email, role, parent_email, phone, password</code>. Roles are student, parent, staff or admin. Missing passwords are generated. ' . (ai_ready() ? '' : e(ai_unavailable_reason())) . '</div>';
        $b .= '<button class="btn ai">' . icon('wand', 16) . ' Parse list</button></form></div>';
        page('Bulk onboarding', $b);
        exit;
    }

    if ($a === 'edit') {
        $id = (int)get('id');
        $row = $id ? one('SELECT * FROM users WHERE id=?', [$id]) : ['id' => 0, 'role' => 'student', 'name' => '', 'email' => '', 'phone' => '', 'active' => 1, 'perms' => '', 'tz' => setting('timezone')];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $d = ['name' => post('name'), 'email' => strtolower(post('email')), 'role' => post('role'), 'phone' => post('phone'), 'active' => isset($_POST['active']) ? 1 : 0, 'tz' => post('tz', 'UTC')];
            $pass = (string)($_POST['pass'] ?? '');
            if ($pass !== '') $d['pass'] = password_hash($pass, PASSWORD_DEFAULT);
            if (!$id) { $d['pass'] = password_hash($pass ?: 'changeme123', PASSWORD_DEFAULT); $d['created'] = now(); }
            $perms = (array)($_POST['perms'] ?? []);
            $d['perms'] = in_array($d['role'], ['staff'], true) ? json_encode(array_values($perms)) : '';
            try {
                if ($id) upd('users', $d, 'id=?', [$id]); else $id = ins('users', $d);
            } catch (Throwable $ex) { flash('That email is already in use.', 'bad'); redirect('admin/users', ['a' => 'edit', 'id' => $id]); }
            del('links', 'parent_id=?', [$id]);
            if ($d['role'] === 'parent') foreach ((array)($_POST['students'] ?? []) as $sid) ins('links', ['parent_id' => $id, 'student_id' => (int)$sid]);
            if ($d['role'] === 'student') { del('links', 'student_id=?', [$id]); if (($pid = (int)post('parent_id')) > 0) ins('links', ['parent_id' => $pid, 'student_id' => $id]); }
            del('staff_subjects', 'staff_id=?', [$id]); del('staff_students', 'staff_id=?', [$id]);
            if ($d['role'] === 'staff') {
                foreach ((array)($_POST['subjects'] ?? []) as $s) ins('staff_subjects', ['staff_id' => $id, 'subject_id' => (int)$s]);
                foreach ((array)($_POST['assigned'] ?? []) as $s) ins('staff_students', ['staff_id' => $id, 'student_id' => (int)$s]);
            }
            audit('user.save', ['id' => $id, 'role' => $d['role']]);
            flash('User saved.'); redirect('admin/users');
        }
        $perms = json_decode((string)$row['perms'], true) ?: [];
        $b .= '<div class="card"><div class="cardhead"><h2>' . ($id ? 'Edit user' : 'New user') . '</h2><a class="btn sm" href="' . u('admin/users') . '">' . icon('arrow-left', 14) . ' Back</a></div><form method="post" class="stack">' . csrf_field();
        $b .= '<div class="grid three"><label class="field"><span>Full name</span><input name="name" value="' . e($row['name']) . '" required></label>';
        $b .= '<label class="field"><span>Email</span><input type="email" name="email" value="' . e($row['email']) . '" required></label>';
        $b .= '<label class="field"><span>Phone</span><input name="phone" value="' . e($row['phone'] ?? '') . '"></label></div>';
        $b .= '<div class="grid three"><label class="field"><span>Role</span><select name="role">';
        foreach (['admin', 'staff', 'student', 'parent'] as $rr) $b .= '<option value="' . $rr . '"' . ($row['role'] === $rr ? ' selected' : '') . '>' . ucfirst($rr) . '</option>';
        $b .= '</select></label><label class="field"><span>Timezone</span><input name="tz" value="' . e($row['tz']) . '"></label>';
        $b .= '<label class="field"><span>' . ($id ? 'New password (optional)' : 'Password') . '</span><input type="text" name="pass" placeholder="' . ($id ? 'leave blank to keep' : 'changeme123') . '"></label></div>';
        $b .= '<label class="check"><input type="checkbox" name="active" value="1"' . ((int)$row['active'] ? ' checked' : '') . '> Account active</label>';
        $b .= '<div class="card sub"><div class="cardhead"><h3>Staff permissions</h3></div><div class="checks pad">';
        foreach (['exams' => 'Manage exams', 'grade' => 'Grade & override', 'scores' => 'Score sheets', 'payments' => 'View & verify payments', 'students' => 'Assigned students only', 'all_students' => 'All students'] as $k => $lbl) $b .= '<label class="check"><input type="checkbox" name="perms[]" value="' . $k . '"' . (in_array($k, $perms, true) ? ' checked' : '') . '> ' . $lbl . '</label>';
        $b .= '</div><div class="grid two pad">';
        $b .= '<div><span class="lbl">Subjects</span>';
        foreach (all('SELECT * FROM subjects ORDER BY name') as $s) {
            $on = (bool)val('SELECT 1 FROM staff_subjects WHERE staff_id=? AND subject_id=?', [$id, $s['id']]);
            $b .= '<label class="check"><input type="checkbox" name="subjects[]" value="' . $s['id'] . '"' . ($on ? ' checked' : '') . '> ' . e($s['name']) . '</label>';
        }
        $b .= '</div><div><span class="lbl">Assigned students</span>';
        foreach (all("SELECT * FROM users WHERE role='student' ORDER BY name") as $s) {
            $on = (bool)val('SELECT 1 FROM staff_students WHERE staff_id=? AND student_id=?', [$id, $s['id']]);
            $b .= '<label class="check"><input type="checkbox" name="assigned[]" value="' . $s['id'] . '"' . ($on ? ' checked' : '') . '> ' . e($s['name']) . '</label>';
        }
        $b .= '</div></div></div>';
        $b .= '<div class="card sub"><div class="cardhead"><h3>Family links</h3></div><div class="grid two pad">';
        $b .= '<div><span class="lbl">Link parent to these students</span>';
        foreach (all("SELECT * FROM users WHERE role='student' ORDER BY name") as $s) {
            $on = (bool)val('SELECT 1 FROM links WHERE parent_id=? AND student_id=?', [$id, $s['id']]);
            $b .= '<label class="check"><input type="checkbox" name="students[]" value="' . $s['id'] . '"' . ($on ? ' checked' : '') . '> ' . e($s['name']) . '</label>';
        }
        $b .= '</div><div><span class="lbl">If this is a student, choose parent</span><select name="parent_id"><option value="0">— none —</option>';
        $pid = (int)val('SELECT parent_id FROM links WHERE student_id=?', [$id]);
        foreach (all("SELECT * FROM users WHERE role='parent' ORDER BY name") as $p) $b .= '<option value="' . $p['id'] . '"' . ($pid === (int)$p['id'] ? ' selected' : '') . '>' . e($p['name']) . '</option>';
        $b .= '</select></div></div></div>';
        $b .= '<div class="actions"><button class="btn primary">' . icon('save', 15) . ' Save user</button><a class="btn" href="' . u('admin/users') . '">Cancel</a></div></form></div>';
    } else {
        $q = get('q');
        $rows = $q ? all('SELECT * FROM users WHERE name LIKE ? OR email LIKE ? ORDER BY role,name', ["%$q%", "%$q%"]) : all('SELECT * FROM users ORDER BY role,name');
        $b .= '<div class="card"><div class="cardhead"><h2>Users</h2><div class="row"><form class="inline" method="get"><input type="hidden" name="r" value="admin/users"><input name="q" value="' . e($q) . '" placeholder="Search name or email"><button class="btn sm">' . icon('search', 14) . '</button></form><a class="btn sm ai" href="' . u('admin/users', ['a' => 'import']) . '">' . icon('sparkles', 14) . ' Bulk import</a><a class="btn sm primary" href="' . u('admin/users', ['a' => 'edit']) . '">' . icon('plus', 14) . ' New user</a></div></div>';
        if (!$rows) $b .= empty_state('users', 'No users found', 'Try a different search or add a user.');
        else {
            $b .= '<div class="tablewrap"><table><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Status</th><th></th></tr></thead><tbody>';
            foreach ($rows as $x) {
                $b .= '<tr><td><div class="person"><span class="av sm">' . e(mb_substr($x['name'], 0, 1)) . '</span><div><b>' . e($x['name']) . '</b>' . ($x['phone'] ? '<small class="muted">' . e($x['phone']) . '</small>' : '') . '</div></div></td><td class="muted">' . e($x['email']) . '</td><td>' . badge(ucfirst($x['role']), $x['role'] === 'admin' ? 'brand' : '') . '</td><td>' . ((int)$x['active'] ? badge('Active', 'ok') : badge('Suspended', 'bad')) . '</td><td class="actions-cell"><a class="btn sm" href="' . u('admin/users', ['a' => 'edit', 'id' => $x['id']]) . '">' . icon('edit', 14) . ' Edit</a><a class="btn sm ghost" href="' . act('admin/users', ['a' => 'toggle', 'id' => $x['id']]) . '">' . ((int)$x['active'] ? 'Suspend' : 'Activate') . '</a></td></tr>';
            }
            $b .= '</tbody></table></div>';
        }
        $b .= '</div>';
    }
}

/* ---------------- subjects ---------------- */
if ($sub === 'subjects') {
    require_perm('exams');
    $a = get('a', 'list');
    if ($a === 'toggle') { $id = (int)get('id'); $s = one('SELECT * FROM subjects WHERE id=?', [$id]); if ($s) upd('subjects', ['active' => (int)!$s['active']], 'id=?', [$id]); flash('Subject updated.'); redirect('admin/subjects'); }
    if ($a === 'edit') {
        $id = (int)get('id');
        $row = $id ? one('SELECT * FROM subjects WHERE id=?', [$id]) : ['id' => 0, 'name' => '', 'code' => '', 'rtl' => 0, 'pass_mark' => 50, 'scale' => ''];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $d = ['name' => post('name'), 'code' => post('code'), 'rtl' => isset($_POST['rtl']) ? 1 : 0, 'pass_mark' => (int)post('pass_mark', '50'), 'scale' => parse_scale(post('scale'))];
            if ($id) upd('subjects', $d, 'id=?', [$id]); else $id = ins('subjects', $d + ['active' => 1]);
            audit('subject.save', ['id' => $id]); flash('Subject saved.'); redirect('admin/subjects');
        }
        $b .= '<div class="card"><div class="cardhead"><h2>' . ($id ? 'Edit subject' : 'New subject') . '</h2><a class="btn sm" href="' . u('admin/subjects') . '">' . icon('arrow-left', 14) . ' Back</a></div><form method="post" class="stack">' . csrf_field();
        $b .= '<div class="grid three"><label class="field"><span>Subject name</span><input name="name" value="' . e($row['name']) . '" required></label><label class="field"><span>Code</span><input name="code" value="' . e($row['code']) . '"></label><label class="field"><span>Pass mark (%)</span><input type="number" name="pass_mark" value="' . e($row['pass_mark']) . '"></label></div>';
        $b .= '<label class="check"><input type="checkbox" name="rtl" value="1"' . ((int)$row['rtl'] ? ' checked' : '') . '> RTL / Arabic text support</label>';
        $b .= '<label class="field"><span>Grade bands (one per line, <code>Grade = minimum%</code>)</span><textarea name="scale" rows="6" class="mono">' . e(scale_text($row['scale'])) . '</textarea></label>';
        $b .= '<div class="actions"><button class="btn primary">' . icon('save', 15) . ' Save subject</button><a class="btn" href="' . u('admin/subjects') . '">Cancel</a></div></form></div>';
    } else {
        $b .= '<div class="card"><div class="cardhead"><h2>Subjects & programs</h2><a class="btn sm primary" href="' . u('admin/subjects', ['a' => 'edit']) . '">' . icon('plus', 14) . ' New subject</a></div>';
        $subs = all('SELECT * FROM subjects ORDER BY name');
        if (!$subs) $b .= empty_state('book', 'No subjects yet', 'Add Mathematics, English, Quran, Coding — anything you teach.');
        else {
            $b .= '<div class="tablewrap"><table><thead><tr><th>Subject</th><th>Code</th><th>Pass</th><th>Grade bands</th><th>Status</th><th></th></tr></thead><tbody>';
            foreach ($subs as $s) {
                $scale = implode(' · ', array_map(fn($x) => $x[0] . '≥' . $x[1], json_decode((string)$s['scale'], true) ?: []));
                $b .= '<tr><td><b>' . e($s['name']) . '</b>' . ((int)$s['rtl'] ? ' ' . badge('RTL', 'info') : '') . '</td><td class="muted">' . e($s['code']) . '</td><td>' . e($s['pass_mark']) . '%</td><td class="muted small">' . e($scale) . '</td><td>' . ((int)$s['active'] ? badge('Active', 'ok') : badge('Hidden', 'info')) . '</td><td class="actions-cell"><a class="btn sm" href="' . u('admin/subjects', ['a' => 'edit', 'id' => $s['id']]) . '">' . icon('edit', 14) . ' Edit</a><a class="btn sm ghost" href="' . act('admin/subjects', ['a' => 'toggle', 'id' => $s['id']]) . '">' . ((int)$s['active'] ? 'Hide' : 'Show') . '</a></td></tr>';
            }
            $b .= '</tbody></table></div>';
        }
        $b .= '</div>';
    }
}

/* ---------------- audit ---------------- */
if ($sub === 'audit') {
    $b .= '<div class="card"><div class="cardhead"><h2>Activity log</h2><span class="muted small">Latest 200 events</span></div><div class="tablewrap"><table><thead><tr><th>When</th><th>User</th><th>Action</th><th>Details</th></tr></thead><tbody>';
    $rows = all('SELECT a.*,u.name FROM audit a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 200');
    foreach ($rows as $x) {
        $b .= '<tr><td class="muted small">' . e(date('d M Y, H:i', strtotime($x['at']))) . '</td><td>' . e($x['name'] ?: 'System') . '</td><td>' . badge($x['action'], 'info') . '</td><td class="muted small">' . e($x['meta']) . '</td></tr>';
    }
    if (!$rows) $b .= '<tr><td colspan="4" class="muted">No activity yet.</td></tr>';
    $b .= '</tbody></table></div></div>';
}

page($sub === 'settings' ? 'Branding & AI' : ucfirst($sub), $b);
