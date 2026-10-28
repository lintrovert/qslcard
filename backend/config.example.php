<?php

return [
    'wavelog' => [
        'site_url' => 'https://your-wavelog.example',
        'callsign' => 'YOUR_CALLSIGN',
        'base_url' => '',
        'token' => '',
        'oqrs_url' => '',
        'visitor_url' => '',
    ],
    'db' => [
        'host' => '127.0.0.1',
        'port' => 3306,
        'database' => 'qsl_manager',
        'username' => 'qsl_user',
        'password' => 'change_me',
        'charset' => 'utf8mb4',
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
