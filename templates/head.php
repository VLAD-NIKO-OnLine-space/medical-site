<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($page['title']) ?></title>
<meta name="description" content="<?= e($page['description']) ?>">
<meta name="robots" content="<?= e(in_array($url, INDEX_PAGES, true) ? 'index, follow' : SITE_ROBOTS) ?>">
<?php if ($url !== '/404/'): ?>
<link rel="canonical" href="<?= e($site['domain'] . $url) ?>">
<meta property="og:url" content="<?= e($site['domain'] . $url) ?>">
<?php endif; ?>
<meta property="og:type" content="website">
<meta property="og:site_name" content="<?= e(content('site')['name']) ?>">
<meta property="og:title" content="<?= e($page['title']) ?>">
<meta property="og:description" content="<?= e($page['description']) ?>">
<meta property="og:image" content="<?= e($site['domain']) ?>/assets/img/hero-1280.jpg">
<meta property="og:image:width" content="1280">
<meta property="og:image:height" content="720">
<meta name="twitter:card" content="summary_large_image">
<link rel="icon" href="/favicon.ico" sizes="48x48">
<link rel="icon" href="/favicon.svg" type="image/svg+xml">
<link rel="apple-touch-icon" href="/apple-touch-icon.png">
<?php /* установка как приложения — только вошедшим: гостю с рекламы браузер не должен предлагать «Установить» */ ?>
<?php if (current_client()): ?>
<link rel="manifest" href="/site.webmanifest">
<?php endif; ?>
<meta name="theme-color" content="#f1f9f9">
<?php /* шрифт нужен уже первому экрану: браузер начинает качать его вместе с CSS, а не после разбора стилей */ ?>
<link rel="preload" href="/assets/fonts/inter-core.woff2" as="font" type="font/woff2" crossorigin>
<link rel="preload" href="/assets/fonts/unbounded-500.woff2" as="font" type="font/woff2" crossorigin>
<?php foreach (array_unique($page['styles']) as $href): ?>
<link rel="stylesheet" href="<?= e(asset($href)) ?>">
<?php endforeach; ?>
<link rel="stylesheet" href="<?= e(asset('/assets/css/style.css')) ?>">
<script>document.documentElement.classList.add("js")</script>
<script type="module" src="<?= e(asset('/assets/js/header.js')) ?>"></script>
<script type="module" src="<?= e(asset('/assets/js/icons.js')) ?>"></script>
<script type="module" src="<?= e(asset('/assets/js/video.js')) ?>"></script>
<?php foreach (array_unique($page['scripts']) as $src): ?>
<script type="module" src="<?= e(asset($src)) ?>"></script>
<?php endforeach; ?>
<?php /* модули Morphicons подгружают друг друга цепочкой — заранее качаем все сразу, без ожидания каждого звена */ ?>
<?php foreach (['element.js', 'controller-CXZuwJ_M.js', 'dom.js', 'spring-CFHloqPP.js', 'normalize-CYnN3Npw.js'] as $f): ?>
<link rel="modulepreload" href="/assets/js/vendor/morphicons/<?= $f ?>">
<?php endforeach; ?>
<?php /* без Метрики там, где почта, пароль, код или одноразовая ссылка в адресе */ ?>
<?php if (!in_array($url, ['/vhod/', '/kabinet/', '/oplata/', '/parol/', '/vrach/'], true)): ?>
<!-- Yandex.Metrika counter -->
<script>
document.addEventListener("analytics-consent", () => {
    (function(m,e,t,r,i,k,a){
        m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
        m[i].l=1*new Date();
        for (var j = 0; j < document.scripts.length; j++) {if (document.scripts[j].src === r) { return; }}
        k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a)
    })(window, document,'script','https://mc.yandex.ru/metrika/tag.js?id=114767836', 'ym');

    ym(114767836, 'init', {ssr:true, webvisor:true, clickmap:true, ecommerce:"dataLayer", referrer: document.referrer, url: location.href, accurateTrackBounce:true, trackLinks:true});
}, { once: true });
</script>
<!-- /Yandex.Metrika counter -->
<?php endif; ?>
</head>
