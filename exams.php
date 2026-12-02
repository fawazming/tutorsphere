<?php
declare(strict_types=1);
require_perm('exams');
$u = user();
$a = get('a', 'list');
$subjects = role() === 'admin'
    ? all('SELECT * FROM subjects WHERE active=1 ORDER BY name')
    : all('SELECT s.* FROM subjects s JOIN staff_subjects ss ON ss.subject_id=s.id WHERE ss.staff_id=? AND s.active=1 ORDER BY s.name', [$u['id']]);
if (!$subjects) $subjects = all('SELECT * FROM subjects WHERE active=1 ORDER BY name');
$b = '';

function q_preview(int $examId): ?array { return $_SESSION['qpreview'][$examId] ?? null; }
function q_preview_clear(int $examId): void { unset($_SESSION['qpreview'][$examId]); }

function exam_status_badge(array $x): string {
    $live = (int)$x['active'] && (!$x['opens'] || $x['opens'] <= now()) && (!$x['closes'] || $x['closes'] >= now());
    if ($live) return badge('Live', 'ok');
    return (int)$x['active'] ? badge('Scheduled', 'info') : badge('Draft', '');
}

/* ---------------- actions ---------------- */
if ($a === 'del') {
    $id = (int)get('id');
    if (val('SELECT COUNT(*) FROM attempts WHERE exam_id=?', [$id])) { upd('exams', ['active' => 0], 'id=?', [$id]); flash('Exam has attempts, so it was archived instead of deleted.'); }
    else { del('questions', 'exam_id=?', [$id]); del('exams', 'id=?', [$id]); flash('Exam deleted.'); }
    audit('exam.delete', ['id' => $id]); redirect('exams');
}

if ($a === 'qdel') {
    $qid = (int)get('id');
    $q = one('SELECT * FROM questions WHERE id=?', [$qid]);
    if ($q) { del('questions', 'id=?', [$qid]); audit('question.delete', ['id' => $qid]); flash('Question removed.'); redirect('exams', ['a' => 'edit', 'id' => $q['exam_id']]); }
    redirect('exams');
}

if ($a === 'csvtemplate') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="tutorsphere-question-template.csv"');
    echo question_csv_template();
    exit;
}

if ($a === 'qexport') {
    $exam = one('SELECT * FROM exams WHERE id=?', [(int)get('id')]);
    if (!$exam) redirect('exams');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="questions-' . $exam['id'] . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['question', 'type', 'option_a', 'option_b', 'option_c', 'option_d', 'option_e', 'option_f', 'answer', 'points', 'explanation'], ',', '"', '');
    foreach (all('SELECT * FROM questions WHERE exam_id=? ORDER BY id', [$exam['id']]) as $q) {
        $opts = json_decode((string)$q['options'], true) ?: [];
        fputcsv($out, array_merge([$q['text'], $q['type']], array_pad(array_slice($opts, 0, 6), 6, ''), [$q['answer'], $q['points'], $q['feedback']]), ',', '"', '');
    }
    fclose($out);
    exit;
}

if ($a === 'aibuild' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $prompt = post('prompt');
    $subjectId = (int)post('subject_id');
    $term = post('term', current_term());
    if ($prompt === '') { flash('Describe the exam you want to build.', 'bad'); redirect('exams'); }
    if (!ai_ready()) { flash(ai_unavailable_reason(), 'bad'); redirect('exams'); }
    $subject = one('SELECT * FROM subjects WHERE id=?', [$subjectId]) ?: ($subjects[0] ?? null);
    if (!$subject) { flash('Create a subject before building an exam.', 'bad'); redirect('exams'); }
    try {
        $plan = ai_exam_blueprint($prompt, ['subject' => $subject['name'] ?? 'General', 'term' => $term, 'available_subjects' => array_column($subjects, 'name')]);
        $eid = ins('exams', [
            'subject_id' => $subject['id'] ?? 0, 'title' => $plan['title'], 'term' => $term, 'level' => $plan['level'],
            'mode' => $plan['mode'], 'feedback' => $plan['feedback'], 'show_review' => 1, 'instructions' => $plan['instructions'],
            'duration' => $plan['duration'], 'opens' => now(), 'closes' => date('Y-m-d H:i', strtotime('+30 days')),
            'attempts' => $plan['attempts'], 'pass_mark' => $plan['pass_mark'], 'negative' => $plan['negative'],
            'shuffle_q' => 0, 'shuffle_o' => 0, 'active' => 0, 'created' => now(),
        ]);
        foreach ($plan['questions'] as $q) {
            ins('questions', ['exam_id' => $eid, 'type' => $q['type'], 'text' => $q['text'], 'options' => json_encode($q['options']), 'answer' => $q['answer'], 'points' => $q['points'], 'feedback' => $q['feedback']]);
        }
        audit('exam.ai_build', ['id' => $eid, 'questions' => count($plan['questions'])]);
        flash('Groq drafted “' . $plan['title'] . '” with ' . count($plan['questions']) . ' questions. Review it before publishing.');
        redirect('exams', ['a' => 'edit', 'id' => $eid]);
    } catch (Throwable $ex) {
        flash('Groq could not build the exam: ' . $ex->getMessage(), 'bad');
        redirect('exams');
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'aiq') {
    $id = (int)get('id');
    $exam = one('SELECT e.*,s.name subject FROM exams e JOIN subjects s ON s.id=e.subject_id WHERE e.id=?', [$id]);
    if (!$exam) redirect('exams');
    $types = array_values(array_intersect((array)($_POST['types'] ?? ['single']), ['single', 'multi', 'tf', 'fill']));
    if (!$types) $types = ['single'];
    try {
        $norm = ai_generate_questions([
            'count' => max(1, min(40, (int)post('count', '10'))),
            'subject' => $exam['subject'], 'topic' => post('topic', $exam['title']), 'level' => post('level', $exam['level']),
            'difficulty' => post('difficulty', 'medium'), 'types' => $types, 'points' => (float)post('points', '1'),
            'language' => post('language', 'English'), 'instructions' => post('instructions'),
        ]);
        $_SESSION['qpreview'][$id] = ['exam' => $id, 'source' => 'Groq', 'items' => $norm['items'], 'errors' => $norm['errors'], 'created' => time()];
        audit('question.ai_generate', ['exam' => $id, 'count' => count($norm['items'])]);
        flash(count($norm['items']) . ' questions generated. Review them below, then add to the exam.');
    } catch (Throwable $ex) {
        flash('Groq could not generate questions: ' . $ex->getMessage(), 'bad');
    }
    redirect('exams', ['a' => 'edit', 'id' => $id]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'qcsv') {
    $id = (int)get('id');
    $exam = one('SELECT * FROM exams WHERE id=?', [$id]);
    if (!$exam) redirect('exams');
    $raw = post('csv');
    if (!empty($_FILES['csvfile']['tmp_name']) && !($_FILES['csvfile']['error'] ?? 1)) {
        $raw = (string)file_get_contents($_FILES['csvfile']['tmp_name']);
    }
    if (trim($raw) === '') { flash('Paste CSV rows or choose a CSV file first.', 'bad'); redirect('exams', ['a' => 'edit', 'id' => $id]); }
    $rows = parse_question_csv($raw);
    if (!$rows) { flash('No question rows were found in that CSV.', 'bad'); redirect('exams', ['a' => 'edit', 'id' => $id]); }
    $source = 'CSV';
    $cleanupError = '';
    $norm = normalize_question_list($rows, (float)post('points', '1'));
    if (isset($_POST['ai_clean']) && ai_ready()) {
        try {
            $norm = ai_normalize_questions_from_rows($rows, ['subject' => $exam['title'], 'points' => (float)post('points', '1')], $raw);
            $source = 'CSV + Groq';
            audit('question.ai_normalize', ['exam' => $id, 'rows' => count($rows)]);
        } catch (Throwable $ex) {
            $cleanupError = 'Groq cleanup failed, so the standard parser was used: ' . $ex->getMessage();
        }
    }
    $_SESSION['qpreview'][$id] = ['exam' => $id, 'source' => $source, 'items' => $norm['items'], 'errors' => $norm['errors'], 'created' => time()];
    flash(count($norm['items']) . ' questions ready from ' . $source . '.' . ($cleanupError !== '' ? ' ' . $cleanupError : ''), $cleanupError !== '' ? 'bad' : 'ok');
    redirect('exams', ['a' => 'edit', 'id' => $id]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'qbulk') {
    $id = (int)get('id');
    $preview = q_preview($id);
    if (!$preview) { flash('Nothing to import — generate or upload again.', 'bad'); redirect('exams', ['a' => 'edit', 'id' => $id]); }
    $n = 0;
    foreach ($preview['items'] as $q) {
        ins('questions', ['exam_id' => $id, 'type' => $q['type'], 'text' => $q['text'], 'options' => json_encode($q['options']), 'answer' => $q['answer'], 'points' => $q['points'], 'feedback' => $q['feedback']]);
        $n++;
    }
    q_preview_clear($id);
    audit('question.bulk_import', ['exam' => $id, 'count' => $n, 'source' => $preview['source']]);
    flash($n . ' questions added to the exam.');
    redirect('exams', ['a' => 'edit', 'id' => $id]);
}

if ($a === 'qdiscard') {
    $id = (int)get('id');
    q_preview_clear($id);
    flash('Question preview discarded.');
    redirect('exams', ['a' => 'edit', 'id' => $id]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'aiadjust') {
    $id = (int)get('id');
    $exam = one('SELECT * FROM exams WHERE id=?', [$id]);
    if (!$exam) redirect('exams');
    $prompt = post('prompt');
    if ($prompt === '') { flash('Describe how the exam settings should change.', 'bad'); redirect('exams', ['a' => 'edit', 'id' => $id]); }
    if (!ai_ready()) { flash(ai_unavailable_reason(), 'bad'); redirect('exams', ['a' => 'edit', 'id' => $id]); }
    try {
        $changes = ai_adjust_exam($prompt, $exam);
        upd('exams', $changes, 'id=?', [$id]);
        audit('exam.ai_adjust', ['id' => $id, 'keys' => array_keys($changes)]);
        flash('Groq updated: ' . implode(', ', array_keys($changes)) . '. Review the settings below.');
    } catch (Throwable $ex) {
        flash('Groq could not update the exam: ' . $ex->getMessage(), 'bad');
    }
    redirect('exams', ['a' => 'edit', 'id' => $id]);
}

if ($a === 'edit') {
    $id = (int)get('id');
    $row = $id ? one('SELECT * FROM exams WHERE id=?', [$id]) : ['id' => 0, 'subject_id' => $subjects[0]['id'] ?? 0, 'title' => '', 'term' => current_term(), 'level' => '', 'mode' => 'exam', 'feedback' => 'after', 'show_review' => 1, 'instructions' => '', 'duration' => 30, 'opens' => date('Y-m-d\TH:i'), 'closes' => date('Y-m-d\TH:i', strtotime('+30 days')), 'attempts' => 1, 'pass_mark' => 50, 'negative' => 0, 'shuffle_q' => 0, 'shuffle_o' => 0, 'active' => 1];
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && get('save') !== 'q') {
        if (!$subjects) { flash('Create a subject before saving an exam.', 'bad'); redirect('exams'); }
        $d = [
            'subject_id' => (int)post('subject_id'), 'title' => post('title'), 'term' => post('term'), 'level' => post('level'),
            'mode' => in_array(post('mode'), array_keys(exam_modes()), true) ? post('mode') : 'exam',
            'feedback' => in_array(post('feedback'), ['immediate', 'after', 'score', 'hidden'], true) ? post('feedback') : 'after',
            'show_review' => isset($_POST['show_review']) ? 1 : 0, 'instructions' => post('instructions'),
            'duration' => max(0, (int)post('duration', '30')), 'opens' => str_replace('T', ' ', post('opens')), 'closes' => str_replace('T', ' ', post('closes')),
            'attempts' => max(0, (int)post('attempts', '1')), 'pass_mark' => max(0, min(100, (int)post('pass_mark', '50'))),
            'negative' => max(0, min(1, (float)post('negative', '0'))), 'shuffle_q' => isset($_POST['shuffle_q']) ? 1 : 0,
            'shuffle_o' => isset($_POST['shuffle_o']) ? 1 : 0, 'active' => isset($_POST['active']) ? 1 : 0,
        ];
        if ($d['title'] === '') $d['title'] = 'Untitled exam';
        if ($id) upd('exams', $d, 'id=?', [$id]); else $id = ins('exams', $d + ['created' => now()]);
        audit('exam.save', ['id' => $id]); flash('Exam settings saved.'); redirect('exams', ['a' => 'edit', 'id' => $id]);
    }
    if ($id) $row = one('SELECT * FROM exams WHERE id=?', [$id]) ?: $row;
    $mode = exam_mode($row);
    $b .= '<div class="card"><div class="cardhead"><div><h2>' . ($id ? 'Edit exam' : 'New exam') . '</h2><span class="muted small">' . e($mode['label']) . ' · ' . e($mode['desc']) . '</span></div><div class="row">';
    $b .= '<a class="btn sm" href="' . u('exams') . '">' . icon('arrow-left', 14) . ' All exams</a>';
    if ($id) $b .= '<a class="btn sm" href="' . u('cbt', ['a' => 'preview', 'exam' => $id]) . '">' . icon('eye', 14) . ' Preview</a><a class="btn sm ghost" href="' . u('exams', ['a' => 'qexport', 'id' => $id]) . '">' . icon('download', 14) . ' Questions CSV</a>';
    $b .= '</div></div><form method="post" action="' . u('exams', ['a' => 'edit', 'id' => $id]) . '" class="stack">' . csrf_field();
    $b .= '<div class="grid three"><label class="field"><span>Title</span><input name="title" value="' . e($row['title']) . '" required></label><label class="field"><span>Subject</span><select name="subject_id">';
    foreach ($subjects as $s) $b .= '<option value="' . $s['id'] . '"' . ((int)$row['subject_id'] === (int)$s['id'] ? ' selected' : '') . '>' . e($s['name']) . '</option>';
    $b .= '</select></label><label class="field"><span>Level / class</span><input name="level" value="' . e($row['level']) . '" placeholder="Grade 8"></label></div>';
    $b .= '<div class="grid three"><label class="field"><span>Mode</span><select name="mode">';
    foreach (exam_modes() as $mk => $mv) $b .= '<option value="' . $mk . '"' . (($row['mode'] ?? 'exam') === $mk ? ' selected' : '') . '>' . e($mv['label']) . '</option>';
    $b .= '</select></label><label class="field"><span>Term / session</span><input name="term" value="' . e($row['term']) . '"></label><label class="field"><span>Pass mark (%)</span><input type="number" name="pass_mark" min="0" max="100" value="' . e($row['pass_mark']) . '"></label></div>';
    $b .= '<div class="grid four"><label class="field"><span>Duration (min, 0 = untimed)</span><input type="number" name="duration" min="0" value="' . e($row['duration']) . '"></label><label class="field"><span>Attempts (0 = unlimited)</span><input type="number" name="attempts" min="0" value="' . e($row['attempts']) . '"></label><label class="field"><span>Negative marking (0 = off)</span><input type="number" step="0.05" min="0" max="1" name="negative" value="' . e($row['negative'] ?? 0) . '"></label><label class="field"><span>Result release</span><select name="feedback">';
    foreach (['immediate' => 'Immediately after submit', 'after' => 'After the exam closes', 'score' => 'Score only, no answers', 'hidden' => 'Staff release manually'] as $fv => $fl) $b .= '<option value="' . $fv . '"' . (($row['feedback'] ?? 'after') === $fv ? ' selected' : '') . '>' . e($fl) . '</option>';
    $b .= '</select></label></div>';
    $b .= '<div class="grid two"><label class="field"><span>Opens</span><input type="datetime-local" name="opens" value="' . e(date('Y-m-d\TH:i', strtotime((string)$row['opens'] ?: 'now'))) . '"></label><label class="field"><span>Closes</span><input type="datetime-local" name="closes" value="' . e(date('Y-m-d\TH:i', strtotime((string)$row['closes'] ?: '+30 days'))) . '"></label></div>';
    $b .= '<label class="field"><span>Instructions shown to students</span><textarea name="instructions" rows="2" placeholder="Answer all questions. You may flag a question and return to it.">' . e($row['instructions'] ?? '') . '</textarea></label>';
    $b .= '<div class="checks"><label class="check"><input type="checkbox" name="shuffle_q" value="1"' . ((int)$row['shuffle_q'] ? ' checked' : '') . '> Shuffle questions</label><label class="check"><input type="checkbox" name="shuffle_o" value="1"' . ((int)$row['shuffle_o'] ? ' checked' : '') . '> Shuffle options</label><label class="check"><input type="checkbox" name="show_review" value="1"' . ((int)($row['show_review'] ?? 1) ? ' checked' : '') . '> Show answer review</label><label class="check"><input type="checkbox" name="active" value="1"' . ((int)$row['active'] ? ' checked' : '') . '> Exam is published</label></div>';
    $b .= '<div class="actions"><button class="btn primary">' . icon('save', 16) . ' Save settings</button><a class="btn" href="' . u('exams') . '">Cancel</a></div></form></div>';

    if ($id) {
        $b .= '<div class="card ai-card"><div class="cardhead"><div><h2>' . icon('sparkles', 18) . ' Adjust settings with Groq</h2><span class="muted small">Describe a change and Groq applies only safe, supported settings.</span></div><span class="badge brand">AI</span></div>';
        if (!ai_ready()) $b .= '<div class="stack"><div class="hint">' . e(ai_unavailable_reason() ?: 'Configure Groq under Branding & AI.') . '</div></div>';
        else {
            $b .= '<form method="post" action="' . u('exams', ['a' => 'aiadjust', 'id' => $id]) . '" class="stack">' . csrf_field();
            $b .= '<label class="field"><span>What should change?</span><textarea name="prompt" rows="2" required placeholder="Make this a 45-minute mock with two attempts, deduct 0.25 for wrong answers, and hold results until the exam closes."></textarea></label>';
            $b .= '<button class="btn ai">' . icon('wand', 16) . ' Apply with Groq</button></form>';
        }
        $b .= '</div>';

        $qs = all('SELECT * FROM questions WHERE exam_id=? ORDER BY id', [$id]);
        $total = array_sum(array_column($qs, 'points'));
        $b .= '<div class="card"><div class="cardhead"><h2>Questions <span class="muted small">' . count($qs) . ' · ' . $total . ' pts</span></h2><a class="btn sm" href="' . u('cbt', ['a' => 'preview', 'exam' => $id]) . '">' . icon('eye', 14) . ' Preview exam</a></div>';
        foreach ($qs as $n => $q) {
            $opts = json_decode((string)$q['options'], true) ?: [];
            $b .= '<div class="qitem"><div class="qtext"><b>' . ($n + 1) . '.</b> ' . e($q['text']) . '<div class="muted small">' . badge(strtoupper($q['type']), 'info') . ' ' . e($q['points']) . ' pt · answer: <b>' . e($q['answer']) . '</b>' . ($opts ? ' · ' . e(implode(' | ', $opts)) : '') . '</div></div><div class="row"><a class="btn sm" href="' . u('exams', ['a' => 'qedit', 'id' => $q['id']]) . '">' . icon('edit', 14) . '</a><a class="btn sm ghost" href="' . act('exams', ['a' => 'qdel', 'id' => $q['id']]) . '" onclick="return confirm(\'Remove this question?\')" aria-label="Delete question">' . icon('trash', 14) . '</a></div></div>';
        }
        if (!$qs) $b .= empty_state('list', 'No questions yet', 'Generate a set with Groq, import a CSV, or add one manually below.');
        $b .= '</div>';

        $preview = q_preview($id);
        if ($preview) {
            $b .= '<div class="card previewqueue"><div class="cardhead"><div><h2>' . icon('sparkles', 18) . ' Review import <span class="badge brand">' . e($preview['source']) . '</span></h2><span class="muted small">' . count($preview['items']) . ' ready · nothing is saved until you confirm.</span></div><div class="row"><form method="post" action="' . u('exams', ['a' => 'qbulk', 'id' => $id]) . '">' . csrf_field() . '<button class="btn primary sm">' . icon('plus', 14) . ' Add ' . count($preview['items']) . ' questions</button></form><a class="btn sm ghost" href="' . act('exams', ['a' => 'qdiscard', 'id' => $id]) . '">Discard</a></div></div>';
            if ($preview['errors']) $b .= '<div class="hint warnhint">' . e(implode(' ', array_slice($preview['errors'], 0, 5))) . '</div>';
            foreach ($preview['items'] as $n => $q) {
                $b .= '<div class="qitem"><div class="qtext"><b>' . ($n + 1) . '.</b> ' . e($q['text']) . '<div class="muted small">' . badge(strtoupper($q['type']), 'info') . ' ' . e($q['points']) . ' pt · answer: <b>' . e($q['answer']) . '</b>' . ($q['options'] ? ' · ' . e(implode(' | ', $q['options'])) : '') . '</div>' . ($q['feedback'] ? '<div class="hint">' . e($q['feedback']) . '</div>' : '') . '</div></div>';
            }
            $b .= '</div>';
        }

        $b .= '<div class="grid two"><div class="card ai-card"><div class="cardhead"><div><h2>' . icon('sparkles', 18) . ' Generate with Groq</h2><span class="muted small">Questions are previewed before anything is saved.</span></div><span class="badge brand">AI</span></div>';
        if (!ai_ready()) $b .= '<div class="stack"><div class="hint">' . e(ai_unavailable_reason() ?: 'Configure Groq under Branding & AI.') . '</div></div>';
        else {
            $b .= '<form method="post" action="' . u('exams', ['a' => 'aiq', 'id' => $id]) . '" class="stack">' . csrf_field();
            $b .= '<label class="field"><span>Topic or syllabus area</span><input name="topic" value="' . e($row['title']) . '" required placeholder="Linear equations, photosynthesis, Tajweed rules…"></label>';
            $b .= '<div class="grid three"><label class="field"><span>Questions</span><input type="number" name="count" value="10" min="1" max="40"></label><label class="field"><span>Difficulty</span><select name="difficulty"><option>easy</option><option selected>medium</option><option>hard</option><option>mixed</option></select></label><label class="field"><span>Points each</span><input type="number" step="0.5" name="points" value="1" min="0.5"></label></div>';
            $b .= '<div class="grid two"><label class="field"><span>Level</span><input name="level" value="' . e($row['level']) . '" placeholder="Grade 8"></label><label class="field"><span>Language</span><input name="language" value="English"></label></div>';
            $b .= '<div class="checks">';
            foreach (['single' => 'Single choice', 'multi' => 'Multi-select', 'tf' => 'True / false', 'fill' => 'Fill in the blank'] as $tk => $tl) $b .= '<label class="check"><input type="checkbox" name="types[]" value="' . $tk . '"' . ($tk === 'single' ? ' checked' : '') . '> ' . $tl . '</label>';
            $b .= '</div>';
            $b .= '<label class="field"><span>Extra instructions</span><textarea name="instructions" rows="2" placeholder="Include worked examples, use British English, avoid negative numbers…"></textarea></label>';
            $b .= '<button class="btn ai">' . icon('sparkles', 16) . ' Generate questions</button></form>';
        }
        $b .= '</div>';

        $b .= '<div class="card"><div class="cardhead"><div><h2>' . icon('upload', 18) . ' CSV import</h2><span class="muted small">Bring questions from Excel, Google Sheets or another system.</span></div><a class="btn sm ghost" href="' . u('exams', ['a' => 'csvtemplate']) . '">' . icon('download', 14) . ' Template</a></div><form method="post" action="' . u('exams', ['a' => 'qcsv', 'id' => $id]) . '" class="stack" enctype="multipart/form-data">' . csrf_field();
        $b .= '<label class="field"><span>Upload CSV file</span><input type="file" name="csvfile" accept=".csv,text/csv"></label>';
        $b .= '<label class="field"><span>…or paste rows</span><textarea name="csv" rows="6" class="mono" placeholder="question,type,option_a,option_b,option_c,option_d,answer,points,explanation"></textarea></label>';
        $b .= '<label class="check"><input type="checkbox" name="ai_clean" value="1"' . (ai_ready() ? ' checked' : '') . '> Clean and structure messy rows with Groq before preview</label>';
        $b .= '<button class="btn">' . icon('upload', 16) . ' Preview import</button></form>';
        $b .= '<div class="stack"><div class="hint">The standard parser accepts question, type, options (option_a…option_f or a pipe-separated list), answer, points and explanation. AI cleanup repairs mixed columns, merged options and inconsistent answers.</div></div></div></div>';

        $b .= '<div class="card"><div class="cardhead"><h2>Add one question</h2></div>' . question_form($id, null) . '</div>';
    } else {
        $b .= '<div class="card"><div class="stack"><div class="hint">Save this exam once to unlock question generation, CSV import and the question bank.</div></div></div>';
    }
}

if ($a === 'qedit') {
    $q = one('SELECT * FROM questions WHERE id=?', [(int)get('id')]);
    if (!$q) redirect('exams');
    $exam = one('SELECT * FROM exams WHERE id=?', [$q['exam_id']]);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $d = question_data();
        upd('questions', $d, 'id=?', [$q['id']]);
        audit('question.save', ['id' => $q['id']]); flash('Question updated.');
        redirect('exams', ['a' => 'edit', 'id' => $q['exam_id']]);
    }
    $b .= '<div class="card"><div class="cardhead"><h2>Edit question</h2><a class="btn sm" href="' . u('exams', ['a' => 'edit', 'id' => $exam['id']]) . '">' . icon('arrow-left', 14) . ' Back to ' . e($exam['title']) . '</a></div>' . question_form($exam['id'], $q) . '</div>';
}

if ($a === 'qsave') {
    $examId = (int)get('exam');
    $id = (int)get('id');
    $d = question_data();
    if ($d['text'] === '' || $d['answer'] === '') { flash('Question text and answer are required.', 'bad'); redirect('exams', ['a' => 'edit', 'id' => $examId]); }
    if ($id) { upd('questions', $d, 'id=?', [$id]); } else { ins('questions', $d + ['exam_id' => $examId]); }
    audit('question.save', ['exam' => $examId]); flash('Question saved.');
    redirect('exams', ['a' => 'edit', 'id' => $examId]);
}

if ($a === 'list') {
    $rows = all('SELECT e.*,s.name subject,(SELECT COUNT(*) FROM questions q WHERE q.exam_id=e.id) qc,(SELECT COUNT(*) FROM attempts a WHERE a.exam_id=e.id AND a.status=\'submitted\') ac FROM exams e JOIN subjects s ON s.id=e.subject_id ORDER BY e.created DESC');
    $b .= '<div class="card ai-card"><div class="cardhead"><div><h2>' . icon('sparkles', 18) . ' Build an exam with Groq</h2><span class="muted small">Describe the test — Groq creates the settings and questions as a draft.</span></div><span class="badge brand">AI</span></div>';
    if (!ai_ready()) $b .= '<div class="stack"><div class="hint">' . e(ai_unavailable_reason() ?: 'Configure Groq under Branding & AI.') . '</div></div>';
    else {
        $b .= '<form method="post" action="' . u('exams', ['a' => 'aibuild']) . '" class="stack">' . csrf_field();
        $b .= '<label class="field"><span>What should the exam cover?</span><textarea name="prompt" rows="2" required placeholder="A 15-question Grade 9 biology test on cell structure and transport, 30 minutes, pass mark 60%, include two true/false and one fill-in-the-blank."></textarea></label>';
        $b .= '<div class="grid three"><label class="field"><span>Subject</span><select name="subject_id">';
        foreach ($subjects as $s) $b .= '<option value="' . $s['id'] . '">' . e($s['name']) . '</option>';
        $b .= '</select></label><label class="field"><span>Term</span><input name="term" value="' . e(current_term()) . '"></label><div class="field"><span>&nbsp;</span><button class="btn ai block">' . icon('wand', 16) . ' Draft exam with Groq</button></div></div>';
        $b .= '</form>';
    }
    $b .= '</div>';
    $b .= '<div class="card"><div class="cardhead"><h2>Exams</h2><div class="row"><a class="btn sm" href="' . u('exams', ['a' => 'csvtemplate']) . '">' . icon('download', 14) . ' CSV template</a><a class="btn sm primary" href="' . u('exams', ['a' => 'edit']) . '">' . icon('plus', 15) . ' New exam</a></div></div>';
    if (!$rows) $b .= empty_state('file-text', 'No exams yet', 'Create your first CBT or let Groq draft one from a description.');
    else {
        $b .= '<div class="tablewrap"><table><thead><tr><th>Exam</th><th>Subject</th><th>Mode</th><th>Window</th><th>Q</th><th>Attempts</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($rows as $x) {
            $b .= '<tr><td><b>' . e($x['title']) . '</b><div class="muted small">' . e($x['term']) . ' · ' . ((int)$x['duration'] > 0 ? (int)$x['duration'] . ' min' : 'Untimed') . '</div></td><td>' . e($x['subject']) . '</td><td>' . exam_mode_badge($x) . '</td><td class="muted small">' . e(date('d M H:i', strtotime($x['opens']))) . '<br>→ ' . e(date('d M H:i', strtotime($x['closes']))) . '</td><td>' . (int)$x['qc'] . '</td><td>' . (int)$x['ac'] . '</td><td>' . exam_status_badge($x) . '</td><td class="actions-cell"><a class="btn sm" href="' . u('exams', ['a' => 'edit', 'id' => $x['id']]) . '">Edit</a><a class="btn sm ghost" href="' . act('exams', ['a' => 'del', 'id' => $x['id']]) . '" onclick="return confirm(\'Delete or archive this exam?\')" aria-label="Delete exam">' . icon('trash', 14) . '</a></td></tr>';
        }
        $b .= '</tbody></table></div>';
    }
    $b .= '</div>';
}

function question_data(): array {
    $type = post('type', 'single');
    if (!in_array($type, ['single', 'multi', 'tf', 'fill'], true)) $type = 'single';
    $opts = array_values(array_filter(array_map('trim', preg_split('/\R/', post('options'))), 'strlen'));
    if ($type === 'tf' && !$opts) $opts = ['True', 'False'];
    if ($type === 'fill') $opts = [];
    return ['type' => $type, 'text' => post('text'), 'options' => json_encode($opts), 'answer' => post('answer'), 'points' => max(0.25, (float)post('points', '1')), 'feedback' => post('feedback')];
}
function question_form(int $examId, ?array $q): string {
    $q = $q ?: ['type' => 'single', 'text' => '', 'options' => '', 'answer' => '', 'points' => 1, 'feedback' => ''];
    $opts = json_decode((string)$q['options'], true) ?: [];
    $h = '<form method="post" action="' . u('exams', ['a' => 'qsave', 'exam' => $examId, 'id' => $q['id'] ?? 0]) . '" class="stack">' . csrf_field();
    $h .= '<div class="grid three"><label class="field"><span>Type</span><select name="type"><option value="single"' . ($q['type'] === 'single' ? ' selected' : '') . '>Multiple choice (single)</option><option value="multi"' . ($q['type'] === 'multi' ? ' selected' : '') . '>Multiple choice (multi)</option><option value="tf"' . ($q['type'] === 'tf' ? ' selected' : '') . '>True / False</option><option value="fill"' . ($q['type'] === 'fill' ? ' selected' : '') . '>Fill in the blank</option></select></label><label class="field"><span>Points</span><input type="number" step="0.25" min="0.25" name="points" value="' . e($q['points']) . '"></label><label class="field"><span>Correct answer</span><input name="answer" value="' . e($q['answer']) . '" placeholder="x = 4 | 2,7 | True" required></label></div>';
    $h .= '<label class="field"><span>Question text</span><textarea name="text" rows="2" required>' . e($q['text']) . '</textarea></label>';
    $h .= '<label class="field"><span>Options (one per line — leave blank for fill-in)</span><textarea name="options" rows="4" class="mono">' . e(implode("\n", $opts)) . '</textarea></label>';
    $h .= '<label class="field"><span>Explanation shown after submission</span><textarea name="feedback" rows="2">' . e($q['feedback']) . '</textarea></label>';
    $h .= '<div class="hint">Multi-select answers are comma-separated. Fill-in accepts alternatives separated by <code>|</code>; matching is case-insensitive. Use 0 duration for untimed practice and 0 attempts for unlimited retries.</div>';
    $h .= '<div class="actions"><button class="btn primary">' . icon('save', 15) . ' Save question</button></div></form>';
    return $h;
}

page('Exams & CBT', $b);
