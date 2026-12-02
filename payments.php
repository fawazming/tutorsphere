<?php
declare(strict_types=1);
$a = get('a', 'list');
$term = current_term();
$b = '';

/* ---------- private payment proof ---------- */
if ($a === 'proof') {
    $claim = one('SELECT * FROM payment_claims WHERE id=?', [(int)get('id')]);
    if (!$claim || !can_view_student((int)$claim['student_id']) || $claim['proof'] === '') { http_response_code(404); exit('Not found'); }
    send_private_proof($claim['proof']);
}

/* ---------- printable receipt (owner / parent / staff) ---------- */
if ($a === 'receipt') {
    $inv = one('SELECT i.*,u.name FROM invoices i JOIN users u ON u.id=i.student_id WHERE i.id=?', [(int)get('id')]);
    if (!$inv || !can_view_student((int)$inv['student_id'])) { http_response_code(403); exit('Access denied'); }
    $pays = all('SELECT * FROM payments WHERE invoice_id=? ORDER BY paid_at', [$inv['id']]);
    $paid = array_sum(array_column($pays, 'amount'));
    $b = '<div class="report receipt"><div class="reporthead"><div><span class="pill">' . e(setting('brand')) . '</span><h2>Payment Receipt</h2><p class="muted">Invoice #' . e($inv['id']) . ' · ' . e($inv['term']) . '</p></div><div class="reportstudent"><b>' . e($inv['name']) . '</b><span>Issued ' . e(date('d M Y')) . '</span><span>' . e(setting('contact')) . '</span></div></div>';
    $b .= '<div class="reportsum"><div><span>Invoice total</span><b>' . e(money($inv['amount'], $inv['currency'])) . '</b></div><div><span>Paid</span><b>' . e(money($paid, $inv['currency'])) . '</b></div><div><span>Balance</span><b>' . e(money($inv['amount'] - $paid, $inv['currency'])) . '</b></div><div><span>Status</span><b>' . e(ucfirst(invoice_status($inv))) . '</b></div></div>';
    $b .= '<div class="tablewrap"><table class="reporttable"><thead><tr><th>Date</th><th>Method</th><th>Reference</th><th>Amount</th></tr></thead><tbody>';
    foreach ($pays as $p) $b .= '<tr><td>' . e($p['paid_at']) . '</td><td>' . e($p['method']) . '</td><td>' . e($p['ref']) . '</td><td>' . e(money($p['amount'], $inv['currency'])) . '</td></tr>';
    if (!$pays) $b .= '<tr><td colspan="4" class="muted">No verified payments recorded yet.</td></tr>';
    $b .= '</tbody></table></div>';
    $b .= '<div class="signrow"><div><span>' . e(setting('signature', 'Authorized Signature')) . '</span><i></i></div><div><span>' . e(setting('stamp', 'Official Stamp')) . '</span><i></i></div></div>';
    $b .= '<div class="actions noprint"><button class="btn primary" onclick="window.print()">' . icon('printer', 15) . ' Print / Save PDF</button><a class="btn" href="' . u(role() === 'admin' || role() === 'staff' ? 'payments' : 'portal/payments') . '">Back</a></div></div>';
    page('Receipt', $b, ['layout' => 'bare']);
    exit;
}

require_perm('payments');
$students = scope_students();
$ids = array_column($students, 'id');
$in = $ids ? implode(',', array_map('intval', $ids)) : '0';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'add') {
    $d = ['student_id' => (int)post('student_id'), 'term' => post('term', $term), 'amount' => max(0, (float)post('amount')), 'currency' => post('currency', setting('currency', 'USD')), 'status' => 'pending', 'due' => post('due', date('Y-m-d')), 'created' => now()];
    if (!in_array($d['student_id'], array_map('intval', $ids), true)) { flash('Student not available.', 'bad'); redirect('payments'); }
    ins('invoices', $d);
    audit('invoice.add', $d); flash('Invoice created.');
    redirect('payments');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'pay') {
    $inv = one('SELECT * FROM invoices WHERE id=?', [(int)post('invoice_id')]);
    if ($inv && in_array((int)$inv['student_id'], array_map('intval', $ids), true)) {
        $amt = (float)post('amount');
        if ($amt > 0) {
            ins('payments', ['invoice_id' => $inv['id'], 'amount' => $amt, 'method' => post('method', 'Bank transfer'), 'ref' => post('ref'), 'note' => post('note'), 'paid_at' => post('paid_at', date('Y-m-d')), 'author' => user()['id'], 'claim_id' => 0]);
            apply_invoice_status((int)$inv['id']);
            audit('payment.add', ['invoice' => $inv['id'], 'amount' => $amt]);
            flash('Payment recorded and verified.');
        }
    }
    redirect('payments', ['a' => 'detail', 'id' => $inv['id'] ?? 0]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'claim_verify') {
    $claim = one('SELECT c.*,i.amount inv_amount,i.currency,i.term FROM payment_claims c JOIN invoices i ON i.id=c.invoice_id WHERE c.id=?', [(int)post('claim_id')]);
    if (!$claim || $claim['status'] !== 'pending' || !in_array((int)$claim['student_id'], array_map('intval', $ids), true)) { flash('Claim not found or already reviewed.', 'bad'); redirect('payments'); }
    $amt = (float)post('amount', (string)$claim['amount']);
    if ($amt <= 0) { flash('Enter the amount that was actually received.', 'bad'); redirect('payments'); }
    ins('payments', ['invoice_id' => $claim['invoice_id'], 'amount' => $amt, 'method' => post('method', $claim['method']), 'ref' => post('ref', $claim['ref']), 'note' => 'Verified parent payment claim #' . $claim['id'], 'paid_at' => post('paid_at', date('Y-m-d')), 'author' => user()['id'], 'claim_id' => $claim['id']]);
    upd('payment_claims', ['status' => 'verified', 'reviewed_by' => user()['id'], 'reviewed_at' => now(), 'review_note' => post('review_note')], 'id=?', [$claim['id']]);
    $status = apply_invoice_status((int)$claim['invoice_id']);
    audit('payment.verify', ['claim' => $claim['id'], 'invoice' => $claim['invoice_id'], 'amount' => $amt, 'status' => $status]);
    flash('Payment verified. The invoice is now ' . $status . '.');
    redirect('payments');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $a === 'claim_reject') {
    $claim = one('SELECT * FROM payment_claims WHERE id=?', [(int)post('claim_id')]);
    if (!$claim || $claim['status'] !== 'pending' || !in_array((int)$claim['student_id'], array_map('intval', $ids), true)) { flash('Claim not found or already reviewed.', 'bad'); redirect('payments'); }
    upd('payment_claims', ['status' => 'rejected', 'reviewed_by' => user()['id'], 'reviewed_at' => now(), 'review_note' => post('review_note')], 'id=?', [$claim['id']]);
    audit('payment.reject', ['claim' => $claim['id'], 'reason' => post('review_note')]);
    flash('Payment claim rejected. The parent can submit a corrected reference.');
    redirect('payments');
}

if ($a === 'detail') {
    $inv = one('SELECT i.*,u.name FROM invoices i JOIN users u ON u.id=i.student_id WHERE i.id=?', [(int)get('id')]);
    if (!$inv || !in_array((int)$inv['student_id'], array_map('intval', $ids), true)) redirect('payments');
    $pays = all('SELECT * FROM payments WHERE invoice_id=? ORDER BY paid_at', [$inv['id']]);
    $paid = array_sum(array_column($pays, 'amount'));
    $claims = all('SELECT * FROM payment_claims WHERE invoice_id=? ORDER BY id DESC', [$inv['id']]);
    $b .= '<div class="card"><div class="cardhead"><div><h2>Invoice #' . e($inv['id']) . '</h2><span class="muted small">' . e($inv['name']) . ' · ' . e($inv['term']) . '</span></div><div class="row"><a class="btn sm" href="' . u('payments', ['a' => 'receipt', 'id' => $inv['id']]) . '">' . icon('receipt', 14) . ' Receipt</a><a class="btn sm" href="' . u('payments') . '">' . icon('arrow-left', 14) . ' Back</a></div></div>';
    $b .= '<div class="stats">' . statbox('Total', money($inv['amount'], $inv['currency']), 'invoice', 'receipt') . statbox('Paid', money($paid, $inv['currency']), count($pays) . ' verified', 'check-circle') . statbox('Balance', money($inv['amount'] - $paid, $inv['currency']), 'remaining', 'wallet') . statbox('Status', ucfirst(invoice_status($inv)), 'due ' . $inv['due'], 'calendar') . '</div></div>';
    $b .= '<div class="grid two"><div class="card"><div class="cardhead"><h2>Verified payments</h2></div><div class="tablewrap"><table><thead><tr><th>Date</th><th>Method</th><th>Ref</th><th>Amount</th></tr></thead><tbody>';
    foreach ($pays as $p) $b .= '<tr><td>' . e($p['paid_at']) . '</td><td>' . e($p['method']) . '</td><td class="muted small">' . e($p['ref']) . '</td><td>' . e(money($p['amount'], $inv['currency'])) . '</td></tr>';
    if (!$pays) $b .= '<tr><td colspan="4" class="muted">No verified payments yet.</td></tr>';
    $b .= '</tbody></table></div>';
    if ($claims) {
        $b .= '<div class="cardhead"><h2>Parent claims</h2></div><div class="list">';
        foreach ($claims as $c) {
            $b .= '<div class="listrow"><span class="ico">' . icon($c['status'] === 'verified' ? 'check-circle' : ($c['status'] === 'rejected' ? 'x' : 'clock'), 16) . '</span><span><b>' . e(money($c['amount'], $inv['currency'])) . ' · ' . e($c['method']) . '</b><small>' . e($c['ref'] ?: 'no reference') . ' · ' . e($c['created']) . '</small></span><span class="right">' . ($c['proof'] ? '<a class="btn sm ghost" target="_blank" href="' . u('payments', ['a' => 'proof', 'id' => $c['id']]) . '">' . icon('image', 13) . '</a>' : '') . claim_status_badge($c['status']) . '</span></div>';
        }
        $b .= '</div>';
    }
    $b .= '</div>';
    $b .= '<div class="card"><div class="cardhead"><h2>Record a verified payment</h2></div><form method="post" action="' . u('payments', ['a' => 'pay']) . '" class="stack pad">' . csrf_field() . '<input type="hidden" name="invoice_id" value="' . $inv['id'] . '">';
    $b .= '<div class="hint">Use this only after you have confirmed the money in your account. Parent-submitted claims appear in the verification queue on the Payments page.</div>';
    $b .= '<div class="grid two"><label class="field"><span>Amount</span><input type="number" step="0.01" name="amount" value="' . max(0, $inv['amount'] - $paid) . '" required></label><label class="field"><span>Date paid</span><input type="date" name="paid_at" value="' . date('Y-m-d') . '"></label></div>';
    $b .= '<div class="grid two"><label class="field"><span>Method</span><select name="method">';
    foreach (payment_methods() as $m) $b .= '<option>' . e($m) . '</option>';
    $b .= '</select></label><label class="field"><span>Reference</span><input name="ref" placeholder="Transaction reference"></label></div>';
    $b .= '<label class="field"><span>Note</span><textarea name="note" rows="2"></textarea></label>';
    $b .= '<button class="btn primary">' . icon('check-circle', 15) . ' Record verified payment</button></form></div></div>';
    page('Invoice #' . $inv['id'], $b);
    exit;
}

$total = (float)val("SELECT COALESCE(SUM(amount),0) FROM invoices WHERE student_id IN ($in)");
$paid = (float)val("SELECT COALESCE(SUM(p.amount),0) FROM payments p JOIN invoices i ON i.id=p.invoice_id WHERE i.student_id IN ($in)");
$pending = $ids ? all("SELECT c.*,u.name student_name,i.term,i.currency,i.amount inv_amount FROM payment_claims c JOIN users u ON u.id=c.student_id JOIN invoices i ON i.id=c.invoice_id WHERE c.status='pending' AND c.student_id IN ($in) ORDER BY c.created") : [];

$b .= '<div class="stats">' . statbox('Billed', money($total), 'all invoices', 'receipt') . statbox('Collected', money($paid), 'verified payments', 'check-circle') . statbox('Outstanding', money($total - $paid), 'balance', 'wallet') . statbox('Awaiting verification', (string)count($pending), 'parent claims', 'clock') . '</div>';

if ($pending) {
    $b .= '<div class="card verifycard"><div class="cardhead"><div><h2>' . icon('shield-check', 18) . ' Payment verification queue</h2><span class="muted small">Confirm each claim against your bank or mobile-money records before approving.</span></div><span class="badge warn">' . count($pending) . ' pending</span></div>';
    foreach ($pending as $c) {
        $bal = (float)$c['inv_amount'] - (float)val('SELECT COALESCE(SUM(amount),0) FROM payments WHERE invoice_id=?', [$c['invoice_id']]);
        $b .= '<div class="claimcard"><div class="claiminfo"><div class="person"><span class="av sm">' . e(mb_substr($c['student_name'], 0, 1)) . '</span><div><b>' . e($c['student_name']) . '</b><small class="muted">Invoice #' . (int)$c['invoice_id'] . ' · ' . e($c['term']) . ' · balance ' . e(money($bal, $c['currency'])) . '</small></div></div>';
        $b .= '<div class="claimmeta"><span><b>' . e(money($c['amount'], $c['currency'])) . '</b> claimed</span><span>' . e($c['method']) . '</span><span class="muted">ref: ' . e($c['ref'] ?: '—') . '</span><span class="muted">' . e(date('d M Y, H:i', strtotime($c['created']))) . '</span></div>';
        if ($c['note']) $b .= '<p class="muted small">“' . e($c['note']) . '”</p>';
        if ($c['proof']) $b .= '<a class="btn sm ghost" target="_blank" href="' . u('payments', ['a' => 'proof', 'id' => $c['id']]) . '">' . icon('image', 14) . ' View proof</a>';
        $b .= '</div><div class="claimactions">';
        $b .= '<form method="post" action="' . u('payments', ['a' => 'claim_verify']) . '" class="stack tight">' . csrf_field() . '<input type="hidden" name="claim_id" value="' . $c['id'] . '">';
        $b .= '<div class="row"><label class="field grow"><span>Amount received</span><input type="number" step="0.01" name="amount" value="' . e($c['amount']) . '" required></label><label class="field grow"><span>Date received</span><input type="date" name="paid_at" value="' . date('Y-m-d') . '"></label></div>';
        $b .= '<input type="hidden" name="method" value="' . e($c['method']) . '"><input type="hidden" name="ref" value="' . e($c['ref']) . '">';
        $b .= '<button class="btn primary sm">' . icon('check', 14) . ' Verify & post payment</button></form>';
        $b .= '<form method="post" action="' . u('payments', ['a' => 'claim_reject']) . '" class="inline" onsubmit="return confirm(\'Reject this payment claim?\')">' . csrf_field() . '<input type="hidden" name="claim_id" value="' . $c['id'] . '"><input name="review_note" placeholder="Reason (optional)"><button class="btn sm ghost">' . icon('x', 14) . ' Reject</button></form>';
        $b .= '</div></div>';
    }
    $b .= '</div>';
}

$b .= '<div class="grid two"><div class="card"><div class="cardhead"><h2>Invoices</h2></div><div class="tablewrap"><table><thead><tr><th>Student</th><th>Term</th><th>Amount</th><th>Balance</th><th>Status</th><th></th></tr></thead><tbody>';
$invs = $ids ? all("SELECT i.*,u.name,(SELECT COALESCE(SUM(p.amount),0) FROM payments p WHERE p.invoice_id=i.id) paid,(SELECT COUNT(*) FROM payment_claims c WHERE c.invoice_id=i.id AND c.status='pending') claims FROM invoices i JOIN users u ON u.id=i.student_id WHERE i.student_id IN ($in) ORDER BY i.created DESC") : [];
foreach ($invs as $i) {
    $st = invoice_status($i); $bal = (float)$i['amount'] - (float)$i['paid'];
    $b .= '<tr><td>' . e($i['name']) . ((int)$i['claims'] ? ' ' . badge($i['claims'] . ' claim', 'warn') : '') . '</td><td class="muted small">' . e($i['term']) . '</td><td>' . e(money($i['amount'], $i['currency'])) . '</td><td>' . e(money($bal, $i['currency'])) . '</td><td>' . status_badge($st) . '</td><td><a class="btn sm" href="' . u('payments', ['a' => 'detail', 'id' => $i['id']]) . '">Open</a></td></tr>';
}
if (!$invs) $b .= '<tr><td colspan="6" class="muted">No invoices yet.</td></tr>';
$b .= '</tbody></table></div></div>';
$b .= '<div class="card"><div class="cardhead"><h2>New invoice</h2></div><form method="post" action="' . u('payments', ['a' => 'add']) . '" class="stack pad">' . csrf_field();
$b .= '<div class="grid two"><label class="field"><span>Student</span><select name="student_id">';
foreach ($students as $s) $b .= '<option value="' . $s['id'] . '">' . e($s['name']) . '</option>';
$b .= '</select></label><label class="field"><span>Term</span><input name="term" value="' . e($term) . '"></label></div>';
$b .= '<div class="grid three"><label class="field"><span>Amount</span><input type="number" step="0.01" name="amount" required></label><label class="field"><span>Currency</span><input name="currency" value="' . e(setting('currency', 'USD')) . '"></label><label class="field"><span>Due date</span><input type="date" name="due" value="' . date('Y-m-d', strtotime('+14 days')) . '"></label></div>';
$b .= '<button class="btn primary">' . icon('plus', 15) . ' Create invoice</button></form>';
$b .= '<div class="stack"><div class="hint">Parents use “Notify payment” in their portal. Claims stay pending until you verify them here — no payment gateway is involved.</div></div></div></div>';

page('Payments', $b);
