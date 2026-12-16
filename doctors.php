<?php
// Врачи: комплекты кодов для визиток. Комплект = код врача (№1, бесплатный доступ) + промокод для пациенток (№2), у каждого свой QR.
// Комплекты выпускаются партиями заранее, без данных врача: визитки печатаются с запасом, ФИО и контакты вписываются потом.
// Коды — 4 цифры 1000–9999 (с ведущим нулём Excel обрезал бы код). Оба вида — в одном пространстве:
// промокод никогда не совпадёт с кодом врача. На публичных страницах врачи не упоминаются — только в админке.

const DOCTOR_KITS_MAX = 500; // комплектов за один выпуск

function doctor_db(): PDO
{
    static $ready = false;
    $db = db();
    if (!$ready) {
        // client_id — аккаунт врача после активации кода №1; ended_at — сотрудничество завершено
        $db->exec('CREATE TABLE IF NOT EXISTS doctors (id INTEGER PRIMARY KEY AUTOINCREMENT, access_code TEXT NOT NULL UNIQUE, promo_code TEXT NOT NULL UNIQUE, name TEXT NOT NULL DEFAULT \'\', email TEXT NOT NULL DEFAULT \'\', phone TEXT NOT NULL DEFAULT \'\', note TEXT NOT NULL DEFAULT \'\', client_id INTEGER, created_at INTEGER NOT NULL, ended_at INTEGER)');
        // неверные промокоды с IP за последний час — против перебора
        $db->exec('CREATE TABLE IF NOT EXISTS promo_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL)');
        $ready = true;
    }
    return $db;
}

/** Код годится: не 1111 и не подряд (1234, 4321) — такие вводят наугад. */
function doctor_code_ok(string $code): bool
{
    $d = array_map('intval', str_split($code));
    $steps = array_unique([$d[1] - $d[0], $d[2] - $d[1], $d[3] - $d[2]]);
    return count($steps) > 1 || !in_array($steps[0], [-1, 0, 1], true);
}

/** Выпустить $n комплектов. Возвращает [первый №, последний №] или null — свободных кодов не хватает. */
function doctor_kits_create(int $n): ?array
{
    $db = doctor_db();
    $db->beginTransaction();
    $used = [];
    foreach ($db->query('SELECT access_code, promo_code FROM doctors') as $row) {
        $used[$row['access_code']] = $used[$row['promo_code']] = true;
    }
    $pool = array_values(array_filter(array_map('strval', range(1000, 9999)), fn($c) => !isset($used[$c]) && doctor_code_ok($c)));
    if (count($pool) < 2 * $n) {
        $db->rollBack();
        return null;
    }
    $pool = (new Random\Randomizer())->shuffleArray($pool); // криптостойкий генератор: коды не угадать по соседним
    $insert = $db->prepare('INSERT INTO doctors (access_code, promo_code, created_at) VALUES (?, ?, ?)');
    $ids = [];
    for ($i = 0; $i < $n; $i++) {
        $insert->execute([$pool[2 * $i], $pool[2 * $i + 1], time()]);
        $ids[] = (int) $db->lastInsertId();
    }
    $db->commit();
    return [$ids[0], end($ids)];
}

/** Комплекты по номерам (все или с № по №), по порядку. */
function doctor_kits(int $from = 1, int $to = PHP_INT_MAX): array
{
    $q = doctor_db()->prepare('SELECT * FROM doctors WHERE id BETWEEN ? AND ? ORDER BY id');
    $q->execute([$from, $to]);
    return $q->fetchAll();
}

/** Данные врача из админки. null — сохранено, иначе текст ошибки. */
function doctor_save(int $id, array $post): ?string
{
    $data = [
        'name' => clean_text($post['name'] ?? '', 120, false),
        'email' => clean_text($post['email'] ?? '', 254, false),
        'phone' => clean_text($post['phone'] ?? '', 40, false),
        'note' => clean_text($post['note'] ?? '', 500, true),
    ];
    if (in_array(null, $data, true)) {
        return 'Слишком длинный текст в одном из полей.';
    }
    if ($data['email'] !== '' && !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
        return 'Почта указана неверно, например ivanova@mail.ru.';
    }
    $q = doctor_db()->prepare('UPDATE doctors SET name = ?, email = ?, phone = ?, note = ? WHERE id = ?');
    $q->execute([...array_values($data), $id]);
    return $q->rowCount() === 1 ? null : 'Комплект не найден.';
}

/** Ссылки для QR: на визитке врача — его вход, на визитках пациенток — главная сайта с зашитым промокодом. Печатаются — не менять. */
function doctor_links(array $kit): array
{
    $domain = site()['domain'];
    return ['doctor' => "$domain/vrach/?k={$kit['access_code']}", 'patient' => "$domain/?s={$kit['promo_code']}"];
}

/** Состояние комплекта для админки. */
function doctor_status(array $kit): string
{
    return match (true) {
        $kit['ended_at'] !== null => 'сотрудничество завершено',
        $kit['client_id'] !== null => 'доступ активирован',
        $kit['name'] !== '' => 'выдан врачу',
        default => 'свободен',
    };
}

// ---------- Промокод для пациенток (код №2) ----------
// QR на визитке ведёт на /?s=код: код запоминается в cookie bo_promo, адрес очищается — пациентка видит обычную главную,
// а на оплате промокод уже стоит в поле. Ввести код можно и руками. Скидка и бонус — суммы из вкладки «Цена».
// Неверные промокоды считаются: 10 за час с одного IP — дальше отказ, чтобы коды не перебирали.

const PROMO_COOKIE = 'bo_promo';
const PROMO_COOKIE_DAYS = 90;
const PROMO_FAIL_LIMIT = 10;
const PROMO_LIMIT_ERROR = 'Слишком много попыток ввести промокод. Попробуйте через час.';

/** Скидка по промокоду в рублях; 0 — промокоды выключены (скидка не меньше цены или поле заполнено неверно). */
function promo_discount(): int
{
    $d = content('promo')['discount'];
    $price = payment_amount();
    return preg_match('/^[1-9]\d{0,6}$/D', $d) && $price !== null && (int) $d < $price ? (int) $d : 0;
}

/** Промокоды показываются (надпись у цены, поле на оплате): скидка задана и есть хотя бы один действующий комплект —
 * до выпуска визиток пациенткам негде взять код, обещать скидку рано. */
function promo_enabled(): bool
{
    static $on;
    return $on ??= promo_discount() > 0 && doctor_db()->query('SELECT 1 FROM doctors WHERE ended_at IS NULL LIMIT 1')->fetchColumn() !== false;
}

function promo_bonus(): int
{
    $b = content('promo')['bonus'];
    return preg_match('/^[1-9]\d{0,6}$/D', $b) ? (int) $b : 0;
}

/** «5 000 ₽» с неразрывными пробелами. */
function rub(int $amount): string
{
    return number_format($amount, 0, '', "\u{A0}") . "\u{A0}₽";
}

/** Действующий комплект по промокоду (сотрудничество не завершено) или null. Пробелы и прочее, кроме цифр, отбрасываются.
 * Включены ли промокоды (скидка в админке), здесь не проверяется — это решают promo_check() и promo_current(). */
function promo_kit(string $code): ?array
{
    $code = preg_replace('/\D+/', '', $code);
    if (!preg_match('/^\d{4}$/D', $code)) {
        return null;
    }
    $q = doctor_db()->prepare('SELECT * FROM doctors WHERE promo_code = ? AND ended_at IS NULL');
    $q->execute([$code]);
    return $q->fetch() ?: null;
}

/** Поиск промокода с защитой от перебора: [комплект, null] или [null, текст ошибки].
 * Неверные попытки считаются по IP — с формы, из ссылки QR и из cookie: после PROMO_FAIL_LIMIT за час отказ даже для верного. */
function promo_lookup(string $code, string $ip): array
{
    $db = doctor_db();
    $db->prepare('DELETE FROM promo_attempts WHERE at < ?')->execute([time() - 3600]);
    $q = $db->prepare('SELECT COUNT(*) FROM promo_attempts WHERE ip = ?');
    $q->execute([$ip]);
    if ($q->fetchColumn() >= PROMO_FAIL_LIMIT) {
        return [null, PROMO_LIMIT_ERROR];
    }
    $kit = promo_kit($code);
    if (!$kit) {
        $db->prepare('INSERT INTO promo_attempts (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
        return [null, 'Такого промокода нет. Проверьте цифры на визитке или оплатите без промокода.'];
    }
    return [$kit, null];
}

/** Промокод с формы оплаты: то же, что promo_lookup(), но при выключенных промокодах (promo_enabled) — отказ без учёта попытки. */
function promo_check(string $code, string $ip): array
{
    return promo_enabled() ? promo_lookup($code, $ip) : [null, 'Промокоды сейчас не действуют. Оплатите без промокода.'];
}

/** Промокод из cookie для поля на оплате, если он ещё действует, иначе ''.
 * Недействующий (сотрудничество завершено, подделка) — cookie стирается. Промокоды выключены — cookie не трогаем: включат — код снова подставится. */
function promo_current(): string
{
    $code = $_COOKIE[PROMO_COOKIE] ?? '';
    if (!is_string($code) || $code === '' || !promo_enabled()) {
        return '';
    }
    [$kit, $error] = promo_lookup($code, $_SERVER['REMOTE_ADDR'] ?? '');
    if (!$kit && $error !== PROMO_LIMIT_ERROR) { // лимит — не повод стирать, возможно, верный код
        promo_forget();
    }
    return $kit ? $kit['promo_code'] : '';
}

function promo_remember(string $code): void
{
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
    setcookie(PROMO_COOKIE, $code, ['expires' => time() + PROMO_COOKIE_DAYS * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    $_COOKIE[PROMO_COOKIE] = $code;
}

function promo_forget(): void
{
    if (!headers_sent()) {
        $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
        setcookie(PROMO_COOKIE, '', ['expires' => time() - 3600, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    }
    unset($_COOKIE[PROMO_COOKIE]);
}

/** Адрес из QR (?s=код): запомнить действующий промокод (даже если промокоды временно выключены) и убрать его из адреса. */
function promo_from_link(string $url): void
{
    $code = $_GET['s'] ?? null;
    if (is_string($code)) {
        [$kit] = promo_lookup($code, $_SERVER['REMOTE_ADDR'] ?? '');
        if ($kit) {
            promo_remember($kit['promo_code']);
        }
    }
    header('Cache-Control: no-store');
    header('Location: ' . $url, true, 302);
    exit;
}

/** Продажи по промокодам: doctor_id → [оплат, начислено бонусов]. */
function doctor_sales(): array
{
    payment_db();
    $out = [];
    foreach (doctor_db()->query('SELECT doctor_id, COUNT(*) n, SUM(bonus) bonus FROM orders WHERE doctor_id IS NOT NULL AND status = \'succeeded\' GROUP BY doctor_id') as $r) {
        $out[(int) $r['doctor_id']] = ['sales' => (int) $r['n'], 'bonus' => (int) $r['bonus']];
    }
    return $out;
}
