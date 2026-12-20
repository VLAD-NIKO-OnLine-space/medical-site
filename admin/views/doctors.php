<?php
/* вкладка «Врачи»: выпуск комплектов кодов для типографии и данные врачей; у каждого комплекта своя форма */
$kits = doctor_kits();
$balances = doctor_balances();
$toPay = array_filter($kits, fn($k) => $balances[(int) $k['id']]['payout_now']);
$kitName = fn(array $k) => '№ ' . (int) $k['id'] . ($k['name'] !== '' ? ' · ' . $k['name'] : '');
$free = count(array_filter($kits, fn($k) => doctor_status($k) === 'свободен'));
?>
<div class="editor">
<?php if ($flash): ?>
<p class="alert alert--ok" role="status"><?= icon('check', '', 18) ?><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($flashError): ?>
<p class="alert alert--error" role="alert"><?= e($flashError) ?></p>
<?php endif; ?>
<section class="panel" id="payouts">
<h2 class="panel__title">К выплате <span class="badge<?= $toPay ? '' : ' badge--muted' ?>"><?= count($toPay) ?></span></h2>
<p class="field__hint">Врач попадает сюда, когда сверх депо (<?= e(rub(doctor_deposit())) ?>) накопилось от <?= e(rub(doctor_payout_min())) ?>, а после завершения сотрудничества — с любым остатком, включая депо. Переведите деньги со счёта ИП и отметьте перевод в комплекте врача. Суммы депо и порога — во вкладке «Цена».</p>
<?php if (!$toPay): ?>
<p class="moderation__empty">Сейчас никому не нужно переводить.</p>
<?php else: ?>
<div class="payouts">
<?php foreach ($toPay as $k): ?>
<?php $b = $balances[(int) $k['id']]; ?>
<a class="payouts__row" href="#kit-<?= (int) $k['id'] ?>"><span><strong><?= e($kitName($k)) ?></strong><?= $b['ended'] ? ' · сотрудничество завершено' : '' ?><?= $k['note'] !== '' ? '<small>' . e($k['note']) . '</small>' : '' ?></span><span class="payouts__sum"><?= e(rub($b['due'])) ?></span></a>
<?php endforeach; ?>
</div>
<?php endif; ?>
</section>
<section class="panel" id="kits">
<h2 class="panel__title">Выпустить комплекты</h2>
<p class="field__hint">Комплект — это два кода из 4 цифр с QR-кодами: <strong>промокод</strong> для пациенток врача (скидка при оплате) и <strong>код врача</strong> (его бесплатный доступ и кабинет). Комплекты выпускаются заранее, без данных врача: ФИО и контакты вписываются ниже, когда врач согласится. Готовые к печати листовки и буклеты с кодами — во вкладке <a href="<?= ADMIN_URL ?>makety/">«Макеты для печати»</a>. Код врача по QR из буклета активируется сразу; введённый вручную — только после того, как вы впишете в комплект ФИО врача (защита неразданных буклетов от подбора).</p>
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
<p class="kits__files"><strong>Выпущены № <?= $kitsRange[0] ?>–<?= $kitsRange[1] ?>.</strong>
<a class="admin-btn admin-btn--soft" href="<?= ADMIN_URL ?>makety/?from=<?= $kitsRange[0] ?>&amp;to=<?= $kitsRange[1] ?>#print"><?= icon('arrow-down-to-line', '', 18) ?>Листовки и буклеты для типографии</a></p>
<?php elseif ($kits): ?>
<p class="kits__all-title">Всего комплектов: <?= count($kits) ?>, свободных <?= $free ?>.</p>
<?php endif; ?>
</section>
<section class="panel" id="doctors">
<h2 class="panel__title">Комплекты и врачи <span class="badge badge--muted"><?= count($kits) ?></span></h2>
<?php if (!$kits): ?>
<p class="moderation__empty">Комплектов пока нет — выпустите первые выше.</p>
<?php else: ?>
<?php
$counts = array_count_values(array_map('doctor_status', $kits));
$filters = ['' => ['Все', 0], 'active' => ['Активные', 'доступ активирован'], 'given' => ['Выданы', 'выдан врачу'], 'free' => ['Свободные', 'свободен'], 'ended' => ['Завершённые', 'сотрудничество завершено']];
?>
<div class="kits__tools">
<label class="buyers__search">
<input class="field__input" type="search" placeholder="Поиск: №, код, ФИО, почта, клиника" aria-label="Поиск комплекта" data-buyers-search>
</label>
<div class="kits__filters" role="group" aria-label="Показать комплекты">
<?php foreach ($filters as $key => [$label, $full]): ?>
<?php if ($key === '' || !empty($counts[$full])): ?>
<button class="kits__filter" type="button" data-kit-filter="<?= e($key) ?>" aria-pressed="<?= $key === '' ? 'true' : 'false' ?>"><?= e($label) ?> <span><?= $key === '' ? count($kits) : $counts[$full] ?></span></button>
<?php endif; ?>
<?php endforeach; ?>
</div>
</div>
<p class="kits__legend"><span class="kit__pair"><span class="kit__pair-doc">код врача</span><span class="kit__pair-pat">промокод</span></span> Нажмите на строку — откроются QR, баланс, выплаты и данные врача.</p>
<div class="buyers kits" data-buyers>
<?php foreach (array_reverse($kits) as $k): ?>
<?php $status = doctor_status($k); ?>
<?php $links = doctor_links($k); ?>
<?php $b = $balances[(int) $k['id']]; $payouts = doctor_payouts((int) $k['id']); ?>
<?php /* свёрнутая строка: номер, врач, статус, коды, продажи и «к выплате»; подробности — по клику. Открыт, если к нему ведёт ссылка (#kit-N) */ ?>
<?php [$statusKey, $statusShort] = ['свободен' => ['free', 'свободен'], 'выдан врачу' => ['given', 'выдан'], 'доступ активирован' => ['active', 'активен'], 'сотрудничество завершено' => ['ended', 'завершён']][$status]; ?>
<details class="kit" id="kit-<?= (int) $k['id'] ?>" data-buyer="<?= e("№{$k['id']} {$k['id']} {$k['access_code']} {$k['promo_code']} {$k['name']} {$k['email']} {$k['phone']} {$k['note']}") ?>" data-kit-status="<?= $statusKey ?>" data-kit>
<summary class="kit__row">
<span class="kit__num">№ <?= (int) $k['id'] ?></span>
<span class="kit__who"><strong><?= $k['name'] !== '' ? e($k['name']) : '<span class="kit__nobody">врач не указан</span>' ?></strong><?= $k['note'] !== '' ? '<small>' . e($k['note']) . '</small>' : '' ?></span>
<span class="buyer__status kit__status kit__status--<?= $statusKey ?>" title="<?= e($status) ?>"><?= e($statusShort) ?></span>
<span class="kit__pair" title="Код врача · промокод"><span class="kit__pair-doc"><?= e($k['access_code']) ?></span><span class="kit__pair-pat"><?= e($k['promo_code']) ?></span></span>
<span class="kit__stat"><?= $b['sales'] ? $b['sales'] . ' ' . plural($b['sales'], ['оплата', 'оплаты', 'оплат']) : '<span class="kit__nobody">нет оплат</span>' ?></span>
<span class="kit__due<?= $b['payout_now'] ? ' kit__due--now' : '' ?>"><?= $b['due'] > 0 ? e(rub($b['due'])) : '' ?></span>
<?= icon('chevron-down', '', 18) ?>
</summary>
<div class="kit__body">
<p class="kit__date"><?= e($status) ?> · выпущен <?= date('d.m.Y', (int) $k['created_at']) ?></p>
<?php if ($b['sales'] || $b['refunds'] || $payouts): ?>
<dl class="kit__money">
<div><dt>Оплат по промокоду</dt><dd><?= $b['sales'] ?><?= $b['refunds'] ? ' <small>+ возвратов ' . $b['refunds'] . '</small>' : '' ?></dd></div>
<div><dt>Начислено</dt><dd><?= e(rub($b['earned'])) ?></dd></div>
<div><dt>Выплачено</dt><dd><?= e(rub($b['paid'])) ?></dd></div>
<div><dt>В депо</dt><dd><?= e(rub($b['deposit'])) ?></dd></div>
<div class="kit__money-due<?= $b['payout_now'] ? ' kit__money-due--now' : '' ?>"><dt>К выплате</dt><dd><?= e(rub($b['due'])) ?></dd></div>
</dl>
<?php if ($b['balance'] < 0): ?>
<p class="kit__warn"><?= icon('info', '', 16) ?>Выплачено больше, чем начислено (возврат после выплаты): долг <?= e(rub(-$b['balance'])) ?> закроется следующими бонусами.</p>
<?php endif; ?>
<?php else: ?>
<p class="kit__sales kit__sales--none">Оплат по промокоду пока нет</p>
<?php endif; ?>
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
<?php /* код активировал не тот человек: аккаунт отвязать (доступ закрывается), врачу — «Новый код» */ ?>
<form method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_unlink">
<input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
<button class="admin-btn admin-btn--ghost" type="submit" data-confirm="Отвязать аккаунт <?= e($acc['login'] ?? '') ?> от комплекта №<?= (int) $k['id'] ?>? Его доступ к видеогиду закроется, комплект снова можно будет активировать. Только если код активировал не тот человек."><?= icon('x', '', 18) ?>Отвязать</button>
</form>
</div>
<?php endif; ?>
<div class="kit__codes">
<?php foreach (['doctor' => ['Код врача', 'буклет врача, стр. 3 · вход в кабинет', $k['access_code'], 'vrach'], 'patient' => ['Промокод', 'листовка и буклет · скидка', $k['promo_code'], 'promokod']] as $kind => [$label, $hint, $code, $file]): ?>
<div class="kit__ticket kit__ticket--<?= $kind ?>" data-qr-box>
<div class="kit__qr" data-qr="<?= e($links[$kind]) ?>" data-file="bestoncolog-<?= (int) $k['id'] ?>-<?= $file ?>-<?= e($code) ?>.svg" role="img" aria-label="QR: <?= e($links[$kind]) ?>"></div>
<div class="kit__ticket-body">
<p class="kit__label"><?= $label ?></p>
<p class="kit__code"><?= e($code) ?></p>
<p class="kit__hint"><?= $hint ?></p>
<button class="kit__save" type="button" data-qr-save><?= icon('arrow-down-to-line', '', 15) ?>SVG</button>
<?php if ($kind === 'doctor'): ?>
<?php /* буклет потеряли или код узнал посторонний: старый код перестаёт действовать, аккаунт врача остаётся */ ?>
<form method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_code">
<input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
<button class="kit__save" type="submit" data-confirm="Выдать новый код врача для комплекта №<?= (int) $k['id'] ?>? Код <?= e($code) ?> и QR в уже напечатанном буклете перестанут действовать — понадобится новый буклет (вкладка «Макеты для печати»)."><?= icon('refresh-cw', '', 15) ?>Новый код</button>
</form>
<?php endif; ?>
</div>
</div>
<?php endforeach; ?>
</div>
<?php if ($b['due'] > 0 || $payouts): ?>
<details class="kit__payouts"<?= $b['payout_now'] ? ' open' : '' ?>>
<summary>Выплаты врачу<?= $payouts ? ' (' . count($payouts) . ')' : '' ?></summary>
<?php if ($b['due'] > 0): ?>
<form class="kit__payout-form" method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_payout">
<input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
<label class="field"><span class="field__label">Сумма, ₽</span><input class="field__input" type="text" name="amount" inputmode="numeric" value="<?= (int) $b['due'] ?>" required></label>
<label class="field"><span class="field__label">Дата перевода</span><input class="field__input" type="date" name="paid_on" value="<?= date('Y-m-d') ?>" max="<?= date('Y-m-d') ?>" required></label>
<label class="field kit__payout-note"><span class="field__label">Комментарий</span><input class="field__input" type="text" name="note" maxlength="200" placeholder="№ платёжного поручения, способ"></label>
<button class="admin-btn" type="submit"><?= icon('check', '', 18) ?>Отметить перевод</button>
</form>
<?php endif; ?>
<?php foreach ($payouts as $po): ?>
<form class="kit__payout" method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_payout_delete">
<input type="hidden" name="payout" value="<?= (int) $po['id'] ?>">
<span><?= e(date('d.m.Y', strtotime($po['paid_on']))) ?> · <strong><?= e(rub((int) $po['amount'])) ?></strong><?= $po['note'] !== '' ? ' · ' . e($po['note']) : '' ?></span>
<button class="kit__save" type="submit" data-confirm="Удалить выплату <?= e(rub((int) $po['amount'])) ?> от <?= e(date('d.m.Y', strtotime($po['paid_on']))) ?>? Только если она внесена по ошибке."><?= icon('trash', '', 15) ?>Удалить</button>
</form>
<?php endforeach; ?>
</details>
<?php endif; ?>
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
<?php $deletable = doctor_deletable((int) $k['id']); ?>
<div class="kit__actions">
<?php if ($deletable): ?>
<?php /* удалить — только комплект без истории: не активирован, без оплат и выплат; иначе учёт денег пропал бы */ ?>
<form method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_delete">
<input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
<button class="admin-btn admin-btn--danger" type="submit" data-confirm="Удалить комплект №<?= (int) $k['id'] ?>? Код врача <?= e($k['access_code']) ?> и промокод <?= e($k['promo_code']) ?> перестанут работать навсегда — в том числе на уже напечатанных листовках и буклетах."><?= icon('trash', '', 18) ?>Удалить комплект</button>
</form>
<?php endif; ?>
<?php if ($k['client_id'] !== null || $k['name'] !== '' || $b['sales'] || $k['ended_at'] !== null): ?>
<form class="kit__end" method="post" action="<?= ADMIN_URL ?>vrachi/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="doctor_end">
<input type="hidden" name="id" value="<?= (int) $k['id'] ?>">
<?php if ($k['ended_at'] === null): ?>
<button class="admin-btn admin-btn--ghost" type="submit" name="end" value="1" data-confirm="Завершить сотрудничество с комплектом №<?= (int) $k['id'] ?>? Промокод и код врача перестанут действовать, депо уйдёт «к выплате». Доступ врача к видеогиду останется — закрыть его можно в «Покупателях»."><?= icon('lock', '', 18) ?>Завершить сотрудничество</button>
<?php else: ?>
<span class="kit__ended">Сотрудничество завершено <?= date('d.m.Y', (int) $k['ended_at']) ?> — промокод и код врача не действуют.</span>
<button class="admin-btn admin-btn--soft" type="submit" name="end" value="0"><?= icon('lock-open', '', 18) ?>Возобновить</button>
<?php endif; ?>
</form>
<?php endif; ?>
<?php if (!$deletable): ?>
<span class="kit__nodelete">Удалить нельзя: есть доступ врача, оплаты или выплаты — это учёт денег.</span>
<?php endif; ?>
</div>
</div>
</details>
<?php endforeach; ?>
</div>
<script src="<?= e(asset('/assets/admin/vendor/qrcode-generator/qrcode.js')) ?>"></script>
<script src="<?= e(asset('/assets/admin/qr.js')) ?>"></script>
<p class="moderation__empty" data-buyers-empty hidden>Ничего не нашлось.</p>
<?php endif; ?>
</section>
</div>
