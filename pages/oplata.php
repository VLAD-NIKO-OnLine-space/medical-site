<?php
// Покупка доступа: форма (почта, имя, три согласия — акцепт оферты, п. 1.2) → ЮKassa → возврат сюда с ?zakaz=ID.
// Страница возврата сама сверяет платёж с ЮKassa: доступ откроется, даже если уведомление задержалось (payment.php).
if (PHP_SAPI === 'cli') {
    return; // в статической сборке оплаты нет — нужен сервер с PHP
}
// тестовый магазин: /oplata/?tester=ключ из payment-config.php открывает оплату этому браузеру на 30 дней
$tester = $_GET['tester'] ?? null;
if (is_string($tester) && payment_test_mode() && strlen(payment_config()['tester_key']) >= 16 && hash_equals(payment_config()['tester_key'], $tester)) {
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off';
    setcookie('bo_tester', $tester, ['expires' => time() + 30 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => $https]);
    header('Location: /oplata/', true, 303);
    exit;
}
if (!payment_enabled()) {
    header('Location: /#dostup', true, 303);
    exit;
}
$a = content('access');
$support = content('footer')['email'];
$page['title'] = 'Оплата доступа — ' . content('site')['name'];
$page['description'] = 'Оплата доступа к видеогиду.';
$page['scripts'][] = '/assets/js/login.js';
$error = null;
$form = ['email' => '', 'name' => '', 'promo' => ''];
$order = null;
$status = null;
$passwordLink = null;
$me = current_client();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$error, $form] = payment_submit($_POST);
} elseif (isset($_GET['zakaz'])) {
    $order = payment_order_for_browser((int) $_GET['zakaz']);
    if ($order) {
        $status = match (true) {
            $order['status'] === 'succeeded' => 'succeeded',
            $order['payment_id'] === null => 'error', // платёж в ЮKassa так и не создан
            default => payment_sync($order),
        };
        if ($status === 'succeeded') {
            $q = payment_db()->prepare('SELECT new_client, client_id, mailed FROM orders WHERE id = ?');
            $q->execute([$order['id']]);
            $order = $q->fetch() + $order;
            // логин и пароль ушли письмом; не ушло — новому клиенту даём задать пароль прямо здесь
            if ($order['new_client'] && !$order['mailed']) {
                $passwordLink = '/parol/?t=' . password_token((int) $order['client_id']);
            }
        }
    }
} elseif (client_has_access($me)) {
    header('Location: /kabinet/', true, 303);
    exit;
} else {
    $form['promo'] = promo_current(); // из QR — уже стоит в поле
}
$amount = price_text();
$discount = promo_enabled() ? promo_discount() : 0;
$full = payment_amount();
// сумма со скидкой видна сразу, если в поле 4 цифры (как в login.js); действует ли код — проверяет payment_submit()
$promoBad = !empty($form['promo_bad']); // промокод только что отклонён — суммы со скидкой не показываем, пока его не исправят
$promoOk = $discount > 0 && strlen($form['promo']) === 4 && !$promoBad;
$consents = [
    'offer' => ['Принимаю условия ', 'публичной оферты', '/usloviya/'],
    'privacy' => ['Ознакомлен(а) с ', 'политикой обработки персональных данных', '/konfidencialnost/'],
    'personal' => ['Даю ', 'согласие на обработку персональных данных', legal_consents()['personal']['path']],
];
$notice = static function (string $text, bool $bad = false): string {
    return '<div class="login__notice' . ($bad ? ' login__notice--error' : '') . '" role="' . ($bad ? 'alert' : 'status') . '">' . icon('info', '', 20) . '<p>' . e(typo($text)) . '</p></div>';
};
?>
<section class="login login--pay" aria-labelledby="pay-title">
<div class="container login__grid">
<div class="login__card">
<?php if (isset($_GET['zakaz'])): ?>
<h1 class="login__title" id="pay-title"><?= $status === 'succeeded' ? 'Оплата <span class="text-accent">прошла</span>' : 'Оплата <span class="text-accent">доступа</span>' ?></h1>
<div class="login__form">
<?php if (!$order): ?>
<?= $notice('Этот заказ открыт в другом браузере. Если вы оплатили доступ, письмо с данными для входа придёт на почту, указанную при оплате.' . ($support !== '' ? " Если письма нет в течение часа, напишите на $support." : '')) ?>
<a class="btn login__submit" href="/vhod/"><?= icon('door-closed', 'door-open') ?>Войти</a>
<?php elseif ($status === 'succeeded' && $order['refunded_at'] !== null): ?>
<?= $notice('По этому заказу деньги возвращены, доступ закрыт.' . ($support !== '' ? " Вопросы — на $support." : '')) ?>
<?php elseif ($status === 'succeeded'): ?>
<?= $notice('Спасибо за покупку! Доступ открыт. ' . match (true) {
    $order['mailed'] && $order['new_client'] => "Логин и пароль для входа отправлены на {$order['email']} — если письма нет, проверьте папку «Спам». Кассовый чек пришлёт ЮKassa.",
    (bool) $order['mailed'] => "Письмо отправлено на {$order['email']}, кассовый чек пришлёт ЮKassa.",
    $passwordLink !== null => "Письмо с паролем на {$order['email']} отправить не удалось — задайте пароль прямо здесь, логином будет ваша почта. Кассовый чек пришлёт ЮKassa.",
    default => "Кассовый чек ЮKassa пришлёт на {$order['email']}.",
}) ?>
<?php if ($passwordLink): ?>
<a class="btn login__submit" href="<?= e($passwordLink) ?>"><?= icon('lock', 'lock-open') ?>Задать пароль</a>
<?php elseif ($order['mailed'] && $order['new_client'] && !$me): ?>
<a class="btn login__submit" href="/vhod/"><?= icon('door-closed', 'door-open') ?>Войти</a>
<?php else: ?>
<a class="btn login__submit" href="/kabinet/"><?= icon('door-closed', 'door-open') ?>В кабинет</a>
<?php endif; ?>
<?php elseif ($status === 'canceled' || $status === 'error'): ?>
<?= $notice('Оплата не прошла, деньги не списаны. Можно попробовать ещё раз — другой картой или через СБП.', true) ?>
<a class="btn login__submit" href="/oplata/"><?= icon('repeat') ?>Попробовать ещё раз</a>
<?php elseif ($status === 'mismatch'): ?>
<?= $notice('Не удалось подтвердить оплату автоматически.' . ($support !== '' ? " Напишите на $support, указав номер заказа {$order['id']}, — проверим и откроем доступ вручную." : ''), true) ?>
<?php else: ?>
<?= $notice($status === null ? 'Не удалось связаться с платёжным сервисом. Обновите страницу через минуту.' : 'Платёж ещё обрабатывается. Обычно это занимает до минуты — обновите страницу.') ?>
<a class="btn login__submit" href="/oplata/?zakaz=<?= (int) $order['id'] ?>"><?= icon('refresh-cw') ?>Обновить</a>
<?php endif; ?>
</div>
<?php else: ?>
<h1 class="login__title" id="pay-title">Оплата <span class="text-accent">доступа</span></h1>
<p class="login__lead"><?= e(typo($a['card_title'])) ?> — <strong><?= $amount ?></strong>. <?= e(typo('Оплата разовая, картой или через СБП на странице ЮKassa. На почту придут логин и пароль для входа в кабинет и кассовый чек.')) ?></p>
<form class="login__form" method="post" action="/oplata/" data-pay-form<?php if ($discount): ?> data-price="<?= $full ?>" data-discount="<?= $discount ?>"<?php endif; ?>>
<?php if (payment_test_mode()): ?>
<?= $notice('Тестовый магазин ЮKassa: деньги не списываются, платите тестовой картой. Эту форму видите только вы.') ?>
<?php endif; ?>
<?php if ($error !== null): ?>
<?= $notice($error, true) ?>
<?php endif; ?>
<label class="login__field">
<span class="login__label">Почта</span>
<input class="login__input ym-disable-keys" type="email" name="email" autocomplete="email" autocapitalize="none" spellcheck="false" placeholder="you@mail.ru" maxlength="254" value="<?= e($form['email']) ?>" required>
</label>
<label class="login__field">
<span class="login__label">Имя для чата <small>(по желанию)</small></span>
<input class="login__input ym-disable-keys" type="text" name="name" autocomplete="given-name" maxlength="60" value="<?= e($form['name']) ?>" aria-describedby="pay-name-hint">
<small class="login__hint" id="pay-name-hint">Так вас увидят другие участники в обсуждениях глав. Без имени — «Участник».</small>
</label>
<?php if ($discount): ?>
<?php /* промокод с листовки врача: из QR подставлен сам; проверяет сервер, скрипт только пересчитывает сумму на кнопке */ ?>
<div class="login__field pay-promo">
<label class="login__label" for="pay-promo">Промокод <small>(если есть)</small></label>
<div class="pay-promo__row">
<input class="login__input pay-promo__input ym-disable-keys" id="pay-promo" type="text" name="promo" inputmode="numeric" maxlength="6" autocomplete="off" placeholder="4 цифры" value="<?= e($form['promo']) ?>" aria-describedby="pay-promo-hint" data-promo<?= $promoBad ? ' aria-invalid="true" data-promo-bad' : '' ?>>
<p class="pay-promo__total" data-promo-total<?= $promoOk ? '' : ' hidden' ?>><s><?= e($amount) ?></s> <strong><?= e(rub($full - $discount)) ?></strong></p>
</div>
<small class="login__hint" id="pay-promo-hint"><?= e(typo('Промокод из 4 цифр — на листовке BestOncolog. С ним доступ стоит на ' . rub($discount) . ' меньше. Нет промокода — оставьте поле пустым.')) ?></small>
</div>
<?php endif; ?>
<div class="review-form__hp" aria-hidden="true"><label>Сайт <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
<?php foreach ($consents as $key => [$before, $link, $href]): ?>
<label class="login__check"><input type="checkbox" name="<?= $key ?>" value="1" required<?= ($_POST[$key] ?? '') === '1' ? ' checked' : '' ?>><span><?= e($before) ?><a href="<?= e($href) ?>" target="_blank"><?= e($link) ?></a></span></label>
<?php endforeach; ?>
<button class="btn login__submit" type="submit"><?= icon('lock', 'lock-open') ?>Оплатить <span data-pay-amount><?= e($promoOk ? rub($full - $discount) : $amount) ?></span></button>
</form>
<p class="login__alt">Уже есть доступ? <a href="/vhod/">Войти</a></p>
<?php endif; ?>
</div>
<div class="login__side" aria-hidden="true">
<?= picture(content('hero')['image'], '45vw', '', 'loading="lazy" decoding="async"', 'login__bg') ?>
</div>
</div>
</section>
