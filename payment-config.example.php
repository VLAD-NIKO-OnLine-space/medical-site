<?php
// Настройки оплаты ЮKassa и почты. Скопировать в payment-config.php (он в .gitignore) и вписать ключи:
//   cp payment-config.example.php payment-config.php
// Пока shop_id или secret_key пустые, оплата выключена: «Купить доступ» ведёт по ссылке из админки.
return [
    // Личный кабинет ЮKassa → Интеграция → Ключи API
    'shop_id' => '',
    'secret_key' => '',
    'api_url' => 'https://api.yookassa.ru/v3',
    // чек 54-ФЗ: 1 — без НДС (ИП на УСН), service — услуга, full_payment — полная оплата
    'vat_code' => 1,
    'payment_subject' => 'service',
    'payment_mode' => 'full_payment',
    // тестовый магазин (secret_key начинается с test_): оплата видна только браузеру, открывшему
    // https://bestoncolog.ru/oplata/?tester=<tester_key>; остальным — как без ключей. Ключ — от 16 символов
    'tester_key' => '',
    // письмо владельцу о каждой оплате; пусто — на почту поддержки из подвала сайта
    'notify_email' => '',
    // уведомления принимаются только с адресов ЮKassa; false — только для локального теста
    'webhook_check_ip' => true,
    // почта для писем покупателям; пусто в host — письма не отправляются (ошибка в data/payments.log)
    // ssl — порт 465, tls — STARTTLS на 587. Mail.ru: smtp.mail.ru, 465, ssl, пароль приложения
    'smtp' => [
        'host' => '',
        'port' => 465,
        'secure' => 'ssl',
        'user' => '',
        'pass' => '',
        'from' => '',
        'from_name' => 'BestOncolog',
    ],
];
