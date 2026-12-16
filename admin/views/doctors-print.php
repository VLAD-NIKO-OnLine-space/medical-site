<?php /* лист для печати: на каждый комплект — QR визитки врача и QR визиток пациенток с кодами; QR рисует qrcode-generator (MIT) в браузере */ ?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow">
<title>QR-коды комплектов<?= $kits ? ' № ' . $kits[0]['id'] . '–' . end($kits)['id'] : '' ?> — <?= e(content('site')['name']) ?></title>
<style>
body { margin: 24px; font-family: system-ui, -apple-system, "Segoe UI", sans-serif; color: #122021; }
h1 { margin: 0 0 4px; font-size: 22px; }
.hint { margin: 0 0 20px; color: #5a6a6b; font-size: 14px; }
.kit { display: grid; grid-template-columns: 90px 1fr 1fr; gap: 16px; align-items: center; padding: 14px 0; border-top: 1px solid #d4ebeb; break-inside: avoid; }
.kit__num { font-size: 20px; font-weight: 700; }
.qr { display: flex; gap: 14px; align-items: center; }
.qr__img { width: 120px; height: 120px; flex: none; }
.qr__img svg { width: 100%; height: 100%; display: block; }
.qr__label { margin: 0; font-size: 12px; color: #5a6a6b; }
.qr__code { margin: 2px 0; font-size: 26px; font-weight: 700; letter-spacing: 0.08em; }
.qr__url { margin: 0; font-size: 11px; color: #5a6a6b; word-break: break-all; }
.qr__save { margin-top: 6px; font: inherit; font-size: 12px; padding: 4px 10px; border: 1px solid #2cb3b0; border-radius: 999px; background: #fff; color: #127f80; cursor: pointer; }
@media print { .qr__save, .hint { display: none; } body { margin: 10mm; } }
</style>
</head>
<body>
<h1>QR-коды комплектов<?= $kits ? ' № ' . $kits[0]['id'] . '–' . end($kits)['id'] : '' ?></h1>
<p class="hint">Печать — Ctrl+P (⌘P). «Скачать SVG» — векторный файл для типографии, без потери качества при любом размере. QR ведут на сайт: код врача — на его вход, промокод — на главную, где он сам подставится при оплате.</p>
<?php foreach ($kits as $k): ?>
<?php $links = doctor_links($k); ?>
<div class="kit">
<div class="kit__num">№ <?= (int) $k['id'] ?></div>
<?php foreach (['doctor' => ['Визитка врача — код врача', $k['access_code'], 'vrach'], 'patient' => ['Визитки пациенток — промокод', $k['promo_code'], 'promokod']] as $kind => [$label, $code, $file]): ?>
<div class="qr" data-qr-box>
<div class="qr__img" data-qr="<?= e($links[$kind]) ?>" data-file="bestoncolog-<?= (int) $k['id'] ?>-<?= $file ?>-<?= e($code) ?>.svg"></div>
<div>
<p class="qr__label"><?= $label ?></p>
<p class="qr__code"><?= e($code) ?></p>
<p class="qr__url"><?= e($links[$kind]) ?></p>
<button class="qr__save" type="button" data-qr-save>Скачать SVG</button>
</div>
</div>
<?php endforeach; ?>
</div>
<?php endforeach; ?>
<script src="<?= e(asset('/assets/admin/vendor/qrcode-generator/qrcode.js')) ?>"></script>
<script src="<?= e(asset('/assets/admin/qr.js')) ?>"></script>
</body>
</html>
