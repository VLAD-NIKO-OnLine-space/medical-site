<?php
// Админка: вход, редактирование контента по схеме content.php, сохранение в SQLite.
// Подключается из public/index.php для адресов /admin...

const ADMIN_URL = '/admin/';
// разделы админки (меню слева): адрес → [группа блоков из content.php, название, иконка]
const ADMIN_SECTIONS = [
    '/admin/' => ['content', 'Контент сайта', 'layers'],
    '/admin/otzyvy/' => ['reviews', 'Отзывы', 'star'],
    '/admin/stranicy/' => ['pages', 'Страницы', 'file-text'],
    '/admin/chaty/' => ['chats', 'Чаты', 'message-circle'],
    '/admin/pokupateli/' => ['clients', 'Покупатели', 'circle-user'],
    '/admin/vrachi/' => ['doctors', 'Врачи', 'stethoscope'],
    '/admin/makety/' => ['layouts', 'Макеты для печати', 'file-text'],
    '/admin/cena/' => ['price', 'Цена', 'banknote'],
];
const LOGIN_LIMIT = 5;
const LOGIN_WINDOW = 900;

require __DIR__ . '/images.php';
require __DIR__ . '/../review-queue.php';

function admin_redirect(string $to = ADMIN_URL): never
{
    header('Location: ' . $to, true, 303);
    exit;
}

/** Блоки схемы одного раздела админки. */
function schema_group(string $group): array
{
    return array_filter(schema(), fn($b) => ($b['group'] ?? 'content') === $group);
}

function admin_login(string $login, string $password): ?string
{
    $db = db();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $db->prepare('DELETE FROM login_attempts WHERE at < ?')->execute([time() - LOGIN_WINDOW]);
    $q = $db->prepare('SELECT COUNT(*) FROM login_attempts WHERE ip = ?');
    $q->execute([$ip]);
    if ($q->fetchColumn() >= LOGIN_LIMIT) {
        return 'Слишком много попыток входа. Попробуйте через 15 минут.';
    }
    $q = $db->prepare('SELECT password_hash FROM admins WHERE login = ?');
    $q->execute([$login]);
    $hash = $q->fetchColumn();
    if ($hash === false || !password_verify($password, $hash)) {
        $db->prepare('INSERT INTO login_attempts (ip, at) VALUES (?, ?)')->execute([$ip, time()]);
        return 'Неверный логин или пароль.';
    }
    $db->prepare('DELETE FROM login_attempts WHERE ip = ?')->execute([$ip]);
    session_regenerate_id(true);
    $_SESSION['admin'] = $login;
    return null;
}

function validate_field(array $f, mixed $v, string $name, array &$errors): mixed
{
    switch ($f['type']) {
        case 'list':
            $items = [];
            foreach (array_values(is_array($v) ? $v : []) as $i => $item) {
                $row = [];
                foreach ($f['fields'] as $key => $sub) {
                    $row[$key] = validate_field($sub, $item[$key] ?? '', "{$name}[$i][$key]", $errors);
                }
                $items[] = $row;
            }
            if (count($items) > 30) {
                $errors[$name] = 'Слишком много элементов, максимум 30.';
            }
            return $items;
        case 'rating':
            $v = is_string($v) ? $v : '';
            if (!in_array($v, ['1', '2', '3', '4', '5'], true)) {
                $errors[$name] = 'Выберите оценку от 1 до 5.';
            }
            return $v;
        case 'money':
            // «5 000 ₽», «5000 руб.» → 5000: пробелы и рубли отбрасываем, остаётся целое число
            $v = preg_replace('/[\s\x{A0}\x{202F}₽]+|руб\.?|р\.$/ui', '', is_string($v) ? $v : '');
            if (!preg_match('/^[1-9]\d{0,6}$/D', $v)) {
                $errors[$name] = 'Укажите сумму целым числом рублей, например 5000.';
            }
            return $v;
        case 'url':
            $v = clean_text($v, 500, false) ?? '';
            if ($v === '') {
                if (empty($f['optional'])) {
                    $errors[$name] = 'Укажите ссылку.';
                }
            } elseif (!preg_match('~^(/|#|https?://|mailto:|tel:)\S*$~i', $v)) {
                $errors[$name] = 'Ссылка должна начинаться с /, #, https://, mailto: или tel: и не содержать пробелов.';
            }
            return $v;
        default:
            $multiline = $f['type'] === 'textarea';
            $clean = clean_text($v, $f['max_length'] ?? ($multiline ? 3000 : 300), $multiline);
            if ($clean === null) {
                $errors[$name] = 'Слишком длинный текст или недопустимые символы.';
                return is_string($v) ? $v : '';
            }
            if ($clean === '' && empty($f['optional'])) {
                $errors[$name] = 'Поле не может быть пустым.';
            } elseif (isset($f['pattern']) && !preg_match($f['pattern'], $clean)) {
                $errors[$name] = 'Неверный формат — см. подсказку.';
            }
            return $clean;
    }
}

function validate_all(mixed $post, array $blocks): array
{
    $values = [];
    $errors = [];
    foreach ($blocks as $block => $b) {
        foreach ($b['fields'] as $key => $f) {
            // картинку меняет только загрузка файла — из формы её значение не берём
            $values[$block][$key] = $f['type'] === 'image'
                ? content($block)[$key]
                : validate_field($f, $post[$block][$key] ?? '', "content[$block][$key]", $errors);
        }
    }
    return [$values, $errors];
}

function field_html(array $f, mixed $value, string $name, array $errors): string
{
    if ($f['type'] === 'list') {
        return list_html($f, is_array($value) ? $value : [], $name, $errors);
    }
    if ($f['type'] === 'image') {
        return image_html($f, $value, $name, $errors);
    }
    $id = 'f-' . preg_replace('/[^a-z0-9_]+/i', '-', $name);
    $value = is_string($value) ? $value : '';
    $error = $errors[$name] ?? null;
    $attrs = ' id="' . $id . '" name="' . e($name) . '"' . ($error ? ' aria-invalid="true"' : '');
    $required = empty($f['optional']) ? ' required' : '';
    switch ($f['type']) {
        case 'textarea':
            $input = '<textarea class="field__input" rows="3"' . $attrs . $required . '>' . e($value) . '</textarea>';
            break;
        case 'rating':
            $options = '';
            foreach (['5', '4', '3', '2', '1'] as $n) {
                $options .= '<option value="' . $n . '"' . ($n === $value ? ' selected' : '') . '>' . str_repeat('★', (int) $n) . str_repeat('☆', 5 - (int) $n) . ' ' . $n . '</option>';
            }
            $input = '<select class="field__input"' . $attrs . '>' . $options . '</select>';
            break;
        default:
            $extra = match ($f['type']) {
                'url' => ' inputmode="url" spellcheck="false" autocomplete="off"',
                'money' => ' inputmode="numeric" autocomplete="off"',
                default => '',
            };
            $input = '<input class="field__input" type="text" value="' . e($value) . '"' . $attrs . $required . $extra . '>';
    }
    return '<div class="field' . ($f['type'] === 'textarea' ? ' field--wide' : '') . '">'
        . '<label class="field__label" for="' . $id . '">' . e($f['label']) . '</label>'
        . (isset($f['hint']) ? '<p class="field__hint">' . e($f['hint']) . '</p>' : '')
        . $input
        . ($error ? '<p class="field__error">' . e($error) . '</p>' : '')
        . '</div>';
}

/** Картинка: превью текущей и кнопка замены; файл уходит в upload[блок][поле]. */
function image_html(array $f, array $img, string $name, array $errors): string
{
    $id = 'f-' . preg_replace('/[^a-z0-9_]+/i', '-', $name);
    $error = $errors[$name] ?? null;
    $size = end($img['w']) . '×' . $img['height'] . ' px';
    return '<div class="field field--wide">'
        . '<label class="field__label" for="' . $id . '">' . e($f['label']) . '</label>'
        . (isset($f['hint']) ? '<p class="field__hint">' . e($f['hint']) . '</p>' : '')
        . '<div class="image-field' . (!empty($f['alpha']) ? ' image-field--alpha' : '') . '">'
        . '<img class="image-field__preview" src="' . e("{$img['src']}-{$img['w'][0]}.webp") . '" alt="" data-image-preview>'
        . '<div class="image-field__body">'
        . '<p class="image-field__name" data-image-name>Сейчас: ' . $size . '</p>'
        . '<label class="list__add image-field__btn">' . icon('image-up', '', 18) . 'Заменить картинку'
        . '<input class="image-field__input" type="file" id="' . $id . '" name="' . e(preg_replace('/^content/', 'upload', $name)) . '"'
        . ' accept="image/jpeg,image/png,image/webp,image/avif" data-image-input></label>'
        . '<p class="field__hint">Новая картинка появится на сайте после «Сохранить».</p>'
        . '</div></div>'
        . ($error ? '<p class="field__error">' . e($error) . '</p>' : '')
        . '</div>';
}

function list_html(array $f, array $items, string $name, array $errors): string
{
    $row = function (array $item, string $rowName) use ($f, $errors): string {
        $fields = '';
        foreach ($f['fields'] as $key => $sub) {
            $fields .= field_html($sub, $item[$key] ?? '', "{$rowName}[$key]", $errors);
        }
        return '<div class="list__item" data-list-item>'
            . '<div class="list__fields">' . $fields . '</div>'
            . '<div class="list__tools">'
            . '<button type="button" class="tool" data-list-up aria-label="Выше" title="Выше">' . icon('chevron-up', '', 18) . '</button>'
            . '<button type="button" class="tool" data-list-down aria-label="Ниже" title="Ниже">' . icon('chevron-down', '', 18) . '</button>'
            . '<button type="button" class="tool tool--danger" data-list-remove aria-label="Удалить" title="Удалить">' . icon('trash', '', 18) . '</button>'
            . '</div></div>';
    };
    $html = '<div class="field field--wide list" id="list-' . trim(preg_replace('/[^a-z0-9]+/i', '-', $name), '-') . '" data-list>'
        . '<p class="field__label">' . e($f['label']) . '</p>'
        . (isset($f['hint']) ? '<p class="field__hint">' . e($f['hint']) . '</p>' : '')
        . (isset($errors[$name]) ? '<p class="field__error">' . e($errors[$name]) . '</p>' : '')
        . '<div class="list__items" data-list-items>';
    foreach (array_values($items) as $i => $item) {
        $html .= $row(is_array($item) ? $item : [], "{$name}[$i]");
    }
    return $html . '</div>'
        . '<template data-list-template>' . $row([], "{$name}[__i__]") . '</template>'
        . '<button type="button" class="list__add" data-list-add>' . icon('plus', '', 18) . 'Добавить ' . e($f['item']) . '</button>'
        . '</div>';
}

$https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
session_name('admin_sid');
session_set_cookie_params(['path' => ADMIN_URL, 'httponly' => true, 'samesite' => 'Strict', 'secure' => $https]);
session_start();
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

if (!isset(ADMIN_SECTIONS[$url])) {
    admin_redirect();
}
[$group, $sectionTitle] = ADMIN_SECTIONS[$url];
$blocks = schema_group($group);

$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
$flash = $_SESSION['flash'] ?? null;
$flashError = $_SESSION['flash_error'] ?? null;
$story = $_SESSION['story'] ?? [];
$kitsRange = $_SESSION['kits_range'] ?? null; // только что выпущенные комплекты — их и предложить скачать
unset($_SESSION['flash'], $_SESSION['flash_error'], $_SESSION['story'], $_SESSION['kits_range']);
$loginError = null;
$values = null;
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($csrf, (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('Сессия устарела. Вернитесь назад и обновите страницу.');
    }
    $action = $_POST['action'] ?? '';
    if ($action === 'login') {
        $loginError = admin_login(trim((string) ($_POST['login'] ?? '')), (string) ($_POST['password'] ?? ''));
        if ($loginError === null) {
            admin_redirect($url);
        }
    } elseif ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        admin_redirect();
    } elseif ($action === 'chat_delete' && isset($_SESSION['admin'])) {
        chat_delete((int) ($_POST['id'] ?? 0));
        $_SESSION['flash'] = 'Сообщение удалено.';
        admin_redirect(ADMIN_URL . 'chaty/');
    } elseif ($action === 'chat_add' && isset($_SESSION['admin'])) {
        $story = array_map(fn($v) => is_string($v) ? $v : '', (array) ($_POST['story'] ?? []));
        $err = chat_add_story((int) ($story['chapter'] ?? 0), $story['date'] ?? '', $story['author'] ?? '', $story['title'] ?? '', $story['text'] ?? '');
        if ($err === null) {
            $_SESSION['flash'] = 'Опыт добавлен в чат главы.';
        } else {
            $_SESSION['flash_error'] = $err;
            $_SESSION['story'] = $story;
        }
        admin_redirect(ADMIN_URL . 'chaty/#story');
    } elseif ($action === 'client_password' && isset($_SESSION['admin'])) {
        $client = client_by_id((int) ($_POST['id'] ?? 0));
        $custom = trim((string) ($_POST['password'] ?? ''));
        if (!$client) {
            $_SESSION['flash_error'] = 'Покупатель не найден.';
        } elseif ($custom !== '' && (strlen($custom) < 8 || strlen($custom) > 200)) {
            $_SESSION['flash_error'] = 'Свой пароль — от 8 символов. Или оставьте поле пустым, и пароль придумается сам.';
        } else {
            $password = client_new_password((int) $client['id'], $custom !== '' ? $custom : null);
            $email = $client['email'] !== '' ? $client['email'] : (filter_var($client['login'], FILTER_VALIDATE_EMAIL) ? $client['login'] : '');
            $sent = $email !== '' && access_mail(['email' => $email, 'name' => $client['name'] === 'Участник' ? '' : $client['name']], $password, 'reissue');
            // пароль показываем один раз — чтобы продиктовать покупателю, если письмо не дошло
            $_SESSION['flash'] = "Новый пароль для {$client['login']}: $password — "
                . ($sent ? "письмо отправлено на $email." : 'письмо не ушло, передайте пароль покупателю сами.');
        }
        admin_redirect(ADMIN_URL . 'pokupateli/');
    } elseif ($action === 'client_access' && isset($_SESSION['admin'])) {
        $client = client_by_id((int) ($_POST['id'] ?? 0));
        $open = ($_POST['access'] ?? '') === 'open';
        if ($client) {
            client_set_access((int) $client['id'], $open);
            $_SESSION['flash'] = ($open ? 'Доступ открыт: ' : 'Доступ закрыт: ') . $client['login'];
        }
        admin_redirect(ADMIN_URL . 'pokupateli/');
    } elseif ($action === 'doctor_kits' && isset($_SESSION['admin'])) {
        $n = (int) ($_POST['count'] ?? 0);
        $range = $n >= 1 && $n <= DOCTOR_KITS_MAX ? doctor_kits_create($n) : null;
        if ($range) {
            $_SESSION['flash'] = "Выпущено комплектов: $n (№ {$range[0]}–{$range[1]}). Листовки и буклеты с их кодами — во вкладке «Макеты для печати».";
            $_SESSION['kits_range'] = $range;
        } else {
            $_SESSION['flash_error'] = $n >= 1 && $n <= DOCTOR_KITS_MAX ? 'Свободных четырёхзначных кодов не хватает на столько комплектов.' : 'Укажите число комплектов от 1 до ' . DOCTOR_KITS_MAX . '.';
        }
        admin_redirect(ADMIN_URL . 'vrachi/#kits');
    } elseif ($action === 'doctor_save' && isset($_SESSION['admin'])) {
        $id = (int) ($_POST['id'] ?? 0);
        $err = doctor_save($id, $_POST);
        $err === null ? $_SESSION['flash'] = "Комплект №$id: данные сохранены." : $_SESSION['flash_error'] = "Комплект №$id: $err";
        admin_redirect(ADMIN_URL . "vrachi/#kit-$id");
    } elseif ($action === 'doctor_devices' && isset($_SESSION['admin'])) {
        $id = (int) ($_POST['id'] ?? 0);
        doctor_reset_devices($id) ? $_SESSION['flash'] = "Комплект №$id: устройства врача сброшены — он войдёт заново по почте и паролю." : $_SESSION['flash_error'] = "Комплект №$id: доступ врача не активирован.";
        admin_redirect(ADMIN_URL . "vrachi/#kit-$id");
    } elseif ($action === 'layout_upload' && isset($_SESSION['admin'])) {
        $kind = (string) ($_POST['kind'] ?? '');
        $err = layout_upload($kind, $_FILES['pdf'] ?? [], (string) ($_POST['meta'] ?? ''));
        $err === null ? $_SESSION['flash'] = (LAYOUTS[$kind]['title'] ?? 'Макет') . ': заготовка загружена. Проверьте места для QR и кода на предпросмотре.' : $_SESSION['flash_error'] = $err;
        admin_redirect(ADMIN_URL . "makety/#layout-$kind");
    } elseif ($action === 'layout_slots' && isset($_SESSION['admin'])) {
        $kind = (string) ($_POST['kind'] ?? '');
        $layout = isset(LAYOUTS[$kind]) ? layout_get($kind) : null;
        [$slots, $err] = $layout ? layout_slots_from_post($_POST, $layout) : [null, 'Сначала загрузите заготовку.'];
        if ($err === null) {
            $layout['slots'] = $slots;
            layout_save($kind, $layout);
            $_SESSION['flash'] = LAYOUTS[$kind]['title'] . ': места для QR и кода сохранены.';
        } else {
            $_SESSION['flash_error'] = $err;
        }
        admin_redirect(ADMIN_URL . "makety/#layout-$kind");
    } elseif ($action === 'doctor_delete' && isset($_SESSION['admin'])) {
        $id = (int) ($_POST['id'] ?? 0);
        doctor_delete($id)
            ? $_SESSION['flash'] = "Комплект №$id удалён. Его коды больше не работают и никому не выдаются."
            : $_SESSION['flash_error'] = "Комплект №$id нельзя удалить: по нему есть доступ врача, оплаты или выплаты. Используйте «Завершить сотрудничество».";
        admin_redirect(ADMIN_URL . 'vrachi/#doctors');
    } elseif ($action === 'doctor_unlink' && isset($_SESSION['admin'])) {
        $id = (int) ($_POST['id'] ?? 0);
        $login = doctor_unlink($id);
        $login !== null
            ? $_SESSION['flash'] = "Комплект №$id: аккаунт $login отвязан, его доступ закрыт. Выдайте врачу новый код — старый мог узнать посторонний."
            : $_SESSION['flash_error'] = "Комплект №$id: доступ врача не активирован.";
        admin_redirect(ADMIN_URL . "vrachi/#kit-$id");
    } elseif ($action === 'doctor_code' && isset($_SESSION['admin'])) {
        $id = (int) ($_POST['id'] ?? 0);
        $code = doctor_new_access_code($id);
        $code !== null ? $_SESSION['flash'] = "Комплект №$id: новый код врача — $code. Старый больше не действует; новый буклет — во вкладке «Макеты для печати»." : $_SESSION['flash_error'] = "Комплект №$id: выдать новый код не удалось.";
        admin_redirect(ADMIN_URL . "vrachi/#kit-$id");
    } elseif ($action === 'doctor_payout' && isset($_SESSION['admin'])) {
        $id = (int) ($_POST['id'] ?? 0);
        $err = doctor_payout_add($id, $_POST);
        $err === null ? $_SESSION['flash'] = "Комплект №$id: перевод отмечен." : $_SESSION['flash_error'] = "Комплект №$id: $err";
        admin_redirect(ADMIN_URL . "vrachi/#kit-$id");
    } elseif ($action === 'doctor_payout_delete' && isset($_SESSION['admin'])) {
        $kit = doctor_payout_delete((int) ($_POST['payout'] ?? 0));
        $kit !== null ? $_SESSION['flash'] = "Комплект №$kit: выплата удалена." : $_SESSION['flash_error'] = 'Выплата не найдена.';
        admin_redirect(ADMIN_URL . 'vrachi/' . ($kit !== null ? "#kit-$kit" : ''));
    } elseif ($action === 'doctor_end' && isset($_SESSION['admin'])) {
        $id = (int) ($_POST['id'] ?? 0);
        $end = ($_POST['end'] ?? '') === '1';
        doctor_set_ended($id, $end)
            ? $_SESSION['flash'] = "Комплект №$id: " . ($end ? 'сотрудничество завершено, депо — к выплате.' : 'сотрудничество возобновлено, коды снова действуют.')
            : $_SESSION['flash_error'] = "Комплект №$id: ничего не изменилось.";
        admin_redirect(ADMIN_URL . "vrachi/#kit-$id");
    } elseif ($action === 'refund' && isset($_SESSION['admin'])) {
        $id = (int) ($_POST['id'] ?? 0);
        [$msg, $ok] = refund_order($id, (int) ($_POST['expect'] ?? -1));
        $ok ? $_SESSION['flash'] = $msg : $_SESSION['flash_error'] = $msg;
        admin_redirect(ADMIN_URL . 'pokupateli/#order-' . $id);
    } elseif ($action === 'review' && isset($_SESSION['admin'])) {
        [$do, $id] = explode(':', (string) ($_POST['review'] ?? '')) + ['', 0];
        $id = (int) $id;
        if ($do === 'delete') {
            review_delete($id);
            $_SESSION['flash'] = 'Отзыв удалён.';
        } else {
            $_SESSION['flash'] = review_approve($id) ? 'Отзыв опубликован — он первый в разделе «Опубликованные».' : 'Этого отзыва уже нет в очереди.';
        }
        admin_redirect(ADMIN_URL . 'otzyvy/#moderation');
    } elseif ($action === 'save' && isset($_SESSION['admin'])) {
        // сохраняется только открытый раздел — блоки других разделов в форме не участвуют и не трогаются
        [$values, $errors] = validate_all($_POST['content'] ?? [], $blocks);
        // «Цена»: скидка по промокоду должна быть меньше цены — иначе к оплате 0 ₽ или меньше
        if (isset($values['price'], $values['promo']) && !$errors && (int) $values['promo']['discount'] >= (int) $values['price']['amount']) {
            $errors['content[promo][discount]'] = 'Скидка должна быть меньше цены доступа (' . $values['price']['amount'] . ' ₽).';
        }
        // картинки обрабатываем, только когда остальные поля в порядке, — иначе файл пришлось бы выбирать заново впустую
        $replaced = [];
        $created = [];
        if (!$errors) {
            foreach ($blocks as $block => $b) {
                foreach ($b['fields'] as $key => $f) {
                    if ($f['type'] === 'image' && ($img = upload_image($f, $block, $key, $errors))) {
                        $replaced[] = $values[$block][$key];
                        $created[] = $values[$block][$key] = $img;
                    }
                }
            }
        }
        if ($errors) {
            array_map('delete_image', $created);
        } else {
            db()->beginTransaction();
            foreach ($values as $block => $data) {
                save_content($block, $data);
            }
            db()->commit();
            array_map('delete_image', $replaced);
            $_SESSION['flash'] = 'Изменения сохранены в ' . date('H:i');
            // в «Отзывах» возвращаемся в ту же панель
            $pane = preg_replace('/[^a-z]/', '', (string) ($_POST['pane'] ?? ''));
            admin_redirect($url . ($pane !== '' ? "#$pane" : ''));
        }
    }
}

if (!isset($_SESSION['admin'])) {
    if (isset($_GET['part'])) {
        http_response_code(401);
        exit;
    }
    require __DIR__ . '/views/login.php';
    exit;
}

// «Покупатели»: подтверждение возврата — расчёт по живым данным ЮKassa, кнопка «Вернуть»
$refundView = null;
if ($group === 'clients' && isset($_GET['vozvrat'])) {
    $q = payment_db()->prepare('SELECT * FROM orders WHERE id = ?');
    $q->execute([(int) $_GET['vozvrat']]);
    $o = $q->fetch();
    // возврат в обработке у ЮKassa — сначала сверить: мог пройти или отмениться
    if ($o && $o['refund_status'] === 'pending' && $o['refund_id'] !== null && $o['refunded_at'] === null) {
        refund_check($o);
        $q->execute([(int) $_GET['vozvrat']]);
        $o = $q->fetch();
    }
    if ($o) {
        $retry = $o['refund_status'] === 'pending' && $o['refunded_at'] === null;
        $refundView = $retry ? [$o, ['income' => (int) $o['refund_kopecks'], 'paid' => (int) $o['amount'] * 100, 'fee' => (int) $o['amount'] * 100 - (int) $o['refund_kopecks']], null, true] : [$o, ...refund_preview($o), false];
    }
}

// «Макеты»: заготовка PDF (для сборки и предпросмотра) и данные комплектов — браузер админа накладывает на заготовку QR и коды
if ($group === 'layouts' && isset($_GET['template']) && isset(LAYOUTS[$_GET['template']])) {
    $file = layout_dir() . '/' . $_GET['template'] . '.pdf';
    if (!layout_get($_GET['template'])) {
        http_response_code(404);
        exit;
    }
    header('Content-Type: application/pdf');
    header('Cache-Control: no-store');
    readfile($file);
    exit;
}
if ($group === 'layouts' && isset($_GET['kits'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $from = max(1, (int) ($_GET['from'] ?? 1));
    $to = (int) ($_GET['to'] ?? 0) ?: PHP_INT_MAX;
    exit(json_encode(['kits' => layout_kits($from, $to), 'layouts' => array_map(fn($k) => layout_get($k), array_combine(array_keys(LAYOUTS), array_keys(LAYOUTS)))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

// «Обновить» в модерации: свежая очередь без перезагрузки страницы
if (($_GET['part'] ?? '') === 'moderation') {
    $queue = review_queue();
    ob_start();
    require __DIR__ . '/views/moderation.php';
    header('Content-Type: application/json; charset=utf-8');
    exit(json_encode(['count' => count($queue), 'html' => ob_get_clean(), 'time' => date('H:i')], JSON_UNESCAPED_UNICODE));
}

if ($values === null) {
    foreach ($blocks as $block => $b) {
        $values[$block] = content($block);
    }
}
require __DIR__ . '/views/editor.php';
