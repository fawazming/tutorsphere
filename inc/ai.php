<?php
declare(strict_types=1);

/* ------------------------------------------------------------------
 * Groq integration — OpenAI-compatible chat completions.
 * Free API keys: https://console.groq.com/keys
 * All calls are server-side. The API key never reaches the browser.
 * ------------------------------------------------------------------ */

function ai_config(): array {
    $base = rtrim((string)(setting('ai_base', '') ?: 'https://api.groq.com/openai/v1'), '/');
    $base = preg_replace('#/chat/completions$#', '', $base) ?: $base;
    return [
        'key' => trim((string)setting('ai_api_key', '')),
        'base' => $base,
        'model' => trim((string)setting('ai_model', '')) ?: 'llama-3.3-70b-versatile',
        'temp' => max(0.0, min(1.0, (float)setting('ai_temperature', '0.4'))),
    ];
}

function ai_ready(): bool {
    $c = ai_config();
    return setting('ai_enabled', '1') !== '0' && $c['key'] !== '' && function_exists('curl_init');
}

function ai_unavailable_reason(): string {
    if (setting('ai_enabled', '1') === '0') return 'AI features are disabled in settings.';
    if (!function_exists('curl_init')) return 'PHP cURL is not available on this server.';
    if (trim((string)setting('ai_api_key', '')) === '') return 'Add your free Groq API key under Branding & AI → AI assistant to enable Groq.';
    return '';
}

/** Call the chat completions endpoint. Returns [text, usage, error]. */
function ai_chat(array $messages, array $opt = []): array {
    $c = ai_config();
    if (!ai_ready()) return ['text' => '', 'usage' => [], 'error' => ai_unavailable_reason()];
    $body = [
        'model' => $c['model'],
        'messages' => $messages,
        'temperature' => $opt['temperature'] ?? $c['temp'],
        'max_tokens' => $opt['max_tokens'] ?? 4000,
        'stream' => false,
    ];
    if (!empty($opt['json'])) $body['response_format'] = ['type' => 'json_object'];

    $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($payload === false) return ['text' => '', 'usage' => [], 'error' => 'Could not encode the AI request (invalid text encoding).'];
    @set_time_limit(120);
    $ch = curl_init($c['base'] . '/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 12,
        CURLOPT_TIMEOUT => (int)($opt['timeout'] ?? 90),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/json',
            'Authorization: Bearer ' . $c['key'],
            'User-Agent: TutorSphere/' . app_version(),
        ],
        CURLOPT_POSTFIELDS => $payload,
    ]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($raw === false) return ['text' => '', 'usage' => [], 'error' => 'Could not reach Groq: ' . $curlErr];
    $data = json_decode((string)$raw, true);
    if ($status < 200 || $status >= 300) {
        $msg = $data['error']['message'] ?? $data['message'] ?? ('HTTP ' . $status);
        if ($status === 401) $msg = 'Groq rejected the API key. Check the key in Branding & AI → AI assistant.';
        if ($status === 429) $msg = 'Groq rate limit reached. Wait a moment and try again.';
        return ['text' => '', 'usage' => [], 'error' => (string)$msg];
    }
    $text = $data['choices'][0]['message']['content'] ?? '';
    if (is_array($text)) $text = implode("\n", array_map(fn($p) => is_array($p) ? ($p['text'] ?? '') : (string)$p, $text));
    return ['text' => trim((string)$text), 'usage' => $data['usage'] ?? [], 'error' => ''];
}

function ai_text(string $system, string $user, array $opt = []): string {
    $r = ai_chat([['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]], $opt);
    if ($r['error'] !== '') throw new RuntimeException($r['error']);
    if ($r['text'] === '') throw new RuntimeException('Groq returned an empty response. Try again.');
    return $r['text'];
}

/** Extract the first JSON value from a model reply, tolerating fences and prose. */
function ai_extract_json(string $text): ?array {
    $t = trim($text);
    $t = preg_replace('/^```(?:json)?\s*/i', '', $t);
    $t = preg_replace('/\s*```$/', '', $t);
    $firstObj = strpos($t, '{');
    $firstArr = strpos($t, '[');
    $start = $firstObj === false ? $firstArr : ($firstArr === false ? $firstObj : min($firstObj, $firstArr));
    if ($start === false) return null;
    $open = $t[$start];
    $close = $open === '{' ? '}' : ']';
    $end = strrpos($t, $close);
    if ($end === false || $end <= $start) return null;
    $json = substr($t, $start, $end - $start + 1);
    $data = json_decode($json, true);
    if (is_array($data)) return $data;
    // Common repair: trailing commas
    $json = preg_replace('/,\s*([}\]])/', '$1', $json);
    $data = json_decode($json, true);
    return is_array($data) ? $data : null;
}

function ai_json(string $system, string $user, array $opt = []): array {
    $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]];
    $opt['json'] = true;
    $r = ai_chat($messages, $opt);
    if ($r['error'] !== '' && (stripos($r['error'], 'response_format') !== false || stripos($r['error'], 'json mode') !== false)) {
        unset($opt['json']);
        $r = ai_chat($messages, $opt);
    }
    if ($r['error'] !== '') throw new RuntimeException($r['error']);
    $data = ai_extract_json($r['text']);
    if ($data !== null) return $data;
    // One repair pass
    $messages[] = ['role' => 'assistant', 'content' => $r['text']];
    $messages[] = ['role' => 'user', 'content' => 'Return the same answer again as valid JSON only. No prose, no markdown fences.'];
    $r2 = ai_chat($messages, ['temperature' => 0.1, 'max_tokens' => $opt['max_tokens'] ?? 4000]);
    if ($r2['error'] !== '') throw new RuntimeException($r2['error']);
    $data = ai_extract_json($r2['text']);
    if ($data === null) throw new RuntimeException('Groq returned a response that could not be read as JSON. Please try again.');
    return $data;
}

/* ---------------- question normalisation ---------------- */

function q_type_alias(string $t): string {
    $t = strtolower(trim($t));
    if (str_contains($t, 'true') || $t === 'tf' || str_contains($t, 'boolean')) return 'tf';
    if (str_contains($t, 'fill') || str_contains($t, 'blank') || str_contains($t, 'short answer')) return 'fill';
    if (str_contains($t, 'checkbox') || str_contains($t, 'select all') || str_contains($t, 'all that apply')
        || str_contains($t, 'multiple select') || str_contains($t, 'multi-select') || str_contains($t, 'multiple answers')) return 'multi';
    return 'single';
}

function q_split_options($opts): array {
    if (is_string($opts)) {
        $opts = trim($opts);
        if ($opts === '') return [];
        $parts = preg_split('/\R/', $opts);
        if (count($parts) === 1) $parts = preg_split('/\s*[|;]\s*/', $opts);
        $parts = array_map(fn($p) => preg_replace('/^\s*[A-Ha-h][\).:\-]\s*/', '', $p), $parts);
        return array_values(array_filter(array_map('trim', $parts), 'strlen'));
    }
    if (!is_array($opts)) return [];
    $out = [];
    foreach ($opts as $k => $o) {
        if (is_array($o)) {
            $txt = $o['text'] ?? $o['label'] ?? $o['option'] ?? $o['value'] ?? '';
            if (trim((string)$txt) !== '') $out[] = trim((string)$txt);
        } else {
            $txt = trim((string)$o);
            if ($txt !== '') $out[] = $txt;
        }
    }
    return $out;
}

function q_letter_map(array $options): array {
    $map = [];
    foreach ($options as $i => $o) {
        if ($i < 26) $map[chr(65 + $i)] = $o;
        $map[(string)($i + 1)] = $o;
    }
    if ($options) $map['0'] = $options[0];
    return $map;
}

function q_canonical_answer(string $type, string $answer, array $options): string {
    $answer = trim($answer);
    if ($type === 'tf') {
        $a = strtolower($answer);
        if (in_array($a, ['true', 't', 'yes', '1'], true)) return 'True';
        if (in_array($a, ['false', 'f', 'no', '0'], true)) return 'False';
        return $answer ?: 'True';
    }
    if ($type === 'fill' || !$options) return $answer;
    $map = q_letter_map($options);
    $parts = preg_split('/\s*[,;|]\s*/', $answer);
    $out = [];
    foreach (array_filter($parts, 'strlen') as $p) {
        $p = trim($p, " .\t\n\r\0\x0B\"'");
        $hit = null;
        foreach ($options as $o) if (mb_strtolower($o) === mb_strtolower($p)) { $hit = $o; break; }
        if ($hit !== null) { $out[] = $hit; continue; }
        if (isset($map[strtoupper($p)])) { $out[] = $map[strtoupper($p)]; continue; }
        $out[] = $p;
    }
    return implode(', ', $out);
}

/** Convert one AI/CSV question into the app's canonical shape. Returns null when unusable. */
function normalize_question_item(array $q, float $defaultPoints = 1.0): ?array {
    $text = trim((string)($q['text'] ?? $q['question'] ?? $q['prompt'] ?? $q['stem'] ?? ''));
    if ($text === '') return null;
    $text = preg_replace('/^\s*(?:Q(?:uestion)?\s*)?\d+[\.\):\-]\s*/i', '', $text) ?: $text;

    $type = q_type_alias((string)($q['type'] ?? $q['question_type'] ?? 'single'));
    $rawOptions = $q['options'] ?? $q['choices'] ?? $q['answers'] ?? [];
    $options = q_split_options($rawOptions);
    if ($type === 'tf') $options = ['True', 'False'];

    $ansRaw = $q['answer'] ?? $q['correct'] ?? $q['correct_answer'] ?? $q['answer_key'] ?? $q['solution'] ?? '';
    if ((string)$ansRaw === '' && is_array($rawOptions)) {
        $flagged = [];
        foreach ($rawOptions as $o) {
            if (is_array($o)) {
                $txt = $o['text'] ?? $o['label'] ?? $o['option'] ?? $o['value'] ?? '';
                if (($o['correct'] ?? $o['is_correct'] ?? $o['answer'] ?? false) && trim((string)$txt) !== '') $flagged[] = trim((string)$txt);
            }
        }
        if ($flagged) $ansRaw = implode(', ', $flagged);
    }
    if (is_array($ansRaw)) $ansRaw = implode(', ', array_map('strval', $ansRaw));
    $answer = q_canonical_answer($type, (string)$ansRaw, $options);

    if ($type === 'single' && !$options) {
        // AI sometimes supplies a fill-in answer with no options; treat it as fill.
        if ($answer !== '') $type = 'fill'; else return null;
    }
    if ($type === 'multi' && !$options) return null;
    if ($type === 'fill') $options = [];
    if ($type === 'single' && $answer === '') return null;

    $points = $q['points'] ?? $q['marks'] ?? $defaultPoints;
    $points = is_numeric($points) ? (float)$points : $defaultPoints;
    if ($points <= 0) $points = $defaultPoints;

    return [
        'type' => $type,
        'text' => $text,
        'options' => array_values($options),
        'answer' => $answer,
        'points' => max(0.25, round($points, 2)),
        'feedback' => trim((string)($q['feedback'] ?? $q['explanation'] ?? $q['reason'] ?? '')),
    ];
}

function normalize_question_list(array $items, float $defaultPoints = 1.0): array {
    $out = []; $errors = [];
    foreach ($items as $i => $q) {
        if (!is_array($q)) continue;
        $n = normalize_question_item($q, $defaultPoints);
        if ($n) $out[] = $n;
        else $errors[] = 'Item ' . ($i + 1) . ' was skipped: missing question text or a usable answer.';
        if (count($out) >= 150) break;
    }
    return ['items' => $out, 'errors' => $errors];
}

/* ---------------- prompts ---------------- */

function ai_question_payload(array $p): string {
    return json_encode($p, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
}

function ai_generate_questions(array $p): array {
    $types = (array)($p['types'] ?? ['single']);
    $typeLabels = ['single' => 'multiple choice (one correct)', 'multi' => 'multiple choice (multiple correct)', 'tf' => 'true/false', 'fill' => 'fill in the blank'];
    $typeText = implode(', ', array_map(fn($t) => $typeLabels[$t] ?? 'multiple choice (one correct)', $types));
    $system = 'You are an expert exam setter for a private tutoring school. Create accurate, unambiguous, age-appropriate questions. '
        . 'Return ONLY JSON. Correct answers must be verifiable. Use plain text (no markdown) inside question and option strings.';
    $user = "Create " . (int)$p['count'] . " questions.\n"
        . "Subject: {$p['subject']}\nTopic: {$p['topic']}\nLevel: {$p['level']}\nDifficulty: {$p['difficulty']}\n"
        . "Allowed question types: {$typeText}\n"
        . "Language: {$p['language']}\n"
        . "Default points per question: {$p['points']}\n"
        . "Extra instructions: {$p['instructions']}\n\n"
        . "Return JSON shaped exactly like this:\n"
        . '{"questions":[{"type":"single|multi|tf|fill","text":"...","options":["A","B","C","D"],"answer":"exact correct option text, or comma-separated for multi, or acceptable answer for fill","points":1,"feedback":"short explanation"}]}'
        . "\nFor true/false use options [\"True\",\"False\"]. For fill-in use an empty options array. Do not include letter prefixes like A) inside option text.";
    $data = ai_json($system, $user, ['max_tokens' => max(1800, (int)$p['count'] * 260), 'temperature' => 0.55]);
    $items = $data['questions'] ?? $data['items'] ?? $data;
    if (!is_array($items)) throw new RuntimeException('Groq did not return a question list.');
    $norm = normalize_question_list($items, (float)$p['points']);
    if (!$norm['items']) throw new RuntimeException('Groq did not return any usable questions. ' . implode(' ', $norm['errors']));
    return $norm;
}

function ai_exam_blueprint(string $prompt, array $context): array {
    $system = 'You are an academic coordinator building a computer-based test for a tutoring school. Return ONLY JSON. '
        . 'Choose sensible exam settings and write quality questions. Use plain text, no markdown.';
    $user = "Build a complete CBT exam from this request:\n\"{$prompt}\"\n\n"
        . "Available context: " . json_encode($context, JSON_UNESCAPED_UNICODE) . "\n"
        . "Return JSON exactly like:\n"
        . '{"title":"...","mode":"exam|practice|mock|assignment","duration":30,"attempts":1,"pass_mark":50,"level":"...","instructions":"...","feedback":"immediate|after|score|hidden","negative":0,"questions":[{"type":"single|multi|tf|fill","text":"...","options":[],"answer":"...","points":1,"feedback":"..."}]}'
        . "\nRules: duration is minutes (0 = untimed); attempts 0 = unlimited. For practice mode prefer duration 0 and feedback immediate. Only include the number of questions requested or, if not stated, 10.";
    $data = ai_json($system, $user, ['max_tokens' => 6000, 'temperature' => 0.5]);
    $norm = normalize_question_list(is_array($data['questions'] ?? null) ? $data['questions'] : [], 1.0);
    if (!$norm['items']) throw new RuntimeException('Groq did not return usable questions for this exam.');
    $mode = in_array(($data['mode'] ?? 'exam'), ['exam', 'practice', 'mock', 'assignment'], true) ? $data['mode'] : 'exam';
    return [
        'title' => trim((string)($data['title'] ?? 'AI practice test')) ?: 'AI practice test',
        'mode' => $mode,
        'duration' => max(0, (int)($data['duration'] ?? 30)),
        'attempts' => max(0, (int)($data['attempts'] ?? 1)),
        'pass_mark' => max(0, min(100, (int)($data['pass_mark'] ?? 50))),
        'level' => trim((string)($data['level'] ?? '')),
        'instructions' => trim((string)($data['instructions'] ?? '')),
        'feedback' => in_array(($data['feedback'] ?? 'after'), ['immediate', 'after', 'score', 'hidden'], true) ? $data['feedback'] : 'after',
        'negative' => max(0, min(1, (float)($data['negative'] ?? 0))),
        'questions' => $norm['items'],
    ];
}

function ai_adjust_exam(string $prompt, array $current): array {
    $allowed = [
        'title' => 'string',
        'mode' => 'enum: exam, practice, mock, assignment',
        'duration' => 'integer minutes, 0 = untimed',
        'attempts' => 'integer, 0 = unlimited',
        'pass_mark' => 'integer 0-100',
        'level' => 'string',
        'feedback' => 'enum: immediate, after, score, hidden',
        'negative' => 'number 0-1 (fraction of question points deducted for a wrong answer)',
        'show_review' => '0 or 1',
        'shuffle_q' => '0 or 1',
        'shuffle_o' => '0 or 1',
        'instructions' => 'string, max 500 chars',
    ];
    $system = 'You adjust existing computer-based test settings for a tutoring school. Return ONLY a JSON object containing the keys that should change. '
        . 'Do not invent questions. Keep the teacher in control of publishing.';
    $user = "Teacher request: \"{$prompt}\"\n\nCurrent exam settings:\n" . json_encode($current, JSON_UNESCAPED_UNICODE)
        . "\n\nAllowed keys and values:\n" . json_encode($allowed, JSON_UNESCAPED_UNICODE)
        . "\nReturn only the changes. Use integers for flags.";
    $data = ai_json($system, $user, ['max_tokens' => 900, 'temperature' => 0.2]);
    if (isset($data['settings']) && is_array($data['settings'])) $data = $data['settings'];
    $out = [];
    if (isset($data['title'])) $out['title'] = mb_substr(trim((string)$data['title']), 0, 160) ?: $current['title'];
    if (isset($data['mode']) && in_array($data['mode'], ['exam', 'practice', 'mock', 'assignment'], true)) $out['mode'] = $data['mode'];
    if (isset($data['duration'])) $out['duration'] = max(0, min(600, (int)$data['duration']));
    if (isset($data['attempts'])) $out['attempts'] = max(0, min(50, (int)$data['attempts']));
    if (isset($data['pass_mark'])) $out['pass_mark'] = max(0, min(100, (int)$data['pass_mark']));
    if (isset($data['negative'])) $out['negative'] = max(0, min(1, (float)$data['negative']));
    if (isset($data['level'])) $out['level'] = mb_substr(trim((string)$data['level']), 0, 60);
    if (isset($data['feedback']) && in_array($data['feedback'], ['immediate', 'after', 'score', 'hidden'], true)) $out['feedback'] = $data['feedback'];
    foreach (['show_review', 'shuffle_q', 'shuffle_o'] as $flag) if (isset($data[$flag])) $out[$flag] = in_array($data[$flag], [1, '1', true, 'on'], true) ? 1 : 0;
    if (isset($data['instructions'])) $out['instructions'] = mb_substr(trim((string)$data['instructions']), 0, 500);
    if (!$out) throw new RuntimeException('Groq did not return any settings it could safely apply. Try a more specific instruction.');
    return $out;
}

function ai_normalize_questions_from_rows(array $rows, array $context, string $raw = ''): array {
    $rows = array_slice($rows, 0, 120);
    $raw = mb_scrub(mb_substr($raw, 0, 12000), 'UTF-8');
    $system = 'You convert messy imported exam questions into clean, structured question objects for a CBT system. '
        . 'Preserve the original meaning and answers. Fix broken formatting, split merged columns, trim prefixes, and infer the question type. '
        . 'Never invent answers that are not present. Return ONLY JSON.';
    $user = "Exam context: " . json_encode($context, JSON_UNESCAPED_UNICODE) . "\n\n"
        . ($raw !== '' ? "Raw CSV / pasted text (may be malformed):\n---\n" . $raw . "\n---\n\n" : '')
        . "Parsed rows:\n" . json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n\n"
        . 'Return JSON: {"questions":[{"type":"single|multi|tf|fill","text":"...","options":["..."],"answer":"...","points":1,"feedback":"..."}]}'
        . "\nRules: for single/multi choices the answer must match one of the option strings exactly (comma-separated for multi). "
        . "For true/false use True/False. For fill-in leave options empty. Keep explanation/feedback when supplied.";
    $data = ai_json($system, $user, ['max_tokens' => max(2500, count($rows) * 250), 'temperature' => 0.2]);
    $items = $data['questions'] ?? $data['items'] ?? $data;
    if (!is_array($items)) throw new RuntimeException('Groq did not return a question list.');
    $norm = normalize_question_list($items, (float)($context['points'] ?? 1));
    if (!$norm['items']) throw new RuntimeException('Groq did not return any usable questions.');
    return $norm;
}

/* ---------------- roster / onboarding ---------------- */

function ai_parse_roster(string $raw): array {
    $raw = mb_scrub(mb_substr($raw, 0, 20000), 'UTF-8');
    $system = 'You clean up messy student, parent and staff onboarding data for a tutoring school. '
        . 'Infer columns, split combined names/emails, detect roles, and repair obvious formatting. '
        . 'Do not invent phone numbers. Generate a sensible password only when asked. Return ONLY JSON.';
    $user = "Raw roster (CSV, spreadsheet paste, chat list or prose):\n---\n{$raw}\n---\n\n"
        . 'Return JSON: {"users":[{"role":"student|parent|staff|admin","name":"Full name","email":"lowercase@email","phone":"","parent_email":"","password":""}]}'
        . "\nRules: role defaults to student. parent_email links a student to an existing or listed parent. "
        . "Deduplicate identical emails. Keep all legitimate rows. Do not add people who are not in the source.";
    $data = ai_json($system, $user, ['max_tokens' => 5000, 'temperature' => 0.15]);
    $users = $data['users'] ?? $data['items'] ?? $data;
    return is_array($users) ? $users : [];
}

function parse_roster_csv(string $raw): array {
    $rows = csv_rows($raw);
    if (!$rows) return [];
    $header = array_map(fn($h) => preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim((string)$h))), $rows[0]);
    $hasHeader = (bool)array_intersect($header, ['name', 'full_name', 'email', 'e_mail', 'role', 'parent_email', 'parent', 'guardian_email']);
    $out = [];
    if ($hasHeader) {
        $map = [];
        foreach ($header as $i => $h) {
            $key = match (true) {
                in_array($h, ['name', 'full_name', 'student_name', 'fullname'], true) => 'name',
                in_array($h, ['email', 'e_mail', 'email_address', 'mail'], true) => 'email',
                in_array($h, ['role', 'type', 'user_type'], true) => 'role',
                in_array($h, ['parent_email', 'parent', 'guardian', 'guardian_email'], true) => 'parent_email',
                in_array($h, ['phone', 'phone_number', 'mobile', 'tel'], true) => 'phone',
                in_array($h, ['password', 'pass', 'temp_password'], true) => 'password',
                default => '',
            };
            if ($key !== '') $map[$i] = $key;
        }
        foreach (array_slice($rows, 1) as $r) {
            $u = [];
            foreach ($map as $i => $key) if ($key !== '' && isset($r[$i])) $u[$key] = trim((string)$r[$i]);
            if (!empty(array_filter($u))) $out[] = $u;
        }
    } else {
        foreach ($rows as $r) {
            $out[] = ['name' => trim((string)($r[0] ?? '')), 'email' => trim((string)($r[1] ?? '')), 'role' => trim((string)($r[2] ?? 'student')), 'parent_email' => trim((string)($r[3] ?? ''))];
        }
    }
    return $out;
}

/** Add emails/passwords where missing and annotate validation. */
function temp_password(int $len = 8): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
    $out = '';
    for ($i = 0; $i < $len; $i++) $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return $out;
}

function normalize_roster(array $rows): array {
    $out = [];
    $seen = [];
    foreach ($rows as $i => $r) {
        if (!is_array($r)) continue;
        $name = trim((string)($r['name'] ?? $r['full_name'] ?? ''));
        if ($name === '') continue;
        $role = strtolower(trim((string)($r['role'] ?? 'student')));
        $role = match (true) {
            str_contains($role, 'parent'), str_contains($role, 'guardian') => 'parent',
            str_contains($role, 'staff'), str_contains($role, 'tutor'), str_contains($role, 'teacher') => 'staff',
            str_contains($role, 'admin'), str_contains($role, 'owner') => 'admin',
            default => 'student',
        };
        $email = strtolower(trim((string)($r['email'] ?? '')));
        $generated = false;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $base = preg_replace('/[^a-z0-9]+/', '.', strtolower($name));
            $base = trim($base, '.') ?: ('user' . ($i + 1));
            $email = $base . '@import.local';
            $generated = true;
        }
        $n = 2; $baseEmail = $email;
        while (in_array($email, $seen, true)) { $email = preg_replace('/(@.*)$/', '+' . $n . '$1', $baseEmail); $n++; }
        $seen[] = $email;
        $exists = (bool)val('SELECT id FROM users WHERE email=?', [$email]);
        $password = trim((string)($r['password'] ?? ''));
        if ($password === '') $password = temp_password(8);
        $out[] = [
            'role' => $role,
            'name' => $name,
            'email' => $email,
            'phone' => trim((string)($r['phone'] ?? '')),
            'parent_email' => strtolower(trim((string)($r['parent_email'] ?? ''))),
            'password' => $password,
            'generated_email' => $generated,
            'exists' => $exists,
        ];
    }
    return $out;
}

/* ---------------- reports + remarks ---------------- */

function ai_report_theme(string $prompt, array $current, array $allowedKeys, array $enums = []): array {
    $system = 'You are a print/report designer for a school management system. Convert the user request into a report-card theme configuration. '
        . 'You may only use the allowed keys. Return ONLY a JSON object with the changed keys.';
    $user = "Request: \"{$prompt}\"\n\nCurrent configuration:\n" . json_encode($current, JSON_UNESCAPED_UNICODE)
        . "\n\nAllowed keys and value types:\n" . json_encode($allowedKeys, JSON_UNESCAPED_UNICODE)
        . ($enums ? "\nEnum values:\n" . json_encode($enums, JSON_UNESCAPED_UNICODE) : '')
        . "\nUse hex colours. Keep 0/1 flags as integers. Do not return markdown.";
    $data = ai_json($system, $user, ['max_tokens' => 1800, 'temperature' => 0.3]);
    if (isset($data['config']) && is_array($data['config'])) $data = $data['config'];
    if (!$data) throw new RuntimeException('Groq did not return any design changes.');
    return $data;
}

function ai_remark(array $context): string {
    $system = 'You write concise, professional, encouraging report-card remarks for a tutoring school. '
        . 'Two or three sentences, specific to the data, no grades fabricated beyond the data, no markdown.';
    $user = 'Student report data: ' . json_encode($context, JSON_UNESCAPED_UNICODE)
        . "\nWrite one overall remark for the term. Mention strengths and one concrete next step.";
    return trim(ai_text($system, $user, ['max_tokens' => 350, 'temperature' => 0.6]));
}

/* ---------------- generic CSV ---------------- */

function csv_rows(string $raw): array {
    $raw = mb_scrub($raw, 'UTF-8');
    $raw = str_replace(["\r\n", "\r"], "\n", trim($raw));
    $raw = preg_replace('/^\xEF\xBB\xBF/', '', $raw);
    if ($raw === '') return [];
    $first = strtok($raw, "\n") ?: '';
    $delims = [',' => substr_count($first, ','), "\t" => substr_count($first, "\t"), ';' => substr_count($first, ';')];
    arsort($delims);
    $delim = (string)array_key_first($delims) ?: ',';
    $fh = fopen('php://temp', 'r+');
    fwrite($fh, $raw);
    rewind($fh);
    $rows = [];
    while (($r = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) {
        if ($r === [null] || trim(implode('', array_map('strval', $r))) === '') continue;
        $rows[] = array_map(fn($c) => trim((string)$c), $r);
    }
    fclose($fh);
    return $rows;
}

function parse_question_csv(string $raw): array {
    $rows = csv_rows($raw);
    if (!$rows) return [];
    $header = array_map(fn($h) => preg_replace('/[^a-z0-9]+/', '_', mb_strtolower(trim((string)$h))), $rows[0]);
    $hasHeader = (bool)array_intersect($header, ['question', 'text', 'prompt', 'answer', 'correct_answer', 'option_a', 'options', 'type']);
    $items = [];
    if ($hasHeader) {
        $map = [];
        foreach ($header as $i => $h) {
            $key = match (true) {
                in_array($h, ['question', 'text', 'prompt', 'question_text', 'stem'], true) => 'text',
                in_array($h, ['answer', 'correct', 'correct_answer', 'answer_key', 'solution'], true) => 'answer',
                in_array($h, ['type', 'question_type', 'format'], true) => 'type',
                in_array($h, ['points', 'marks', 'score'], true) => 'points',
                in_array($h, ['feedback', 'explanation', 'reason', 'rationale'], true) => 'feedback',
                in_array($h, ['options', 'choices', 'answers'], true) => 'options',
                (bool)preg_match('/^option_?([a-h])$/', $h, $m) => 'option_' . $m[1],
                default => '',
            };
            if ($key !== '') $map[$i] = $key;
        }
        foreach (array_slice($rows, 1) as $r) {
            $q = ['options' => []];
            foreach ($map as $i => $key) {
                $val = trim((string)($r[$i] ?? ''));
                if ($val === '') continue;
                if (str_starts_with($key, 'option_')) $q['options'][] = $val;
                elseif ($key === 'options') $q['options'] = $val;
                else $q[$key] = $val;
            }
            if (!empty($q['text'])) $items[] = $q;
        }
    } else {
        foreach ($rows as $r) {
            // question, A, B, C, D, answer, [explanation]
            if (count($r) < 2) continue;
            $q = ['text' => $r[0], 'options' => array_values(array_filter(array_slice($r, 1, 4), 'strlen')), 'answer' => $r[5] ?? ''];
            if (count($r) > 6) $q['feedback'] = $r[6];
            $items[] = $q;
        }
    }
    return $items;
}

function question_csv_template(): string {
    return "question,type,option_a,option_b,option_c,option_d,answer,points,explanation\n"
        . "\"Solve: 2x + 6 = 14\",single,\"x = 2\",\"x = 4\",\"x = 6\",\"x = 8\",\"x = 4\",1,\"Subtract 6, then divide by 2.\"\n"
        . "\"Select all prime numbers\",multi,2,4,7,9,\"2,7\",1,\"A prime has exactly two factors.\"\n"
        . "\"x = 3 satisfies 4x - 5 = 7\",tf,True,False,,\"True\",1,\"4(3) - 5 = 7.\"\n"
        . "\"Simplify: 3a + 2a = ___\",fill,,,,,\"5a\",1,\"Combine like terms.\"\n";
}
