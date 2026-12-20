<?php
// Оплата через ЮKassa (API v3 без SDK и curl): заказ → платёж → уведомление или возврат покупателя → доступ и письмо.
// Телу уведомления не верим: статус, сумму и заказ всегда перепроверяем запросом GET /payments/{id}.
// Ключи — в payment-config.php (не в git, пример — payment-config.example.php). Без ключей оплата выключена.

const PASSWORD_LINK_TTL = 7 * 86400;
const ORDER_LIMIT = 5;          // заказов с одного IP в час
const PASSWORD_MAIL_LIMIT = 3;  // писем «Забыли пароль?» в час на IP или почту
// https://yookassa.ru/developer/using-api/webhooks — откуда приходят уведомления
const YOOKASSA_IPS = ['185.71.76.0/27', '185.71.77.0/27', '77.75.153.0/25', '77.75.156.11/32', '77.75.156.35/32', '77.75.154.128/25', '2a02:5180::/32'];

function payment_config(): array
{
    static $c;
    if ($c === null) {
        $file = getenv('BO_PAYMENT_CONFIG') ?: __DIR__ . '/payment-config.php';
        $c = (is_file($file) ? require $file : []) + [
            'shop_id' => '', 'secret_key' => '', 'api_url' => 'https://api.yookassa.ru/v3',
            'vat_code' => 1, 'payment_subject' => 'service', 'payment_mode' => 'full_payment',
            'webhook_check_ip' => true, 'tester_key' => '', 'notify_email' => '', 'smtp' => [],
        ];
        $c['smtp'] += ['host' => '', 'port' => 465, 'secure' => 'ssl', 'user' => '', 'pass' => '', 'from' => '', 'from_name' => content('site')['name']];
    }
    return $c;
}

/** Цена доступа в рублях из админки (вкладка «Цена») — её показывает сайт и её же списывает ЮKassa; null — поле заполнено неверно. */
function payment_amount(): ?int
{
    $v = content('price')['amount'];
    return preg_match('/^[1-9]\d{0,6}$/D', $v) ? (int) $v : null;
}

/** Цена для показа на сайте: «5 000 ₽» с неразрывными пробелами. */
function price_text(): string
{
    $amount = payment_amount();
    return $amount === null ? '' : number_format($amount, 0, '', "\u{A0}") . "\u{A0}₽";
}

/** Ключи тестового магазина (test_…): платежи ненастоящие, а доступ после них — настоящий. */
function payment_test_mode(): bool
{
    return str_starts_with(payment_config()['secret_key'], 'test_');
}

/** Браузер тестировщика: cookie bo_tester совпадает с tester_key (ставится ссылкой /oplata/?tester=ключ). */
function payment_tester(): bool
{
    $key = payment_config()['tester_key'];
    $cookie = $_COOKIE['bo_tester'] ?? '';
    return strlen($key) >= 16 && is_string($cookie) && hash_equals($key, $cookie);
}

function payment_enabled(): bool
{
    $c = payment_config();
    // с тестовыми ключами оплата видна только тестировщику — иначе любой получит доступ по тестовой карте
    return $c['shop_id'] !== '' && $c['secret_key'] !== '' && payment_amount() !== null && (!payment_test_mode() || payment_tester());
}

/** Куда ведёт «Купить доступ»: на форму оплаты или, пока оплата не подключена, по ссылке из админки. */
function buy_href(): string
{
    return payment_enabled() ? '/oplata/' : content('access')['button_href'];
}

function smtp_configured(): bool
{
    return payment_config()['smtp']['host'] !== '';
}

function payment_db(): PDO
{
    static $ready = false;
    $db = client_db();
    if (!$ready) {
        // browser_hash — хэш cookie браузера, создавшего заказ: только ему страница возврата покажет «Задать пароль»
        $db->exec('CREATE TABLE IF NOT EXISTS orders (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL, name TEXT NOT NULL, amount INTEGER NOT NULL, payment_id TEXT UNIQUE, status TEXT NOT NULL, created_at INTEGER NOT NULL, paid_at INTEGER, client_id INTEGER, new_client INTEGER NOT NULL DEFAULT 0, mailed INTEGER NOT NULL DEFAULT 0, browser_hash TEXT NOT NULL, ip TEXT NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS password_tokens (token_hash TEXT PRIMARY KEY, client_id INTEGER NOT NULL, expires INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS password_requests (ip TEXT NOT NULL, email TEXT NOT NULL, at INTEGER NOT NULL)');
        // промокод врача: amount — уже со скидкой; discount и bonus — суммы на момент заказа (смена настроек их не трогает)
        $have = array_column($db->query('PRAGMA table_info(orders)')->fetchAll(), 'name');
        // возврат: refund_status — pending (запрос ушёл), succeeded, canceled; refunded_at — деньги возвращены (бонус врача снят, доступ закрыт);
        // refund_key — ключ идемпотентности: повтор того же запроса не создаст второй возврат
        foreach (['promo_code' => 'TEXT', 'doctor_id' => 'INTEGER', 'discount' => 'INTEGER NOT NULL DEFAULT 0', 'bonus' => 'INTEGER NOT NULL DEFAULT 0',
            'refund_status' => 'TEXT', 'refund_key' => 'TEXT', 'refund_id' => 'TEXT', 'refund_kopecks' => 'INTEGER NOT NULL DEFAULT 0', 'refunded_at' => 'INTEGER'] as $col => $type) {
            if (!in_array($col, $have, true)) {
                try {
                    $db->exec("ALTER TABLE orders ADD COLUMN $col $type");
                } catch (PDOException $e) { // первые запросы после выкладки: соседний процесс мог добавить колонку раньше
                    if (!str_contains($e->getMessage(), 'duplicate column')) {
                        throw $e;
                    }
                }
            }
        }
        $ready = true;
    }
    return $db;
}

function payment_log(string $message): void
{
    // переводы строк из ответов API и SMTP — в пробелы: одна запись = одна строка, подделать запись нельзя
    @file_put_contents(data_dir() . '/payments.log', date('c') . ' ' . preg_replace('/[\r\n]+/', ' ', $message) . "\n", FILE_APPEND | LOCK_EX);
}

/** Запрос к API ЮKassa; null — сеть, HTTP не 200 или не JSON (подробности в payments.log). HTTP-код — в yookassa_status(). */
function yookassa(string $method, string $path, ?array $body = null, string $idempotenceKey = ''): ?array
{
    global $yookassaStatus;
    $c = payment_config();
    $headers = 'Authorization: Basic ' . base64_encode($c['shop_id'] . ':' . $c['secret_key']) . "\r\nContent-Type: application/json\r\n"
        . ($idempotenceKey !== '' ? "Idempotence-Key: $idempotenceKey\r\n" : '');
    $context = stream_context_create(['http' => [
        'method' => $method, 'header' => $headers, 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
        'content' => $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ]]);
    $raw = @file_get_contents(rtrim($c['api_url'], '/') . $path, false, $context);
    $status = preg_match('~^HTTP/\S+ (\d{3})~', http_get_last_response_headers()[0] ?? '', $m) ? (int) $m[1] : 0;
    $yookassaStatus = $status;
    $data = is_string($raw) ? json_decode($raw, true) : null;
    if ($status !== 200 || !is_array($data)) {
        payment_log("API $method $path: HTTP $status " . substr((string) $raw, 0, 500));
        return null;
    }
    return $data;
}

/** HTTP-код последнего запроса к ЮKassa: 0 — нет связи, 4xx — ЮKassa запрос отвергла (повтор того же не поможет). */
function yookassa_status(): int
{
    global $yookassaStatus;
    return (int) $yookassaStatus;
}

/** «5000.00» → 500000 копеек; -1 — не сумма. */
function payment_kopecks(mixed $value): int
{
    return is_string($value) && preg_match('/^(\d{1,9})\.(\d{2})$/D', $value, $m) ? (int) $m[1] * 100 + (int) $m[2] : -1;
}

function cut128(string $s): string
{
    return preg_replace('/^(.{128}).+$/su', '$1', $s);
}

/** Форма оплаты: при успехе — редирект на страницу ЮKassa, иначе [ошибка, введённые значения]. */
function payment_submit(array $post): array
{
    $form = ['email' => clean_text($post['email'] ?? '', 254, false) ?? '', 'name' => clean_text($post['name'] ?? '', 60, false) ?? '',
        'promo' => preg_replace('/\D+/', '', is_string($post['promo'] ?? null) ? substr($post['promo'], 0, 20) : '')];
    if (!same_origin()) {
        return ['Обновите страницу и попробуйте ещё раз.', $form];
    }
    if (($post['website'] ?? '') !== '') { // ловушка для ботов
        header('Location: /', true, 303);
        exit;
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        return ['Укажите почту, например anna@mail.ru — на неё придут чек и доступ.', $form];
    }
    foreach (['offer', 'privacy', 'personal'] as $key) {
        if (($post[$key] ?? '') !== '1') {
            return ['Чтобы перейти к оплате, отметьте согласие с офертой, политикой и обработкой персональных данных.', $form];
        }
    }
    $db = payment_db();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $q = $db->prepare('SELECT COUNT(*) FROM orders WHERE ip = ? AND created_at > ?');
    $q->execute([$ip, time() - 3600]);
    if ($q->fetchColumn() >= ORDER_LIMIT) {
        return ['Слишком много попыток оплаты. Попробуйте через час.', $form];
    }
    $kit = null;
    // промокоды выключены (promo_enabled) — поля нет, пришедшее со старой страницы игнорируем
    if ($form['promo'] !== '' && promo_enabled()) {
        [$kit, $promoError] = promo_check($form['promo'], $ip);
        if ($promoError !== null) {
            return [$promoError, ['promo_bad' => true] + $form];
        }
        promo_remember($form['promo']);
    }
    $browser = $_COOKIE['bo_order'] ?? '';
    if (!is_string($browser) || !preg_match('/^[0-9a-f]{64}$/D', $browser)) {
        $browser = bin2hex(random_bytes(32));
    }
    $discount = $kit ? promo_discount() : 0;
    $amount = payment_amount() - $discount;
    // согласия проверены выше: заказ без трёх отметок не создаётся (п. 1.2 оферты)
    $db->prepare('INSERT INTO orders (email, name, amount, status, created_at, browser_hash, ip, promo_code, doctor_id, discount, bonus) VALUES (?, ?, ?, \'new\', ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$form['email'], $form['name'], $amount, time(), hash('sha256', $browser), $ip,
            $kit ? $kit['promo_code'] : null, $kit ? (int) $kit['id'] : null, $discount, $kit ? promo_bonus() : 0]);
    $id = (int) $db->lastInsertId();
    $c = payment_config();
    $money = ['value' => $amount . '.00', 'currency' => 'RUB'];
    $item = cut128('Доступ к видеогиду «' . content('site')['name'] . '»');
    $p = yookassa('POST', '/payments', [
        'amount' => $money,
        'capture' => true,
        'confirmation' => ['type' => 'redirect', 'return_url' => site()['domain'] . '/oplata/?zakaz=' . $id],
        'description' => cut128("Заказ №$id. $item"),
        'metadata' => ['order_id' => (string) $id],
        'receipt' => [
            'customer' => ['email' => $form['email']],
            'items' => [[
                'description' => $item, 'quantity' => 1, 'amount' => $money, 'vat_code' => (int) $c['vat_code'],
                'payment_subject' => $c['payment_subject'], 'payment_mode' => $c['payment_mode'],
            ]],
        ],
    ], bin2hex(random_bytes(16)));
    $url = $p['confirmation']['confirmation_url'] ?? '';
    if (!is_string($p['id'] ?? null) || !is_string($url) || !preg_match('~^https://\S+$~', $url)) {
        $db->prepare('UPDATE orders SET status = \'error\' WHERE id = ?')->execute([$id]);
        payment_log("заказ $id: платёж не создан");
        $support = content('footer')['email'];
        return ['Не удалось перейти к оплате. Попробуйте ещё раз через несколько минут' . ($support !== '' ? " или напишите на $support" : '') . '.', $form];
    }
    $db->prepare('UPDATE orders SET payment_id = ?, status = ? WHERE id = ?')->execute([$p['id'], (string) ($p['status'] ?? 'pending'), $id]);
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
    setcookie('bo_order', $browser, ['expires' => time() + 30 * 86400, 'path' => '/oplata/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    header('Location: ' . $url, true, 303);
    exit;
}

/** Сверить заказ с ЮKassa и открыть доступ. Возвращает статус платежа, 'mismatch' или null при ошибке API. */
function payment_sync(array $order): ?string
{
    $p = yookassa('GET', '/payments/' . rawurlencode($order['payment_id']));
    if ($p === null) {
        return null;
    }
    $ok = ($p['id'] ?? null) === $order['payment_id']
        && (string) ($p['metadata']['order_id'] ?? '') === (string) $order['id']
        && ($p['amount']['currency'] ?? null) === 'RUB'
        && payment_kopecks($p['amount']['value'] ?? null) === (int) $order['amount'] * 100;
    if (!$ok) {
        payment_log("заказ {$order['id']}: платёж {$order['payment_id']} не совпадает с заказом (сумма, валюта или metadata) — доступ не открыт");
        return 'mismatch';
    }
    $status = (string) ($p['status'] ?? '');
    if ($status === 'succeeded') {
        if (($p['paid'] ?? false) !== true) {
            payment_log("заказ {$order['id']}: succeeded без paid=true — доступ не открыт");
            return 'mismatch';
        }
        payment_grant($order);
    } elseif ($status === 'canceled') {
        payment_db()->prepare('UPDATE orders SET status = \'canceled\' WHERE id = ? AND status <> \'succeeded\'')->execute([$order['id']]);
    }
    return $status;
}

/** Пароль для письма: 10 знаков без похожих (0/O, 1/l/I) — его переписывают руками. */
function readable_password(): string
{
    $abc = 'abcdefghjkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $p = '';
    for ($i = 0; $i < 10; $i++) {
        $p .= $abc[random_int(0, strlen($abc) - 1)];
    }
    return $p;
}

/** Название сайта для письма: выделенная часть названия — бирюзовой, как в логотипе. */
function email_brand(): string
{
    $s = content('site');
    if ($s['logo_accent'] !== '' && preg_match('/^(.*)(' . preg_quote($s['logo_accent'], '/') . ')(.*)$/isu', $s['name'], $m)) {
        return e($m[1]) . '<span style="color:#127f80;">' . e($m[2]) . '</span>' . e($m[3]);
    }
    return e($s['name']);
}

/** Адрес входа для писем — текстом, без https://: ссылки на bestoncolog.ru Яндекс отклоняет как спам (554 5.7.1). */
function mail_login_address(): string
{
    return (parse_url(site()['domain'], PHP_URL_HOST) ?: 'bestoncolog.ru') . '/vhod';
}

/** Письмо с доступом. $kind: 'paid' — после оплаты ($password — новому клиенту, null — у клиента свой пароль),
 * 'reissue' — новый пароль из админки, 'doctor' — активирован код врача (бесплатный доступ, без чека).
 * Ни одной ссылки на сайт — ни в тексте, ни в HTML: с ними Яндекс не принимает письмо. false — не ушло. */
function access_mail(array $order, ?string $password, string $kind = 'paid'): bool
{
    $reissue = $kind === 'reissue';
    $doctor = $kind === 'doctor';
    $name = content('site')['name'];
    $support = content('footer')['email'];
    $address = mail_login_address();
    $body = 'Здравствуйте' . ($order['name'] !== '' ? ", {$order['name']}" : '') . "!\n\n"
        . match ($kind) {
            'reissue' => "Мы выдали вам новый пароль для входа в видеогид «{$name}». Прежний пароль больше не действует.\n\n",
            'doctor' => "Ваш код врача активирован: доступ к видеогиду «{$name}» открыт и действует бессрочно. Смотреть можно с " . DOCTOR_DEVICES . " устройств.\n\n",
            default => "Спасибо за покупку! Доступ к видеогиду «{$name}» открыт и действует бессрочно.\n\n",
        }
        . ($password !== null
            ? "Данные для входа в личный кабинет:\n\nАдрес входа: $address\nЛогин: {$order['email']}\nПароль: $password\n\n"
                . 'Сохраните это письмо. Сменить пароль можно на странице входа — «Забыли пароль?».'
            : "Входите в личный кабинет на странице $address — по почте {$order['email']} и своему паролю.\n\n"
                . 'Если не помните пароль, нажмите «Забыли пароль?» на странице входа.')
        . ($kind === 'paid' ? "\n\nКассовый чек придёт отдельным письмом от ЮKassa." : '')
        . ($support !== '' ? "\nЕсли что-то не получается, напишите нам: $support" : '') . "\n";
    $subject = match ($kind) {
        'reissue' => "Новый пароль для видеогида «{$name}»",
        'doctor' => "Доступ врача к видеогиду «{$name}»",
        default => "Доступ к видеогиду «{$name}» открыт",
    };
    return smtp_send($order['email'], $subject, $body, payment_email_html($order, $password, $kind));
}

/** HTML-письмо покупателю: бренд, карточка доступа с адресом входа, логином и паролем. Без ссылок на сайт — см. access_mail(). */
function payment_email_html(array $order, ?string $password, string $kind = 'paid'): string
{
    $reissue = $kind === 'reissue';
    $name = content('site')['name'];
    $support = content('footer')['email'];
    $address = e(mail_login_address());
    $row = static fn(string $label, string $value): string => '<tr><td style="padding:7px 0;width:96px;font-size:13px;color:#3d4f50;vertical-align:top;">'
        . $label . '</td><td style="padding:7px 0;font-size:15px;line-height:1.4;">' . $value . '</td></tr>';
    $rows = $row('Адрес входа', '<strong style="color:#127f80;">' . $address . '</strong>');
    $rows .= $row('Логин', '<strong>' . e($order['email']) . '</strong>');
    $rows .= $row('Пароль', $password !== null
        ? '<span style="display:inline-block;background-color:#dcf1ee;border-radius:8px;padding:4px 10px;font-family:\'Courier New\',Consolas,monospace;font-size:15px;font-weight:700;color:#073a3b;">' . e($password) . '</span>'
        : 'тот же, что у вас уже есть');
    $howto = $password !== null
        ? "Откройте в браузере <strong>{$address}</strong>, введите логин и пароль из этого письма."
        : "Откройте в браузере <strong>{$address}</strong> и войдите со своим паролем. Не помните его — нажмите там «Забыли пароль?».";
    $greeting = 'Здравствуйте' . ($order['name'] !== '' ? ', ' . e($order['name']) : '') . '!';
    $brand = email_brand();
    $nameEsc = e($name);
    $supportLine = $support !== '' ? ': <a href="mailto:' . e($support) . '" style="color:#127f80;">' . e($support) . '</a>' : '.';
    $preheader = $reissue ? 'Новый пароль для входа в кабинет — внутри письма.' : 'Доступ к видеогиду открыт — логин и пароль внутри письма.';
    $chip = match ($kind) { 'reissue' => 'Новый пароль', 'doctor' => 'Доступ врача', default => 'Доступ открыт' };
    $lead = match ($kind) {
        'reissue' => "Мы выдали вам новый пароль для входа в видеогид «{$nameEsc}». Прежний пароль больше не действует.",
        'doctor' => "Ваш код врача активирован: доступ к видеогиду «{$nameEsc}» открыт и действует бессрочно. Смотреть можно с " . DOCTOR_DEVICES . ' устройств.',
        default => "Спасибо за покупку! Доступ к видеогиду «{$nameEsc}» открыт и действует бессрочно.",
    };
    $keep = $password !== null ? '<p style="margin:0 0 10px;">Сохраните это письмо — данные понадобятся при каждом входе. Сменить пароль можно на странице входа — «Забыли пароль?».</p>' : '';
    $receipt = $kind === 'paid' ? '<p style="margin:0;">Кассовый чек придёт отдельным письмом от ЮKassa.</p>' : '';
    return <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>
<body style="margin:0;padding:0;background-color:#f1f9f9;">
<div style="display:none;max-height:0;overflow:hidden;">{$preheader}</div>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background-color:#f1f9f9;">
<tr><td align="center" style="padding:32px 12px;">
<!--[if mso]><table role="presentation" cellpadding="0" cellspacing="0" border="0" width="600"><tr><td><![endif]-->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="width:100%;max-width:600px;background-color:#ffffff;border:1px solid #dcf1ee;border-radius:20px;font-family:'Helvetica Neue',Helvetica,Arial,sans-serif;color:#122021;">
<tr><td style="padding:32px 32px 6px;">
<div style="font-size:23px;font-weight:700;letter-spacing:-0.2px;color:#122021;">{$brand}</div>
<div style="margin-top:8px;font-size:12px;font-weight:600;letter-spacing:1.2px;text-transform:uppercase;color:#127f80;">Видеогид онколога-маммолога</div>
</td></tr>
<tr><td style="padding:18px 32px 0;">
<span style="display:inline-block;padding:7px 14px;border-radius:999px;background-color:#dcf1ee;color:#073a3b;font-size:13px;font-weight:700;">{$chip}</span>
</td></tr>
<tr><td style="padding:18px 32px 0;font-size:16px;line-height:1.6;">
<p style="margin:0 0 14px;">{$greeting}</p>
<p style="margin:0 0 14px;">{$lead}</p>
</td></tr>
<tr><td style="padding:8px 32px 0;">
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background-color:#f7fcfc;border:1px solid #dcf1ee;border-radius:14px;">
<tr><td style="padding:18px 20px;">
<div style="font-size:11px;font-weight:700;letter-spacing:1px;text-transform:uppercase;color:#127f80;margin-bottom:10px;">Данные для входа в кабинет</div>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
{$rows}
</table>
</td></tr></table>
</td></tr>
<tr><td style="padding:18px 32px 0;font-size:15px;line-height:1.6;">
<p style="margin:0;">{$howto}</p>
</td></tr>
<tr><td style="padding:14px 32px 0;font-size:14px;line-height:1.6;color:#3d4f50;">
{$keep}
{$receipt}
</td></tr>
<tr><td style="padding:26px 32px 32px;">
<div style="border-top:1px solid #dcf1ee;padding-top:18px;font-size:13px;line-height:1.6;color:#3d4f50;">
Если что-то не получается — напишите нам{$supportLine}
</div>
</td></tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr></table>
</body>
</html>
HTML;
}

/** Оплата подтверждена: открыть доступ (ровно один раз на заказ) и отправить письмо. */
function payment_grant(array $order): void
{
    $db = payment_db();
    $db->beginTransaction();
    try {
        $q = $db->prepare('UPDATE orders SET status = \'succeeded\', paid_at = ? WHERE id = ? AND status <> \'succeeded\'');
        $q->execute([time(), $order['id']]);
        if ($q->rowCount() !== 1) { // уже обработан — второго клиента и письма не будет
            $db->commit();
            return;
        }
        $q = $db->prepare('SELECT * FROM clients WHERE login = ? OR (email <> \'\' AND email = ? COLLATE NOCASE) ORDER BY id LIMIT 1');
        $q->execute([$order['email'], $order['email']]);
        $client = $q->fetch();
        $q->closeCursor();
        $new = !$client;
        if ($new) {
            // пароль открытым текстом есть только в письме покупателю: в базе хэш, в лог не пишется
            $password = readable_password();
            $db->prepare('INSERT INTO clients (login, email, name, password_hash, access_until, created_at) VALUES (?, ?, ?, ?, 0, ?)')
                ->execute([$order['email'], $order['email'], $order['name'] !== '' ? $order['name'] : 'Участник', password_hash($password, PASSWORD_DEFAULT), time()]);
            $clientId = (int) $db->lastInsertId();
        } else {
            $clientId = (int) $client['id'];
            if (!client_has_access($client)) {
                $db->prepare('UPDATE clients SET access_until = 0 WHERE id = ?')->execute([$clientId]);
            }
        }
        $db->prepare('UPDATE orders SET client_id = ?, new_client = ? WHERE id = ?')->execute([$clientId, (int) $new, $order['id']]);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
    payment_log("заказ {$order['id']}: оплачен, доступ открыт клиенту $clientId" . ($new ? ' (новый)' : ''));
    // у клиента уже есть свой пароль — не меняем его, только напоминаем, как войти
    $mailed = access_mail($order, $new ? $password : null);
    if ($mailed) {
        $db->prepare('UPDATE orders SET mailed = 1 WHERE id = ?')->execute([$order['id']]);
    }
    sale_notify($order, $new, $mailed);
}

/** Письмо владельцу о продаже — на notify_email из payment-config.php (по умолчанию почта поддержки из подвала).
 * Только текст и без ссылок (см. access_mail). Пароля покупателя в нём нет. Не ушло — только запись в payments.log. */
function sale_notify(array $order, bool $new, bool $mailed): void
{
    $to = payment_config()['notify_email'] ?: content('footer')['email'];
    if ($to === '') {
        return;
    }
    $amount = number_format((int) $order['amount'], 0, '', ' ') . ' ₽';
    $total = (int) payment_db()->query('SELECT COALESCE(SUM(amount), 0) FROM orders WHERE status = \'succeeded\' AND refunded_at IS NULL')->fetchColumn();
    $count = (int) payment_db()->query('SELECT COUNT(*) FROM orders WHERE status = \'succeeded\' AND refunded_at IS NULL')->fetchColumn();
    $body = "Новая оплата доступа к видеогиду.\n\n"
        . "Заказ: №{$order['id']}\n"
        . "Сумма: $amount" . (payment_test_mode() ? ' (тестовый магазин, деньги ненастоящие)' : '') . "\n"
        . (($order['promo_code'] ?? null) !== null ? "Промокод: {$order['promo_code']} — комплект №{$order['doctor_id']}, скидка {$order['discount']} ₽, бонус врачу {$order['bonus']} ₽\n" : '')
        . "Покупатель: {$order['email']}" . ($order['name'] !== '' ? " ({$order['name']})" : '') . "\n"
        . 'Аккаунт: ' . ($new ? 'новый, логин и пароль отправлены покупателю' : 'уже был, пароль не менялся') . "\n"
        . 'Письмо покупателю: ' . ($mailed ? 'ушло' : 'НЕ УШЛО — выдайте пароль в админке, вкладка «Покупатели»') . "\n"
        . "Платёж в ЮKassa: {$order['payment_id']}\n\n"
        . "Всего оплат: $count на " . number_format($total, 0, '', ' ') . " ₽.\n"
        . 'Админка: ' . (parse_url(site()['domain'], PHP_URL_HOST) ?: 'bestoncolog.ru') . "/admin/pokupateli\n";
    smtp_send($to, ($mailed ? '' : '[письмо покупателю не ушло] ') . "Оплата $amount — {$order['email']}", $body);
}

// ---------- Возврат денег покупателю (админка, «Покупатели» → «Заказы») ----------
// Возвращается оплаченное минус комиссия ЮKassa, фактически удержанная с этого платежа (income_amount платежа):
// по п. 11.3 оферты. Комиссия при возврате ЮKassa не возвращает. Частичный возврат — с чеком возврата (receipt), полный — без.
// Статус заказа остаётся succeeded: иначе повторное уведомление ЮKassa об оплате снова открыло бы доступ (payment_grant).

/** Расчёт возврата по живым данным ЮKassa: [['paid', 'income', 'fee'] в копейках, null] или [null, ошибка]. */
function refund_preview(array $order): array
{
    if ($order['status'] !== 'succeeded' || $order['payment_id'] === null) {
        return [null, 'Заказ не оплачен — возвращать нечего.'];
    }
    if ($order['refunded_at'] !== null) {
        return [null, 'По этому заказу деньги уже возвращены.'];
    }
    $p = yookassa('GET', '/payments/' . rawurlencode($order['payment_id']));
    if ($p === null) {
        return [null, 'ЮKassa не ответила. Попробуйте через минуту.'];
    }
    $paid = payment_kopecks($p['amount']['value'] ?? null);
    $income = payment_kopecks($p['income_amount']['value'] ?? null);
    if (($p['id'] ?? null) !== $order['payment_id'] || ($p['status'] ?? '') !== 'succeeded' || $paid !== (int) $order['amount'] * 100 || $income < 0 || $income > $paid) {
        return [null, 'Платёж в ЮKassa не совпадает с заказом — проверьте его в кабинете ЮKassa.'];
    }
    if (($p['refundable'] ?? true) !== true) {
        return [null, 'ЮKassa не разрешает возврат по этому платежу — проверьте его в кабинете ЮKassa.'];
    }
    if (payment_kopecks($p['refunded_amount']['value'] ?? '0.00') > 0) {
        return [null, 'По этому платежу в ЮKassa уже был возврат — проверьте его в кабинете ЮKassa.'];
    }
    if ($income < 100) {
        return [null, 'После комиссии к возврату меньше 1 ₽ — ЮKassa такой возврат не примет.'];
    }
    return [['paid' => $paid, 'income' => $income, 'fee' => $paid - $income], null];
}

/** Вернуть деньги: $expect — сумма из расчёта, который видел админ (защита от изменившихся данных).
 * Сообщение для админки; второй элемент — true, если деньги возвращены или возврат принят ЮKassa в обработку. */
function refund_order(int $id, int $expect): array
{
    $db = payment_db();
    $q = $db->prepare('SELECT * FROM orders WHERE id = ?');
    $q->execute([$id]);
    $order = $q->fetch();
    if (!$order) {
        return ['Заказ не найден.', false];
    }
    if ($order['refunded_at'] !== null) {
        return ['По этому заказу деньги уже возвращены.', false];
    }
    // возврат уже создан в ЮKassa и ждёт обработки — только сверить статус
    if ($order['refund_status'] === 'pending' && $order['refund_id'] !== null) {
        $status = refund_check($order);
        return [refund_status_text($id, $status), $status === 'succeeded'];
    }
    // запрос ушёл, а ответа не было — повторяем с тем же ключом: ЮKassa вернёт тот же возврат, второго не будет
    $retry = $order['refund_status'] === 'pending' && $order['refund_key'] !== null;
    if ($retry) {
        // ключ идемпотентности ЮKassa помнит сутки: позже повтор стал бы новым запросом — сначала убедиться, что возврата не было
        $p = yookassa('GET', '/payments/' . rawurlencode($order['payment_id']));
        if ($p === null) {
            return ['ЮKassa не ответила. Попробуйте через минуту — второго возврата не будет.', false];
        }
        if (payment_kopecks($p['refunded_amount']['value'] ?? '0.00') > 0) {
            refund_done($order, (string) ($order['refund_id'] ?? ''), 'succeeded');
            return ["Заказ №$id: возврат уже прошёл в ЮKassa — отмечен на сайте, доступ закрыт.", true];
        }
    } else {
        [$calc, $error] = refund_preview($order);
        if ($error !== null) {
            return [$error, false];
        }
        if ($calc['income'] !== $expect) {
            return ['Сумма к возврату изменилась — откройте возврат заново и проверьте её.', false];
        }
        // один возврат на заказ: второй клик или вторая вкладка сюда не пройдут
        $key = bin2hex(random_bytes(16));
        $lock = $db->prepare('UPDATE orders SET refund_status = \'pending\', refund_key = ?, refund_id = NULL, refund_kopecks = ? WHERE id = ? AND refunded_at IS NULL AND (refund_status IS NULL OR refund_status = \'canceled\')');
        $lock->execute([$key, $calc['income'], $id]);
        if ($lock->rowCount() !== 1) {
            return ['Возврат по этому заказу уже запущен — обновите страницу.', false];
        }
        $order['refund_key'] = $key;
        $order['refund_kopecks'] = $calc['income'];
    }
    $kopecks = (int) $order['refund_kopecks'];
    $money = ['value' => sprintf('%d.%02d', intdiv($kopecks, 100), $kopecks % 100), 'currency' => 'RUB'];
    $body = ['payment_id' => $order['payment_id'], 'amount' => $money, 'description' => cut128("Возврат по заказу №$id")];
    if ($kopecks < (int) $order['amount'] * 100) { // частичный возврат — чек возврата на эту сумму (54-ФЗ)
        $c = payment_config();
        $body['receipt'] = ['customer' => ['email' => $order['email']], 'items' => [[
            'description' => cut128('Доступ к видеогиду «' . content('site')['name'] . '»'), 'quantity' => 1, 'amount' => $money,
            'vat_code' => (int) $c['vat_code'], 'payment_subject' => $c['payment_subject'], 'payment_mode' => $c['payment_mode'],
        ]]];
    }
    $r = yookassa('POST', '/refunds', $body, $order['refund_key']);
    if ($r === null) {
        $code = yookassa_status();
        if ($code >= 400 && $code < 500) { // ЮKassa отвергла запрос (неверный чек, платёж нельзя вернуть): повтор не поможет — снять блокировку
            $db->prepare('UPDATE orders SET refund_status = \'canceled\' WHERE id = ?')->execute([$id]);
            return ["ЮKassa отклонила запрос на возврат (HTTP $code) — подробности в payments.log. Доступ и бонус не тронуты.", false];
        }
        payment_log("заказ $id: возврат не создан, ответа ЮKassa нет — можно повторить");
        return ['ЮKassa не ответила. Нажмите «Повторить возврат» — второго возврата не будет.', false];
    }
    $status = (string) ($r['status'] ?? '');
    $refundId = (string) ($r['id'] ?? '');
    if ($status === 'canceled') {
        $db->prepare('UPDATE orders SET refund_status = \'canceled\', refund_id = ? WHERE id = ?')->execute([$refundId, $id]);
        $reason = (string) ($r['cancellation_details']['reason'] ?? '');
        payment_log("заказ $id: ЮKassa отклонила возврат ($reason)");
        return ['ЮKassa отклонила возврат' . ($reason !== '' ? " ($reason)" : '') . ($reason === 'insufficient_funds' ? ': на балансе магазина не хватает денег.' : '.') . ' Доступ и бонус не тронуты.', false];
    }
    if ($status === 'pending') {
        // деньги ещё не ушли: доступ и бонус не трогаем, итог придёт уведомлением refund.* или сверкой из админки
        $db->prepare('UPDATE orders SET refund_id = ? WHERE id = ?')->execute([$refundId, $id]);
        payment_log("заказ $id: возврат $refundId принят ЮKassa в обработку");
        return [refund_status_text($id, 'pending'), true];
    }
    if ($status !== 'succeeded') {
        payment_log("заказ $id: непонятный ответ на возврат: " . substr(json_encode($r), 0, 300));
        return ['Непонятный ответ ЮKassa — проверьте возврат в кабинете ЮKassa.', false];
    }
    $closed = refund_done($order, $refundId, 'succeeded');
    return ["Заказ №$id: возвращено " . rub_kopecks($kopecks) . '.'
        . ($closed ? ' Доступ покупателя закрыт.' : ' Доступ не закрыт: у покупателя есть другие оплаты или это врач.')
        . ($order['doctor_id'] !== null ? " Бонус врача по комплекту №{$order['doctor_id']} снят." : ''), true];
}

/** Деньги вернулись: отметить заказ (бонус врача снимается — doctor_balances не считает заказы с refunded_at), закрыть доступ,
 * если других оплат нет и это не врач. $kopecks = 0 — взять из заказа. Возвращает true, если доступ закрыт. */
function refund_done(array $order, string $refundId, string $status, int $kopecks = 0): bool
{
    $db = payment_db();
    $db->beginTransaction();
    // сумма: из ответа ЮKassa ($kopecks > 0) или та, что записана при запуске возврата (PDO шлёт числа строками — сравнение в PHP)
    $q = $db->prepare('UPDATE orders SET refund_status = ?, refund_id = COALESCE(NULLIF(?, \'\'), refund_id), refund_kopecks = COALESCE(?, refund_kopecks), refunded_at = ? WHERE id = ? AND refunded_at IS NULL');
    $q->execute([$status, $refundId, $kopecks > 0 ? $kopecks : null, time(), $order['id']]);
    if ($q->rowCount() !== 1) { // уже отмечен соседним запросом (уведомление и кнопка одновременно)
        $db->rollBack();
        return false;
    }
    $closed = false;
    if ($order['client_id'] !== null) {
        $q = $db->prepare('SELECT COUNT(*) FROM orders WHERE client_id = ? AND id <> ? AND status = \'succeeded\' AND refunded_at IS NULL');
        $q->execute([$order['client_id'], $order['id']]);
        if (!$q->fetchColumn() && !doctor_of_client((int) $order['client_id'])) {
            client_set_access((int) $order['client_id'], false);
            $closed = true;
        }
    }
    $db->commit();
    $q = $db->prepare('SELECT refund_kopecks FROM orders WHERE id = ?');
    $q->execute([$order['id']]);
    payment_log("заказ {$order['id']}: возврат " . rub_kopecks((int) $q->fetchColumn()) . " ($status)" . ($closed ? ', доступ закрыт' : '')
        . ($order['doctor_id'] !== null ? ", бонус врача (комплект №{$order['doctor_id']}) снят" : ''));
    return $closed;
}

/** Сверить возврат в обработке с ЮKassa: succeeded — отметить, canceled — снять блокировку. Возвращает статус или null (нет ответа). */
function refund_check(array $order): ?string
{
    $r = yookassa('GET', '/refunds/' . rawurlencode((string) $order['refund_id']));
    if ($r === null || ($r['payment_id'] ?? null) !== $order['payment_id']) {
        return null;
    }
    $status = (string) ($r['status'] ?? '');
    if ($status === 'succeeded') {
        refund_done($order, (string) $r['id'], 'succeeded', payment_kopecks($r['amount']['value'] ?? null));
    } elseif ($status === 'canceled') {
        payment_db()->prepare('UPDATE orders SET refund_status = \'canceled\' WHERE id = ? AND refunded_at IS NULL')->execute([$order['id']]);
        payment_log("заказ {$order['id']}: ЮKassa отменила возврат (" . ($r['cancellation_details']['reason'] ?? '') . ')');
    }
    return $status;
}

function refund_status_text(int $id, ?string $status): string
{
    return match ($status) {
        'succeeded' => "Заказ №$id: возврат прошёл — доступ закрыт, бонус врача снят.",
        'canceled' => "Заказ №$id: ЮKassa отменила возврат — доступ и бонус не тронуты, возврат можно сделать заново.",
        'pending' => "Заказ №$id: ЮKassa приняла возврат и обрабатывает его. Доступ закроется, когда деньги уйдут — сайт узнает об этом сам.",
        default => "Заказ №$id: ЮKassa не ответила — проверьте позже.",
    };
}

/** Уведомление ЮKassa о возврате (refund.succeeded / refund.canceled) — в том числе сделанном в кабинете ЮKassa:
 * статус берём только из GET /refunds/{id}. Возврат по заказу, который сайт не запускал, тоже отмечается — иначе бонус врача остался бы. */
function refund_webhook(string $refundId): int
{
    $r = yookassa('GET', '/refunds/' . rawurlencode($refundId));
    if ($r === null) {
        return 500;
    }
    $q = payment_db()->prepare('SELECT * FROM orders WHERE payment_id = ?');
    $q->execute([(string) ($r['payment_id'] ?? '')]);
    $order = $q->fetch();
    if (!$order || $order['refunded_at'] !== null) {
        return 200;
    }
    if (($r['status'] ?? '') === 'succeeded') {
        refund_done($order, $refundId, 'succeeded', payment_kopecks($r['amount']['value'] ?? null));
    } elseif (($r['status'] ?? '') === 'canceled' && $order['refund_status'] === 'pending' && $order['refund_id'] === $refundId) {
        payment_db()->prepare('UPDATE orders SET refund_status = \'canceled\' WHERE id = ? AND refunded_at IS NULL')->execute([$order['id']]);
    }
    return 200;
}

/** «4 825,50 ₽» из копеек; без копеек — «5 000 ₽». */
function rub_kopecks(int $kopecks): string
{
    return $kopecks % 100 ? number_format($kopecks / 100, 2, ',', "\u{A0}") . "\u{A0}₽" : rub(intdiv($kopecks, 100));
}

/** Обработчик /oplata/uvedomlenie/ — уведомления ЮKassa. 200 — обработано, 500 — пусть ЮKassa повторит. */
function payment_webhook(): never
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit;
    }
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (payment_config()['webhook_check_ip'] && !ip_in_cidrs($ip, YOOKASSA_IPS)) {
        payment_log("уведомление с чужого IP $ip отклонено");
        http_response_code(403);
        exit;
    }
    $body = json_decode((string) file_get_contents('php://input', false, null, 0, 65536), true);
    $id = $body['object']['id'] ?? null;
    if (!is_string($id) || !preg_match('/^[\w-]{1,64}$/D', $id)) {
        http_response_code(400);
        exit;
    }
    // возвраты: refund.succeeded / refund.canceled — у них object — возврат, а не платёж
    if (str_starts_with((string) ($body['event'] ?? ''), 'refund.')) {
        http_response_code(refund_webhook($id));
        exit;
    }
    $q = payment_db()->prepare('SELECT * FROM orders WHERE payment_id = ?');
    $q->execute([$id]);
    $order = $q->fetch();
    if (!$order) {
        payment_log("уведомление о платеже $id: заказа нет"); // например, возврат или чужой платёж — повтор не поможет
        exit;
    }
    if ($order['status'] !== 'succeeded' && payment_sync($order) === null) {
        http_response_code(500);
    }
    exit;
}

/** Заказ для страницы возврата — только браузеру, который его создал (cookie bo_order). */
function payment_order_for_browser(int $id): ?array
{
    $browser = $_COOKIE['bo_order'] ?? '';
    if (!is_string($browser) || !preg_match('/^[0-9a-f]{64}$/D', $browser)) {
        return null;
    }
    $q = payment_db()->prepare('SELECT * FROM orders WHERE id = ? AND browser_hash = ?');
    $q->execute([$id, hash('sha256', $browser)]);
    return $q->fetch() ?: null;
}

/** Одноразовая ссылка задания пароля: возвращает токен, в базе — только хэш. */
function password_token(int $clientId): string
{
    $db = payment_db();
    $db->prepare('DELETE FROM password_tokens WHERE expires < ?')->execute([time()]);
    $token = bin2hex(random_bytes(32));
    $db->prepare('INSERT INTO password_tokens (token_hash, client_id, expires) VALUES (?, ?, ?)')
        ->execute([hash('sha256', $token), $clientId, time() + PASSWORD_LINK_TTL]);
    return $token;
}

function password_token_client(string $token): ?array
{
    if (!preg_match('/^[0-9a-f]{64}$/D', $token)) {
        return null;
    }
    $q = payment_db()->prepare('SELECT c.* FROM password_tokens t JOIN clients c ON c.id = t.client_id WHERE t.token_hash = ? AND t.expires > ?');
    $q->execute([hash('sha256', $token), time()]);
    return $q->fetch() ?: null;
}

/** Задать пароль по ссылке и сразу войти: null — успех (cookie поставлена), иначе текст ошибки. */
function password_reset(string $token, string $password, string $repeat): ?string
{
    if (strlen($password) < 8 || strlen($password) > 200) {
        return 'Пароль — от 8 символов.';
    }
    if ($password !== $repeat) {
        return 'Пароли не совпадают.';
    }
    $client = password_token_client($token);
    $db = payment_db();
    $db->beginTransaction();
    $q = $db->prepare('DELETE FROM password_tokens WHERE token_hash = ? AND expires > ?');
    $q->execute([hash('sha256', $token), time()]);
    if (!$client || $q->rowCount() !== 1) { // ссылка одноразовая: второй запрос с тем же токеном сюда не пройдёт
        $db->rollBack();
        return 'Ссылка устарела или уже использована.';
    }
    $id = $client['id'];
    $db->prepare('UPDATE clients SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
    // остальные ссылки и входы на других устройствах больше не действуют; кнопка на странице оплаты — тоже
    $db->prepare('DELETE FROM password_tokens WHERE client_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM client_tokens WHERE client_id = ?')->execute([$id]);
    $db->prepare('UPDATE orders SET new_client = 0 WHERE client_id = ?')->execute([$id]);
    $db->commit();
    client_login($client['login'], $password); // не вошёл (лимит попыток) — кабинет отправит на /vhod/, пароль уже задан
    return null;
}

/** «Забыли пароль?»: письмо со ссылкой, если почта есть в базе. Ответ всегда одинаковый — не раскрываем, есть ли аккаунт. */
function password_forgot(string $email, string $ip): void
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return;
    }
    $db = payment_db();
    $db->prepare('DELETE FROM password_requests WHERE at < ?')->execute([time() - 3600]);
    $q = $db->prepare('SELECT COUNT(*) FROM password_requests WHERE ip = ? OR email = ? COLLATE NOCASE');
    $q->execute([$ip, $email]);
    if ($q->fetchColumn() >= PASSWORD_MAIL_LIMIT) {
        return;
    }
    $db->prepare('INSERT INTO password_requests (ip, email, at) VALUES (?, ?, ?)')->execute([$ip, $email, time()]);
    $q = $db->prepare('SELECT id, email FROM clients WHERE email <> \'\' AND email = ? COLLATE NOCASE ORDER BY id LIMIT 1');
    $q->execute([$email]);
    $client = $q->fetch();
    if (!$client) {
        return;
    }
    $name = content('site')['name'];
    $support = content('footer')['email'];
    // адрес без https:// — со ссылкой на сайт Яндекс не принимает письмо (см. access_mail); почтовики сами делают его кликабельным
    smtp_send($client['email'], "Новый пароль для «{$name}»", "Здравствуйте!\n\nЧтобы задать новый пароль для входа на сайт «{$name}», откройте в браузере адрес (он действует 7 дней и срабатывает один раз):\n"
        . (parse_url(site()['domain'], PHP_URL_HOST) ?: 'bestoncolog.ru') . '/parol/?t=' . password_token((int) $client['id'])
        . "\n\nЕсли вы не запрашивали новый пароль, просто удалите это письмо — старый пароль продолжит работать."
        . ($support !== '' ? "\nВопросы: $support" : '') . "\n");
}

/** Письмо через SMTP (ssl — порт 465, tls — STARTTLS на 587) с AUTH LOGIN. $html — красивая версия рядом с текстовой. false — не настроено или ошибка (в payments.log). */
function smtp_send(string $to, string $subject, string $text, ?string $html = null): bool
{
    $c = payment_config()['smtp'];
    if ($c['host'] === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        payment_log('письмо не отправлено: ' . ($c['host'] === '' ? 'SMTP не настроен' : 'неверный адрес'));
        return false;
    }
    // пароль ящика открытым текстом — только на свой компьютер (локальный тест)
    if (!in_array($c['secure'], ['ssl', 'tls'], true) && $c['host'] !== '127.0.0.1') {
        payment_log('письмо не отправлено: smtp.secure должен быть ssl или tls');
        return false;
    }
    $from = $c['from'] !== '' ? $c['from'] : $c['user'];
    // «Ответить» в письме — на почту поддержки из подвала, если письма уходят с другого ящика
    $replyTo = content('footer')['email'];
    $replyTo = filter_var($replyTo, FILTER_VALIDATE_EMAIL) && strcasecmp($replyTo, $from) !== 0 ? "\r\nReply-To: <$replyTo>" : '';
    $context = stream_context_create(['ssl' => ['peer_name' => $c['host'], 'verify_peer' => true, 'verify_peer_name' => true]]);
    $s = @stream_socket_client(($c['secure'] === 'ssl' ? 'ssl://' : 'tcp://') . $c['host'] . ':' . $c['port'], $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $context);
    if (!$s) {
        payment_log("SMTP: нет соединения с {$c['host']}:{$c['port']} — $errstr");
        return false;
    }
    stream_set_timeout($s, 20);
    $say = function (?string $line, int $expect) use ($s): void {
        if ($line !== null) {
            fwrite($s, $line . "\r\n");
        }
        $reply = '';
        while (($l = fgets($s, 1024)) !== false) {
            $reply .= $l;
            if (strlen($l) < 4 || $l[3] !== '-') {
                break;
            }
        }
        if ((int) substr($reply, 0, 3) !== $expect) {
            throw new RuntimeException(trim($reply) ?: 'нет ответа');
        }
    };
    $b = static fn(string $s): string => '=?UTF-8?B?' . base64_encode($s) . '?=';
    try {
        $say(null, 220);
        $say('EHLO ' . (parse_url(site()['domain'], PHP_URL_HOST) ?: 'localhost'), 250);
        if ($c['secure'] === 'tls') {
            $say('STARTTLS', 220);
            if (!stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('STARTTLS не удался');
            }
            $say('EHLO ' . (parse_url(site()['domain'], PHP_URL_HOST) ?: 'localhost'), 250);
        }
        if ($c['user'] !== '') {
            $say('AUTH LOGIN', 334);
            $say(base64_encode($c['user']), 334);
            $say(base64_encode($c['pass']), 235);
        }
        $say("MAIL FROM:<$from>", 250);
        $say("RCPT TO:<$to>", 250);
        $say('DATA', 354);
        // тело в base64: строки не начинаются с точки, кириллица доходит без перекодировок
        $boundary = 'bo-' . bin2hex(random_bytes(8));
        $payload = $html === null
            ? "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . rtrim(chunk_split(base64_encode($text), 76, "\r\n"))
            : "Content-Type: multipart/alternative; boundary=\"$boundary\"\r\n\r\n"
                . "--$boundary\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . rtrim(chunk_split(base64_encode($text), 76, "\r\n")) . "\r\n"
                . "--$boundary\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
                . rtrim(chunk_split(base64_encode($html), 76, "\r\n")) . "\r\n--$boundary--";
        $say('From: ' . $b($c['from_name']) . " <$from>$replyTo\r\nTo: <$to>\r\nSubject: " . $b($subject) . "\r\nDate: " . date('r')
            // Message-ID — от домена отправителя: чужой домен рядом с From антиспам считает признаком подделки
            . "\r\nMessage-ID: <" . bin2hex(random_bytes(12)) . '@' . (substr(strrchr($from, '@'), 1) ?: 'localhost') . ">\r\nMIME-Version: 1.0\r\n"
            . $payload . "\r\n.", 250);
        fwrite($s, "QUIT\r\n");
        return true;
    } catch (RuntimeException $error) {
        payment_log('SMTP: ' . $error->getMessage());
        return false;
    } finally {
        fclose($s);
    }
}

function ip_in_cidrs(string $ip, array $cidrs): bool
{
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return false;
    }
    foreach ($cidrs as $cidr) {
        [$net, $bits] = explode('/', $cidr);
        $net = inet_pton($net);
        if (strlen($net) !== strlen($bin)) {
            continue;
        }
        $bytes = intdiv((int) $bits, 8);
        $mask = (0xFF << (8 - (int) $bits % 8)) & 0xFF;
        if (substr($bin, 0, $bytes) === substr($net, 0, $bytes) && ($bytes === strlen($bin) || ((ord($bin[$bytes]) ^ ord($net[$bytes])) & $mask) === 0)) {
            return true;
        }
    }
    return false;
}
