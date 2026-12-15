<?php
// نمونه فایل تنظیمات. نصب‌کننده (/install) این فایل را با نام config.php می‌سازد.
return [
    'db' => [
        'host'    => 'localhost',
        'port'    => 3306,
        'name'    => 'tapikppmc',
        'user'    => 'tapikppmc',
        'pass'    => '',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'name'      => 'تاپیک — سامانه پایش و کنترل پیشرفت پروژه',
        'url'       => 'https://example.ir',
        'base_path' => '',          // اگر در زیرپوشه نصب شده: '/ppmc'
        'key'       => 'CHANGE-ME', // کلید تصادفی ۶۴ کاراکتری (نصب‌کننده می‌سازد)
        'timezone'  => 'Asia/Tehran',
        'debug'     => false,
    ],
    'cron' => [
        'token' => 'CHANGE-ME',
    ],
];
