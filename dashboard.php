<?php
declare(strict_types=1);
$u = user();
$r = role();
$term = current_term();
$b = '';

if ($r === 'admin') {
    $students = (int)val("SELECT COUNT(*) FROM users WHERE role='student' AND active=1");
    $exams = (int)val('SELECT COUNT(*) FROM exams WHERE active=1');
    $subs = (int)val("SELECT COUNT(*) FROM attempts WHERE status='submitted'");
    $due = (float)val("SELECT COALESCE(SUM(i.amount - COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id=i.id),0)),0) FROM invoices i WHERE i.status!='paid'");
    $claims = pending_claims_count();
    $b .= '<div class="stats">' . statbox('Active students', $students, 'across all programs', 'users') . statbox('Live exams', $exams, 'CBT ready', 'file-text') . statbox('Submissions', $subs, 'auto-graded', 'check-circle') . statbox('Awaiting verification', $claims, 'payment claims', 'shield') . statbox('Outstanding', money($due), 'unpaid invoices', 'wallet') . '</div>';
    $b .= '<div class="grid two">';
    $b .= '<div class="card"><div class="cardhead"><h2>Recent submissions</h2><a class="btn sm" href="' . u('scores') . '">Score sheets</a></div><div class="tablewrap"><table><thead><tr><th>Student</th><th>Exam</th><th>Score</th><th>When</th></tr></thead><tbody>';
    $recent = all("SELECT a.*,e.title,s.name subject,u.name FROM attempts a JOIN exams e ON e.id=a.exam_id JOIN subjects s ON s.id=e.subject_id JOIN users u ON u.id=a.student_id WHERE a.status='submitted' ORDER BY a.submitted DESC LIMIT 6");
    foreach ($recent as $a) {
        $pct = $a['maxscore'] > 0 ? round($a['score'] * 100 / $a['maxscore']) : 0;
        $b .= '<tr><td>' . e($a['name']) . '</td><td>' . e($a['title']) . '<div class="muted">' . e($a['subject']) . '</div></td><td>' . badge($pct . '%', $pct >= 50 ? 'ok' : 'bad') . '</td><td class="muted">' . e(date('d M H:i', strtotime($a['submitted']))) . '</td></tr>';
    }
    if (!$recent) $b .= '<tr><td colspan="4" class="muted">No submissions yet.</td></tr>';
    $b .= '</tbody></table></div></div>';
    $b .= '<div class="card"><div class="cardhead"><h2>Invoices & balances</h2><a class="btn sm" href="' . u('payments') . '">Manage</a></div><div class="tablewrap"><table><thead><tr><th>Student</th><th>Amount</th><th>Status</th></tr></thead><tbody>';
    foreach (all("SELECT i.*,u.name FROM invoices i JOIN users u ON u.id=i.student_id ORDER BY i.created DESC LIMIT 6") as $i) {
        $st = invoice_status($i);
        $b .= '<tr><td>' . e($i['name']) . '<div class="muted">' . e($i['term']) . '</div></td><td>' . e(money($i['amount'], $i['currency'])) . '</td><td>' . status_badge($st) . '</td></tr>';
    }
    $b .= '</tbody></table></div></div></div>';
    if ($claims > 0) {
        $b .= '<div class="flash warnflash">' . icon('shield', 17) . '<span><b>' . $claims . '</b> parent payment claim' . ($claims === 1 ? '' : 's') . ' awaiting manual verification. <a href="' . u('payments') . '">Review now →</a></span></div>';
    }
    $b .= '<div class="card"><div class="cardhead"><h2>Quick actions</h2></div><div class="quick">';
    foreach ([['admin/users', 'Add or import users', 'user-plus'], ['exams', 'Build an exam', 'file-text'], ['reports', 'Design reports', 'layout'], ['admin/settings', 'Branding & AI', 'palette'], ['payments', 'Verify payments', 'shield-check'], ['migrate', 'Backup & updates', 'database']] as $q) {
        $b .= '<a class="quickcard" href="' . u($q[0]) . '"><span class="qico">' . icon($q[2], 19) . '</span><span>' . e($q[1]) . '</span>' . icon('chevron-right', 15, 'qarrow') . '</a>';
    }
    $b .= '</div></div>';
}

if ($r === 'staff') {
    $ids = assigned_students((int)$u['id']);
    $studs = scope_students();
    $exams = (int)val('SELECT COUNT(*) FROM exams WHERE active=1');
    $recent = $ids ? all("SELECT COUNT(*) c FROM attempts WHERE status='submitted' AND student_id IN (" . implode(',', array_map('intval', $ids)) . ')') : [['c' => 0]];
    $claims = (int)val("SELECT COUNT(*) FROM payment_claims WHERE status='pending' AND student_id IN (" . ($ids ? implode(',', array_map('intval', $ids)) : '0') . ")");
    $b .= '<div class="stats">' . statbox('Assigned students', count($studs), 'your caseload', 'users') . statbox('Live exams', $exams, 'all subjects', 'file-text') . statbox('Recent submissions', $recent[0]['c'], 'auto-graded', 'check-circle') . ($claims ? statbox('Payment claims', $claims, 'awaiting verification', 'shield') : '') . '</div>';
    $b .= '<div class="grid two"><div class="card"><div class="cardhead"><h2>My students</h2><a class="btn sm" href="' . u('scores') . '">Score sheets</a></div>';
    if (!$studs) $b .= empty_state('users', 'No students assigned yet', 'Ask an admin to assign students to you.');
    else {
        $b .= '<div class="list">';
        foreach ($studs as $s) {
            $rows = report_rows((int)$s['id'], $term); $avg = report_average($rows);
            $b .= '<a class="listrow" href="' . u('scores', ['student' => $s['id'], 'term' => $term]) . '"><span class="av">' . e(mb_substr($s['name'], 0, 1)) . '</span><span><b>' . e($s['name']) . '</b><small>' . e($s['email']) . '</small></span><span class="right">' . ($avg !== null ? badge($avg . '%', $avg >= 50 ? 'ok' : 'warn') : '<span class="muted">No scores</span>') . '</span></a>';
        }
        $b .= '</div>';
    }
    $b .= '</div><div class="card"><div class="cardhead"><h2>Exams to manage</h2><a class="btn sm" href="' . u('exams') . '">Open</a></div>';
    $ex = all('SELECT e.*,s.name subject FROM exams e JOIN subjects s ON s.id=e.subject_id ORDER BY e.created DESC LIMIT 6');
    if (!$ex) $b .= empty_state('file-text', 'No exams yet', 'Create one from Exams & CBT.');
    else { $b .= '<div class="list">'; foreach ($ex as $x) { $mode = exam_mode($x); $b .= '<a class="listrow" href="' . u('exams', ['a' => 'edit', 'id' => $x['id']]) . '"><span class="ico">' . icon($mode['icon'], 17) . '</span><span><b>' . e($x['title']) . '</b><small>' . e($x['subject']) . ' · ' . e($x['term']) . ' · ' . e($mode['label']) . '</small></span><span class="right">' . ((int)$x['active'] ? badge('Live', 'ok') : badge('Draft', 'info')) . '</span></a>'; } $b .= '</div>'; }
    $b .= '</div></div>';
}

if ($r === 'student') {
    $sid = (int)$u['id'];
    $rows = report_rows($sid, $term); $avg = report_average($rows);
    $due = student_balance($sid);
    $open = all("SELECT e.*,s.name subject,(SELECT COUNT(*) FROM attempts a WHERE a.exam_id=e.id AND a.student_id=? AND a.status='submitted') used FROM exams e JOIN subjects s ON s.id=e.subject_id WHERE e.active=1 AND (e.opens='' OR e.opens IS NULL OR e.opens<=?) AND (e.closes='' OR e.closes IS NULL OR e.closes>=?) ORDER BY e.closes", [$sid, now(), now()]);
    $b .= '<div class="hero"><div><span class="pill">' . e($term) . '</span><h2>' . e(setting('welcome')) . '</h2><p class="muted">' . e($u['name']) . ' · ' . e(role_label()) . '</p></div><div class="heroavg"><b>' . ($avg ?? '—') . '</b><span>term average</span></div></div>';
    if (setting('restrict_overdue') === '1' && has_overdue($sid)) $b .= '<div class="flash bad">' . icon('alert', 17) . '<span>Your account has an overdue balance of ' . e(money($due)) . '. Some features may be restricted until it is cleared.</span></div>';
    $b .= '<div class="stats">' . statbox('Available exams', count($open), 'open now', 'file-text') . statbox('Term average', $avg !== null ? $avg . '%' : '—', $term, 'trending-up') . statbox('Outstanding fees', money($due), 'balance due', 'wallet') . '</div>';
    $b .= '<div class="card"><div class="cardhead"><h2>Upcoming & available tests</h2><a class="btn sm" href="' . u('portal/exams') . '">All exams</a></div>';
    if (!$open) $b .= empty_state('file-text', 'No exams open right now', 'Check back soon — your tutor will publish the next test here.');
    else {
        $b .= '<div class="list">';
        foreach ($open as $x) {
            $unlimited = (int)$x['attempts'] === 0;
            $left = $unlimited ? 999 : max(0, (int)$x['attempts'] - (int)$x['used']);
            $mode = exam_mode($x);
            $b .= '<div class="listrow"><span class="ico">' . icon($mode['icon'], 18) . '</span><span><b>' . e($x['title']) . '</b><small>' . exam_mode_badge($x) . ' ' . e($x['subject']) . ' · ' . (exam_untimed($x) ? 'Untimed' : (int)$x['duration'] . ' min') . ' · closes ' . e(date('d M, H:i', strtotime($x['closes']))) . '</small></span><span class="right">' . ($left > 0 && !(setting('restrict_overdue') === '1' && has_overdue($sid)) ? '<a class="btn sm primary" href="' . act('cbt', ['a' => 'start', 'exam' => $x['id']]) . '">Start</a>' : badge('Unavailable', 'bad')) . '</span></div>';
        }
        $b .= '</div>';
    }
    $b .= '</div>';
    $b .= '<div class="grid two"><div class="card"><div class="cardhead"><h2>Recent results</h2><a class="btn sm" href="' . u('portal/report') . '">Report</a></div>';
    $res = all("SELECT a.*,e.title,e.pass_mark,e.feedback,e.closes,e.mode,s.name subject FROM attempts a JOIN exams e ON e.id=a.exam_id JOIN subjects s ON s.id=e.subject_id WHERE a.student_id=? AND a.status='submitted' ORDER BY a.submitted DESC LIMIT 5", [$sid]);
    if (!$res) $b .= empty_state('bar-chart', 'No results yet', 'Completed exams will show here.');
    else { $b .= '<div class="list">'; foreach ($res as $x) { $pct = $x['maxscore'] > 0 ? round($x['score'] * 100 / $x['maxscore']) : 0; $released = exam_released($x, $x); $b .= '<a class="listrow" href="' . u('cbt', ['a' => 'result', 'id' => $x['id']]) . '"><span class="ico">' . icon('check-circle', 17) . '</span><span><b>' . e($x['title']) . '</b><small>' . e($x['subject']) . ' · ' . e(date('d M', strtotime($x['submitted']))) . '</small></span><span class="right">' . ($released ? badge($pct . '%', $pct >= 50 ? 'ok' : 'bad') : badge('Pending', 'warn')) . '</span></a>'; } $b .= '</div>'; }
    $b .= '</div><div class="card"><div class="cardhead"><h2>Fees</h2><a class="btn sm" href="' . u('portal/payments') . '">Receipts</a></div>';
    $invs = all('SELECT * FROM invoices WHERE student_id=? ORDER BY created DESC LIMIT 4', [$sid]);
    if (!$invs) $b .= empty_state('wallet', 'No invoices', 'Fees will appear here when they are assigned.');
    else {
        $b .= '<div class="list">';
        foreach ($invs as $i) {
            $pending = (int)val("SELECT COUNT(*) FROM payment_claims WHERE invoice_id=? AND status='pending'", [$i['id']]);
            $b .= '<a class="listrow" href="' . u('portal/payments', ['claim' => $i['id']]) . '"><span class="ico">' . icon('receipt', 17) . '</span><span><b>' . e(money($i['amount'], $i['currency'])) . '</b><small>' . e($i['term']) . ' · due ' . e($i['due']) . ($pending ? ' · claim verifying' : '') . '</small></span><span class="right">' . status_badge(invoice_status($i)) . '</span></a>';
        }
        $b .= '</div>';
    }
    $b .= '</div></div>';
}

if ($r === 'parent') {
    $kids = children((int)$u['id']);
    $totalClaims = pending_claims_count();
    $b .= '<div class="hero"><div><span class="pill">Parent portal</span><h2>' . e(setting('welcome')) . '</h2><p class="muted">Monitoring ' . count($kids) . ' linked student' . (count($kids) === 1 ? '' : 's') . '.</p></div></div>';
    if (!$kids) $b .= '<div class="card">' . empty_state('users', 'No student accounts linked', 'Contact the administrator to link your child’s account.') . '</div>';
    foreach ($kids as $k) {
        $rows = report_rows((int)$k['id'], $term); $avg = report_average($rows);
        $pending = pending_claims_count((int)$k['id']);
        $b .= '<div class="card"><div class="cardhead"><h2>' . e($k['name']) . '</h2><div class="row">' . ($pending ? badge($pending . ' payment verifying', 'warn') : '') . status_badge(student_balance((int)$k['id']) > 0 ? 'pending' : 'paid') . '</div></div>';
        $b .= '<div class="stats">' . statbox('Term average', $avg !== null ? $avg . '%' : '—', $term, 'trending-up') . statbox('Subjects', count($rows), 'with scores', 'book') . statbox('Balance', money(student_balance((int)$k['id'])), 'outstanding', 'wallet') . '</div>';
        $b .= '<div class="actions"><a class="btn sm" href="' . u('portal/report', ['child' => $k['id'], 'term' => $term]) . '">' . icon('layout', 14) . ' Report sheet</a><a class="btn sm" href="' . u('portal/payments', ['child' => $k['id']]) . '">' . icon('wallet', 14) . ' Invoices & payments</a><a class="btn sm" href="' . u('portal/exams', ['child' => $k['id']]) . '">' . icon('file-text', 14) . ' Exams</a></div>';
        $b .= '</div>';
    }
    $b .= '<div class="card"><div class="cardhead"><h2>How payments work</h2></div><div class="stack"><div class="hint">' . e(setting('payment_instructions')) . '</div></div></div>';
}

page('Dashboard', $b);
