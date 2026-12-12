<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

final class RequestError extends RuntimeException {}

function fail(int $status, string $message): never {
    throw new RequestError($message, $status);
}

function reply(mixed $value, int $status = 200): never {
    http_response_code($status);
    if ($status !== 204) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    exit;
}

function settings(): array {
    $path = getenv('DEEP_CONFIG') ?: dirname(__DIR__, 2) . '/.config/deep/deep.env';
    $settings = [];
    foreach (is_readable($path) ? (file($path, FILE_IGNORE_NEW_LINES) ?: []) : [] as $line) {
        if (preg_match('/^\s*([A-Z_][A-Z0-9_]*)\s*=\s*(.*?)\s*$/D', $line, $match)) {
            $value = $match[2];
            if (strlen($value) >= 2 && in_array($value[0], ["'", '"'], true) && $value[0] === substr($value, -1)) {
                $value = substr($value, 1, -1);
            }
            $settings[$match[1]] = $value;
        }
    }
    foreach (['DEEP_USER', 'DEEP_PASSWORD', 'DEEPSEEK_API_KEY', 'MYSQL_DATABASE', 'MYSQL_USER'] as $name) {
        if (($settings[$name] ?? '') === '') {
            fail(503, 'Заполните настройки DEEP на сервере');
        }
    }
    return $settings;
}

function authenticate(array $settings): void {
    $user = (string) ($_SERVER['PHP_AUTH_USER'] ?? '');
    $password = (string) ($_SERVER['PHP_AUTH_PW'] ?? '');
    if ($user === '' && preg_match('/^Basic (\S+)$/i', $_SERVER['HTTP_AUTHORIZATION'] ?? '', $match)) {
        $decoded = base64_decode($match[1], true);
        if ($decoded !== false && str_contains($decoded, ':')) {
            [$user, $password] = explode(':', $decoded, 2);
        }
    }
    if (!hash_equals($settings['DEEP_USER'], $user) || !hash_equals($settings['DEEP_PASSWORD'], $password)) {
        header('WWW-Authenticate: Basic realm="DEEP", charset="UTF-8"');
        fail(401, 'Требуется вход');
    }
}

function connectDb(array $settings): PDO {
    $host = $settings['MYSQL_HOST'] ?? '127.0.0.1';
    $port = (int) ($settings['MYSQL_PORT'] ?? 3306);
    $database = $settings['MYSQL_DATABASE'];
    return new PDO(
        "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
        $settings['MYSQL_USER'],
        $settings['MYSQL_PASSWORD'] ?? '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
         PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5],
    );
}

function query(PDO $db, string $sql, array $parameters = []): PDOStatement {
    $statement = $db->prepare($sql);
    $statement->execute($parameters);
    return $statement;
}

function migrate(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS threads (
        id CHAR(32) PRIMARY KEY, title VARCHAR(120) NOT NULL,
        updated_at TIMESTAMP(6) DEFAULT CURRENT_TIMESTAMP(6)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->exec('CREATE TABLE IF NOT EXISTS messages (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, thread_id CHAR(32) NOT NULL,
        role VARCHAR(12) NOT NULL, content MEDIUMTEXT NOT NULL,
        FOREIGN KEY (thread_id) REFERENCES threads(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->exec('CREATE TABLE IF NOT EXISTS attachments (
        id CHAR(32) PRIMARY KEY, message_id BIGINT UNSIGNED NOT NULL,
        mime VARCHAR(32) NOT NULL, content MEDIUMBLOB NOT NULL,
        FOREIGN KEY (message_id) REFERENCES messages(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function ensureThread(PDO $db, string $id, bool $lock = false): array {
    $row = query($db, 'SELECT title FROM threads WHERE id=?' . ($lock ? ' FOR UPDATE' : ''), [$id])->fetch();
    if (!$row) {
        fail(404, 'Диалог не найден');
    }
    return $row;
}

function ensureUsageTable(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS deepseek_usage (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        prompt_tokens BIGINT UNSIGNED NOT NULL,
        completion_tokens BIGINT UNSIGNED NOT NULL,
        total_tokens BIGINT UNSIGNED NOT NULL
    ) ENGINE=InnoDB');
}

function ensureForecastTable(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS deepseek_daily_cost (
        usage_day DATE NOT NULL,
        model VARCHAR(64) NOT NULL,
        cache_hit BIGINT UNSIGNED NOT NULL,
        cache_miss BIGINT UNSIGNED NOT NULL,
        output_tokens BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (usage_day, model)
    ) ENGINE=InnoDB');
}

function spendingForecast(PDO $db): array {
    // Per million tokens, off-peak rates. Peak rates are twice these values.
    // https://api-docs.deepseek.com/quick_start/pricing/
    $rates = [
        'USD' => ['deepseek-flash' => [0.003, 0.15, 0.60], 'deepseek-v4-pro' => [0.022, 0.66, 1.98]],
        'CNY' => ['deepseek-flash' => [0.02, 1.0, 4.0], 'deepseek-v4-pro' => [0.15, 4.5, 13.5]],
    ];
    ensureForecastTable($db);
    $rows = $db->query('SELECT model, SUM(cache_hit) AS hits, SUM(cache_miss) AS misses,
        SUM(output_tokens) AS output_tokens,
        DATEDIFF(UTC_DATE(), MIN(usage_day)) + 1 AS observed_days
        FROM deepseek_daily_cost WHERE usage_day BETWEEN UTC_DATE() - INTERVAL 6 DAY AND UTC_DATE()
        GROUP BY model')->fetchAll();
    $days = max([0, ...array_column($rows, 'observed_days')]);
    $byCurrency = [];
    if ($days >= 2) {
        foreach ($rates as $currency => $models) {
            $sum = 0.0;
            foreach ($rows as $row) {
                [$hit, $miss, $output] = $models[$row['model']] ?? [0, 0, 0];
                $sum += $row['hits'] * $hit + $row['misses'] * $miss + $row['output_tokens'] * $output;
            }
            $daily = $sum / 1000000 / $days;
            $byCurrency[$currency] = ['low' => $daily, 'high' => $daily * 2];
        }
    }
    return ['days' => (int) $days, 'per_day' => $byCurrency];
}

function recordUsage(PDO $db, string $model, array $usage, int $cacheHit): void {
    ensureUsageTable($db);
    ensureForecastTable($db);
    [$input, $output] = $usage;
    $cacheMiss = $input - $cacheHit;
    $db->beginTransaction();
    try {
        query($db, 'INSERT INTO deepseek_usage (prompt_tokens,completion_tokens,total_tokens) VALUES (?,?,?)',
            $usage);
        query($db, 'INSERT INTO deepseek_daily_cost (usage_day,model,cache_hit,cache_miss,output_tokens)
            VALUES (UTC_DATE(),?,?,?,?) ON DUPLICATE KEY UPDATE
            cache_hit=cache_hit+?,cache_miss=cache_miss+?,output_tokens=output_tokens+?',
            [$model, $cacheHit, $cacheMiss, $output, $cacheHit, $cacheMiss, $output]);
        $db->commit();
    } catch (Throwable $failure) {
        $db->rollBack();
        throw $failure;
    }
}

function usageStats(PDO $db): array {
    ensureUsageTable($db);
    $totals = $db->query('SELECT COUNT(*) AS requests,
        COALESCE(SUM(prompt_tokens), 0) AS prompt_tokens,
        COALESCE(SUM(completion_tokens), 0) AS completion_tokens,
        COALESCE(SUM(total_tokens), 0) AS total_tokens FROM deepseek_usage')->fetch();
    $last = $db->query('SELECT prompt_tokens, completion_tokens, total_tokens
        FROM deepseek_usage ORDER BY id DESC LIMIT 1')->fetch();
    return ['totals' => $totals, 'last' => $last ?: null, 'forecast' => spendingForecast($db)];
}

function accountBalance(array $settings): array {
    $curl = curl_init('https://api.deepseek.com/user/balance');
    curl_setopt_array($curl, [
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $settings['DEEPSEEK_API_KEY']],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 8,
    ]);
    $response = curl_exec($curl);
    $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $payload = $status === 200 && is_string($response) ? json_decode($response, true) : null;
    if (!is_bool($payload['is_available'] ?? null) || !is_array($payload['balance_infos'] ?? null)) {
        return ['error' => $status > 0 && $status !== 200
            ? "Баланс недоступен: DeepSeek вернул HTTP $status"
            : 'Не удалось получить баланс DeepSeek'];
    }
    return ['available' => $payload['is_available'], 'balances' => $payload['balance_infos']];
}

function threadMessages(PDO $db, string $thread): array {
    ensureThread($db, $thread);
    $messages = query($db, 'SELECT id, role, content FROM messages WHERE thread_id=? ORDER BY id', [$thread])->fetchAll();
    $images = query($db, 'SELECT a.id, a.message_id FROM attachments a JOIN messages m
        ON m.id=a.message_id WHERE m.thread_id=? ORDER BY a.id', [$thread])->fetchAll();
    $byMessage = [];
    foreach ($images as $image) {
        $byMessage[$image['message_id']][] = $image['id'];
    }
    foreach ($messages as &$message) {
        $message['images'] = $byMessage[$message['id']] ?? [];
    }
    return $messages;
}

function readPrompt(): array {
    $limit = 22 * 1024 * 1024;
    $body = file_get_contents('php://input', false, null, 0, $limit + 1);
    if ($body === false || strlen($body) > $limit) {
        fail(413, 'Слишком большой запрос');
    }
    $payload = json_decode($body, true);
    $text = $payload['text'] ?? null;
    $images = $payload['images'] ?? [];
    if (!is_string($text) || strlen($text) > 400000 || !is_array($images) || count($images) > 3) {
        fail(422, 'Некорректное сообщение или слишком много вложений');
    }
    $text = trim($text);
    if ($text === '' && !$images) {
        fail(422, 'Добавьте текст или скриншот');
    }
    $decoded = [];
    foreach ($images as $image) {
        $data = is_string($image) ? base64_decode($image, true) : false;
        $size = $data !== false && strlen($data) <= 5 * 1024 * 1024 ? @getimagesizefromstring($data) : false;
        if ($size === false || !in_array($size['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)
            || $size[0] * $size[1] > 20000000) {
            fail(422, 'Нужен корректный PNG, JPEG или WebP до 5 МБ');
        }
        $decoded[] = ['mime' => $size['mime'], 'content' => $data];
    }
    return [$text, $decoded, $payload['model'] ?? null];
}

function requestedModel(array $settings, mixed $model, array $images): string {
    $model ??= $settings['DEEPSEEK_MODEL'] ?? 'deepseek-flash';
    if ($model === 'deepseek-v4-flash') {
        $model = 'deepseek-flash';
    }
    if (!in_array($model, ['deepseek-flash', 'deepseek-v4-pro'], true)) {
        fail(422, 'Выберите DeepSeek Flash или DeepSeek Pro');
    }
    if ($images && $model !== 'deepseek-flash') {
        fail(422, 'Для скриншотов выберите DeepSeek Flash');
    }
    return $model;
}

const DEFAULT_MODEL_PROMPT = 'Ты помощник разработчика PHP, JavaScript, CSS, WordPress и WooCommerce. '
    . 'Отвечай на языке пользователя. Код оформляй в Markdown. При разборе терминала объясняй, что проверить и какой вывод вернуть.';

function ensurePromptTable(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS deepseek_model_prompts (
        model VARCHAR(64) PRIMARY KEY,
        prompt TEXT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function modelPrompt(PDO $db, string $model): array {
    ensurePromptTable($db);
    $saved = query($db, 'SELECT prompt FROM deepseek_model_prompts WHERE model=?', [$model])->fetchColumn();
    return ['model' => $model, 'prompt' => $saved === false ? DEFAULT_MODEL_PROMPT : $saved,
        'custom' => $saved !== false];
}

function saveModelPrompt(PDO $db, array $settings): array {
    $body = file_get_contents('php://input', false, null, 0, 80001);
    if ($body === false || strlen($body) > 80000) {
        fail(413, 'Слишком большой промпт');
    }
    $payload = json_decode($body, true);
    $model = $payload['model'] ?? null;
    $prompt = $payload['prompt'] ?? null;
    if (!is_string($model) || !is_string($prompt) || preg_match('/\A.{0,12000}\z/us', $prompt) !== 1) {
        fail(422, 'Укажите модель и промпт до 12 000 символов');
    }
    $model = requestedModel($settings, $model, []);
    $prompt = trim($prompt);
    ensurePromptTable($db);
    if ($prompt === '') {
        query($db, 'DELETE FROM deepseek_model_prompts WHERE model=?', [$model]);
        return ['model' => $model, 'prompt' => DEFAULT_MODEL_PROMPT, 'custom' => false];
    }
    query($db, 'INSERT INTO deepseek_model_prompts (model,prompt) VALUES (?,?)
        ON DUPLICATE KEY UPDATE prompt=?', [$model, $prompt, $prompt]);
    return ['model' => $model, 'prompt' => $prompt, 'custom' => true];
}

function modelContent(string $text, array $images): string|array {
    if (!$images) {
        return $text === '' ? 'Разбери скриншот.' : $text;
    }
    $parts = [['type' => 'text', 'text' => $text === '' ? 'Разбери скриншот.' : $text]];
    foreach ($images as $image) {
        $parts[] = ['type' => 'image_url', 'image_url' => [
            'url' => 'data:' . $image['mime'] . ';base64,' . base64_encode($image['content']),
        ]];
    }
    return $parts;
}

function preparePrompt(PDO $db, string $thread, string $text, array $images, bool $vision, string $systemPrompt): array {
    $db->beginTransaction();
    try {
        ensureThread($db, $thread, true);
        $history = query($db, 'SELECT id, role, content FROM (SELECT id, role, content FROM messages
            WHERE thread_id=? ORDER BY id DESC LIMIT 39) AS recent ORDER BY id', [$thread])->fetchAll();
        query($db, "INSERT INTO messages (thread_id,role,content) VALUES (?,'user',?)", [$thread, $text]);
        $message = $db->lastInsertId();
        foreach ($images as $image) {
            query($db, 'INSERT INTO attachments (id,message_id,mime,content) VALUES (?,?,?,?)',
                [bin2hex(random_bytes(16)), $message, $image['mime'], $image['content']]);
        }
        if (!$history) {
            $title = preg_replace('/\s+/u', ' ', $text);
            preg_match('/^.{0,72}/us', $title, $match);
            query($db, 'UPDATE threads SET title=?, updated_at=CURRENT_TIMESTAMP(6) WHERE id=?',
                [($match[0] ?? '') ?: 'Скриншот', $thread]);
        } else {
            query($db, 'UPDATE threads SET updated_at=CURRENT_TIMESTAMP(6) WHERE id=?', [$thread]);
        }
        $db->commit();
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }

    $budget = 20 * 1024 * 1024 - array_sum(array_map(static fn(array $image): int => strlen($image['content']), $images));
    $context = [];
    foreach (array_reverse($history) as $row) {
        $attached = [];
        if ($vision && $row['role'] === 'user' && $budget > 0) {
            foreach (query($db, 'SELECT mime, content FROM attachments WHERE message_id=? ORDER BY id', [$row['id']]) as $image) {
                $length = strlen($image['content']);
                if ($length <= $budget) {
                    $attached[] = $image;
                    $budget -= $length;
                }
            }
        }
        $historicalText = !$vision && $row['content'] === '' ? 'В этом сообщении был скриншот.' : $row['content'];
        $context[] = ['role' => $row['role'], 'content' => modelContent($historicalText, $attached)];
    }
    return [
        ['role' => 'system', 'content' => $systemPrompt],
        ...array_reverse($context),
        ['role' => 'user', 'content' => modelContent($text, $images)],
    ];
}

function sendEvent(string $name, mixed $value): void {
    echo 'data: ' . json_encode([$name => $value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n\n";
    flush();
}

function upstreamFailure(int $code, bool $receivedAnswer): string {
    return match ($code) {
        CURLE_OPERATION_TIMEDOUT => $receivedAnswer
            ? 'Истекло время ожидания. Сохранена полученная часть ответа.'
            : 'DeepSeek не прислал ответ за отведённое время. Попробуйте ещё раз.',
        CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_RESOLVE_PROXY =>
            'Сервер DEEP не смог определить адрес DeepSeek.',
        CURLE_COULDNT_CONNECT => 'Сервер DEEP не смог подключиться к DeepSeek.',
        CURLE_SSL_CONNECT_ERROR, CURLE_PEER_FAILED_VERIFICATION =>
            'Не удалось установить защищённое соединение с DeepSeek.',
        CURLE_OK => $receivedAnswer
            ? 'DeepSeek закрыл поток до завершения. Сохранена полученная часть ответа.'
            : 'DeepSeek закрыл поток и не прислал текст ответа.',
        default => $receivedAnswer
            ? "Соединение с DeepSeek прервалось (cURL $code). Сохранена полученная часть ответа."
            : "Соединение с DeepSeek прервалось до первого ответа (cURL $code).",
    };
}

function streamAnswer(PDO $db, array $settings, string $thread): never {
    [$text, $images, $selectedModel] = readPrompt();
    $model = requestedModel($settings, $selectedModel, $images);
    $lock = 'deep-thread-' . $thread;
    if ((int) query($db, 'SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== 1) {
        fail(409, 'В этом диалоге уже генерируется ответ');
    }
    $systemPrompt = modelPrompt($db, $model)['prompt'];
    $context = preparePrompt($db, $thread, $text, $images, $model === 'deepseek-flash', $systemPrompt);
    $request = json_encode([
        'model' => $model,
        'messages' => $context, 'stream' => true, 'max_tokens' => 8192,
        'stream_options' => ['include_usage' => true],
        'thinking' => ['type' => 'disabled'],
    ], JSON_THROW_ON_ERROR);

    ignore_user_abort(true);
    set_time_limit(150);
    ini_set('zlib.output_compression', '0');
    while (ob_get_level() > 0 && ob_end_clean()) {}
    header('Content-Type: text/event-stream; charset=utf-8');
    header('Cache-Control: no-cache, no-transform');
    header('X-Accel-Buffering: no');
    echo ": connected\n\n";
    flush();

    $answer = '';
    $buffer = '';
    $finished = false;
    $usage = null;
    $cacheHit = 0;
    $error = null;
    try {
        $curl = curl_init('https://api.deepseek.com/chat/completions');
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $request,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $settings['DEEPSEEK_API_KEY'], 'Content-Type: application/json'],
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$answer, &$buffer, &$finished, &$usage, &$cacheHit): int {
                $length = strlen($chunk);
                if (curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
                    return $length;
                }
                $buffer .= $chunk;
                while (($end = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $end), "\r");
                    $buffer = substr($buffer, $end + 1);
                    if (!str_starts_with($line, 'data:')) {
                        continue;
                    }
                    $data = trim(substr($line, 5));
                    if ($data === '[DONE]') {
                        $finished = true;
                        continue;
                    }
                    $event = json_decode($data, true);
                    $tokens = $event['usage'] ?? null;
                    if (is_array($tokens)) {
                        $counts = array_map(static fn(string $field): mixed => $tokens[$field] ?? null,
                            ['prompt_tokens', 'completion_tokens', 'total_tokens']);
                        if (count(array_filter($counts, static fn(mixed $n): bool => is_int($n) && $n >= 0)) === 3) {
                            $usage = $counts;
                            $cacheHit = max(0, min($counts[0], (int) ($tokens['prompt_cache_hit_tokens']
                                ?? $tokens['prompt_tokens_details']['cached_tokens'] ?? 0)));
                        }
                    }
                    $delta = $event['choices'][0]['delta']['content'] ?? '';
                    if (is_string($delta) && $delta !== '') {
                        $answer .= $delta;
                        sendEvent('delta', $delta);
                    }
                }
                return connection_aborted() ? 0 : $length;
            },
        ]);
        $result = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $transportCode = curl_errno($curl);
        if ($status === 402) {
            $error = 'DeepSeek: недостаточно средств на балансе API (HTTP 402)';
        } elseif ($status !== 200 && $status !== 0) {
            $error = "DeepSeek вернул HTTP $status";
        } elseif ($result === false || !$finished) {
            $error = upstreamFailure($transportCode, $answer !== '');
            if (!connection_aborted()) {
                error_log(sprintf('DEEP upstream: model=%s HTTP=%d curl=%d duration=%.2fs bytes=%d done=%d',
                    $model, $status, $transportCode, curl_getinfo($curl, CURLINFO_TOTAL_TIME), strlen($answer), (int) $finished));
            }
        } elseif ($answer === '') {
            $error = 'DeepSeek завершил запрос без текста ответа.';
        }
    } catch (Throwable $failure) {
        error_log('DEEP streaming error: ' . $failure->getMessage());
        $error = 'Ошибка соединения с DeepSeek';
    } finally {
        if ($usage !== null) {
            try {
                recordUsage($db, $model, $usage, $cacheHit);
            } catch (Throwable $failure) {
                error_log('DEEP usage recording failed: ' . $failure->getMessage());
            }
        }
        try {
            if ($answer !== '') {
                query($db, "INSERT INTO messages (thread_id,role,content)
                    SELECT id,'assistant',? FROM threads WHERE id=?", [$answer, $thread]);
            }
        } catch (Throwable $failure) {
            error_log('DEEP persistence error: ' . $failure->getMessage());
            $error = 'Не удалось сохранить ответ';
        }
        try {
            query($db, 'SELECT RELEASE_LOCK(?)', [$lock]);
        } catch (PDOException) {
            // MySQL releases the named lock when the connection closes.
        }
    }
    if (!connection_aborted()) {
        $error === null ? sendEvent('done', true) : sendEvent('error', $error);
    }
    exit;
}

try {
    $route = $_GET['route'] ?? '/';
    $method = $_SERVER['REQUEST_METHOD'];
    $settings = settings();
    if ($route === '/health' && $method === 'GET') {
        connectDb($settings)->query('SELECT 1');
        reply(['ok' => true]);
    }
    authenticate($settings);
    if ($method !== 'GET' && ($_SERVER['HTTP_X_DEEP_REQUEST'] ?? '') !== '1') {
        fail(403, 'Недопустимый запрос');
    }
    if ($route === '/' && $method === 'GET') {
        header('Content-Type: text/html; charset=utf-8');
        readfile(__DIR__ . '/static/index.html');
        exit;
    }
    if (!is_string($route)) {
        fail(404, 'Маршрут не найден');
    }
    $db = connectDb($settings);
    if ($route === '/api/model-prompt') {
        if ($method === 'GET') {
            reply(modelPrompt($db, requestedModel($settings, $_GET['model'] ?? null, [])));
        }
        if ($method === 'POST') {
            reply(saveModelPrompt($db, $settings));
        }
    }
    if ($route === '/api/stats' && $method === 'GET') {
        reply(['usage' => usageStats($db), 'balance' => accountBalance($settings)]);
    }
    if ($route === '/api/threads') {
        migrate($db);
        if ($method === 'GET') {
            reply(query($db, 'SELECT id,title FROM threads ORDER BY updated_at DESC,id')->fetchAll());
        }
        if ($method === 'POST') {
            $id = bin2hex(random_bytes(16));
            $title = 'Новый диалог';
            query($db, 'INSERT INTO threads (id,title) VALUES (?,?)', [$id, $title]);
            reply(['id' => $id, 'title' => $title]);
        }
    }
    if (preg_match('~^/api/threads/([a-f0-9]{32})(?:/(messages|stream))?$~D', $route, $parts)) {
        $thread = $parts[1];
        $action = $parts[2] ?? '';
        if ($action === '' && $method === 'DELETE') {
            query($db, 'DELETE FROM threads WHERE id=?', [$thread]);
            reply(null, 204);
        }
        if ($action === 'messages' && $method === 'GET') {
            reply(threadMessages($db, $thread));
        }
        if ($action === 'stream' && $method === 'POST') {
            streamAnswer($db, $settings, $thread);
        }
    }
    if ($method === 'GET' && preg_match('~^/api/images/([a-f0-9]{32})$~D', $route, $parts)) {
        $image = query($db, 'SELECT mime,content FROM attachments WHERE id=?', [$parts[1]])->fetch();
        if (!$image) {
            fail(404, 'Скриншот не найден');
        }
        header('Content-Type: ' . $image['mime']);
        echo $image['content'];
        exit;
    }
    fail(404, 'Маршрут не найден');
} catch (RequestError $error) {
    reply(['detail' => $error->getMessage()], $error->getCode());
} catch (Throwable $error) {
    error_log('DEEP request failed: ' . $error->getMessage());
    if (!headers_sent()) {
        reply(['detail' => 'Ошибка на сервере DEEP'], 500);
    }
}
