<?php
declare(strict_types=1);
$u = user();
$a = get('a', 'start');

function exam_open(array $e): bool {
    return (int)$e['active'] && (!$e['opens'] || $e['opens'] <= now()) && (!$e['closes'] || $e['closes'] >= now());
}
function collect_answers(int $examId): array {
    $out = [];
    foreach (all('SELECT id FROM questions WHERE exam_id=?', [$examId]) as $q) {
        $v = $_POST['q'][$q['id']] ?? '';
        if (is_array($v)) $v = array_values(array_map('strval', $v));
        $out[$q['id']] = $v;
    }
    return $out;
}
function finalize_attempt(array $att, array $exam, array $answers): void {
    [$score, $max] = grade_attempt(['answers' => json_encode($answers)] + $att, $exam);
    upd('attempts', ['answers' => json_encode($answers), 'score' => $score, 'maxscore' => $max, 'status' => 'submitted', 'submitted' => now()], 'id=?', [$att['id']]);
    audit('exam.submit', ['attempt' => $att['id'], 'exam' => $exam['id'], 'score' => $score]);
}
function attempt_remaining(array $exam, array $att): ?int {
    if (exam_untimed($exam)) return null;
    return max(0, (int)$exam['duration'] * 60 - (time() - strtotime($att['started'])));
}
function access_attempt(int $id): ?array {
    $att = one('SELECT * FROM attempts WHERE id=?', [$id]);
    if (!$att) return null;
    if ((int)$att['student_id'] !== (int)user()['id']) return null;
    return $att;
}

if ($a === 'preview') {
    require_perm('exams');
    $exam = one('SELECT * FROM exams WHERE id=?', [(int)get('exam')]);
    if (!$exam) redirect('exams');
    $qs = all('SELECT * FROM questions WHERE exam_id=? ORDER BY id', [$exam['id']]);
    $mode = exam_mode($exam);
    $b = '<div class="card"><div class="cardhead"><div><h2>' . e($exam['title']) . '</h2><span class="muted small">' . icon($mode['icon'], 14) . ' ' . e($mode['label']) . ' · ' . (exam_untimed($exam) ? 'Untimed' : (int)$exam['duration'] . ' min') . ' · ' . count($qs) . ' questions · pass ' . e($exam['pass_mark']) . '%</span></div><a class="btn sm" href="' . u('exams', ['a' => 'edit', 'id' => $exam['id']]) . '">' . icon('arrow-left', 14) . ' Back to builder</a></div>';
    if ($exam['instructions']) $b .= '<div class="hint pad">' . e($exam['instructions']) . '</div>';
    foreach ($qs as $n => $q) {
        $opts = json_decode((string)$q['options'], true) ?: [];
        $b .= '<div class="qitem"><div class="qtext"><b>' . ($n + 1) . '.</b> ' . e($q['text']) . '<div class="muted small">' . badge(strtoupper($q['type']), 'info') . ' ' . e($q['points']) . ' pt · answer: <b>' . e($q['answer']) . '</b></div>';
        if ($opts) $b .= '<ul class="opts">' . implode('', array_map(fn($o) => '<li>' . e($o) . '</li>', $opts)) . '</ul>';
        if ($q['feedback']) $b .= '<div class="hint">' . e($q['feedback']) . '</div>';
        $b .= '</div></div>';
    }
    page('Exam preview', $b, ['layout' => 'bare']);
    exit;
}

if ($a === 'start') {
    $exam = one('SELECT * FROM exams WHERE id=?', [(int)get('exam')]);
    if (!$exam || role() !== 'student') {
        if ($exam && can('exams')) redirect('cbt', ['a' => 'preview', 'exam' => $exam['id']]);
        redirect('dashboard');
    }
    $sid = (int)$u['id'];
    if (!exam_open($exam)) { flash('This exam is not open right now.', 'bad'); redirect('portal/exams'); }
    if (setting('restrict_overdue') === '1' && has_overdue($sid)) { flash('Please clear your overdue balance before starting a new exam.', 'bad'); redirect('dashboard'); }
    $existing = one("SELECT * FROM attempts WHERE exam_id=? AND student_id=? AND status='in_progress' ORDER BY id DESC", [$exam['id'], $sid]);
    if ($existing) redirect('cbt', ['a' => 'run', 'id' => $existing['id']]);
    $used = (int)val("SELECT COUNT(*) FROM attempts WHERE exam_id=? AND student_id=? AND status='submitted'", [$exam['id'], $sid]);
    if ((int)$exam['attempts'] > 0 && $used >= (int)$exam['attempts']) { flash('You have used all attempts for this exam.', 'bad'); redirect('portal/exams'); }
    if (!(int)val('SELECT COUNT(*) FROM questions WHERE exam_id=?', [$exam['id']])) { flash('This exam has no questions yet.', 'bad'); redirect('portal/exams'); }
    $id = ins('attempts', ['exam_id' => $exam['id'], 'student_id' => $sid, 'started' => now(), 'submitted' => '', 'score' => 0, 'maxscore' => 0, 'status' => 'in_progress', 'answers' => '{}']);
    audit('exam.start', ['attempt' => $id, 'exam' => $exam['id'], 'mode' => $exam['mode']]);
    redirect('cbt', ['a' => 'run', 'id' => $id]);
}

if ($a === 'run') {
    $att = one('SELECT * FROM attempts WHERE id=?', [(int)get('id')]);
    if (!$att || !can_view_student((int)$att['student_id']) || (int)$att['student_id'] !== (int)$u['id']) redirect('dashboard');
    $exam = one('SELECT * FROM exams WHERE id=?', [$att['exam_id']]);
    if ($att['status'] === 'submitted') redirect('cbt', ['a' => 'result', 'id' => $att['id']]);
    $remaining = attempt_remaining($exam, $att);
    if ($remaining !== null && $remaining <= 0) { finalize_attempt($att, $exam, json_decode((string)$att['answers'], true) ?: []); redirect('cbt', ['a' => 'result', 'id' => $att['id']]); }
    $qs = all('SELECT * FROM questions WHERE exam_id=? ORDER BY id', [$exam['id']]);
    if ((int)$exam['shuffle_q']) shuffle($qs);
    $saved = json_decode((string)$att['answers'], true) ?: [];
    $total = array_sum(array_column($qs, 'points'));
    $mode = exam_mode($exam);
    $practice = ($exam['mode'] === 'practice');
    $b = '<form id="examForm" class="runner" method="post" action="' . u('cbt', ['a' => 'submit', 'id' => $att['id']]) . '" data-save="' . u('cbt', ['a' => 'save', 'id' => $att['id']]) . '" data-remaining="' . ($remaining ?? '') . '" data-mode="' . e($exam['mode']) . '">' . csrf_field();
    $b .= '<div class="runnerbar"><div><b>' . e($exam['title']) . '</b><small>' . icon($mode['icon'], 12) . ' ' . e($mode['label']) . ' · ' . e($exam['level']) . ' · ' . $total . ' points</small></div><div class="timer" id="clock">' . ($remaining === null ? '<span class="untimed">' . icon('clock', 14) . ' Untimed</span>' : '--:--') . '</div><div class="savepill" id="savestate">' . icon('cloud', 13) . ' Saved</div></div>';
    if ($exam['instructions']) $b .= '<details class="qinstructions"><summary>' . icon('info', 15) . ' Exam instructions</summary><p>' . e($exam['instructions']) . '</p></details>';
    $b .= '<div class="qwrap">';
    foreach ($qs as $n => $q) {
        $opts = json_decode((string)$q['options'], true) ?: [];
        if ((int)$exam['shuffle_o']) shuffle($opts);
        $cur = $saved[$q['id']] ?? '';
        $b .= '<section class="qcard' . ($n === 0 ? ' on' : '') . '" data-i="' . $n . '" data-qid="' . $q['id'] . '"><div class="qmeta">Question ' . ($n + 1) . ' of ' . count($qs) . ' · ' . e($q['points']) . ' pt</div><h3>' . e($q['text']) . '</h3><div class="answers">';
        if ($q['type'] === 'single' || $q['type'] === 'tf') {
            $b .= '<label class="opt"><input type="radio" name="q[' . $q['id'] . ']" value=""' . ($cur === '' ? ' checked' : '') . '> <span class="muted">— no answer —</span></label>';
            foreach ($opts as $o) $b .= '<label class="opt"><input type="radio" name="q[' . $q['id'] . ']" value="' . e($o) . '"' . ((string)$cur === (string)$o ? ' checked' : '') . '> <span>' . e($o) . '</span></label>';
        } elseif ($q['type'] === 'multi') {
            $arr = is_array($cur) ? $cur : [];
            foreach ($opts as $o) $b .= '<label class="opt"><input type="checkbox" name="q[' . $q['id'] . '][]" value="' . e($o) . '"' . (in_array($o, $arr, true) ? ' checked' : '') . '> <span>' . e($o) . '</span></label>';
        } else {
            $b .= '<input class="fill" type="text" name="q[' . $q['id'] . ']" value="' . e(is_array($cur) ? '' : $cur) . '" placeholder="Type your answer" autocomplete="off">';
        }
        $b .= '</div>';
        if ($practice && $exam['feedback'] === 'immediate') $b .= '<div class="checkline"><button type="button" class="btn sm checkbtn" data-check="' . u('cbt', ['a' => 'check', 'id' => $att['id'], 'q' => $q['id']]) . '">' . icon('check-circle', 14) . ' Check answer</button><div class="checkresult" aria-live="polite"></div></div>';
        $b .= '</section>';
    }
    $b .= '</div>';
    $b .= '<div class="qnav" aria-label="Question navigator">';
    foreach ($qs as $n => $q) $b .= '<button type="button" class="qn' . ($n === 0 ? ' on' : '') . '" data-goto="' . $n . '">' . ($n + 1) . '</button>';
    $b .= '</div>';
    $b .= '<div class="runnerfoot"><button type="button" class="btn" id="prev">' . icon('chevron-left', 15) . ' Prev</button><button type="button" class="btn ghost" id="flag">' . icon('flag', 15) . ' Flag</button><button type="button" class="btn" id="next">Next ' . icon('chevron-right', 15) . '</button><button class="btn primary" id="submitbtn">Submit exam</button></div>';
    $b .= '</form>';
    page('Exam in progress', $b, ['layout' => 'bare']);
    exit;
}

if ($a === 'save') {
    header('Content-Type: application/json');
    $att = access_attempt((int)get('id'));
    if (!$att || $att['status'] !== 'in_progress') json_out(['error' => 'invalid']);
    $exam = one('SELECT * FROM exams WHERE id=?', [$att['exam_id']]);
    $answers = collect_answers((int)$exam['id']);
    upd('attempts', ['answers' => json_encode($answers)], 'id=?', [$att['id']]);
    $remaining = attempt_remaining($exam, $att);
    if ($remaining !== null && $remaining <= 0) {
        finalize_attempt($att, $exam, $answers);
        json_out(['submitted' => true, 'url' => u('cbt', ['a' => 'result', 'id' => $att['id']])]);
    }
    json_out(['ok' => true, 'remaining' => $remaining]);
}

if ($a === 'check') {
    header('Content-Type: application/json');
    $att = access_attempt((int)get('id'));
    if (!$att || $att['status'] !== 'in_progress') json_out(['error' => 'invalid']);
    $exam = one('SELECT * FROM exams WHERE id=?', [$att['exam_id']]);
    if ($exam['mode'] !== 'practice' || $exam['feedback'] !== 'immediate') json_out(['error' => 'Practice feedback is not enabled for this exam.']);
    $q = one('SELECT * FROM questions WHERE id=? AND exam_id=?', [(int)get('q'), $exam['id']]);
    if (!$q) json_out(['error' => 'Question not found.']);
    $answer = $_POST['answer'] ?? '';
    if (is_array($answer)) $answer = array_values(array_map('strval', $answer));
    $ok = is_answer_correct($q, $answer);
    json_out(['ok' => $ok, 'answer' => $q['answer'], 'feedback' => $q['feedback']]);
}

if ($a === 'submit') {
    $att = access_attempt((int)get('id'));
    if (!$att) redirect('dashboard');
    if ($att['status'] !== 'submitted') {
        $exam = one('SELECT * FROM exams WHERE id=?', [$att['exam_id']]);
        $remaining = attempt_remaining($exam, $att);
        $answers = ($remaining !== null && $remaining <= 0) ? (json_decode((string)$att['answers'], true) ?: []) : collect_answers((int)$exam['id']);
        finalize_attempt($att, $exam, $answers);
    }
    redirect('cbt', ['a' => 'result', 'id' => $att['id']]);
}

if ($a === 'result') {
    $att = one('SELECT * FROM attempts WHERE id=?', [(int)get('id')]);
    if (!$att) redirect('dashboard');
    if (!can_view_student((int)$att['student_id'])) redirect('dashboard');
    if ($att['status'] !== 'submitted') redirect('cbt', ['a' => 'run', 'id' => $att['id']]);
    $exam = one('SELECT * FROM exams WHERE id=?', [$att['exam_id']]);
    $stu = one('SELECT * FROM users WHERE id=?', [$att['student_id']]);
    $released = exam_released($exam, $att);
    $review = exam_review_visible($exam, $att);
    $pct = (float)$att['maxscore'] > 0 ? round((float)$att['score'] * 100 / (float)$att['maxscore'], 1) : 0.0;
    $pass = $pct >= (float)$exam['pass_mark'];
    $mode = exam_mode($exam);

    if (!$released) {
        $b = '<div class="resultpending"><span class="resico">' . icon('clock', 28) . '</span><h2>Result pending</h2><p>' . e($exam['title']) . ' · ' . e($stu['name']) . '</p>';
        $b .= '<p class="muted">Results will be available ' . ($exam['feedback'] === 'hidden' ? 'after your tutor releases them.' : 'when the exam closes on ' . e($exam['closes']) . '.') . '</p>';
        $b .= '<div class="actions noprint"><a class="btn" href="' . u('portal/exams') . '">Back to my exams</a></div></div>';
        page('Result pending', $b, ['layout' => 'bare']);
        exit;
    }

    $b = '<div class="resulthead ' . ($pass ? 'pass' : 'fail') . '"><div><span class="pill">' . e($exam['term']) . ' · ' . e($mode['label']) . '</span><h2>' . e($exam['title']) . '</h2><p class="muted">' . e($stu['name']) . ' · ' . e(date('d M Y, H:i', strtotime($att['submitted']))) . '</p></div><div class="bigscore"><b>' . $pct . '%</b><span>' . e($att['score']) . ' / ' . e($att['maxscore']) . ' points</span></div></div>';
    $b .= '<div class="stats">' . statbox('Result', $pass ? 'Passed' : 'Failed', 'pass mark ' . $exam['pass_mark'] . '%', $pass ? 'award' : 'target') . statbox('Points', $att['score'] . ' / ' . $att['maxscore'], 'awarded', 'check-circle') . statbox('Grade', grade_for($pct, one('SELECT scale FROM subjects WHERE id=?', [$exam['subject_id']])['scale'] ?? ''), 'subject scale', 'graduation') . '</div>';
    if ($exam['feedback'] === 'score') {
        $b .= '<div class="card"><div class="stack"><div class="hint">Only the score is released for this exam. Answer review is disabled.</div><a class="btn sm" href="' . (in_array(role(), ['student', 'parent'], true) ? u('portal/exams') : u('dashboard')) . '">Back</a></div></div>';
        page('Exam result', $b, ['layout' => 'bare']);
        exit;
    }
    $reportUrl = in_array(role(), ['student', 'parent'], true) ? u('portal/report') : u('scores', ['a' => 'report', 'student' => $att['student_id'], 'term' => $exam['term']]);
    $allExamsUrl = in_array(role(), ['student', 'parent'], true) ? u('portal/exams') : u('dashboard');
    $b .= '<div class="card"><div class="cardhead"><h2>Answer review</h2><div class="row"><a class="btn sm" href="' . $reportUrl . '">' . icon('layout', 14) . ' Report sheet</a><a class="btn sm" href="' . $allExamsUrl . '">All exams</a></div></div>';
    if (!$review) $b .= '<div class="stack"><div class="hint">Answer review is not enabled for this exam.</div></div>';
    else {
        $answers = json_decode((string)$att['answers'], true) ?: [];
        foreach (all('SELECT * FROM questions WHERE exam_id=? ORDER BY id', [$exam['id']]) as $n => $q) {
            $given = $answers[$q['id']] ?? '';
            $ok = is_answer_correct($q, $given);
            $show = is_array($given) ? implode(', ', $given) : (string)$given;
            $b .= '<div class="qitem ' . ($ok ? 'good' : 'bad') . '"><div class="qtext"><b>' . ($n + 1) . '.</b> ' . e($q['text']) . '<div class="small">Your answer: <b>' . e($show !== '' ? $show : '—') . '</b> ' . ($ok ? badge('Correct', 'ok') : badge('Incorrect', 'bad')) . '</div><div class="small muted">Correct: ' . e($q['answer']) . '</div>';
            if ($q['feedback']) $b .= '<div class="hint">' . e($q['feedback']) . '</div>';
            $b .= '</div></div>';
        }
    }
    $b .= '</div>';
    page('Exam result', $b, ['layout' => 'bare']);
    exit;
}

redirect('dashboard');
