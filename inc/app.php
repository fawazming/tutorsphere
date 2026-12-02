<?php
declare(strict_types=1);

require_once __DIR__ . '/icons.php';
require_once __DIR__ . '/ai.php';
require_once __DIR__ . '/report.php';

/* ---------- basics ---------- */
function e($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function safe_color($v, string $default): string { return is_string($v) && preg_match('/^#[0-9a-f]{6}$/i', $v) ? strtolower($v) : $default; }
function u(string $r, array $q = []): string { return '?r=' . rawurlencode($r) . ($q ? '&' . http_build_query($q) : ''); }
function act(string $r, array $q = []): string { return u($r, $q + ['_t' => csrf()]); }
function redirect(string $r, array $q = []): never { header('Location: ' . u($r, $q)); exit; }
function post(string $k, string $d = ''): string { return trim((string)($_POST[$k] ?? $d)); }
function get(string $k, string $d = ''): string { return trim((string)($_GET[$k] ?? $d)); }
function now(): string { return date('Y-m-d H:i:s'); }
function money($a, ?string $c = null): string { return ($c ?: setting('currency', 'USD')) . ' ' . number_format((float)$a, 2); }
function json_out($d): never { header('Content-Type: application/json'); header('Cache-Control: no-store'); echo json_encode($d); exit; }
function flash(?string $m = null, string $t = 'ok'): ?array {
    if ($m === null) { $f = $_SESSION['flash'] ?? null; unset($_SESSION['flash']); return $f; }
    $_SESSION['flash'] = [$m, $t]; return null;
}
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function csrf_field(): string { return '<input type="hidden" name="_t" value="' . csrf() . '">'; }
function csrf_check(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') return;
    $given = (string)($_POST['_t'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if (!hash_equals(csrf(), $given)) { http_response_code(419); exit('Session expired. Go back and try again.'); }
}

/** Safe upload helper. Returns a relative path or null. */
function upload_file(string $field, array $mimes = [], int $maxBytes = 5242880): ?string {
    if (empty($_FILES[$field]['tmp_name']) || ($_FILES[$field]['error'] ?? 1)) return null;
    $f = $_FILES[$field];
    if ((int)$f['size'] > $maxBytes) return null;
    $mime = mime_content_type($f['tmp_name']) ?: '';
    $map = $mimes ?: ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];
    $ext = $map[$mime] ?? null;
    if (!$ext) return null;
    if (str_starts_with($mime, 'image/') && !@getimagesize($f['tmp_name'])) return null;
    $dir = BASE . '/assets/uploads';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = 'f_' . bin2hex(random_bytes(6)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) return null;
    return 'assets/uploads/' . $name;
}

/** Private upload (payment proofs). Stored under storage/ which is web-blocked. */
function upload_private(string $field, array $mimes, int $maxBytes = 4194304): ?string {
    if (empty($_FILES[$field]['tmp_name']) || ($_FILES[$field]['error'] ?? 1)) return null;
    $f = $_FILES[$field];
    if ((int)$f['size'] > $maxBytes) return null;
    $mime = mime_content_type($f['tmp_name']) ?: '';
    $ext = $mimes[$mime] ?? null;
    if (!$ext) return null;
    if (str_starts_with($mime, 'image/') && !@getimagesize($f['tmp_name'])) return null;
    $dir = BASE . '/storage/proofs';
    if (!is_dir($dir)) mkdir($dir, 0775, true);
    $name = 'proof_' . bin2hex(random_bytes(10)) . '.' . $ext;
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) return null;
    return $name;
}

function send_private_proof(string $name): never {
    if (!preg_match('/^[A-Za-z0-9._-]+$/', $name)) { http_response_code(404); exit('Not found'); }
    $path = STORAGE . '/proofs/' . $name;
    if (!is_file($path)) { http_response_code(404); exit('Not found'); }
    $mime = mime_content_type($path) ?: 'application/octet-stream';
    header('Content-Type: ' . $mime);
    header('Content-Disposition: inline; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($path);
    exit;
}

/* ---------- settings ---------- */
function setting(string $k, $d = null) {
    if (!isset($GLOBALS['__settings'])) {
        $GLOBALS['__settings'] = [];
        foreach (all('SELECT k,v FROM settings') as $r) $GLOBALS['__settings'][$r['k']] = $r['v'];
    }
    return array_key_exists($k, $GLOBALS['__settings']) ? $GLOBALS['__settings'][$k] : $d;
}
function set_setting(string $k, $v): void {
    q('DELETE FROM settings WHERE k=?', [$k]);
    ins('settings', ['k' => $k, 'v' => (string)$v]);
    unset($GLOBALS['__settings']);
}

/* ---------- auth / rbac ---------- */
function user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    if (empty($_SESSION['uid'])) return $u = null;
    return $u = one('SELECT * FROM users WHERE id=? AND active=1', [$_SESSION['uid']]);
}
function login_user(array $u): void {
    session_regenerate_id(true);
    $_SESSION['uid'] = (int)$u['id'];
    $_SESSION['csrf'] = bin2hex(random_bytes(16));
    $GLOBALS['__u'] = null;
}
function require_login(): void { if (!user()) redirect('login'); }
function role(): string { return user()['role'] ?? ''; }
function role_label(?string $r = null): string {
    return ucfirst($r ?? role());
}
function can(string $p): bool {
    $u = user(); if (!$u) return false;
    if ($u['role'] === 'admin') return true;
    if ($u['role'] !== 'staff') return false;
    $perms = json_decode((string)$u['perms'], true) ?: [];
    return in_array($p, $perms, true);
}
function require_perm(string $p): void {
    if (can($p)) return;
    http_response_code(403);
    page('Forbidden', '<div class="card"><div class="empty">' . icon('shield', 28) . '<h2>Access denied</h2><p class="muted">You do not have permission for this action.</p><a class="btn" href="' . u('dashboard') . '">Back to dashboard</a></div></div>');
    exit;
}
function audit(string $action, $meta = ''): void {
    try { ins('audit', ['user_id' => user()['id'] ?? 0, 'action' => $action, 'meta' => is_array($meta) ? json_encode($meta) : (string)$meta, 'at' => now()]); } catch (Throwable $e) {}
}
function assigned_students(int $staff): array { return array_column(all('SELECT student_id FROM staff_students WHERE staff_id=?', [$staff]), 'student_id'); }
function children(int $parent): array { return all('SELECT u.* FROM users u JOIN links l ON l.student_id=u.id WHERE l.parent_id=? ORDER BY u.name', [$parent]); }
function can_view_student(int $sid): bool {
    $u = user(); if (!$u) return false;
    if ($u['role'] === 'admin') return true;
    if ($u['role'] === 'student') return (int)$u['id'] === $sid;
    if ($u['role'] === 'parent') return (bool)val('SELECT 1 FROM links WHERE parent_id=? AND student_id=?', [$u['id'], $sid]);
    if ($u['role'] === 'staff') {
        if (can('all_students')) return true;
        return can('students') && in_array($sid, assigned_students((int)$u['id']));
    }
    return false;
}
function scope_students(): array {
    $u = user();
    if (!$u) return [];
    if ($u['role'] === 'admin') return all("SELECT * FROM users WHERE role='student' ORDER BY name");
    if ($u['role'] === 'staff') {
        if (can('all_students')) return all("SELECT * FROM users WHERE role='student' ORDER BY name");
        if (!can('students')) return [];
        $ids = assigned_students((int)$u['id']);
        if (!$ids) return [];
        return all("SELECT * FROM users WHERE role='student' AND id IN (" . implode(',', array_map('intval', $ids)) . ") ORDER BY name");
    }
    if ($u['role'] === 'parent') return children((int)$u['id']);
    return (int)$u['id'] ? [one('SELECT * FROM users WHERE id=?', [$u['id']])] : [];
}

/* ---------- grading ---------- */
function norm($s): string { return mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)$s))); }
function is_answer_correct(array $q, $a): bool {
    $correct = (string)$q['answer'];
    if ($q['type'] === 'multi') {
        $want = array_values(array_filter(array_map('trim', explode(',', $correct)), 'strlen'));
        $got = array_values(array_filter(array_map(fn($x) => trim((string)$x), is_array($a) ? $a : []), 'strlen'));
        sort($want); sort($got);
        return $want === $got;
    }
    if ($q['type'] === 'fill') {
        return in_array(norm($a), array_map('norm', explode('|', $correct)), true);
    }
    return norm($a) === norm($correct);
}
function grade_attempt(array $att, array $exam): array {
    $qs = all('SELECT * FROM questions WHERE exam_id=?', [$exam['id']]);
    $ans = json_decode((string)($att['answers'] ?? '{}'), true) ?: [];
    $score = 0.0; $max = 0.0;
    $penalty = max(0.0, (float)($exam['negative'] ?? 0));
    foreach ($qs as $q) {
        $max += (float)$q['points'];
        if (is_answer_correct($q, $ans[$q['id']] ?? null)) {
            $score += (float)$q['points'];
        } elseif ($penalty > 0 && ($q['type'] === 'single' || $q['type'] === 'multi' || $q['type'] === 'tf')) {
            $given = $ans[$q['id']] ?? null;
            if (is_array($given) ? (bool)array_filter($given) : trim((string)$given) !== '') $score -= (float)$q['points'] * $penalty;
        }
    }
    return [round(max(0.0, $score), 2), round($max, 2)];
}
function grade_for(?float $pct, ?string $scaleJson): string {
    if ($pct === null) return '—';
    $scale = json_decode((string)$scaleJson, true) ?: [['A', 75], ['B', 65], ['C', 55], ['D', 45], ['F', 0]];
    foreach ($scale as $band) if ($pct >= (float)$band[1]) return (string)$band[0];
    return 'F';
}
function terms(): array {
    $t = array_unique(array_merge(
        array_column(all('SELECT DISTINCT term FROM exams'), 'term'),
        array_column(all('SELECT DISTINCT term FROM assessments'), 'term')
    ));
    $t = array_values(array_filter($t));
    sort($t);
    return $t ?: [date('Y') . '-Term1'];
}
function current_term(): string { return get('term') ?: setting('active_term', terms()[0]); }

function report_rows(int $sid, string $term): array {
    $rows = []; $ew = (float)setting('exam_weight', 40);
    foreach (all('SELECT * FROM subjects WHERE active=1 ORDER BY name') as $s) {
        $sql = "SELECT AVG(a.score*100.0/NULLIF(a.maxscore,0)) p FROM attempts a JOIN exams e ON e.id=a.exam_id WHERE a.student_id=? AND e.subject_id=? AND e.term=? AND a.status='submitted' AND e.mode!='practice'";
        $params = [$sid, $s['id'], $term];
        if (!in_array(role(), ['admin', 'staff'], true)) {
            $sql .= " AND (a.released=1 OR e.feedback IN ('immediate','score') OR (e.feedback='after' AND (e.closes='' OR e.closes<=?)))";
            $params[] = now();
        }
        $ep = one($sql, $params);
        $exam = ($ep && $ep['p'] !== null) ? round((float)$ep['p'], 1) : null;
        $ap = one('SELECT SUM(score*100.0/NULLIF(max,0)*weight) sw, SUM(weight) tw FROM assessments WHERE student_id=? AND subject_id=? AND term=?', [$sid, $s['id'], $term]);
        $assess = ($ap && (float)$ap['tw'] > 0) ? round((float)$ap['sw'] / (float)$ap['tw'], 1) : null;
        if ($exam === null && $assess === null) continue;
        $total = ($exam === null) ? $assess : (($assess === null) ? $exam : round($exam * $ew / 100 + $assess * (100 - $ew) / 100, 1));
        $rem = one('SELECT body FROM remarks WHERE student_id=? AND subject_id=? AND term=?', [$sid, $s['id'], $term]);
        $rows[] = ['subject' => $s, 'exam' => $exam, 'assess' => $assess, 'total' => $total, 'grade' => grade_for($total, $s['scale']), 'remark' => $rem['body'] ?? ''];
    }
    return $rows;
}
function report_average(array $rows): ?float {
    if (!$rows) return null;
    $totals = array_filter(array_column($rows, 'total'), fn($v) => $v !== null);
    if (!$totals) return null;
    return round(array_sum($totals) / count($totals), 1);
}
function student_balance(int $sid): float {
    return (float)val("SELECT COALESCE(SUM(i.amount - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id=i.id),0)),0) FROM invoices i WHERE i.student_id=? AND i.status!='paid'", [$sid]);
}
function has_overdue(int $sid): bool {
    return (float)val("SELECT COALESCE(SUM(i.amount - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id=i.id),0)),0) FROM invoices i WHERE i.student_id=? AND i.status!='paid' AND i.due < ?", [$sid, date('Y-m-d')]) > 0;
}

/* ---------- CBT modes ---------- */
function exam_modes(): array {
    return [
        'exam' => ['label' => 'Timed exam', 'icon' => 'clock', 'desc' => 'Formal assessment with a countdown, limited attempts and released results.'],
        'practice' => ['label' => 'Practice', 'icon' => 'brain', 'desc' => 'Low-pressure practice with an optional timer, unlimited tries and instant feedback.'],
        'mock' => ['label' => 'Mock test', 'icon' => 'target', 'desc' => 'Exam simulation. Results are held until the exam window closes.'],
        'assignment' => ['label' => 'Take-home', 'icon' => 'file-text', 'desc' => 'Open-window assignment. Students can work without a running clock.'],
    ];
}
function exam_mode(array $e): array {
    $m = (string)($e['mode'] ?? 'exam');
    return exam_modes()[$m] ?? exam_modes()['exam'];
}
function exam_closed(array $e): bool {
    return empty($e['closes']) || (string)$e['closes'] <= now();
}
function exam_untimed(array $e): bool { return (int)($e['duration'] ?? 0) <= 0; }
function exam_released(array $e, ?array $att = null): bool {
    if (in_array(role(), ['admin', 'staff'], true)) return true;
    if ($att !== null && (int)($att['released'] ?? 0) === 1) return true;
    return match ((string)($e['feedback'] ?? 'after')) {
        'immediate' => true,
        'after' => exam_closed($e),
        'score' => true,
        default => false,
    };
}
function exam_review_visible(array $e, ?array $att = null): bool {
    if (in_array(role(), ['admin', 'staff'], true)) return true;
    if ((string)($e['feedback'] ?? 'after') === 'score') return false;
    return (int)($e['show_review'] ?? 1) === 1 && exam_released($e, $att);
}
function exam_mode_badge(array $e): string {
    $m = exam_mode($e);
    return '<span class="badge brand">' . icon($m['icon'], 12) . e($m['label']) . '</span>';
}

/* ---------- payments (manual verification) ---------- */
function payment_methods(): array {
    $list = array_map('trim', explode(',', (string)setting('payment_methods', 'Bank transfer,Cash,Mobile money,Wise,Zelle,Other')));
    return array_values(array_filter($list)) ?: ['Bank transfer', 'Cash', 'Mobile money', 'Other'];
}
function pending_claims_count(?int $studentId = null): int {
    if ($studentId !== null) return (int)val("SELECT COUNT(*) FROM payment_claims WHERE status='pending' AND student_id=?", [$studentId]);
    return (int)val("SELECT COUNT(*) FROM payment_claims WHERE status='pending'");
}
function claim_status_badge(string $s): string {
    return status_badge($s === 'pending' ? 'awaiting_verification' : $s);
}
function apply_invoice_status(int $invoiceId): string {
    $inv = one('SELECT * FROM invoices WHERE id=?', [$invoiceId]);
    if (!$inv) return 'pending';
    $paid = (float)val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=?', [$invoiceId]);
    $status = $paid >= (float)$inv['amount'] ? 'paid' : ($paid > 0 ? 'partial' : 'pending');
    upd('invoices', ['status' => $status], 'id=?', [$invoiceId]);
    return $status;
}

/* ---------- UI atoms ---------- */
function statbox($label, $value, $sub = '', string $iconName = ''): string {
    return '<div class="stat">' . ($iconName ? '<span class="stico">' . icon($iconName, 18) . '</span>' : '')
        . '<div class="stbody"><span>' . e($label) . '</span><b>' . e($value) . '</b>' . ($sub ? '<small>' . e($sub) . '</small>' : '') . '</div></div>';
}
function badge($text, $cls = ''): string { return '<span class="badge ' . e($cls) . '">' . e($text) . '</span>'; }
function status_badge(string $s): string {
    $map = [
        'paid' => 'ok', 'partial' => 'warn', 'pending' => 'info', 'overdue' => 'bad',
        'submitted' => 'ok', 'in_progress' => 'info', 'verified' => 'ok', 'rejected' => 'bad',
        'awaiting_verification' => 'warn', 'practice' => 'brand',
    ];
    $label = $s === 'awaiting_verification' ? 'Awaiting verification' : ucfirst(str_replace('_', ' ', $s));
    return badge($label, $map[$s] ?? '');
}
function invoice_status(array $inv): string {
    if ($inv['status'] === 'paid') return 'paid';
    if ($inv['due'] && $inv['due'] < date('Y-m-d')) return 'overdue';
    return $inv['status'];
}
function empty_state(string $iconName, string $title, string $text = ''): string {
    return '<div class="empty">' . icon($iconName, 28) . '<h2>' . e($title) . '</h2>' . ($text ? '<p class="muted">' . e($text) . '</p>' : '') . '</div>';
}

/* ---------- layout ---------- */
function nav_items(): array {
    $r = role();
    if ($r === 'admin') return [
        ['dashboard', 'Dashboard', 'dashboard'],
        ['admin/users', 'Users', 'users'],
        ['admin/subjects', 'Subjects', 'book'],
        ['exams', 'Exams & CBT', 'file-text'],
        ['reports', 'Report Designer', 'layout'],
        ['scores', 'Score Sheets', 'bar-chart'],
        ['payments', 'Payments', 'wallet'],
        ['admin/settings', 'Branding & AI', 'palette'],
        ['migrate', 'Database & Updates', 'database'],
        ['admin/audit', 'Audit Log', 'history'],
    ];
    if ($r === 'staff') {
        $n = [['dashboard', 'Dashboard', 'dashboard']];
        if (can('exams')) $n[] = ['exams', 'Exams & CBT', 'file-text'];
        if (can('scores') || can('grade')) $n[] = ['scores', 'Score Sheets', 'bar-chart'];
        if (can('payments')) $n[] = ['payments', 'Payments', 'wallet'];
        $n[] = ['profile', 'Profile', 'settings'];
        return $n;
    }
    return [
        ['dashboard', 'Dashboard', 'dashboard'],
        ['portal/exams', 'My Exams', 'file-text'],
        ['portal/report', 'Report Sheet', 'layout'],
        ['portal/payments', 'Fees & Receipts', 'wallet'],
        ['profile', 'Profile', 'settings'],
    ];
}

function page(string $title, string $body, array $o = []): void {
    $layout = $o['layout'] ?? 'app';
    $u = user();
    $brand = setting('brand', 'Tutor Sphere');
    $logo = setting('logo', '');
    $active = get('r', 'dashboard');
    $nav = $layout === 'app' ? nav_items() : [];
    $flash = flash();
    $css = ':root{--p:' . safe_color(setting('primary'), '#4f46e5') . ';--s:' . safe_color(setting('secondary'), '#0ea5e9') . ';--a:' . safe_color(setting('accent'), '#f59e0b') . '}';
    if (!empty($o['print_css'])) $css .= $o['print_css'];
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<meta name="theme-color" content="' . e(setting('primary', '#4f46e5')) . '">';
    echo '<meta name="generator" content="TutorSphere ' . e(app_version()) . '">';
    echo '<title>' . e($title) . ' · ' . e($brand) . '</title>';
    if (setting('favicon')) echo '<link rel="icon" href="' . e(setting('favicon')) . '">';
    $assetCss = app_version() . '.' . (@filemtime(BASE . '/assets/style.css') ?: 0);
    $assetJs = app_version() . '.' . (@filemtime(BASE . '/assets/app.js') ?: 0);
    echo '<style>' . $css . '</style><link rel="stylesheet" href="assets/style.css?v=' . e($assetCss) . '"></head><body class="' . ($layout === 'auth' ? 'auth' : '') . '">';
    echo '<a class="skiplink" href="#main">Skip to content</a>';
    if ($layout === 'auth') {
        echo '<div class="authwrap"><div class="authcard"><div class="authbrand">';
        echo $logo ? '<img src="' . e($logo) . '" alt="">' : '<span class="mark">' . icon('graduation', 26) . '</span>';
        echo '<h1>' . e($brand) . '</h1><p>' . e(setting('tagline')) . '</p></div>' . $body . '</div></div>';
    } elseif ($layout === 'bare') {
        echo '<header class="baretop"><a class="brand mini" href="' . u('dashboard') . '">';
        echo $logo ? '<img src="' . e($logo) . '" alt="">' : '<span class="mark">' . icon('graduation', 17) . '</span>';
        echo '<b>' . e($brand) . '</b></a><div class="who"><span class="av sm">' . e(mb_substr($u['name'] ?? '?', 0, 1)) . '</span><span class="hide-sm">' . e($u['name'] ?? '') . '</span></div></header><main class="baremain" id="main">' . $body . '</main>';
    } else {
        echo '<div class="app" id="app"><div class="overlay" id="ov"></div><aside class="side" id="side">';
        echo '<div class="brand">' . ($logo ? '<img src="' . e($logo) . '" alt="">' : '<span class="mark">' . icon('graduation', 21) . '</span>') . '<div><b>' . e($brand) . '</b><small>' . e(setting('tagline')) . '</small></div></div>';
        echo '<nav aria-label="Main navigation">';
        foreach ($nav as $n) {
            $on = str_starts_with($active, $n[0]);
            $extra = '';
            if ($n[0] === 'payments' && role() === 'admin') {
                $pc = pending_claims_count();
                if ($pc > 0) $extra = '<em class="navcount">' . $pc . '</em>';
            }
            echo '<a class="' . ($on ? 'on' : '') . '" href="' . u($n[0]) . '"' . ($on ? ' aria-current="page"' : '') . '><i>' . icon($n[2], 18) . '</i><span>' . e($n[1]) . '</span>' . $extra . '</a>';
        }
        echo '</nav><div class="sidefoot"><a href="' . u('profile') . '"><span class="av">' . e(mb_substr($u['name'] ?? '?', 0, 1)) . '</span><span><b>' . e($u['name'] ?? '') . '</b><small>' . e(role_label()) . '</small></span></a><a class="out" href="' . u('logout') . '" title="Sign out" aria-label="Sign out">' . icon('log-out', 17) . '</a></div></aside>';
        echo '<div class="main"><header class="top"><button class="burger" id="burger" aria-label="Open menu" aria-expanded="false">' . icon('menu', 19) . '</button><h1>' . e($title) . '</h1><div class="who"><span class="av sm">' . e(mb_substr($u['name'] ?? '?', 0, 1)) . '</span><span class="hide-sm">' . e($u['name'] ?? '') . '</span></div></header><main class="content" id="main">';
        if ($flash) echo '<div class="flash ' . e($flash[1]) . '">' . ($flash[1] === 'bad' ? icon('alert', 17) : icon('check-circle', 17)) . '<span>' . e($flash[0]) . '</span></div>';
        echo $body . '</main><footer class="appfoot">' . e(setting('footer')) . '</footer></div></div>';
    }
    echo '<script src="assets/app.js?v=' . e($assetJs) . '"></script></body></html>';
}
