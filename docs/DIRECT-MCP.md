# MCP مستقیم TapikPPMC — کاندیدای ۲.۳.۹

دو مسیر مستقل: PHP مستقیم و Cloudflare Worker موجود. PHP مستقیم عملیات داده را در همان فرایند PHP از طریق ApiController اجرا می‌کند؛ نه فراخوانی HTTP به خودش، نه نیاز به دسترسی شبکه خروجی. عملیات بیرونی (AI، پیامک، بروزرسانی و مانند آن) همچنان وابسته به سرویس بیرونی و تنظیمات سایت است.

## اتصال
- URL: `https://payesh.tapik.ir/mcp` (یا دامنه همان نصب در حساب کاربری)
- Transport: Streamable HTTP, JSON, بدون session یا SSE
- Authorization: `Bearer <API token>` در هدر؛ همان توکن قابل ابطال سایت، نه URL، cookie یا query string.
- نسخه‌های handshake پشتیبانی‌شده: 2025-11-25، 2025-06-18 و 2025-03-26. کلاینت‌های نیازمند OAuth یا پروتکل دیگر باید جداگانه سازگار شوند.
- HTTPS در origin اجباری است. Apache/LiteSpeed mod_rewrite و انتقال هدر Authorization باید فعال باشند. از مسیر `/mcp.php` نیز برای تشخیص rewrite می‌توان استفاده کرد. پشت Cloudflare، TLS مبدأ Full (strict) باشد؛ به هدر forwarded-proto کلاینت اعتماد نمی‌شود.
- Origin مرورگر در صورت وجود باید دقیقاً با origin پیکربندی HTTPS سایت یکسان باشد. درخواست مدل‌ها بدون Origin پذیرفته می‌شود؛ CORS عمومی نیست.
- اگر مدل به خود سایت دسترسی ندارد، مسیر مستقیم این مشکل شبکه را حل نمی‌کند؛ Worker همان مسیر جایگزین است.

## عملکرد و حدود
62 ابزار با catalog هم‌منبع از Worker؛ همه عملیات از همان نگهبان‌های Bearer، read/write، نقش، محدوده نیروگاه، قرنطینه، هش فایل و Audit Log موجود استفاده می‌کنند. ابزارهای حساس حذف و نصب نسخه confirm=true می‌خواهند. reset همان DELETE-ALL را لازم دارد. بارگذاری مسیر مستقیم فقط base64 و حداکثر 25 MiB است؛ URL دلخواه به منظور جلوگیری از SSRF پذیرفته نیست. فایل خروجی بیش از 5 MiB در MCP بازگردانده نمی‌شود. نیازی به بازکردن پورت اضافی یا فعال‌کردن رله نیست.

## آزمون آفلاین
```sh
node worker/export-direct-catalog.mjs --check
node worker/test.mjs
python3 tests/direct_mcp_http.py  # PHP 8.1+ و mbstring، DB مصنوعی، HTTP loopback
php tests/field_progress.php
php tests/field_progress_evidence.php
php tests/field_progress_evidence_api.php
php tests/visit_management.php
```
پس از هر تغییر ابزار Worker، catalog را با `node worker/export-direct-catalog.mjs` بازتولید کنید. آزمون HTTP از endpoint و ApiController واقعی با مرز DB مصنوعی استفاده می‌کند و اطلاعات مشتری یا توکن واقعی ندارد. راه‌اندازی واقعی DirectAdmin، اتصال مدل و دیتابیس MariaDB مستقل قبل از انتشار نهایی کنترل شوند.

## Smoke پس از استقرار
با توکن خواندنی خود در کلاینت، initialize، tools/list، whoami و list_projects را بررسی کنید. بدون توکن باید 401 و GET باید 405 بدهد (پس از برقراری HTTPS). با توکن محدود، نیروگاه خارج از محدوده و نوشتن رد شود. این آزمون‌ها هیچ داده عملیاتی را تغییر نمی‌دهند.
