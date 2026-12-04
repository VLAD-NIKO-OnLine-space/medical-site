<?php
// Задать пароль: по одноразовой ссылке из письма (?t=токен) — новый пароль и сразу вход в кабинет.
// Без ссылки — «Забыли пароль?»: письмо со ссылкой на почту, если такой клиент есть (payment.php).
if (PHP_SAPI === 'cli') {
    return; // в статической сборке нет — нужен сервер с PHP
}
$token = $_POST['t'] ?? $_GET['t'] ?? '';
$token = is_string($token) ? $token : '';
$support = content('footer')['email'];
$page['title'] = 'Пароль для входа — ' . content('site')['name'];
$page['description'] = 'Задать пароль для входа в личный кабинет.';
$page['scripts'][] = '/assets/js/login.js';
$error = null;
$sent = false;
$valid = $token !== '' && password_token_client($token) !== null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!same_origin()) {
        $error = 'Обновите страницу и попробуйте ещё раз.';
    } elseif ($token !== '') {
        $error = password_reset($token, (string) ($_POST['password'] ?? ''), (string) ($_POST['password2'] ?? ''));
        if ($error === null) {
            header('Location: /kabinet/', true, 303);
            exit;
        }
        $valid = password_token_client($token) !== null;
    } elseif (($_POST['website'] ?? '') === '') { // не пусто — бот, делаем вид, что письмо ушло
        password_forgot(clean_text($_POST['email'] ?? '', 254, false) ?? '', $_SERVER['REMOTE_ADDR'] ?? '');
        $sent = true;
    }
}
$notice = static function (string $text, bool $bad = false): string {
    return '<div class="login__notice' . ($bad ? ' login__notice--error' : '') . '" role="' . ($bad ? 'alert' : 'status') . '">' . icon('info', '', 20) . '<p>' . e(typo($text)) . '</p></div>';
};
?>
<section class="login" aria-labelledby="password-title">
<div class="container login__grid">
<div class="login__card">
<?php if ($token !== ''): ?>
<h1 class="login__title" id="password-title">Пароль <span class="text-accent">для входа</span></h1>
<?php if (!$valid): ?>
<div class="login__form">
<?= $notice('Ссылка устарела или уже использована. Запросите новую — придёт на почту.', true) ?>
<a class="btn login__submit" href="/parol/"><?= icon('mail') ?>Получить новую ссылку</a>
</div>
<?php else: ?>
<p class="login__lead"><?= e(typo('Придумайте пароль от 8 символов. Дальше входите на сайт по почте и этому паролю.')) ?></p>
<form class="login__form" method="post" action="/parol/" data-login-form>
<?php if ($error !== null): ?>
<?= $notice($error, true) ?>
<?php endif; ?>
<input type="hidden" name="t" value="<?= e($token) ?>">
<div class="login__field">
<label class="login__label" for="login-password">Новый пароль</label>
<div class="login__password">
<input class="login__input" id="login-password" type="password" name="password" autocomplete="new-password" minlength="8" maxlength="200" required>
<button class="login__eye" type="button" data-password-toggle aria-label="Показать пароль" aria-pressed="false"><?= icon('eye', '', 20) ?><?= icon('eye-off', '', 20) ?></button>
</div>
</div>
<label class="login__field">
<span class="login__label">Пароль ещё раз</span>
<input class="login__input" type="password" name="password2" autocomplete="new-password" minlength="8" maxlength="200" required>
</label>
<button class="btn login__submit" type="submit"><?= icon('door-closed', 'door-open') ?>Сохранить и войти</button>
</form>
<?php endif; ?>
<?php else: ?>
<h1 class="login__title" id="password-title">Забыли <span class="text-accent">пароль?</span></h1>
<?php if ($sent): ?>
<div class="login__form">
<?= $notice('Если эта почта есть среди покупателей, на неё отправлено письмо со ссылкой. Проверьте и папку «Спам».' . ($support !== '' ? " Письма нет в течение часа — напишите на $support." : '')) ?>
</div>
<?php else: ?>
<p class="login__lead"><?= e(typo('Укажите почту, на которую оформлен доступ, — пришлём ссылку, чтобы задать новый пароль.')) ?></p>
<form class="login__form" method="post" action="/parol/">
<?php if ($error !== null): ?>
<?= $notice($error, true) ?>
<?php endif; ?>
<label class="login__field">
<span class="login__label">Почта</span>
<input class="login__input" type="email" name="email" autocomplete="email" autocapitalize="none" spellcheck="false" placeholder="you@mail.ru" maxlength="254" required>
</label>
<div class="review-form__hp" aria-hidden="true"><label>Сайт <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
<button class="btn login__submit" type="submit"><?= icon('send') ?>Прислать ссылку</button>
</form>
<?php endif; ?>
<?php endif; ?>
<p class="login__alt">Вспомнили пароль? <a href="/vhod/">Войти</a></p>
</div>
<div class="login__side" aria-hidden="true">
<?= picture(content('hero')['image'], '45vw', '', 'loading="lazy" decoding="async"', 'login__bg') ?>
</div>
</div>
</section>
