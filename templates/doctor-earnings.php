<?php
/* кабинет врача: его начисления по промокоду — к выплате, депо, история. Подключается в kabinet.php только врачу ($doctor).
   Ни почт, ни имён пациенток: только «оплата по вашему промокоду» и суммы. */
$b = doctor_balances()[(int) $doctor['id']] ?? null;
if (!$b) {
    return;
}
$history = doctor_history((int) $doctor['id']);
$bonus = promo_bonus();
$deposit = doctor_deposit();
$min = doctor_payout_min();
// сколько ещё накопить до перевода: депо + порог; после завершения — переводится любой остаток
$target = $deposit + $min;
$left = $b['ended'] ? 0 : max(0, $target - $b['balance']);
$progress = $b['ended'] || $target === 0 ? 100 : (int) min(100, max(0, round($b['balance'] / $target * 100)));
$depositMark = $target > 0 ? (int) round($deposit / $target * 100) : 0;
$salesLeft = $bonus > 0 ? (int) ceil($left / $bonus) : 0;
$ops = [
    'sale' => ['Оплата по промокоду', 'ticket'],
    'refund' => ['Возврат — бонус снят', 'undo-2'],
    'payout' => ['Перевод вам', 'arrow-up-right'],
];
// история по месяцам: «Декабрь 2026», «Ноябрь 2026»
$months = ['январь', 'февраль', 'март', 'апрель', 'май', 'июнь', 'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'];
$groups = [];
foreach ($history as $h) {
    $groups[mb_strtoupper(mb_substr($months[(int) date('n', $h['at']) - 1], 0, 1)) . mb_substr($months[(int) date('n', $h['at']) - 1], 1) . ' ' . date('Y', $h['at'])][] = $h;
}
?>
<section class="earnings" aria-labelledby="earnings-title">
<div class="earnings__head">
<div class="earnings__heading">
<span class="earnings__icon"><?= icon('wallet', '', 24) ?></span>
<div>
<h2 class="earnings__title" id="earnings-title">Ваши начисления</h2>
<p class="earnings__sub"><?= e(typo('Бонусы за оплаты по вашему промокоду')) ?></p>
</div>
</div>
<div class="earnings__code">
<span class="earnings__code-label">Промокод для пациенток</span>
<span class="earnings__code-value"><?= e($doctor['promo_code']) ?></span>
</div>
</div>
<div class="earnings__grid">
<div class="earnings__main<?= $b['payout_now'] ? ' earnings__main--ready' : '' ?>">
<p class="earnings__label">К выплате</p>
<p class="earnings__sum"><?= e(rub($b['due'])) ?></p>
<?php if ($b['ended']): ?>
<p class="earnings__note"><?= icon('circle-check', '', 18) ?><?= e(typo($b['due'] > 0 ? 'Сотрудничество завершено — переведём весь остаток, включая депо.' : 'Сотрудничество завершено, всё начисленное переведено.')) ?></p>
<?php elseif ($b['payout_now']): ?>
<p class="earnings__note"><?= icon('circle-check', '', 18) ?><?= e(typo('Сумма набралась — переведём её в ближайшее время.')) ?></p>
<?php else: ?>
<div class="earnings__progress">
<div class="earnings__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="<?= $progress ?>" aria-label="Накоплено до перевода">
<span class="earnings__bar-fill" style="width: <?= $progress ?>%"></span>
<span class="earnings__bar-mark" style="left: <?= $depositMark ?>%" aria-hidden="true"></span>
</div>
<div class="earnings__bar-legend" aria-hidden="true">
<span style="width: <?= $depositMark ?>%">депо <?= e(rub($deposit)) ?></span>
<span>перевод от <?= e(rub($min)) ?></span>
</div>
</div>
<p class="earnings__note"><?= icon('trending-up', '', 18) ?><span><?= e(typo('До перевода осталось ' . rub($left))) ?><?php if ($salesLeft): ?> <small><?= e(typo('≈ ' . $salesLeft . ' ' . plural($salesLeft, ['оплата', 'оплаты', 'оплат']) . ' по промокоду')) ?></small><?php endif; ?></span></p>
<?php endif; ?>
</div>
<dl class="earnings__stats">
<div><span class="earnings__stat-icon"><?= icon('ticket', '', 18) ?></span><dt>Оплат по промокоду</dt><dd><?= $b['sales'] ?></dd></div>
<div><span class="earnings__stat-icon"><?= icon('trending-up', '', 18) ?></span><dt>Начислено всего</dt><dd><?= e(rub($b['earned'])) ?></dd></div>
<div><span class="earnings__stat-icon"><?= icon('arrow-up-right', '', 18) ?></span><dt>Переведено вам</dt><dd><?= e(rub($b['paid'])) ?></dd></div>
<div><span class="earnings__stat-icon"><?= icon('piggy-bank', '', 18) ?></span><dt>В депо</dt><dd><?= e(rub($b['deposit'])) ?></dd></div>
</dl>
</div>
<details class="earnings__how">
<summary><?= icon('info', '', 18) ?>Как это работает<span class="earnings__how-arrow"><?= icon('chevron-down', '', 18) ?></span></summary>
<ol class="earnings__steps">
<li><strong><?= e(rub($bonus)) ?></strong><span><?= e(typo('за каждую оплату по вашему промокоду — по ставке на день оплаты')) ?></span></li>
<li><strong><?= e(rub($deposit)) ?></strong><span><?= e(typo('остаются в депо на случай возврата денег покупательнице — переводим, когда сотрудничество завершается')) ?></span></li>
<li><strong>от <?= e(rub($min)) ?></strong><span><?= e(typo('сверх депо — переводим вам')) ?></span></li>
<li><strong>−&thinsp;бонус</strong><span><?= e(typo('если покупательница вернула деньги, бонус за эту оплату снимается')) ?></span></li>
</ol>
</details>
<?php if ($groups): ?>
<h3 class="earnings__subtitle">История</h3>
<div class="earnings__history">
<?php foreach ($groups as $month => $items): ?>
<p class="earnings__month"><?= e($month) ?></p>
<ul class="earnings__ops">
<?php foreach ($items as $h): ?>
<?php [$label, $ico] = $ops[$h['kind']]; ?>
<li class="earnings__op earnings__op--<?= $h['kind'] ?>">
<span class="earnings__op-icon"><?= icon($ico, '', 18) ?></span>
<span class="earnings__op-what"><?= e($label) ?><small><?= date('d.m.Y', $h['at']) ?></small></span>
<span class="earnings__op-sum"><?= $h['amount'] > 0 ? '+' : '−' ?><?= e(rub(abs($h['amount']))) ?></span>
</li>
<?php endforeach; ?>
</ul>
<?php endforeach; ?>
</div>
<?php else: ?>
<p class="earnings__empty"><?= icon('ticket', '', 20) ?><?= e(typo('Оплат по вашему промокоду пока нет. Когда пациентка оплатит доступ с промокодом ' . $doctor['promo_code'] . ', начисление появится здесь.')) ?></p>
<?php endif; ?>
</section>
