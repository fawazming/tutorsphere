<?php
declare(strict_types=1);

const SCHEMA_VERSION = '3';

function schema_defs(): array {
    return [
        'settings' => [['k', 's'], ['v', 't']],
        'users' => [['id', 'id'], ['role', 's'], ['name', 's'], ['email', 's'], ['pass', 's'], ['phone', 's', ''], ['active', 'i', 1], ['perms', 't'], ['tz', 's', 'UTC'], ['created', 's']],
        'links' => [['id', 'id'], ['parent_id', 'i'], ['student_id', 'i']],
        'subjects' => [['id', 'id'], ['name', 's'], ['code', 's'], ['rtl', 'i', 0], ['pass_mark', 'i', 50], ['scale', 't'], ['active', 'i', 1]],
        'staff_subjects' => [['id', 'id'], ['staff_id', 'i'], ['subject_id', 'i']],
        'staff_students' => [['id', 'id'], ['staff_id', 'i'], ['student_id', 'i']],
        'exams' => [
            ['id', 'id'], ['subject_id', 'i'], ['title', 's'], ['term', 's'], ['level', 's'],
            ['mode', 's', 'exam'], ['feedback', 's', 'after'], ['show_review', 'i', 1], ['instructions', 't', ''],
            ['duration', 'i', 30], ['opens', 's'], ['closes', 's'], ['attempts', 'i', 1], ['pass_mark', 'i', 50],
            ['negative', 'r', 0], ['shuffle_q', 'i', 0], ['shuffle_o', 'i', 0], ['active', 'i', 1], ['created', 's'],
        ],
        'questions' => [['id', 'id'], ['exam_id', 'i'], ['type', 's'], ['text', 't'], ['options', 't'], ['answer', 't'], ['points', 'r', 1], ['feedback', 't']],
        'attempts' => [['id', 'id'], ['exam_id', 'i'], ['student_id', 'i'], ['started', 's'], ['submitted', 's'], ['score', 'r', 0], ['maxscore', 'r', 0], ['status', 's', 'in_progress'], ['answers', 't'], ['released', 'i', 0]],
        'assessments' => [['id', 'id'], ['student_id', 'i'], ['subject_id', 'i'], ['term', 's'], ['name', 's'], ['weight', 'r', 1], ['score', 'r', 0], ['max', 'r', 100]],
        'remarks' => [['id', 'id'], ['student_id', 'i'], ['subject_id', 'i'], ['term', 's'], ['body', 't'], ['author', 'i', 0]],
        'invoices' => [['id', 'id'], ['student_id', 'i'], ['term', 's'], ['amount', 'r'], ['currency', 's', 'USD'], ['status', 's', 'pending'], ['due', 's'], ['created', 's']],
        'payments' => [['id', 'id'], ['invoice_id', 'i'], ['amount', 'r'], ['method', 's'], ['ref', 's'], ['note', 't'], ['paid_at', 's'], ['author', 'i', 0], ['claim_id', 'i', 0]],
        'payment_claims' => [
            ['id', 'id'], ['invoice_id', 'i'], ['student_id', 'i'], ['submitted_by', 'i', 0], ['amount', 'r'],
            ['method', 's', 'Bank transfer'], ['ref', 's', ''], ['proof', 's', ''], ['note', 't', ''],
            ['status', 's', 'pending'], ['created', 's', ''], ['reviewed_by', 'i', 0], ['reviewed_at', 's', ''],
            ['review_note', 't', ''],
        ],
        'report_templates' => [['id', 'id'], ['name', 's'], ['config', 't'], ['is_default', 'i', 0], ['created', 's', ''], ['updated', 's', '']],
        'audit' => [['id', 'id'], ['user_id', 'i', 0], ['action', 's'], ['meta', 't'], ['at', 's']],
    ];
}

function type_map(string $driver): array {
    return $driver === 'mysql'
        ? ['s' => 'VARCHAR(191)', 't' => 'LONGTEXT', 'i' => 'INT', 'r' => 'DOUBLE']
        : ['s' => 'TEXT', 't' => 'TEXT', 'i' => 'INTEGER', 'r' => 'REAL'];
}

function column_sql(array $c, string $table, string $driver, bool $alter = false): string {
    [$n, $ty] = $c;
    $def = $c[2] ?? null;
    if ($ty === 'id') return $driver === 'mysql' ? "$n INT AUTO_INCREMENT PRIMARY KEY" : "$n INTEGER PRIMARY KEY AUTOINCREMENT";
    $sql = "$n " . type_map($driver)[$ty];
    if ($def !== null) {
        $sql .= ' DEFAULT ' . (is_int($def) || is_float($def) ? (string)$def : "'" . str_replace("'", "''", (string)$def) . "'");
    }
    if (!$alter) {
        if ($table === 'settings' && $n === 'k') $sql .= ' PRIMARY KEY';
        if ($n === 'email') $sql .= ' UNIQUE';
    }
    return $sql;
}

function create_sql(string $table, string $driver): string {
    $cols = [];
    foreach (schema_defs()[$table] as $c) $cols[] = column_sql($c, $table, $driver);
    return "CREATE TABLE IF NOT EXISTS $table (" . implode(', ', $cols) . ")";
}

function table_columns(string $table, string $driver): array {
    try {
        if ($driver === 'mysql') {
            $rows = all("SHOW COLUMNS FROM $table");
            return array_column($rows, 'Field');
        }
        return array_column(all("PRAGMA table_info($table)"), 'name');
    } catch (Throwable $e) {
        return [];
    }
}

function ensure_columns(): void {
    $driver = db_config()['driver'] ?? 'sqlite';
    foreach (schema_defs() as $table => $cols) {
        $have = table_columns($table, $driver);
        if (!$have) continue;
        foreach ($cols as $c) {
            if ($c[1] === 'id' || in_array($c[0], $have, true)) continue;
            db()->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . column_sql($c, $table, $driver, true));
        }
    }
}

function default_settings(): array {
    return [
        'brand' => 'Tutor Sphere',
        'tagline' => 'Private Tutoring & CBT',
        'logo' => '',
        'favicon' => '',
        'contact' => 'hello@tutorsphere.com',
        'timezone' => 'UTC',
        'primary' => '#4f46e5',
        'secondary' => '#0ea5e9',
        'accent' => '#f59e0b',
        'login_note' => 'Welcome back — sign in to continue learning.',
        'welcome' => 'Welcome to your learning space',
        'exam_weight' => '40',
        'active_term' => date('Y') . '-Term1',
        'signature' => 'Tutor Signature',
        'stamp' => 'Official Stamp',
        'restrict_overdue' => '0',
        'currency' => 'USD',
        'footer' => '© Tutor Sphere',
        'payment_instructions' => 'Pay by bank transfer or mobile money, then click “Notify payment” on the invoice and enter your reference. Your tutor will verify the payment manually.',
        'payment_methods' => 'Bank transfer,Cash,Mobile money,Wise,Zelle,Other',
        'ai_enabled' => '1',
        'ai_provider' => 'groq',
        'ai_api_key' => '',
        'ai_base' => 'https://api.groq.com/openai/v1',
        'ai_model' => 'llama-3.3-70b-versatile',
        'ai_temperature' => '0.4',
        'update_repo' => '',
        'update_branch' => 'main',
        'update_token' => '',
        'update_commit' => '',
        'update_checked' => '',
        'backup_keep' => '6',
        'installed' => '1',
    ];
}

function ensure_schema(): void {
    $driver = db_config()['driver'] ?? 'sqlite';
    $wasInstalled = false;
    try { $wasInstalled = val("SELECT v FROM settings WHERE k='installed'") === '1'; } catch (Throwable $e) {}
    $schemaDone = false;
    try { $schemaDone = val("SELECT v FROM settings WHERE k='schema_version'") === SCHEMA_VERSION; } catch (Throwable $e) {}

    if (!$schemaDone) {
        foreach (array_keys(schema_defs()) as $t) db()->exec(create_sql($t, $driver));
        ensure_columns();
        try {
            q('DELETE FROM settings WHERE k=?', ['schema_version']);
            ins('settings', ['k' => 'schema_version', 'v' => SCHEMA_VERSION]);
        } catch (Throwable $e) {}
    }

    $users = 0;
    try { $users = (int)val('SELECT COUNT(*) FROM users'); } catch (Throwable $e) {}
    if ($users === 0 && !$wasInstalled) seed_data();

    /* One-time provider correction: earlier builds used the legacy xAI defaults. */
    try {
        if (val("SELECT v FROM settings WHERE k='ai_provider'") === null) {
            $setSetting = function (string $k, string $v): void {
                q('DELETE FROM settings WHERE k=?', [$k]);
                ins('settings', ['k' => $k, 'v' => $v]);
            };
            $oldBase = (string)val("SELECT v FROM settings WHERE k='ai_base'");
            $oldModel = (string)val("SELECT v FROM settings WHERE k='ai_model'");
            if ($oldBase === '' || $oldBase === 'https://api.x.ai/v1') $setSetting('ai_base', 'https://api.groq.com/openai/v1');
            if ($oldModel === '' || $oldModel === 'grok-4') $setSetting('ai_model', 'llama-3.3-70b-versatile');
            $setSetting('ai_provider', 'groq');
        }
    } catch (Throwable $e) {}

    foreach (default_settings() as $k => $v) {
        try { if (val('SELECT COUNT(*) FROM settings WHERE k=?', [$k]) == 0) ins('settings', ['k' => $k, 'v' => (string)$v]); } catch (Throwable $e) {}
    }

    try {
        if ((int)val('SELECT COUNT(*) FROM report_templates') === 0) {
            ins('report_templates', ['name' => 'Academic Classic', 'config' => '{}', 'is_default' => 1, 'created' => now(), 'updated' => now()]);
        }
    } catch (Throwable $e) {}

    if (!$schemaDone && $driver === 'sqlite') {
        foreach ([
            'CREATE INDEX IF NOT EXISTS idx_attempts_exam_student ON attempts(exam_id,student_id)',
            'CREATE INDEX IF NOT EXISTS idx_attempts_status ON attempts(status)',
            'CREATE INDEX IF NOT EXISTS idx_claims_status ON payment_claims(status)',
            'CREATE INDEX IF NOT EXISTS idx_audit_at ON audit(at)',
            'CREATE INDEX IF NOT EXISTS idx_questions_exam ON questions(exam_id)',
        ] as $sql) { try { db()->exec($sql); } catch (Throwable $e) {} }
    }
}

function seed_data(): void {
    $now = date('Y-m-d H:i:s');
    $scale = json_encode([['A', 75], ['B', 65], ['C', 55], ['D', 45], ['F', 0]]);
    $admin = ins('users', ['role' => 'admin', 'name' => 'Super Admin', 'email' => 'admin@tutorsphere.local', 'pass' => password_hash('admin123', PASSWORD_DEFAULT), 'active' => 1, 'perms' => '', 'tz' => 'UTC', 'created' => $now]);
    $staff = ins('users', ['role' => 'staff', 'name' => 'Sarah Khan', 'email' => 'tutor@tutorsphere.local', 'pass' => password_hash('tutor123', PASSWORD_DEFAULT), 'active' => 1, 'perms' => json_encode(['exams', 'grade', 'scores', 'payments', 'students']), 'tz' => 'UTC', 'created' => $now]);
    $stu = ins('users', ['role' => 'student', 'name' => 'Amina Bello', 'email' => 'student@tutorsphere.local', 'pass' => password_hash('student123', PASSWORD_DEFAULT), 'active' => 1, 'perms' => '', 'tz' => 'UTC', 'created' => $now]);
    $par = ins('users', ['role' => 'parent', 'name' => 'Yusuf Bello', 'email' => 'parent@tutorsphere.local', 'pass' => password_hash('parent123', PASSWORD_DEFAULT), 'active' => 1, 'perms' => '', 'tz' => 'UTC', 'created' => $now]);
    ins('links', ['parent_id' => $par, 'student_id' => $stu]);
    ins('staff_students', ['staff_id' => $staff, 'student_id' => $stu]);
    $subs = [
        ['Mathematics', 'MTH', 0],
        ['Quran Teaching', 'QUR', 1],
        ['English', 'ENG', 0],
        ['Coding', 'COD', 0],
    ];
    foreach ($subs as $i => $s) {
        $id = ins('subjects', ['name' => $s[0], 'code' => $s[1], 'rtl' => $s[2], 'pass_mark' => 50, 'scale' => $scale, 'active' => 1]);
        ins('staff_subjects', ['staff_id' => $staff, 'subject_id' => $id]);
        if ($i === 0) $math = $id;
    }
    $exam = ins('exams', ['subject_id' => $math, 'title' => 'Algebra Basics', 'term' => date('Y') . '-Term1', 'level' => 'Grade 8', 'mode' => 'exam', 'feedback' => 'immediate', 'show_review' => 1, 'instructions' => 'Answer all questions. You can flag questions and come back to them.', 'duration' => 20, 'opens' => date('Y-m-d H:i', strtotime('-1 day')), 'closes' => date('Y-m-d H:i', strtotime('+30 days')), 'attempts' => 2, 'pass_mark' => 50, 'negative' => 0, 'shuffle_q' => 0, 'shuffle_o' => 0, 'active' => 1, 'created' => $now]);
    $qs = [
        ['single', 'Solve: 2x + 6 = 14', ['x = 2', 'x = 4', 'x = 6', 'x = 8'], 'x = 4', 'Subtract 6 then divide by 2.'],
        ['single', 'Which is the coefficient in 7y − 3?', ['7', 'y', '−3', '0'], '7', 'The coefficient multiplies the variable.'],
        ['tf', 'x = 3 satisfies 4x − 5 = 7.', ['True', 'False'], 'True', '4(3) − 5 = 7.'],
        ['multi', 'Select all prime numbers.', ['2', '4', '7', '9'], '2,7', '2 and 7 have only two factors.'],
        ['fill', 'Simplify: 3a + 2a = ___', [], '5a', 'Combine like terms.'],
    ];
    foreach ($qs as $q) ins('questions', ['exam_id' => $exam, 'type' => $q[0], 'text' => $q[1], 'options' => json_encode($q[2]), 'answer' => $q[3], 'points' => 2, 'feedback' => $q[4]]);
    ins('assessments', ['student_id' => $stu, 'subject_id' => $math, 'term' => date('Y') . '-Term1', 'name' => 'Homework 1', 'weight' => 20, 'score' => 85, 'max' => 100]);
    ins('assessments', ['student_id' => $stu, 'subject_id' => $math, 'term' => date('Y') . '-Term1', 'name' => 'Participation', 'weight' => 10, 'score' => 90, 'max' => 100]);
    $inv = ins('invoices', ['student_id' => $stu, 'term' => date('Y') . '-Term1', 'amount' => 250, 'currency' => 'USD', 'status' => 'pending', 'due' => date('Y-m-d', strtotime('+14 days')), 'created' => $now]);
    ins('report_templates', ['name' => 'Academic Classic', 'config' => '{}', 'is_default' => 1, 'created' => $now, 'updated' => $now]);
    ins('audit', ['user_id' => $admin, 'action' => 'system.install', 'meta' => 'Seeded demo data', 'at' => $now]);
}
