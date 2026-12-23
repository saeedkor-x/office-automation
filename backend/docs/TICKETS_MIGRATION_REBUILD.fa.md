# بازسازی migrationهای Tickets v1

| دامنه | نتیجه |
|---|---|
| شِمای Tickets v1 | نصب تازه و rollback هر ۱۱ جدول و نصب مجدد روی SQLite `3.54.1` و MariaDB `10.4.32` در محیط ایزوله گذشت. |
| سازگاری برنامه | کنترلر، مدل‌ها، job، fixtureها و حذف حساب هنوز به قرارداد قدیمی وابسته‌اند. اجرای برنامه با شِمای تازه به هماهنگی کد نیاز دارد. |
| پایگاه توسعه | Laravel به‌صورت مؤثر `pishkhan_db` را روی loopback انتخاب کرد، اما probe اتصال خطای `2002` داد. هویت سرور و ledger زنده در این نوبت احراز نشد. `migrate:fresh` و seeding روی این مقصد اجرا نشدند. |

## فایل‌ها و شِما

چهار فایل زیر از `backend/database/migrations/` حذف شدند.

- `2026_11_01_103238_create_tickets_table.php`
- `2026_11_01_103244_create_ticket_attachments_table.php`
- `2026_12_22_000001_preserve_legacy_ticket_tables.php`
- `2026_12_22_000002_create_tickets_v1_schema.php`

فایل‌های جایگزین در همان پوشه‌اند و هر فایل فقط جدول خودش را ایجاد یا حذف می‌کند. دو timestamp اول قبلاً متعلق به دو فایل حذف‌شده بودند.

| پیشوند ثابت `2026_12_22_` | نام فایل بعد از پیشوند |
|---|---|
| `000001` | `create_service_delivery_options_table.php` |
| `000002` | `create_tickets_table.php` |
| `000003` | `create_ticket_events_table.php` |
| `000004` | `create_ticket_messages_table.php` |
| `000005` | `create_ticket_correction_requests_table.php` |
| `000006` | `create_ticket_correction_items_table.php` |
| `000007` | `create_ticket_correction_grants_table.php` |
| `000008` | `create_ticket_correction_rounds_table.php` |
| `000009` | `create_ticket_correction_values_table.php` |
| `000010` | `create_ticket_results_table.php` |
| `000011` | `create_ticket_files_table.php` |

- تعریف و SQL تولیدی هر دو موتور پیش از حذف فایل تجمیعی در `original-forward-schema.json` خارج از مخزن ثبت شد. شِمای مرجع و شِمای حاصل از migrationهای جدید روی اتصال‌های جدا ساخته شدند. هر دو موتور در مقایسهٔ ترتیب، نوع، nullability، default، collation، کلید و index و CHECK هم‌خوان بودند. نتیجه برای هر موتور **۱۱ جدول، ۸۵ ستون، ۲۳ FK و ۴۲ ایندکس با احتساب کلیدهای اصلی** بود. SQLite ۱۱ CHECK و MariaDB ۱۳ مورد شامل دو CHECK ضمنی JSON داشت. metadata مربوط به ۱۷ جدول والد و زیرساخت نیز هم‌خوان بود.
- Schema Builder برای شش جدول به‌کار رفت. پنج جدول به‌خاطر CHECK در SQLite از CREATE محلی استفاده می‌کنند. MariaDB برای همان پنج جدول ایندکس‌های پشتیبان را همراه CREATE دریافت می‌کند تا FK ایندکس ضمنی تکراری نسازد. ساختار فیزیکی و رفتار مقایسه با شِمای ثبت‌شده یکسان ماندند. MariaDB کلیدهای `BIGINT UNSIGNED`، JSON و collation دودویی برای مقادیر لازم دارد. SQLite معادل‌های INTEGER و TEXT و BINARY قبلی را حفظ می‌کند. زمان‌ها `DATETIME` با قرارداد UTC و بدون مقداردهی خودکارند.
- `tickets` دقیقاً ۱۳ ستون به ترتیب مصوب دارد. defaultهای `submitted` و false، uniqueهای submission و tracking، دو ایندکس داشبورد و CHECKهای انتظار، پایان و بستن حفظ شدند. حذف گزینهٔ تحویل، انتخاب تاریخی تیکت را تغییر نمی‌دهد. FK مرکب پیام و grant، unique دور و آیتم و محدودیت تک‌والد فایل حفظ شدند.
- جدول‌ها و روش بازگشت legacy از این تاریخچه حذف شدند. بررسی قالب metadata برای تصمیم‌گیری هنگام rollback، تغییر نام و مقایسهٔ نام FK قدیمی دیگر بخشی از اجرا نیستند. هیچ کپی داده، ترفند ledger، seed گزینهٔ تحویل یا خاموش‌کردن FK وجود ندارد. `down()` دادهٔ جدول خودش را حذف می‌کند. SQLite هنگام DROP جدول پیام دارای self-reference از نوع `RESTRICT` توقف می‌کند. تست این توقف را تأیید کرد، فقط reply ساختگی را در محیط آزمون حذف کرد و بعد هر ۱۱ migration را برگرداند. این ترتیب برای دادهٔ واقعی نیازمند تصمیم جداگانه است.

## شواهد اجرایی

| موتور و فرمان از `backend/` | نتیجه |
|---|---|
| `php vendor/bin/phpunit --do-not-cache-result tests/Feature/Tickets/TicketSchemaTest.php`، SQLite حافظه‌ای `3.54.1` | **۱ تست، ۱۴۹ assertion موفق** |
| همان فرمان با تنظیم صریح دیتابیس آزمایشی MariaDB `10.4.32` روی نمونهٔ loopback با datadir موقت | **۱ تست، ۱۵۰ assertion موفق** |
| `php tests/MariaDb/migrate.php` و `php vendor/bin/phpunit -c phpunit.mariadb.xml --do-not-cache-result` با schema اختصاصی Services | نصب از صفر و **۶ تست، ۹۶ assertion موفق** |
| `php vendor/bin/phpunit --do-not-cache-result --no-progress`، regression کامل SQLite حافظه‌ای | **۲۱۷ تست، ۱۲۷۷ assertion، ۴ error، ۲ failure و ۱ علامت risky**. علامت risky روی یکی از همان تست‌های خطادار است. |
| `php -l` با PHP `8.4.28` | هر ۱۱ migration و فایل تست تازه بدون خطای نحوی |

تست متمرکز از خالی بودن اتصال، هویت و تنظیمات موتور شروع می‌کند. تاریخچهٔ والدها و سپس ۱۱ migration را از صفر اجرا و وجود دقیق جدول‌ها، نبود جدول‌ها و رکوردهای migration قدیمی و همهٔ ۲۳ FK را بررسی می‌کند. ردهای عمدی شامل کد یا submission تکراری، وضعیت و انتظار و بستن نامعتبر، reply بین‌تیکتی و تکراری، grant نامرتبط یا مصرف‌شده، مقدار اصلاح تکراری، نسخهٔ نامعتبر، فایل بی‌والد یا چندوالد یا با والد ناموجود، مسیر تکراری و حذف محدودشده بودند. تست نام CHECK یا خطای FK/UNIQUE متناظر را بررسی می‌کند. اول migration فایل به تنهایی بازگردانده و بازاجرا شد. سپس فقط ۱۱ migration Tickets برگردانده شدند، نمونه‌های والد و تاریخچهٔ آن‌ها باقی ماندند و Tickets دوباره نصب شد.

## ناسازگاری‌های باقی‌مانده

- سه خطای SQLite در دو سناریوی `UserManagementTest` و حذف حساب `ProfileTest` از fixture `ApiTestCase::createTicketWithAttachment()` می‌آیند که `user_id`، `service_id` و `result_file_path` را مستقیم در `tickets` می‌نویسد. سه سناریوی `AccountDeletionServiceDataTest` نیز به جمع‌آوری legacy در `UserAccountDeleter` می‌رسند. SELECT روی `tickets.user_id` در شِمای جدید خطا می‌دهد. هیچ تست قبلی یا سازوکار حذف حساب تغییر نکرد.
- `TicketController`، `Ticket`، `TicketAttachment`، `User::tickets()` و `Service::tickets()` قرارداد قدیمی را دارند. `UserAccountDeleter` هنوز روابط و مسیرهای فایل قدیمی را می‌خواند. `SendAdminTicketSmsJob` هم شناسه و روابط مدل قدیمی را انتظار دارد. پیش از مصرف شِمای جدید، مسیرهای درخواست، مدل‌ها، پاک‌سازی حساب، fixtureها و تکلیف کارهای مانده در صف باید هماهنگ شوند.
- FKهای مستقل `round_id` و `item_id` تعلق به یک درخواست را ثابت نمی‌کنند. `field_id` فقط وجود فیلد را ثابت می‌کند. برنامه باید تعلق آیتم و دور به یک درخواست و تعلق فیلد به نسخهٔ اصلی submission را تأیید کند. سهمیه، مجوز نویسنده، پاک‌سازی فیزیکی و قواعد پرداخت در این بازسازی پیاده نشده‌اند. حذف حساب با RESTRICT روی نویسنده/منتشرکننده و روی فایل‌ها، پاسخ‌ها و زیرمجموعهٔ اصلاح ممکن است مسدود شود و ترتیب حذف برنامه‌ای و سیاست نگهداشت می‌خواهد.

هیچ دادهٔ توسعه پاک یا seed نشد. هیچ فایل آپلود واقعی حذف نشد. نمونهٔ موقت MariaDB پس از آزمون متوقف شد. گزارش‌های قبلی و تغییرات نامرتبط حفظ شدند.
