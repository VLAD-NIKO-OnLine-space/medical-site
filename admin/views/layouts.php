<?php
/* «Макеты для печати»: заготовки типографии (листовка пациентки, буклет врача), места для QR и кода, скачивание готовых PDF.
   PDF собирает браузер (public/assets/admin/layouts.js + pdf-lib): заготовка + QR вектором + код шрифтом Inter. */
$layouts = array_map(fn($k) => layout_get($k), array_combine(array_keys(LAYOUTS), array_keys(LAYOUTS)));
$kits = array_values(array_filter(doctor_kits(), fn($k) => $k['ended_at'] === null));
$ready = array_filter($layouts);
$last = $kits ? end($kits)['id'] : 0;
// диапазон из «Врачей» после выпуска (?from=&to=) или все комплекты
$from = max(1, (int) ($_GET['from'] ?? 1));
$to = min($last, (int) ($_GET['to'] ?? $last)) ?: $last;
?>
<div class="editor layouts" data-layouts data-api="<?= ADMIN_URL ?>makety/" data-font="<?= e(asset('/assets/admin/fonts/inter-extrabold.ttf')) ?>">
<?php if ($flash): ?>
<p class="alert alert--ok" role="status"><?= icon('check', '', 18) ?><?= e($flash) ?></p>
<?php endif; ?>
<?php if ($flashError): ?>
<p class="alert alert--error" role="alert"><?= e($flashError) ?></p>
<?php endif; ?>

<section class="panel" id="print">
<h2 class="panel__title">Скачать готовые макеты для типографии</h2>
<p class="field__hint">Сайт берёт заготовки типографии (ниже) и сам ставит на них QR-код и код каждого врача. На каждого врача — <strong>листовка пациентки</strong> (2 стр., печатается тиражом — промокод у всех его пациенток один) и <strong>буклет врача</strong> (4 стр.). Получается по одному PDF на каждый вид: в нём подряд все комплекты диапазона, номер комплекта — мелко на вылете (за обрезом). Ничего вставлять вручную не нужно. QR — векторный, 100&nbsp;% чёрного, код — встроенным шрифтом.</p>
<?php if (!$kits): ?>
<p class="moderation__empty">Сначала выпустите комплекты во вкладке «Врачи».</p>
<?php elseif (!$ready): ?>
<p class="moderation__empty">Загрузите хотя бы одну заготовку ниже — листовку или буклет.</p>
<?php else: ?>
<div class="layouts__get">
<label class="field"><span class="field__label">Комплекты с №</span><input class="field__input" type="number" min="1" max="<?= $last ?>" value="<?= $from ?>" data-from></label>
<label class="field"><span class="field__label">по №</span><input class="field__input" type="number" min="1" max="<?= $last ?>" value="<?= $to ?>" data-to></label>
<fieldset class="layouts__which">
<legend class="field__label">Что собрать</legend>
<?php foreach (LAYOUTS as $lk => $l): ?>
<label><input type="checkbox" value="<?= $lk ?>" data-which<?= $layouts[$lk] ? ' checked' : ' disabled' ?>> <?= e($l['title']) ?><?= $layouts[$lk] ? '' : ' — нет заготовки' ?></label>
<?php endforeach; ?>
</fieldset>
<button class="admin-btn" type="button" data-build><?= icon('arrow-down-to-line', '', 18) ?>Скачать PDF</button>
</div>
<p class="field__hint" data-build-status aria-live="polite">Всего комплектов: <?= count($kits) ?> (№ 1–<?= $last ?>). Завершённые не собираются.</p>
<?php endif; ?>
</section>

<?php foreach (LAYOUTS as $lk => $l): ?>
<?php $lay = $layouts[$lk]; ?>

<section class="panel layout" id="layout-<?= $lk ?>" data-layout="<?= $lk ?>"<?= $lay ? ' data-version="' . e($lay['version']) . '"' : '' ?>>
<h2 class="panel__title"><?= e($l['title']) ?> <span class="badge <?= $lay ? 'badge--ok' : 'badge--muted' ?>"><?= $lay ? 'заготовка есть' : 'нет заготовки' ?></span></h2>
<p class="field__hint"><?= e($l['hint']) ?></p>

<form class="layout__upload" method="post" action="<?= ADMIN_URL ?>makety/" enctype="multipart/form-data" data-upload>
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="layout_upload">
<input type="hidden" name="kind" value="<?= $lk ?>">
<input type="hidden" name="meta" value="" data-meta>
<label class="field"><span class="field__label"><?= $lay ? 'Заменить заготовку' : 'Заготовка от типографии' ?> — PDF, <?= $l['pages'] ?> стр., до 20 МБ</span><input class="field__input" type="file" name="pdf" accept="application/pdf,.pdf" required data-pdf></label>
<button class="admin-btn admin-btn--soft" type="submit"><?= icon('arrow-down-to-line', '', 18) ?>Загрузить</button>
</form>
<?php if ($lay): ?>
<p class="layout__file"><?= icon('file-text', '', 16) ?><?= e($lay['name']) ?> · <?= $lay['pages'] ?> стр. · <?= e(round($lay['sizes'][0][0])) ?>×<?= e(round($lay['sizes'][0][1])) ?> мм · загружена <?= date('d.m.Y H:i', (int) $lay['uploaded_at']) ?></p>

<div class="layout__grid">
<form class="layout__slots" method="post" action="<?= ADMIN_URL ?>makety/" data-slots-form>
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="layout_slots">
<input type="hidden" name="kind" value="<?= $lk ?>">
<p class="field__label">Куда ставить QR и код</p>
<p class="field__hint">Отступы — в мм от левого верхнего угла страницы (с вылетами). Размер: у QR — сторона квадрата (не меньше 20 мм для уверенного считывания), у кода — высота цифр. Предпросмотр справа обновляется сразу.</p>
<table class="slots">
<thead><tr><th>Стр.</th><th>Что</th><th>Слева</th><th>Сверху</th><th>Размер</th><th></th></tr></thead>
<tbody data-slot-rows>
<?php foreach ([...$lay['slots'], ['page' => 1, 'item' => '', 'x' => '', 'y' => '', 'size' => '']] as $i => $sl): ?>
<tr<?= $sl['item'] === '' ? ' class="slots__new"' : '' ?>>
<td><select class="field__input" name="slots[<?= $i ?>][page]" data-slot="page"><?php for ($p = 1; $p <= $lay['pages']; $p++): ?><option<?= (int) $sl['page'] === $p ? ' selected' : '' ?>><?= $p ?></option><?php endfor; ?></select></td>
<td><select class="field__input" name="slots[<?= $i ?>][item]" data-slot="item"><option value=""><?= $sl['item'] === '' ? '+ добавить…' : '— убрать —' ?></option><?php foreach (LAYOUT_ITEMS as $ik => $il): ?><option value="<?= $ik ?>"<?= $sl['item'] === $ik ? ' selected' : '' ?>><?= e($il) ?></option><?php endforeach; ?></select></td>
<td><input class="field__input" name="slots[<?= $i ?>][x]" value="<?= e((string) $sl['x']) ?>" inputmode="decimal" data-slot="x"></td>
<td><input class="field__input" name="slots[<?= $i ?>][y]" value="<?= e((string) $sl['y']) ?>" inputmode="decimal" data-slot="y"></td>
<td><input class="field__input" name="slots[<?= $i ?>][size]" value="<?= e((string) $sl['size']) ?>" inputmode="decimal" data-slot="size"></td>
<td class="slots__mm">мм</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<div class="layout__actions">
<button class="admin-btn" type="submit"><?= icon('save', '', 18) ?>Сохранить места</button>
<button class="admin-btn admin-btn--soft" type="button" data-sample><?= icon('external-link', '', 18) ?>Пробный PDF</button>
</div>
</form>
<div class="layout__preview">
<div class="layout__pages" data-preview><p class="field__hint">Загружается предпросмотр…</p></div>
<p class="field__hint">Предпросмотр с пробными кодами 1234 и 5678, пунктир — места из таблицы. Не видно предпросмотра — нажмите «Пробный PDF».</p>
</div>
</div>
<?php endif; ?>
</section>
<?php endforeach; ?>
</div>
<script src="<?= e(asset('/assets/admin/vendor/qrcode-generator/qrcode.js')) ?>"></script>
<script src="<?= e(asset('/assets/admin/vendor/pdf-lib/pdf-lib.min.js')) ?>"></script>
<script src="<?= e(asset('/assets/admin/vendor/fontkit/fontkit.umd.min.js')) ?>"></script>
<script src="<?= e(asset('/assets/admin/layouts.js')) ?>"></script>
