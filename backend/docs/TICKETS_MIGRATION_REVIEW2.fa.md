# بازبینی مستقل چهار migration تیکت

| پرسش | تصمیم بر اساس درخت کاری فعلی |
|---|---|
| فایل تاریخی A بماند؟ | **بماند.** `2026_11_01_103238_create_tickets_table.php` جدول والد قدیمی را می‌سازد. B به آن ارجاع می‌دهد و C پیش از تغییر نام، شکل فعلی آن را کنترل می‌کند. |
| فایل تاریخی B بماند؟ | **بماند.** `2026_11_01_103244_create_ticket_attachments_table.php` بخش دوم جفتی را می‌سازد که C و D وجودش را لازم می‌دانند. حتی جدول خالی برای گذار فعلی لازم است. |
| C و D برای آزمون ایزوله آماده‌اند؟ | **برای آزمون تشخیصی روی پایگاه دورریختنی بله.** برای پذیرش نصب، ارتقا و rollback به‌عنوان مسیر قابل اتکا، ابتدا نقص‌های preflight و ناسازگاری C و D برطرف شوند. اجرای این دو کنار کد کاربردی فعلی نیز آمادهٔ انتشار نیست. |

**نتیجهٔ بازبینی سه ایراد قبلی** ۱. پیش‌بررسی rollback **ناقص**. ۲. برخورد پیشوندهای SQLite **رفع شده**. ۳. هماهنگی اعتبارسنجی FK **ناقص**. در مورد سوم، کنترل شِما و actionها برقرار است. اختلاف باقی‌مانده به نام FKهای legacy در MariaDB و تفاوت نقاط پیش‌بررسی مربوط است.

### مبنای شواهد

- شاخهٔ `main` و HEAD برابر `a8fd55b508bc5762d46da960146bc4da3d880872`. در شروع، A و B در تاریخچه بودند. C و D در مسیر فعال و untracked بودند. گزارش قبلی هم untracked و حذف `backend/docs/services-final-problems` از قبل موجود بود. در مسیرهای مؤثر فایل `AGENTS.md` پیدا نشد. هیچ استعلامی از ledger یا شِمای زنده انجام نشد. pending بودن C و D فرضی است که مالک اعلام کرده است.
- نسخهٔ Laravel از [composer.lock، خط ۱۰۷۹](../composer.lock#L1079) برابر `13.45.0` است. بررسی source روی `backend/vendor/laravel/framework/src/Illuminate/Database/` انجام شد. MariaDB `10.4.32` نسخهٔ هدف است. برای lint از PHP `8.4.28` استفاده شد. گزارش extension محلی SQLite `3.54.1` را نشان داد. این عدد نتیجهٔ اتصال یا اجرای SQLite نیست.
- فایل `backend/database/database.sqlite` در فهرست فایل‌ها دیده شد و باز یا بررسی نشد. مسیر پیش‌فرض `backend/database/schema/` یا dump دیگری در جست‌وجوی source پیدا نشد. گزارش قبلی تنها برای شناخت طرح خوانده شد و شواهد وضعیت امروز از آن گرفته نشده‌اند.
- نام‌ها و پیوندهای همین گزارش به نسخهٔ فعلی فایل‌ها اشاره می‌کنند. شناسهٔ A و B برای دو فایل نوامبر، C برای تغییر نام و D برای ساخت شِمای v1 است.

## نصب تازه، ارتقا و بازگشت

### A و B جداگانه چه می‌کنند؟

| فایل | `up()`، شِما و داده | `down()` و دلیل نگهداری |
|---|---|---|
| [A، خطوط ۱۲ تا ۳۴](../database/migrations/2026_11_01_103238_create_tickets_table.php#L12) | `tickets` با `id` افزایشی، `tracking_code VARCHAR(20)` یکتا، دو FK اجباری و timestampهای nullable. حذف `users.id` به تیکت cascade می‌شود. حذف فیزیکی `services.id` در صورت وجود تیکت restrict است. `status` از `pending/contacted/in_progress/completed/rejected` با پیش‌فرض `pending`. `delivery_method` از `online/in_person` با پیش‌فرض `online`. `customer_note` و `admin_note` متن nullable، `result_file_path` رشتهٔ nullable. PK و unique صریح‌اند. MariaDB برای دو FK ایندکس کمکی می‌سازد. SQLite به شکل خودکار ایندکس FK فرزند نمی‌سازد. | `dropIfExists('tickets')` دادهٔ جدول آن نام را از بین می‌برد. هیچ محافظ خالی بودن و حذف فایل فیزیکی ندارد. در زنجیرهٔ سالم فقط پس از بازگشت C و حذف فرزند توسط B اجرا می‌شود. برای ایجاد تیکت تاریخی از اول و قرارداد C نگه دارید. |
| [B، خطوط ۱۲ تا ۲۸](../database/migrations/2026_11_01_103244_create_ticket_attachments_table.php#L12) | `ticket_attachments` با `id` افزایشی، `ticket_id` اجباری به `tickets.id` با حذف آبشاری، `title` nullable، `file_path` اجباری و timestampهای nullable. رشته‌ها با طول پیش‌فرض ۲۵۵ تعریف می‌شوند. PK وجود دارد و unique روی path، محدودیت تعداد و disk وجود ندارد. ایندکس تک‌ستونی `ticket_id` در MariaDB ضمنی است و در SQLite تعریف نشده است. | `dropIfExists('ticket_attachments')` ردیف‌های پیوست را حذف می‌کند. هیچ کاری با شیء ذخیره‌شده روی دیسک ندارد. جفت دوم preflight در C و D و مسیر بازگشت stage بعدی است. |

در هر دو فایل `ON UPDATE` حذف شده است. محدودیت مؤثر برای تغییر کلید والد در MariaDB از پیش‌فرض `RESTRICT` می‌آید. SQLite به‌صورت پیش‌فرض `NO ACTION` دارد و زمان اعمالش می‌تواند با `RESTRICT` متفاوت باشد. [مستند FK در MariaDB](https://mariadb.com/docs/server/ha-and-performance/optimization-and-tuning/optimization-and-indexes/foreign-keys)، [مستند FK در SQLite](https://www.sqlite.org/foreignkeys.html)

**کاربرد امروزی** `Ticket::user/service/attachments` و `TicketAttachment::ticket` روی ستون‌های تاریخی کار می‌کنند. `User::tickets()` و `Service::tickets()` به ترتیب `tickets.user_id` و `tickets.service_id` را انتظار دارند. مسیرهای قدیمی هنگام ساخت تیکت همین دو ستون و وضعیت `pending` را می‌نویسند. `UserAccountDeleter` پیش از transaction روابط `tickets.attachments` و فایل نتیجه را از مدل قدیم جمع می‌کند. تست‌های حذف حساب هم fixture قدیمی می‌سازند و جدول `ticket_attachments` را بررسی می‌کنند. job قدیمی با ID مدل Ticket و روابط فعلی سر و کار دارد. اسکن factoryها و seeders استفادهٔ مستقیم دیگری از دو جدول پیدا نکرد. [مدل Ticket](../app/Models/Ticket.php#L9)، [مدل TicketAttachment](../app/Models/TicketAttachment.php#L9)، [User::tickets](../app/Models/User.php#L50)، [Service::tickets](../app/Models/Service.php#L38)، [مسیرها](../routes/api.php#L54)، [کنترلر](../app/Http/Controllers/Api/TicketController.php#L34)، [پاک‌سازی حساب](../app/Services/UserAccountDeleter.php#L12)، [job](../app/Jobs/SendAdminTicketSmsJob.php#L19)، [fixture](../tests/Feature/ApiTestCase.php#L151)، [تست پروفایل](../tests/Feature/Profile/ProfileTest.php#L230)، [تست مدیر](../tests/Feature/Admin/UserManagementTest.php#L77)

نگهداری **فایل migration** با نگهداری **ردیف‌های archive** و ادامهٔ **مصرف در برنامه** سه تصمیم متفاوت‌اند. C به دو فایل تاریخی برای ساخت از صفر نیاز دارد. دربارهٔ مدت نگهداشت دو جدول و فایل‌های legacy می‌توان پس از تعیین تکلیف داده، مصرف‌کننده‌ها و مسیر بازیابی تصمیم گرفت. حذف وقتی قابل بررسی است که baseline تازهٔ نسخه‌دار همهٔ والدها و شکل مورد انتظار را بسازد، وضعیت نصب‌های قبلی و rollback مصوب معلوم باشد و تست نصب تازه بدون A و B روی هر دو موتور سبز شود. حذف مستقیم فایل ثبت‌شده رکورد ledger یا جدول را حذف نمی‌کند. هنگام rollback، Laravel برای رکوردی که فایلش نیست پیام `Migration not found` می‌دهد، آن رکورد را پاک نمی‌کند و می‌تواند به migrationهای بعدی فهرست برسد. [Migrator، خطوط ۳۱۸ تا ۳۴۹](../vendor/laravel/framework/src/Illuminate/Database/Migrations/Migrator.php#L318)

### ترتیب نصب از پایگاه خالی

| ترتیب timestamp | اثر بر این گذار |
|---|---|
| `0001_01_01_000000–000002` | Users، Cache و Jobs. `users.id` افزایشی |
| `2026_10_27_151417` | Personal access tokens، مستقل از تیکت |
| `2026_11_01_103153` و `103218` | Services و Announcements. شناسهٔ Service برای A آماده است. |
| `2026_11_01_103238` و `103244` | A سپس B. قبل از هر استفاده، B به جدول قدیمی A وصل است. |
| `2026_12_07_000000` و `000001` | ارتقای Users و ایجاد/بررسی Sessions. شناسهٔ User مسیر هدف را نگه می‌دارد. |
| `2026_12_13_000001–000003` | Categories، pivot و توسعهٔ کاتالوگ، شامل آرشیو نرم Service |
| `2026_12_13_000004–000008` | Form versions، fields، submissions، answers، files. `service_submissions` دو FK restrict به Service و Form Version و cascade به User در جهت حذف مالک دارد. |
| `2026_12_22_000001` و `000002` | C نام‌های قدیمی را آزاد می‌کند. D یازده جدول v1 را با نام تازه/آزاد ایجاد می‌کند. |

Laravel نام فایل‌های PHP را بر اساس نام migration مرتب می‌کند، مستقل از tracked بودن فایل. بعد از اجرای موفق `up()` رکورد ledger می‌نویسد و موارد ثبت‌شده را در اجرای عادی از pending کنار می‌گذارد. اجرای همهٔ فایل‌های pending در یک نوبت عادی یک batch می‌سازد. حالت step برای هر مورد batch جدا می‌دهد. [Migrator، خطوط ۱۲۶ تا ۲۶۴](../vendor/laravel/framework/src/Illuminate/Database/Migrations/Migrator.php#L126)، [کشف و مرتب‌سازی فایل‌ها](../vendor/laravel/framework/src/Illuminate/Database/Migrations/Migrator.php#L604)

**مقایسهٔ مسیر سالم با guardهای C** با فرض اتصال بدون prefix، مقصد تازه، نسخهٔ سازگار، FK و CHECK روشن و کاتالوگ بدون اشیای اضافی انجام شده است.

| گام در C | انتظار در نصب تازه با A و B |
|---|---|
| `checkEngine` در ۶۹–۱۰۹ | MariaDB نسخهٔ حداقل `10.4.32`، اندازهٔ صفحهٔ دست‌کم ۸ KiB و collation `utf8mb4_nopad_bin`. SQLite نسخهٔ اعلام‌شدهٔ حداقل `3.26`، FK روشن، `legacy_alter_table=0` و CHECK روشن. نام کاتالوگ `sqlite_schema` حداقل عملی فعلی را بالاتر می‌برد و در جدول یافته‌ها آمده است. این‌ها شرط محیط‌اند، نه محصول A/B. |
| نام مقصد و `checkConstraintNamespace` در ۳۹–۴۸ و ۱۴۱–۱۶۵ | نصب ناشی از فایل‌های فعلی نام `legacy_*` یا پیشوندهای v1 ندارد. `tickets` و `ticket_attachments` منابع عملیات‌اند. |
| `checkReferencedIds` در ۱۱۱–۱۳۹ | Users، Services، ServiceSubmission و Field با $table->id ساخته شده‌اند. MariaDB نوع `BIGINT UNSIGNED` و PK، SQLite `INTEGER` و PK مورد انتظار دارد. جدول‌های والد در MariaDB باید InnoDB باشند. FKهای submission به User، Service و Form Version از migration `000006` آمده‌اند. |
| `checkColumns` در ۱۶۸–۲۳۶ | ترتیب، طول رشته در MariaDB، ENUM، nullable بودن ستون‌ها و defaultهای `pending/online` با A/B هم‌خط‌اند. در SQLite ENUM از جنس `varchar` همراه CHECK و timestamp از جنس `datetime` است. C وجود عین CHECKهای enum یا AUTOINCREMENT واقعی SQLite را از متن SQL نمی‌سنجد. |
| `checkIndexes` و `checkForeignKeys` در ۱۹۹–۲۹۱ | برای A روی `id` و `tracking_code` و برای B روی `id` کلید داریم. InnoDB ایندکس‌های لازم فرزند را از FKها ایجاد می‌کند. C شکل/unique بودن را مقایسه می‌کند و به اسم ایندکس وابسته نیست. target و action سه FK با A/B سازگارند. |
| `checkDependents` و `checkIntegrity` در ۲۹۴–۳۶۱ | بدون شیء بیرونی، inbound تیکت از B تنها مورد مجاز است. والدهای A/B موجودند و دادهٔ تازه orphan ندارد. پس از rename، C شکل و FK جفت را دوباره می‌سنجد. گزارش اجرای واقعی این مرحله موجود نیست. |

[پیش‌بررسی C](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L28)، [نوع ستون و FK در SQLiteGrammar](../vendor/laravel/framework/src/Illuminate/Database/Schema/Grammars/SQLiteGrammar.php#L211)، [تعریف میدان](../database/migrations/2026_12_13_000005_create_service_form_fields_table.php#L11)، [تعریف submission](../database/migrations/2026_12_13_000006_create_service_submissions_table.php#L11)

| حذف فرضی فایل تاریخی از نصب تازه | اولین شکست با فرض سالم بودن بقیهٔ پایه |
|---|---|
| فقط A حذف شود | **MariaDB** در B، هنگام افزودن FK به `tickets.id` والد وجود ندارد. Laravel در MariaDB ابتدا CREATE و FK را با ALTER جدا می‌فرستد. بنابراین ممکن است جدول ناقص B بماند و ردیف ledger ثبت نشود. **SQLite** می‌تواند CREATE فرزند با والد غایب را بپذیرد. اولین توقف در C، `checkLegacyShape → checkColumns('tickets')` در ۱۷۷ و ۲۱۶–۲۲۰ است. |
| فقط B حذف شود | در هر دو، بعد از والدهای سالم و عبور بررسی ستون‌های A، C در `checkColumns('ticket_attachments')` در ۱۹۰ و ۲۱۶–۲۲۰ متوقف می‌شود. |
| هر دو حذف شوند | در هر دو، C ابتدا هنگام بررسی ستون‌های `tickets` متوقف می‌شود. اسم هر دو جدول برای جفت legacy لازم است. |

[DDL و جدول والد غایب در SQLite](https://www.sqlite.org/foreignkeys.html)، [کامپایل CREATE در MySqlGrammar](../vendor/laravel/framework/src/Illuminate/Database/Schema/Grammars/MySqlGrammar.php#L216)، [کامپایل ALTER قید در Grammar](../vendor/laravel/framework/src/Illuminate/Database/Schema/Grammars/Grammar.php#L264)

**اگر dump در آینده اضافه شود** Laravel در نبود migration ثبت‌شده، قبل از pendingها، dump مخصوص connection یا مسیر صریح را بررسی می‌کند. dump دارای جفت legacy و ledger متناسب می‌تواند A/B را در bootstrap تازه جایگزین کند. dump دارای فرم v1 با C/D هنوز pending به preflight برخورد می‌کند. dump باید ضمن شِما تاریخچهٔ migration متناسب داشته باشد و برنامهٔ بازگشت به قبل از baseline برایش جداست. وجود فایل SQLite همین نقش را ایفا نمی‌کند. [MigrateCommand، خطوط ۱۴۳–۱۵۹](../vendor/laravel/framework/src/Illuminate/Database/Console/Migrations/MigrateCommand.php#L143)، [بارگذاری و مسیر dump، خطوط ۲۹۶–۳۴۸](../vendor/laravel/framework/src/Illuminate/Database/Console/Migrations/MigrateCommand.php#L296)

### ارتقا و نام اشیا در هر مرحله

| مرحله | نام‌ها و مقصد FK | ردیف‌ها و فایل |
|---|---|---|
| بعد از A | `tickets` به `users.id/services.id` | دادهٔ درخواست و مسیر نتیجهٔ legacy |
| بعد از B | `ticket_attachments.ticket_id → tickets.id` | مسیر و عنوان پیوست قدیمی |
| بعد از C | `legacy_tickets` با همان FKهای User/Service، `legacy_ticket_attachments.ticket_id → legacy_tickets.id`. `tickets` و `ticket_attachments` آزادند. | A/B اگر ثبت باشند دوباره اجرا نمی‌شوند. rename، شناسه، مقدار ستون و مسیر فایل را حفظ می‌کند، چه جدول‌ها خالی باشند چه پر. فایل فیزیکی منتقل نمی‌شود. |
| بعد از D | `tickets` جدید با `submission_id → service_submissions.id`، ده جدول دیگر v1. `ticket_attachments` فعال وجود ندارد. | جدول‌های v1 خالی ایجاد می‌شوند. هیچ INSERT از legacy، تطبیق شمارهٔ رهگیری، کپی فایل یا backfill وجود ندارد. دو فضای ID مستقل‌اند. |
| بعد از `D.down()` موفق | یازده جدول v1 حذف، فقط جفت legacy باقی است. | کد حذف به جفت قدیمی دست نمی‌زند. شروع حذف مشروط به خالی بودن تمام v1، حتی گزینه‌های تحویل، و گذر کردن از preflight است. |
| بعد از `C.down()` موفق | `tickets` و `ticket_attachments` قدیمی برمی‌گردند و FK پیوست دوباره به `tickets.id` اشاره می‌کند. | داده‌ها و مسیرهای قدیمی برمی‌گردند. C موجود بودن نام‌های مقصد و اشیای v1 را بررسی می‌کند. |

در SQLite با تنظیمی که C می‌خواهد، rename ارجاع FK را بازنویسی می‌کند. ایندکس صریح `tickets_tracking_code_unique` به جدول renameشده متصل می‌ماند. نام ایندکس ضمنی ممکن است تابع نام جدول باشد. در MariaDB نام‌های صریح `tickets_user_id_foreign`، `tickets_service_id_foreign` و `ticket_attachments_ticket_id_foreign` مطابق تعریف Laravel از جنس نام خودکار `_ibfk_` نیستند. D با همین نام‌های تاریخی تطبیق می‌دهد و نام‌های FK و ایندکس تازه از پیشوند `v1` استفاده می‌کنند. C بعد از rename ــ در هر دو جهت ــ target و action را دوباره می‌خواند، به‌ویژه قبل از اینکه D نام `tickets` را دوباره استفاده کند. رفتار runtime/name serialization در 10.4.32 برای مسیر تازه هنوز باید آزموده شود. [رفتار rename در SQLite](https://www.sqlite.org/lang_altertable.html)، [رفتار rename در MariaDB](https://mariadb.com/docs/server/reference/sql-statements/data-definition/rename-table)، [C، خطوط ۵۰–۶۶](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L50)، [D، خطوط ۱۲۱–۱۳۷](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L121)

### rollback تک‌مرحله‌ای، یک batch و شکست جزئی

- **آخرین migration به‌تنهایی** اگر D آخرین رکورد باشد، rollback یک‌موردی D را پایین می‌آورد و C را دست نمی‌زند. تا rollback بعدی C، کد تیکتِ قدیمی جدول `tickets` ندارد. اگر C و D هر کدام batch جدا داشته باشند، rollback پیش‌فرض batch آخر همین اثر را دارد. اگر هر دو در batch ارتقا باشند ابتدا D و بعد C اجرا می‌شوند.
- **نصب تازه با یک batch مشترک** rollback batch تا D، C، سپس migrationهای میانی به ترتیب معکوس می‌رود و در پایان B و A را هم پایین می‌آورد. محافظ خالی بودن v1 به دادهٔ legacy تعمیم ندارد. اگر میان نصب و rollback دادهٔ قدیمی درج یا از مرحلهٔ قبل حفظ شده باشد، B و A پس از بازگشت C جدول‌های برگشته را **حذف قطعی** می‌کنند. مسیرهای فایل روی دیسک را پاک نمی‌کنند. این سناریو در وضعیت Code فعلی قابل استنتاج است. در نصب کاملاً خالی اثر داده‌ای ندارد. انتخاب rollback سطح batch را با هدف «فقط بازگردانی v1» یکی نگیرید.
- **C موفق، D خطا** Laravel فقط C را ثبت می‌کند. در SQLite، تراکنش صریح D باید DDL همان مرحله را بازگرداند. در MariaDB، جدول‌هایی که پیش از خطا ساخته شده‌اند ممکن است بمانند و D به‌عنوان موفق ثبت نشود. اگر همهٔ نام‌های v1 آزاد باشند، C به‌تنهایی می‌تواند جفت را برگرداند. اگر جدول فعال یا اشیای v1 نیمه‌ساخته بمانند، guard جلوی بازگشت C و اجرای مجدد معمول D را می‌گیرد. آشتی وضعیت ledger و شِما نیازمند تصمیم بازیابی جداست.
- **v1 پر یا preflight ناموفق** D قبل از اولین DROP متوقف می‌شود و C در همان زنجیره ادامه نمی‌یابد. روی MariaDB، شکست یا توقف بعد از اولین DROP با preflight قابل جلوگیری مطلق نیست. بعضی جدول‌ها می‌توانند بمانند و ledger هنوز D را ثبت‌شده بداند. تراکنش دستی SQLite هر migration را جدا می‌پوشاند. C بررسی اولیهٔ خود را بیرون تراکنش rename انجام می‌دهد و دفتر migration هم با کل batch در یک تراکنش مشترک قرار ندارد.
- **ترتیب معکوس داخل D** `ticket_files → ticket_results → ticket_correction_values → ticket_correction_rounds → ticket_correction_grants → ticket_correction_items → ticket_correction_requests → ticket_messages → ticket_events → tickets → service_delivery_options`. این ترتیب والدهای بیرونی و جفت قدیمی را حذف نمی‌کند. خودارجاع پیام با خالی بودن جدول در rollback قاطعانه بررسی می‌شود.

[انتخاب step و batch و حذف ledger پس از موفقیت](../vendor/laravel/framework/src/Illuminate/Database/Migrations/Migrator.php#L297)، [D، خطوط ۲۳–۸۵](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L23)، [C، خطوط ۲۳–۶۶](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L23)، [commit ضمنی DDL در MariaDB](https://mariadb.com/docs/server/reference/sql-statements/transactions/sql-statements-that-cause-an-implicit-commit)

## بازبینی سه ایراد قبلی

### ۱. rollback جزئی در D — ناقص

**مسیر کنترل اصلی واقعاً اصلاح شده است.** `dropEmptySchema()` در خطوط ۵۷–۸۵ ابتدا platform و جفت legacy، سپس برای هر ۱۱ جدول، شکل، تمام FKهای مورد انتظار و خالی بودن با write PDO را بررسی می‌کند. `checkRollbackDependencies()` خروجی جداگانه‌ای پیش از ابتدای حلقهٔ DROP است. هیچ DROP در حلقهٔ اعتبارسنجی نیست.

| سناریوی فرضی | مسیر و نتیجهٔ ایستا |
|---|---|
| جدول بیرونی خالی به `tickets` یا `service_delivery_options` که دیر حذف می‌شوند FK دارد. | در SQLite، `pragma_foreign_key_list` برای همهٔ جدول‌های `main` به‌جز مجموعهٔ از قبل بررسی‌شدهٔ v1 خوانده می‌شود. در MariaDB، جست‌وجوی `key_column_usage` با مقصد پایگاه جاری است و مبدأ را به همان شِما محدود نمی‌کند. هر FK بیرونی قابل مشاهده حتی با صفر ردیف exception می‌دهد. هیچ DROP قبلی اجرا نشده است. |
| `ticket_results` یا حتی یک ردیف در `service_delivery_options` وجود دارد. | کنترل `exists()` در خطوط ۷۳–۷۶ رد می‌کند، حتی اگر جدول‌های زودتر همه معتبر و خالی باشند. |
| UNIQUE حذف شده، `result_id` تغییر نوع داده یا CHECK `= 1` به `= 2` عوض شده است. | در SQLite، متن CREATE به‌علاوهٔ ایندکس‌های صریح و autoindex و FK بررسی می‌شود. در MariaDB، `information_schema.columns`، `SHOW INDEX`، `check_constraints` و فهرست FK تطبیق داده می‌شوند. تغییر معمول قبل از اولین DROP رد می‌شود. |
| view یا trigger به v1 اشاره دارد. | SQLite روی `main` و `temp` هم متن و هم مالک trigger را می‌بیند. MariaDB viewهای قابل رؤیت، triggerهای قابل رؤیت و شیء دارای definition ناموجود را محافظه‌کارانه مسدود می‌کند. این تحلیل وابستگی نام‌محور است. |

در SQLite تعریف تولیدی و تعریف ذخیره‌شده با tokenها مقایسه می‌شوند، سپس نام/ترتیب ستون‌های index صریح، partial بودن، unique و متن SQL کنترل می‌گردند. autoindexهای inline با originهای `u/pk` و شکل ستون تطبیق دارند. در MariaDB نوع، nullability، literal پیش‌فرض، collation، extra و هویت ستون، row format صریح، PK و UNIQUE و جزئیات BTREE، ترتیب و prefix index و CHECKهای نام‌دار به‌اضافهٔ CHECK ضمنی JSON بررسی می‌شوند. FKهای داخلی، مرکب و self-reference در حلقهٔ هر جدول حاضرند. [D، `checkSqliteTable()`، خطوط ۶۰۲–۶۶۵](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L602)، [D، کنترل‌های MariaDB، خطوط ۶۶۷–۷۹۳](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L667)، [D، بررسی وابستگی، خطوط ۸۹۲–۱۰۰۰](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L892)

**چرا حکم ناقص است؟**

1. `assertLegacyPair()` تنها جدول واقعی، موتور و مجموعهٔ FKهای جفت را می‌سنجد. یکتایی `legacy_tickets.tracking_code`، شکل ستون‌ها، defaults و سازگاری دیگر legacy با C را تطبیق نمی‌دهد. نمونهٔ فرضی، حذف unique رهگیری در legacy با حفظ FKهاست. D می‌تواند همهٔ v1 خالی را حذف کند. سپس `C.down()` در `checkIndexes()` توقف می‌کند و جدول فعال قدیمی هنوز برنگشته است. همین اختلاف با تغییر ستون غیر‌FK مانند `legacy_ticket_attachments.title` هم ممکن است. [D، خطوط ۱۲۱–۱۳۷](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L121)، [C، خطوط ۱۶۸–۲۵۱](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L168)
2. `sqlTokens()` نوع token دارای double quote را از token بدون quote جدا نمی‌کند. با قواعد مشابه PHP در یک مقایسهٔ متنی مستقل، عبارت CHECK فایل با انتهای `= 1` و نسخهٔ `= "1"` tokenهای یکسان دادند. در SQLite با قابلیت double-quoted string روشن و نبود ستونی به نام `1`، مقدار دوم رشته است. جمع CASE در این مقایسه affinity ستونی ندارد و قیاس عدد با رشته معادل شرط اصلی نیست. مثال فقط یک حالت فرضی تغییر شِماست. هیچ DDL برای قبول نسخهٔ تغییر‌یافته اجرا نشد. کوچک‌ترین اصلاح، حفظ تمایز token رشته/عدد/شناسه یا مقایسهٔ محافظه‌کارانهٔ SQL ذخیره‌شدهٔ همین شِما با حداقل عادی‌سازی لازم است. [D، شرط فایل، خط ۵۹۴](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L588)، [D، خطوط ۶۰۴–۶۱۲ و ۷۹۵–۸۱۱](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L795)، [رشته‌های double-quoted در SQLite](https://www.sqlite.org/quirks.html#dblquote)، [affinity مقایسه](https://www.sqlite.org/datatype3.html#type_conversions_prior_to_comparison)
3. تطبیق متنی وابستگی‌ها عمیق یا معنایی نیست. نمونهٔ **ردِ اشتباه**، یک view گزارش عمومی که فقط رشتهٔ `'tickets'` را به عنوان نام ماژول ثابت برمی‌گرداند. `checkObjectDefinitions` آن را وابسته حساب می‌کند. در MariaDB دسترسی مستقیم `SHOW VIEW/TRIGGER` روی کل شِما نیز شرط کد است. دسترسی مؤثر از role به‌تنهایی یا grantهای کافی روی تک‌جدول‌ها ممکن است اسکن را از نظر کد رد کند. برعکس، نبود اشیای خارجی در metadata محدود به معنای نبود قطعی آن‌ها نیست. مثال احتمالی، trigger شِمای دیگر که حساب جاری آن را نمی‌بیند. اسکن فعلی فراخوانی واسطه‌ای به routine را هم تحلیل نمی‌کند. رد محافظه‌کارانه بهتر از ادامهٔ خاموش است، اما باید خطای آن قابل بازبینی باشد. [D، خطوط ۹۲۳–۱۰۰۰](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L923)، [مرئی بودن trigger و تعریف آن در MariaDB](https://mariadb.com/docs/server/reference/system-tables/information-schema/information-schema-tables/information-schema-triggers-table)، [مرئی بودن view در MariaDB](https://mariadb.com/docs/server/server-usage/views/information-schema-views-table)
4. **ریسک اجرایی باز** در MariaDB CHECK از projection کاتالوگ و parser محدود Boolean استفاده می‌کند. مقایسه تفاوت حروف، quote شناسه، پرانتز کامل بیرونی، برخی گروه‌های AND/OR و `UNSIGNED INTEGER` را تحمل می‌کند. اگر موتور پرانتزهای تکی `CASE ... END` در جمع یک‌والدی را بردارد یا expression هم‌ارز دیگری برگرداند، tokenهای سطح atom فرق خواهند کرد و حتی شِمای خود up ممکن است رد شود. در SQLite هم به متن بازسازی‌شدهٔ CREATE وابسته است. خروجی واقعی MariaDB 10.4.32 برای این یازده جدول، نام CHECK ضمنی JSON و نمایش metadata بازبینی اجرایی نشده‌اند. [D، خطوط ۶۸۱–۷۰۷ و ۸۱۳–۸۹۰](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L813)، [CHECK_CONSTRAINTS در MariaDB](https://mariadb.com/docs/server/reference/system-tables/information-schema/information-schema-tables/information-schema-check_constraints-table)

**پیش‌بررسی با بازیابی از قطعی فرق دارد.** D در SQLite برای هر جهت transaction صریح دارد. در MariaDB رفتار بین دو DROP مستقل است. قفل metadata، قطع ارتباط یا DDL هم‌زمان بعد از اعتبارسنجی می‌تواند نتیجه را تغییر دهد. comment خط ۶۳ توقف تمام نویسنده‌ها را به‌عنوان پیش‌شرط می‌گذارد. این پیش‌شرط با خود migration enforce نشده است. [D، خطوط ۲۳–۳۲ و ۶۳–۸۵](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L23)

### ۲. برخورد نام ایندکس‌های SQLite — رفع شده

`C.checkConstraintNamespace()` در خطوط ۱۴۱–۱۵۳ با `lower(name) GLOB 'ix_v1_*' OR lower(name) GLOB 'uq_v1_*'` کاتالوگ `main.sqlite_schema` را بررسی می‌کند. فراخوان در `renameLegacyPair(false)` خط ۴۷ پیش از renameهای ۵۶–۵۷ است. D همین شرط را در خطوط ۱۸۱–۱۹۳ و از مسیر `createSchema()` خطوط ۳۹–۵۲ قبل از نخستین CREATE دوباره می‌سنجد.

| مثال فرضی | نتیجه |
|---|---|
| `UQ_v1_msg_single_reply` پیش از C | `lower` آن را به `uq_v1_*` منطبق می‌کند. C با نام شیء توقف می‌کند و rename صورت نمی‌گیرد. |
| `ix_v1_msg_sender` پیش از C یا D | مطابق پیشوند عادی و قبل از هر تغییر همان مرحله رد می‌شود. |
| ایندکس mixed-case پس از موفقیت C و پیش از D ایجاد شود. | D مستقل از نتیجهٔ C همان نام را می‌بیند و پیش از اولین CREATE می‌ایستد. C اعمال‌شده برای بازیابی جدا باقی می‌ماند. |
| نام `uqav1bmsg_single_reply` یا `ix-v1-msg_sender` | در GLOB زیرخط literal است. این نام‌ها مطابق نیستند و از بابت این guard رد نمی‌شوند. |
| `sqlite_autoindex_tickets_1` | پیشوندی از خانوادهٔ SQLite است. inline UNIQUE/PK می‌تواند autoindex با `sql=NULL` ایجاد کند. این با ایندکس نام‌دار `uq_v1_msg_single_reply` که جداگانه CREATE می‌شود فرق دارد. |

کنترل reservation کل پیشوند در `main` است. بنابراین نام بلااستفادهٔ `ix_v1_future` یا مثلاً trigger با آن پیشوند هم به صورت محافظه‌کارانه رد می‌شود، با اینکه الزاماً برخورد واقعی با تعریف فعلی نیست. این دامنهٔ اضافه می‌تواند false positive عملیاتی بدهد. درستی predicate پیشوند روی نمونه‌ها به‌صورت متنی بررسی شد. نام کاتالوگ روی نسخه‌های قبل از ۳٫۳۳ مسئلهٔ سازگاری نسخه است و حکم رفع شدن شرط پیشوند برای SQLite محلی `3.54.1` را عوض نمی‌کند. [C، خطوط ۳۹–۵۸ و ۱۴۱–۱۵۳](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L141)، [D، خطوط ۳۵–۵۴ و ۱۸۱–۱۹۳](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L181)، [ایندکس داخلی SQLite](https://www.sqlite.org/fileformat.html#internal_schema_objects)، [تاریخچهٔ نام کاتالوگ SQLite](https://sqlite.org/forum/info/f1c365ec6f60bb8a)

### ۳. اعتبارسنجی یکسان FK در C و D — ناقص

**اصلاح مؤثر** C برای legacy و والد submissions کلیدها را بر اساس ستون محلی می‌گیرد، ترتیب ستون و مقصد را دقیق مقایسه و هر انتظار را یک بار مصرف می‌کند. D در SQLite چون Laravel نام FK را null می‌دهد، بر اساس آرایهٔ ستون‌های مرتب‌شده تطبیق می‌دهد. در MariaDB، D با نام قید وارد مقایسه می‌شود و سپس آرایه‌های محلی و مقصد، جدول، شِما و دو action را دقیق می‌سنجد. شمار زیاد یا ستون تکراری باعث unexpected/duplicate می‌شود و باقی ماندن انتظار باعث missing می‌گردد. Laravel ستون‌های MariaDB را با `ordinal_position` و SQLite را با `seq` جمع می‌کند. `foreign_schema` در پردازش SQLite از شِمای محلی می‌آید، به نام فایل DB مقایسه نمی‌شود. [C، خطوط ۲۵۳–۲۹۱](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L253)، [D، خطوط ۱۹۶–۲۳۴](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L196)، [MySqlGrammar، خطوط ۱۸۴–۲۰۶](../vendor/laravel/framework/src/Illuminate/Database/Schema/Grammars/MySqlGrammar.php#L184)، [SQLiteGrammar، خطوط ۲۱۱–۲۲۳](../vendor/laravel/framework/src/Illuminate/Database/Schema/Grammars/SQLiteGrammar.php#L211)، [SQLiteProcessor، خطوط ۸۳–۹۷](../vendor/laravel/framework/src/Illuminate/Database/Query/Processors/SQLiteProcessor.php#L83)

| سناریوی فرضی | واکنش guard |
|---|---|
| `legacy_ticket_attachments.ticket_id` به `other_db.legacy_tickets.id` با نام جدول درست وصل باشد. | در MariaDB شِمای هدف باید دقیقاً `SELECT DATABASE()` از write connection باشد. C و D مقصد را رد می‌کنند. اسم `main` یا null جای پایگاه جاری را نمی‌گیرد. |
| `legacy_ticket_attachments.ticket_id` به جدول محلی درست با `ON UPDATE CASCADE` یا `SET NULL` وصل باشد. | C و D آن را رد می‌کنند. در SQLite از B انتظار `NO ACTION` چون clause غایب بوده و در MariaDB انتظار `RESTRICT` وجود دارد. |
| `tickets.submission_id` در شِمای فعال با `ON UPDATE NO ACTION` یا `CASCADE` تعریف شود. | D در ساخت، `RESTRICT` صریح می‌نویسد و هنگام rollback همان مقدار را می‌خواهد. در SQLite متن CREATE هم باید مطابق باشد. MariaDB می‌تواند از نظر اثر `NO ACTION` را مترادف بداند، اما کد فقط نمایش مورد انتظار `restrict` را مقایسه می‌کند. رفتار بازتاب در موتور موضوع آزمون است. |
| ترتیب ستون کلید زوجی عوض شود یا کلیدی تکراری جاگذاری شود. | D آرایهٔ کامل را با ترتیب مقایسه می‌کند. خواندن یک expectation مصرف‌شده یا نبود یکی از زوج‌ها متوقف می‌شود. |

**اختلافی که حل نشده است** اگر در MariaDB روی A/B، یک FK درست از نظر ستون، مقصد، index شکل‌دار و action، با نام صریح دیگری بازتعریف شده باشد، C نام را بررسی نمی‌کند. پس از rename موفق ممکن است D در `assertLegacyPair()` همان FK را به دلیل نبود نام تاریخی رد کند. نمونهٔ فرضی `legacy_attach_reference` به جای `ticket_attachments_ticket_id_foreign` است. C می‌تواند شکل صحیح آن را قبول کند و D هنوز شِما را نیمه‌گذار ببیند. معیار مشترک یا کنترل نام‌های لازم در C پیش از rename این شکاف را می‌بندد. در SQLite این اختلاف نام وجود ندارد، اما C برای legacy فقط metadata PRAGMA می‌خواند و واقعاً `DEFERRABLE INITIALLY DEFERRED` را از تعریف تاریخی immediate تشخیص نمی‌دهد. بازسازی دستی B با همان CASCADE و update غایب ولی deferrable از این مقایسه می‌گذرد. بررسی CREATE تاریخی یا تعیین صریح موارد مجاز لازم است اگر هدف، هم‌ارزی زمانی قید هم باشد. [C، خطوط ۱۹۹–۲۱۳ و ۲۵۳–۲۹۱](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L199)، [D، خطوط ۱۲۱–۱۳۷ و ۱۹۶–۲۳۴](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L121)، [قید deferred در SQLite](https://www.sqlite.org/foreignkeys.html#fk_deferred)

## ماتریس FK و سازگاری روابط

تمام FKهای D در `createStatements()` صریحاً `ON UPDATE RESTRICT` دارند. در جدول، `C/R/N` به ترتیب CASCADE، RESTRICT و SET NULL هستند. `R/NA` در UPDATE یعنی MariaDB پیش‌فرض RESTRICT و SQLite پیش‌فرض NO ACTION. خط‌های D به تعریف هر قید در همان فایل اشاره دارند. [تولید FK در D، خطوط ۲۶۱–۲۶۵](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L261)

| فرزند و ستون | والد و ستون | DELETE | UPDATE | ارزیابی |
|---|---|---|---|---|
| `[legacy_]tickets.user_id` | `users.id` | C | R/NA | A خط ۱۷. با حذف User ردیف قدیمی و سپس پیوست حذف می‌شوند. مسیر فایل خارج از FK است. |
| `[legacy_]tickets.service_id` | `services.id` | R | R/NA | A خط ۱۸. حتی جدول آرشیویِ دارای داده، حذف فیزیکی Service را محدود می‌کند. |
| `[legacy_]ticket_attachments.ticket_id` | `[legacy_]tickets.id` | C | R/NA | B خط ۱۶ و C خطوط ۲۰۷–۲۱۳. FK فقط هم‌نام قدیمی و پس از rename، والد legacy را هدف دارد. |
| `service_submissions.user_id` | `users.id` | C | R/NA | `2026_12_13_000006` خط ۱۹. ابتدای زنجیرهٔ مالکیت v1 |
| `service_submissions.service_id` | `services.id` | R | R/NA | `000006` خط ۱۵. نگهداری Service مرجع |
| `service_submissions.form_version_id` | `service_form_versions.id` | R | R/NA | `000006` خط ۲۰. FK مستقل از `service_id` و تضمین تعلق version به همان Service در خود قید نیست. |
| `service_form_versions.service_id` | `services.id` | C | R/NA | `000004` خط ۱۵. جلوگیری ServiceSubmission از حذف نسخهٔ مرجع برقرار است. |
| `service_form_fields.form_version_id` | `service_form_versions.id` | C | R/NA | `000005` خط ۱۵. آیتم اصلاح می‌تواند حذف Field مرجع را محدود کند. |
| `service_delivery_options.service_id` | `services.id` | C | R | D خط ۳۲۸. گزینهٔ فعلی مستقل از روش ذخیره‌شدهٔ تیکت است. |
| `tickets.submission_id` | `service_submissions.id` | C | R | D خط ۳۶۱. unique حداکثر یک تیکت برای هر submission. |
| `ticket_events.ticket_id` | `tickets.id` | C | R | D خط ۳۹۲. رخداد متعلق به تیکت |
| `ticket_events.actor_id` | `users.id` | N | R | D خط ۳۹۳. actor nullable و رخداد می‌تواند بماند. |
| `ticket_messages.ticket_id` | `tickets.id` | C | R | D خط ۴۲۲. در حذف، تداخل با RESTRICT پاسخ و فایل را مدیریت کنید. |
| `ticket_messages.sender_id` | `users.id` | R | R | D خط ۴۲۳. ارجاع پیام پروندهٔ دیگر می‌تواند حذف کاربر را مسدود کند. |
| `ticket_messages(ticket_id,reply_to_id)` | `ticket_messages(ticket_id,id)` | R | R | D خط ۴۲۴. UNIQUE زوج والد و index زوج فرزند برقرار. پاسخ غیر null نمی‌تواند از تیکت دیگر باشد. |
| `ticket_correction_requests.ticket_id` | `tickets.id` | C | R | D خط ۴۴۵. درخواست اصلاح زیر تیکت |
| `ticket_correction_requests.requested_by` | `users.id` | R | R | D خط ۴۴۶. هویت صادرکننده حفظ می‌شود. |
| `ticket_correction_items.request_id` | `ticket_correction_requests.id` | C | R | D خط ۴۶۷. UNIQUE این request با field از تکرار آیتم جلوگیری می‌کند. |
| `ticket_correction_items.field_id` | `service_form_fields.id` | R | R | D خط ۴۶۸. وجود Field تضمین می‌شود. نسخهٔ فرم با تیکت مقایسه نمی‌شود. |
| `ticket_correction_grants.request_id` | `ticket_correction_requests.id` | C | R | D خط ۴۸۸. زوج UNIQUE `request_id,id` مقصد FK دور اصلاح است. |
| `ticket_correction_grants.granted_by` | `users.id` | R | R | D خط ۴۸۹. هویت صادرکنندهٔ مجوز حفظ می‌شود. |
| `ticket_correction_rounds.request_id` | `ticket_correction_requests.id` | C | R | D خط ۵۱۰. حتی بدون grant درخواست لازم است. کلید retry در محدودهٔ request یکتاست. |
| `ticket_correction_rounds(request_id,grant_id)` | `ticket_correction_grants(request_id,id)` | R | R | D خط ۵۱۱. grant غیر null باید برای همان request باشد و UNIQUE تک‌ستونی از مصرف دوم جلوگیری می‌کند. |
| `ticket_correction_values.round_id` | `ticket_correction_rounds.id` | C | R | D خط ۵۳۶. مقدار با دور حذف می‌شود، مشروط به بررسی فایل. |
| `ticket_correction_values.item_id` | `ticket_correction_items.id` | R | R | D خط ۵۳۷. item از درخواست دیگر می‌تواند با دور فعلی پیوند بخورد. |
| `ticket_correction_values.reviewed_by` | `users.id` | N | R | D خط ۵۳۸. نتیجهٔ بررسی می‌تواند بدون reviewer بماند. |
| `ticket_results.ticket_id` | `tickets.id` | C | R | D خط ۵۵۸. UNIQUE تیکت و شمارهٔ نسخه و CHECK نسخهٔ مثبت |
| `ticket_results.published_by` | `users.id` | R | R | D خط ۵۵۹. هویت منتشرکننده لازم است. |
| `ticket_files.message_id` | `ticket_messages.id` | R | R | D خط ۵۸۹. باید ابتدا metadata فایل مدیریت شود. |
| `ticket_files.correction_value_id` | `ticket_correction_values.id` | R | R | D خط ۵۹۰. همان ترتیب |
| `ticket_files.result_id` | `ticket_results.id` | R | R | D خط ۵۹۱. همان ترتیب |

[والدهای فعلی submissions](../database/migrations/2026_12_13_000006_create_service_submissions_table.php#L12)، [والدهای فرم](../database/migrations/2026_12_13_000004_create_service_form_versions_table.php#L12)، [جدول Field](../database/migrations/2026_12_13_000005_create_service_form_fields_table.php#L12)، [همهٔ تعریف‌های D](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L309)

**سازگاری نوع و ترتیب** D برای تمام FKهای عددی در MariaDB `BIGINT UNSIGNED` و در SQLite `INTEGER` می‌سازد. این با `id()/foreignId()` والدهای همین تاریخچه سازگار است. والدهای مرکب پیام و grant کلید UNIQUE با همان ترتیب دارند. در SQLite UNIQUEهای لازم روی جدول پیام و grant با CREATE INDEXهای مستقل جلوتر از ایجاد جدول‌های وابستهٔ بعدی ساخته می‌شوند. برای self-FK پیام، SQLite تعریف FK را در CREATE می‌پذیرد و UNIQUE زوج والد قبل از فعال شدن عملیات داده در همان تراکنش ایجاد می‌شود. D ایندکس فرزند مورد نیاز MariaDB را صریح می‌سازد. صحت رفتار واقعی در هر دو موتور، به‌خصوص روی نصب‌های با drift، هنوز نتیجهٔ آزمایش ندارد.

**مرز تضمین برنامه** نمونهٔ فرضی، `item_id` از request تیکت ۲ و `round_id` از request تیکت ۱ است. هر دو FK جدا به والد معتبر می‌رسند و زوج هم می‌تواند یکتا باشد. در نتیجه DB این اتصال میان درخواست و تیکت را رد نمی‌کند. همین موضوع برای `field_id` از version دیگری برقرار است. طبق طرح قبلی، این دو بررسی به برنامه سپرده شده‌اند. تا validator و transaction مربوط نوشته و آزموده نشوند می‌توان ردیف نامعتبر ساخت. اگر مسیر نوشتن خارج از برنامه مجاز باشد، لازم است مرز تضمین یا تغییر ساختار جدا تصویب شود.

FK مرکب پاسخ و grant دو اتصال بین‌تیکتی خاص را مسدود می‌کند. به‌تنهایی نقش فرستنده، امکان پاسخ به خود، حداکثر یک reply از نوع کاربر، قرار داشتن field در فرم اصلی، مجوز نویسندهٔ فایل، وضعیت grant، تعداد تیکت باز برای یک کاربر/سرویس یا وجود تیکت برای هر ارسال را تضمین نمی‌کند. برخی مثل unique `reply_to_id` فقط شمار پاسخ به یک مرجع را کنترل می‌کنند. CHECK فایل یک والد از سه نوع را لازم می‌کند و وجود بایت یا خصوصی بودن دیسک را بررسی نمی‌کند. شمارش اشتباه parent یا path تکراری در مسیر عادی قابل ردِ دیتابیسی است. [D، پیام‌ها ۴۰۰–۴۲۵](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L400)، [D، دور و value ۴۹۲–۵۳۹](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L492)، [D، فایل‌ها ۵۶۶–۵۹۷](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L566)

**مرز حذف حساب و Service** زنجیرهٔ کاربر، submission، ticket و فرزندها هرجا شرط RESTRICT فایل یا آیتم/دور/پاسخ برقرار باشد می‌تواند شکست بخورد. صرف CASCADE روی parent تضمین حذف کامل قابل‌کنترل نیست. پیش از حذف سیاست‌دار، فایل باید برای پاک‌سازیِ پایدار بعد از commit ثبت شود، سپس ارجاع metadata فایل، replyها، valueها و roundهای وابسته با ترتیب صریح برداشته شوند. FK هویتی RESTRICT در پروندهٔ شخص دیگر هم نیازمند تصمیم است. تیکت/پیوست legacy با حذف کاربر می‌تواند به خاطر FK قدیمی پاک شود، حتی اگر قصد نگهداری پرونده را داشته باشیم. Service soft delete می‌تواند سوابق را نگه دارد. حذف سخت در حضور `legacy_tickets` یا submission مرجع RESTRICT می‌شود. رفتار پرداخت و نگهداشت policy است و از این FKها حاصل نمی‌شود.

## یافته‌های اولویت‌دار و کوچک‌ترین اقدام پیشنهادی

هر سطر به یک مسیر قابل خواندن در مخزن تکیه دارد. شدت به اثر هنگام آزمون یا انتشار مربوط است. «فرضی» یعنی دادهٔ نمونهٔ تشخیصی و «نیازمند اجرا» یعنی نتیجهٔ PHP/SQL از روی محیط واقعی تأیید نشده است.

| شدت و یافته | محل دقیق | شرط و پیامد | کمترین اصلاح یا پیش‌نیاز پیشنهادی |
|---|---|---|---|
| **زیاد — cutover با کد موجود ناسازگار است** | [D، خطوط ۳۳۵–۳۶۲](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L335)، [TicketController، خطوط ۳۴–۷۵ و ۹۱–۱۱۲](../app/Http/Controllers/Api/TicketController.php#L34)، [UserAccountDeleter، خطوط ۱۲–۲۹](../app/Services/UserAccountDeleter.php#L12) | با C میان‌مرحلهٔ بدون نام `tickets` و با D جابه‌جایی schema زیر همان نام. نوشتن user/service/status قدیمی در تیکت و eager load وابسته به `tickets.user_id` ناسازگار می‌شود. worker قدیمی می‌تواند ID را در فضای جدید بازیابی کند. fixtureهای حذف کاربر هم قدیمی‌اند. | آزمون schema را مستقل نگه دارید. قبل از اجرای مشترک برنامه، cutover هماهنگ مسیرها، مدل‌ها، حذف حساب، fixtureها و توقف/تعیین تکلیف صف را آماده کنید. |
| **زیاد — پیش‌بررسی legacy در rollback D از C ضعیف‌تر است** | [D، خطوط ۵۷–۸۵ و ۱۲۱–۱۳۷](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L57)، [C، خطوط ۱۶۸–۲۵۱](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L168) | فرضی: حذف ایندکس یکتای legacy. D شکل کامل جفت را نمی‌سنجد و C بعد از DROPهای D می‌تواند توقف کند. مرحلهٔ بازگشت کامل به نام‌های قدیم به شکست می‌رسد. | قبل از اولین DROP، guardهای شکل و وابستگی مورد نیاز بازگشت C را در preflight معادل اعمال کنید. بررسی بدون اجرای rename باشد. |
| **زیاد — نام FK در C و D معیار مشترک ندارد** | [C، خطوط ۲۵۳–۲۹۱](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L253)، [D، خطوط ۱۲۱–۱۳۷ و ۱۹۶–۲۳۴](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L121) | فرضی روی MariaDB: FK legacy معتبر با نام دستی متفاوت. C می‌تواند rename را انجام دهد. D نام را نمی‌پذیرد و مرحلهٔ ارتقا متوقف می‌شود. | انتخاب یک معیار برای هر دو. اگر نام تاریخی شرط است آن را در C قبل از rename لازم کنید. |
| **زیاد در مسیر حذف — rollback batch می‌تواند دادهٔ legacy را هم حذف کند** | [A، خطوط ۳۱–۳۴](../database/migrations/2026_11_01_103238_create_tickets_table.php#L31)، [B، خطوط ۲۶–۲۹](../database/migrations/2026_11_01_103244_create_ticket_attachments_table.php#L26)، [Migrator، خطوط ۲۹۷–۳۴۵](../vendor/laravel/framework/src/Illuminate/Database/Migrations/Migrator.php#L297) | اگر A/B/C/D در batch مشترک باشند و پس از D/C جفت قدیمی دارای ردیف باشد، اجرای عادی batch به DROP تاریخی می‌رسد. file path از DB حذف می‌شود و فایل باقی می‌ماند. | runbook بازگشت v1 را محدود به D/C کنید و داده‌دار بودن legacy را پیش از rollback گسترده در نظر بگیرید. فایل‌های تاریخی را در این اصلاح حذف نکنید. |
| **متوسط — tokenizer SQLite تغییر معنادار CHECK را یکسان می‌بیند** | [D، خطوط ۵۹۳–۵۹۵، ۶۰۴–۶۱۲ و ۷۹۵–۸۱۱](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L795) | فرضی و با DQS روشن، `= "1"` به جای `= 1` شرط یک‌والدی را تغییر می‌دهد. مدل ایستای tokenizer آن را پوشش نمی‌دهد. | تمایز نوع token یا مقایسهٔ محافظه‌کارانهٔ SQL خود D و نمونهٔ رگرسیون. |
| **متوسط — بررسی وابستگی پیش از rename در C محدودتر از D است** | [C، خطوط ۲۹۴–۳۴۳](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L294)، [D، خطوط ۹۲۳–۱۰۰۰](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L923) | فرضی، view در شِمای دیگر MariaDB که `customer_note` را از جدول قدیمی می‌خواند یا trigger روی جدول دیگری که تیکت قدیمی را می‌خواند. C view را به پایگاه جاری و trigger را به مالک جدول legacy محدود می‌کند. وابستگی متنی می‌تواند پس از reuse نام خراب شود. | پوشش metadata و پیش‌شرط visibility را قبل از rename با D هم‌راستا کنید. وابستگی‌های خارجی را در rehearsal نشان دهید. |
| **متوسط — parser و metadata MariaDB هنوز روی خروجی خود up احراز نشده‌اند** | [D، خطوط ۶۶۷–۷۹۳ و ۸۱۳–۸۹۰](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L667) | نیازمند اجرا. normalization محدود یا grant مؤثر از role می‌تواند metadata معتبر را رد کند. قالب CHECK، نام JSON CHECK، SHOW INDEX و CREATE_OPTIONS باید روی 10.4.32 مقایسه شوند. | round trip خالی در 10.4.32 و ثبت خروجی‌های غیرحساس metadata. اصلاح محدود به تفاوت مستند موتور. |
| **کم در محیط فعلی — حداقل اعلامی SQLite با استفاده از کاتالوگ جدید هم‌خوان نیست** | [C، خطوط ۷۵–۸۲ و ۱۴۱–۱۴۷](../database/migrations/2026_12_22_000001_preserve_legacy_ticket_tables.php#L75)، [D، خطوط ۱۴۰–۱۸۹](../database/migrations/2026_12_22_000002_create_tickets_v1_schema.php#L140) | SQLite پیش از `3.33` می‌تواند از guard نسخهٔ `3.26` عبور کند ولی نام `sqlite_schema` را نشناسد. محیط محلی گزارش‌شده جدیدتر است. | حداقل عملی را هماهنگ کنید یا نام سازگارتر کاتالوگ را به‌طور یکسان در C، D و تعامل با Laravel بررسی کنید. [سابقهٔ alias در SQLite](https://sqlite.org/forum/info/f1c365ec6f60bb8a) |

## آمادگی و برنامهٔ آزمون آینده

**آماده برای اجرای تشخیصیِ کنترل‌شده در محیط جداگانه، با فرض داشتن مجوز بعدی.** این وضعیت، پذیرش شِما برای دادهٔ واقعی یا تأیید rollback کامل نیست. blockerهای پذیرش عبارت‌اند از تطبیق preflight جفت legacy و نام FK بین C/D، اطمینان از صحت مقایسهٔ CHECK و metadata روی هر دو موتور و cutover جداگانهٔ کد و حذف حساب. تا زمانی که مسیر وابستگی‌های درخواست/آیتم/نسخه، فایل و حذف حساب پیاده نشده، FKها فقط زیرمجموعه‌ای از قواعد محصول را enforce می‌کنند.

| آزمون پیشنهادی | معیار پذیرش آینده |
|---|---|
| SQLite، ساخت از صفر و رفت‌وبرگشت خالی | A و B و migrationهای میانی سپس C و D. دقیقاً ۱۱ جدول v1، FK قدیمی به legacy، id قدیمی و جدید مستقل و بازگشت D/C با snapshot برابر. `PRAGMA foreign_keys` و CHECK روشن باقی بمانند. |
| SQLite، آزمون‌های رد | حذف عمدی A/B از فهرست تشخیصی، برخورد نام بین دو مرحله، نام بدون underscore، جدولی خالی با FK به جدول انتهای DROP، view و trigger temp، CHECK تغییر‌یافته و تست مرز `NO ACTION/RESTRICT`. در همهٔ خطاهای قابل تشخیص، تعداد DROP پیش از توقف صفر باشد. |
| MariaDB 10.4.32، ارتقای خالی و legacy نمونه | دفتر تاریخچهٔ مصنوعی A/B، legacy دارای مسیر ساختگی نتیجه و پیوست. مشاهدهٔ نام FK پس از rename، CHECKهای JSON و CASE، نوع/پیش‌فرض، index و collation. بازگشت D/C و بررسی نبود backfill یا تغییر مسیر فایل. |
| MariaDB، شکست و metadata | FK خارجی در شِمای قابل مشاهده، نام FK متفاوت در legacy، constraint ناخواسته یا view/trigger بیرونی، خطای میانی DDL و grant محدود. rollback پیش از اولین DROP در حالت mismatch و راه بازیابی مرحلهٔ نیمه‌کاره مستند شود. |
| هر دو موتور، مرز کد و رابطه | مصرف‌کنندهٔ قدیمی کنترل‌شده، پیوند پیام/مجوز بین دو تیکت، round/item از دو درخواست، فیلد نسخهٔ دیگر، فایل بی‌والد/دووالد و حذف کاربر دارای ارجاع restrict. قواعدی که در برنامه لازم‌اند جداگانه assert شوند. بازگشت یک migration با بازگشتِ batch مشترک جدا آزموده شود. |

### کنترل‌های انجام‌شده

هر چهار فایل از `php -l` با PHP `8.4.28` عبور کردند. source کامل، ترتیب migrationها، مصرف‌کننده‌ها، و مسیرهای local vendor مربوط به schema و rollback بررسی شدند. مثال‌های predicate پیشوند، تعداد ۲۳ FK فعال D و تفاوت یا همسانی دو CHECK نمونه با مقایسهٔ مستقل متن ارزیابی شدند. هیچ اتصال به DB، SQL، Artisan، `up/down`، migration یا DB test اجرا نشد. تنها تغییر این بازبینی گزارش حاضر است. وضعیت پیشین Git، از جمله دو migration فعال untracked، گزارش قبلی و حذف از قبل موجود، حفظ شد.
