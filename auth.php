<?php
declare(strict_types=1);
$r = get('r', 'login');
if ($r === 'logout') {
    audit('auth.logout');
    $_SESSION = [];
    session_destroy();
    redirect('login');
}
$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $attempt = $_SESSION['login_fails'] ?? ['n' => 0, 't' => 0];
    if (time() - (int)$attempt['t'] > 600) $attempt = ['n' => 0, 't' => 0];
    if ((int)$attempt['n'] >= 6) {
        $err = 'Too many failed sign-in attempts. Wait a few minutes and try again.';
    } else {
        $email = strtolower(post('email'));
        $pass = (string)($_POST['pass'] ?? '');
        $row = one('SELECT * FROM users WHERE email=?', [$email]);
        if (!$row || !password_verify($pass, $row['pass'])) {
            $err = 'Invalid email or password.';
            $_SESSION['login_fails'] = ['n' => (int)$attempt['n'] + 1, 't' => time()];
        } elseif (!(int)$row['active']) {
            $err = 'This account is suspended. Contact the administrator.';
        } else {
            unset($_SESSION['login_fails']);
            login_user($row);
            audit('auth.login');
            redirect('dashboard');
        }
    }
}
$form = '<form method="post" action="' . u('login') . '" class="stack">' . csrf_field();
if ($err) $form .= '<div class="flash bad">' . e($err) . '</div>';
$form .= '<label class="field"><span>Email</span><input type="email" name="email" value="' . e(post('email')) . '" required autofocus placeholder="you@example.com"></label>';
$form .= '<label class="field"><span>Password</span><input type="password" name="pass" required placeholder="••••••••"></label>';
$form .= '<button class="btn primary block">Sign in</button></form>';
$form .= '<p class="loginmsg">' . e(setting('login_note')) . '</p>';
$form .= '<div class="demo"><b>Demo accounts</b><div><code>admin@tutorsphere.local</code> / admin123</div><div><code>tutor@tutorsphere.local</code> / tutor123</div><div><code>student@tutorsphere.local</code> / student123</div><div><code>parent@tutorsphere.local</code> / parent123</div></div>';
page('Sign in', $form, ['layout' => 'auth']);
