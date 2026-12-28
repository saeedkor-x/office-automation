# گزارش پیاده‌سازی Tickets v1

**نتیجهٔ تحویل محلی:** ۲۳۰ تست در مجموعهٔ کامل SQLite و ۱۸ تست کاربردی و هم‌زمانی در MariaDB اختصاصی موفق بودند. تست مستقل شِما نیز روی MariaDB گذشت. شواهد مربوط به درخت کاری محلی است. تغییر روش تحویل و شکل درخواست ارسال باید در کلاینت مصرف‌کننده هماهنگ شود.

## مبنا و تغییرات

مبنای کار شاخهٔ `main` در `938c518c753c3de69787b299c94b04a3bfc42ab8`، PHP سازگار `8.4.28` و Laravel `13.45.0` بود. هر یازده migration در مبنا وجود داشتند. پیش از پیاده‌سازی، حذف `backend/docs/services-final-problems` و فایل ثبت‌نشدهٔ `backend/docs/TICKETS_MIGRATION_REVIEW2.fa.md` وجود داشتند. تغییر مستقل `UpdateServiceStatusRequest.php` در زمان ادامهٔ کار مشاهده شد.

در مرحلهٔ نخست مدل‌ها، policy، actionهای چرخه، پیام، اصلاح و نتیجه، صف مدیر، پرداخت، حذف بدهی‌محور و مسیرهای API پیاده شدند. در ادامه، فایل‌های همان پیاده‌سازی مبنا قرار گرفتند. پوشش دوپردازه‌ای، ایندکس جست‌وجوی retry، بازپخش پس از آرشیو، بررسی هم‌زمان دو والد فایل اصلاح، پاسخی با فیلدهای صریح، جبران rollback بیرونی، حریم خصوصی خطاها، مرز دوشنبه و تحویل دستی تکمیل شدند.

| نقطهٔ اتصال در `backend/` | تغییر و دلیل |
|---|---|
| `Http/Requests/ServiceSubmission/StoreServiceSubmissionRequest` و `Http/Controllers/Api/ServiceSubmissionController` در `app/` | انتخاب روش تحویل و هدر اختیاری، پذیرش مجدد ارسال کلیددار مجاز بعد از آرشیو و تحویل ورودی به همان تراکنش قبلی. |
| `app/Services/ServiceSubmissionService.php` و `app/Support/ServiceSubmissionValidator.php` | حفظ بازبینی نسخه و فیلدهای قفل‌شده، اشتراک اعتبارسنجی و نرمال‌سازی مقدار با اصلاح، شمارش سهمیهٔ مشترک و ساخت اتمی پرونده. |
| `app/Http/Resources/ServiceFormResource.php`، `ServiceSubmissionResource.php` | روش‌های فعال در فرم و خلاصهٔ پرونده در پاسخ ثبت، همراه فیلدهای قبلی. |
| `app/Models/{User,Service,ServiceSubmission,Ticket}.php`، مدل‌های فرزند، `database/factories/TicketFactory.php` | پیمایش از طریق submission، حفظ نسخهٔ فرم و خدمت تاریخی، fixture واقعی و زمان‌های UTC برای جداول Tickets. |
| `routes/api.php`، `routes/tickets.php`، `bootstrap/app.php` و middlewareهای Tickets | حذف API ساخت مستقل و manage قبلی، کنترل نقش قبل از binding، خطاهای محدود به Tickets. پیاده‌سازی ورود، OTP، نقش‌ها و نشست قبلی حفظ شد. |
| `app/Services/UserAccountDeleter.php`، `app/Http/Controllers/Api/ProfileController.php` | هر دو ورودی حذف از یک guard استفاده می‌کنند. پروفایل پس از موفقیت حذف از نشست خارج می‌شود. کنترل policy قبلیِ مدیر باقی است. |
| `app/Jobs/{DeletePrivateFiles,SendAdminTicketSmsJob}.php` | حذف فیزیکی پس از commit، تلاش مجدد در صف موجود و مصرف بی‌اثر payload پیامک قدیمی بدون بازیابی مدل. |
| `tests/Feature/{ApiTestCase,Admin,Profile,Services,Tickets}`، `tests/Unit/Tickets` و `tests/MariaDb` | fixtureهای فایل خصوصی، انتخاب صریح روش تحویل، اثبات تعارض پروندهٔ باز و سپس ارسال مجدد، بررسی قیود و رقابت با دو اتصال واقعی. guardهای bootstrap و migrate موجود حفظ شدند. |

تعاریف اصلی حوزه در `app/Actions/Tickets`، `app/Services/Tickets`، `app/Queries/Tickets`، `app/Enums/Tickets` و `app/Policies/TicketPolicy.php` قرار دارند. فهرست فایل‌های تحویل در سند پیشرفت ثبت شده است.

## پوشش قرارداد

وضعیت هر ردیف برای دامنهٔ بک‌اند محلی است. آزمون‌های HTTP اصلی در `TicketWorkflowTest` و `TicketBoundariesTest` و آزمون دوپردازه‌ای در `TicketConcurrencyTest` قرار دارند.

| حوزهٔ درخواست | وضعیت | پیاده‌سازی و شاهد |
|---|---|---|
| ۱. مدل و cast | COMPLETE | مدل‌ها و `UsesUtcTimestamps`؛ پیمایش مالک، فایل و زمان واقعی دور در مرز هفته |
| ۲. enum و خطا | COMPLETE | enumهای Tickets، `TicketConflict` و قرارداد 409 در تست‌های HTTP |
| ۳. ماشین وضعیت | COMPLETE | `TicketStateMachineTest` تمام ترکیب‌های نقش، وضعیت و فرمان تعریف‌شده و فرمان ناشناخته را بررسی می‌کند |
| ۴. action و سرویس مشترک | COMPLETE | عملیات اتمی در actionها؛ قفل و جبران در `TicketMutation` و سرویس ارسال |
| ۵. مجوز | COMPLETE | role قبل از binding، policy مالک و کنترل والد؛ مهمان، غیرفعال، شناسهٔ خارجی و نقش اشتباه آزموده شدند |
| ۶. اعتبارسنجی | COMPLETE | درخواست فرم، محتوا و فیلدهای تاریخی؛ ورودی خالی، تصویر نامعتبر و فیلد نسخهٔ بعد رد شدند |
| ۷. منابع API | COMPLETE | منابع مشتری، مدیر، فایل و اصلاح؛ تاریخچهٔ خصوصی و نسخهٔ منسوخ در پاسخ مشتری بررسی شدند |
| ۸. ایجاد تراکنشی | COMPLETE | شکست تزریقی نوشتن رویداد، متادیتای فایل و شکست آداپتور، بدون پرونده یا فایل یتیم |
| ۹. اتصال Services | COMPLETE | ثبت اصل و فایل با همان مسیر؛ مجموعهٔ کامل Services، نسخه‌بندی و دسترسی فایل اجرا شد |
| ۱۰. روش تحویل | COMPLETE | گزینهٔ خالی، غیرفعال، تعویض اتمی و انتظار واقعی هنگام ویرایش هم‌زمان |
| ۱۱. کد پیگیری | COMPLETE | برخورد تزریقی یکتا، تلاش محدود و تطابق retry با ایندکس کد |
| ۱۲. چرخه | COMPLETE | بررسی، تماس، رد، لغو، بازگشایی، تعارض پروندهٔ باز، حفظ اولین شروع و سن صف |
| ۱۳. پیام و خواندن | COMPLETE | آغاز مدیر، یک پاسخ، منع پاسخ به پاسخ، خواندن دریافت‌ها و رد مجموعهٔ دارای شناسهٔ خارجی |
| ۱۴. رویداد | COMPLETE | note/call/visit، دلیل عمومی و خصوصی، ثبت اتمی و فیلتر جزئیات تاریخچه |
| ۱۵. فایل خصوصی | COMPLETE | فایل پیام، مقدار و نتیجه؛ کنترل هر دو والد اصلاح، شکست ذخیره و عدم دسترسی با لینک نسخهٔ قبلی |
| ۱۶. درخواست و آیتم اصلاح | COMPLETE | کنترل نسخهٔ اصلی، مهلت، درخواست خارجی و انتخاب زیرمجموعه |
| ۱۷. دور و مجوز | COMPLETE | رد و پذیرش مستقل، بازبینی کهنه، مجوز لغوشده یا استفاده‌شده، حفظ مجوز پس از خطا |
| ۱۸. سهمیه | COMPLETE | سهمیهٔ کل خدمات، grant در زمان اتمام و تقدم سهمیهٔ عادی پس از دوشنبهٔ تهران |
| ۱۹. تکرار | COMPLETE | replay هم‌ارز، تغییر نام یا محتوای فایل، replay پس از مهلت و پس از آرشیو، بدون رویداد دوباره |
| ۲۰. نتیجه و تحویل | COMPLETE | نسخهٔ جایگزین، تأیید کهنه، آمادگی حضوری، پایان دستی و تأیید مشتری |
| ۲۱. پرداخت | COMPLETE | set بولی تکرارپذیر، یک رویداد برای تغییر واقعی و حفظ بدهی بعد از تحویل |
| ۲۲. جست‌وجو و گزارش مدیر | COMPLETE | `TicketQueue` و `UnpaidTickets`؛ جست‌وجوی موبایل فارسی همراه وضعیت، overdue و تجمیع چند پرونده |
| ۲۳. دید مشتری | COMPLETE | فهرست محدود به مالک و جزئیات خدمت آرشیوشده، اصل داده و آخرین اصلاحات |
| ۲۴. حذف حساب | COMPLETE | دو ورودی حذف، حفظ نشست در تعارض، ارجاع خارجی، دادهٔ کاربر دیگر، rollback، retry و commit بیرونی واقعی |
| ۲۵. بازنشستگی قدیم | COMPLETE | مسیر و مدل پیوست قدیمی حذف شدند. جست‌وجوی وابستگی زنده و تست غیرفعال بودن endpointهای قبلی انجام شد |
| ۲۶. تراکنش و هم‌زمانی | COMPLETE | قفل مالک و پرونده، تشخیص LOCK WAIT در InnoDB و بررسی نتیجهٔ سری‌پذیر |
| ۲۷. Unit و Feature | COMPLETE | مجموعهٔ متمرکز SQLite شامل شِما، ماشین وضعیت، گردش و مرزهای دسترسی |
| ۲۸. MariaDB | COMPLETE | ۹ رقابت، ویرایش هم‌زمان گزینه، commit فیزیکی، replay و تست مستقل شِما |
| ۲۹. رگرسیون | COMPLETE | همهٔ Unit و Feature روی SQLite و مجموعهٔ opt-in روی MariaDB گذشت |
| ۳۰. مستندات | COMPLETE | قرارداد HTTP، مثال، راهنمای فرانت‌اند، گزارش شواهد، روش بازاجرای ایزوله و فایل پیشرفت |

## نتایج واقعی

فرمان‌ها از `backend/` با `$HOME\php84\php.exe` اجرا شدند. تست‌ها از فایل و دادهٔ ساختگی استفاده کردند.

| اجرا | نتیجه |
|---|---|
| خط پایه، `vendor/bin/phpunit --do-not-cache-result --no-progress`، SQLite حافظه‌ای | ۲۱۷ تست، ۱۲۷۷ assertion، ۴ error، ۲ failure، ۱ risky روی یکی از همان تست‌ها |
| نهایی، همان فرمان و SQLite `3.54.1` | **۲۳۰ تست، ۱۸۶۵ assertion موفق** |
| `vendor/bin/phpunit --do-not-cache-result tests/Unit/Tickets tests/Feature/Tickets`، SQLite | **۱۴ تست، ۶۷۰ assertion موفق**، زیرمجموعهٔ اجرای کامل |
| `tests/MariaDb/migrate.php` و `vendor/bin/phpunit -c phpunit.mariadb.xml --do-not-cache-result`، MariaDB اختصاصی `10.4.32` | **۱۸ تست، ۳۰۳ assertion موفق** شامل شش تست قبلی Services |
| `vendor/bin/phpunit --do-not-cache-result tests/Feature/Tickets/TicketSchemaTest.php`، schema دوم و خالی MariaDB | **۱ تست، ۱۵۰ assertion موفق**؛ نصب، FK، CHECK، rollback و نصب مجدد |
| `php -l` و `vendor/bin/pint --test` روی ۹۱ فایل PHP تحویل | موفق |
| `artisan route:list --path=api --json` | ۸۵ مسیر API، شامل ۳۴ مسیر تیکت و تنظیم روش تحویل؛ مسیر ثبت فرم موجود جداگانه باقی است |

در اجراهای نهایی error، failure، risky و skipped گزارش نشد. اجرای نهایی `git diff --check` برای فایل‌های این تحویل پاک بود. اجرای سراسری فقط فاصلهٔ انتهایی و خط خالی آخر فایل مستقل `app/Http/Requests/Service/UpdateServiceStatusRequest.php` را گزارش کرد.

هر آزمون رقابت دو پردازهٔ مستقل PHP را پشت قفل مالک نگه می‌دارد و انتظار هر دو را با `SHOW ENGINE INNODB STATUS` می‌بیند. سپس وضعیت نهایی، شمارش و پاسخ‌ها را بررسی می‌کند. زوج‌ها شامل ایجاد/ایجاد، آخرین سهمیه روی دو خدمت، بازگشایی/ایجاد، شروع/لغو، دو پاسخ، دو مصرف مجوز، انتشار/تأیید، بستن دستی/تأیید و حذف/پرداخت بودند. آزمون جداگانهٔ ویرایش گزینه پشت قفل خدمت منتظر می‌ماند. تست rollback و commit بیرونی وجود فایل را قبل و بعد از commit واقعی می‌سنجد.

## بازاجرای ایزوله روی Windows

دستورها برای پنجرهٔ PowerShell آزمایشی از `backend/` هستند. برای SQLite مقدارهای فرایندی `APP_ENV=testing`، `DB_CONNECTION=sqlite`، `DB_DATABASE=:memory:`، `DB_URL` خالی، `CACHE_STORE=array`، `MAIL_MAILER=array`، `QUEUE_CONNECTION=sync` و `SESSION_DRIVER=database` را تنظیم کنید. `APP_CONFIG_CACHE` باید به نام فایلی ناموجود در پوشهٔ موقت همین اجرا اشاره کند. `LARAVEL_STORAGE_PATH` را به پوشهٔ موقت جداگانه با زیرپوشه‌های `framework/views`، `framework/sessions` و `framework/cache/data` تنظیم کنید. یک APP_KEY اختصاصی تست را فقط در همان فرایند بسازید. سپس فرمان‌های PHPUnit جدول بالا را اجرا کنید.

برای MariaDB به‌جای سرویس نصب‌شدهٔ پروژه، یک پوشهٔ داده و پردازهٔ تازه ایجاد کنید.

```powershell
$php = "$HOME/php84/php.exe"
$bin = "C:/xampp/mysql/bin"
$run = Join-Path $env:TEMP ("tickets-test-" + [guid]::NewGuid())
$data = Join-Path $run "maria"
New-Item -ItemType Directory -Path $run | Out-Null
$listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback,0)
$listener.Start()
$port = $listener.LocalEndpoint.Port
$listener.Stop()
& "$bin/mysql_install_db.exe" "--datadir=$data" "--port=$port" --silent
if ($LASTEXITCODE) { throw "Initialization failed" }
$server = Start-Process "$bin/mysqld.exe" -ArgumentList @(
  "--no-defaults", "--basedir=C:/xampp/mysql", "--datadir=`"$data`"",
  "--bind-address=127.0.0.1", "--port=$port", "--console"
) -WindowStyle Hidden -PassThru -RedirectStandardError "$run/server.err" -RedirectStandardOutput "$run/server.out"
```

نام کاربر و دسترسی مدیریتی نمونهٔ یک‌بارمصرف را از محیط تست در اختیار کلاینت بگذارید. با کلاینت صریح TCP روی همان port، ابتدا `SELECT @@datadir, @@port, @@bind_address, VERSION()` را بخوانید. تنها پس از تطبیق مسیر واقعی با `$data` و آدرس loopback، دو schema تازه و خالی با نام‌های `tickets_backend_api_test` و `tickets_backend_schema_test` روی همین نمونه بسازید. دستور `CREATE DATABASE` بدون `IF NOT EXISTS` مانع استفادهٔ تصادفی از schema موجود می‌شود. خواندن وضعیت InnoDB باید برای کاربر تست روی همین نمونه مجاز باشد.

```powershell
$env:SERVICES_MARIADB_OPT_IN = "1"
$env:SERVICES_MARIADB_TEST_HOST = "127.0.0.1"
$env:SERVICES_MARIADB_TEST_PORT = "$port"
$env:SERVICES_MARIADB_TEST_DATABASE = "tickets_backend_api_test"
$env:TICKETS_TEST_DATADIR = $data
# SERVICES_MARIADB_TEST_USERNAME و SERVICES_MARIADB_TEST_PASSWORD از محیط اختصاصی تست
& $php tests/MariaDb/migrate.php
if ($LASTEXITCODE) { throw "Migration failed" }
& $php vendor/bin/phpunit -c phpunit.mariadb.xml --do-not-cache-result
```

برای تست مستقل شِما، `DB_CONNECTION=mariadb` و متغیرهای `DB_HOST,DB_PORT,DB_USERNAME,DB_PASSWORD` را از همان اتصال تست بگیرید. `DB_DATABASE` و `TICKETS_MARIADB_TEST_DATABASE` را هر دو برابر `tickets_backend_schema_test` و `TICKETS_MARIADB_TEST_DATADIR` را برابر مقدار واقعی `@@datadir` قرار دهید؛ URL و socket خالی باشند. سپس فرمان تک‌فایلی تست شِما را اجرا کنید. پس از بررسی مجدد هویت همان پردازه و مسیر، فرمان `SHUTDOWN` یا `mysqladmin shutdown` را روی همان پورت اجرا کنید. نمونهٔ مورد استفادهٔ این تحویل به همین ترتیب متوقف شد.

## مرز تحویل

مانع باز برای تحویل بک‌اند محلی باقی نماند. رفتار در محیط استقرار، مصرف کلاینت واقعی، کارایی تحت بار طولانی و بازیابی بعد از قطع ناگهانی فرایند در فاصلهٔ commit تا ثبت job در این اجرا سنجیده نشد. پاک‌سازی قابل‌تکرار است؛ در آن فاصلهٔ زمانی یا در تنظیم sync همراه با خرابی دیسک، پیگیری عملیاتی لازم می‌شود. تضمین replay ثبت کلیددار بعد از چرخش کلید به نگهداری کلیدهای قبلی متکی است.

به دیتابیس پروژه یا مشتری، فایل آپلود واقعی، صف واقعی، فرانت‌اند، `.env`، migrationها و تاریخچهٔ Git دست زده نشد. فایل وابستگی یا بسته‌ای تغییر نکرد. هیچ پیامک یا اعلان خارجی ارسال نشد.
