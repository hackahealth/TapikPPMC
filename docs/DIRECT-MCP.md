# MCP مستقیم TapikPPMC — کاندیدای ۲.۳.۱۰

دو مسیر مستقل: PHP مستقیم و Cloudflare Worker موجود. PHP مستقیم عملیات داده را در همان فرایند PHP از طریق ApiController اجرا می‌کند؛ نه فراخوانی HTTP به خودش، نه نیاز به دسترسی شبکه خروجی. عملیات بیرونی (AI، پیامک، بروزرسانی و مانند آن) همچنان وابسته به سرویس بیرونی و تنظیمات سایت است.

## اتصال
- URL کامل: `https://payesh.tapik.ir/mcp.php`؛ سبک: `https://payesh.tapik.ir/mcp-lite.php` (یا دامنه همان نصب در حساب کاربری)
- Transport: Streamable HTTP, JSON, بدون session یا SSE
- Authorization: `Bearer <API token>` در هدر؛ همان توکن قابل ابطال سایت، نه URL، cookie یا query string.
- نسخه‌های handshake پشتیبانی‌شده: 2025-11-25، 2025-06-18 و 2025-03-26. کلاینت‌های نیازمند OAuth یا پروتکل دیگر باید جداگانه سازگار شوند.
- HTTPS در origin اجباری است. Apache/LiteSpeed mod_rewrite و انتقال هدر Authorization باید فعال باشند. از مسیر `/mcp.php` نیز برای تشخیص rewrite می‌توان استفاده کرد. پشت Cloudflare، TLS مبدأ Full (strict) باشد؛ به هدر forwarded-proto کلاینت اعتماد نمی‌شود.
- Origin مرورگر در صورت وجود باید دقیقاً با origin پیکربندی HTTPS سایت یکسان باشد. درخواست مدل‌ها بدون Origin پذیرفته می‌شود؛ CORS عمومی نیست.
- اگر مدل به خود سایت دسترسی ندارد، مسیر مستقیم این مشکل شبکه را حل نمی‌کند؛ Worker همان مسیر جایگزین است.

## عملکرد و حدود
62 ابزار قبلی با catalog هم‌منبع از Worker و چهار ابزار مستقیم جدید: get_tool_guide، find_project، find_inspector، preview_visit؛ همه عملیات از همان نگهبان‌های Bearer، read/write، نقش، محدوده نیروگاه، قرنطینه، هش فایل و Audit Log موجود استفاده می‌کنند. ابزارهای حساس حذف و نصب نسخه confirm=true می‌خواهند. reset همان DELETE-ALL را لازم دارد. بارگذاری مسیر مستقیم فقط base64 و حداکثر 25 MiB است؛ URL دلخواه به منظور جلوگیری از SSRF پذیرفته نیست. فایل خروجی بیش از 5 MiB در MCP بازگردانده نمی‌شود. نیازی به بازکردن پورت اضافی یا فعال‌کردن رله نیست.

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

## راهنمای مدل‌های محلی و مسیر Lite
- ابتدا `whoami({})`، سپس `get_tool_guide({"topic":"visits"})`. برای هر ابزار `get_tool_guide({"tool":"create_visit"})`، schema و مثال غیرقابل اجرا، پیش‌نیاز و گام بازخوانی را می‌دهد. گروه‌های دیگر: projects، progress، reports، accounts، system، sms.
- `find_project({"query":"نیروگاه ۱۰م نمونه"})` نام، کد، ظرفیت و شناسه واقعی را بازمی‌گرداند؛ انتخاب صریح لازم است. `find_inspector({"query":"نام بازرس","project_id":7})` برای مدیر/کنترلر؛ عدد نمونه را جایگزین کنید. بازرس برای خودش از whoami استفاده کند؛ هیچ ID ساختگی/تاریخ امروز استفاده نشود.
- Lite با نقش و read/write فهرست کوچک‌تر ارائه می‌کند. خواندن پروژه، پیشرفت، بازدید، گزارش، جستجوی پروژه/بازرس و ثبت پیش‌نویس بازدید و گزارش از مسیرهای مجاز. ابزارهای مدیریتی و تأیید حساس، بارگذاری فایل و عملیات پیشرفته در MCP کامل هستند. هر 62 ابزار پیشین در API مستقیم کامل باقی می‌ماند؛ راهنما هر 62 را پوشش می‌دهد. این نسخه اقدام‌های پرخطر را به مدل کوچک واگذار نمی‌کند. Worker قدیمی همچنان 62 ابزار دارد و راهنمای جدید از مسیر PHP ارائه می‌شود.
- در Lite، ابتدا preview_visit با project_id/date/inspector_id؛ سپس پس از مشاهده نام/تاریخ/بازرس، create_visit با همان ورودی‌ها و preview_hash و confirm=true. درخواست تغییر یافته یا بازدید غیرردشده مشابه رد می‌شود. inspector_id صریح الزامی است. پس از ساخت بازدید، `get_visit` و `get_visit_minutes` با ID واقعی برگشتی را اجرا کنید. هیچ تغییر درصد تأییدشده‌ای از عکس بدون شواهد و بازبینی انجام نشود. تکرار خودکار create_visit پس از timeout ممنوع؛ ابتدا get_visits بازخوانی شود. کنترل تکرار پیش از ثبت فعال است؛ idempotency ذخیره‌شده اتمیک برای create_visit هنوز پیاده نشده است.
- خطاهای نوع داده محل فیلد و نوع مورد انتظار و خطاهای API کد امن را می‌دهند. `params_json` از میزبان مدل ممکن است قبل از دریافت درخواست توسط MCP ایجاد شود؛ arguments باید object واقعی باشد.
- عکس/ویدئو/صدا: مدل حتی با دیدن عکس لزوماً به بایت‌های فایل دسترسی ندارد. اسکریپت `tools/ppmc_media_client.py` با Python 3 روی رایانه حاوی فایل اجرا شود، نه هاست. نمونه پیش‌نمایش (اعداد نمونه):

```powershell
python ppmc_media_client.py --url https://payesh.tapik.ir/mcp.php --visit-id 8 --project-id 7 --date 2026-01-15 --already-stamped "C:\Photos\site.jpg"
```

فقط بعد از تطبیق پروژه/بازدید/تاریخ و فایل‌ها گزینه `--confirm` را اضافه کنید. توکن را در prompt امن ترمینال یا متغیر محیطی PPMC_API_TOKEN بدهید. اسکریپت فقط بایت واقعی فایل‌های منتخب را منتقل، هش و شناسه ذخیره‌شده را بازخوانی، فایل تکراری با همان هش را رد و وضعیت قرنطینه را اعلام می‌کند. تاریخ چاپ‌شده عکس را به‌عنوان تاریخ بازدید تعیین کنید؛ اسکریپت OCR یا اثبات حضور فیزیکی ندارد. اگر سایت روی فایل واترمارک جدید انجام دهد، هش متفاوت را به‌عنوان نیازمند بازبینی گزارش می‌کند؛ فایل اصلی روی رایانه تغییر نمی‌کند. هیچ retry خودکار ندارد. فایل‌های اسکریپت را روی رایانه خود دانلود کنید.

### آزمون گام جدید
`php tests/lite_workflows.php`، `python tests/ppmc_media_client_test.py`، `python tests/direct_mcp_http.py`. اتصال واقعی Gemma/میزبان مدل، انتقال فایل واقعی، MariaDB عملیاتی و پذیرش DirectAdmin همچنان نیاز به تست میدانی مالک دارند.
