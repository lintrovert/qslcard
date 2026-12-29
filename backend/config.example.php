<?php

return [
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'qsl_manager',
        'username' => 'qsl_user',
        'password' => 'change_me',
        'charset' => 'utf8mb4',
        // 'ssl' => true,                 // encrypt the connection (certificate not checked)
        // 'ssl_ca' => '/path/to/ca.pem', // encrypt and check the certificate and its host name
    ],
    'app' => [
        'admin_email' => '',
        'site_name' => 'QSL 卡片寄送管理',
        'timezone' => 'Asia/Hong_Kong',
        'origin_grid' => 'OM89XP',
        'cors_allowed_origins' => [], // same-origin only; list origins like 'https://example.com' if needed
        'admin_token' => '',
    ],
    'notifications' => ['enabled' => false],
    'card_scan' => ['instructions' => ''], // what the card reading service is asked to do, see docs/received-gallery.md; empty = off
    'mail' => [
        'enabled' => false,
        'transport' => 'smtp',
        'host' => '',
        'port' => 587,
        'encryption' => 'tls',
        'auth' => true,
        'username' => '',
        'password' => '',
        'from_address' => '',
        'from_name' => 'QSL 卡片寄送管理',
        'reply_to' => '',
        'timeout' => 15,
    ],
];
