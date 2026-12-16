<?php
// доступ уже куплен — секция покупки не нужна (у истёкшего доступа она остаётся: продлить)
if (client_has_access(current_client())) {
    return;
}
$c = content('access');
// иконки пунктов карточки по порядку; для добавленных в админке пунктов — галочка
$featureIcons = ['layers', 'repeat', 'monitor-smartphone'];
$docIcons = ['file-text', 'shield-check'];
?>
<section class="access" aria-labelledby="access-title">
<div class="container access__grid">
<div class="access__body">
<h2 class="section-title" id="access-title"><?= e(typo($c['title'])) ?><?php if ($c['title_accent'] !== ''): ?> <span class="text-accent"><?= e(typo($c['title_accent'])) ?></span><?php endif; ?></h2>
<?php if ($c['steps']): ?>
<ol class="access__steps">
<?php foreach ($c['steps'] as $i => $step): ?>
<li class="access__step"><span class="access__num" aria-hidden="true"><?= $i + 1 ?></span><p><?= e(typo($step['text'])) ?></p></li>
<?php endforeach; ?>
</ol>
<?php endif; ?>
</div>
<div class="access__purchase">
<?php // якорь #dostup (меню, первый экран, /oplata/ без ключей) — на карточке: экран доезжает сразу до цены и кнопки оплаты ?>
<div class="access-card" id="dostup">
<img class="access-card__photo" src="<?= e(asset('/assets/img/access-card-room-v1.webp')) ?>" width="900" height="1350" alt="" loading="lazy" decoding="async">
<?php if ($c['card_label'] !== ''): ?>
<p class="access-card__label"><?= e($c['card_label']) ?></p>
<?php endif; ?>
<h3 class="access-card__title"><?= e(typo($c['card_title'])) ?></h3>
<?php if (price_text() !== ''): ?>
<p class="access-card__price"><?= e(price_text()) ?></p>
<?php if (promo_enabled()): ?>
<?php /* скидка — только упоминанием у цены: что делать с промокодом, объясняет форма оплаты */ ?>
<p class="access-card__promo"><?= icon('badge-check', '', 18) ?><?= e('Скидка по промокоду ' . rub(promo_discount())) ?></p>
<?php endif; ?>
<?php endif; ?>
<?php if ($c['features']): ?>
<ul class="access-card__features">
<?php foreach ($c['features'] as $i => $feature): ?>
<li><span class="access-card__icon"><?= icon($featureIcons[$i] ?? 'check', '', 18) ?></span><?= e(typo($feature['text'])) ?></li>
<?php endforeach; ?>
</ul>
<?php endif; ?>
<a href="<?= e(buy_href()) ?>" class="btn access-card__btn"><?= icon('lock', 'lock-open') ?><?= e($c['button_text']) ?></a>
<?php if ($c['docs']): ?>
<div class="access-card__docs">
<?php if ($c['docs_note'] !== ''): ?>
<p class="access-card__consent"><small><?= e(typo($c['docs_note'])) ?></small></p>
<?php endif; ?>
<ul class="access-card__doc-list">
<?php foreach ($c['docs'] as $i => $doc): ?>
<li><a class="access-card__doc" href="<?= e($doc['href']) ?>"><?= icon($docIcons[$i] ?? 'file-text', '', 18) ?><span><?= e($doc['label']) ?></span><?= icon('arrow-right', '', 16) ?></a></li>
<?php endforeach; ?>
</ul>
</div>
<?php endif; ?>
<?php if ($c['card_note'] !== ''): ?>
<p class="access-card__note"><small><?= nl2br(e(typo($c['card_note'])), false) ?></small></p>
<?php endif; ?>
</div>
<?php if ($c['note'] !== ''): ?>
<p class="access__note"><?= icon('info', '', 18) ?><small><?= e(typo($c['note'])) ?></small></p>
<?php endif; ?>
</div>
</div>
</section>
