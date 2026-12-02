<?php
declare(strict_types=1);
$a = get('a', 'list');
$term = current_term();
$b = '';

/* ---------- printable report sheet (staff, student, parent) ---------- */
if ($a === 'report') {
    $sid = (int)get('student');
    if (role() === 'student') $sid = (int)user()['id'];
    if (!can_view_student($sid)) { http_response_code(403); exit('Access denied'); }
    $cfg = report_config((int)get('tpl') ?: null);
    $stu = one('SELECT * FROM users WHERE id=?', [$sid]);
    $tpls = all('SELECT id,name FROM report_templates ORDER BY is_default DESC,id');
    $b = '<div class="previewbar noprint"><div class="row">';
    $b .= '<a class="btn sm" href="' . u(in_array(role(), ['student', 'parent'], true) ? 'dashboard' : 'scores', in_array(role(), ['admin', 'staff'], true) ? ['student' => $sid, 'term' => $term] : []) . '">' . icon('arrow-left', 15) . ' Back</a>';
    if ($tpls) {
        $b .= '<label class="field inlinefield"><span>Template</span><select onchange="location.href=this.value">';
        foreach ($tpls as $t) $b .= '<option value="' . u('scores', ['a' => 'report', 'student' => $sid, 'term' => $term, 'tpl' => $t['id']]) . '"' . ((int)get('tpl') === (int)$t['id'] || (!get('tpl') && (int)val('SELECT is_default FROM report_templates WHERE id=?', [$t['id']])) ? ' selected' : '') . '>' . e($t['name']) . '</option>';
        $b .= '</select></label>';
    }
    $b .= '<span class="muted small">' . e($stu['name'] ?? '') . ' · ' . e($term) . '</span>';
    $b .= '</div><button class="btn sm primary" onclick="window.print()">' . icon('printer', 15) . ' Print / Save PDF</button></div>';
    $b .= render_report_sheet($sid, $term, $cfg);
    page('Report Sheet', $b, ['layout' => 'bare', 'print_css' => report_print_css($cfg)]);
    exit;
}

require_perm('scores');
$students = scope_students();
$sid = (int)get('student');

/* ---------- CSV export ---------- */
if ($a === 'export') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="scores-' . preg_replace('/[^A-Za-z0-9-]/', '_', $term) . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Student', 'Subject', 'CBT %', 'Assessments %', 'Total %', 'Grade', 'Remark'], ',', '"', '');
    foreach ($students as $s) {
        foreach (report_rows((int)$s['id'], $term) as $r) {
            fputcsv($out, [$s['name'], $r['subject']['name'], $r['exam'], $r['assess'], $r['total'], $r['grade'], $r['remark']], ',', '"', '');
        }
    }
    fclose($out);
    exit;
}

/* ---------- manual score override ---------- */
if ($a === 'override') {
    $att = one('SELECT a.*,e.title,e.term,u.name FROM attempts a JOIN exams e ON e.id=a.exam_id JOIN users u ON u.id=a.student_id WHERE a.id=?', [(int)get('id')]);
    if (!$att || !can_view_student((int)$att['student_id'])) redirect('scores');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $score = max(0, min((float)post('score'), (float)$att['maxscore']));
        upd('attempts', ['score' => $score], 'id=?', [$att['id']]);
        audit('score.override', ['attempt' => $att['id'], 'score' => $score]);
        flash('Attempt score overridden.');
        redirect('scores', ['student' => $att['student_id'], 'term' => $att['term']]);
    }
    $b .= '<div class="card"><div class="cardhead"><h2>Override score</h2><a class="btn sm" href="' . u('scores', ['student' => $att['student_id'], 'term' => $att['term']]) . '">' . icon('arrow-left', 14) . ' Back</a></div><form method="post" class="stack">' . csrf_field();
    $b .= '<p class="muted">' . e($att['name']) . ' · ' . e($att['title']) . ' · max ' . e($att['maxscore']) . ' points</p>';
    $b .= '<label class="field"><span>New score</span><input type="number" step="0.5" min="0" max="' . e($att['maxscore']) . '" name="score" value="' . e($att['score']) . '" required></label>';
    $b .= '<div class="actions"><button class="btn primary">' . icon('save', 15) . ' Save override</button></div></form></div>';
    page('Override score', $b);
    exit;
}

if ($a === 'release') {
    $att = one('SELECT * FROM attempts WHERE id=?', [(int)get('id')]);
    if (!$att || !can_view_student((int)$att['student_id'])) redirect('scores');
    upd('attempts', ['released' => 1], 'id=?', [$att['id']]);
    audit('result.release', ['attempt' => $att['id'], 'student' => $att['student_id']]);
    flash('Result released to the student and parent.');
    $exam = one('SELECT term FROM exams WHERE id=?', [$att['exam_id']]);
    redirect('scores', ['student' => $att['student_id'], 'term' => $exam['term'] ?? $term]);
}

/* ---------- mutations ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'add') {
    $d = ['student_id' => (int)post('student_id'), 'subject_id' => (int)post('subject_id'), 'term' => post('term', $term), 'name' => post('name'), 'weight' => max(0.1, (float)post('weight', '1')), 'score' => (float)post('score'), 'max' => max(0.1, (float)post('max', '100'))];
    if (!can_view_student($d['student_id'])) { flash('Student not available.', 'bad'); redirect('scores'); }
    ins('assessments', $d);
    audit('score.add', $d); flash('Assessment score added.');
    redirect('scores', ['student' => $d['student_id'], 'term' => $d['term']]);
}
if ($a === 'adel') {
    $x = one('SELECT * FROM assessments WHERE id=?', [(int)get('id')]);
    if ($x && can_view_student((int)$x['student_id'])) { del('assessments', 'id=?', [$x['id']]); audit('score.delete', ['id' => $x['id']]); }
    flash('Assessment removed.'); redirect('scores', ['student' => $x['student_id'] ?? 0, 'term' => $term]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'remark') {
    $sid2 = (int)post('student_id');
    if (!can_view_student($sid2)) redirect('scores');
    del('remarks', 'student_id=? AND term=?', [$sid2, $term]);
    if (($ov = post('overall')) !== '') ins('remarks', ['student_id' => $sid2, 'subject_id' => 0, 'term' => $term, 'body' => $ov, 'author' => user()['id']]);
    foreach ((array)($_POST['rem'] ?? []) as $subId => $body) if (trim((string)$body) !== '') ins('remarks', ['student_id' => $sid2, 'subject_id' => (int)$subId, 'term' => $term, 'body' => trim((string)$body), 'author' => user()['id']]);
    audit('score.remark', ['student' => $sid2, 'term' => $term]); flash('Report remarks saved.');
    redirect('scores', ['student' => $sid2, 'term' => $term]);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'remark_ai') {
    $sid2 = (int)post('student_id');
    if (!can_view_student($sid2)) redirect('scores');
    if (!ai_ready()) { flash(ai_unavailable_reason(), 'bad'); redirect('scores', ['student' => $sid2, 'term' => $term]); }
    $stu = one('SELECT name FROM users WHERE id=?', [$sid2]);
    $rows = report_rows($sid2, $term);
    try {
        $text = ai_remark([
            'student' => $stu['name'] ?? '',
            'term' => $term,
            'overall_average' => report_average($rows),
            'subjects' => array_map(fn($r) => ['subject' => $r['subject']['name'], 'cbt' => $r['exam'], 'assessments' => $r['assess'], 'total' => $r['total'], 'grade' => $r['grade']], $rows),
        ]);
        del('remarks', 'student_id=? AND subject_id=0 AND term=?', [$sid2, $term]);
        ins('remarks', ['student_id' => $sid2, 'subject_id' => 0, 'term' => $term, 'body' => $text, 'author' => user()['id']]);
        audit('score.remark_ai', ['student' => $sid2, 'term' => $term]);
        flash('Groq drafted an overall remark and saved it. Edit it if needed.');
    } catch (Throwable $ex) {
        flash('Groq could not draft the remark: ' . $ex->getMessage(), 'bad');
    }
    redirect('scores', ['student' => $sid2, 'term' => $term]);
}

/* ---------- student picker ---------- */
$b .= '<form class="filters" method="get"><input type="hidden" name="r" value="scores"><label class="field"><span>Student</span><select name="student" onchange="this.form.submit()"><option value="0">— select student —</option>';
foreach ($students as $s) $b .= '<option value="' . $s['id'] . '"' . ($sid === (int)$s['id'] ? ' selected' : '') . '>' . e($s['name']) . '</option>';
$b .= '</select></label><label class="field"><span>Term</span><select name="term" onchange="this.form.submit()">';
foreach (terms() as $t) $b .= '<option' . ($t === $term ? ' selected' : '') . '>' . e($t) . '</option>';
$b .= '</select></label><button class="btn sm">Apply</button><a class="btn sm" href="' . u('scores', ['a' => 'export', 'term' => $term]) . '">' . icon('download', 14) . ' Export CSV</a></form>';

if (!$sid) {
    $b .= '<div class="card"><div class="cardhead"><h2>Students</h2><span class="muted small">' . e($term) . '</span></div>';
    if (!$students) $b .= empty_state('users', 'No students assigned', 'Ask an administrator to assign students to your account.');
    else {
        $b .= '<div class="tablewrap"><table><thead><tr><th>Student</th><th>Subjects scored</th><th>Average</th><th>Balance</th><th></th></tr></thead><tbody>';
        foreach ($students as $s) {
            $rows = report_rows((int)$s['id'], $term); $avg = report_average($rows);
            $b .= '<tr><td><div class="person"><span class="av sm">' . e(mb_substr($s['name'], 0, 1)) . '</span>' . e($s['name']) . '</div></td><td>' . count($rows) . '</td><td>' . ($avg !== null ? badge($avg . '%', $avg >= 50 ? 'ok' : 'warn') : '—') . '</td><td>' . e(money(student_balance((int)$s['id']))) . '</td><td class="actions-cell"><a class="btn sm" href="' . u('scores', ['student' => $s['id'], 'term' => $term]) . '">Open sheet</a><a class="btn sm ghost" href="' . u('scores', ['a' => 'report', 'student' => $s['id'], 'term' => $term]) . '">' . icon('layout', 14) . ' Report</a></td></tr>';
        }
        $b .= '</tbody></table></div>';
    }
    $b .= '</div>';
    page('Score Sheets', $b);
    exit;
}

$stu = one('SELECT * FROM users WHERE id=?', [$sid]);
if (!$stu || !can_view_student($sid)) { flash('Student not available.', 'bad'); redirect('scores'); }
$rows = report_rows($sid, $term);
$avg = report_average($rows);
$overallRemark = one('SELECT body FROM remarks WHERE student_id=? AND subject_id=0 AND term=?', [$sid, $term]);

$b .= '<div class="card"><div class="cardhead"><div><h2>' . e($stu['name']) . '</h2><span class="muted small">' . e($term) . ' · ' . e($stu['email']) . '</span></div><div class="row"><a class="btn sm" href="' . u('scores', ['a' => 'report', 'student' => $sid, 'term' => $term]) . '">' . icon('layout', 15) . ' Report sheet</a><a class="btn sm primary" href="' . u('scores', ['a' => 'report', 'student' => $sid, 'term' => $term]) . '" target="_blank">' . icon('printer', 15) . ' Print</a></div></div>';
$b .= '<div class="stats">' . statbox('Average', $avg !== null ? $avg . '%' : '—', $term, 'trending-up') . statbox('Subjects', count($rows), 'with scores', 'book') . statbox('Balance', money(student_balance($sid)), 'outstanding', 'wallet') . '</div></div>';

$b .= '<div class="grid two"><div class="card"><div class="cardhead"><h2>Manual assessments</h2></div>';
if (!$rows) $b .= '<div class="hint pad">No subject scores yet. Add a manual assessment or send a CBT to this student.</div>';
$b .= '<div class="tablewrap"><table><thead><tr><th>Subject</th><th>Item</th><th>Weight</th><th>Score</th><th>%</th><th></th></tr></thead><tbody>';
$as = all('SELECT a.*,s.name subject FROM assessments a JOIN subjects s ON s.id=a.subject_id WHERE a.student_id=? AND a.term=? ORDER BY s.name,a.id', [$sid, $term]);
foreach ($as as $x) {
    $pct = (float)$x['max'] > 0 ? round((float)$x['score'] * 100 / (float)$x['max'], 1) : 0;
    $b .= '<tr><td>' . e($x['subject']) . '</td><td>' . e($x['name']) . '</td><td>' . e($x['weight']) . '</td><td>' . e($x['score']) . ' / ' . e($x['max']) . '</td><td>' . badge($pct . '%', $pct >= 50 ? 'ok' : 'warn') . '</td><td><a class="btn sm ghost" href="' . act('scores', ['a' => 'adel', 'id' => $x['id']]) . '" onclick="return confirm(\'Remove this score?\')" aria-label="Remove">' . icon('trash', 14) . '</a></td></tr>';
}
if (!$as) $b .= '<tr><td colspan="6" class="muted">No manual assessments yet.</td></tr>';
$b .= '</tbody></table></div><form method="post" action="' . u('scores', ['a' => 'add']) . '" class="stack pad">' . csrf_field();
$b .= '<input type="hidden" name="student_id" value="' . $sid . '"><input type="hidden" name="term" value="' . e($term) . '">';
$b .= '<div class="grid three"><label class="field"><span>Subject</span><select name="subject_id">';
foreach (all('SELECT * FROM subjects WHERE active=1 ORDER BY name') as $s) $b .= '<option value="' . $s['id'] . '">' . e($s['name']) . '</option>';
$b .= '</select></label><label class="field"><span>Assessment name</span><input name="name" placeholder="Homework 2" required></label><label class="field"><span>Weight</span><input type="number" step="0.1" name="weight" value="10"></label></div>';
$b .= '<div class="grid three"><label class="field"><span>Score</span><input type="number" step="0.1" name="score" required></label><label class="field"><span>Out of</span><input type="number" step="0.1" name="max" value="100"></label><button class="btn primary">' . icon('plus', 15) . ' Add score</button></div></form></div>';

$b .= '<div class="card"><div class="cardhead"><h2>CBT results</h2><span class="muted small">Practice attempts are excluded from the term average.</span></div><div class="tablewrap"><table><thead><tr><th>Exam</th><th>Mode</th><th>Subject</th><th>Score</th><th>%</th><th>Submitted</th><th></th></tr></thead><tbody>';
$at = all("SELECT a.*,e.title,e.mode,s.name subject FROM attempts a JOIN exams e ON e.id=a.exam_id JOIN subjects s ON s.id=e.subject_id WHERE a.student_id=? AND e.term=? AND a.status='submitted' ORDER BY a.submitted DESC", [$sid, $term]);
foreach ($at as $x) {
    $pct = (float)$x['maxscore'] > 0 ? round((float)$x['score'] * 100 / (float)$x['maxscore'], 1) : 0;
    $b .= '<tr><td>' . e($x['title']) . '</td><td>' . exam_mode_badge($x) . '</td><td>' . e($x['subject']) . '</td><td>' . e($x['score']) . ' / ' . e($x['maxscore']) . '</td><td>' . badge($pct . '%', $pct >= 50 ? 'ok' : 'bad') . '</td><td class="muted small">' . e(date('d M, H:i', strtotime($x['submitted']))) . '</td><td class="actions-cell"><a class="btn sm ghost" href="' . u('cbt', ['a' => 'result', 'id' => $x['id']]) . '">View</a><a class="btn sm ghost" href="' . u('scores', ['a' => 'override', 'id' => $x['id']]) . '">Override</a>' . (!(int)($x['released'] ?? 0) ? '<a class="btn sm ghost" href="' . act('scores', ['a' => 'release', 'id' => $x['id']]) . '">' . icon('send', 13) . ' Release</a>' : badge('Released', 'ok')) . '</td></tr>';
}
if (!$at) $b .= '<tr><td colspan="7" class="muted">No CBT submissions for this term.</td></tr>';
$b .= '</tbody></table></div></div></div>';

$b .= '<div class="card"><div class="cardhead"><div><h2>Report remarks</h2><span class="muted small">These appear on the printable report sheet.</span></div><form method="post" action="' . u('scores', ['a' => 'remark_ai']) . '">' . csrf_field() . '<input type="hidden" name="student_id" value="' . $sid . '"><button class="btn sm ai"' . (ai_ready() ? '' : ' disabled title="' . e(ai_unavailable_reason()) . '"') . '>' . icon('sparkles', 14) . ' Draft overall remark with Groq</button></form></div><form method="post" action="' . u('scores', ['a' => 'remark']) . '" class="stack">' . csrf_field();
$b .= '<input type="hidden" name="student_id" value="' . $sid . '">';
foreach ($rows as $r) $b .= '<label class="field"><span>' . e($r['subject']['name']) . '</span><textarea name="rem[' . $r['subject']['id'] . ']" rows="2">' . e($r['remark']) . '</textarea></label>';
$b .= '<label class="field"><span>Overall remark</span><textarea name="overall" rows="3">' . e($overallRemark['body'] ?? '') . '</textarea></label>';
$b .= '<div class="actions"><button class="btn primary">' . icon('save', 15) . ' Save remarks</button></div></form></div>';

page('Score Sheet · ' . $stu['name'], $b);
