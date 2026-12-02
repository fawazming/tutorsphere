<?php
declare(strict_types=1);
$u = user();
$sub = explode('/', get('r', 'portal/exams'))[1] ?? 'exams';
$term = current_term();
$isParent = role() === 'parent';
$kids = $isParent ? children((int)$u['id']) : [];
$sid = $isParent ? (int)get('child') : (int)$u['id'];
if ($isParent && !$sid && $kids) $sid = (int)$kids[0]['id'];
if ($sid && !can_view_student($sid)) { http_response_code(403); exit('Access denied'); }
$b = '';
if ($isParent) {
    $b .= '<form class="filters" method="get"><input type="hidden" name="r" value="portal/' . e($sub) . '"><label class="field"><span>Child</span><select name="child" onchange="this.form.submit()">';
    foreach ($kids as $k) $b .= '<option value="' . $k['id'] . '"' . ($sid === (int)$k['id'] ? ' selected' : '') . '>' . e($k['name']) . '</option>';
    $b .= '</select></label><label class="field"><span>Term</span><select name="term" onchange="this.form.submit()">';
    foreach (terms() as $t) $b .= '<option' . ($t === $term ? ' selected' : '') . '>' . e($t) . '</option>';
    $b .= '</select></label></form>';
}

if ($sub === 'report') {
    if (!$sid) { $b .= '<div class="card">' . empty_state('users', 'No linked student', 'Contact the administrator to link a student account.') . '</div>'; page('Report Sheet', $b); exit; }
    redirect('scores', ['a' => 'report', 'student' => $sid, 'term' => $term]);
}

if ($sub === 'exams') {
    $exams = all("SELECT e.*,s.name subject,(SELECT COUNT(*) FROM attempts a WHERE a.exam_id=e.id AND a.student_id=? AND a.status='submitted') used FROM exams e JOIN subjects s ON s.id=e.subject_id WHERE e.active=1 AND (e.opens='' OR e.opens IS NULL OR e.opens<=?) AND (e.closes='' OR e.closes IS NULL OR e.closes>=?) ORDER BY e.closes", [$sid, now(), now()]);
    $b .= '<div class="card"><div class="cardhead"><h2>Available CBT tests</h2><span class="muted small">' . e($term) . '</span></div>';
    if (!$exams) $b .= empty_state('file-text', 'No exams open right now', 'Your tutor will publish the next test here.');
    else {
        $b .= '<div class="list">';
        foreach ($exams as $x) {
            $unlimited = (int)$x['attempts'] === 0;
            $left = $unlimited ? 999 : max(0, (int)$x['attempts'] - (int)$x['used']);
            $blocked = setting('restrict_overdue') === '1' && has_overdue($sid);
            $mode = exam_mode($x);
            $b .= '<div class="listrow examrow"><span class="ico">' . icon($mode['icon'], 18) . '</span><span><b>' . e($x['title']) . '</b><small>' . exam_mode_badge($x) . ' ' . e($x['subject']) . ' · ' . (exam_untimed($x) ? 'Untimed' : (int)$x['duration'] . ' min') . ' · ' . ($unlimited ? 'Unlimited tries' : (int)$x['attempts'] . ' attempt(s)') . ' · closes ' . e(date('d M, H:i', strtotime($x['closes']))) . '</small></span><span class="right">';
            if (!$isParent && $left > 0 && !$blocked) $b .= '<a class="btn sm primary" href="' . act('cbt', ['a' => 'start', 'exam' => $x['id']]) . '">' . icon('chevron-right', 14) . ' Start</a>';
            elseif ($isParent) $b .= badge('Student only', 'info');
            else $b .= badge($blocked ? 'Balance due' : ($left > 0 ? 'Ready' : 'Attempts used'), $blocked ? 'bad' : ($left > 0 ? 'ok' : 'info'));
            $b .= '</span></div>';
        }
        $b .= '</div>';
    }
    $b .= '</div>';
    $b .= '<div class="card"><div class="cardhead"><h2>Past results</h2></div><div class="tablewrap"><table><thead><tr><th>Exam</th><th>Mode</th><th>Subject</th><th>Score</th><th>Result</th><th>Date</th><th></th></tr></thead><tbody>';
    $res = all("SELECT a.*,e.title,e.pass_mark,e.closes,e.feedback,e.show_review,s.name subject FROM attempts a JOIN exams e ON e.id=a.exam_id JOIN subjects s ON s.id=e.subject_id WHERE a.student_id=? AND a.status='submitted' ORDER BY a.submitted DESC", [$sid]);
    foreach ($res as $x) {
        $pct = (float)$x['maxscore'] > 0 ? round((float)$x['score'] * 100 / (float)$x['maxscore'], 1) : 0;
        $released = exam_released($x, $x);
        $b .= '<tr><td>' . e($x['title']) . '</td><td>' . exam_mode_badge($x) . '</td><td>' . e($x['subject']) . '</td><td>' . ($released ? e($x['score']) . ' / ' . e($x['maxscore']) : '—') . '</td><td>' . ($released ? badge($pct . '% ' . ($pct >= (float)$x['pass_mark'] ? 'Pass' : 'Fail'), $pct >= (float)$x['pass_mark'] ? 'ok' : 'bad') : badge('Pending release', 'warn')) . '</td><td class="muted small">' . e(date('d M Y', strtotime($x['submitted']))) . '</td><td>' . ($released ? '<a class="btn sm ghost" href="' . u('cbt', ['a' => 'result', 'id' => $x['id']]) . '">' . icon('eye', 14) . ' Review</a>' : '') . '</td></tr>';
    }
    if (!$res) $b .= '<tr><td colspan="7" class="muted">No submitted exams yet.</td></tr>';
    $b .= '</tbody></table></div></div>';
}

if ($sub === 'payments') {
    $claimInvoice = (int)get('claim');
    $invs = $sid ? all('SELECT i.*,(SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=i.id) paid,(SELECT COUNT(*) FROM payment_claims c WHERE c.invoice_id=i.id AND c.status=\'pending\') pending FROM invoices i WHERE i.student_id=? ORDER BY i.created DESC', [$sid]) : [];

    if ($claimInvoice) {
        $inv = one('SELECT * FROM invoices WHERE id=? AND student_id=?', [$claimInvoice, $sid]);
        if (!$inv) { flash('Invoice not found.', 'bad'); redirect('portal/payments', $isParent ? ['child' => $sid] : []); }
        $already = (int)val("SELECT COUNT(*) FROM payment_claims WHERE invoice_id=? AND status='pending'", [$inv['id']]);
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$already) {
            $amt = (float)post('amount');
            $method = post('method', 'Bank transfer');
            if ($amt <= 0) flash('Enter the amount you paid.', 'bad');
            elseif (!in_array($method, payment_methods(), true)) flash('Choose a valid payment method.', 'bad');
            else {
                $proof = upload_private('proof', ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'application/pdf' => 'pdf'], 4194304);
                $id = ins('payment_claims', ['invoice_id' => $inv['id'], 'student_id' => $sid, 'submitted_by' => (int)$u['id'], 'amount' => $amt, 'method' => $method, 'ref' => post('ref'), 'proof' => $proof ?: '', 'note' => post('note'), 'status' => 'pending', 'created' => now()]);
                audit('payment.claim', ['claim' => $id, 'invoice' => $inv['id'], 'amount' => $amt]);
                flash('Payment notification sent. Your tutor will verify it and update the invoice.');
                redirect('portal/payments', $isParent ? ['child' => $sid] : []);
            }
        }
        $paid = (float)val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=?', [$inv['id']]);
        $b .= '<div class="card"><div class="cardhead"><div><h2>' . icon('receipt', 18) . ' Notify payment</h2><span class="muted small">Invoice #' . (int)$inv['id'] . ' · ' . e($inv['term']) . '</span></div><a class="btn sm" href="' . u('portal/payments', $isParent ? ['child' => $sid] : []) . '">' . icon('arrow-left', 14) . ' Back</a></div>';
        $b .= '<div class="stats">' . statbox('Invoice', money($inv['amount'], $inv['currency'])) . statbox('Verified paid', money($paid, $inv['currency'])) . statbox('Balance', money($inv['amount'] - $paid, $inv['currency'])) . '</div>';
        if ($already) $b .= '<div class="stack"><div class="hint">A payment notification is already awaiting verification for this invoice. You will see the update once your tutor confirms it.</div></div>';
        else {
            $b .= '<form method="post" class="stack" enctype="multipart/form-data">' . csrf_field();
            $b .= '<div class="hint">' . e(setting('payment_instructions')) . '</div>';
            $b .= '<div class="grid two"><label class="field"><span>Amount paid</span><input type="number" step="0.01" name="amount" value="' . max(0, $inv['amount'] - $paid) . '" required></label><label class="field"><span>Date / method</span><select name="method">';
            foreach (payment_methods() as $m) $b .= '<option>' . e($m) . '</option>';
            $b .= '</select></label></div>';
            $b .= '<div class="grid two"><label class="field"><span>Payment reference</span><input name="ref" placeholder="Bank reference, transaction ID…" required></label><label class="field"><span>Proof (optional)</span><input type="file" name="proof" accept="image/*,application/pdf"></label></div>';
            $b .= '<label class="field"><span>Message to your tutor</span><textarea name="note" rows="2" placeholder="Paid from my GTBank account ending 1234 on 5 May."></textarea></label>';
            $b .= '<button class="btn primary">' . icon('send', 15) . ' Send for manual verification</button></form>';
        }
        $b .= '</div>';
        page('Notify payment', $b);
        exit;
    }

    $total = array_sum(array_column($invs, 'amount'));
    $paid = array_sum(array_column($invs, 'paid'));
    $b .= '<div class="stats">' . statbox('Billed', money($total), 'invoices', 'receipt') . statbox('Verified paid', money($paid), 'received', 'check-circle') . statbox('Balance', money($total - $paid), 'outstanding', 'wallet') . '</div>';
    $b .= '<div class="card"><div class="cardhead"><h2>Invoices & receipts</h2></div><div class="tablewrap"><table><thead><tr><th>Term</th><th>Amount</th><th>Verified paid</th><th>Balance</th><th>Due</th><th>Status</th><th></th></tr></thead><tbody>';
    foreach ($invs as $i) {
        $bal = (float)$i['amount'] - (float)$i['paid'];
        $b .= '<tr><td>' . e($i['term']) . ((int)$i['pending'] ? ' ' . badge('verifying', 'warn') : '') . '</td><td>' . e(money($i['amount'], $i['currency'])) . '</td><td>' . e(money($i['paid'], $i['currency'])) . '</td><td>' . e(money($bal, $i['currency'])) . '</td><td class="muted small">' . e($i['due']) . '</td><td>' . status_badge(invoice_status($i)) . '</td><td class="actions-cell">' . ($bal > 0 && !(int)$i['pending'] ? '<a class="btn sm primary" href="' . u('portal/payments', array_merge($isParent ? ['child' => $sid] : [], ['claim' => $i['id']])) . '">' . icon('send', 14) . ' Notify payment</a> ' : '') . '<a class="btn sm" href="' . u('payments', ['a' => 'receipt', 'id' => $i['id']]) . '">' . icon('receipt', 14) . ' Receipt</a></td></tr>';
    }
    if (!$invs) $b .= '<tr><td colspan="7" class="muted">No invoices on file.</td></tr>';
    $b .= '</tbody></table></div>';
    $b .= '<div class="stack"><div class="hint">' . e(setting('payment_instructions')) . '</div></div></div>';

    $claims = $sid ? all("SELECT c.*,i.term,i.currency FROM payment_claims c JOIN invoices i ON i.id=c.invoice_id WHERE c.student_id=? ORDER BY c.id DESC LIMIT 20", [$sid]) : [];
    if ($claims) {
        $b .= '<div class="card"><div class="cardhead"><h2>Payment notifications</h2><span class="muted small">Verified manually by your tutor</span></div><div class="tablewrap"><table><thead><tr><th>Date</th><th>Invoice</th><th>Amount</th><th>Reference</th><th>Status</th><th>Note</th></tr></thead><tbody>';
        foreach ($claims as $c) {
            $b .= '<tr><td class="muted small">' . e(date('d M Y, H:i', strtotime($c['created']))) . '</td><td>' . e($c['term']) . ' #' . (int)$c['invoice_id'] . '</td><td>' . e(money($c['amount'], $c['currency'])) . '</td><td class="muted small">' . e($c['ref'] ?: '—') . '</td><td>' . claim_status_badge($c['status']) . '</td><td class="muted small">' . e($c['review_note'] ?: '') . '</td></tr>';
        }
        $b .= '</tbody></table></div></div>';
    }
}

page(ucfirst($sub === 'exams' ? 'My Exams' : ($sub === 'payments' ? 'Fees & Receipts' : $sub)), $b);
