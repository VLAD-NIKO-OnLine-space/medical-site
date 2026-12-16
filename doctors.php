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
