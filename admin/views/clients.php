<?php
/* вкладка «Покупатели»: свои формы на каждую строку, поэтому не внутри формы редактора */
$clients = client_list();
$orders = payment_db()->query('SELECT id, created_at, email, name, amount, status, payment_id, mailed, client_id, promo_code, doctor_id, discount, refund_status, refund_id, refund_kopecks, refunded_at FROM orders ORDER BY id DESC LIMIT 300')->fetchAll();
$paidTotal = array_sum(array_column($clients, 'paid_sum'));
$statuses = ['succeeded' => 'оплачен', 'pending' => 'ждёт оплаты', 'canceled' => 'не оплачен', 'error' => 'платёж не создан', 'new' => 'не дошёл до оплаты'];
?>
<div class="editor">
<?php if ($flash): ?>
<p class="alert alert--ok" role="status"><?= icon('check', '', 18) ?><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($flashError): ?>
<p class="alert alert--error" role="alert"><?= e($flashError) ?></p>
<?php endif; ?>
<?php if ($refundView): ?>
<?php [$ro, $calc, $rerr, $retry] = $refundView; $processing = $retry && $ro['refund_id'] !== null; ?>
<section class="panel refund" id="refund">
<h2 class="panel__title">Возврат по заказу №<?= (int) $ro['id'] ?></h2>
<p class="refund__who"><?= e($ro['email']) ?><?= $ro['name'] !== '' ? ' (' . e($ro['name']) . ')' : '' ?> · оплачен <?= date('d.m.Y', (int) $ro['created_at']) ?><?= $ro['promo_code'] !== null ? ' · промокод ' . e($ro['promo_code']) . ', комплект №' . (int) $ro['doctor_id'] : '' ?></p>
<?php if ($processing): ?>
<p class="alert alert--ok" role="status"><?= e(refund_status_text((int) $ro['id'], 'pending')) ?></p>
<a class="admin-btn admin-btn--soft" href="<?= ADMIN_URL ?>pokupateli/?vozvrat=<?= (int) $ro['id'] ?>#refund"><?= icon('refresh-cw', '', 18) ?>Проверить снова</a>
<a class="admin-btn admin-btn--ghost" href="<?= ADMIN_URL ?>pokupateli/#orders">Назад к заказам</a>
<?php elseif ($rerr !== null): ?>
<p class="alert alert--error" role="alert"><?= e($rerr) ?></p>
<a class="admin-btn admin-btn--soft" href="<?= ADMIN_URL ?>pokupateli/#orders">Назад к заказам</a>
<?php else: ?>
<dl class="refund__calc">
<div><dt>Оплачено</dt><dd><?= e(rub_kopecks($calc['paid'])) ?></dd></div>
<div><dt>Комиссия ЮKassa по этому платежу</dt><dd>− <?= e(rub_kopecks($calc['fee'])) ?></dd></div>
<div class="refund__total"><dt>Вернём покупателю</dt><dd><?= e(rub_kopecks($calc['income'])) ?></dd></div>
</dl>
<ul class="refund__then">
<li>Деньги уйдут тем же способом, которым платили (карта, СБП); ЮKassa пришлёт покупателю чек возврата.</li>
<li>Доступ покупателя закроется — если у него нет других оплат.</li>
<?php if ($ro['doctor_id'] !== null): ?><li>Бонус врача по комплекту №<?= (int) $ro['doctor_id'] ?> снимется. Если он уже выплачен — долг закроется из депо и будущих бонусов.</li><?php endif; ?>
<li>Комиссию ЮKassa при возврате не возвращает — по п. 11.3 оферты она удерживается.</li>
</ul>
<form method="post" action="<?= ADMIN_URL ?>pokupateli/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="refund">
<input type="hidden" name="id" value="<?= (int) $ro['id'] ?>">
<input type="hidden" name="expect" value="<?= (int) $calc['income'] ?>">
<button class="admin-btn" type="submit" data-confirm="Вернуть <?= e(rub_kopecks($calc['income'])) ?> покупателю <?= e($ro['email']) ?>? Отменить возврат будет нельзя."><?= icon('repeat', '', 18) ?><?= $retry ? 'Повторить возврат' : 'Вернуть ' . e(rub_kopecks($calc['income'])) ?></button>
<a class="admin-btn admin-btn--ghost" href="<?= ADMIN_URL ?>pokupateli/#orders">Отмена</a>
</form>
<?php endif; ?>
</section>
<?php endif; ?>
<section class="panel" id="clients">
<h2 class="panel__title">Покупатели <span class="badge badge--muted"><?= count($clients) ?></span><?php if ($paidTotal): ?> <span class="panel__sum">оплачено всего: <?= number_format((int) $paidTotal, 0, ',', "\u{A0}") ?>&nbsp;₽</span><?php endif; ?></h2>
<p class="field__hint">Покупатель появляется здесь сам после оплаты, логин — его почта. «Новый пароль» придумывает пароль (или ставит ваш), отправляет покупателю письмо с логином и паролем и показывает пароль вам один раз; старый пароль и входы на всех устройствах перестают действовать. «Закрыть доступ» — если доступ нужно отключить без возврата денег. Деньги возвращайте кнопкой «возврат» у заказа ниже: она закрывает доступ и снимает бонус врача (возврат, сделанный в кабинете ЮKassa, сайт тоже отметит — по уведомлению ЮKassa).</p>
<?php if (!$clients): ?>
<p class="moderation__empty">Покупателей пока нет.</p>
<?php else: ?>
<label class="buyers__search">
<input class="field__input" type="search" placeholder="Поиск по имени или почте" aria-label="Поиск покупателя" data-buyers-search>
</label>
<div class="buyers" data-buyers>
<?php foreach ($clients as $cl): ?>
<?php $open = client_has_access($cl); ?>
<article class="buyer" data-buyer="<?= e($cl['name'] . ' ' . $cl['login'] . ' ' . $cl['email']) ?>">
<div class="buyer__main">
<?php $kitOf = doctor_of_client((int) $cl['id']); ?>
<p class="buyer__name"><strong><?= e($cl['name']) ?></strong> <span class="buyer__status<?= $open ? '' : ' buyer__status--off' ?>"><?= $open ? 'доступ открыт' : 'доступ закрыт' ?></span><?php if ($kitOf): ?> <a class="buyer__status buyer__status--free" href="<?= ADMIN_URL ?>vrachi/#kit-<?= (int) $kitOf['id'] ?>">врач · комплект №<?= (int) $kitOf['id'] ?></a><?php endif; ?></p>
<p class="buyer__meta">
<span>Логин: <strong class="buyer__login"><?= e($cl['login']) ?></strong></span>
<?php if ($cl['email'] !== '' && strcasecmp($cl['email'], $cl['login']) !== 0): ?><span>Почта: <?= e($cl['email']) ?></span><?php endif; ?>
<span><?= $kitOf ? 'Бесплатный доступ по коду врача, ' . date('d.m.Y', (int) $cl['created_at']) : ((int) $cl['paid_count'] ? 'Оплачено: ' . number_format((int) $cl['paid_sum'], 0, ',', "\u{A0}") . "\u{A0}₽, " . date('d.m.Y', (int) $cl['paid_at']) . ((int) $cl['paid_count'] > 1 ? ' (заказов: ' . (int) $cl['paid_count'] . ')' : '') : 'Без оплаты — добавлен вручную, ' . date('d.m.Y', (int) $cl['created_at'])) ?></span>
<span>Код видео: <code><?= e(client_watermark_code((int) $cl['id'])) ?></code></span>
</p>
</div>
<div class="buyer__actions">
<form class="buyer__password" method="post" action="<?= ADMIN_URL ?>pokupateli/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="client_password">
<input type="hidden" name="id" value="<?= (int) $cl['id'] ?>">
<input class="field__input" type="text" name="password" minlength="8" maxlength="200" autocomplete="off" spellcheck="false" placeholder="Свой пароль" aria-label="Свой пароль для <?= e($cl['login']) ?>, необязательно">
<button class="admin-btn" type="submit" data-confirm="Выдать новый пароль покупателю <?= e($cl['login']) ?>? Старый перестанет работать, на почту уйдёт письмо с новым."><?= icon('lock-open', '', 18) ?>Новый пароль</button>
</form>
<form method="post" action="<?= ADMIN_URL ?>pokupateli/">
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="client_access">
<input type="hidden" name="id" value="<?= (int) $cl['id'] ?>">
<?php if ($open): ?>
<button class="admin-btn admin-btn--ghost" type="submit" name="access" value="close" data-confirm="Закрыть доступ покупателю <?= e($cl['login']) ?>? Видео и чаты станут ему недоступны."><?= icon('lock', '', 18) ?>Закрыть доступ</button>
<?php else: ?>
<button class="admin-btn admin-btn--soft" type="submit" name="access" value="open"><?= icon('lock-open', '', 18) ?>Открыть доступ</button>
<?php endif; ?>
</form>
</div>
</article>
<?php endforeach; ?>
</div>
<p class="moderation__empty" data-buyers-empty hidden>Никого не нашлось.</p>
<?php endif; ?>
</section>
<section class="panel" id="orders">
<h2 class="panel__title">Заказы <span class="badge badge--muted"><?= count($orders) ?></span></h2>
<p class="field__hint">Последние 300 заказов. Подробности по ошибкам оплаты и почты — в <code>data/payments.log</code> на сервере.</p>
<?php if (!$orders): ?>
<p class="moderation__empty">Заказов пока нет.</p>
<?php else: ?>
<div class="clients">
<?php foreach ($orders as $o): ?>
<p class="clients__row" id="order-<?= (int) $o['id'] ?>">№<?= (int) $o['id'] ?> · <?= date('d.m.Y H:i', (int) $o['created_at']) ?> · <?= e($o['email']) ?><?= $o['name'] !== '' ? ' (' . e($o['name']) . ')' : '' ?> · <?= (int) $o['amount'] ?>&nbsp;₽<?= $o['promo_code'] !== null ? ' (промокод ' . e($o['promo_code']) . ', комплект №' . (int) $o['doctor_id'] . ', скидка ' . (int) $o['discount'] . '&nbsp;₽)' : '' ?> · <?= $o['status'] === 'succeeded' ? 'оплачен' . ($o['mailed'] ? ', письмо ушло' : ', <span class="clients__off">письмо не ушло</span>') : '<span class="clients__off">' . e($statuses[$o['status']] ?? $o['status']) . '</span>' ?><?= $o['payment_id'] ? ' · <code>' . e((string) $o['payment_id']) . '</code>' : '' ?><?php if ($o['refunded_at'] !== null): ?> · <span class="clients__off">возврат <?= e(rub_kopecks((int) $o['refund_kopecks'])) ?> <?= date('d.m.Y', (int) $o['refunded_at']) ?></span><?php elseif ($o['status'] === 'succeeded' && $o['payment_id']): ?> · <a class="clients__refund" href="<?= ADMIN_URL ?>pokupateli/?vozvrat=<?= (int) $o['id'] ?>#refund"><?= $o['refund_status'] === 'pending' ? ($o['refund_id'] !== null ? 'возврат обрабатывается — проверить' : 'повторить возврат') : 'возврат' ?></a><?php endif; ?></p>
<?php endforeach; ?>
</div>
<?php endif; ?>
</section>
</div>
