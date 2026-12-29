<?php
// قالب پیشنهادی گزارش ماهانه پیشرفت (تا ارائه قالب مصوب کارفرما)
// type: auto = جدول/عدد از داده‌های تأییدشده، text = متن توسط کارشناس (پیش‌نویس با کمک هوش مصنوعی)
return [
    'project' => [
        ['key' => 'summary',    'title' => '۱. خلاصه مدیریتی',                       'type' => 'text', 'hint' => 'وضعیت کلی پروژه، پیشرفت واقعی در برابر برنامه، مهم‌ترین رخدادهای دوره و جمع‌بندی در حداکثر دو بند.'],
        ['key' => 'profile',    'title' => '۲. مشخصات نیروگاه',                       'type' => 'auto', 'source' => 'profile'],
        ['key' => 'progress',   'title' => '۳. پیشرفت وزنی و انحراف',                 'type' => 'auto', 'source' => 'progress'],
        ['key' => 'deviation',  'title' => '۴. تحلیل انحراف و علل تاخیر',            'type' => 'text', 'hint' => 'بندهای WBS با بیشترین انحراف منفی، علت (بر اساس مستندات و بازدیدها) و اثر بر تاریخ بهره‌برداری.'],
        ['key' => 'documents',  'title' => '۵. مستندات بررسی‌شده در دوره',            'type' => 'auto', 'source' => 'documents'],
        ['key' => 'visits',     'title' => '۶. بازدیدهای میدانی',                     'type' => 'auto', 'source' => 'visits'],
        ['key' => 'findings',   'title' => '۷. یافته‌های بازدید',                     'type' => 'text', 'hint' => 'مشاهدات بازرسان در دوره، موارد عدم انطباق و وضعیت کارگاه.'],
        ['key' => 'warnings',   'title' => '۸. هشدارها',                              'type' => 'auto', 'source' => 'warnings'],
        ['key' => 'forecast',   'title' => '۹. پیش‌بینی تاریخ بهره‌برداری',           'type' => 'auto', 'source' => 'forecast'],
        ['key' => 'recommend',  'title' => '۱۰. پیشنهادها و اقدامات اصلاحی',          'type' => 'text', 'hint' => 'اقدامات لازم از سوی متقاضی و پیشنهاد به کارفرما (مثلاً درخواست برنامه جبرانی).'],
        ['key' => 'monthly_photos', 'title' => 'تصاویر بازدیدهای تأییدشده ماه', 'type' => 'auto', 'source' => 'monthly_photos'],
        ['key' => 'monthly_satellite', 'title' => 'تصاویر ماهواره‌ای تأییدشده ماه', 'type' => 'auto', 'source' => 'monthly_satellite'],
    ],
    'overall' => [
        ['key' => 'summary',    'title' => '۱. خلاصه مدیریتی',                       'type' => 'text', 'hint' => 'وضعیت کل پروژه‌های تحت نظارت، مگاوات در بهره‌برداری، روند و نکات مهم دوره.'],
        ['key' => 'portfolio',  'title' => '۲. وضعیت کلی پروژه‌ها',                   'type' => 'auto', 'source' => 'portfolio'],
        ['key' => 'forecast6',  'title' => '۳. پیش‌بینی مگاوات بهره‌برداری ۶ ماه آتی', 'type' => 'auto', 'source' => 'forecast6'],
        ['key' => 'warnings',   'title' => '۴. پروژه‌های دارای هشدار',               'type' => 'auto', 'source' => 'warnings_all'],
        ['key' => 'analysis',   'title' => '۵. تحلیل',                               'type' => 'text', 'hint' => 'تحلیل علل تاخیر رایج، گلوگاه‌ها (مجوز، تامین مالی، تجهیزات، اتصال به شبکه) و ریسک‌ها.'],
        ['key' => 'recommend',  'title' => '۶. پیشنهاد به کارفرما',                   'type' => 'text', 'hint' => 'اقدامات پیشنهادی به شرکت برق منطقه‌ای یزد.'],
        ['key' => 'monthly_photos', 'title' => 'تصاویر بازدیدهای تأییدشده ماه', 'type' => 'auto', 'source' => 'monthly_photos'],
        ['key' => 'monthly_satellite', 'title' => 'تصاویر ماهواره‌ای تأییدشده ماه', 'type' => 'auto', 'source' => 'monthly_satellite'],
    ],
];
