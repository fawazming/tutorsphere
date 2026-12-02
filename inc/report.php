<?php
declare(strict_types=1);

function report_defaults(): array {
    return [
        'title' => 'Report Sheet',
        'subtitle' => 'Academic progress report',
        'layout' => 'classic',
        'paper' => 'A4',
        'orientation' => 'portrait',
        'accent' => '#4f46e5',
        'font' => 'sans',
        'show_logo' => 1,
        'show_brand' => 1,
        'show_contact' => 1,
        'show_term' => 1,
        'show_issued' => 1,
        'show_cbt' => 1,
        'show_assess' => 1,
        'show_total' => 1,
        'show_grade' => 1,
        'show_remark' => 1,
        'show_code' => 0,
        'show_pass' => 0,
        'show_average' => 1,
        'show_subjects' => 1,
        'show_activity' => 1,
        'show_rank' => 0,
        'show_signature' => 1,
        'show_stamp' => 1,
        'show_footer' => 1,
        'show_watermark' => 0,
        'show_legend' => 1,
        'show_note' => 1,
        'footer' => '',
        'note' => '',
        'watermark' => '',
        'signature_label' => '',
        'stamp_label' => '',
        'remark_label' => 'Tutor remark',
        'grade_scale' => '',
        'custom_css' => '',
    ];
}

function report_allowed_keys(): array {
    return [
        'title' => 'string, max 60 chars', 'subtitle' => 'string, max 100 chars',
        'layout' => 'enum: classic, modern, minimal, bold', 'paper' => 'enum: A4, Letter',
        'orientation' => 'enum: portrait, landscape', 'accent' => 'hex colour like #2563eb',
        'font' => 'enum: sans, serif, mono',
        'show_logo' => '0 or 1', 'show_brand' => '0 or 1', 'show_contact' => '0 or 1', 'show_term' => '0 or 1',
        'show_issued' => '0 or 1', 'show_cbt' => '0 or 1', 'show_assess' => '0 or 1', 'show_total' => '0 or 1',
        'show_grade' => '0 or 1', 'show_remark' => '0 or 1', 'show_code' => '0 or 1', 'show_pass' => '0 or 1',
        'show_average' => '0 or 1', 'show_subjects' => '0 or 1', 'show_activity' => '0 or 1', 'show_rank' => '0 or 1',
        'show_signature' => '0 or 1', 'show_stamp' => '0 or 1', 'show_footer' => '0 or 1', 'show_watermark' => '0 or 1',
        'show_legend' => '0 or 1', 'show_note' => '0 or 1',
        'footer' => 'string, max 160 chars', 'note' => 'string, max 300 chars', 'watermark' => 'string, max 40 chars',
        'signature_label' => 'string, max 50 chars', 'stamp_label' => 'string, max 50 chars',
        'remark_label' => 'string, max 40 chars', 'grade_scale' => 'string, one Grade=minimum% per line',
        'custom_css' => 'string of print CSS, max 800 chars',
    ];
}

function report_normalize_config(array $c): array {
    $d = report_defaults();
    $out = $d;
    foreach ($d as $k => $def) {
        if (!array_key_exists($k, $c)) continue;
        $v = $c[$k];
        if (is_int($def)) {
            $out[$k] = in_array($v, [1, '1', true, 'on', 'yes'], true) ? 1 : 0;
        } elseif ($k === 'layout') {
            $out[$k] = in_array($v, ['classic', 'modern', 'minimal', 'bold'], true) ? $v : $def;
        } elseif ($k === 'paper') {
            $out[$k] = in_array($v, ['A4', 'Letter'], true) ? $v : $def;
        } elseif ($k === 'orientation') {
            $out[$k] = in_array($v, ['portrait', 'landscape'], true) ? $v : $def;
        } elseif ($k === 'font') {
            $out[$k] = in_array($v, ['sans', 'serif', 'mono'], true) ? $v : $def;
        } elseif ($k === 'accent') {
            $out[$k] = preg_match('/^#[0-9a-fA-F]{6}$/', (string)$v) ? strtolower((string)$v) : $def;
        } elseif ($k === 'custom_css') {
            $out[$k] = mb_substr(preg_replace('/<\/style/i', '', (string)$v) ?? '', 0, 1200);
        } elseif (in_array($k, ['footer', 'note', 'watermark', 'signature_label', 'stamp_label', 'remark_label', 'title', 'subtitle', 'grade_scale'], true)) {
            $out[$k] = mb_substr(trim((string)$v), 0, $k === 'note' ? 300 : 160);
        }
    }
    if (!($out['show_cbt'] || $out['show_assess'] || $out['show_total'] || $out['show_grade'] || $out['show_remark'] || $out['show_code'] || $out['show_pass'])) {
        $out['show_total'] = 1;
        $out['show_grade'] = 1;
    }
    return $out;
}

function report_template_row(?int $id): ?array {
    if ($id) {
        $r = one('SELECT * FROM report_templates WHERE id=?', [$id]);
        if ($r) return $r;
    }
    return one('SELECT * FROM report_templates ORDER BY is_default DESC, id LIMIT 1');
}

function report_config(?int $tplId = null): array {
    $row = report_template_row($tplId);
    $c = $row ? (json_decode((string)$row['config'], true) ?: []) : [];
    return report_normalize_config($c);
}

function report_scale_from_config(array $cfg, ?string $subjectScale): array {
    if (trim((string)($cfg['grade_scale'] ?? '')) !== '') {
        $out = [];
        foreach (preg_split('/\R/', (string)$cfg['grade_scale']) as $line) {
            $p = explode('=', $line, 2);
            if (count($p) === 2 && trim($p[0]) !== '') $out[] = [trim($p[0]), (float)$p[1]];
        }
        if ($out) return $out;
    }
    return json_decode((string)$subjectScale, true) ?: [['A', 75], ['B', 65], ['C', 55], ['D', 45], ['F', 0]];
}

function report_rank(int $sid, string $term): array {
    $averages = [];
    foreach (all("SELECT id,name FROM users WHERE role='student' AND active=1") as $s) {
        $avg = report_average(report_rows((int)$s['id'], $term));
        if ($avg !== null) $averages[] = ['id' => (int)$s['id'], 'avg' => $avg];
    }
    usort($averages, fn($a, $b) => $b['avg'] <=> $a['avg']);
    foreach ($averages as $i => $a) if ($a['id'] === $sid) return [$i + 1, count($averages)];
    return [0, count($averages)];
}

function render_report_sheet(int $sid, string $term, array $cfg, array $opts = []): string {
    $stu = one('SELECT * FROM users WHERE id=?', [$sid]);
    if (!$stu) return '<div class="card"><p class="muted">Student not found.</p></div>';
    $rows = report_rows($sid, $term);
    $avg = report_average($rows);
    $overall = one('SELECT body FROM remarks WHERE student_id=? AND subject_id=0 AND term=?', [$sid, $term]);
    $accent = $cfg['accent'];
    $css = '--ra:' . $accent . ';';
    if ($cfg['custom_css'] !== '') $css .= $cfg['custom_css'];
    $logo = $cfg['show_logo'] ? (string)setting('logo', '') : '';
    $brand = (string)setting('brand', 'Tutor Sphere');
    $act = (int)val("SELECT COUNT(*) FROM attempts a JOIN exams e ON e.id=a.exam_id WHERE a.student_id=? AND e.term=? AND a.status='submitted'", [$sid, $term]);
    [$rank, $rankTotal] = ($cfg['show_rank'] || $cfg['show_activity']) ? report_rank($sid, $term) : [0, 0];

    $cols = [['subject', 'Subject']];
    if ($cfg['show_code']) $cols[] = ['code', 'Code'];
    if ($cfg['show_cbt']) $cols[] = ['cbt', 'CBT'];
    if ($cfg['show_assess']) $cols[] = ['assess', 'Assessments'];
    if ($cfg['show_total']) $cols[] = ['total', 'Total'];
    if ($cfg['show_grade']) $cols[] = ['grade', 'Grade'];
    if ($cfg['show_pass']) $cols[] = ['pass', 'Status'];
    if ($cfg['show_remark']) $cols[] = ['remark', $cfg['remark_label']];

    $h = '<div class="report tpl-' . e($cfg['layout']) . ' font-' . e($cfg['font']) . ' paper-' . e(strtolower($cfg['paper'])) . ' ' . e($cfg['orientation']) . '" style="' . e($css) . '">';
    if ($cfg['show_watermark'] && trim($cfg['watermark']) !== '') $h .= '<div class="watermark">' . e($cfg['watermark']) . '</div>';
    $h .= '<header class="reporthead"><div class="rhleft">';
    if ($logo) $h .= '<img class="reportlogo" src="' . e($logo) . '" alt="">';
    elseif ($cfg['show_logo']) $h .= '<span class="reportmark">' . e(mb_substr($brand, 0, 1)) . '</span>';
    $h .= '<div><span class="reportbrand">' . e($brand) . '</span>';
    if ($cfg['show_brand'] && setting('tagline')) $h .= '<span class="reporttag">' . e(setting('tagline')) . '</span>';
    $h .= '<h2>' . e($cfg['title']) . '</h2>';
    if (trim($cfg['subtitle']) !== '') $h .= '<p class="muted">' . e($cfg['subtitle']) . '</p>';
    $h .= '</div></div><div class="reportstudent"><b>' . e($stu['name']) . '</b><span>' . e($stu['email']) . '</span>';
    if ($cfg['show_term']) $h .= '<span class="reportterm">' . e($term) . '</span>';
    if ($cfg['show_issued']) $h .= '<span>Issued ' . e(date('d M Y')) . '</span>';
    if ($cfg['show_contact'] && setting('contact')) $h .= '<span>' . e(setting('contact')) . '</span>';
    $h .= '</div></header>';

    $h .= '<div class="tablewrap"><table class="reporttable"><thead><tr>';
    foreach ($cols as $c) $h .= '<th' . ($c[0] === 'remark' ? ' class="wide"' : '') . '>' . e($c[1]) . '</th>';
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $scale = report_scale_from_config($cfg, $r['subject']['scale'] ?? '');
        $grade = $r['total'] === null ? '—' : grade_for((float)$r['total'], json_encode($scale));
        $passed = $r['total'] !== null && (float)$r['total'] >= (float)($r['subject']['pass_mark'] ?? 50);
        $h .= '<tr>';
        foreach ($cols as $c) {
            switch ($c[0]) {
                case 'subject': $h .= '<td><b>' . e($r['subject']['name']) . '</b></td>'; break;
                case 'code': $h .= '<td class="muted">' . e($r['subject']['code'] ?? '') . '</td>'; break;
                case 'cbt': $h .= '<td>' . ($r['exam'] !== null ? e((string)$r['exam']) . '%' : '—') . '</td>'; break;
                case 'assess': $h .= '<td>' . ($r['assess'] !== null ? e((string)$r['assess']) . '%' : '—') . '</td>'; break;
                case 'total': $h .= '<td><b>' . ($r['total'] !== null ? e((string)$r['total']) . '%' : '—') . '</b></td>'; break;
                case 'grade': $h .= '<td><span class="gradebadge ' . ($passed ? 'ok' : 'bad') . '">' . e($grade) . '</span></td>'; break;
                case 'pass': $h .= '<td>' . ($r['total'] === null ? '—' : ($passed ? 'Pass' : 'Below pass')) . '</td>'; break;
                case 'remark': $h .= '<td class="small">' . e($r['remark']) . '</td>'; break;
            }
        }
        $h .= '</tr>';
    }
    if (!$rows) $h .= '<tr><td colspan="' . count($cols) . '" class="muted">No scores recorded for this term.</td></tr>';
    $h .= '</tbody></table></div>';

    $sum = [];
    if ($cfg['show_average']) $sum[] = ['Overall average', $avg !== null ? $avg . '%' : '—'];
    if ($cfg['show_grade']) $sum[] = ['Grade', grade_for($avg, json_encode(report_scale_from_config($cfg, null)))];
    if ($cfg['show_subjects']) $sum[] = ['Subjects', (string)count($rows)];
    if ($cfg['show_activity']) $sum[] = ['CBT submissions', (string)$act];
    if ($cfg['show_rank'] && $rank > 0) $sum[] = ['Position', $rank . ' of ' . $rankTotal];
    if ($sum) {
        $h .= '<div class="reportsum">';
        foreach ($sum as $x) $h .= '<div><span>' . e($x[0]) . '</span><b>' . e($x[1]) . '</b></div>';
        $h .= '</div>';
    }
    if ($cfg['show_remark'] && $overall && trim((string)$overall['body']) !== '') {
        $h .= '<div class="reportremark"><span>Overall remark</span><p>' . e($overall['body']) . '</p></div>';
    }
    if ($cfg['show_note'] && trim($cfg['note']) !== '') $h .= '<div class="reportnote">' . e($cfg['note']) . '</div>';
    if ($cfg['show_legend'] && $cfg['show_grade']) {
        $scale = report_scale_from_config($cfg, null);
        $h .= '<div class="reportlegend">Grading: ' . e(implode(' · ', array_map(fn($b) => $b[0] . ' ≥ ' . $b[1] . '%', $scale))) . '</div>';
    }
    if ($cfg['show_signature'] || $cfg['show_stamp']) {
        $h .= '<div class="signrow">';
        if ($cfg['show_signature']) $h .= '<div><span>' . e($cfg['signature_label'] ?: setting('signature', 'Tutor Signature')) . '</span><i></i></div>';
        if ($cfg['show_stamp']) $h .= '<div><span>' . e($cfg['stamp_label'] ?: setting('stamp', 'Official Stamp')) . '</span><i></i></div>';
        $h .= '</div>';
    }
    if ($cfg['show_footer']) $h .= '<footer class="reportfoot">' . e(trim($cfg['footer']) !== '' ? $cfg['footer'] : setting('footer', '')) . '</footer>';
    $h .= '</div>';
    return $h;
}

function report_print_css(array $cfg): string {
    return '@page{size:' . $cfg['paper'] . ' ' . $cfg['orientation'] . ';margin:12mm}';
}
