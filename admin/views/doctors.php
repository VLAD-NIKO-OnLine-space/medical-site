<?php
/* вкладка «Врачи»: выпуск комплектов кодов для типографии и данные врачей; у каждого комплекта своя форма */
$kits = doctor_kits();
$sales = doctor_sales();
$free = count(array_filter($kits, fn($k) => doctor_status($k) === 'свободен'));
$qrHref = fn(int $from, int $to, string $kind) => ADMIN_URL . "vrachi/?$kind=1&from=$from&to=$to";
?>
<div class="editor">
<?php if ($flash): ?>
<p class="alert alert--ok" role="status"><?= icon('check', '', 18) ?><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($flashError): ?>
<p class="alert alert--error" role="alert"><?= e($flashError) ?></p>
<?php endif; ?>
<section class="panel" id="kits">
<h2 class="panel__title">Выпустить комплекты для типографии</h2>
<p class="field__hint">Комплект — это два кода из 4 цифр с QR-кодами: <strong>код врача</strong> печатается на визитке врача (бесплатный доступ к видеогиду), <strong>промокод</strong> — на стопке визиток для его пациенток (скидка при оплате). Комплекты выпускаются заранее, без данных врача: ФИО и контакты вписываются ниже, когда врач согласится. Номер комплекта печатать не обязательно, но удобно — по нему комплект легко найти здесь.</p>
<form class="kits__form" method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_kits">
<label class="field kits__count">
<span class="field__label">Сколько комплектов</span>
<input class="field__input" type="number" name="count" min="1" max="<?= DOCTOR_KITS_MAX ?>" value="10" required>
</label>
<button class="admin-btn" type="submit"><?= icon('plus', '', 18) ?>Выпустить</button>
</form>
<?php if ($kitsRange): ?>
<p class="kits__files"><strong>Только что выпущены № <?= $kitsRange[0] ?>–<?= $kitsRange[1] ?>:</strong>
<a class="admin-btn admin-btn--soft" href="<?= e($qrHref($kitsRange[0], $kitsRange[1], 'csv')) ?>"><?= icon('arrow-down-to-line', '', 18) ?>Таблица для типографии (CSV)</a>
<a class="admin-btn admin-btn--soft" href="<?= e($qrHref($kitsRange[0], $kitsRange[1], 'print')) ?>" target="_blank"><?= icon('external-link', '', 18) ?>QR-коды для печати</a></p>
<?php endif; ?>
<?php if ($kits): ?>
<div class="kits__all">
<p class="kits__all-title">Все комплекты: <?= count($kits) ?>, свободных <?= $free ?></p>
<div class="kits__all-links">
<a class="admin-btn admin-btn--soft" href="<?= e($qrHref(1, 0, 'csv')) ?>"><?= icon('arrow-down-to-line', '', 18) ?>Таблица для типографии (CSV)</a>
<a class="admin-btn admin-btn--soft" href="<?= e($qrHref(1, 0, 'print')) ?>" target="_blank"><?= icon('external-link', '', 18) ?>QR-коды для печати</a>
</div>
<p class="field__hint">В таблице на каждый комплект — коды и ссылки, которые зашиты в QR: типография может сделать QR сама по этим ссылкам.</p>
</div>
<?php endif; ?>
</section>
<section class="panel" id="doctors">
<h2 class="panel__title">Комплекты и врачи <span class="badge badge--muted"><?= count($kits) ?></span></h2>
<?php if (!$kits): ?>
<p class="moderation__empty">Комплектов пока нет — выпустите первые выше.</p>
<?php else: ?>
<label class="buyers__search">
<input class="field__input" type="search" placeholder="Поиск: №, код, ФИО, почта" aria-label="Поиск комплекта" data-buyers-search>
</label>
<div class="buyers" data-buyers>
<?php foreach (array_reverse($kits) as $k): ?>
<?php $status = doctor_status($k); ?>
<?php $links = doctor_links($k); ?>
<article class="buyer kit" id="kit-<?= (int) $k['id'] ?>" data-buyer="<?= e("№{$k['id']} {$k['id']} {$k['access_code']} {$k['promo_code']} {$k['name']} {$k['email']} {$k['phone']}") ?>">
<div class="kit__head">
<p class="buyer__name"><strong>№ <?= (int) $k['id'] ?><?= $k['name'] !== '' ? ' · ' . e($k['name']) : '' ?></strong> <span class="buyer__status<?= $status === 'свободен' ? ' buyer__status--free' : '' ?>"><?= e($status) ?></span></p>
<p class="kit__date">Выпущен <?= date('d.m.Y', (int) $k['created_at']) ?></p>
</div>
<?php $sold = $sales[(int) $k['id']] ?? ['sales' => 0, 'bonus' => 0]; ?>
<p class="kit__sales<?= $sold['sales'] ? '' : ' kit__sales--none' ?>"><?= $sold['sales']
    ? 'Оплат по промокоду: <strong>' . $sold['sales'] . '</strong> · начислено бонусов: <strong>' . e(rub($sold['bonus'])) . '</strong>'
    : 'Оплат по промокоду пока нет' ?></p>
<?php if ($k['client_id'] !== null): ?>
<?php $acc = client_by_id((int) $k['client_id']); $devices = doctor_devices((int) $k['client_id']); ?>
<div class="kit__access">
<p class="kit__access-text"><?= icon('badge-check', '', 18) ?>Доступ врача: <strong><?= e($acc['login'] ?? '—') ?></strong> · устройств <strong><?= $devices ?> из <?= DOCTOR_DEVICES ?></strong></p>
<form method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_devices">
<input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
<button class="admin-btn admin-btn--ghost" type="submit"<?= $devices ? '' : ' disabled' ?> data-confirm="Сбросить устройства врача <?= e($acc['login'] ?? '') ?>? Он выйдет со всех устройств и войдёт заново по почте и паролю."><?= icon('refresh-cw', '', 18) ?>Сбросить устройства</button>
</form>
</div>
<?php endif; ?>
<div class="kit__codes">
<?php foreach (['doctor' => ['Код врача', 'визитка врача · бесплатный доступ', $k['access_code'], 'vrach'], 'patient' => ['Промокод', 'визитки пациенток · скидка', $k['promo_code'], 'promokod']] as $kind => [$label, $hint, $code, $file]): ?>
<div class="kit__ticket kit__ticket--<?= $kind ?>" data-qr-box>
<div class="kit__qr" data-qr="<?= e($links[$kind]) ?>" data-file="bestoncolog-<?= (int) $k['id'] ?>-<?= $file ?>-<?= e($code) ?>.svg" role="img" aria-label="QR: <?= e($links[$kind]) ?>"></div>
<div class="kit__ticket-body">
<p class="kit__label"><?= $label ?></p>
<p class="kit__code"><?= e($code) ?></p>
<p class="kit__hint"><?= $hint ?></p>
<button class="kit__save" type="button" data-qr-save><?= icon('arrow-down-to-line', '', 15) ?>SVG</button>
<?php if ($kind === 'doctor'): ?>
<?php /* визитку потеряли или код узнал посторонний: старый код перестаёт действовать, аккаунт врача остаётся */ ?>
<form method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_code">
<input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
<button class="kit__save" type="submit" data-confirm="Выдать новый код врача для комплекта №<?= (int) $k['id'] ?>? Код <?= e($code) ?> перестанет действовать — понадобится новая визитка."><?= icon('refresh-cw', '', 15) ?>Новый код</button>
</form>
<?php endif; ?>
</div>
</div>
<?php endforeach; ?>
</div>
<form class="kit__form" method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_save">
<input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
<input class="field__input" type="text" name="name" maxlength="120" value="<?= e($k['name']) ?>" placeholder="ФИО врача" aria-label="ФИО врача, комплект №<?= (int) $k['id'] ?>">
<input class="field__input" type="email" name="email" maxlength="254" value="<?= e($k['email']) ?>" placeholder="Почта" aria-label="Почта врача, комплект №<?= (int) $k['id'] ?>" autocomplete="off">
<input class="field__input" type="tel" name="phone" maxlength="40" value="<?= e($k['phone']) ?>" placeholder="Телефон" aria-label="Телефон врача, комплект №<?= (int) $k['id'] ?>" autocomplete="off">
<input class="field__input kit__note" type="text" name="note" maxlength="500" value="<?= e($k['note']) ?>" placeholder="Заметка: клиника, город, реквизиты для выплат" aria-label="Заметка, комплект №<?= (int) $k['id'] ?>">
<button class="admin-btn admin-btn--soft" type="submit"><?= icon('save', '', 18) ?>Сохранить</button>
</form>
</article>
<?php endforeach; ?>
</div>
<script src="<?= e(asset('/assets/admin/vendor/qrcode-generator/qrcode.js')) ?>"></script>
<script src="<?= e(asset('/assets/admin/qr.js')) ?>"></script>
<p class="moderation__empty" data-buyers-empty hidden>Ничего не нашлось.</p>
<?php endif; ?>
</section>
</div>
