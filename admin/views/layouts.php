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
<div class="editor layouts" data-layouts data-api="<?= ADMIN_URL ?>makety/" data-font="<?= e(asset('/assets/admin/fonts/inter-extrabold.ttf')) ?>" data-pdfjs="<?= e(asset('/assets/admin/vendor/pdfjs/pdf.min.js')) ?>" data-pdfjs-worker="<?= e(asset('/assets/admin/vendor/pdfjs/pdf.worker.min.js')) ?>">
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
<div class="get">
<div class="get__range">
<span class="get__label">Комплекты</span>
<div class="get__fromto">
<label><span>с №</span><input class="field__input" type="number" min="1" max="<?= $last ?>" value="<?= $from ?>" data-from aria-label="Комплекты с номера"></label>
<span class="get__dash">—</span>
<label><span>по №</span><input class="field__input" type="number" min="1" max="<?= $last ?>" value="<?= $to ?>" data-to aria-label="по номер"></label>
</div>
<small>Всего <?= count($kits) ?> (№ 1–<?= $last ?>), завершённые не собираются</small>
</div>
<div class="get__which" role="group" aria-label="Что собрать">
<?php foreach (LAYOUTS as $lk => $l): ?>
<label class="get__card<?= $layouts[$lk] ? '' : ' get__card--off' ?>">
<input type="checkbox" value="<?= $lk ?>" data-which<?= $layouts[$lk] ? ' checked' : ' disabled' ?>>
<span class="get__check" aria-hidden="true"><?= icon('check', '', 16) ?></span>
<span class="get__card-body"><strong><?= e($l['title']) ?></strong><small><?= $layouts[$lk] ? $l['pages'] . ' стр. А4' : 'нет заготовки' ?></small></span>
</label>
<?php endforeach; ?>
</div>
<button class="admin-btn get__btn" type="button" data-build><?= icon('arrow-down-to-line', '', 20) ?>Скачать PDF</button>
</div>
<p class="get__status" data-build-status aria-live="polite"></p>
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
<label class="drop" data-drop>
<input type="file" name="pdf" accept="application/pdf,.pdf" required data-pdf>
<span class="drop__icon"><?= icon('file-text', '', 22) ?></span>
<span class="drop__text"><strong data-drop-name><?= $lay ? 'Заменить заготовку' : 'Выберите заготовку от типографии' ?></strong><small>PDF, <?= $l['pages'] ?> стр. А4 с вылетами, до 20 МБ — нажмите или перетащите файл</small></span>
</label>
<button class="admin-btn" type="submit"><?= icon('arrow-down-to-line', '', 18) ?>Загрузить</button>
</form>
<?php if ($lay): ?>
<p class="layout__file"><span class="layout__file-icon"><?= icon('check', '', 14) ?></span><span><strong><?= e($lay['name']) ?></strong> · <?= $lay['pages'] ?> стр. · <?= e(round($lay['sizes'][0][0])) ?>×<?= e(round($lay['sizes'][0][1])) ?> мм · загружена <?= date('d.m.Y H:i', (int) $lay['uploaded_at']) ?></span></p>

<div class="layout__grid">
<form class="layout__slots" method="post" action="<?= ADMIN_URL ?>makety/" data-slots-form>
<input type="hidden" name="csrf" value="<?= e($csrf) ?>">
<input type="hidden" name="action" value="layout_slots">
<input type="hidden" name="kind" value="<?= $lk ?>">
<h3 class="layout__subtitle">Куда ставить QR и код</h3>
<p class="field__hint">Отступы — в мм от левого верхнего угла страницы (с вылетами). Размер: у QR — сторона квадрата (от 20 мм для уверенного считывания), у кода — высота цифр. Предпросмотр справа обновляется сразу.</p>
<table class="slots">
<thead><tr><th>Стр.</th><th>Что ставить</th><th>Слева, мм</th><th>Сверху, мм</th><th>Размер, мм</th></tr></thead>
<tbody data-slot-rows>
<?php foreach ([...$lay['slots'], ['page' => 1, 'item' => '', 'x' => '', 'y' => '', 'size' => '']] as $i => $sl): ?>
<tr<?= $sl['item'] === '' ? ' class="slots__new"' : '' ?>>
<td><select class="field__input" name="slots[<?= $i ?>][page]" data-slot="page"><?php for ($p = 1; $p <= $lay['pages']; $p++): ?><option<?= (int) $sl['page'] === $p ? ' selected' : '' ?>><?= $p ?></option><?php endfor; ?></select></td>
<td><select class="field__input" name="slots[<?= $i ?>][item]" data-slot="item"><option value=""><?= $sl['item'] === '' ? '+ добавить…' : '— убрать —' ?></option><?php foreach (LAYOUT_ITEMS as $ik => $il): ?><option value="<?= $ik ?>"<?= $sl['item'] === $ik ? ' selected' : '' ?>><?= e($il) ?></option><?php endforeach; ?></select></td>
<td><input class="field__input" name="slots[<?= $i ?>][x]" value="<?= e((string) $sl['x']) ?>" inputmode="decimal" data-slot="x"></td>
<td><input class="field__input" name="slots[<?= $i ?>][y]" value="<?= e((string) $sl['y']) ?>" inputmode="decimal" data-slot="y"></td>
<td><input class="field__input" name="slots[<?= $i ?>][size]" value="<?= e((string) $sl['size']) ?>" inputmode="decimal" data-slot="size"></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
<div class="layout__actions">
<button class="admin-btn" type="submit"><?= icon('save', '', 18) ?>Сохранить места</button>
<button class="admin-btn admin-btn--soft" type="button" data-sample><?= icon('external-link', '', 18) ?>Пробный PDF</button>
</div>
</form>
<div class="layout__preview preview" data-preview>
<div class="preview__sheet"><canvas aria-label="Предпросмотр страницы макета"></canvas></div>
<div class="preview__nav">
<button class="preview__btn" type="button" data-page="prev" aria-label="Предыдущая страница"><?= icon('chevron-left', '', 18) ?></button>
<span class="preview__label" data-page-label>Загружается…</span>
<button class="preview__btn" type="button" data-page="next" aria-label="Следующая страница"><?= icon('chevron-right', '', 18) ?></button>
</div>
<p class="layout__preview-note"><?= icon('eye', '', 15) ?>Пробные коды 1234 и 5678, розовый пунктир — места из таблицы.</p>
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
