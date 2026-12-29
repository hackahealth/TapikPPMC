/**
 * تاپیک — سامانه پایش و کنترل پیشرفت پروژه — Cloudflare Worker
 * طراحی و توسعه: یعقوب طیبی
 *
 *  /mcp                     MCP server (Streamable HTTP, JSON responses); Bearer = API token of the site
 *  /fwd/{secret}/{host}/…   forward proxy for services blocked from Iranian hosts (allow-listed hosts only)
 *  /tg-hook?target=…        Telegram webhook relay to the site (target must be under ORIGIN)
 *  /health                  status
 *  cron                     calls ORIGIN/cron.php?token=CRON_TOKEN
 */

// ===== تنظیمات =====
// اگر در داشبورد Cloudflare متغیر نساخته‌اید، همین‌جا پر کنید (متغیرهای داشبورد در صورت وجود اولویت دارند).
const CONFIG = {
  ORIGIN: '',        // آدرس سایت بدون / آخر، مثلاً 'https://ppmc.example.ir'
  RELAY_SECRET: '',  // رمز طولانی تصادفی؛ همان «رمز Worker» در تنظیمات سایت
  CRON_TOKEN: '',    // اختیاری: cron.token از config/config.php سایت
};
const withConfig = (env) => ({ ...env, ORIGIN: env.ORIGIN || CONFIG.ORIGIN, RELAY_SECRET: env.RELAY_SECRET || CONFIG.RELAY_SECRET, CRON_TOKEN: env.CRON_TOKEN || CONFIG.CRON_TOKEN });

const ALLOWED_HOSTS = new Set([
  'api.telegram.org',
  'api.anthropic.com',
  'generativelanguage.googleapis.com',
  'identity.dataspace.copernicus.eu',
  'sh.dataspace.copernicus.eu',
  'catalogue.dataspace.copernicus.eu',
  'oauth2.googleapis.com',
  'www.googleapis.com',
  'api.github.com',
  'github.com',
  'objects.githubusercontent.com',
  'release-assets.githubusercontent.com',
]);

const SERVER_INFO = { name: 'tapikppmc', version: '2.3.4' };
const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

const confirmation = { type: 'boolean', enum: [true], description: 'فقط با درخواست صریح کاربر' };
const limit = { type: 'integer', minimum: 1, maximum: 100 };
const id = { type: 'integer', minimum: 1 };
const adminTool = (name, description, properties = {}, required = []) => ({
  name, description: 'مدیر — ' + description,
  inputSchema: { type: 'object', properties, required, additionalProperties: false },
  call: (args, api) => api('POST', '/admin/actions', { ...args, action: name }),
});

const TOOLS = [
  adminTool('sms_status', 'پنل اصلی و پشتیبان، خط و تنظیمات قالب بدون کلید'),
  adminTool('sms_credit', 'اعتبار SMS.ir'),
  adminTool('sms_lines', 'خطوط SMS.ir'),
  adminTool('sms_history', 'سوابق ارسال بدون متن یا شماره', { limit }),
  adminTool('sms_delivery', 'وضعیت تحویل با شناسه رکورد sms_history', { id }, ['id']),
  adminTool('sms_test', 'یک پیامک عادی به خود مدیر', { confirm: confirmation }, ['confirm']),
  adminTool('sms_test_otp', 'کد آزمایشی به خود مدیر', { confirm: confirmation }, ['confirm']),
  adminTool('sms_send', 'ارسال پیامک به یک کاربر فعال با شناسه کاربر', { id, text: { type: 'string', minLength: 1, maxLength: 500 }, confirm: confirmation }, ['id','text','confirm']),
  adminTool('sms_configure', 'اصلاح خط، شناسه قالب یا نام متغیر SMS.ir بدون تغییر کلید', {
    line: { type: 'string' }, template_id: { type: 'string' }, parameter: { type: 'string' }, confirm: confirmation,
  }, ['confirm']),
  adminTool('list_backups', 'فهرست نسخه‌های پشتیبان', { limit }),
  adminTool('run_backup', 'ایجاد پشتیبان دستی طبق تنظیمات سایت', { confirm: confirmation }, ['confirm']),
  adminTool('list_activity', 'سوابق فعالیت بدون جزئیات خصوصی', { limit }),
  adminTool('verify_activity', 'بررسی یکپارچگی گزارش فعالیت'),
  adminTool('ai_models', 'مدل فعلی و مدل‌های موجود هوش مصنوعی'),
  { name: 'whoami', description: 'کاربر و نقش توکن فعلی', inputSchema: { type: 'object', properties: {} }, call: (a, api) => api('GET', '/me') },
  {
    name: 'list_projects', description: 'فهرست نیروگاه‌ها با ظرفیت، وضعیت، پیشرفت واقعی/برنامه، SPI و پیش‌بینی بهره‌برداری',
    inputSchema: { type: 'object', properties: { status: { type: 'string', description: 'development|site_prep|construction|grid|partial|operating|suspended' }, county: { type: 'string' }, q: { type: 'string', description: 'جستجو در نام، متقاضی یا کد' } } },
    call: (a, api) => api('GET', '/projects' + qs(a, ['status', 'county', 'q'])),
  },
  {
    name: 'get_project', description: 'خلاصه یک نیروگاه: مشخصات، پیشرفت، برنامه فعال، هشدارها، آخرین بازدید',
    inputSchema: { type: 'object', properties: { id: { type: 'string', description: 'شناسه یا کد نیروگاه' } }, required: ['id'] },
    call: (a, api) => api('GET', '/projects/' + enc(a.id)),
  },
  {
    name: 'get_progress', description: 'پیشرفت هر بند WBS (وزن، تأییدشده، ادعا، برنامه، انحراف) و تاریخچه',
    inputSchema: { type: 'object', properties: { id: { type: 'string' }, date: { type: 'string', description: 'YYYY-MM-DD میلادی (اختیاری)' } }, required: ['id'] },
    call: (a, api) => api('GET', '/projects/' + enc(a.id) + '/progress' + qs(a, ['date'])),
  },
  {
    name: 'approve_field_progress', description: 'تأیید مستقیم پیشرفت یک یا چند بند WBS بر مبنای بازدید تأییدشده، فقط مدیر/کنترلر با توکن نوشتن و دستور صریح کاربر. تاریخ باید تاریخ بازدید باشد؛ بند باید در چک‌لیست یا مشاهده غیرخالی ذخیره‌شده صورتجلسه همان بازدید ثبت شده باشد. تصمیم جدید حتی اصلاح کاهشی را پایدار ثبت می‌کند. اقلام دیگر تغییر نمی‌کنند.',
    inputSchema: { type: 'object', additionalProperties: false, properties: {
      id: { type: 'string' }, visit_id: id, date: { type: 'string', pattern: '^\\d{4}-\\d{2}-\\d{2}$' }, confirm: confirmation, request_id: { type: 'string', minLength:16, maxLength:64, description:'Unique idempotency key; reuse only for identical retry' },
      items: { type: 'array', minItems: 1, maxItems: 100, items: { type: 'object', additionalProperties: false,
        properties: { wbs: { type: 'string' }, progress: { type: 'number', minimum: 0, maximum: 100 }, reason: { type: 'string', minLength: 5, maxLength: 1000 } },
        required: ['wbs','progress','reason'] } }
    }, required: ['id','visit_id','date','confirm','request_id','items'] },
    call: (a, api) => { if (a.confirm !== true) throw new Error('confirm=true required'); const { id, ...b } = a; return api('POST','/projects/'+enc(id)+'/field-progress',b); }
  },
  {
    name: 'approve_admin_progress', description: 'ثبت مستقیم درصد همه بندهای برگ WBS طبق تصمیم صریح مدیر با توکن write؛ بدون نیاز به پیوست یا وجود بند در چک‌لیست. تاریخ میلادی و دلیل اجباری؛ بازدید تأییدشده اختیاری. صفر و اصلاح کاهشی معتبر است. منبع admin_direct و تاریخچه ثبت می‌شود.',
    inputSchema: { type:'object', additionalProperties:false, properties:{
      id:{type:'string'}, visit_id:id, date:{type:'string',pattern:'^\\d{4}-\\d{2}-\\d{2}$'}, confirm:confirmation,
      request_id:{type:'string',minLength:16,maxLength:64,description:'Unique idempotency key; reuse only for identical retry'},
      items:{type:'array',minItems:1,maxItems:100,items:{type:'object',additionalProperties:false,properties:{wbs:{type:'string'},progress:{type:'number',minimum:0,maximum:100},reason:{type:'string',minLength:5,maxLength:1000}},required:['wbs','progress','reason']}}
    },required:['id','date','confirm','request_id','items']},
    call:(a,api)=>{if(a.confirm!==true)throw new Error('confirm=true required');const {id,...b}=a;return api('POST','/projects/'+enc(id)+'/admin-progress',b);}
  },
  {
    name: 'get_field_progress_history', description: 'سوابق تصمیمات مستقیم مدیر/کنترلر، درصد قبل و بعد، دلیل، منبع (visit یا admin_direct)، شناسه بازدید اختیاری و تاریخ',
    inputSchema: { type: 'object', properties: { id: { type: 'string' }, limit, after: { type: 'integer', minimum: 0 } }, required: ['id'] },
    call: (a,api) => api('GET','/projects/'+enc(a.id)+'/field-progress'+qs(a,['limit','after'])),
  },
  {
    name: 'get_documents', description: 'مدارک و MDL نیروگاه با وضعیت بررسی',
    inputSchema: { type: 'object', properties: { id: { type: 'string' } }, required: ['id'] },
    call: (a, api) => api('GET', '/projects/' + enc(a.id) + '/documents'),
  },
  {
    name: 'get_visits', description: 'بازدیدهای میدانی و برنامه بازدید نیروگاه',
    inputSchema: { type: 'object', properties: { id: { type: 'string' } }, required: ['id'] },
    call: (a, api) => api('GET', '/projects/' + enc(a.id) + '/visits'),
  },
  {
    name: 'get_visit', description: 'جزئیات بازدید و تمام بندهای چک‌لیست، فهرست صفحه‌بندی شده مدیا با نوع و MIME؛ برای متن صورتجلسه get_visit_minutes',
    inputSchema: { type: 'object', properties: { id: { type: 'integer', description: 'شناسه بازدید' }, type: { type: 'string', enum: ['photo', 'video', 'audio','text','file'] }, limit, after: { type: 'integer', minimum: 0 } }, required: ['id'] },
    call: (a, api) => api('GET', '/visits/' + enc(a.id) + qs(a, ['type','limit','after'])),
  },
  {
    name: 'get_visit_minutes', description: 'صورتجلسه ثبت‌شده با شماره، عنوان، سربرگ، مشاهدات، چک‌لیست، بازرس، تاریخ و لینک چاپ خصوصی؛ مقدار خالی با صفر فرق دارد.',
    inputSchema: { type: 'object', properties: { id }, required: ['id'] },
    call: (a,api) => api('GET','/visits/'+enc(a.id)+'/minutes'),
  },
  {
    name: 'download_visit_minutes_docx', description: 'نسخه Word واقعی صورتجلسه ثبت‌شده، تا ۵ مگابایت؛ برای PDF از download_visit_minutes_pdf استفاده کنید.',
    inputSchema: { type: 'object', properties: { id }, required: ['id'] },
    call: (a,api,raw) => retrieveBinary(raw, '/visits/'+enc(a.id)+'/minutes.docx', 'ppmc://minutes/'+enc(a.id)+'.docx'),
  },
  {
    name: 'download_visit_minutes_pdf', description: 'فایل PDF واقعی صورتجلسه ذخیره‌شده با همان مجوز مشاهده بازدید؛ خطای 503 یعنی موتور PDF نصب نشده است و نسخه Word یا چاپ خصوصی جایگزین است.',
    inputSchema: { type: 'object', properties: { id }, required: ['id'] },
    call: (a,api,raw) => retrieveBinary(raw, '/visits/'+enc(a.id)+'/minutes.pdf', 'ppmc://minutes/'+enc(a.id)+'.pdf'),
  },
  {
    name: 'get_project_gallery', description: 'گالری صفحه‌بندی شده مدیای نیروگاه، گروه‌بندی شده بر اساس بازدید؛ ادامه با next_after',
    inputSchema: { type: 'object', properties: { id: { type: 'string', description: 'شناسه یا کد نیروگاه' }, type: { type: 'string', enum: ['photo','video','audio','text','file'] }, limit, after: { type: 'integer', minimum: 0 } }, required: ['id'] },
    call: (a, api) => api('GET', '/projects/' + enc(a.id) + '/gallery' + qs(a, ['type','limit','after'])),
  },
  {
    name: 'view_visit_media', description: 'دریافت محتوای فایل مجاز بازدید تا ۵ مگابایت؛ عکس/صوت مستقیماً و سایر باینری‌ها به شکل resource. برای فایل بزرگ از api_url خصوصی با همان Bearer استفاده کنید.',
    inputSchema: { type: 'object', properties: { id }, required: ['id'] },
    call: async (a, api, raw) => {
      return retrieveBinary(raw, '/media/'+enc(a.id), 'ppmc://media/'+enc(a.id));
    },
  },
  {
    name: 'create_visit', description: 'ثبت بازدید گذشته (بدون تأیید حضور زنده) برای پروژه و بازرس مجاز. تاریخ میلادی یا شمسی؛ بازدید در قرنطینه تا تأیید مدیر. نیاز به دسترسی نوشتن.',
    inputSchema: { type: 'object', properties: { project_id: { type: 'string', description: 'شناسه یا کد نیروگاه' }, date: { type: 'string' }, summary: { type: 'string', maxLength: 20000 }, lat: { type: 'number', minimum: -90, maximum: 90 }, lng: { type: 'number', minimum: -180, maximum: 180 }, inspector_id: { type: 'integer', minimum: 1 } }, required: ['project_id','date'] },
    call: (a, api) => { const { project_id, ...b } = a; return api('POST', '/projects/' + enc(project_id) + '/visits', b); },
  },
  {
    name: 'reschedule_visit', description: 'اصلاح تاریخ بازدید ثبت‌شده غیرحضوری و تأییدنشده؛ حفظ شناسه و شواهد، بدون تغییر تاریخ واقعی مدیا/GPS. دلیل الزامی؛ تاریخ آینده یا بازدید تأییدشده مجاز نیست.',
    inputSchema: { type:'object', properties:{id:{type:'integer',minimum:1},date:{type:'string'},reason:{type:'string',minLength:1,maxLength:500}},required:['id','date','reason'] },
    call: (a, api) => { const {id,...b}=a; return api('POST','/visits/'+enc(id)+'/reschedule',b); },
  },
  {
    name: 'set_visit_checks', description: 'ثبت یا ویرایش تکی/جمعی مشاهده چک‌لیست با شناسه ردیف و WBS. صفر با null متفاوت است؛ evidence_ids شناسه مدیای همین بازدید و بند است. هیچ پیشرفت یا مدیایی تأیید نمی‌شود. کل دسته اتمیک است.',
    inputSchema: {type:'object',properties:{id:{type:'integer',minimum:1},checks:{type:'array',minItems:1,maxItems:200,items:{type:'object',properties:{check_id:{type:'integer',minimum:1},wbs:{type:'string'},result:{type:'string',enum:['ok','nok','na']},progress:{type:['number','null'],minimum:0,maximum:100},note:{type:['string','null'],maxLength:500},evidence_ids:{type:'array',maxItems:50,items:{type:'integer',minimum:1}}},required:['check_id','wbs']}}},required:['id','checks']},
    call: (a, api) => { const {id,...b}=a; return api('POST','/visits/'+enc(id)+'/checks',b); },
  },
  {
    name: 'upload_visit_media', description: 'بارگذاری عکس، فیلم یا صدا در بازدید، حداکثر ۲۵ MiB. برای پیوست محلی ChatGPT/کلاینت، محتوای فایل را با data_base64 بفرستید؛ مسیر محلی، file_id یا لینک خصوصی قابل دریافت نیست. url فقط لینک مستقیم HTTPS قابل دریافت بدون توکن است. تاریخ واقعی و مختصات خوانده‌شده از واترمارک را در taken_at و lat/lng اعلام کنید؛ تأیید حضور محسوب نمی‌شوند. نیاز به دسترسی نوشتن.',
    inputSchema: {
      type: 'object', additionalProperties: false,
      properties: {
        visit_id: id, filename: { type: 'string', description: 'نام فایل با پسوند، مثل site.webp یا walk.mp4' },
        data_base64: { type: 'string', description: 'محتوای واقعی پیوست به Base64 یا data URL (نه مسیر یا شناسه فایل)' },
        url: { type: 'string', description: 'فقط لینک مستقیم HTTPS بدون احراز هویت اضافی یا redirect؛ برای فایل محلی data_base64' },
        type: { type: 'string', enum: ['photo', 'video', 'audio'] }, caption: { type: 'string', description: 'شرح عکس/فیلم/صدا' }, wbs: { type: 'string', description: 'کد بند WBS' },
        lat: { type: 'number', minimum: -80, maximum: 84, description: 'عرض جغرافیایی WGS84 عکس؛ همراه lng، اعلامی و تأییدنشده' },
        lng: { type: 'number', minimum: -180, maximum: 180, description: 'طول جغرافیایی WGS84 عکس؛ همراه lat' },
        taken_at: { type: 'string', description: 'تاریخ واقعی خوانده‌شده از تصویر با منطقه زمانی، ISO 8601 مانند 2026-01-02T13:20:42+03:30؛ در صورت نامشخص بودن حذف شود' },
        already_stamped: { type: 'boolean', description: 'عکس خودش واترمارک تاریخ/UTM دارد؛ واترمارک دوباره زده نشود (پیش‌فرض: تنظیم کاربر)' },
        audio_report: { type: 'boolean', description: 'برای صدا: بلافاصله با هوش مصنوعی به گزارش بازدید تبدیل شود' },
      },
      required: ['visit_id'],
    },
    call: async (a, api) => {
      const { visit_id, url, ...b } = a;
      if (!Number.isSafeInteger(visit_id) || visit_id < 1) throw new Error('visit_id نامعتبر است.');
      if (b.data_base64 != null && url != null) throw new Error('فقط یکی از data_base64 یا url را ارسال کنید.');
      if (b.data_base64 != null) b.data_base64 = validateUploadBase64(b.data_base64);
      else if (url != null) {
        const { bytes, filename } = await fetchVisitUpload(url);
        b.data_base64 = b64(bytes);
        if (!b.filename) b.filename = filename;
      } else throw new Error('data_base64 یا url لازم است؛ پیوست محلی را به Base64 تبدیل کنید.');
      return api('POST', '/visits/' + enc(visit_id) + '/media', b);
    },
  },
  {
    name: 'audio_to_report', description: 'تبدیل گزارش صوتی بازرس (media id از get_visit) به متن کامل و پیش‌نویس گزارش بازدید: خلاصه، نتیجه و درصد پیشرفت بندهای چک‌لیست، مشکلات. با apply=false فقط متن و پیشنهاد برمی‌گردد و چیزی ثبت نمی‌شود. همه‌چیز تا بازبینی مدیر موقت است.',
    inputSchema: { type: 'object', properties: { id: { type: 'integer', description: 'شناسه فایل صوتی' }, apply: { type: 'boolean', default: true } }, required: ['id'] },
    call: (a, api) => api('POST', '/media/' + enc(a.id) + '/transcribe', { apply: a.apply !== false }),
  },
  {
    name: 'write_visit_report', description: 'نوشتن گزارش نهایی بازدید (پیش‌نویس تا تأیید مدیر): summary متن گزارش، mode=replace|append، checks=[{check_id,wbs,result,progress,note,evidence_ids}]; در WBS چندردیفی شناسه ردیف الزامی. فقط از مشاهدات واقعی (متن صدا، عکس‌ها، یادداشت‌ها) استفاده کنید.',
    inputSchema: {
      type: 'object',
      properties: {
        id: { type: 'integer', description: 'شناسه بازدید' }, summary: { type: 'string' }, mode: { type: 'string', enum: ['replace', 'append'] },
        checks: { type: 'array', maxItems:200, items: { type: 'object', properties: { check_id:{type:'integer',minimum:1}, wbs: { type: 'string' }, result: { type: 'string', enum: ['ok', 'nok', 'na'] }, progress: { type: ['number','null'], minimum:0,maximum:100 }, note: { type: ['string','null'],maxLength:500 }, evidence_ids:{type:'array',maxItems:50,items:{type:'integer',minimum:1}} }, required: ['wbs'] } },
      },
      required: ['id'],
    },
    call: (a, api) => { const { id, ...b } = a; return api('POST', '/visits/' + enc(id) + '/report', b); },
  },
  {
    name: 'setup_bot', description: 'راه‌اندازی ربات بله یا تلگرام (فقط مدیر): ذخیره توکن و ثبت وب‌هوک سایت. خروجی شامل مشخصات ربات و وضعیت وب‌هوک است.',
    inputSchema: { type: 'object', properties: { platform: { type: 'string', enum: ['bale', 'telegram'], default: 'bale' }, token: { type: 'string' }, username: { type: 'string' } } },
    call: (a, api) => api('POST', '/bot/setup', a),
  },
  { name: 'list_warnings', description: 'هشدارهای زودهنگام باز (قرمز/زرد)', inputSchema: { type: 'object', properties: {} }, call: (a, api) => api('GET', '/warnings') },
  {
    name: 'get_forecast', description: 'پیش‌بینی مگاوات بهره‌برداری ماه‌های آینده (قطعی/محتمل/کم‌احتمال) و تاریخ پیش‌بینی هر نیروگاه',
    inputSchema: { type: 'object', properties: { months: { type: 'integer', default: 6 } } },
    call: (a, api) => api('GET', '/forecast' + qs(a, ['months'])),
  },
  { name: 'get_queue', description: 'کارهای در انتظار بررسی (مدارک، بازدید، قرنطینه، برنامه، گزارش)', inputSchema: { type: 'object', properties: {} }, call: (a, api) => api('GET', '/queue') },
  { name: 'list_reports', description: 'فهرست گزارش‌های ماهانه', inputSchema: { type: 'object', properties: {} }, call: (a, api) => api('GET', '/reports') },
  {
    name: 'get_report', description: 'یک گزارش با جدول‌های داده تأییدشده و متن بخش‌ها',
    inputSchema: { type: 'object', properties: { id: { type: 'integer' } }, required: ['id'] },
    call: (a, api) => api('GET', '/reports/' + enc(a.id)),
  },
  {
    name: 'create_report', description: 'ساخت پیش‌نویس گزارش ماهانه (نیاز به دسترسی نوشتن). بدون project_id گزارش کلی ساخته می‌شود.',
    inputSchema: { type: 'object', properties: { project_id: { type: 'string' }, period: { type: 'string', description: 'دوره شمسی مانند 1405-08' }, template_id: { type: 'integer' } }, required: ['period'] },
    call: (a, api) => api('POST', '/reports', a),
  },
  {
    name: 'write_report_sections', description: 'نوشتن بخش‌های متنی گزارش پیش‌نویس بر اساس داده‌های همان گزارش. sections: {کلید بخش: متن}. فقط از داده‌های گزارش استفاده کنید.',
    inputSchema: { type: 'object', properties: { id: { type: 'integer' }, sections: { type: 'object', additionalProperties: { type: 'string' } } }, required: ['id', 'sections'] },
    call: (a, api) => api('POST', '/reports/' + enc(a.id) + '/sections', { sections: a.sections }),
  },
  // ----- write tools (token needs "write" scope; same role rules as the web panel) -----
  {
    name: 'upsert_projects', description: 'ورود یا ویرایش گروهی نیروگاه‌ها. هر مورد با id یا code یا (پروانه/سرمایه‌گذار) تطبیق داده می‌شود؛ اگر نبود ساخته می‌شود. فیلدها: code, row_no, name, investor (برای ساخت الزامی), permit_no, contract_type, county, location_desc, substation, voltage_kv, capacity_mw, operating_mw, lat, lng, employer_rep_name, employer_rep_mobile, applicant_rep_name, applicant_rep_mobile, epc_contractor, start_date, cod_planned (میلادی یا شمسی), forecast_override_date (پیش‌بینی مدیریتی، میلادی یا شمسی؛ null برای حذف), status, notes',
    inputSchema: { type: 'object', properties: { projects: { type: 'array', items: { type: 'object' } } }, required: ['projects'] },
    call: (a, api) => api('POST', '/projects', { projects: a.projects }),
  },
  {
    name: 'set_project_wbs_dates', description: 'تنظیم تاریخ‌های برنامه/واقعی بندهای WBS یک نیروگاه. items: [{wbs, planned_start, planned_finish, actual_start, actual_finish}] (میلادی YYYY-MM-DD یا شمسی 1405/01/15)',
    inputSchema: { type: 'object', properties: { id: { type: 'string' }, items: { type: 'array', items: { type: 'object' } } }, required: ['id', 'items'] },
    call: (a, api) => api('POST', '/projects/' + enc(a.id) + '/wbs', { items: a.items }),
  },
  {
    name: 'upsert_user', description: 'ساخت یا ویرایش کاربر (فقط مدیر). role: admin|controller|inspector|employer|applicant. بدون password رمز موقت برگردانده می‌شود. project_ids عضویت در نیروگاه‌ها را جایگزین می‌کند.',
    inputSchema: { type: 'object', properties: { username: { type: 'string' }, full_name: { type: 'string' }, role: { type: 'string' }, mobile: { type: 'string' }, organization: { type: 'string' }, password: { type: 'string' }, is_active: { type: 'boolean' }, project_ids: { type: 'array', items: { type: 'integer' } } }, required: ['username'] },
    call: (a, api) => api('POST', '/users', a),
  },
  { name: 'list_pending', description: 'فهرست همه موارد منتظر تصمیم با شناسه: مدارک، برنامه‌های زمانی، گزارش‌های پیشرفت، بازدیدها و فایل‌های قرنطینه', inputSchema: { type: 'object', properties: {} }, call: (a, api) => api('GET', '/pending') },
  {
    name: 'get_progress_report', description: 'جزئیات گزارش پیشرفت متقاضی: درصد ادعایی هر بند، تاریخ‌ها، اسناد مثبته (نام، هش، لینک)',
    inputSchema: { type: 'object', properties: { id: { type: 'integer' } }, required: ['id'] },
    call: (a, api) => api('GET', '/progress-reports/' + enc(a.id)),
  },
  {
    name: 'review_progress_report', description: 'بررسی گزارش پیشرفت: decision=accept (approved: {کد WBS: درصد تأییدی}؛ اگر خالی باشد درصد ادعایی تأیید می‌شود) یا return (note الزامی). فقط پس از مشاهده اسناد تصمیم بگیرید.',
    inputSchema: { type: 'object', properties: { id: { type: 'integer' }, decision: { type: 'string', enum: ['accept', 'return'] }, approved: { type: 'object', additionalProperties: { type: 'number' } }, notes: { type: 'object', additionalProperties: { type: 'string' } }, note: { type: 'string' } }, required: ['id', 'decision'] },
    call: (a, api) => api('POST', '/progress-reports/' + enc(a.id) + '/review', a),
  },
  {
    name: 'review_document', description: 'بررسی مدرک ارسال‌شده: code A (تأیید) | B (تأیید با اصلاحات) | C (اصلاح و ارسال مجدد) | D (رد). برای C و D یادداشت الزامی است. approved_progress برای مدارک غیر MDL.',
    inputSchema: { type: 'object', properties: { id: { type: 'integer' }, code: { type: 'string', enum: ['A', 'B', 'C', 'D'] }, note: { type: 'string' }, approved_progress: { type: 'number' } }, required: ['id', 'code'] },
    call: (a, api) => api('POST', '/documents/' + enc(a.id) + '/review', a),
  },
  {
    name: 'review_schedule', description: 'تأیید یا رد برنامه زمان‌بندی ارسال‌شده (decision=approve|reject؛ برای رد note الزامی)',
    inputSchema: { type: 'object', properties: { id: { type: 'integer' }, decision: { type: 'string', enum: ['approve', 'reject'] }, note: { type: 'string' } }, required: ['id', 'decision'] },
    call: (a, api) => api('POST', '/schedules/' + enc(a.id) + '/review', a),
  },
  {
    name: 'review_visit', description: 'تأیید یا رد گزارش بازدید میدانی (decision=approve|reject)',
    inputSchema: { type: 'object', properties: { id: { type: 'integer' }, decision: { type: 'string', enum: ['approve', 'reject'] }, note: { type: 'string' } }, required: ['id', 'decision'] },
    call: (a, api) => api('POST', '/visits/' + enc(a.id) + '/review', a),
  },
  { name: 'list_users', description: 'فهرست کاربران با نقش، موبایل، وضعیت و نیروگاه‌های عضو', inputSchema: { type: 'object', properties: {} }, call: (a, api) => api('GET', '/users') },
  {
    name: 'delete_user', description: 'حذف کاربر (فقط مدیر؛ با شناسه یا نام کاربری). سوابق فعالیت او باقی می‌ماند.',
    inputSchema: { type: 'object', properties: { id: { type: 'string' } }, required: ['id'] },
    call: (a, api) => api('POST', '/users/' + enc(a.id) + '/delete', {}),
  },
  {
    name: 'delete_project', description: 'حذف کامل یک نیروگاه و همه سوابق وابسته (فقط مدیر؛ شناسه یا کد)',
    inputSchema: { type: 'object', properties: { id: { type: 'string' } }, required: ['id'] },
    call: (a, api) => api('POST', '/projects/' + enc(a.id) + '/delete', {}),
  },
  { name: 'get_settings', description: 'همه تنظیمات سایت (مقادیر محرمانه پوشیده)', inputSchema: { type: 'object', properties: {} }, call: (a, api) => api('GET', '/settings') },
  {
    name: 'update_settings', description: 'تغییر تنظیمات سایت: settings = {کلید: مقدار}. مثال کلیدها: site_name, org_name, employer_name, sms_driver, otp_required, worker_url, worker_secret, ai_provider, ai_key, visit_daily_capacity, holidays, update_repo, update_via_worker',
    inputSchema: { type: 'object', properties: { settings: { type: 'object' } }, required: ['settings'] },
    call: (a, api) => api('POST', '/settings', { settings: a.settings }),
  },
  { name: 'check_update', description: 'بررسی نسخه جدید سامانه در گیت‌هاب (فقط مدیر)', inputSchema: { type: 'object', properties: {} }, call: (a, api) => api('GET', '/updates') },
  {
    name: 'apply_update', description: 'نصب نسخه جدید سامانه با پشتیبان‌گیری کامل پیش از نصب (فقط مدیر و فقط به درخواست صریح کاربر)',
    inputSchema: { type: 'object', properties: { version: { type: 'string' } }, required: ['version'] },
    call: (a, api) => api('POST', '/updates/apply', { version: a.version }),
  },
  {
    name: 'reset_data', description: 'حذف همه داده‌های عملیاتی سایت (نیروگاه‌ها، کاربران به‌جز صاحب توکن، مدارک، بازدیدها، برنامه‌ها، گزارش‌ها). پیش از حذف پشتیبان کامل گرفته می‌شود؛ تنظیمات، WBS، قالب‌ها و گزارش فعالیت‌ها می‌مانند. فقط مدیر و فقط وقتی کاربر صریحاً خواسته است. confirm باید DELETE-ALL باشد.',
    inputSchema: { type: 'object', properties: { confirm: { type: 'string', enum: ['DELETE-ALL'] } }, required: ['confirm'] },
    call: (a, api) => api('POST', '/admin/reset', { confirm: a.confirm }),
  },
  {
    name: 'decide_quarantine_media', description: 'تأیید یا رد فایل قرنطینه‌شده بازدید (فقط مدیر)',
    inputSchema: { type: 'object', properties: { id: { type: 'integer' }, decision: { type: 'string', enum: ['approve', 'reject'] }, note: { type: 'string' } }, required: ['id', 'decision'] },
    call: (a, api) => api('POST', '/media/' + enc(a.id) + '/decide', a),
  },
];

async function retrieveBinary(raw, path, uri) {
      const r = await raw('GET', path);
      const mimeType = (r.headers.get('Content-Type') || 'application/octet-stream').split(';')[0];
      const cap = 5 * 1024 * 1024;
      const tooLarge = () => ({ __content: [{ type: 'text', text: 'File exceeds 5 MiB. Retrieve with your authorized Bearer from the private api_url in get_visit; no public link is generated.' }] });
      if (Number(r.headers.get('Content-Length')) > cap) { await r.body?.cancel(); return tooLarge(); }
      const chunks = []; let size = 0;
      const reader = r.body?.getReader();
      if (!reader) throw new Error('Empty media response');
      try {
        for (;;) {
          const { value, done } = await reader.read();
          if (done) break;
          size += value.byteLength;
          if (size > cap) { await reader.cancel(); return tooLarge(); }
          chunks.push(value);
        }
      } finally { reader.releaseLock(); }
      const buf = new Uint8Array(size);
      let offset = 0;
      for (const chunk of chunks) { buf.set(chunk, offset); offset += chunk.byteLength; }
      const data = b64(buf.buffer);
      const content = /^image\/(jpeg|png|gif|webp)$/.test(mimeType) ? { type: 'image', data, mimeType }
        : mimeType.startsWith('audio/') ? { type: 'audio', data, mimeType }
        : { type: 'resource', resource: { uri, mimeType, blob: data } };
      return { __content: [content, { type: 'text', text: 'File received (' + size + ' bytes)' }] };
}

const MAX_VISIT_UPLOAD = 25 * 1024 * 1024;
function validateUploadBase64(value) {
  if (typeof value !== 'string') throw new Error('data_base64 باید متن Base64 باشد.');
  const raw = value.startsWith('data:') ? value.replace(/^data:[^,]*;base64,/i, '') : value;
  const data = raw.replace(/\s/g, '');
  if (!data || !/^[A-Za-z0-9+/]+={0,2}$/.test(data) || data.length % 4 !== 0)
    throw new Error('data_base64 نامعتبر است؛ محتوای واقعی پیوست را ارسال کنید، نه مسیر یا شناسه فایل.');
  const size = data.length / 4 * 3 - (data.endsWith('==') ? 2 : data.endsWith('=') ? 1 : 0);
  if (size > MAX_VISIT_UPLOAD) throw new Error('حجم فایل بیش از ۲۵ MiB است.');
  return data;
}
async function fetchVisitUpload(value) {
  let url;
  try { url = new URL(value); } catch { /* actionable error below */ }
  // Do not fetch local paths, IP literals, credentials or internal single-label names.
  if (!url || url.protocol !== 'https:' || url.username || url.password ||
      !url.hostname.includes('.') || /^\d+(?:\.\d+){3}$/.test(url.hostname) ||
      /(?:^|\.)(?:localhost|local|internal|onion)\.?$/i.test(url.hostname)) {
    throw new Error('url باید لینک مستقیم HTTPS عمومی باشد؛ برای پیوست محلی از data_base64 استفاده کنید.');
  }
  let r;
  try { r = await fetch(url.href, { redirect: 'manual' }); }
  catch { throw new Error('دریافت لینک HTTPS ناموفق بود؛ لینک مستقیم معتبر یا data_base64 ارسال کنید.'); }
  if (!r.ok) {
    await r.body?.cancel();
    throw new Error('دریافت فایل ناموفق بود: HTTP ' + r.status + '؛ لینک مستقیم بدون redirect یا data_base64 ارسال کنید.');
  }
  if (Number(r.headers.get('Content-Length')) > MAX_VISIT_UPLOAD) {
    await r.body?.cancel();
    throw new Error('حجم فایل بیش از ۲۵ MiB است.');
  }
  const ct = (r.headers.get('Content-Type') || '').split(';')[0].trim().toLowerCase();
  const ext = { 'image/jpeg': 'jpg', 'image/png': 'png', 'image/webp': 'webp', 'video/mp4': 'mp4', 'video/quicktime': 'mov', 'video/webm': 'webm',
    'audio/ogg': 'ogg', 'audio/mpeg': 'mp3', 'audio/mp3': 'mp3', 'audio/wav': 'wav', 'audio/x-wav': 'wav', 'audio/aac': 'aac', 'audio/mp4': 'm4a', 'audio/webm': 'weba' }[ct];
  if (!ext && ct && ct !== 'application/octet-stream') {
    await r.body?.cancel();
    throw new Error('نوع محتوای لینک عکس/فیلم/صدا نیست؛ فایل را با data_base64 ارسال کنید.');
  }
  const reader = r.body?.getReader();
  if (!reader) throw new Error('فایل دریافتی خالی است.');
  const chunks = []; let size = 0;
  try {
    for (;;) {
      const {done, value: chunk} = await reader.read();
      if (done) break;
      size += chunk.byteLength;
      if (size > MAX_VISIT_UPLOAD) throw new Error('حجم فایل بیش از ۲۵ MiB است.');
      chunks.push(chunk);
    }
  } catch (e) { await reader.cancel().catch(() => {}); throw new Error('دریافت فایل ناموفق: ' + (size > MAX_VISIT_UPLOAD ? 'حجم فایل بیش از ۲۵ MiB است.' : 'جریان فایل قطع شد؛ از data_base64 استفاده کنید.')); }
  finally { reader.releaseLock(); }
  if (!size) throw new Error('فایل دریافتی خالی است.');
  const bytes = new Uint8Array(size); let offset = 0;
  for (const chunk of chunks) { bytes.set(chunk, offset); offset += chunk.byteLength; }
  let filename = url.pathname.split('/').pop() || '';
  try { filename = decodeURIComponent(filename); } catch { filename = ''; }
  if (!filename) filename = 'file.' + (ext || 'bin');
  else if (!/\.\w{2,5}$/.test(filename) && ext) filename += '.' + ext;
  return { bytes, filename };
}
function b64(buf) {
  const bytes = new Uint8Array(buf);
  let s = '';
  for (let i = 0; i < bytes.length; i += 0x8000) s += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
  return btoa(s);
}
function enc(v) { return encodeURIComponent(String(v)); }
function qs(a, keys) {
  const p = new URLSearchParams();
  for (const k of keys) if (a && a[k] !== undefined && a[k] !== null && a[k] !== '') p.set(k, String(a[k]));
  const s = p.toString();
  return s ? '?' + s : '';
}
function json(data, status = 200, extra = {}) {
  return new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json; charset=utf-8', 'Access-Control-Allow-Origin': '*', ...extra } });
}
const CORS = {
  'Access-Control-Allow-Origin': '*',
  'Access-Control-Allow-Methods': 'GET, POST, DELETE, OPTIONS',
  'Access-Control-Allow-Headers': 'Authorization, Content-Type, Mcp-Session-Id, MCP-Protocol-Version',
  'Access-Control-Expose-Headers': 'Mcp-Session-Id',
};

function safeEqual(a, b) {
  if (typeof a !== 'string' || typeof b !== 'string' || a.length !== b.length) return false;
  let r = 0;
  for (let i = 0; i < a.length; i++) r |= a.charCodeAt(i) ^ b.charCodeAt(i);
  return r === 0;
}

async function handleMcp(request, env, pathToken = '') {
  if (request.method === 'GET') return new Response('SSE stream not offered; use POST.', { status: 405, headers: { Allow: 'POST', ...CORS } });
  if (request.method === 'DELETE') return new Response(null, { status: 204, headers: CORS });
  if (request.method !== 'POST') return new Response(null, { status: 405, headers: CORS });

  // Claude.ai custom connectors cannot send headers: the token may also be given in the path, /mcp/<token>
  const auth = request.headers.get('Authorization') || (pathToken ? 'Bearer ' + pathToken : '');
  if (!/^Bearer\s+\S+/i.test(auth)) {
    return json({ jsonrpc: '2.0', id: null, error: { code: -32001, message: 'Authorization: Bearer <API token> لازم است (از صفحه حساب کاربری سایت بسازید).' } }, 401, { 'WWW-Authenticate': 'Bearer', ...CORS });
  }
  const origin = String(env.ORIGIN || '').replace(/\/+$/, '');
  const api = async (method, path, body) => {
    const r = await fetch(origin + '/api/v1' + path, {
      method, headers: { Authorization: auth, 'Content-Type': 'application/json', Accept: 'application/json' }, body: body ? JSON.stringify(body) : undefined,
    });
    const text = await r.text();
    let data;
    try { data = JSON.parse(text); } catch { data = { raw: text.slice(0, 500) }; }
    if (!r.ok) throw Object.assign(new Error((data && (data.message || data.error)) || ('HTTP ' + r.status)), { status: r.status, data });
    return data;
  };
  const raw = async (method, path) => {
    // Cloudflare Workers accepts manual without requiring fetch_redirect_error.
    // Never follow a redirect with the private Bearer credential or expose its Location.
    const r = await fetch(origin + '/api/v1' + path, { method, headers: { Authorization: auth }, redirect: 'manual' });
    if (r.status >= 300 && r.status < 400) {
      await r.body?.cancel();
      throw new Error('Upstream redirect refused (HTTP ' + r.status + ')');
    }
    if (!r.ok) {
      let m = 'HTTP ' + r.status;
      try { const d = await r.json(); m = d.message || d.error || m; } catch { /* not json */ }
      throw new Error(m);
    }
    return r;
  };

  let msg;
  try { msg = await request.json(); } catch { return json({ jsonrpc: '2.0', id: null, error: { code: -32700, message: 'Parse error' } }, 400, CORS); }
  const batch = Array.isArray(msg);
  const out = [];
  for (const m of batch ? msg : [msg]) {
    const r = await rpc(m, api, raw);
    if (r) out.push(r);
  }
  if (!out.length) return new Response(null, { status: 202, headers: CORS });
  const headers = { ...CORS };
  if (!batch && msg.method === 'initialize') headers['Mcp-Session-Id'] = crypto.randomUUID();
  return json(batch ? out : out[0], 200, headers);
}

async function rpc(m, api, raw) {
  if (!m || m.jsonrpc !== '2.0') return { jsonrpc: '2.0', id: m?.id ?? null, error: { code: -32600, message: 'Invalid Request' } };
  const id = m.id;
  if (id === undefined || id === null) return null; // notification
  const ok = (result) => ({ jsonrpc: '2.0', id, result });
  switch (m.method) {
    case 'initialize': {
      const asked = m.params?.protocolVersion;
      return ok({
        protocolVersion: PROTOCOL_VERSIONS.includes(asked) ? asked : PROTOCOL_VERSIONS[0],
        capabilities: { tools: { listChanged: false } },
        serverInfo: SERVER_INFO,
        instructions: 'تاپیک — سامانه پایش و کنترل پیشرفت پروژه. داده‌ها فقط از سوابق تأییدشده است. برای گزارش: get_report سپس write_report_sections. پاسخ‌ها را فارسی بنویسید.',
      });
    }
    case 'ping': return ok({});
    case 'tools/list': return ok({ tools: TOOLS.map(({ name, description, inputSchema }) => ({ name, description, inputSchema })) });
    case 'tools/call': {
      const t = TOOLS.find((x) => x.name === m.params?.name);
      if (!t) return { jsonrpc: '2.0', id, error: { code: -32602, message: 'Unknown tool: ' + m.params?.name } };
      try {
        const data = await t.call(m.params?.arguments || {}, api, raw);
        if (data && data.__content) return ok({ content: data.__content });
        return ok({ content: [{ type: 'text', text: JSON.stringify(data) }], structuredContent: data });
      } catch (e) {
        return ok({ content: [{ type: 'text', text: 'خطا: ' + e.message }], isError: true });
      }
    }
    case 'resources/list': return ok({ resources: [] });
    case 'prompts/list': return ok({ prompts: [] });
    default: return { jsonrpc: '2.0', id, error: { code: -32601, message: 'Method not found' } };
  }
}

async function handleForward(request, env, url) {
  // /fwd/{secret}/{host}/{path...}
  const parts = url.pathname.split('/');
  const secret = decodeURIComponent(parts[2] || '');
  const host = parts[3] || '';
  if (!env.RELAY_SECRET || !safeEqual(secret, env.RELAY_SECRET)) return new Response('forbidden', { status: 403 });
  if (!ALLOWED_HOSTS.has(host)) return new Response('host not allowed', { status: 403 });
  const target = 'https://' + host + '/' + parts.slice(4).join('/') + url.search;
  const headers = new Headers(request.headers);
  for (const h of ['host', 'cf-connecting-ip', 'cf-ipcountry', 'cf-ray', 'cf-visitor', 'x-forwarded-for', 'x-forwarded-proto', 'x-real-ip']) headers.delete(h);
  const init = { method: request.method, headers, redirect: 'follow' };
  if (!['GET', 'HEAD'].includes(request.method)) init.body = request.body;
  const r = await fetch(target, init);
  return new Response(r.body, { status: r.status, headers: r.headers });
}

async function handleTelegramHook(request, env, url) {
  const target = url.searchParams.get('target') || '';
  const origin = String(env.ORIGIN || '').replace(/\/+$/, '');
  if (!origin || !target.startsWith(origin + '/bot/telegram/')) return new Response('bad target', { status: 403 });
  if (request.method !== 'POST') return new Response('ok');
  const r = await fetch(target, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: await request.text() });
  return new Response(await r.text(), { status: r.status, headers: { 'Content-Type': 'application/json' } });
}

export default {
  async fetch(request, rawEnv) {
    const env = withConfig(rawEnv || {});
    const url = new URL(request.url);
    if (request.method === 'OPTIONS') return new Response(null, { status: 204, headers: CORS });
    if (url.pathname === '/mcp' || url.pathname === '/mcp/') return handleMcp(request, env);
    const mt = url.pathname.match(/^\/mcp\/([A-Za-z0-9_\-]{20,200})\/?$/);
    if (mt) return handleMcp(request, env, mt[1]);
    if (url.pathname.startsWith('/fwd/')) return handleForward(request, env, url);
    if (url.pathname === '/tg-hook') return handleTelegramHook(request, env, url);
    if (url.pathname === '/health' || url.pathname === '/') return json({ ok: true, server: SERVER_INFO, origin: env.ORIGIN || null, mcp: url.origin + '/mcp' });
    return new Response('not found', { status: 404 });
  },
  async scheduled(event, rawEnv, ctx) {
    const env = withConfig(rawEnv || {});
    if (!env.CRON_TOKEN || !env.ORIGIN) return;
    ctx.waitUntil(fetch(String(env.ORIGIN).replace(/\/+$/, '') + '/cron.php?token=' + encodeURIComponent(env.CRON_TOKEN)).then((r) => r.text()).catch(() => null));
  },
};
