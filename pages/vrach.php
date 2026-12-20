<?php
// Код врача (код №1) из буклета: QR ведёт сюда (/vrach/?k=код), можно ввести и руками.
// Врач указывает почту — открывается бесплатный бессрочный доступ, пароль приходит письмом и показывается здесь (doctors.php).
// Страницы нет в меню и в sitemap, noindex — на публичном сайте врачей не видно.
if (PHP_SAPI === 'cli') {
    return; // в статической сборке нет — нужен сервер с PHP
}
$support = content('footer')['email'];
$page['title'] = 'Доступ для врача — ' . content('site')['name'];
$page['description'] = 'Активация кода врача.';
$page['scripts'][] = '/assets/js/login.js';
$code = preg_replace('/\D+/', '', is_string($_POST['code'] ?? $_GET['k'] ?? null) ? substr($_POST['code'] ?? $_GET['k'], 0, 20) : '');
// секрет из QR буклета: с ним код активируется сразу; введённый руками код — только у комплекта, выданного в админке
$secret = preg_replace('/[^a-z0-9]+/', '', is_string($_POST['t'] ?? $_GET['t'] ?? null) ? substr($_POST['t'] ?? $_GET['t'], 0, 20) : '');
$email = '';
$name = '';
$error = null;
$done = null; // [почта, пароль, письмо ушло]
$me = current_client();
if ($me && current_doctor()) {
    header('Location: /kabinet/', true, 303);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = clean_text($_POST['email'] ?? '', 254, false) ?? '';
    $name = clean_text($_POST['name'] ?? '', 60, false) ?? '';
    if (!same_origin()) {
        $error = 'Обновите страницу и попробуйте ещё раз.';
    } elseif (($_POST['website'] ?? '') !== '') {
        $error = 'Обновите страницу и попробуйте ещё раз.';
    } elseif (($_POST['personal'] ?? '') !== '1') {
        $error = 'Нужно согласие на обработку персональных данных.';
    } else {
        [$error, $password] = doctor_activate($code, $secret, $email, $name, $_SERVER['REMOTE_ADDR'] ?? '');
        if ($error === null) {
            $sent = access_mail(['email' => $email, 'name' => $name], $password, 'doctor');
            // сразу войти на этом устройстве — оно станет первым из трёх; не вышло (лимит входов) — войдёт сам по данным ниже
            $done = [$email, $password, $sent, client_login($email, $password) === null];
        }
    }
}
?>
<section class="login login--pay" aria-labelledby="doctor-title">
<div class="container login__grid">
<div class="login__card">
<?php if ($done): ?>
<h1 class="login__title" id="doctor-title">Доступ <span class="text-accent">открыт</span></h1>
<div class="login__form">
<div class="login__notice" role="status"><?= icon('badge-check', '', 20) ?><p><?= e(typo('Видеогид открыт бессрочно. Смотреть можно с ' . DOCTOR_DEVICES . ' устройств' . ($done[3] ? ' — это устройство уже первое.' : '.') . ($done[2] ? " Логин и пароль отправлены на {$done[0]} — если письма нет, проверьте «Спам»." : ' Письмо отправить не удалось — сохраните данные ниже.'))) ?></p></div>
<dl class="doctor-creds">
<div><dt>Адрес входа</dt><dd><?= e(mail_login_address()) ?></dd></div>
<div><dt>Логин</dt><dd><?= e($done[0]) ?></dd></div>
<div><dt>Пароль</dt><dd><code><?= e($done[1]) ?></code></dd></div>
</dl>
<a class="btn login__submit" href="<?= $done[3] ? '/kabinet/' : '/vhod/' ?>"><?= icon('play', '', 18) ?><?= $done[3] ? 'Смотреть видеогид' : 'Войти' ?></a>
</div>
<?php else: ?>
<h1 class="login__title" id="doctor-title">Доступ <span class="text-accent">для врача</span></h1>
<p class="login__lead"><?= e(typo('Введите код из вашего буклета и почту — откроем полный видеогид бесплатно и бессрочно, чтобы вы знали, что увидят ваши пациентки. Пароль придёт на почту.')) ?></p>
<form class="login__form" method="post" action="/vrach/">
<input type="hidden" name="t" value="<?= e($secret) ?>">
<?php if ($error !== null): ?>
<div class="login__notice login__notice--error" role="alert"><?= icon('info', '', 20) ?><p><?= e(typo($error)) ?></p></div>
<?php endif; ?>
<label class="login__field">
<span class="login__label">Код врача</span>
<input class="login__input pay-promo__input ym-disable-keys" type="text" name="code" inputmode="numeric" maxlength="6" autocomplete="off" placeholder="4 цифры" value="<?= e($code) ?>" required>
</label>
<label class="login__field">
<span class="login__label">Почта</span>
<input class="login__input ym-disable-keys" type="email" name="email" autocomplete="email" autocapitalize="none" spellcheck="false" placeholder="you@mail.ru" maxlength="254" value="<?= e($email) ?>" required>
</label>
<label class="login__field">
<span class="login__label">Имя <small>(по желанию)</small></span>
<input class="login__input ym-disable-keys" type="text" name="name" autocomplete="name" maxlength="60" value="<?= e($name) ?>" placeholder="Как к вам обращаться">
</label>
<div class="review-form__hp" aria-hidden="true"><label>Сайт <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>
<label class="login__check"><input type="checkbox" name="personal" value="1" required<?= ($_POST['personal'] ?? '') === '1' ? ' checked' : '' ?>><span>Даю <a href="<?= e(legal_consents()['personal']['path']) ?>" target="_blank">согласие на обработку персональных данных</a></span></label>
<button class="btn login__submit" type="submit"><?= icon('lock', 'lock-open') ?>Открыть доступ</button>
</form>
<p class="login__alt">Код уже активирован? <a href="/vhod/">Войти</a><?= $support !== '' ? ' · Вопросы: <a href="mailto:' . e($support) . '">' . e($support) . '</a>' : '' ?></p>
<?php endif; ?>
</div>
<div class="login__side" aria-hidden="true">
<?= picture(content('hero')['image'], '45vw', '', 'loading="lazy" decoding="async"', 'login__bg') ?>
</div>
</div>
</section>
