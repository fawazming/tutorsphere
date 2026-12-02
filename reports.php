<?php
declare(strict_types=1);
if (role() !== 'admin') { http_response_code(403); exit('Admin only'); }
$a = get('a', 'list');
$b = '';

function report_post_config(): array {
    $c = [];
    foreach (report_defaults() as $k => $d) {
        if (is_int($d)) $c[$k] = isset($_POST[$k]) ? 1 : 0;
        else $c[$k] = post($k, (string)$d);
    }
    return $c;
}

if ($a === 'default') {
    q('UPDATE report_templates SET is_default=0');
    upd('report_templates', ['is_default' => 1, 'updated' => now()], 'id=?', [(int)get('id')]);
    audit('report.default', ['id' => (int)get('id')]);
    flash('Default report template updated.');
    redirect('reports');
}

if ($a === 'delete') {
    $id = (int)get('id');
    $row = $id ? one('SELECT * FROM report_templates WHERE id=?', [$id]) : null;
    if ($row) {
        $count = (int)val('SELECT COUNT(*) FROM report_templates');
        if ($count <= 1) flash('Keep at least one report template.', 'bad');
        else {
            del('report_templates', 'id=?', [$id]);
            if ((int)$row['is_default']) {
                $first = one('SELECT id FROM report_templates ORDER BY id LIMIT 1');
                if ($first) upd('report_templates', ['is_default' => 1], 'id=?', [$first['id']]);
            }
            audit('report.delete', ['id' => $id]);
            flash('Template deleted.');
        }
    }
    redirect('reports');
}

if ($a === 'duplicate') {
    $row = one('SELECT * FROM report_templates WHERE id=?', [(int)get('id')]);
    if ($row) {
        ins('report_templates', ['name' => $row['name'] . ' copy', 'config' => $row['config'], 'is_default' => 0, 'created' => now(), 'updated' => now()]);
        audit('report.duplicate', ['from' => $row['id']]);
        flash('Template duplicated.');
    }
    redirect('reports');
}

if ($a === 'preview') {
    $id = (int)get('id');
    $cfg = report_config($id ?: null);
    $sid = (int)get('student');
    if (!$sid) $sid = (int)(val("SELECT id FROM users WHERE role='student' ORDER BY name LIMIT 1") ?: 0);
    if (!$sid) { page('Report preview', '<div class="card">' . empty_state('users', 'No students yet', 'Add a student to preview the report sheet.') . '</div>', ['layout' => 'bare']); exit; }
    $term = current_term();
    $b .= '<div class="previewbar noprint"><div class="row"><a class="btn sm" href="' . u('reports', ['a' => 'edit', 'id' => $id]) . '">' . icon('arrow-left', 16) . ' Back to designer</a>';
    $b .= '<label class="field inlinefield"><span>Student</span><select onchange="location.href=this.value">';
    foreach (all("SELECT id,name FROM users WHERE role='student' ORDER BY name") as $s) {
        $b .= '<option value="' . u('reports', ['a' => 'preview', 'id' => $id, 'student' => $s['id']]) . '"' . ($sid === (int)$s['id'] ? ' selected' : '') . '>' . e($s['name']) . '</option>';
    }
    $b .= '</select></label><button class="btn sm primary" onclick="window.print()">' . icon('printer', 16) . ' Print / PDF</button></div></div>';
    $b .= render_report_sheet($sid, $term, $cfg);
    page('Report preview', $b, ['layout' => 'bare', 'print_css' => report_print_css($cfg)]);
    exit;
}

if ($a === 'edit') {
    $id = (int)get('id');
    $row = $id ? one('SELECT * FROM report_templates WHERE id=?', [$id]) : null;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $c = report_post_config();
        $aiNote = ''; $err = '';
        $prompt = post('ai_prompt');
        if ($prompt !== '') {
            if (!ai_ready()) {
                $err = 'Design saved, but AI is not configured: ' . ai_unavailable_reason();
            } else {
                try {
                    $changes = ai_report_theme($prompt, $c, report_allowed_keys());
                    foreach ($changes as $k => $v) if (array_key_exists($k, report_defaults())) $c[$k] = $v;
                    $aiNote = ' Groq applied the requested design.';
                    audit('report.ai_design', ['prompt' => mb_substr($prompt, 0, 200)]);
                } catch (Throwable $ex) {
                    $err = 'Design saved, but Groq could not apply the AI theme: ' . $ex->getMessage();
                }
            }
        }
        $c = report_normalize_config($c);
        $name = post('name') ?: 'Untitled template';
        $data = ['name' => $name, 'config' => json_encode($c, JSON_UNESCAPED_UNICODE), 'updated' => now()];
        if ($row) upd('report_templates', $data, 'id=?', [$row['id']]);
        else {
            $data['created'] = now();
            $data['is_default'] = (int)val('SELECT COUNT(*) FROM report_templates') === 0 ? 1 : 0;
            $id = ins('report_templates', $data);
        }
        if (isset($_POST['make_default'])) {
            q('UPDATE report_templates SET is_default=0');
            upd('report_templates', ['is_default' => 1], 'id=?', [$id]);
        }
        audit('report.save', ['id' => $id, 'name' => $name]);
        flash($err !== '' ? $err : ('Report template saved.' . $aiNote), $err !== '' ? 'bad' : 'ok');
        redirect('reports', ['a' => 'edit', 'id' => $id]);
    }
    $config = $row ? report_normalize_config(json_decode((string)$row['config'], true) ?: []) : report_defaults();
    $id = $row ? (int)$row['id'] : 0;
    $b .= '<div class="card"><div class="cardhead"><div><h2>' . ($id ? 'Edit template' : 'New report template') . '</h2><span class="muted small">Design once, reuse for every student and term.</span></div><div class="row"><a class="btn sm" href="' . u('reports') . '">' . icon('arrow-left', 15) . ' All templates</a>';
    if ($id) $b .= '<a class="btn sm" target="_blank" href="' . u('reports', ['a' => 'preview', 'id' => $id]) . '">' . icon('eye', 15) . ' Preview</a>';
    $b .= '</div></div><form method="post" action="' . u('reports', ['a' => 'edit', 'id' => $id]) . '" class="stack">' . csrf_field();
    $b .= '<div class="grid three"><label class="field"><span>Template name</span><input name="name" value="' . e($row['name'] ?? 'New template') . '" required></label>';
    $b .= '<label class="field"><span>Report title</span><input name="title" value="' . e($config['title']) . '"></label>';
    $b .= '<label class="field"><span>Subtitle</span><input name="subtitle" value="' . e($config['subtitle']) . '"></label></div>';

    $b .= '<div class="card sub"><div class="cardhead"><h3>' . icon('wand', 17) . ' Design with AI</h3><span class="badge brand">Groq</span></div><div class="stack">';
    $b .= '<label class="field"><span>Describe the design you want</span><textarea name="ai_prompt" rows="2" placeholder="A clean navy and gold A4 report for a Quran academy, serif headings, signature and stamp, no CBT column, show position."></textarea></label>';
    $b .= '<div class="hint">' . (ai_ready() ? 'Groq will update the fields below to match your description when you save.' : 'AI is not configured yet — ' . e(ai_unavailable_reason() ?: 'add an API key under Branding & AI.')) . '</div>';
    $b .= '</div></div>';

    $b .= '<div class="grid three"><label class="field"><span>Layout</span><select name="layout">';
    foreach (['classic' => 'Classic academic', 'modern' => 'Modern banded', 'minimal' => 'Minimal print', 'bold' => 'Bold statement'] as $k => $lbl) $b .= '<option value="' . $k . '"' . ($config['layout'] === $k ? ' selected' : '') . '>' . e($lbl) . '</option>';
    $b .= '</select></label><label class="field"><span>Paper</span><select name="paper">';
    foreach (['A4', 'Letter'] as $p) $b .= '<option' . ($config['paper'] === $p ? ' selected' : '') . '>' . $p . '</option>';
    $b .= '</select></label><label class="field"><span>Orientation</span><select name="orientation">';
    foreach (['portrait', 'landscape'] as $p) $b .= '<option' . ($config['orientation'] === $p ? ' selected' : '') . '>' . ucfirst($p) . '</option>';
    $b .= '</select></label></div>';
    $b .= '<div class="grid three"><label class="field"><span>Typeface</span><select name="font">';
    foreach (['sans' => 'Sans (modern)', 'serif' => 'Serif (academic)', 'mono' => 'Mono (technical)'] as $k => $lbl) $b .= '<option value="' . $k . '"' . ($config['font'] === $k ? ' selected' : '') . '>' . e($lbl) . '</option>';
    $b .= '</select></label><label class="field"><span>Accent colour</span><input type="color" name="accent" value="' . e($config['accent']) . '"></label>';
    $b .= '<label class="field"><span>Signature label</span><input name="signature_label" value="' . e($config['signature_label']) . '" placeholder="' . e(setting('signature')) . '"></label></div>';

    $b .= '<div class="card sub"><div class="cardhead"><h3>Visible fields</h3></div><div class="checks pad">';
    $flags = [
        'show_logo' => 'Brand logo', 'show_brand' => 'Brand tagline', 'show_contact' => 'Contact details', 'show_term' => 'Term / session',
        'show_issued' => 'Issue date', 'show_code' => 'Subject code', 'show_cbt' => 'CBT score', 'show_assess' => 'Assessment score',
        'show_total' => 'Total score', 'show_grade' => 'Grade', 'show_pass' => 'Pass status', 'show_remark' => 'Subject remarks',
        'show_average' => 'Overall average', 'show_subjects' => 'Subject count', 'show_activity' => 'CBT submission count',
        'show_rank' => 'Class position', 'show_signature' => 'Signature line', 'show_stamp' => 'Stamp line', 'show_footer' => 'Footer',
        'show_watermark' => 'Watermark', 'show_legend' => 'Grading legend', 'show_note' => 'Custom note',
    ];
    foreach ($flags as $k => $lbl) $b .= '<label class="check"><input type="checkbox" name="' . $k . '" value="1"' . ((int)$config[$k] ? ' checked' : '') . '> ' . e($lbl) . '</label>';
    $b .= '</div></div>';

    $b .= '<div class="grid two"><label class="field"><span>Watermark text</span><input name="watermark" value="' . e($config['watermark']) . '" placeholder="CONFIDENTIAL"></label>';
    $b .= '<label class="field"><span>Remark column label</span><input name="remark_label" value="' . e($config['remark_label']) . '"></label></div>';
    $b .= '<label class="field"><span>Custom grade scale (optional, one per line: <code>A = 75</code>)</span><textarea name="grade_scale" rows="4" class="mono">' . e($config['grade_scale']) . '</textarea></label>';
    $b .= '<label class="field"><span>Footer line</span><input name="footer" value="' . e($config['footer']) . '" placeholder="' . e(setting('footer')) . '"></label>';
    $b .= '<label class="field"><span>Note printed on the report</span><textarea name="note" rows="2">' . e($config['note']) . '</textarea></label>';
    $b .= '<label class="field"><span>Advanced print CSS (optional)</span><textarea name="custom_css" rows="4" class="mono" placeholder=".reporttable td{padding:6px}">' . e($config['custom_css']) . '</textarea></label>';
    $b .= '<label class="check"><input type="checkbox" name="make_default" value="1"> Make this the default template</label>';
    $b .= '<div class="actions"><button class="btn primary">' . icon('save', 16) . ' Save template</button><a class="btn" href="' . u('reports') . '">Cancel</a></div></form></div>';

    if ($id) {
        $sid = (int)(val("SELECT id FROM users WHERE role='student' ORDER BY name LIMIT 1") ?: 0);
        if ($sid) {
            $b .= '<div class="card"><div class="cardhead"><h2>Live preview</h2><a class="btn sm" target="_blank" href="' . u('reports', ['a' => 'preview', 'id' => $id]) . '">' . icon('external', 15) . ' Open print preview</a></div><div class="reportpreview">' . render_report_sheet($sid, current_term(), $config) . '</div></div>';
        }
    }
    page('Report designer', $b);
    exit;
}

/* list */
$templates = all('SELECT * FROM report_templates ORDER BY is_default DESC, id');
$b .= '<div class="card"><div class="cardhead"><div><h2>Report templates</h2><span class="muted small">Build configurable, AI-designed report sheets for students and parents.</span></div><a class="btn sm primary" href="' . u('reports', ['a' => 'edit']) . '">' . icon('plus', 15) . ' New template</a></div>';
$b .= '<div class="tablewrap"><table><thead><tr><th>Template</th><th>Layout</th><th>Fields</th><th>Default</th><th></th></tr></thead><tbody>';
foreach ($templates as $t) {
    $c = report_normalize_config(json_decode((string)$t['config'], true) ?: []);
    $cols = [];
    if ($c['show_cbt']) $cols[] = 'CBT';
    if ($c['show_assess']) $cols[] = 'Assessments';
    if ($c['show_total']) $cols[] = 'Total';
    if ($c['show_grade']) $cols[] = 'Grade';
    if ($c['show_remark']) $cols[] = 'Remarks';
    $b .= '<tr><td><b>' . e($t['name']) . '</b><div class="muted small">' . e($c['title']) . ' · ' . e($c['paper']) . ' ' . e($c['orientation']) . '</div></td>';
    $b .= '<td><span class="swatch" style="background:' . e($c['accent']) . '"></span> ' . e(ucfirst($c['layout'])) . '</td>';
    $b .= '<td class="muted small">' . e(implode(' · ', $cols) ?: 'Subject only') . '</td>';
    $b .= '<td>' . ((int)$t['is_default'] ? badge('Default', 'ok') : '') . '</td>';
    $b .= '<td class="actions-cell"><a class="btn sm" href="' . u('reports', ['a' => 'edit', 'id' => $t['id']]) . '">' . icon('edit', 14) . ' Design</a>';
    $b .= '<a class="btn sm ghost" target="_blank" href="' . u('reports', ['a' => 'preview', 'id' => $t['id']]) . '">' . icon('eye', 14) . ' Preview</a>';
    $b .= '<a class="btn sm ghost" href="' . act('reports', ['a' => 'duplicate', 'id' => $t['id']]) . '">' . icon('copy', 14) . '</a>';
    if (!(int)$t['is_default']) $b .= '<a class="btn sm ghost" href="' . act('reports', ['a' => 'default', 'id' => $t['id']]) . '">Make default</a>';
    $b .= '<a class="btn sm ghost" href="' . act('reports', ['a' => 'delete', 'id' => $t['id']]) . '" onclick="return confirm(\'Delete this template?\')">' . icon('trash', 14) . '</a></td></tr>';
}
$b .= '</tbody></table></div></div>';
$b .= '<div class="card"><div class="cardhead"><h2>How it works</h2></div><div class="stack muted small"><p>Score sheets and parent portals use the default template. Open any student score sheet and choose <b>Report sheet</b> to print it.</p><p>Set subject grade bands on each subject, or override them per template. The AI designer only changes design fields — never student marks.</p></div></div>';
page('Report Designer', $b);
