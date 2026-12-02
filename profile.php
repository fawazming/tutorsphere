<?php
declare(strict_types=1);
$u = user();
$b = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d = ['name' => post('name'), 'tz' => post('tz', 'UTC')];
    $cp = (string)($_POST['current'] ?? '');
    $np = (string)($_POST['newpass'] ?? '');
    if ($np !== '') {
        if (!password_verify($cp, $u['pass'])) flash('Current password is incorrect.', 'bad');
        elseif (strlen($np) < 6) flash('New password must be at least 6 characters.', 'bad');
        else { $d['pass'] = password_hash($np, PASSWORD_DEFAULT); flash('Profile and password updated.'); }
    } else flash('Profile updated.');
    upd('users', $d, 'id=?', [$u['id']]);
    audit('profile.update');
    redirect('profile');
}
$b .= '<div class="grid two"><div class="card"><div class="cardhead"><h2>Profile</h2>' . badge(ucfirst($u['role']), 'brand') . '</div><form method="post" class="stack pad">' . csrf_field();
$b .= '<label class="field"><span>Full name</span><input name="name" value="' . e($u['name']) . '" required></label>';
$b .= '<label class="field"><span>Email (read only)</span><input value="' . e($u['email']) . '" disabled></label>';
$b .= '<label class="field"><span>Timezone</span><input name="tz" value="' . e($u['tz']) . '" placeholder="Africa/Lagos"></label>';
$b .= '<button class="btn primary">Save profile</button></form></div>';
$b .= '<div class="card"><div class="cardhead"><h2>Security</h2></div><form method="post" class="stack pad">' . csrf_field();
$b .= '<input type="hidden" name="name" value="' . e($u['name']) . '"><input type="hidden" name="tz" value="' . e($u['tz']) . '">';
$b .= '<label class="field"><span>Current password</span><input type="password" name="current" autocomplete="current-password"></label>';
$b .= '<label class="field"><span>New password</span><input type="password" name="newpass" autocomplete="new-password" placeholder="min 6 characters"></label>';
$b .= '<button class="btn primary">Change password</button></form>';
$b .= '<div class="pad"><div class="kv"><span>Account created</span><b>' . e(date('d M Y', strtotime($u['created']))) . '</b></div>';
if ($u['role'] === 'parent') {
    $kids = children((int)$u['id']);
    $b .= '<div class="kv"><span>Linked students</span><b>' . e(implode(', ', array_column($kids, 'name')) ?: 'None') . '</b></div>';
}
if ($u['role'] === 'student') {
    $p = one('SELECT u.name FROM users u JOIN links l ON l.parent_id=u.id WHERE l.student_id=?', [$u['id']]);
    $b .= '<div class="kv"><span>Parent / guardian</span><b>' . e($p['name'] ?? 'None linked') . '</b></div>';
}
$b .= '</div></div></div>';
page('Profile', $b);
