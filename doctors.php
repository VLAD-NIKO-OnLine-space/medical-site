<?php
// Врачи: комплекты кодов для визиток. Комплект = код врача (№1, бесплатный доступ) + промокод для пациенток (№2), у каждого свой QR.
// Комплекты выпускаются партиями заранее, без данных врача: листовки и буклеты печатаются с запасом, ФИО и контакты вписываются потом.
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
        // выплаты врачу: переводы со счёта ИП, внесённые вручную (сумма в рублях, дата перевода, номер платёжки или комментарий)
        $db->exec('CREATE TABLE IF NOT EXISTS doctor_payouts (id INTEGER PRIMARY KEY AUTOINCREMENT, doctor_id INTEGER NOT NULL, amount INTEGER NOT NULL, paid_on TEXT NOT NULL, note TEXT NOT NULL DEFAULT \'\', created_at INTEGER NOT NULL)');
        // коды, заменённые через «Новый код»: в новые комплекты не попадают — найденный старый буклет не откроет чужой комплект
        $db->exec('CREATE TABLE IF NOT EXISTS doctor_retired_codes (code TEXT PRIMARY KEY)');
        // qr_secret — длинный секрет в QR буклета врача: по нему код активируется сразу, без QR — только у выданного комплекта (doctor_activate)
        if (!in_array('qr_secret', array_column($db->query('PRAGMA table_info(doctors)')->fetchAll(), 'name'), true)) {
            try {
                $db->exec('ALTER TABLE doctors ADD COLUMN qr_secret TEXT NOT NULL DEFAULT \'\'');
            } catch (PDOException $e) {
                if (!str_contains($e->getMessage(), 'duplicate column')) {
                    throw $e;
                }
            }
        }
        $fill = $db->prepare('UPDATE doctors SET qr_secret = ? WHERE id = ? AND qr_secret = \'\'');
        foreach ($db->query('SELECT id FROM doctors WHERE qr_secret = \'\'')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $fill->execute([doctor_secret(), $id]);
        }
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

/** Секрет для QR буклета врача: 10 знаков без похожих, ~50 бит — не подобрать. */
function doctor_secret(): string
{
    return (new Random\Randomizer())->getBytesFromString('abcdefghijkmnpqrstuvwxyz23456789', 10);
}

/** Свободные коды в случайном порядке (криптостойкий генератор: коды не угадать по соседним). Вызывать внутри транзакции.
 * Занятые — коды комплектов и выведенные (doctor_retired_codes). */
function doctor_free_codes(PDO $db): array
{
    $used = [];
    foreach ($db->query('SELECT access_code, promo_code FROM doctors') as $row) {
        $used[$row['access_code']] = $used[$row['promo_code']] = true;
    }
    foreach ($db->query('SELECT code FROM doctor_retired_codes') as $row) {
        $used[$row['code']] = true;
    }
    $pool = array_values(array_filter(array_map('strval', range(1000, 9999)), fn($c) => !isset($used[$c]) && doctor_code_ok($c)));
    return (new Random\Randomizer())->shuffleArray($pool);
}

/** Выпустить $n комплектов. Возвращает [первый №, последний №] или null — свободных кодов не хватает. */
function doctor_kits_create(int $n): ?array
{
    $db = doctor_db();
    $db->beginTransaction();
    $pool = doctor_free_codes($db);
    if (count($pool) < 2 * $n) {
        $db->rollBack();
        return null;
    }
    $insert = $db->prepare('INSERT INTO doctors (access_code, promo_code, qr_secret, created_at) VALUES (?, ?, ?, ?)');
    $ids = [];
    for ($i = 0; $i < $n; $i++) {
        $insert->execute([$pool[2 * $i], $pool[2 * $i + 1], doctor_secret(), time()]);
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

/** Ссылки для QR: в буклете врача — его вход, в листовке пациентки и буклете — главная сайта с зашитым промокодом. Печатаются — не менять. */
function doctor_links(array $kit): array
{
    $domain = site()['domain'];
    return ['doctor' => "$domain/vrach/?k={$kit['access_code']}&t={$kit['qr_secret']}", 'patient' => "$domain/?s={$kit['promo_code']}"];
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
// QR в листовке ведёт на /?s=код: код запоминается в cookie bo_promo, адрес очищается — пациентка видит обычную главную,
// а на оплате промокод уже стоит в поле. Ввести код можно и руками. Скидка и бонус — суммы из вкладки «Цена».
// Неверные промокоды считаются: 10 за час с одного IP — дальше отказ, чтобы коды не перебирали.

const PROMO_COOKIE = 'bo_promo';
const PROMO_COOKIE_DAYS = 90;
const PROMO_FAIL_LIMIT = 15; // за час с IP; мобильные операторы выводят многих абонентов через один адрес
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

/** Ключ лимита попыток: IPv4 — адрес, IPv6 — сеть /64 (у одного абонента их миллиарды адресов). */
function attempt_key(string $ip): string
{
    $bin = @inet_pton($ip);
    return $bin !== false && strlen($bin) === 16 ? bin2hex(substr($bin, 0, 8)) . '::/64' : $ip;
}

/** Запомнить неверную попытку ввода кода. */
function kit_fail(string $ip): void
{
    doctor_db()->prepare('INSERT INTO promo_attempts (ip, at) VALUES (?, ?)')->execute([attempt_key($ip), time()]);
}

/** Поиск комплекта по коду с защитой от перебора: [комплект, null], [null, null] — нет такого, [null, PROMO_LIMIT_ERROR] — лимит.
 * Неверные попытки — промокоды (форма, ссылка QR, cookie) и коды врача — считаются вместе по IP (IPv6 — по /64):
 * после PROMO_FAIL_LIMIT за час отказ даже для верного. Сотрудничество завершено — комплекта нет. */
function kit_lookup(string $column, string $code, string $ip): array
{
    $column = match ($column) {
        'promo_code' => 'promo_code',
        'access_code' => 'access_code',
    };
    $db = doctor_db();
    $db->prepare('DELETE FROM promo_attempts WHERE at < ?')->execute([time() - 3600]);
    $q = $db->prepare('SELECT COUNT(*) FROM promo_attempts WHERE ip = ?');
    $q->execute([attempt_key($ip)]);
    $attempts = $q->fetchColumn();
    $q->closeCursor(); // см. client_login: незакрытое чтение мешает записи в db_immediate
    if ($attempts >= PROMO_FAIL_LIMIT) {
        return [null, PROMO_LIMIT_ERROR];
    }
    $code = preg_replace('/\D+/', '', $code);
    $kit = null;
    if (preg_match('/^\d{4}$/D', $code)) {
        $q = $db->prepare("SELECT * FROM doctors WHERE $column = ? AND ended_at IS NULL");
        $q->execute([$code]);
        $kit = $q->fetch() ?: null;
        $q->closeCursor();
    }
    if (!$kit) {
        kit_fail($ip);
    }
    return [$kit, null];
}

/** Промокод с защитой от перебора: [комплект, null] или [null, текст ошибки]. */
function promo_lookup(string $code, string $ip): array
{
    [$kit, $error] = kit_lookup('promo_code', $code, $ip);
    return $kit || $error ? [$kit, $error] : [null, 'Такого промокода нет. Проверьте цифры на листовке или оплатите без промокода.'];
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

/** Депо — неснижаемый остаток на случай возвратов; порог — от какой суммы «к выплате» делать перевод. Рубли, из вкладки «Цена». */
function doctor_deposit(): int
{
    $v = content('promo')['deposit'];
    return preg_match('/^\d{1,7}$/D', $v) ? (int) $v : 0;
}

function doctor_payout_min(): int
{
    $v = content('promo')['payout_min'];
    return preg_match('/^\d{1,7}$/D', $v) ? (int) $v : 0;
}

/** Баланс по комплектам: doctor_id → продажи, начислено, возвраты, выплачено, остаток, депо, к выплате.
 * Начислено — бонусы оплаченных заказов без возврата (у заказа с возвратом бонус снимается).
 * Остаток = начислено − выплачено (может быть меньше нуля: возврат после выплаты — долг покрывается депо и будущими бонусами).
 * К выплате = остаток − депо; после завершения сотрудничества депо не держится — к выплате весь остаток. */
function doctor_balances(): array
{
    payment_db();
    $db = doctor_db();
    $out = [];
    foreach ($db->query('SELECT id, ended_at FROM doctors') as $k) {
        $out[(int) $k['id']] = ['sales' => 0, 'earned' => 0, 'refunds' => 0, 'paid' => 0, 'ended' => $k['ended_at'] !== null];
    }
    foreach ($db->query('SELECT doctor_id, refunded_at IS NOT NULL AS refunded, COUNT(*) n, SUM(bonus) bonus FROM orders WHERE doctor_id IS NOT NULL AND status = \'succeeded\' GROUP BY doctor_id, refunded') as $r) {
        if (!isset($out[(int) $r['doctor_id']])) {
            continue;
        }
        $b = &$out[(int) $r['doctor_id']];
        if ($r['refunded']) {
            $b['refunds'] += (int) $r['n'];
        } else {
            $b['sales'] += (int) $r['n'];
            $b['earned'] += (int) $r['bonus'];
        }
        unset($b);
    }
    foreach ($db->query('SELECT doctor_id, SUM(amount) s FROM doctor_payouts GROUP BY doctor_id') as $r) {
        if (isset($out[(int) $r['doctor_id']])) {
            $out[(int) $r['doctor_id']]['paid'] = (int) $r['s'];
        }
    }
    $deposit = doctor_deposit();
    foreach ($out as &$b) {
        $b['balance'] = $b['earned'] - $b['paid'];
        $b['deposit'] = $b['ended'] ? 0 : max(0, min($deposit, $b['balance']));
        $b['due'] = max(0, $b['balance'] - ($b['ended'] ? 0 : $deposit));
        // пора переводить: набралось от порога; после завершения — любой остаток (вернуть депо)
        $b['payout_now'] = $b['due'] > 0 && ($b['ended'] || $b['due'] >= doctor_payout_min());
    }
    unset($b);
    return $out;
}

/** Выплаты врачу, новые сверху. */
function doctor_payouts(int $kitId): array
{
    $q = doctor_db()->prepare('SELECT * FROM doctor_payouts WHERE doctor_id = ? ORDER BY paid_on DESC, id DESC');
    $q->execute([$kitId]);
    return $q->fetchAll();
}

/** Отметить перевод врачу. null — записано, иначе текст ошибки. Переплату (больше, чем к выплате) не даём. */
function doctor_payout_add(int $kitId, array $post): ?string
{
    $amount = preg_replace('/[\s\x{A0}₽]+/u', '', is_string($post['amount'] ?? null) ? $post['amount'] : '');
    $date = is_string($post['paid_on'] ?? null) ? $post['paid_on'] : '';
    $note = clean_text($post['note'] ?? '', 200, false);
    if (!preg_match('/^[1-9]\d{0,6}$/D', $amount)) {
        return 'Сумма — целым числом рублей, например 5000.';
    }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$d || $d->format('Y-m-d') !== $date || $date > date('Y-m-d') || $date < '2026-01-01') {
        return 'Укажите дату перевода — не позже сегодняшней.';
    }
    if ($note === null) {
        return 'Комментарий — до 200 символов.';
    }
    $db = doctor_db();
    // IMMEDIATE: две вкладки с одной суммой не отметят перевод дважды
    return db_immediate($db, function () use ($db, $kitId, $amount, $date, $note): ?string {
        $b = doctor_balances()[$kitId] ?? null;
        if (!$b) {
            return 'Комплект не найден.';
        }
        if ((int) $amount > $b['due']) {
            return 'Это больше, чем сейчас к выплате (' . rub($b['due']) . ').';
        }
        $db->prepare('INSERT INTO doctor_payouts (doctor_id, amount, paid_on, note, created_at) VALUES (?, ?, ?, ?, ?)')->execute([$kitId, (int) $amount, $date, $note, time()]);
        return null;
    });
}

/** Удалить ошибочно внесённую выплату. */
function doctor_payout_delete(int $payoutId): ?int
{
    $db = doctor_db();
    $q = $db->prepare('SELECT doctor_id FROM doctor_payouts WHERE id = ?');
    $q->execute([$payoutId]);
    $kit = $q->fetchColumn();
    if ($kit === false) {
        return null;
    }
    $db->prepare('DELETE FROM doctor_payouts WHERE id = ?')->execute([$payoutId]);
    return (int) $kit;
}

/** Завершить сотрудничество: промокод и код врача перестают действовать, депо уходит «к выплате».
 * Доступ врача к видеогиду не трогаем — закрыть его можно во вкладке «Покупатели». $resume — возобновить. */
function doctor_set_ended(int $kitId, bool $ended): bool
{
    $q = doctor_db()->prepare($ended ? 'UPDATE doctors SET ended_at = ? WHERE id = ? AND ended_at IS NULL' : 'UPDATE doctors SET ended_at = NULL WHERE id = ? AND ended_at IS NOT NULL');
    $q->execute($ended ? [time(), $kitId] : [$kitId]);
    return $q->rowCount() === 1;
}

// ---------- Код врача (код №1): бесплатный бессрочный доступ ----------
// QR в буклете врача ведёт на /vrach/?k=код: врач вводит почту — создаётся аккаунт (логин — почта), пароль приходит письмом.
// Код срабатывает один раз: потом врач входит на /vhod/ по почте и паролю, как покупатель. Потерял пароль — «Забыли пароль?».
// Смотреть можно с DOCTOR_DEVICES устройств: устройство = вход (cookie bo_auth); на лишнем вход не пускает, сброс — в админке.
// В «Обмене опытом» врач только читает: его слово могут принять за консультацию (п. 8.5 оферты).

const DOCTOR_DEVICES = 3;
const DOCTOR_DEVICES_ERROR = 'Доступ врача открыт не больше чем на ' . DOCTOR_DEVICES . ' устройствах, и они уже заняты. Выйдите из аккаунта на одном из них или напишите нам — сбросим устройства.';

/** Комплект, к которому привязан аккаунт врача, или null — это обычный покупатель. */
function doctor_of_client(int $clientId): ?array
{
    static $cache = [];
    if (!array_key_exists($clientId, $cache)) {
        $q = doctor_db()->prepare('SELECT * FROM doctors WHERE client_id = ?');
        $q->execute([$clientId]);
        $cache[$clientId] = $q->fetch() ?: null;
        $q->closeCursor();
    }
    return $cache[$clientId];
}

/** Вошедший — врач (аккаунт по коду врача). */
function current_doctor(): ?array
{
    $me = current_client();
    return $me ? doctor_of_client((int) $me['id']) : null;
}

/** Сколько устройств сейчас занято: действующие входы. */
function doctor_devices(int $clientId): int
{
    $q = client_db()->prepare('SELECT COUNT(*) FROM client_tokens WHERE client_id = ? AND expires > ?');
    $q->execute([$clientId, time()]);
    $n = (int) $q->fetchColumn();
    $q->closeCursor();
    return $n;
}

/** Можно ли врачу войти ещё на одном устройстве. Для покупателей ограничения нет. */
function doctor_device_free(int $clientId): bool
{
    return !doctor_of_client($clientId) || doctor_devices($clientId) < DOCTOR_DEVICES;
}

/** Сброс устройств из админки: все входы врача закрываются, войти заново можно на любых DOCTOR_DEVICES. */
function doctor_reset_devices(int $kitId): bool
{
    $kit = doctor_kits($kitId, $kitId)[0] ?? null;
    if (!$kit || $kit['client_id'] === null) {
        return false;
    }
    $db = client_db();
    $db->prepare('DELETE FROM client_tokens WHERE client_id = ?')->execute([$kit['client_id']]);
    $db->prepare('DELETE FROM client_playbacks WHERE client_id = ?')->execute([$kit['client_id']]);
    return true;
}

/** Активация кода врача: [null, пароль] — аккаунт создан, пароль надо показать/отправить; [ошибка, null] — нет.
 * $secret — из QR буклета: с ним активируется любой свободный комплект. Код, введённый руками, — только у выданного
 * (в админке вписано ФИО): иначе неразданные комплекты из тиража можно было бы подобрать перебором 4 цифр.
 * Почта уже занята покупателем — аккаунт врача на неё не заводим: отдельная почта или поддержка. */
function doctor_activate(string $code, string $secret, string $email, string $name, string $ip): array
{
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return ['Укажите почту, например ivanova@mail.ru — на неё придёт пароль.', null];
    }
    [$kit, $error] = kit_lookup('access_code', $code, $ip);
    if ($error) {
        return [$error, null];
    }
    $byQr = $kit && $secret !== '' && hash_equals($kit['qr_secret'], $secret);
    if ($kit && !$byQr && $kit['name'] === '' && $kit['client_id'] === null) {
        kit_fail($ip); // для перебора неотличимо от несуществующего кода
        $kit = null;
    }
    if (!$kit) {
        return ['Такого кода нет. Проверьте 4 цифры в вашем буклете или отсканируйте его QR-код.', null];
    }
    if ($kit['client_id'] !== null) {
        return ['Этот код уже активирован. Входите по почте и паролю из письма — на странице входа. Не помните пароль — «Забыли пароль?».', null];
    }
    $password = readable_password();
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $db = doctor_db();
    // IMMEDIATE: проверка почты и создание аккаунта — одним блоком, соседний запрос ждёт (иначе два аккаунта на одну почту — 500)
    $result = db_immediate($db, function () use ($db, $kit, $email, $name, $hash): string|int {
        $q = $db->prepare('SELECT 1 FROM clients WHERE login = ? OR (email <> \'\' AND email = ? COLLATE NOCASE)');
        $q->execute([$email, $email]);
        if ($q->fetchColumn()) {
            return 'На эту почту уже есть аккаунт BestOncolog. Укажите другую почту или напишите нам — поможем.';
        }
        $db->prepare('INSERT INTO clients (login, email, name, password_hash, access_until, created_at) VALUES (?, ?, ?, ?, 0, ?)')
            ->execute([$email, $email, $name !== '' ? $name : 'Врач', $hash, time()]);
        $clientId = (int) $db->lastInsertId();
        $q = $db->prepare('UPDATE doctors SET client_id = ?, email = CASE WHEN email = \'\' THEN ? ELSE email END, name = CASE WHEN name = \'\' THEN ? ELSE name END WHERE id = ? AND client_id IS NULL AND ended_at IS NULL');
        $q->execute([$clientId, $email, $name, $kit['id']]);
        if ($q->rowCount() !== 1) {
            throw new DomainException('Этот код уже активирован. Входите по почте и паролю из письма — на странице входа.');
        }
        return $clientId;
    });
    if (is_string($result)) {
        return [$result, null];
    }
    payment_log("код врача: комплект №{$kit['id']} активирован" . ($byQr ? ' по QR' : ' вручную') . ", клиент $result");
    return [null, $password];
}

/** Можно ли удалить комплект: врач не активировал доступ, оплат по промокоду и выплат не было — удаление не стирает учёт денег. */
function doctor_deletable(int $kitId): bool
{
    $kit = doctor_kits($kitId, $kitId)[0] ?? null;
    if (!$kit || $kit['client_id'] !== null) {
        return false;
    }
    payment_db();
    $q = doctor_db()->prepare('SELECT (SELECT COUNT(*) FROM orders WHERE doctor_id = ?) + (SELECT COUNT(*) FROM doctor_payouts WHERE doctor_id = ?)');
    $q->execute([$kitId, $kitId]);
    $n = (int) $q->fetchColumn();
    $q->closeCursor();
    return $n === 0;
}

/** Удалить комплект. Его коды выводятся навсегда: уже напечатанное с ними просто перестаёт работать, новым врачам они не достанутся. */
function doctor_delete(int $kitId): bool
{
    $db = doctor_db();
    return db_immediate($db, function () use ($db, $kitId): bool {
        if (!doctor_deletable($kitId)) {
            return false;
        }
        $kit = doctor_kits($kitId, $kitId)[0];
        $retire = $db->prepare('INSERT OR IGNORE INTO doctor_retired_codes (code) VALUES (?)');
        $retire->execute([$kit['access_code']]);
        $retire->execute([$kit['promo_code']]);
        $db->prepare('DELETE FROM doctors WHERE id = ?')->execute([$kitId]);
        return true;
    });
}

/** Отвязать аккаунт от комплекта (код активировал не тот человек): у аккаунта закрывается доступ, комплект снова свободен для активации. */
function doctor_unlink(int $kitId): ?string
{
    $kit = doctor_kits($kitId, $kitId)[0] ?? null;
    if (!$kit || $kit['client_id'] === null) {
        return null;
    }
    $acc = client_by_id((int) $kit['client_id']);
    doctor_db()->prepare('UPDATE doctors SET client_id = NULL WHERE id = ?')->execute([$kitId]);
    client_set_access((int) $kit['client_id'], false);
    return $acc['login'] ?? '';
}

/** Новый код врача взамен потерянного или скомпрометированного: старый перестаёт действовать. Аккаунт врача остаётся. */
function doctor_new_access_code(int $kitId): ?string
{
    $db = doctor_db();
    $db->beginTransaction();
    $old = $db->prepare('SELECT access_code FROM doctors WHERE id = ?');
    $old->execute([$kitId]);
    $old = $old->fetchColumn();
    $code = doctor_free_codes($db)[0] ?? null;
    if ($old === false || $code === null) {
        $db->rollBack();
        return null;
    }
    // старый код — в выведенные; новый секрет — старый QR тоже перестаёт работать
    $db->prepare('INSERT OR IGNORE INTO doctor_retired_codes (code) VALUES (?)')->execute([$old]);
    $db->prepare('UPDATE doctors SET access_code = ?, qr_secret = ? WHERE id = ?')->execute([$code, doctor_secret(), $kitId]);
    $db->commit();
    return $code;
}

// ---------- Кабинет врача: свои начисления ----------
// Врач видит только суммы и даты: ни почт, ни имён пациенток — только «оплата по вашему промокоду».

/** Операции врача для кабинета, новые сверху: оплата (+бонус), возврат (−бонус), перевод (−сумма). */
function doctor_history(int $kitId, int $limit = 50): array
{
    payment_db();
    $db = doctor_db();
    $items = [];
    $q = $db->prepare('SELECT paid_at, refunded_at, bonus FROM orders WHERE doctor_id = ? AND status = \'succeeded\' AND bonus > 0');
    $q->execute([$kitId]);
    foreach ($q as $o) {
        $items[] = ['at' => (int) $o['paid_at'], 'kind' => 'sale', 'amount' => (int) $o['bonus']];
        if ($o['refunded_at'] !== null) {
            $items[] = ['at' => (int) $o['refunded_at'], 'kind' => 'refund', 'amount' => -(int) $o['bonus']];
        }
    }
    foreach (doctor_payouts($kitId) as $p) {
        $items[] = ['at' => strtotime($p['paid_on'] . ' 12:00'), 'kind' => 'payout', 'amount' => -(int) $p['amount']];
    }
    usort($items, fn($a, $b) => $b['at'] <=> $a['at']);
    return array_slice($items, 0, $limit);
}

// ---------- Макеты для типографии: листовка пациентки и буклет врача ----------
// Типография присылает заготовки в PDF (А4, страницы в порядке печати). В админке загружаем заготовку и указываем, где на ней
// QR и код (мм от левого верхнего угла страницы, включая вылеты). Готовые PDF собирает браузер админа (pdf-lib), сервер только
// хранит заготовки и отдаёт данные комплектов. QR — вектором, 100 % чёрного (CMYK 0/0/0/100), код — шрифтом Inter, встроенным.

const LAYOUTS = [
    'patient' => ['title' => 'Листовка пациентки', 'pages' => 2, 'hint' => 'Две страницы А4 с описанием сайта. Сюда ставится промокод врача и QR на сайт — один файл на врача, печатается тиражом.'],
    'doctor' => ['title' => 'Буклет врача', 'pages' => 4, 'hint' => 'Четыре страницы А4: 1–2 — как листовка пациентки (персональный промокод), 3 — вход в кабинет (код врача и его QR), 4 — работа с начислениями.'],
];
// что можно поставить на макет: код и QR, куда ведёт QR
const LAYOUT_ITEMS = [
    'promo' => 'Промокод (цифры)',
    'promo_qr' => 'QR промокода — на сайт',
    'access' => 'Код врача (цифры)',
    'access_qr' => 'QR кода врача — вход в кабинет',
];
const LAYOUT_MAX_BYTES = 20 * 1024 * 1024;

function layout_dir(): string
{
    $dir = data_dir() . '/layouts';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    return $dir;
}

/** Заготовка макета: файл, число страниц, размеры страниц (мм) и места для QR и кода. null — не загружена. */
function layout_get(string $kind): ?array
{
    $q = db()->prepare('SELECT data FROM content WHERE block = ?');
    $q->execute(["layout_$kind"]);
    $data = $q->fetchColumn();
    $q->closeCursor();
    $layout = $data ? json_decode($data, true) : null;
    return $layout && is_file(layout_dir() . "/$kind.pdf") ? $layout : null;
}

function layout_save(string $kind, array $layout): void
{
    save_content("layout_$kind", $layout);
}

/** Загрузка заготовки: $file — из $_FILES, $meta — число страниц и размеры (мм), которые прочитал браузер (pdf-lib).
 * Сервер PDF не разбирает (нет Ghostscript) — только проверяет: это PDF, размер файла, страниц столько, сколько нужно макету.
 * null — сохранено, иначе текст ошибки. Места для QR и кода сохраняются, если число страниц прежнее. */
function layout_upload(string $kind, array $file, string $meta): ?string
{
    if (!isset(LAYOUTS[$kind])) {
        return 'Неизвестный макет.';
    }
    $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
    if ($error === UPLOAD_ERR_NO_FILE) {
        return 'Выберите файл PDF.';
    }
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE || ($file['size'] ?? 0) > LAYOUT_MAX_BYTES) {
        return 'Файл больше 20 МБ. Попросите типографию прислать заготовку полегче (без встроенных превью и лишних слоёв).';
    }
    if ($error !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return 'Файл не загрузился, попробуйте ещё раз.';
    }
    if (file_get_contents($file['tmp_name'], false, null, 0, 5) !== '%PDF-') {
        return 'Это не PDF. Нужна заготовка в формате PDF.';
    }
    $m = json_decode($meta, true);
    $need = LAYOUTS[$kind]['pages'];
    $sizes = [];
    foreach (is_array($m['sizes'] ?? null) ? $m['sizes'] : [] as $wh) {
        if (!is_array($wh) || count($wh) !== 2 || !is_numeric($wh[0]) || !is_numeric($wh[1]) || $wh[0] < 50 || $wh[1] < 50 || $wh[0] > 1000 || $wh[1] > 1000) {
            return 'Не получилось прочитать страницы PDF. Попробуйте ещё раз или попросите типографию пересохранить файл.';
        }
        $sizes[] = [round((float) $wh[0], 1), round((float) $wh[1], 1)];
    }
    if (count($sizes) !== $need) {
        return LAYOUTS[$kind]['title'] . ': в заготовке ' . count($sizes) . ' ' . plural(count($sizes), ['страница', 'страницы', 'страниц']) . ", а нужно $need.";
    }
    $old = layout_get($kind);
    move_uploaded_file($file['tmp_name'], layout_dir() . "/$kind.pdf");
    @chmod(layout_dir() . "/$kind.pdf", 0640);
    layout_save($kind, [
        'pages' => $need, 'sizes' => $sizes, 'name' => cut128((string) ($file['name'] ?? 'layout.pdf')), // без mb_*: mbstring на сервере нет
        'uploaded_at' => time(), 'version' => bin2hex(random_bytes(4)),
        'slots' => $old && $old['pages'] === $need ? $old['slots'] : layout_default_slots($kind, $sizes),
    ]);
    return null;
}

/** Места по умолчанию для новой заготовки: внизу справа QR, слева от него код — потом подвинуть под макет. */
function layout_default_slots(string $kind, array $sizes): array
{
    $slot = fn(int $page, string $item, float $x, float $y, float $size) => ['page' => $page, 'item' => $item, 'x' => $x, 'y' => $y, 'size' => $size];
    $w = $sizes[0][0] ?? 154;
    $h = $sizes[0][1] ?? 216;
    $qr = fn(int $page, string $item) => $slot($page, $item, $w - 13 - 30, $h - 13 - 30, 30);
    $code = fn(int $page, string $item) => $slot($page, $item, 13, $h - 13 - 12, 12);
    // А4 с вылетами (216×303): готовые листовка и буклет от 23.12.2026 — стр. 1–2 у них общие, 3 — вход врача, 4 — начисления
    if ($w > 200) {
        $front = [$slot(1, 'promo_qr', 151, 33, 50), $slot(1, 'promo', 159.5, 90, 10)];
        return $kind === 'patient'
            ? $front
            : [...$front, $slot(3, 'access_qr', 19, 69.1, 44), $slot(3, 'access', 81, 81.7, 12), $slot(4, 'promo', 155.5, 240.4, 10)];
    }
    // А5, буклет врача: места — под готовые стр. 3 (вход в кабинет) и 4 (начисления), свёрстанные для типографии 21.12.2026
    return $kind === 'patient'
        ? [$code(2, 'promo'), $qr(2, 'promo_qr')]
        : [$slot(3, 'access_qr', 15.5, 45.8, 28), $slot(3, 'access', 52, 54.5, 8.5), $slot(4, 'promo', 95.5, 164.5, 6.5)];
}

/** Разбор мест из формы админки: [места, null] или [null, ошибка]. Координаты и размеры — мм, страница — номер с 1. */
function layout_slots_from_post(array $post, array $layout): array
{
    $slots = [];
    foreach (array_values(is_array($post['slots'] ?? null) ? $post['slots'] : []) as $i => $s) {
        if (!is_array($s) || ($s['item'] ?? '') === '') {
            continue; // пустая строка — место удалено
        }
        $n = $i + 1;
        $page = (int) ($s['page'] ?? 0);
        $item = (string) $s['item'];
        $num = fn(string $k) => is_string($s[$k] ?? null) && preg_match('/^\d{1,3}(?:[.,]\d{1,2})?$/D', trim($s[$k])) ? (float) str_replace(',', '.', trim($s[$k])) : null;
        [$x, $y, $size] = [$num('x'), $num('y'), $num('size')];
        if (!isset(LAYOUT_ITEMS[$item])) {
            return [null, "Строка $n: выберите, что ставить."];
        }
        if ($page < 1 || $page > $layout['pages']) {
            return [null, "Строка $n: страница от 1 до {$layout['pages']}."];
        }
        if ($x === null || $y === null || $size === null || $size < 4 || $size > 200) {
            return [null, "Строка $n: укажите отступы и размер в мм, например 110 и 170, размер 30."];
        }
        [$pw, $ph] = $layout['sizes'][$page - 1];
        // у QR размер — сторона квадрата, у кода — высота цифр (4 цифры Inter ExtraBold шириной ≈ 3,4 высоты)
        if ($x + (str_ends_with($item, '_qr') ? $size : $size * 3.4) > $pw + 0.5 || $y + $size > $ph + 0.5) {
            return [null, "Строка $n: место выходит за край страницы {$page} (" . round($pw) . '×' . round($ph) . ' мм).'];
        }
        $slots[] = ['page' => $page, 'item' => $item, 'x' => $x, 'y' => $y, 'size' => $size];
    }
    return [$slots, null];
}

/** Данные комплектов для сборки макетов в браузере: коды, ссылки для QR, имя врача (для имени файла). */
function layout_kits(int $from, int $to): array
{
    return array_map(fn(array $k) => [
        'id' => (int) $k['id'], 'name' => $k['name'], 'promo' => $k['promo_code'], 'access' => $k['access_code'],
        'promo_qr' => doctor_links($k)['patient'], 'access_qr' => doctor_links($k)['doctor'],
    ], array_values(array_filter(doctor_kits($from, $to), fn($k) => $k['ended_at'] === null)));
}
