<?php
// Клиенты (покупатели): аккаунты, вход по логину или почте и паролю, запоминание входа на 30 дней.
// Вход хранится в cookie bo_auth: в ней случайный токен, в базе — только его хэш (украденная база не даёт войти).

const CLIENT_COOKIE = 'bo_auth';
const CLIENT_REMEMBER = 30 * 86400;
const CLIENT_LOGIN_LIMIT = 5;
const CLIENT_LOGIN_WINDOW = 900;

function client_db(): PDO
{
    static $ready = false;
    $db = db();
    if (!$ready) {
        $db->exec('CREATE TABLE IF NOT EXISTS clients (id INTEGER PRIMARY KEY AUTOINCREMENT, login TEXT NOT NULL UNIQUE COLLATE NOCASE, email TEXT NOT NULL DEFAULT \'\', name TEXT NOT NULL, password_hash TEXT NOT NULL, access_until INTEGER NOT NULL, created_at INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS client_tokens (token_hash TEXT PRIMARY KEY, client_id INTEGER NOT NULL, expires INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS client_attempts (ip TEXT NOT NULL, at INTEGER NOT NULL)');
        $db->exec('CREATE TABLE IF NOT EXISTS client_playbacks (client_id INTEGER PRIMARY KEY, login_hash TEXT NOT NULL, playback_hash TEXT NOT NULL, chapter TEXT NOT NULL)');
        $ready = true;
    }
    return $db;
}

function client_token_hash(): ?string
{
    $token = $_COOKIE[CLIENT_COOKIE] ?? '';
    return is_string($token) && preg_match('/^[0-9a-f]{64}$/D', $token) ? hash('sha256', $token) : null;
}

/** Вошедший клиент или null. Результат запоминается на время запроса. */
function current_client(): ?array
{
    static $client = false;
    if ($client !== false) {
        return $client;
    }
    $client = null;
    $hash = client_token_hash();
    if ($hash === null) {
        return null;
    }
    $q = client_db()->prepare('SELECT c.* FROM client_tokens t JOIN clients c ON c.id = t.client_id WHERE t.token_hash = ? AND t.expires > ?');
    $q->execute([$hash, time()]);
    $client = $q->fetch() ?: null;
    return $client;
}

function client_has_access(?array $client): bool
{
    // access_until = 0 — доступ бессрочный (так у всех покупателей); дата — только если доступ закрыли вручную
    return $client !== null && ((int) $client['access_until'] === 0 || (int) $client['access_until'] > time());
}

function client_watermark_code(int $id): string
{
    return 'BO-' . str_pad((string) $id, 4, '0', STR_PAD_LEFT);
}

function client_cookie(string $value, int $expires): void
{
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
    setcookie(CLIENT_COOKIE, $value, ['expires' => $expires, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
}

/** Вход: null — успех (cookie поставлена), иначе текст ошибки. */
function client_login(string $login, string $password): ?string
{
    $db = client_db();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $db->prepare('DELETE FROM client_attempts WHERE at < ?')->execute([time() - CLIENT_LOGIN_WINDOW]);
    $q = $db->prepare('SELECT COUNT(*) FROM client_attempts WHERE ip = ?');
    $q->execute([$ip]);
    $attempts = $q->fetchColumn();
    $q->closeCursor(); // незакрытое чтение мешает соседним входам взять запись (db_immediate): SQLite отказывает сразу, без ожидания
    if ($attempts >= CLIENT_LOGIN_LIMIT) {
        return 'Слишком много попыток входа. Попробуйте через 15 минут.';
    }
    $q = $db->prepare('SELECT * FROM clients WHERE login = ? OR (email <> \'\' AND email = ? COLLATE NOCASE)');
    $q->execute([$login, $login]);
    $client = $q->fetch();
    $q->closeCursor();
    if (!$client || !password_verify($password, $client['password_hash'])) {
        $db->prepare('INSERT INTO client_attempts (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
        return 'Неверный логин или пароль.';
    }
    $token = bin2hex(random_bytes(32));
    $expires = time() + CLIENT_REMEMBER;
    // врач — не больше DOCTOR_DEVICES входов сразу (doctors.php): проверка и запись одним блоком, параллельные входы ждут друг друга.
    // Все записи входа — внутри блока: запись вне его после чтения дала бы взаимную блокировку SQLite (ошибка сразу, без ожидания)
    $error = db_immediate($db, function () use ($db, $client, $token, $expires, $ip): ?string {
        $db->prepare('DELETE FROM client_attempts WHERE ip = ?')->execute([$ip]);
        $db->prepare('DELETE FROM client_tokens WHERE expires < ?')->execute([time()]);
        if (!doctor_device_free((int) $client['id'])) {
            return DOCTOR_DEVICES_ERROR;
        }
        // пароль мог измениться, пока запрос проверял предыдущий хеш
        $insert = $db->prepare('INSERT INTO client_tokens (token_hash, client_id, expires) SELECT ?, id, ? FROM clients WHERE id = ? AND password_hash = ?');
        $insert->execute([hash('sha256', $token), $expires, $client['id'], $client['password_hash']]);
        return $insert->rowCount() === 1 ? null : 'Пароль изменился. Войдите с новым паролем.';
    });
    if ($error !== null) {
        return $error;
    }
    client_cookie($token, $expires);
    return null;
}

function client_logout(): void
{
    $hash = client_token_hash();
    if ($hash !== null) {
        client_db()->prepare('DELETE FROM client_tokens WHERE token_hash = ?')->execute([$hash]);
    }
    client_cookie('', time() - 3600);
}

/** Запрос со своего сайта (защита форм входа/выхода/чата от отправки с чужих страниц). */
function same_origin(): bool
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    return $origin === '' || parse_url($origin, PHP_URL_HOST) === parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
}

/** Покупатели для админки: клиент + оплаченные заказы (сколько, на какую сумму, когда первый). Новые сверху. */
function client_list(): array
{
    payment_db(); // таблица orders
    return client_db()->query('SELECT c.id, c.login, c.email, c.name, c.access_until, c.created_at,
        COUNT(o.id) AS paid_count, COALESCE(SUM(o.amount), 0) AS paid_sum, MIN(o.paid_at) AS paid_at
        FROM clients c LEFT JOIN orders o ON o.client_id = c.id AND o.status = \'succeeded\' AND o.refunded_at IS NULL
        GROUP BY c.id ORDER BY c.id DESC')->fetchAll();
}

function client_by_id(int $id): ?array
{
    $q = client_db()->prepare('SELECT * FROM clients WHERE id = ?');
    $q->execute([$id]);
    return $q->fetch() ?: null;
}

/** Новый пароль из админки (свой или случайный): старый пароль, входы и ссылки «задать пароль» перестают работать. */
function client_new_password(int $id, ?string $password = null): string
{
    $password ??= readable_password();
    $db = payment_db();
    $db->beginTransaction();
    $db->prepare('UPDATE clients SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
    $db->prepare('DELETE FROM client_tokens WHERE client_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM client_playbacks WHERE client_id = ?')->execute([$id]);
    $db->prepare('DELETE FROM password_tokens WHERE client_id = ?')->execute([$id]);
    $db->prepare('UPDATE orders SET new_client = 0 WHERE client_id = ?')->execute([$id]);
    $db->commit();
    return $password;
}

/** Открыть (бессрочно) или закрыть доступ — например, после возврата денег. Закрытие выкидывает клиента со всех устройств. */
function client_set_access(int $id, bool $open): void
{
    $db = client_db();
    $db->prepare('UPDATE clients SET access_until = ? WHERE id = ?')->execute([$open ? 0 : time() - 1, $id]);
    if (!$open) {
        $db->prepare('DELETE FROM client_tokens WHERE client_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM client_playbacks WHERE client_id = ?')->execute([$id]);
    }
}

/** Создать клиента или сменить ему пароль (для client-user.php и будущей оплаты). Доступ бессрочный; $closed — закрыть доступ. */
function client_upsert(string $login, string $password, string $name, string $email = '', bool $closed = false): void
{
    $db = client_db();
    $hash = password_hash($password, PASSWORD_DEFAULT);
    $until = $closed ? time() - 1 : 0;
    $db->beginTransaction();
    try {
        $q = $db->prepare('INSERT INTO clients (login, email, name, password_hash, access_until, created_at) VALUES (?, ?, ?, ?, ?, ?) ON CONFLICT(login) DO UPDATE SET email = excluded.email, name = excluded.name, password_hash = excluded.password_hash, access_until = excluded.access_until');
        $q->execute([$login, $email, $name, $hash, $until, time()]);
        $q = $db->prepare('SELECT id FROM clients WHERE login = ?');
        $q->execute([$login]);
        $id = $q->fetchColumn();
        $q->closeCursor();
        $db->prepare('DELETE FROM client_tokens WHERE client_id = ?')->execute([$id]);
        $db->prepare('DELETE FROM client_playbacks WHERE client_id = ?')->execute([$id]);
        $db->commit();
    } catch (Throwable $error) {
        $db->rollBack();
        throw $error;
    }
}
