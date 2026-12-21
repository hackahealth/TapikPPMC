# Worker تاپیک (TapikPPMC)

طراحی و توسعه: یعقوب طیبی

این Worker روی Cloudflare اجرا می‌شود و سه کار انجام می‌دهد:

1. **سرور MCP** در آدرس `https://<worker>/mcp`. هر مدل هوش مصنوعی که MCP را پشتیبانی کند (Claude، Gemini و غیره) می‌تواند وضعیت نیروگاه‌ها، پیشرفت، هشدارها، پیش‌بینی و گزارش‌ها را بخواند و بخش‌های متنی گزارش پیش‌نویس را بنویسد؛ با توکن «نوشتن» داده وارد یا ویرایش و موارد در انتظار را تأیید/رد کند. احراز هویت با توکن API سایت است که در «حساب کاربری» ساخته می‌شود.
2. **رله سرویس‌هایی که از هاست ایرانی در دسترس نیستند**: تلگرام، Google Drive، سرویس هوش مصنوعی و Copernicus (تصاویر ماهواره‌ای). فقط میزبان‌های مجاز و فقط با رمز Worker.
3. **کرون پشتیبان**: هر ۱۵ دقیقه `cron.php` سایت را فراخوانی می‌کند.

## نصب

```bash
cd worker
npm i -g wrangler          # یا npx wrangler
wrangler login
# در داشبورد Worker متغیر ORIGIN را به آدرس سایت تنظیم کنید
wrangler secret put RELAY_SECRET   # یک رمز طولانی تصادفی
wrangler secret put CRON_TOKEN     # مقدار cron.token از فایل config.php سایت (اختیاری)
wrangler deploy
```

سپس در سایت: **تنظیمات ← Worker و رله**، آدرس Worker (مثلاً `https://tapikppmc-relay.<account>.workers.dev`) و همان رمز را وارد کنید و برای هر سرویس، گزینه «از طریق Worker» را روشن کنید.

## اتصال کلاینت هوش مصنوعی

- آدرس سرور MCP: `https://<worker>/mcp`
- نوع انتقال: Streamable HTTP
- هدر: `Authorization: Bearer <توکن API>`
- برای کلاینت‌هایی که هدر نمی‌پذیرند (Custom Connector در Claude.ai): `https://<worker>/mcp/<توکن API>` — این آدرس مانند رمز است؛ آن را جایی منتشر نکنید و در صورت افشا توکن را در «حساب کاربری» باطل کنید.

ابزارها: `whoami`، `list_projects`، `get_project`، `get_progress`، `get_documents`، `get_visits`، `get_visit`، `get_project_gallery`، `view_visit_media` (عکس را به خود مدل نشان می‌دهد)، `list_warnings`، `get_forecast`، `get_queue`، `list_reports`، `get_report`، `create_report`، `write_report_sections`.

ابزارهای نوشتن (توکن با دسترسی «نوشتن»): `upsert_projects` (ورود/ویرایش گروهی نیروگاه‌ها)، `set_project_wbs_dates`، `upsert_user` (فقط مدیر)، `list_pending`، `get_progress_report`، `review_progress_report`، `review_document`، `review_schedule`، `review_visit`، `create_visit`، `upload_visit_media` (عکس/فیلم/صدا با base64 یا url، حداکثر ۲۵ مگابایت)، `audio_to_report` (صدا ← متن و پیش‌نویس گزارش)، `write_visit_report`، `setup_bot` (ثبت توکن و وب‌هوک ربات بله/تلگرام)، `decide_quarantine_media`، `list_users`، `delete_user`، `delete_project`، `get_settings`، `update_settings`، `check_update`، `apply_update`، `reset_data` (مدیریتی: فقط مدیر). هر تصمیم با نام صاحب توکن در گزارش فعالیت‌ها ثبت می‌شود.

توکن با دسترسی «نوشتن» فقط برای مدیر و کارشناس کنترل پروژه ساخته می‌شود؛ گزارشی که از طریق MCP نوشته شود همچنان باید در سایت بازبینی، تأیید و منتشر شود.

### گالری عکس و فیلم بازدیدها (2.2.0)
- مدل هوش مصنوعی با `upload_visit_media` عکس یا فیلم را به گالری یک بازدید اضافه می‌کند؛ اگر بازدیدی نیست، اول `create_visit`.
- روی عکس تاریخ و UTM درج و هش ثبت می‌شود. فایلِ بدون موقعیت تأییدشده تا تأیید مدیر در قرنطینه است؛ بارگذاری با توکن مدیر خودکار تأیید می‌شود.
- حجم مجاز به `upload_max_filesize` و `post_max_size` هاست هم بستگی دارد (base64 حدود ۳۳٪ بزرگ‌تر از فایل است).
- گزارش صوتی: Gemini صدا را گوش می‌دهد (API کلاود صدا نمی‌پذیرد)، متن کامل، خلاصه و نتیجه چک‌لیست را به‌صورت پیش‌نویس در بازدید می‌نویسد؛ سپس کلاود با `write_visit_report` می‌تواند گزارش نهایی را بنویسد. همه تا بازبینی مدیر موقت است.
- عکس‌هایی که خودشان واترمارک تاریخ/UTM دارند دوباره واترمارک نمی‌شوند (`already_stamped` یا تنظیم «عکس‌ها» در حساب کاربری).
- ربات بله برای متقاضی: «📄 ارسال مدرک» (انتخاب مدرک یا مدرک جدید، فایل‌ها، درصد، ارسال برای بررسی) و «🖼 اطلاعات پروژه» (عکس/فیلم/صدا/متن، موقت تا بازبینی).

## ابزارهای مدیریت در نسخه ۲.۲.۲

این دستورات به نقش مدیر و مجوز نوشتن نیاز دارند. برای تست محلی بدون تماس با سرویس‌ها از `node worker/test.mjs` در ریشه مخزن استفاده کنید. پس از نصب سایت، نسخه Worker را هم روی همان سرویس Cloudflare با حفظ ORIGIN، مقادیر محرمانه و زمان‌بندی فعلی منتشر کنید. در کلاینت، فهرست ابزارها را تازه کنید.

| ابزار | کاربرد |
|---|---|
| sms_status | تنظیمات و موارد ناقص، بدون نمایش کلید |
| sms_credit و sms_lines | استعلام اعتبار و خطوط SMS.ir |
| sms_history و sms_delivery | فهرست ارسال و استعلام تحویل با id همان رکورد، بدون متن |
| sms_test و sms_test_otp | ارسال عادی یا کد آزمایشی به موبایل مدیر متصل |
| sms_send | یک پیام به کاربر فعال با id و text تا ۵۰۰ نویسه |
| sms_configure | تغییر انتخابی line، template_id و parameter به صورت رشته |
| list_activity و verify_activity | مرور رویدادها و کنترل زنجیره ثبت |
| list_backups و run_backup | مرور و ساخت پشتیبان دستی طبق تنظیمات سایت |
| ai_models | مدل فعلی و فهرست مدل‌های در دسترس |

برای ارسال، تغییر تنظیمات پیامک و ساخت پشتیبان، فقط با درخواست صریح کاربر مقدار `confirm: true` بفرستید. در API از `POST /api/v1/admin/actions` با نام ابزار در `action` استفاده کنید. در Worker قدیمی فقط برای عملیات پیامک و فقط از نسخه سایت ۲.۲.۲ به بعد، می‌توان از `update_settings` با ورودی `{"settings":{"sms_action":{"action":"sms_status"}}}` استفاده کرد. این درخواست به عنوان تنظیم ذخیره نمی‌شود. نتیجه پذیرش پیام با تحویل به گوشی تفاوت دارد.

## انتشار خودکار از GitHub با Workers Builds

این اتصال یک بار در حساب Cloudflare انجام می‌شود. از بخش Workers & Pages سرویس فعلی را انتخاب کنید. نام آن باید با name در wrangler.toml یکسان باشد. قبل از اتصال، در Settings → Variables and Secrets بررسی کنید ORIGIN آدرس واقعی سایت با https باشد و RELAY_SECRET و در صورت استفاده CRON_TOKEN در همان سرویس ثبت شده باشند. مقادیری که فقط داخل کد قدیمی داشبورد نوشته شده‌اند با استقرار مجدد از بین می‌روند. زمان‌بندی مخزن هر ۱۵ دقیقه است.

در Settings → Builds مخزن hackahealth/TapikPPMC را به همین سرویس متصل کنید. دسترسی GitHub را به همین مخزن محدود کنید.

| گزینه | مقدار |
|---|---|
| Production branch | main |
| Root directory | worker |
| Build command | node test.mjs |
| Deploy command | npx wrangler@4 deploy --keep-vars |
| Non-production branch builds | خاموش |

برای محدود کردن اجرا به پوشه Worker، مسیر watch را نسبت به ریشه مخزن روی worker/* و worker/**/* قرار دهید. آزمون به index.php در ریشه مخزن هم نیاز دارد. قبل از اولین انتشار، نسخه متناظر سایت را نصب کنید یا برای ابزارهای جدید تا نصب سایت منتظر بمانید. پس از انتشار، نسخه و origin را در /health و ابزارها را با tools/list بررسی کنید. اگر کلاینت فهرست را ذخیره کرده است، آن را تازه کنید. برای بازگشت از بخش Deployments نسخه قبلی را انتخاب کنید.
