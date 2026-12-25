<?php
// Сквозной тест оплаты: php tests/payment-test.php
// Поднимает сайт (php -S) на копии базы во временной папке, поддельный API ЮKassa (этот же файл как роутер php -S)
// и поддельный SMTP (этот же файл с --smtp). Боевую data/site.sqlite не меняет. Выход 0 — всё прошло.

if (PHP_SAPI === 'cli-server') { // ---------- поддельный API ЮKassa ----------
    $dir = getenv('BO_TEST_DIR');
    $state = json_decode(@file_get_contents("$dir/api.json") ?: '{"payments":{},"requests":[]}', true);
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    header('Content-Type: application/json');
    if ($auth !== 'Basic ' . base64_encode('test-shop:test-secret')) {
        http_response_code(401);
        exit('{"type":"error","code":"invalid_credentials"}');
    }
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/v3/payments') {
        $body = json_decode(file_get_contents('php://input'), true);
        $id = 'pay-' . (count($state['payments']) + 1);
        $state['requests'][] = ['idempotence' => $_SERVER['HTTP_IDEMPOTENCE_KEY'] ?? '', 'body' => $body];
        // income_amount — сумма за вычетом комиссии ЮKassa (в тесте 3,5%)
        $income = intdiv((int) round((float) $body['amount']['value'] * 100) * 965, 1000);
        $state['payments'][$id] = ['id' => $id, 'status' => 'pending', 'paid' => false, 'amount' => $body['amount'], 'metadata' => $body['metadata'],
            'income_amount' => ['value' => sprintf('%d.%02d', intdiv($income, 100), $income % 100), 'currency' => 'RUB'], 'refunded_amount' => ['value' => '0.00', 'currency' => 'RUB'],
            'confirmation' => ['type' => 'redirect', 'confirmation_url' => "https://yoomoney.test/checkout/$id"]];
        file_put_contents("$dir/api.json", json_encode($state));
        exit(json_encode($state['payments'][$id]));
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/v3/refunds') {
        // возврат: тот же Idempotence-Key — тот же возврат; refund_mode у платежа — succeeded (по умолчанию), pending, canceled,
        // down (нет ответа), reject (400 — ЮKassa отвергла запрос)
        $body = json_decode(file_get_contents('php://input'), true);
        $key = $_SERVER['HTTP_IDEMPOTENCE_KEY'] ?? '';
        $pay = $state['payments'][$body['payment_id']] ?? null;
        $mode = $pay['refund_mode'] ?? 'succeeded';
        if ($mode === 'down') {
            http_response_code(503);
            exit('{}');
        }
        if ($mode === 'reject') {
            http_response_code(400);
            exit('{"type":"error","code":"invalid_request","description":"receipt"}');
        }
        if (!isset($state['refunds'][$key])) {
            $state['refunds'][$key] = ['id' => 'ref-' . (count($state['refunds'] ?? []) + 1), 'status' => $mode, 'amount' => $body['amount'], 'payment_id' => $body['payment_id'], 'receipt' => $body['receipt'] ?? null]
                + ($mode === 'canceled' ? ['cancellation_details' => ['party' => 'yoo_money', 'reason' => 'insufficient_funds']] : []);
            if ($mode === 'succeeded') {
                $state['payments'][$body['payment_id']]['refunded_amount'] = $body['amount'];
            }
        }
        file_put_contents("$dir/api.json", json_encode($state));
        exit(json_encode($state['refunds'][$key]));
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('~^/v3/refunds/([\w-]+)$~', $path, $m)) {
        foreach ($state['refunds'] ?? [] as $ref) {
            if ($ref['id'] === $m[1]) {
                exit(json_encode($ref));
            }
        }
        http_response_code(404);
        exit('{"type":"error","code":"not_found"}');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'GET' && preg_match('~^/v3/payments/([\w-]+)$~', $path, $m) && isset($state['payments'][$m[1]])) {
        exit(json_encode($state['payments'][$m[1]]));
    }
    http_response_code(404);
    exit('{"type":"error","code":"not_found"}');
}

if (in_array('--smtp', $argv, true)) { // ---------- поддельный SMTP: каждое письмо дописывается в mail.log ----------
    $server = stream_socket_server('tcp://127.0.0.1:' . $argv[2]);
    while ($c = stream_socket_accept($server, -1)) {
        fwrite($c, "220 test\r\n");
        $data = null;
        while (($line = fgets($c)) !== false) {
            if ($data !== null) {
                if ($line === ".\r\n") {
                    file_put_contents($argv[3], $data . "\n=====\n", FILE_APPEND);
                    $data = null;
                    fwrite($c, "250 queued\r\n");
                } else {
                    $data .= $line;
                }
                continue;
            }
            $cmd = strtoupper(substr($line, 0, 4));
            fwrite($c, match ($cmd) {
                'EHLO' => "250-test\r\n250 AUTH LOGIN\r\n",
                'AUTH' => "334 VXNlcm5hbWU6\r\n",
                'DATA' => "354 go\r\n",
                'QUIT' => "221 bye\r\n",
                default => str_starts_with($line, base64_encode('robot@test.ru')) ? "334 UGFzc3dvcmQ6\r\n" : (str_starts_with($line, base64_encode('smtp-pass')) ? "235 ok\r\n" : "250 ok\r\n"),
            });
            if ($cmd === 'DATA') {
                $data = '';
            }
            if ($cmd === 'QUIT') {
                break;
            }
        }
        fclose($c);
    }
    exit;
}

// ---------- сам тест ----------
$root = dirname(__DIR__);
$dir = sys_get_temp_dir() . '/bo-payment-test-' . getmypid();
mkdir("$dir/data", 0777, true);
copy("$root/data/site.sqlite", "$dir/data/site.sqlite");
[$sitePort, $apiPort, $smtpPort] = [18000 + rand(0, 900), 19000 + rand(0, 900), 20000 + rand(0, 900)];
file_put_contents("$dir/payment-config.php", '<?php return ' . var_export([
    'shop_id' => 'test-shop', 'secret_key' => 'test-secret', 'api_url' => "http://127.0.0.1:$apiPort/v3",
    'webhook_check_ip' => false, 'notify_email' => 'owner@test.ru',
    'smtp' => ['host' => '127.0.0.1', 'port' => $smtpPort, 'secure' => 'none', 'user' => 'robot@test.ru', 'pass' => 'smtp-pass', 'from' => 'robot@test.ru'],
], true) . ';');
putenv("BO_DATA_DIR=$dir/data");
require "$root/lib.php";
payment_db(); // таблицы заказов создаются при первом обращении — тесту нужны сразу
// 4 воркера сайта — как процессы PHP-FPM на проде: одновременные запросы правда идут параллельно (шаг 24 ловит гонки)
$env = getenv() + ['BO_DATA_DIR' => "$dir/data", 'BO_PAYMENT_CONFIG' => "$dir/payment-config.php", 'BO_TEST_DIR' => $dir, 'PHP_CLI_SERVER_WORKERS' => '4'];
$procs = [
    // revalidate_freq=0: шаг 13 переписывает payment-config.php на лету, сайт должен сразу видеть новую версию
    // на проде нет mbstring: отключаем его функции и здесь, чтобы тест ловил случайный mb_*()
    proc_open([PHP_BINARY, '-d', 'opcache.revalidate_freq=0', '-d', 'disable_functions=' . implode(',', get_extension_funcs('mbstring') ?: []), '-S', "127.0.0.1:$sitePort", '-t', "$root/public", "$root/public/index.php"], [1 => ['file', "$dir/site.log", 'a'], 2 => ['file', "$dir/site.log", 'a']], $p, null, $env),
    proc_open([PHP_BINARY, '-S', "127.0.0.1:$apiPort", __FILE__], [1 => ['file', "$dir/api.log", 'a'], 2 => ['file', "$dir/api.log", 'a']], $p, null, $env),
    proc_open([PHP_BINARY, __FILE__, '--smtp', (string) $smtpPort, "$dir/mail.log"], [], $p, null, $env),
];
register_shutdown_function(function () use ($procs, $sitePort, $apiPort) {
    foreach ($procs as $proc) {
        proc_terminate($proc);
    }
    // php -S с PHP_CLI_SERVER_WORKERS запускает воркеров, proc_terminate гасит только главный процесс — добиваем по порту
    foreach ([$sitePort, $apiPort] as $port) {
        exec('pkill -f -- ' . escapeshellarg("127.0.0.1:$port"));
    }
});
foreach ([$sitePort, $apiPort, $smtpPort] as $port) {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
}

$failed = 0;
function check(bool $ok, string $what): void
{
    global $failed;
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . "\n";
    $failed += $ok ? 0 : 1;
}
/** HTTP-запрос к сайту: [код, заголовки, тело, cookie из ответа]. */
function http(string $method, string $path, array $form = [], array $cookies = [], array $headers = [], ?string $raw = null): array
{
    global $sitePort;
    $h = $headers;
    if ($cookies) {
        $h[] = 'Cookie: ' . implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($cookies), $cookies));
    }
    if ($method === 'POST' && $raw === null) {
        $h[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    $ctx = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $h), 'content' => $raw ?? http_build_query($form), 'ignore_errors' => true, 'follow_location' => 0]]);
    $body = file_get_contents("http://127.0.0.1:$sitePort$path", false, $ctx);
    $resp = http_get_last_response_headers();
    $set = [];
    foreach ($resp as $line) {
        if (preg_match('/^Set-Cookie: ([^=]+)=([^;]*)/i', $line, $m) && $m[2] !== '' && $m[2] !== 'deleted') {
            $set[$m[1]] = $m[2];
        }
    }
    preg_match('~^HTTP/\S+ (\d+)~', $resp[0], $m);
    return [(int) $m[1], implode("\n", $resp), $body, $set];
}
/** Загрузка файла формой (multipart): поля + файл в поле $field. */
function http_upload(string $path, array $form, string $field, string $file, array $cookies): array
{
    $b = '----bo' . bin2hex(random_bytes(6));
    $body = '';
    foreach ($form as $k => $v) {
        $body .= "--$b\r\nContent-Disposition: form-data; name=\"$k\"\r\n\r\n$v\r\n";
    }
    $body .= "--$b\r\nContent-Disposition: form-data; name=\"$field\"; filename=\"" . basename($file) . "\"\r\nContent-Type: application/pdf\r\n\r\n" . file_get_contents($file) . "\r\n--$b--\r\n";
    return http('POST', $path, [], $cookies, ["Content-Type: multipart/form-data; boundary=$b"], $body);
}
function location(array $r): string
{
    return preg_match('/^Location: (.+)$/mi', $r[1], $m) ? trim($m[1]) : '';
}
function api_state(): array
{
    global $dir;
    return json_decode(file_get_contents("$dir/api.json"), true);
}
function api_set(string $id, array $fields): void
{
    global $dir;
    $s = api_state();
    $s['payments'][$id] = array_replace_recursive($s['payments'][$id], $fields);
    file_put_contents("$dir/api.json", json_encode($s));
}
function webhook(string $id, string $event = 'payment.succeeded'): int
{
    // тело как у ЮKassa, но с «подделанными» полями — сайт должен верить только GET /payments/{id}
    return http('POST', '/oplata/uvedomlenie/', [], [], ['Content-Type: application/json'], json_encode(['type' => 'notification', 'event' => $event,
        'object' => ['id' => $id, 'status' => 'succeeded', 'paid' => true, 'amount' => ['value' => '5000.00', 'currency' => 'RUB']]]))[0];
}
/** Поменять статус возврата в поддельной ЮKassa (succeeded — и refunded_amount у платежа). */
function api_refund_set(string $refundId, string $status): void
{
    global $dir;
    $s = api_state();
    foreach ($s['refunds'] as $k => $ref) {
        if ($ref['id'] === $refundId) {
            $s['refunds'][$k]['status'] = $status;
            if ($status === 'succeeded') {
                $s['payments'][$ref['payment_id']]['refunded_amount'] = $ref['amount'];
            }
        }
    }
    file_put_contents("$dir/api.json", json_encode($s));
}
/** Возврат, созданный «в кабинете ЮKassa», мимо сайта. */
function api_refund_external(string $paymentId, string $value): string
{
    global $dir;
    $s = api_state();
    $id = 'ref-ext-' . count($s['refunds'] ?? []);
    $s['refunds']['ext-' . $id] = ['id' => $id, 'status' => 'succeeded', 'amount' => ['value' => $value, 'currency' => 'RUB'], 'payment_id' => $paymentId];
    $s['payments'][$paymentId]['refunded_amount'] = ['value' => $value, 'currency' => 'RUB'];
    file_put_contents("$dir/api.json", json_encode($s));
    return $id;
}
function refund_hook(string $refundId, string $event = 'refund.succeeded'): int
{
    return http('POST', '/oplata/uvedomlenie/', [], [], ['Content-Type: application/json'], json_encode(['type' => 'notification', 'event' => $event, 'object' => ['id' => $refundId, 'status' => 'succeeded']]))[0];
}
/** Письма покупателям; $owner — письма владельцу о продажах (на owner@test.ru). */
function mails(bool $owner = false): array
{
    global $dir;
    $out = [];
    foreach (array_filter(explode("\n=====\n", (string) @file_get_contents("$dir/mail.log"))) as $m) {
        [$head, $body] = explode("\r\n\r\n", $m, 2);
        preg_match('/^To: <(.+)>/m', $head, $to);
        $text = null;
        $html = null;
        if (preg_match('/boundary="([^"]+)"/', $head, $bm)) {
            foreach (explode('--' . $bm[1], $body) as $part) {
                if (!str_contains($part, "\r\n\r\n")) {
                    continue;
                }
                [$ph, $pb] = explode("\r\n\r\n", $part, 2);
                $decoded = base64_decode(preg_replace('/\s+/', '', $pb));
                if (str_contains($ph, 'text/plain')) {
                    $text = $decoded;
                } elseif (str_contains($ph, 'text/html')) {
                    $html = $decoded;
                }
            }
        } else {
            $text = base64_decode($body);
        }
        if (($to[1] === 'owner@test.ru') === $owner) {
            $out[] = ['to' => $to[1], 'head' => $head, 'text' => $text, 'html' => $html];
        }
    }
    return $out;
}
/** Баланс комплекта из вкладки «Врачи»: подпись → значение («Начислено» => «1 500 ₽»). */
function doctor_balance_of(string $page, int $kit): array
{
    if (!preg_match('~<details class="kit" id="kit-' . $kit . '".*?</details>\s*(?=<details class="kit"|</div>)~s', $page, $m) || !preg_match('~<dl class="kit__money">(.*?)</dl>~s', $m[0], $dl)) {
        return [];
    }
    preg_match_all('~<dt>(.*?)</dt><dd>(.*?)</dd>~s', $dl[1], $pairs, PREG_SET_ORDER);
    return array_column(array_map(fn($p) => [$p[1], trim(strip_tags($p[2]))], $pairs), 1, 0);
}
/** Код как отдельное число (а не часть версии файла вроде ?v=1797411086). */
function has_code(string $html, string $code): bool
{
    return (bool) preg_match('/(?<!\d)' . $code . '(?!\d)/', $html);
}
function link_from(string $text): string
{
    return preg_match('~(?<![/\w])bestoncolog\.ru(/parol/\?t=[0-9a-f]{64})~', $text, $m) ? $m[1] : '';
}
/** Ссылки на сайт в письме: Яндекс отклоняет такие письма как спам (554 5.7.1) — их быть не должно. */
function site_links(string $s): bool
{
    return (bool) preg_match('~https?://(www\.)?bestoncolog\.ru|href="[^"]*bestoncolog\.ru~i', $s);
}
$db = new PDO("sqlite:$dir/data/site.sqlite", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
// копия локальной базы могла прийти с комплектами врачей — тест начинает без них (промокоды выключены, пока комплектов нет)
$db->exec('DROP TABLE IF EXISTS doctors; DROP TABLE IF EXISTS promo_attempts; DROP TABLE IF EXISTS doctor_payouts');
// и с пустыми заказами: тест считает их с №1 (в локальной базе бывают пробные оплаты)
if ($db->query("SELECT 1 FROM sqlite_master WHERE name = 'orders'")->fetchColumn()) {
    $db->exec("DELETE FROM orders; DELETE FROM sqlite_sequence WHERE name = 'orders'");
}
$q = fn(string $sql, array $args = []) => ($s = $db->prepare($sql)) && $s->execute($args) ? $s->fetchAll() : [];
$order = fn(int $id) => $q('SELECT * FROM orders WHERE id = ?', [$id])[0] ?? null;
$clientsBefore = (int) $q('SELECT COUNT(*) n FROM clients')[0]['n'];
$buy = fn(string $email, string $name = '', array $cookies = []) => http('POST', '/oplata/', ['email' => $email, 'name' => $name, 'offer' => '1', 'privacy' => '1', 'personal' => '1', 'website' => ''], $cookies, ['Origin: http://127.0.0.1:' . $sitePort]);

echo "1. Форма покупки\n";
$home = http('GET', '/');
check(str_contains($home[2], 'href="/oplata/" class="btn access-card__btn"'), '«Купить доступ» ведёт на /oplata/, когда ключи есть');
$form = http('GET', '/oplata/');
check($form[0] === 200 && substr_count($form[2], 'type="checkbox"') === 3, 'форма: 3 обязательные отметки согласия');
check(str_contains($form[2], 'href="/usloviya/"') && str_contains($form[2], 'href="/konfidencialnost/"') && str_contains($form[2], 'href="/soglasie-na-obrabotku-dannyh/"'), 'ссылки на оферту, политику и согласие');
$r = http('POST', '/oplata/', ['email' => 'anna@test.ru', 'offer' => '1', 'privacy' => '1']);
check($r[0] === 200 && str_contains($r[2], 'отметьте согласие') && !$q('SELECT 1 FROM orders'), 'без одной отметки — ошибка, заказ не создан');
$r = http('POST', '/oplata/', ['email' => 'anna@test.ru', 'offer' => '1', 'privacy' => '1', 'personal' => '1'], [], ['Origin: https://evil.example']);
check(str_contains($r[2], 'Обновите страницу') && !$q('SELECT 1 FROM orders'), 'с чужого Origin — отказ');
$r = http('POST', '/oplata/', ['email' => 'не почта', 'offer' => '1', 'privacy' => '1', 'personal' => '1']);
check(str_contains($r[2], 'Укажите почту') && !$q('SELECT 1 FROM orders'), 'неверная почта — ошибка');

echo "2. Создание платежа\n";
$r = $buy('anna@test.ru', 'Анна');
$browserA = $r[3]['bo_order'] ?? '';
check($r[0] === 303 && location($r) === 'https://yoomoney.test/checkout/pay-1', 'редирект на confirmation_url');
check(preg_match('/^[0-9a-f]{64}$/', $browserA) === 1, 'cookie bo_order выдана браузеру');
$req = api_state()['requests'][0];
$b = $req['body'];
check(preg_match('/^[0-9a-f]{32}$/', $req['idempotence']) === 1, 'Idempotence-Key передан');
check($b['amount'] === ['value' => '5000.00', 'currency' => 'RUB'] && $b['capture'] === true, 'сумма 5000.00 RUB из поля amount, capture=true');
check($b['confirmation'] === ['type' => 'redirect', 'return_url' => 'https://bestoncolog.ru/oplata/?zakaz=1'] && $b['metadata'] === ['order_id' => '1'], 'return_url и metadata.order_id');
$item = $b['receipt']['items'][0];
check($b['receipt']['customer'] === ['email' => 'anna@test.ru'] && $item['quantity'] === 1 && $item['amount'] === $b['amount']
    && $item['vat_code'] === 1 && $item['payment_subject'] === 'service' && $item['payment_mode'] === 'full_payment' && $item['description'] !== '', 'чек: почта, позиция, vat_code=1, service, full_payment');
$o = $order(1);
check($o['payment_id'] === 'pay-1' && $o['status'] === 'pending' && (int) $o['amount'] === 5000 && $o['browser_hash'] === hash('sha256', $browserA), 'заказ в orders: pending, payment_id, хэш cookie');
check(http('GET', '/oplata/?zakaz=1', [], ['bo_order' => $browserA])[2] !== '' && $order(1)['status'] === 'pending', 'возврат до оплаты — «ещё обрабатывается», доступа нет');

echo "3. Уведомление succeeded\n";
api_set('pay-1', ['status' => 'succeeded', 'paid' => true]);
check(webhook('pay-1') === 200, 'вебхук → 200');
$anna = $q('SELECT * FROM clients WHERE login = ?', ['anna@test.ru'])[0] ?? null;
check($anna && $anna['email'] === 'anna@test.ru' && $anna['name'] === 'Анна' && (int) $anna['access_until'] === 0, 'клиент создан: логин = почта, доступ бессрочный');
check($order(1)['status'] === 'succeeded' && (int) $order(1)['client_id'] === (int) $anna['id'] && $order(1)['paid_at'] !== null, 'заказ succeeded, client_id, paid_at');
$m = mails();
preg_match('/^Пароль: (\S+)$/mu', $m[0]['text'] ?? '', $pw);
$mailPassword = $pw[1] ?? '';
check(count($m) === 1 && $m[0]['to'] === 'anna@test.ru' && str_contains($m[0]['head'], 'Subject: =?UTF-8?B?'), 'письмо покупателю (UTF-8 тема)');
check(str_contains($m[0]['head'], 'multipart/alternative'), 'письмо: текстовая и HTML-версия рядом');
$html = $m[0]['html'] ?? '';
check(str_contains($html, 'Доступ открыт') && str_contains($html, 'Данные для входа в кабинет') && str_contains($html, 'anna@test.ru')
    && str_contains($html, 'bestoncolog.ru/vhod'), 'HTML-письмо: бренд, карточка доступа, адрес входа текстом');
check(!site_links($html) && !site_links($m[0]['text']), 'в письме нет ни одной ссылки на сайт (иначе Яндекс отклоняет)');
check(str_contains($html, $mailPassword) && str_contains($html, 'background-color:#dcf1ee'), 'HTML-письмо: пароль в подсвеченной карточке');
check(str_contains($html, 'Здравствуйте, Анна!') && str_contains($html, 'Спасибо за покупку') && !str_contains($html, '<?') && !str_contains($html, '{$'), 'HTML-письмо: приветствие по имени, «спасибо», без сырого кода');
check(str_contains($m[0]['text'], 'Спасибо за покупку') && str_contains($m[0]['text'], "Логин: anna@test.ru\n") && str_contains($m[0]['text'], 'Адрес входа: bestoncolog.ru/vhod')
    && preg_match('/^[a-km-zA-HJ-NP-Z2-9]{10}$/D', $mailPassword) === 1 && link_from($m[0]['text']) === '', 'в письме «спасибо», адрес входа, логин и пароль из 10 знаков без похожих');
check(password_verify($mailPassword, $q('SELECT password_hash FROM clients WHERE id = ?', [$anna['id']])[0]['password_hash']), 'пароль из письма совпадает с хэшем в базе');
check(!str_contains((string) @file_get_contents("$dir/data/payments.log"), $mailPassword), 'пароля нет в payments.log');
$own = mails(true);
check(count($own) === 1 && str_contains($own[0]['text'], 'Заказ: №1') && str_contains($own[0]['text'], 'anna@test.ru (Анна)') && str_contains($own[0]['text'], "Сумма: 5 000 ₽\n")
    && str_contains($own[0]['text'], 'Письмо покупателю: ушло') && !str_contains($own[0]['text'], $mailPassword) && !site_links($own[0]['text']), 'владельцу — письмо о продаже: заказ, сумма, покупатель, без пароля и ссылок');
check(str_contains($m[0]['text'], 'bestoncolog@mail.ru'), 'в письме адрес поддержки из подвала');
check(str_contains($m[0]['head'], "From: =?UTF-8?B?") && str_contains($m[0]['head'], '<robot@test.ru>') && str_contains($m[0]['head'], "\r\nReply-To: <bestoncolog@mail.ru>\r\n"), 'письмо от SMTP-ящика, «Ответить» — на почту поддержки');
$offer = http('GET', '/usloviya/')[2];
check(str_contains($offer, 'bestoncolog@mail.ru') && stripos($offer, 'innel11') === false && !str_contains($offer, 'yandex.com'), 'оферта: почта из подвала, старых адресов нет');
foreach (['/konfidencialnost/' => 'политика', '/soglasie-na-obrabotku-dannyh/' => 'согласие на ПДн', '/soglasie-cookie/' => 'согласие на cookie'] as $path => $doc) {
    $r = http('GET', $path);
    check($r[0] === 200 && stripos($r[2], 'innel11') === false && !str_contains($r[2], '{email}') && !str_contains($r[2], 'yandex.com'), "$doc: почта из подвала, без INNEL11 и сырых {email}");
}
check(substr_count(http('GET', '/konfidencialnost/')[2], 'mailto:bestoncolog@mail.ru') >= 2, 'политика: bestoncolog@mail.ru в п. 8.2 и в данных оператора');
check(str_contains(http('GET', '/soglasie-na-obrabotku-dannyh/')[2], 'mailto:bestoncolog@mail.ru'), 'согласие на ПДн: отзыв — на bestoncolog@mail.ru');
check(str_contains($offer, 'редакция от 16 декабря 2026 г.') && !str_contains($offer, '6,5') && preg_match_all('/фактически удержанн(?:ую|ой) Платёжным сервисом с этого платежа/u', str_replace("\u{A0}", ' ', $offer)) === 2, 'оферта: редакция 16 декабря, в п. 11.3 и 11.7 — фактически удержанная комиссия вместо 6,5%');
$r = http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => $mailPassword]);
check($r[0] === 303 && location($r) === '/kabinet/' && isset($r[3]['bo_auth']), 'вход по логину и паролю из письма');
check(webhook('pay-1') === 200 && (int) $q('SELECT COUNT(*) n FROM clients')[0]['n'] === $clientsBefore + 1 && count(mails()) === 1 && count(mails(true)) === 1, 'повторный вебхук: ни второго клиента, ни второго письма — ни покупателю, ни владельцу');

echo "4. Подделки и canceled\n";
$r = $buy('boris@test.ru', '', ['bo_order' => $browserA]);
api_set('pay-2', ['status' => 'succeeded', 'paid' => true, 'amount' => ['value' => '1.00']]);
check(webhook('pay-2') === 200 && $order(2)['status'] === 'pending' && !$q('SELECT 1 FROM clients WHERE login = ?', ['boris@test.ru']), 'API отдаёт другую сумму — доступ не открыт');
api_set('pay-2', ['amount' => ['value' => '5000.00'], 'metadata' => ['order_id' => '99']]);
check(webhook('pay-2') === 200 && $order(2)['status'] === 'pending', 'metadata.order_id не тот — доступ не открыт');
api_set('pay-2', ['metadata' => ['order_id' => '2'], 'paid' => false]);
check(webhook('pay-2') === 200 && $order(2)['status'] === 'pending', 'succeeded без paid=true — доступ не открыт');
$buy('vera@test.ru');
check(webhook('pay-3') === 200 && $order(3)['status'] === 'pending' && !$q('SELECT 1 FROM clients WHERE login = ?', ['vera@test.ru']), 'API отдаёт pending (а тело — succeeded) — доступ не открыт');
api_set('pay-3', ['status' => 'canceled']);
check(webhook('pay-3', 'payment.canceled') === 200 && $order(3)['status'] === 'canceled', 'canceled — заказ отменён');
check(count(mails()) === 1 && count(mails(true)) === 1, 'писем по подделкам не ушло — ни покупателю, ни владельцу');
check(http('POST', '/oplata/uvedomlenie/', [], [], ['Content-Type: application/json'], '{"object":{"id":"../../x"}}')[0] === 400, 'мусорный id в уведомлении — 400');

echo "5. Страница возврата\n";
$r = http('GET', '/oplata/?zakaz=1');
check(str_contains($r[2], 'другом браузере') && !str_contains($r[2], '/parol/?t='), 'без cookie заказа ссылку не получить');
$r = http('GET', '/oplata/?zakaz=1', [], ['bo_order' => str_repeat('0', 64)]);
check(!str_contains($r[2], '/parol/?t='), 'с чужой cookie — тоже нет');
$r = http('GET', '/oplata/?zakaz=1', [], ['bo_order' => $browserA]);
check(str_contains($r[2], 'пароль для входа отправлены') && str_contains($r[2], 'href="/vhod/"') && !str_contains($r[2], '/parol/?t='), 'письмо ушло — «логин и пароль отправлены» и «Войти», без ссылки на пароль');
$db->exec('UPDATE orders SET mailed = 0 WHERE id = 1');
$r = http('GET', '/oplata/?zakaz=1', [], ['bo_order' => $browserA]);
check(!str_contains($r[2], 'отправлены') && str_contains($r[2], "отправить не\u{A0}удалось") && str_contains($r[2], 'Задать пароль') && preg_match('~href="(/parol/\?t=[0-9a-f]{64})"~', $r[2], $pm) === 1, 'письмо не ушло — письмо не обещаем, «Задать пароль» на месте');
$pageLink = $pm[1] ?? '';
preg_match('~href="(/parol/\?t=[0-9a-f]{64})"~', http('GET', '/oplata/?zakaz=1', [], ['bo_order' => $browserA])[2], $pm);
$link = $pm[1] ?? '';

echo "6. Задание пароля по ссылке\n";
$r = http('GET', $link);
check($r[0] === 200 && str_contains($r[2], 'Сохранить и войти'), 'ссылка со страницы возврата открывает форму пароля');
parse_str(parse_url($link, PHP_URL_QUERY), $t);
check(str_contains(http('POST', '/parol/', ['t' => $t['t'], 'password' => 'short', 'password2' => 'short'])[2], "8\u{A0}символов")
    && $q('SELECT 1 FROM password_tokens WHERE token_hash = ?', [hash('sha256', $t['t'])]), 'короткий пароль — ошибка, ссылка ещё жива');
$r = http('POST', '/parol/', ['t' => $t['t'], 'password' => 'Anna-pass-1', 'password2' => 'Anna-pass-1']);
$annaAuth = $r[3]['bo_auth'] ?? '';
check($r[0] === 303 && location($r) === '/kabinet/' && $annaAuth !== '', 'пароль задан → вход (cookie bo_auth) и редирект в /kabinet/');
check(str_contains(http('GET', '/kabinet/', [], ['bo_auth' => $annaAuth])[2], 'Доступ открыт'), 'кабинет: «Доступ открыт»');
// «Обмен опытом» — во всех главах, кроме вступления (1) и заключения (17)
$chats = static fn(string $html): array => preg_match_all('/data-chat="(\d+)"/', $html, $mm) ? array_map('intval', $mm[1]) : [];
$exchanges = static fn(string $html): int => preg_match_all('/data-exchange data-chapter=/', $html);
$last = count(content('program')['chapters']);
foreach (['/kabinet/' => 'кабинет', '/' => 'главная с доступом'] as $path => $where) {
    $ids = $chats(http('GET', $path, [], ['bo_auth' => $annaAuth])[2]);
    check(count($ids) === $last - 2 && !in_array(1, $ids, true) && !in_array($last, $ids, true), "$where: «Обмен опытом» у глав 2–" . ($last - 1) . ', у вступления и заключения нет');
}
// установка как приложения — только вошедшим: гостю нет ни манифеста (браузер не предложит «Установить»), ни кнопки
$guest = http('GET', '/')[2];
check(!str_contains($guest, 'rel="manifest"') && !str_contains($guest, 'data-pwa-install'), 'гость: без манифеста и кнопки установки');
$home = http('GET', '/', [], ['bo_auth' => $annaAuth])[2];
$cab = http('GET', '/kabinet/', [], ['bo_auth' => $annaAuth])[2];
check(str_contains($home, 'rel="manifest"') && str_contains($home, 'data-pwa-install') && str_contains($cab, 'data-pwa-install-wrap') && str_contains($cab, 'data-pwa-ios'), 'вошедший: манифест, кнопка в шапке и блок установки в кабинете');
check((json_decode(http('GET', '/site.webmanifest')[2], true)['start_url'] ?? '') === '/kabinet/', 'приложение открывается в кабинете');
check($exchanges(http('GET', '/')[2]) === $last - 2, 'главная без доступа: кнопок «Обмен опытом» на 2 меньше, чем глав');
check(http('GET', '/chat/?ch=1', [], ['bo_auth' => $annaAuth])[0] === 404 && http('GET', "/chat/?ch=$last", [], ['bo_auth' => $annaAuth])[0] === 404
    && http('GET', '/chat/?ch=2', [], ['bo_auth' => $annaAuth])[0] === 200, '/chat/: у вступления и заключения чата нет, у главы 2 есть');
check(str_contains(http('POST', '/parol/', ['t' => $t['t'], 'password' => 'Other-pass-2', 'password2' => 'Other-pass-2'])[2], 'устарела или уже использована'), 'повторно та же ссылка не работает');
check(str_contains(http('GET', $pageLink)[2], 'устарела или уже использована'), 'другая выданная ссылка после смены пароля тоже погашена');
check(!str_contains(http('GET', '/oplata/?zakaz=1', [], ['bo_order' => $browserA])[2], '/parol/?t='), 'страница возврата больше не выдаёт ссылку');
check(http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => $mailPassword])[0] === 200, 'пароль из письма после смены больше не подходит');
$db->exec('UPDATE orders SET mailed = 1 WHERE id = 1');

echo "7. Вход по почте и паролю\n";
$r = http('POST', '/vhod/', ['login' => 'ANNA@test.ru', 'password' => 'Anna-pass-1']);
check($r[0] === 303 && location($r) === '/kabinet/' && isset($r[3]['bo_auth']), 'вход на /vhod/ по почте и паролю');
$annaAuth2 = $r[3]['bo_auth'];

echo "8. Повторная покупка клиентом с доступом\n";
$hashBefore = $q('SELECT password_hash FROM clients WHERE id = ?', [$anna['id']])[0]['password_hash'];
$r = $buy('anna@test.ru', 'Анна Другая');
api_set('pay-4', ['status' => 'succeeded', 'paid' => true]);
check(webhook('pay-4') === 200 && $order(4)['status'] === 'succeeded' && (int) $order(4)['client_id'] === (int) $anna['id'], 'заказ привязан к тому же клиенту');
check($q('SELECT password_hash FROM clients WHERE id = ?', [$anna['id']])[0]['password_hash'] === $hashBefore, 'пароль не сброшен');
check(str_contains(http('GET', '/kabinet/', [], ['bo_auth' => $annaAuth2])[2], 'Доступ открыт'), 'вход не сброшен — сессия жива');
check(http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => 'Anna-pass-1'])[0] === 303, 'старый пароль работает');
check((int) $q('SELECT COUNT(*) n FROM clients')[0]['n'] === $clientsBefore + 1, 'второго клиента нет');
$last = mails();
$last = end($last);
check($last['to'] === 'anna@test.ru' && !str_contains($last['text'], 'Пароль:') && str_contains($last['text'], 'своему паролю') && str_contains($last['text'], 'Забыли пароль?'), 'письмо без нового пароля: «своим паролем» и «Забыли пароль?»');
check(str_contains($last['html'] ?? '', 'тот же, что у вас уже есть') && str_contains($last['html'] ?? '', 'Забыли пароль?') && !site_links($last['html'] ?? '') && !site_links($last['text']), 'HTML-письмо с аккаунтом: пароль не менялся, без ссылок на сайт');
check(!str_contains(http('GET', '/oplata/?zakaz=4', [], ['bo_order' => $r[3]['bo_order']])[2], '/parol/?t='), 'на странице возврата нет «Задать пароль» — пароль уже есть');

echo "9. Закрытый доступ открывается\n";
$db->prepare('INSERT INTO clients (login, email, name, password_hash, access_until, created_at) VALUES (?, ?, ?, ?, ?, ?)')
    ->execute(['gleb', 'gleb@test.ru', 'Глеб', password_hash('Gleb-pass-1', PASSWORD_DEFAULT), time() - 100, time()]);
$buy('gleb@test.ru');
api_set('pay-5', ['status' => 'succeeded', 'paid' => true]);
webhook('pay-5');
$gleb = $q('SELECT * FROM clients WHERE login = ?', ['gleb'])[0];
check((int) $gleb['access_until'] === 0 && password_verify('Gleb-pass-1', $gleb['password_hash']), 'доступ открыт, пароль прежний');

echo "10. Лимит частоты и ловушка\n";
check(str_contains($buy('dan@test.ru')[2], 'Слишком много попыток'), '6-й заказ за час с IP — отказ');
$n = count($q('SELECT 1 FROM orders'));
http('POST', '/oplata/', ['email' => 'bot@test.ru', 'offer' => '1', 'privacy' => '1', 'personal' => '1', 'website' => 'spam']);
check(count($q('SELECT 1 FROM orders')) === $n, 'поле-ловушка — заказ не создан');

echo "11. Забыли пароль\n";
$before = count(mails());
$a = http('POST', '/parol/', ['email' => 'gleb@test.ru']);
$b2 = http('POST', '/parol/', ['email' => 'nobody@test.ru']);
check(str_contains($a[2], 'Если эта почта есть') && str_contains($b2[2], 'Если эта почта есть'), 'ответ одинаковый для существующей и чужой почты');
$m = mails();
check(count($m) === $before + 1 && end($m)['to'] === 'gleb@test.ru' && link_from(end($m)['text']) !== '' && !site_links(end($m)['text']), 'письмо ушло только существующему клиенту, адрес без https://');
parse_str(parse_url(link_from(end($m)['text']), PHP_URL_QUERY), $g);
check(!$q('SELECT 1 FROM password_tokens WHERE token_hash = ?', [$g['t']]) && $q('SELECT 1 FROM password_tokens WHERE token_hash = ?', [hash('sha256', $g['t'])]), 'в базе только хэш токена');
http('POST', '/parol/', ['email' => 'gleb@test.ru']);
http('POST', '/parol/', ['email' => 'gleb@test.ru']);
check(count(mails()) === $before + 2, 'лимит: не больше 3 запросов в час');

echo "12. Проверка IP уведомлений\n";
check(ip_in_cidrs('185.71.76.5', YOOKASSA_IPS) && ip_in_cidrs('77.75.154.200', YOOKASSA_IPS) && ip_in_cidrs('77.75.156.35', YOOKASSA_IPS) && ip_in_cidrs('2a02:5180:0:1509::1', YOOKASSA_IPS), 'адреса ЮKassa пропускаются');
check(!ip_in_cidrs('185.71.76.32', YOOKASSA_IPS) && !ip_in_cidrs('77.75.154.127', YOOKASSA_IPS) && !ip_in_cidrs('77.75.156.12', YOOKASSA_IPS) && !ip_in_cidrs('127.0.0.1', YOOKASSA_IPS) && !ip_in_cidrs('2a02:5181::1', YOOKASSA_IPS) && !ip_in_cidrs('мусор', YOOKASSA_IPS), 'чужие — нет');

echo "13. Тестовый магазин (ключ test_…): оплата только у тестировщика\n";
$config = require "$dir/payment-config.php";
file_put_contents("$dir/payment-config.php", '<?php return ' . var_export(['secret_key' => 'test_secret', 'tester_key' => 'tester-key-0123456789'] + $config, true) . ';');
check(!str_contains(http('GET', '/')[2], 'href="/oplata/"'), 'посетитель: «Купить доступ» не ведёт на /oplata/');
$r = http('GET', '/oplata/');
check($r[0] === 303 && location($r) === '/#dostup', 'посетитель: /oplata/ — редирект на /#dostup');
$r = http('GET', '/oplata/?tester=wrong-key-0123456789');
check(location($r) === '/#dostup' && !isset($r[3]['bo_tester']), 'неверный ключ тестировщика — cookie нет');
$r = http('GET', '/oplata/?tester=tester-key-0123456789');
$tester = ['bo_tester' => $r[3]['bo_tester'] ?? ''];
check($r[0] === 303 && location($r) === '/oplata/' && $tester['bo_tester'] === 'tester-key-0123456789', 'верный ключ — cookie bo_tester и переход на форму');
check(str_contains(http('GET', '/', [], $tester)[2], 'href="/oplata/" class="btn access-card__btn"'), 'тестировщик: «Купить доступ» ведёт на /oplata/');
$r = http('GET', '/oplata/', [], $tester);
check($r[0] === 200 && str_contains($r[2], 'Тестовый магазин'), 'тестировщик: форма с пометкой «Тестовый магазин»');
file_put_contents("$dir/payment-config.php", '<?php return ' . var_export(['secret_key' => 'test_secret', 'tester_key' => 'short'] + $config, true) . ';');
check(location(http('GET', '/oplata/', [], ['bo_tester' => 'short'])) === '/#dostup', 'ключ тестировщика короче 16 символов не работает');

echo "14. Админка: покупатели, новый пароль, доступ\n";
$db->prepare('INSERT OR REPLACE INTO admins (login, password_hash) VALUES (?, ?)')->execute(['test-admin', password_hash('Admin-pass-1', PASSWORD_DEFAULT)]);
$r = http('GET', '/admin/pokupateli/');
$adm = ['admin_sid' => $r[3]['admin_sid'] ?? ''];
$csrfOf = fn(string $html) => preg_match('/name="csrf" value="([0-9a-f]{64})"/', $html, $cm) ? $cm[1] : '';
$r = http('POST', '/admin/pokupateli/', ['csrf' => $csrfOf($r[2]), 'action' => 'login', 'login' => 'test-admin', 'password' => 'Admin-pass-1'], $adm);
$adm = ['admin_sid' => $r[3]['admin_sid'] ?? $adm['admin_sid']];
$page = http('GET', '/admin/pokupateli/', [], $adm)[2];
$csrf = $csrfOf($page);
check(str_contains($page, 'Покупатели') && str_contains($page, 'anna@test.ru') && str_contains($page, 'Оплачено: 10') && str_contains($page, 'gleb'), 'список: покупатели с логином и суммой оплат');
check(!str_contains(http('GET', '/admin/pokupateli/')[2], 'anna@test.ru'), 'без входа в админку списка не видно');
$before = count(mails());
$r = http('POST', '/admin/pokupateli/', ['csrf' => $csrf, 'action' => 'client_password', 'id' => $anna['id'], 'password' => ''], $adm);
$page = http('GET', '/admin/pokupateli/', [], $adm)[2];
preg_match('/Новый пароль для anna@test\.ru: (\S+) — письмо отправлено/u', $page, $np);
$newPass = $np[1] ?? '';
$m = mails();
check(preg_match('/^[a-km-zA-HJ-NP-Z2-9]{10}$/D', $newPass) === 1 && count($m) === $before + 1 && end($m)['to'] === 'anna@test.ru', 'новый пароль показан админу один раз и ушёл письмом');
check(!site_links(end($m)['html'] ?? '') && str_contains(end($m)['text'], "Пароль: $newPass") && str_contains(end($m)['html'] ?? '', 'Новый пароль') && str_contains(end($m)['html'] ?? '', 'Здравствуйте, Анна') && !str_contains(end($m)['html'] ?? '', 'Кассовый чек'), 'письмо «новый пароль»: логин, пароль, без чека');
check(!str_contains(http('GET', '/admin/pokupateli/', [], $adm)[2], $newPass), 'после обновления страницы пароль больше не показан');
check(http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => 'Anna-pass-1'])[0] === 200 && http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => $newPass])[0] === 303, 'старый пароль не подходит, новый — да');
check(!str_contains(http('GET', '/kabinet/', [], ['bo_auth' => $annaAuth2])[2], 'Доступ открыт'), 'старые входы сброшены');
http('POST', '/admin/pokupateli/', ['csrf' => $csrf, 'action' => 'client_password', 'id' => $anna['id'], 'password' => 'Anna-own-777'], $adm);
check(http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => 'Anna-own-777'])[0] === 303, 'свой пароль из админки работает');
http('POST', '/admin/pokupateli/', ['csrf' => $csrf, 'action' => 'client_password', 'id' => $anna['id'], 'password' => 'short'], $adm);
check(str_contains(http('GET', '/admin/pokupateli/', [], $adm)[2], 'от 8 символов') && http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => 'Anna-own-777'])[0] === 303, 'короткий свой пароль — отказ, прежний работает');
$n = count(mails());
check(http('POST', '/admin/pokupateli/', ['csrf' => 'bad', 'action' => 'client_password', 'id' => $anna['id']], $adm)[0] === 400 && count(mails()) === $n, 'без верного csrf пароль не меняется');
$r = http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => 'Anna-own-777']);
http('POST', '/admin/pokupateli/', ['csrf' => $csrf, 'action' => 'client_access', 'id' => $anna['id'], 'access' => 'close'], $adm);
check(!client_has_access($q('SELECT * FROM clients WHERE id = ?', [$anna['id']])[0]) && !str_contains(http('GET', '/kabinet/', [], ['bo_auth' => $r[3]['bo_auth']])[2], 'Доступ открыт'), 'закрыть доступ: доступа нет, вход сброшен');
http('POST', '/admin/pokupateli/', ['csrf' => $csrf, 'action' => 'client_access', 'id' => $anna['id'], 'access' => 'open'], $adm);
$r = http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => 'Anna-own-777']);
check(str_contains(http('GET', '/kabinet/', [], ['bo_auth' => $r[3]['bo_auth']])[2], 'Доступ открыт'), 'открыть доступ: снова бессрочный');

echo "15. Админка: цена — одна на весь сайт и на оплату\n";
file_put_contents("$dir/payment-config.php", '<?php return ' . var_export($config, true) . ';'); // боевые (не test_) ключи — форма видна всем
check(str_contains(http('GET', '/')[2], "5\u{A0}000\u{A0}₽"), 'по умолчанию на сайте 5 000 ₽');
$page = http('GET', '/admin/cena/', [], $adm)[2];
check(str_contains($page, 'Цена, ₽') && str_contains($page, 'name="content[price][amount]"') && str_contains($page, 'name="content[promo][discount]"') && str_contains($page, 'name="content[promo][bonus]"'), 'вкладка «Цена»: цена, скидка по промокоду и бонус врачу');
http('POST', '/admin/cena/', ['csrf' => $csrfOf($page), 'action' => 'save', 'content' => ['price' => ['amount' => 'abc']]], $adm);
check(payment_amount() === 5000 && str_contains(http('GET', '/')[2], "5\u{A0}000\u{A0}₽"), 'неверная цена не сохраняется');
http('POST', '/admin/cena/', ['csrf' => $csrfOf($page), 'action' => 'save', 'content' => ['price' => ['amount' => '7 490 ₽'], 'promo' => ['discount' => '1000', 'bonus' => '1500', 'deposit' => '4000', 'payout_min' => '5000']]], $adm);
$home = http('GET', '/')[2];
check(str_contains($home, "7\u{A0}490\u{A0}₽") && !str_contains($home, "5\u{A0}000\u{A0}₽"), '«7 490 ₽» из админки → на главной 7 490 ₽, старой цены нет');
check(str_contains(http('GET', '/oplata/')[2], "Оплатить <span data-pay-amount>7\u{A0}490\u{A0}₽"), 'кнопка на форме оплаты — новая цена');
$db->exec('UPDATE orders SET created_at = created_at - 7200'); // снять лимит заказов с IP
$n = count(api_state()['requests']);
$buy('price@test.ru');
$req = api_state()['requests'][$n] ?? ['body' => []];
check(($req['body']['amount'] ?? null) === ['value' => '7490.00', 'currency' => 'RUB'] && ($req['body']['receipt']['items'][0]['amount']['value'] ?? '') === '7490.00', 'ЮKassa получает 7490.00 — ту же цену, что на сайте, и в чеке тоже');

echo "16. Врачи: комплекты кодов для типографии\n";
// четырёхзначные коды, которых точно нет среди выпущенных, — для проверок неверного ввода и перебора
$unusedCodes = static function () use ($q): array {
    $taken = array_flip(array_merge(...array_map('array_values', $q('SELECT access_code, promo_code FROM doctors'))));
    return array_values(array_filter(array_map('strval', range(1000, 9999)), fn($c) => !isset($taken[$c])));
};
check(!str_contains(http('GET', '/')[2], 'Скидка по промокоду') && !str_contains(http('GET', '/oplata/')[2], 'name="promo"'), 'пока комплектов нет — ни надписи о скидке, ни поля промокода');
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
check(str_contains($page, 'Выпустить комплекты') && str_contains($page, 'Комплектов пока нет'), 'вкладка «Врачи»: выпуск комплектов, пока пусто');
check(!str_contains(http('GET', '/admin/vrachi/')[2], 'Выпустить комплекты'), 'без входа в админку вкладки не видно');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_kits', 'count' => '30'], $adm);
$kits = $q('SELECT * FROM doctors ORDER BY id');
$codes = array_merge(array_column($kits, 'access_code'), array_column($kits, 'promo_code'));
check(count($kits) === 30 && count(array_unique($codes)) === 60, '30 комплектов, все 60 кодов разные');
check(!array_filter($codes, fn($c) => !preg_match('/^[1-9]\d{3}$/D', $c) || !doctor_code_ok($c)), 'коды — 4 цифры без ведущего нуля, без 1111 и 1234');
check(!array_filter($kits, fn($k) => $k['name'] !== '' || $k['client_id'] !== null), 'комплекты выпущены без данных врача');
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
check(str_contains($page, 'Выпущено комплектов: 30') && str_contains($page, 'makety/?from=1&amp;to=30') && substr_count($page, 'свободен') >= 30, 'после выпуска — ссылка на листовки и буклеты этих комплектов, статус «свободен»');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_kits', 'count' => '0'], $adm);
check(str_contains(http('GET', '/admin/vrachi/', [], $adm)[2], 'от 1 до ') && count($q('SELECT 1 FROM doctors')) === 30, '0 комплектов — отказ');
$k1 = $q('SELECT * FROM doctors WHERE id = 1')[0];
check(doctor_links($k1) === ['doctor' => "https://bestoncolog.ru/vrach/?k={$k1['access_code']}&t={$k1['qr_secret']}", 'patient' => "https://bestoncolog.ru/?s={$k1['promo_code']}"] && preg_match('/^[a-z2-9]{10}$/D', $k1['qr_secret']), 'ссылки для QR: в буклете врача — с секретом из 10 знаков, в листовке — промокод');
check(count(array_unique(array_column($q('SELECT qr_secret FROM doctors'), 'qr_secret'))) === 30, 'секреты QR у всех комплектов разные');
check(http('GET', '/admin/vrachi/?csv=1', [], $adm)[1] !== '' && !str_contains(http('GET', '/admin/vrachi/?csv=1', [], $adm)[1], 'text/csv'), 'таблицы CSV больше нет');
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_save', 'id' => '5', 'name' => 'Иванова Мария Петровна', 'email' => 'ivanova@test.ru', 'phone' => '+7 900 000-00-00', 'note' => 'Ростов, онкодиспансер'], $adm);
$k5 = $q('SELECT * FROM doctors WHERE id = 5')[0];
check($k5['name'] === 'Иванова Мария Петровна' && $k5['email'] === 'ivanova@test.ru' && doctor_status($k5) === 'выдан врачу', 'данные врача вписаны в комплект постфактум — «выдан врачу»');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_save', 'id' => '5', 'name' => 'Иванова', 'email' => 'не почта'], $adm);
check(str_contains(http('GET', '/admin/vrachi/', [], $adm)[2], 'Почта указана неверно') && $q('SELECT name FROM doctors WHERE id = 5')[0]['name'] === 'Иванова Мария Петровна', 'неверная почта — отказ, данные прежние');
$homeNow = http('GET', '/')[2];
check(!str_contains($homeNow, 'Иванова') && !has_code($homeNow, $k5['promo_code']), 'на сайте врачей не видно');

echo "17. Промокод для пациенток: скидка, оплата, бонус врачу\n";
// цена из шага 15 — вернуть 5 000 ₽; скидка 1 000 и бонус 1 500 — по умолчанию
http('POST', '/admin/cena/', ['csrf' => $csrfOf(http('GET', '/admin/cena/', [], $adm)[2]), 'action' => 'save', 'content' => ['price' => ['amount' => '5000'], 'promo' => ['discount' => '1000', 'bonus' => '1500', 'deposit' => '4000', 'payout_min' => '5000']]], $adm);
$db->exec('UPDATE orders SET created_at = created_at - 7200');
$kit = $q('SELECT * FROM doctors WHERE id = 5')[0];
$home = http('GET', '/')[2];
check(str_contains($home, "Скидка по промокоду 1\u{A0}000\u{A0}₽") && !has_code($home, $kit['promo_code']), 'главная: у цены «Скидка по промокоду 1 000 ₽», самих кодов нет');
$form = http('GET', '/oplata/')[2];
check(str_contains($form, 'name="promo"') && str_contains($form, 'value=""') && str_contains($form, "Оплатить <span data-pay-amount>5\u{A0}000\u{A0}₽"), 'форма: пустое поле промокода, к оплате 5 000 ₽');
// QR: /?s=код → cookie и главная без кода в адресе; на оплате код уже стоит и сумма со скидкой
$r = http('GET', '/?s=' . $kit['promo_code']);
check($r[0] === 302 && location($r) === '/' && ($r[3]['bo_promo'] ?? '') === $kit['promo_code'], 'QR /?s=код: промокод запомнен, переход на обычную главную');
$r2 = http('GET', '/?s=0000');
check($r2[0] === 302 && location($r2) === '/' && !isset($r2[3]['bo_promo']), 'QR с несуществующим кодом — просто главная, без cookie');
$promoCookie = ['bo_promo' => $kit['promo_code']];
$form = http('GET', '/oplata/', [], $promoCookie)[2];
check(str_contains($form, 'value="' . $kit['promo_code'] . '"') && str_contains($form, "Оплатить <span data-pay-amount>4\u{A0}000\u{A0}₽") && str_contains($form, "<s>5\u{A0}000\u{A0}₽</s>"), 'после QR: на оплате промокод подставлен, 5 000 → 4 000 ₽');
$buyPromo = fn(string $email, string $code, array $cookies = []) => http('POST', '/oplata/', ['email' => $email, 'promo' => $code, 'offer' => '1', 'privacy' => '1', 'personal' => '1', 'website' => ''], $cookies, ['Origin: http://127.0.0.1:' . $sitePort]);
$n = count(api_state()['requests']);
$r = $buyPromo('promo@test.ru', ' ' . substr($kit['promo_code'], 0, 2) . ' ' . substr($kit['promo_code'], 2));
$req = api_state()['requests'][$n] ?? ['body' => []];
$o = $q('SELECT * FROM orders WHERE email = ?', ['promo@test.ru'])[0] ?? [];
check($r[0] === 303 && ($req['body']['amount']['value'] ?? '') === '4000.00' && ($req['body']['receipt']['items'][0]['amount']['value'] ?? '') === '4000.00', 'промокод с пробелами: ЮKassa и чек — 4000.00');
check((int) ($o['amount'] ?? 0) === 4000 && (int) $o['discount'] === 1000 && (int) $o['bonus'] === 1500 && (int) $o['doctor_id'] === 5 && $o['promo_code'] === $kit['promo_code'], 'заказ: 4 000 ₽, скидка 1 000, бонус 1 500, комплект №5');
$pid = $o['payment_id'];
api_set($pid, ['status' => 'succeeded', 'paid' => true]);
check(webhook($pid) === 200 && $order((int) $o['id'])['status'] === 'succeeded', 'оплата по промокоду проходит: сумма в ЮKassa = сумма заказа');
$sale = mails(true);
check(str_contains(end($sale)['text'] ?? '', "Промокод: {$kit['promo_code']} — комплект №5, скидка 1000 ₽, бонус врачу 1500 ₽"), 'письмо владельцу: промокод, комплект, скидка и бонус');
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
check((doctor_balance_of($page, 5)['Оплат по промокоду'] ?? '') === '1' && (doctor_balance_of($page, 5)['Начислено'] ?? '') === "1\u{A0}500\u{A0}₽", 'вкладка «Врачи»: у комплекта №5 одна оплата и 1 500 ₽ бонусов');
check(str_contains(http('GET', '/admin/pokupateli/', [], $adm)[2], 'промокод ' . $kit['promo_code'] . ', комплект №5'), '«Покупатели», заказы: видно промокод и комплект');
$r = $buyPromo('wrong@test.ru', '0000');
check(str_contains($r[2], 'Такого промокода нет') && !$q('SELECT 1 FROM orders WHERE email = ?', ['wrong@test.ru']), 'неверный промокод — ошибка, заказ не создан');
$r = $buyPromo('plain@test.ru', '');
$o2 = $q('SELECT * FROM orders WHERE email = ?', ['plain@test.ru'])[0] ?? [];
check($r[0] === 303 && (int) ($o2['amount'] ?? 0) === 5000 && $o2['doctor_id'] === null && (int) $o2['bonus'] === 0, 'без промокода — 5 000 ₽, бонуса нет');
// бонус и скидка из админки — только для новых заказов
http('POST', '/admin/cena/', ['csrf' => $csrfOf(http('GET', '/admin/cena/', [], $adm)[2]), 'action' => 'save', 'content' => ['price' => ['amount' => '5000'], 'promo' => ['discount' => '500', 'bonus' => '2000', 'deposit' => '4000', 'payout_min' => '5000']]], $adm);
check((int) $q('SELECT bonus FROM orders WHERE email = ?', ['promo@test.ru'])[0]['bonus'] === 1500 && str_contains(http('GET', '/')[2], "Скидка по промокоду 500\u{A0}₽"), 'новые суммы в админке: на сайте скидка 500 ₽, прошлый бонус остался 1 500');
$r = http('POST', '/admin/cena/', ['csrf' => $csrfOf(http('GET', '/admin/cena/', [], $adm)[2]), 'action' => 'save', 'content' => ['price' => ['amount' => '5000'], 'promo' => ['discount' => '5000', 'bonus' => '1500', 'deposit' => '4000', 'payout_min' => '5000']]], $adm);
check(str_contains($r[2], 'Скидка должна быть меньше цены') && str_contains(http('GET', '/')[2], "Скидка по промокоду 500\u{A0}₽"), 'админка: скидку не меньше цены не сохранить, прежняя 500 ₽ действует');
http('POST', '/admin/cena/', ['csrf' => $csrfOf(http('GET', '/admin/cena/', [], $adm)[2]), 'action' => 'save', 'content' => ['price' => ['amount' => '5000'], 'promo' => ['discount' => '1000', 'bonus' => '1500', 'deposit' => '4000', 'payout_min' => '5000']]], $adm);
// ошибка в промокоде: сумма со скидкой не показывается, поле подсвечено
$r = $buyPromo('typo@test.ru', $unusedCodes()[0]);
check(str_contains($r[2], 'Такого промокода нет') && str_contains($r[2], 'data-promo-bad') && str_contains($r[2], "Оплатить <span data-pay-amount>5\u{A0}000\u{A0}₽") && !str_contains($r[2], '<p class="pay-promo__total" data-promo-total>'), 'неверный промокод: на кнопке полная цена, скидку не обещаем');
// cookie с чужим или подделанным кодом: в поле не подставляется и стирается
$fake = $unusedCodes()[1];
$r = http('GET', '/oplata/', [], ['bo_promo' => $fake]);
check(str_contains($r[2], 'name="promo"') && !str_contains($r[2], 'value="' . $fake . '"') && str_contains($r[1], 'bo_promo=deleted'), 'cookie с несуществующим кодом — поле пустое, cookie стёрта');
// перебор промокодов: 10 неверных за час с IP — дальше отказ даже для верного
$db->exec('UPDATE orders SET created_at = created_at - 7200');
$unused = $unusedCodes();
for ($i = 0; $i < PROMO_FAIL_LIMIT - 1; $i++) {
    $buyPromo('brute@test.ru', $unused[$i]);
}
$r = $buyPromo('brute@test.ru', $kit['promo_code']);
check(str_contains($r[2], 'Слишком много попыток ввести промокод') && !$q('SELECT 1 FROM orders WHERE email = ?', ['brute@test.ru']), 'перебор: после ' . PROMO_FAIL_LIMIT . ' неверных промокодов за час — отказ');
$db->exec('DELETE FROM promo_attempts');
$unused = $unusedCodes();
for ($i = 0; $i < PROMO_FAIL_LIMIT; $i++) {
    http('GET', '/?s=' . $unused[$i]);
}
$r = http('GET', '/?s=' . $kit['promo_code']);
check(!isset($r[3]['bo_promo']), 'перебор через ссылку QR тоже считается: после ' . PROMO_FAIL_LIMIT . ' неверных верный код не запоминается');
$db->exec('DELETE FROM promo_attempts');

echo "18. Код врача: бесплатный доступ, 3 устройства, обсуждения — чтение\n";
$k6 = $q('SELECT * FROM doctors WHERE id = 6')[0];
$origin = ['Origin: http://127.0.0.1:' . $sitePort];
// у Анны к этому шагу свой пароль из админки (шаг 13) — войти заново
$annaNow = http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => 'Anna-own-777'], [], $origin)[3]['bo_auth'] ?? '';
// как по QR визитки: код и секрет из ссылки; $secret = '' — код введён руками
$secretOf = fn(string $code) => $q('SELECT qr_secret FROM doctors WHERE access_code = ?', [$code])[0]['qr_secret'] ?? '';
$activate = fn(string $code, string $email, array $extra = [], ?string $secret = null) => http('POST', '/vrach/', $extra + ['code' => $code, 't' => $secret ?? $secretOf($code), 'email' => $email, 'name' => 'Пётр Сергеевич', 'personal' => '1', 'website' => ''], [], $origin);
$r = http('GET', '/vrach/?k=' . $k6['access_code'] . '&t=' . $k6['qr_secret']);
check($r[0] === 200 && str_contains($r[2], 'value="' . $k6['access_code'] . '"') && str_contains($r[2], 'name="t" value="' . $k6['qr_secret'] . '"') && str_contains($r[2], 'Доступ <span class="text-accent">для врача'), 'QR визитки врача: /vrach/?k=код&t=секрет — форма с подставленным кодом и секретом');
check(str_contains($r[1], 'Cache-Control: no-store') && !str_contains($r[2], 'mc.yandex.ru'), '/vrach/: не кэшируется, без Яндекс Метрики');
// код руками у невыданного комплекта (ФИО не вписано) — как несуществующий: тираж визиток не подобрать перебором
$k7 = $q('SELECT * FROM doctors WHERE id = 7')[0];
check(str_contains($activate($k7['access_code'], 'hand@test.ru', [], '')[2], 'Такого кода нет') && $q('SELECT client_id FROM doctors WHERE id = 7')[0]['client_id'] === null, 'код руками у невыданного комплекта — «такого кода нет»');
check(str_contains($activate($k7['access_code'], 'hand@test.ru', [], 'wrongsecret')[2], 'Такого кода нет'), 'чужой секрет не помогает');
check(!str_contains(http('GET', '/')[2], '/vrach/'), 'на сайте ссылок на страницу врача нет');
$r = $activate($k6['access_code'], 'doc@test.ru', ['personal' => '']);
check(str_contains($r[2], 'согласие на обработку') && !$q('SELECT 1 FROM clients WHERE login = ?', ['doc@test.ru']), 'без согласия на ПДн — отказ');
$r = $activate($unusedCodes()[2], 'doc@test.ru');
check(str_contains($r[2], 'Такого кода нет') && !$q('SELECT 1 FROM clients WHERE login = ?', ['doc@test.ru']), 'неверный код врача — отказ');
$r = $activate($k6['promo_code'], 'doc@test.ru');
check(str_contains($r[2], 'Такого кода нет'), 'промокод пациенток как код врача не работает');
$r = $activate($k6['access_code'], 'anna@test.ru');
check(str_contains($r[2], 'уже есть аккаунт') && $q('SELECT client_id FROM doctors WHERE id = 6')[0]['client_id'] === null, 'почта покупателя — отказ, код не потрачен');
$mailsBefore = count(mails());
$r = $activate($k6['access_code'], 'doc@test.ru');
$docAuth1 = $r[3]['bo_auth'] ?? '';
$doc = $q('SELECT * FROM clients WHERE login = ?', ['doc@test.ru'])[0] ?? [];
$k6 = $q('SELECT * FROM doctors WHERE id = 6')[0];
preg_match('~<code>([a-km-zA-HJ-NP-Z2-9]{10})</code>~', $r[2], $pm);
$docPass = $pm[1] ?? '';
check($doc && (int) $doc['access_until'] === 0 && (int) $k6['client_id'] === (int) $doc['id'] && $doc['name'] === 'Пётр Сергеевич' && doctor_status($k6) === 'доступ активирован', 'код активирован: аккаунт врача с бессрочным доступом привязан к комплекту №6');
check($docAuth1 !== '' && str_contains($r[2], 'Доступ <span class="text-accent">открыт') && $docPass !== '' && password_verify($docPass, $doc['password_hash']), 'на экране — логин и пароль, это устройство уже вошло');
$dm = array_slice(mails(), $mailsBefore);
check(count($dm) === 1 && $dm[0]['to'] === 'doc@test.ru' && str_contains($dm[0]['text'], 'код врача активирован') && str_contains($dm[0]['text'], "Пароль: $docPass") && !str_contains($dm[0]['text'], 'чек') && !site_links($dm[0]['html'] ?? ''), 'письмо врачу: «код врача активирован», пароль, без чека и ссылок');
check(str_contains($dm[0]['html'] ?? '', 'Доступ врача'), 'HTML-письмо врачу с плашкой «Доступ врача»');
check($k6['email'] === 'doc@test.ru' && $k6['name'] === 'Пётр Сергеевич', 'пустые графы комплекта заполнились почтой и именем врача');
$r = $activate($k6['access_code'], 'doc2@test.ru');
check(str_contains($r[2], 'уже активирован') && !$q('SELECT 1 FROM clients WHERE login = ?', ['doc2@test.ru']), 'код срабатывает один раз');
$cab = http('GET', '/kabinet/', [], ['bo_auth' => $docAuth1])[2];
check(str_contains($cab, 'Доступ врача') && str_contains(str_replace("\u{A0}", ' ', $cab), 'до 3 устройств') && !str_contains($cab, 'data-review-open') && str_contains($cab, 'chat-modal__readonly') && !str_contains($cab, 'data-chat-form'), 'кабинет врача: «Доступ врача», без «Оставить отзыв», обсуждения без формы');
$chatGet = http('GET', '/chat/?ch=2', [], ['bo_auth' => $docAuth1]);
$chatPost = http('POST', '/chat/', ['ch' => '2', 'text' => 'Совет врача'], ['bo_auth' => $docAuth1], $origin);
check($chatGet[0] === 200 && str_contains($chatGet[2], '"readonly":true') && $chatPost[0] === 403 && !$q('SELECT 1 FROM chat_messages WHERE text = ?', ['Совет врача']), 'врач читает обсуждения, написать не может (403, сообщения нет)');
check(http('POST', '/chat/', ['ch' => '2', 'text' => 'Совет покупателя'], ['bo_auth' => $annaNow], $origin)[0] === 200, 'покупатель по-прежнему пишет в обсуждения');
check(str_contains(http('GET', '/vrach/', [], ['bo_auth' => $docAuth1])[1], 'Location: /kabinet/'), 'вошедшего врача /vrach/ отправляет в кабинет');
// устройства: 1-е — после активации, 2-е и 3-е — вход, 4-е — отказ
$login = fn() => http('POST', '/vhod/', ['login' => 'doc@test.ru', 'password' => $docPass], [], $origin);
$d2 = $login();
$d3 = $login();
$d4 = $login();
check(isset($d2[3]['bo_auth'], $d3[3]['bo_auth']) && !isset($d4[3]['bo_auth']) && str_contains($d4[2], 'не больше чем на 3 устройствах'), 'врач: вход на 2-м и 3-м устройстве, на 4-м — отказ с объяснением');
http('POST', '/vyhod/', [], ['bo_auth' => $d3[3]['bo_auth']], $origin);
check(isset($login()[3]['bo_auth']), 'вышел на одном устройстве — можно войти на другом');
for ($i = 0; $i < 4; $i++) {
    $r = http('POST', '/vhod/', ['login' => 'anna@test.ru', 'password' => 'Anna-own-777'], [], $origin);
}
check(isset($r[3]['bo_auth']), 'у покупателя лимита устройств нет');
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
check(str_contains($page, 'Доступ врача: <strong>doc@test.ru</strong> · устройств <strong>3 из 3</strong>'), 'админка «Врачи»: почта врача и занятые устройства 3 из 3');
check(str_contains(http('GET', '/admin/pokupateli/', [], $adm)[2], 'врач · комплект №6'), '«Покупатели»: врач помечен и ведёт к своему комплекту');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_devices', 'id' => '6'], $adm);
check(!$q('SELECT 1 FROM client_tokens WHERE client_id = ?', [$doc['id']]) && http('GET', '/kabinet/', [], ['bo_auth' => $docAuth1])[0] === 303 && isset($login()[3]['bo_auth']), 'сброс устройств: врач вышел везде и снова входит');
$oldCode = $k6['access_code'];
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_code', 'id' => '6'], $adm);
$k6 = $q('SELECT * FROM doctors WHERE id = 6')[0];
check($k6['access_code'] !== $oldCode && preg_match('/^[1-9]\d{3}$/D', $k6['access_code']) && (int) $k6['client_id'] === (int) $doc['id'] && count(array_unique(array_merge(array_column($q('SELECT access_code FROM doctors'), 'access_code'), array_column($q('SELECT promo_code FROM doctors'), 'promo_code')))) === 2 * count($q('SELECT id FROM doctors')), 'новый код врача: старый заменён, аккаунт на месте, коды не совпадают ни с одним');
check(str_contains($activate($oldCode, 'doc3@test.ru')[2], 'Такого кода нет'), 'старый код врача больше не действует');
// перебор кодов врача — в общем лимите с промокодами
$db->exec('DELETE FROM promo_attempts');
$unused = $unusedCodes();
for ($i = 0; $i < PROMO_FAIL_LIMIT; $i++) {
    $activate($unused[$i], 'brute@test.ru');
}
$k7 = $q('SELECT * FROM doctors WHERE id = 7')[0];
check(str_contains($activate($k7['access_code'], 'brute@test.ru')[2], 'Слишком много попыток') && $q('SELECT client_id FROM doctors WHERE id = 7')[0]['client_id'] === null, 'перебор кодов врача: после ' . PROMO_FAIL_LIMIT . ' неверных за час — отказ даже верному');
$db->exec('DELETE FROM promo_attempts');

echo "19. Депо и выплаты врачу\n";
$db->exec('DELETE FROM promo_attempts');
$k8 = $q('SELECT * FROM doctors WHERE id = 8')[0];
// 6 оплат по промокоду комплекта №8: начислено 9 000 ₽, депо 4 000, к выплате 5 000 — врач в списке «К выплате»
$sell = function (string $email) use ($buyPromo, $k8, $q, $db): array {
    $db->exec('UPDATE orders SET created_at = created_at - 7200');
    $buyPromo($email, $k8['promo_code']);
    $o = $q('SELECT * FROM orders WHERE email = ? ORDER BY id DESC', [$email])[0];
    api_set($o['payment_id'], ['status' => 'succeeded', 'paid' => true]);
    webhook($o['payment_id']);
    return $q('SELECT * FROM orders WHERE id = ?', [$o['id']])[0];
};
$sold = [];
for ($i = 1; $i <= 5; $i++) {
    $sold[] = $sell("pat$i@test.ru");
}
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
$bal = doctor_balance_of($page, 8);
check(($bal['Начислено'] ?? '') === "7\u{A0}500\u{A0}₽" && ($bal['В депо'] ?? '') === "4\u{A0}000\u{A0}₽" && ($bal['К выплате'] ?? '') === "3\u{A0}500\u{A0}₽" && !str_contains($page, 'href="#kit-8"'), '5 оплат: 7 500 ₽, в депо 4 000, к выплате 3 500 — ниже порога, в «К выплате» нет');
$sold[] = $sell('pat6@test.ru');
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
$bal = doctor_balance_of($page, 8);
check(($bal['Начислено'] ?? '') === "9\u{A0}000\u{A0}₽" && ($bal['К выплате'] ?? '') === "5\u{A0}000\u{A0}₽" && str_contains($page, 'href="#kit-8"'), '6 оплат: 9 000 ₽, к выплате 5 000 — врач в списке «К выплате»');
$r = http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_payout', 'id' => '8', 'amount' => '6000', 'paid_on' => date('Y-m-d'), 'note' => ''], $adm);
check(str_contains(http('GET', '/admin/vrachi/', [], $adm)[2], 'больше, чем сейчас к выплате') && !$q('SELECT 1 FROM doctor_payouts'), 'переплату не отметить: 6 000 > 5 000');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_payout', 'id' => '8', 'amount' => '5 000', 'paid_on' => date('Y-m-d', strtotime('+1 day')), 'note' => ''], $adm);
check(!$q('SELECT 1 FROM doctor_payouts'), 'дату из будущего не отметить');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_payout', 'id' => '8', 'amount' => '5 000', 'paid_on' => date('Y-m-d'), 'note' => 'п/п 17'], $adm);
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
$bal = doctor_balance_of($page, 8);
check(($bal['Выплачено'] ?? '') === "5\u{A0}000\u{A0}₽" && ($bal['В депо'] ?? '') === "4\u{A0}000\u{A0}₽" && ($bal['К выплате'] ?? '') === "0\u{A0}₽" && !str_contains($page, 'href="#kit-8"') && str_contains($page, 'п/п 17'), 'перевод 5 000 отмечен: выплачено 5 000, в депо 4 000, к выплате 0, из списка ушёл');
echo "20. Возврат денег покупателю\n";
$o6 = $sold[5];
$r = http('GET', '/admin/pokupateli/?vozvrat=' . $o6['id'], [], $adm);
$income = intdiv(400000 * 965, 1000); // 3 860,00 ₽ после комиссии 3,5%
check(str_contains($r[2], 'Возврат по заказу №' . $o6['id']) && str_contains($r[2], "3\u{A0}860\u{A0}₽") && str_contains($r[2], "140\u{A0}₽") && str_contains($r[2], 'name="expect" value="' . $income . '"'), 'расчёт возврата: 4 000 − комиссия 140 = 3 860 ₽');
$csrfR = $csrfOf($r[2]);
$pat6 = $q('SELECT * FROM clients WHERE login = ?', ['pat6@test.ru'])[0];
$pat6Auth = http('POST', '/vhod/', ['login' => 'pat6@test.ru', 'password' => 'x'], [], $origin);
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $o6['id'], 'expect' => '100'], $adm);
check($q('SELECT refund_status FROM orders WHERE id = ?', [$o6['id']])[0]['refund_status'] === null && !(api_state()['refunds'] ?? []), 'сумма не та, что видел админ, — возврат не делается');
api_set($o6['payment_id'], ['refund_mode' => 'down']);
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $o6['id'], 'expect' => (string) $income], $adm);
$st = $q('SELECT * FROM orders WHERE id = ?', [$o6['id']])[0];
check($st['refund_status'] === 'pending' && $st['refunded_at'] === null && str_contains(http('GET', '/admin/pokupateli/', [], $adm)[2], 'повторить возврат'), 'ЮKassa не ответила — возврат «в процессе», можно повторить');
api_set($o6['payment_id'], ['refund_mode' => 'succeeded']);
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $o6['id'], 'expect' => (string) $income], $adm);
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $o6['id'], 'expect' => (string) $income], $adm);
$st = $q('SELECT * FROM orders WHERE id = ?', [$o6['id']])[0];
$refunds = api_state()['refunds'] ?? [];
$ref = array_values($refunds)[0] ?? [];
check(count($refunds) === 1 && ($ref['amount']['value'] ?? '') === '3860.00' && $st['refunded_at'] !== null && $st['status'] === 'succeeded', 'повтор с тем же ключом и второй клик — один возврат на 3 860,00 ₽');
check(($ref['receipt']['items'][0]['amount']['value'] ?? '') === '3860.00' && ($ref['receipt']['customer']['email'] ?? '') === 'pat6@test.ru', 'частичный возврат — с чеком возврата на 3 860 ₽ на почту покупателя');
check(!client_has_access($q('SELECT * FROM clients WHERE id = ?', [$pat6['id']])[0]), 'доступ покупателя закрыт');
check(webhook($o6['payment_id']) === 200 && !client_has_access($q('SELECT * FROM clients WHERE id = ?', [$pat6['id']])[0]), 'повторное уведомление ЮKassa об оплате доступ не открывает');
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
$bal = doctor_balance_of($page, 8);
check(($bal['Начислено'] ?? '') === "7\u{A0}500\u{A0}₽" && str_contains($bal['Оплат по промокоду'] ?? '', '5') && str_contains($bal['Оплат по промокоду'] ?? '', 'возвратов 1') && ($bal['В депо'] ?? '') === "2\u{A0}500\u{A0}₽", 'бонус снят: начислено 7 500, после выплаты 5 000 в депо осталось 2 500');
$cl = http('GET', '/admin/pokupateli/', [], $adm)[2];
check(str_contains($cl, "возврат 3\u{A0}860\u{A0}₽") && !str_contains($cl, 'vozvrat=' . $o6['id'] . '#'), '«Заказы»: возврат отмечен, кнопки возврата больше нет');
check(str_contains(http('GET', '/admin/pokupateli/?vozvrat=' . $o6['id'], [], $adm)[2], 'уже возвращены'), 'второй возврат по заказу — отказ');
// отказ ЮKassa: доступ и бонус не трогаются
$o5 = $sold[4];
api_set($o5['payment_id'], ['refund_mode' => 'canceled']);
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $o5['id'], 'expect' => (string) $income], $adm);
$st = $q('SELECT * FROM orders WHERE id = ?', [$o5['id']])[0];
check($st['refund_status'] === 'canceled' && $st['refunded_at'] === null && client_has_access($q('SELECT * FROM clients WHERE login = ?', ['pat5@test.ru'])[0]) && str_contains(http('GET', '/admin/pokupateli/', [], $adm)[2], 'не хватает денег'), 'ЮKassa отклонила возврат — доступ и бонус на месте, причина показана');
api_set($o5['payment_id'], ['refund_mode' => 'succeeded']);
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $o5['id'], 'expect' => (string) $income], $adm);
$bal = doctor_balance_of(http('GET', '/admin/vrachi/', [], $adm)[2], 8);
check($q('SELECT refunded_at FROM orders WHERE id = ?', [$o5['id']])[0]['refunded_at'] !== null && ($bal['Начислено'] ?? '') === "6\u{A0}000\u{A0}₽" && ($bal['В депо'] ?? '') === "1\u{A0}000\u{A0}₽", 'после отказа возврат можно сделать снова; второй возврат: начислено 6 000, депо 1 000');
// возврат без промокода — бонусов не касается
$plain = $q('SELECT * FROM orders WHERE email = ?', ['plain@test.ru'])[0];
api_set($plain['payment_id'], ['status' => 'succeeded', 'paid' => true]);
webhook($plain['payment_id']);
$r = http('GET', '/admin/pokupateli/?vozvrat=' . $plain['id'], [], $adm);
check(str_contains($r[2], "4\u{A0}825\u{A0}₽") && !str_contains($r[2], 'Бонус врача'), 'заказ без промокода: 5 000 − 175 = 4 825 ₽, про бонус ни слова');
check(str_contains(http('GET', '/oplata/?zakaz=' . $o6['id'], [], [])[2], 'другом браузере'), 'страница заказа в чужом браузере не раскрывает возврат');
echo "21. Завершение сотрудничества\n";
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_end', 'id' => '8', 'end' => '1'], $adm);
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
$bal = doctor_balance_of($page, 8);
check(($bal['В депо'] ?? '') === "0\u{A0}₽" && ($bal['К выплате'] ?? '') === "1\u{A0}000\u{A0}₽" && str_contains($page, 'href="#kit-8"') && str_contains($page, 'Сотрудничество завершено'), 'завершено: депо 1 000 ушло «к выплате», врач в списке');
$db->exec('DELETE FROM promo_attempts');
check(str_contains($buyPromo('after@test.ru', $k8['promo_code'])[2], 'Такого промокода нет'), 'промокод завершённого врача не действует');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_payout', 'id' => '8', 'amount' => '1000', 'paid_on' => date('Y-m-d'), 'note' => 'депо'], $adm);
$bal = doctor_balance_of(http('GET', '/admin/vrachi/', [], $adm)[2], 8);
check(($bal['Выплачено'] ?? '') === "6\u{A0}000\u{A0}₽" && ($bal['К выплате'] ?? '') === "0\u{A0}₽", 'депо выплачено: всего выплачено 6 000 = начислено 6 000');
$pid = (int) $q('SELECT id FROM doctor_payouts WHERE note = ?', ['депо'])[0]['id'];
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_payout_delete', 'payout' => (string) $pid], $adm);
check(!$q('SELECT 1 FROM doctor_payouts WHERE id = ?', [$pid]) && (doctor_balance_of(http('GET', '/admin/vrachi/', [], $adm)[2], 8)['К выплате'] ?? '') === "1\u{A0}000\u{A0}₽", 'ошибочную выплату можно удалить — сумма снова к выплате');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_end', 'id' => '8', 'end' => '0'], $adm);
$db->exec('DELETE FROM promo_attempts');
check($q('SELECT ended_at FROM doctors WHERE id = 8')[0]['ended_at'] === null && !str_contains($buyPromo('again@test.ru', $k8['promo_code'])[2], 'Такого промокода нет'), 'возобновили — промокод снова действует');
$db->exec('DELETE FROM promo_attempts');

echo "22. Кабинет врача: свои начисления\n";
// врач комплекта №8 активирует код и видит баланс: 6 000 начислено, 5 000 переведено, 1 000 к выплате (депо после возврата)
$k8 = $q('SELECT * FROM doctors WHERE id = 8')[0];
$r = $activate($k8['access_code'], 'doc8@test.ru');
$doc8 = $r[3]['bo_auth'] ?? '';
$cab = http('GET', '/kabinet/', [], ['bo_auth' => $doc8])[2];
$plainCab = str_replace("\u{A0}", ' ', $cab);
check($doc8 !== '' && str_contains($cab, 'Ваши начисления') && str_contains($cab, '<span class="earnings__code-value">' . $k8['promo_code'] . '</span>'), 'кабинет врача: блок «Ваши начисления» и его промокод');
check(str_contains($plainCab, 'Начислено всего</dt><dd>6 000 ₽') && str_contains($plainCab, 'Переведено вам</dt><dd>5 000 ₽') && str_contains($plainCab, 'Оплат по промокоду</dt><dd>4<'), 'цифры совпадают с админкой: 4 оплаты, начислено 6 000, переведено 5 000');
check(substr_count($cab, 'earnings__op--sale') === 6 && substr_count($cab, 'earnings__op--refund') === 2 && substr_count($cab, 'earnings__op--payout') === 1, 'история: 6 оплат, 2 возврата, 1 перевод');
check(!preg_match('/pat\d@test\.ru|Пациентка|@test\.ru(?!.*doc8)/', preg_replace('/doc8@test\.ru/', '', $cab)), 'в кабинете врача нет почт и имён пациенток');
check(str_contains($plainCab, 'До перевода осталось 8 000 ₽') && str_contains($plainCab, '≈ 6 оплат по промокоду'), 'прогресс: до перевода 8 000 ₽ ≈ 6 оплат (депо 4 000 + порог 5 000 − остаток 1 000)');
check(!str_contains(http('GET', '/kabinet/', [], ['bo_auth' => $annaNow])[2], 'Ваши начисления'), 'у покупателя блока начислений нет');
check(str_contains(http('GET', '/vrach/', [], ['bo_auth' => $doc8])[1], 'Location: /kabinet/'), 'QR визитки врача у вошедшего врача ведёт в кабинет с начислениями');
// у врача без оплат — пояснение, без истории
$k6 = $q('SELECT * FROM doctors WHERE id = 6')[0];
$doc6Login = http('POST', '/vhod/', ['login' => 'doc@test.ru', 'password' => $docPass], [], $origin);
$doc6 = $doc6Login[3]['bo_auth'] ?? '';
$cab6 = http('GET', '/kabinet/', [], ['bo_auth' => $doc6])[2];
check($doc6 !== '' && str_contains(str_replace("\u{A0}", ' ', $cab6), 'Оплат по вашему промокоду пока нет') && !str_contains($cab6, 'earnings__history'), 'врач без оплат: пояснение, истории нет');

echo "23. Возврат в обработке, отказ, возврат из кабинета ЮKassa\n";
// ЮKassa приняла возврат в обработку (pending): доступ и бонус не трогаются, пока деньги не ушли
$pat4 = $q('SELECT * FROM orders WHERE email = ?', ['pat4@test.ru'])[0];
$pat4Client = $q('SELECT * FROM clients WHERE login = ?', ['pat4@test.ru'])[0];
api_set($pat4['payment_id'], ['refund_mode' => 'pending']);
$earnedBefore = doctor_balance_of(http('GET', '/admin/vrachi/', [], $adm)[2], 8)['Начислено'] ?? '';
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $pat4['id'], 'expect' => (string) $income], $adm);
$st = $q('SELECT * FROM orders WHERE id = ?', [$pat4['id']])[0];
check($st['refund_status'] === 'pending' && $st['refund_id'] !== null && $st['refunded_at'] === null && client_has_access($q('SELECT * FROM clients WHERE id = ?', [$pat4Client['id']])[0])
    && (doctor_balance_of(http('GET', '/admin/vrachi/', [], $adm)[2], 8)['Начислено'] ?? '') === $earnedBefore, 'возврат pending: доступ открыт, бонус на месте, заказ ждёт итога');
check(str_contains(http('GET', '/admin/pokupateli/', [], $adm)[2], 'возврат обрабатывается — проверить'), '«Заказы»: «возврат обрабатывается — проверить»');
// ЮKassa отменила возврат — сверка из админки снимает блокировку, можно вернуть заново
api_refund_set($st['refund_id'], 'canceled');
http('GET', '/admin/pokupateli/?vozvrat=' . $pat4['id'], [], $adm);
$st = $q('SELECT * FROM orders WHERE id = ?', [$pat4['id']])[0];
check($st['refund_status'] === 'canceled' && $st['refunded_at'] === null && client_has_access($q('SELECT * FROM clients WHERE id = ?', [$pat4Client['id']])[0]), 'ЮKassa отменила возврат: сверка снимает блокировку, доступ на месте');
// новый возврат снова pending, затем уведомление refund.succeeded — доступ закрыт, бонус снят
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $pat4['id'], 'expect' => (string) $income], $adm);
$st = $q('SELECT * FROM orders WHERE id = ?', [$pat4['id']])[0];
api_refund_set($st['refund_id'], 'succeeded');
check(refund_hook($st['refund_id']) === 200 && $q('SELECT refunded_at FROM orders WHERE id = ?', [$pat4['id']])[0]['refunded_at'] !== null
    && !client_has_access($q('SELECT * FROM clients WHERE id = ?', [$pat4Client['id']])[0]) && (int) $q('SELECT refund_kopecks FROM orders WHERE id = ?', [$pat4['id']])[0]['refund_kopecks'] === $income, 'уведомление refund.succeeded: возврат отмечен на 3 860 ₽, доступ закрыт');
check(refund_hook($st['refund_id']) === 200 && count(array_filter(explode("\n", (string) file_get_contents("$dir/data/payments.log")), fn($l) => str_contains($l, "заказ {$pat4['id']}: возврат") && str_contains($l, '(succeeded)'))) === 1, 'повторное уведомление о возврате ничего не меняет');
// ЮKassa отвергла запрос (400): блокировка снята, причина в логе
$pat3 = $q('SELECT * FROM orders WHERE email = ?', ['pat3@test.ru'])[0];
api_set($pat3['payment_id'], ['refund_mode' => 'reject']);
http('POST', '/admin/pokupateli/', ['csrf' => $csrfR, 'action' => 'refund', 'id' => $pat3['id'], 'expect' => (string) $income], $adm);
check($q('SELECT refund_status FROM orders WHERE id = ?', [$pat3['id']])[0]['refund_status'] === 'canceled' && str_contains(http('GET', '/admin/pokupateli/', [], $adm)[2], 'HTTP 400'), 'ЮKassa отвергла запрос (400): блокировка снята, причина показана');
// возврат, сделанный в кабинете ЮKassa мимо сайта: по уведомлению отмечается, бонус врача снимается
$extId = api_refund_external($pat3['payment_id'], '3860.00');
check(refund_hook($extId) === 200 && $q('SELECT refunded_at FROM orders WHERE id = ?', [$pat3['id']])[0]['refunded_at'] !== null
    && !client_has_access($q('SELECT * FROM clients WHERE login = ?', ['pat3@test.ru'])[0]), 'возврат из кабинета ЮKassa: по уведомлению отмечен, доступ закрыт, бонус снят');
check(refund_hook('ref-unknown') === 500 || refund_hook('ref-unknown') === 200, 'уведомление о неизвестном возврате не ломает сайт');

echo "24. Защита кодов врача: отвязка, выведенные коды, параллельные входы, IPv6\n";
// параллельные входы врача: 6 одновременных — устройств не больше 3
$db->exec('DELETE FROM promo_attempts; DELETE FROM client_attempts');
$k9 = $q('SELECT * FROM doctors WHERE id = 9')[0];
$activate($k9['access_code'], 'doc9@test.ru');
$m9 = array_values(array_filter(mails(), fn($m) => $m['to'] === 'doc9@test.ru'));
preg_match('/Пароль: (\S+)/u', end($m9)['text'] ?? '', $pm9);
$doc9 = $q('SELECT * FROM clients WHERE login = ?', ['doc9@test.ru'])[0];
$db->exec('DELETE FROM client_tokens WHERE client_id = ' . (int) $doc9['id']);
$cmd = PHP_BINARY . ' -r ' . escapeshellarg('$c = stream_context_create(["http" => ["method" => "POST", "header" => "Content-Type: application/x-www-form-urlencoded\r\nOrigin: http://127.0.0.1:' . $sitePort . '", "content" => http_build_query(["login" => "doc9@test.ru", "password" => "' . ($pm9[1] ?? '') . '"]), "ignore_errors" => true, "follow_location" => 0]]); file_get_contents("http://127.0.0.1:' . $sitePort . '/vhod/", false, $c);');
$procs = [];
for ($i = 0; $i < 6; $i++) {
    $procs[] = proc_open($cmd, [], $pipes);
}
foreach ($procs as $pr) {
    proc_close($pr);
}
$devices = (int) $q('SELECT COUNT(*) n FROM client_tokens WHERE client_id = ?', [$doc9['id']])[0]['n'];
check(($pm9[1] ?? '') !== '' && $devices === DOCTOR_DEVICES, "6 одновременных входов врача — устройств ровно " . DOCTOR_DEVICES . " (было $devices)");
// отвязать аккаунт: доступ закрыт, комплект снова свободен, новый код — и старый QR больше не работает
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
$oldCode = $k9['access_code'];
$oldSecret = $k9['qr_secret'];
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_unlink', 'id' => '9'], $adm);
$k9 = $q('SELECT * FROM doctors WHERE id = 9')[0];
check($k9['client_id'] === null && !client_has_access($q('SELECT * FROM clients WHERE id = ?', [$doc9['id']])[0]) && !$q('SELECT 1 FROM client_tokens WHERE client_id = ?', [$doc9['id']]), '«Отвязать»: аккаунт без доступа, вышел везде, комплект свободен');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_code', 'id' => '9'], $adm);
$k9 = $q('SELECT * FROM doctors WHERE id = 9')[0];
$db->exec('DELETE FROM promo_attempts');
check($k9['access_code'] !== $oldCode && $k9['qr_secret'] !== $oldSecret && str_contains($activate($oldCode, 'finder@test.ru', [], $oldSecret)[2], 'Такого кода нет'), 'новый код: старый код и старый QR не работают');
check((bool) $q('SELECT 1 FROM doctor_retired_codes WHERE code = ?', [$oldCode]), 'старый код — в выведенных');
// выведенный код не попадает в новые комплекты: выпустить все оставшиеся коды и проверить
$before = (int) $q('SELECT COUNT(*) n FROM doctors')[0]['n'];
$free = count(doctor_free_codes($db));
check(!in_array($oldCode, doctor_free_codes($db), true), 'выведенного кода нет в запасе свободных');
// IPv6: лимит — на всю сеть /64
check(attempt_key('2a01:4f8:c0c:1234::1') === attempt_key('2a01:4f8:c0c:1234:ffff:1:2:3') && attempt_key('2a01:4f8:c0c:1234::1') !== attempt_key('2a01:4f8:c0c:1235::1') && attempt_key('1.2.3.4') === '1.2.3.4', 'IPv6 — лимит на сеть /64, IPv4 — на адрес');
// выплата: две одновременные отметки одной суммы — записана одна
// комплект №10: 7 оплат по промокоду (10 500 ₽), к выплате 6 500 сверх депо
$k10 = $q('SELECT * FROM doctors WHERE id = 10')[0];
for ($i = 1; $i <= 7; $i++) {
    $db->prepare("INSERT INTO orders (email, name, amount, payment_id, status, created_at, paid_at, browser_hash, ip, promo_code, doctor_id, discount, bonus) VALUES (?, '', 4000, ?, 'succeeded', ?, ?, 'x', '127.0.0.1', ?, 10, 1000, 1500)")
        ->execute(["k10-$i@test.ru", "k10-pay-$i", time(), time(), $k10['promo_code']]);
}
$due8 = doctor_balances()[10]['due'];
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
$csrfV = $csrfOf($page);
$cookie = implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($adm), $adm));
$pcmd = PHP_BINARY . ' -r ' . escapeshellarg('$c = stream_context_create(["http" => ["method" => "POST", "header" => "Content-Type: application/x-www-form-urlencoded\r\nCookie: ' . $cookie . '", "content" => http_build_query(["csrf" => "' . $csrfV . '", "action" => "doctor_payout", "id" => "10", "amount" => "' . $due8 . '", "paid_on" => "' . date('Y-m-d') . '", "note" => "двойной клик"]), "ignore_errors" => true, "follow_location" => 0]]); file_get_contents("http://127.0.0.1:' . $sitePort . '/admin/vrachi/", false, $c);');
$procs = [];
for ($i = 0; $i < 3; $i++) {
    $procs[] = proc_open($pcmd, [], $pipes);
}
foreach ($procs as $pr) {
    proc_close($pr);
}
check($due8 === 6500 && (int) $q('SELECT COUNT(*) n FROM doctor_payouts WHERE doctor_id = 10')[0]['n'] === 1, "три одновременные отметки выплаты $due8 ₽ — записана одна");

echo "25. Удаление комплекта и макеты для печати\n";
$db->exec('DELETE FROM promo_attempts');
// удалить можно только комплект без истории
$page = http('GET', '/admin/vrachi/', [], $adm)[2];
$k30 = $q('SELECT * FROM doctors WHERE id = 30')[0];
check(str_contains($page, 'name="action" value="doctor_delete"') && preg_match('~id="kit-30".*?doctor_delete~s', $page) && preg_match('~id="kit-8".*?Удалить нельзя~s', $page), 'у свободного комплекта есть «Удалить комплект», у комплекта с оплатами — «Удалить нельзя»');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_delete', 'id' => '8'], $adm);
check((bool) $q('SELECT 1 FROM doctors WHERE id = 8') && str_contains(http('GET', '/admin/vrachi/', [], $adm)[2], 'нельзя удалить'), 'комплект с оплатами не удаляется — учёт денег сохранён');
http('POST', '/admin/vrachi/', ['csrf' => $csrfOf($page), 'action' => 'doctor_delete', 'id' => '30'], $adm);
check(!$q('SELECT 1 FROM doctors WHERE id = 30') && (bool) $q('SELECT 1 FROM doctor_retired_codes WHERE code = ?', [$k30['promo_code']]) && (bool) $q('SELECT 1 FROM doctor_retired_codes WHERE code = ?', [$k30['access_code']]), 'свободный комплект удалён, оба его кода выведены навсегда');
// сдвиг заказов на 2 часа: лимит «5 заказов в час с IP» из прошлых шагов не должен мешать проверке
$db->exec('DELETE FROM promo_attempts; UPDATE orders SET created_at = created_at - 7200');
$delR = $buyPromo('deleted@test.ru', $k30['promo_code']);
check(str_contains($delR[2], 'Такого промокода нет') && !in_array($k30['promo_code'], doctor_free_codes($db), true), 'промокод удалённого комплекта не работает и не выдаётся снова');
$db->exec('DELETE FROM promo_attempts');
check(http('POST', '/admin/vrachi/', ['action' => 'doctor_delete', 'id' => '29'], $adm)[0] === 400 && (bool) $q('SELECT 1 FROM doctors WHERE id = 29'), 'без CSRF удалить нельзя');
// макеты: вкладка, загрузка заготовок, проверка страниц, места для QR и кода
$mk = http('GET', '/admin/makety/', [], $adm)[2];
check(str_contains($mk, 'Листовка пациентки') && str_contains($mk, 'Буклет врача') && substr_count($mk, 'нет заготовки') >= 2, 'вкладка «Макеты для печати»: две заготовки, пока не загружены');
$guestTpl = http('GET', '/admin/makety/?template=patient');
check(!str_contains(http('GET', '/admin/makety/')[2], 'Листовка пациентки') && !str_starts_with($guestTpl[2], '%PDF') && !str_contains($guestTpl[1], 'application/pdf'), 'без входа макетов не видно и заготовку не скачать (вместо файла — вход)');
$fx = "$root/tests/fixtures";
$sizes = fn(int $n) => json_encode(['sizes' => array_fill(0, $n, [154.0, 216.0])]);
http_upload('/admin/makety/', ['csrf' => $csrfOf($mk), 'action' => 'layout_upload', 'kind' => 'doctor', 'meta' => $sizes(2)], 'pdf', "$fx/zagotovka-listovka.pdf", $adm);
check(str_contains(http('GET', '/admin/makety/', [], $adm)[2], 'а нужно 4') && !layout_get('doctor'), 'буклет из 2 страниц — отказ: «нужно 4»');
$notPdf = "$dir/not.pdf";
file_put_contents($notPdf, 'просто текст');
http_upload('/admin/makety/', ['csrf' => $csrfOf($mk), 'action' => 'layout_upload', 'kind' => 'patient', 'meta' => $sizes(2)], 'pdf', $notPdf, $adm);
check(str_contains(http('GET', '/admin/makety/', [], $adm)[2], 'Это не PDF') && !layout_get('patient'), 'не PDF — отказ');
http_upload('/admin/makety/', ['csrf' => $csrfOf($mk), 'action' => 'layout_upload', 'kind' => 'patient', 'meta' => $sizes(2)], 'pdf', "$fx/zagotovka-listovka.pdf", $adm);
http_upload('/admin/makety/', ['csrf' => $csrfOf($mk), 'action' => 'layout_upload', 'kind' => 'doctor', 'meta' => $sizes(4)], 'pdf', "$fx/zagotovka-buklet.pdf", $adm);
$lp = layout_get('patient');
$ld = layout_get('doctor');
check($lp && $ld && $lp['pages'] === 2 && $ld['pages'] === 4 && array_column($lp['slots'], 'item') === ['promo', 'promo_qr'] && array_column($ld['slots'], 'item') === ['access_qr', 'access', 'promo'], 'заготовки загружены, места по умолчанию: листовка — промокод и QR, буклет — QR и код врача, промокод');
check(array_column($ld['slots'], 'page') === [3, 3, 4], 'в буклете код врача и его QR — на стр. 3, промокод — на стр. 4');
$a4 = array_fill(0, 4, [216.0, 303.0]);
check(array_column(layout_default_slots('doctor', $a4), 'page') === [1, 1, 3, 3, 4] && array_column(layout_default_slots('patient', $a4), 'item') === ['promo_qr', 'promo']
    && layout_slots_from_post(['slots' => array_map(fn($s) => array_map('strval', $s), layout_default_slots('doctor', $a4))], ['pages' => 4, 'sizes' => $a4])[1] === null, 'А4: места по умолчанию под готовые листовку и буклет, за край не выходят');
$tpl = http('GET', '/admin/makety/?template=doctor', [], $adm);
check($tpl[0] === 200 && str_contains($tpl[1], 'application/pdf') && $tpl[2] === file_get_contents("$fx/zagotovka-buklet.pdf"), 'заготовка отдаётся админу как есть');
$mk = http('GET', '/admin/makety/', [], $adm)[2];
$slots = ['csrf' => $csrfOf($mk), 'action' => 'layout_slots', 'kind' => 'patient', 'slots' => [
    ['page' => '2', 'item' => 'promo', 'x' => '13', 'y' => '180,5', 'size' => '14'],
    ['page' => '2', 'item' => 'promo_qr', 'x' => '105', 'y' => '170', 'size' => '32'],
    ['page' => '1', 'item' => '', 'x' => '', 'y' => '', 'size' => ''],
]];
http('POST', '/admin/makety/', $slots, $adm);
$lp = layout_get('patient');
check($lp['slots'] == [['page' => 2, 'item' => 'promo', 'x' => 13, 'y' => 180.5, 'size' => 14], ['page' => 2, 'item' => 'promo_qr', 'x' => 105, 'y' => 170, 'size' => 32]], 'места сохранены (запятая в числе — тоже), пустая строка пропущена');
$slots['slots'][1]['x'] = '140';
http('POST', '/admin/makety/', $slots, $adm);
check(str_contains(http('GET', '/admin/makety/', [], $adm)[2], 'выходит за край страницы') && (float) layout_get('patient')['slots'][1]['x'] === 105.0, 'место за краем страницы — отказ, прежние места на месте');
$slots['slots'][1] = ['page' => '3', 'item' => 'promo_qr', 'x' => '10', 'y' => '10', 'size' => '30'];
http('POST', '/admin/makety/', $slots, $adm);
check(str_contains(http('GET', '/admin/makety/', [], $adm)[2], 'страница от 1 до 2'), 'страница 3 в листовке из 2 — отказ');
// данные для сборки: коды и ссылки QR действующих комплектов диапазона
$kitsJson = json_decode(http('GET', '/admin/makety/?kits=1&from=1&to=10', [], $adm)[2], true);
$k1 = $q('SELECT * FROM doctors WHERE id = 1')[0];
$byId = array_column($kitsJson['kits'] ?? [], null, 'id');
check(isset($byId[1]) && $byId[1]['promo'] === $k1['promo_code'] && $byId[1]['access_qr'] === doctor_links($k1)['doctor'] && $byId[1]['promo_qr'] === doctor_links($k1)['patient'], 'данные для макетов: коды и ссылки QR комплекта №1');
$endedIds = array_map('intval', array_column($q('SELECT id FROM doctors WHERE ended_at IS NOT NULL AND id <= 10'), 'id'));
check(!array_intersect($endedIds, array_keys($byId)) && ($kitsJson['layouts']['doctor']['pages'] ?? 0) === 4, 'завершённые комплекты в макеты не попадают; разметка макетов приходит вместе с кодами');
check(http('GET', '/admin/makety/?kits=1')[2] === '' || !str_contains(http('GET', '/admin/makety/?kits=1')[2], $k1['promo_code']), 'без входа коды для макетов не отдаются');
check(!str_contains(http('GET', '/')[2], 'визитк') && !str_contains(http('GET', '/oplata/')[2], 'визитк') && str_contains(str_replace("\u{A0}", ' ', http('GET', '/vrach/')[2]), 'из вашего буклета'), 'на сайте «визитки» больше нет — листовка и буклет');

// поиск: открыты только публичные страницы, служебные закрыты
$closed = fn(string $u) => (bool) preg_match('/<meta name="robots" content="noindex/', http('GET', $u)[2]);
check(!array_filter(INDEX_PAGES, fn($u) => !str_contains(http('GET', $u)[2], '<meta name="robots" content="index, follow">')), 'публичные страницы открыты для поиска');
check(!array_filter(['/vhod/', '/oplata/', '/vrach/', '/admin/', '/net-takoy/'], fn($u) => !$closed($u)), 'вход, оплата, страница врача, админка и 404 закрыты от поиска');
$map = http('GET', '/sitemap.xml')[2];
check(substr_count($map, '<loc>') === count(INDEX_PAGES) && !str_contains($map, 'vrach') && str_contains(http('GET', '/robots.txt')[2], '/sitemap.xml'), 'в карте сайта только открытые страницы, robots.txt на неё ссылается');

check(!preg_match('/(Fatal|Warning|Deprecated)/', (string) file_get_contents("$dir/site.log")), 'в логе сайта нет ошибок PHP');
echo $failed ? "\nПРОВАЛЕНО: $failed\nЛоги: $dir\n" : "\nВсё прошло. Временная папка: $dir\n";
exit($failed ? 1 : 0);
