# وضعیت پیاده‌سازی Tickets v1

شاخهٔ `main`، مبنا `938c518c753c3de69787b299c94b04a3bfc42ab8`. تغییر کاربر در `UpdateServiceStatusRequest.php`، حذف قبلی `docs/services-final-problems` و گزارش مستقل قبلی خارج از این کار هستند.

## وضعیت نهایی

پیاده‌سازی، آزمون و مستندات بک‌اند محلی تکمیل شدند. مجموعهٔ کامل SQLite با **۲۳۰ تست و ۱۸۶۵ assertion**، مجموعهٔ متمرکز آن با **۱۴ تست و ۶۷۰ assertion**، آزمون کاربردی MariaDB با **۱۸ تست و ۳۰۳ assertion** و تست مستقل شِمای MariaDB با **۱ تست و ۱۵۰ assertion** گذشتند. ۹۱ فایل PHP از lint و Pint گذشتند و ۳۴ مسیر تیکت و روش تحویل ثبت شد. نمونهٔ MariaDB آزمایشی متوقف شد.

**کار باقی‌مانده در این دامنه:** هیچ. قرارداد مصرف در [راهنمای API](TICKETS_BACKEND_V1.fa.md) و نگاشت هر ۳۰ حوزه به شواهد، محدودیت‌های عملیاتی و روش بازاجرا در [گزارش تحویل](TICKETS_BACKEND_IMPLEMENTATION_REPORT.fa.md) آمده است. قدم بعد برای مصرف‌کننده، تنظیم روش‌های تحویل خدمات و اتصال کلاینت به قرارداد مستند است.

## سابقهٔ مراحل

| مرحله | وضعیت و شاهد |
|---|---|
| ثبت | یازده migration موجود. ساخت پرونده در تراکنش ارسال فرم، جست‌وجوی تکرار در رویداد خصوصی، قفل مالک و پیکربندی روش تحویل پیاده شد. |
| گردش پرونده | مدل‌ها، enumها، policy، actionهای ثبت، تغییر وضعیت، پیام، نتیجه، پرداخت، درخواست اصلاح، دور و بازبینی در `app/` و مسیرها در `routes/tickets.php`. منابع مشتری و مدیر و کوئری‌های صف و بدهی حاضرند. |
| یکپارچگی | سرویس و request و resource ارسال، روابط User و Service و ServiceSubmission، حذف حساب، fixtureها و job قدیمی تغییر کردند. |
| شواهد فعلی | خط پایه SQLite برابر ۲۱۷ تست با ۴ خطا، ۲ شکست و یک risky بود. سه آزمون جدید HTTP با ۸۹ assertion گذشتند. Services روی MariaDB اختصاصی با ۶ تست و ۹۶ assertion گذشت. |
| در جریان | چهار تست قدیمی به ارسال مجدد روی پروندهٔ باز می‌رسیدند. ترتیب fixture اصلاح شده و اجرای مجدد کل مجموعه در پیش است. |
| قدم بعد | اجرای رقابت با دو پردازه و قفل مشاهده‌شدهٔ InnoDB، تکمیل شواهد حریم خصوصی و خطاهای ذخیره، سپس lint، Pint، مسیرها و مستندات API. |

مرحلهٔ هم‌زمانی به پایان رسید. ۹ رقابت HTTP روی MariaDB و ۶ تست قبلی Services با مجموع ۲۴۸ assertion گذشتند. اجرای SQLite پس از اصلاح fixtureها ۲۲۰ تست و ۱۴۳۱ assertion موفق داشت. قدم بعد پوشش خطاهای ذخیره، رویداد خصوصی، مرزهای زمانی و ماتریس تغییر وضعیت است.

مرحلهٔ بررسی مرزها شامل پاسخ تکراری، لینک نسخهٔ قبلی، rollback فایل خصوصی، اصلاح نسخهٔ تاریخی، حذف دارای وابستگی خارجی و جدول تصمیم نقش/وضعیت تکمیل شد. اجرای متمرکز ثبت‌شده ۱۱ تست و ۶۳۵ assertion داشت. تست شِمای MariaDB جداگانه با ۱۵۰ assertion گذشت. تغییرات نهایی شامل بازیابی ارسالِ کلیددار پس از آرشیو و حفظ دیسک اصلی هنگام پاک‌سازی‌اند. قدم بعد اجرای نهایی دو موتور، Pint و فهرست مسیرها و ثبت قرارداد API است.

قرارداد API و راهنمای فرانت‌اند در TICKETS_BACKEND_V1.fa.md ثبت شد. تا این نقطه اجرای کامل SQLite با ۲۲۸ تست و ۱۸۴۹ assertion، و مجموعهٔ MariaDB با ۱۸ تست و ۲۹۱ assertion موفق بود. فهرست مسیرها ۳۴ مسیر تیکت/روش تحویل داشت و ۹۱ فایل PHP از lint و Pint گذشتند. قدم بعد بازاجرای رسید خواندن گروهی و خطای نوشتن واقعی آداپتور آزمایشی و ثبت شمارش نهایی است.

پس از اجرای نهایی، diff و فایل‌های ثبت‌نشدهٔ تحویل بررسی شدند. هیچ تعارض یا ایراد whitespace در فایل‌های این کار پیدا نشد. اخطار سراسری Git به تغییر مستقل فایل باز IDE مربوط است.

## فایل‌های ایجاد، تغییر و حذف‌شده

مسیرها نسبت به `backend/` هستند.

| پوشه | فایل‌ها |
|---|---|
| `app/Actions/Tickets/Corrections` | `ChangeDeadlineAction.php`، `IssueGrantAction.php`، `OpenCorrectionAction.php`، `ReviewValueAction.php`، `RevokeGrantAction.php`، `SubmitCorrectionRoundAction.php` |
| `app/Actions/Tickets/Lifecycle` | `CreateTicketAction.php`، `TransitionTicketAction.php` |
| `app/Actions/Tickets/Messages` | `SendMessageAction.php` |
| `app/Actions/Tickets/Payments` | `UpdatePaymentStatusAction.php` |
| `app/Actions/Tickets/Results` | `PublishTicketResultAction.php` |
| `app/Enums/Tickets` | `ClosureKind.php`، `Decision.php`، `DeliveryMethod.php`، `EventKind.php`، `ItemState.php`، `TicketStatus.php`، `Visibility.php`، `WaitingParty.php` |
| `app/Exceptions/Tickets` | `TicketConflict.php` |
| `app/Http/Controllers/Api/Admin/Tickets` | `DeliveryOptionsController.php` |
| `app/Http/Controllers/Api` | `ProfileController.php`، `ServiceSubmissionController.php`، `TicketController.php (حذف شد)` |
| `app/Http/Controllers/Api/Tickets` | `CommunicationController.php`، `CorrectionController.php`، `LifecycleController.php`، `TicketController.php` |
| `app/Http/Middleware` | `TicketAccess.php`، `TicketErrorResponse.php` |
| `app/Http/Requests/ServiceSubmission` | `StoreServiceSubmissionRequest.php` |
| `app/Http/Requests/Tickets` | `TicketContentRequest.php` |
| `app/Http/Resources` | `ServiceFormResource.php`، `ServiceSubmissionResource.php` |
| `app/Http/Resources/Tickets` | `AdminTicketResource.php`، `CorrectionResource.php`، `CustomerTicketResource.php`، `TicketFileResource.php` |
| `app/Jobs` | `DeletePrivateFiles.php`، `SendAdminTicketSmsJob.php` |
| `app/Models/Concerns` | `UsesUtcTimestamps.php` |
| `app/Models` | `Service.php`، `ServiceSubmission.php`، `Ticket.php`، `TicketAttachment.php (حذف شد)`، `TicketCorrectionGrant.php`، `TicketCorrectionItem.php`، `TicketCorrectionRequest.php`، `TicketCorrectionRound.php`، `TicketCorrectionValue.php`، `TicketEvent.php`، `TicketFile.php`، `TicketMessage.php`، `TicketResult.php`، `User.php` |
| `app/Policies` | `TicketPolicy.php` |
| `app/Queries/Tickets` | `ApprovedCorrections.php`، `SubmissionReplay.php`، `TicketQueue.php`، `UnpaidTickets.php`، `VisibleTicketFiles.php` |
| `app/Services` | `ServiceSubmissionService.php`، `UserAccountDeleter.php` |
| `app/Services/Tickets` | `DeliveryOptions.php`، `PrivateFiles.php`، `RequestFingerprint.php`، `TicketEligibility.php`، `TicketHistory.php`، `TicketMutation.php`، `TicketStateMachine.php`، `TrackingCode.php`، `WaitingRules.php`، `WeeklyQuota.php` |
| `app/Support` | `ServiceSubmissionValidator.php` |
| `bootstrap` | `app.php` |
| `config` | `tickets.php` |
| `database/factories` | `TicketFactory.php` |
| `docs` | `TICKETS_BACKEND_IMPLEMENTATION_REPORT.fa.md`، `TICKETS_BACKEND_PROGRESS.fa.md`، `TICKETS_BACKEND_V1.fa.md` |
| `routes` | `api.php`، `tickets.php` |
| `tests/Feature/Admin` | `UserManagementTest.php` |
| `tests/Feature` | `ApiTestCase.php` |
| `tests/Feature/Profile` | `ProfileTest.php` |
| `tests/Feature/Services` | `AccountDeletionServiceDataTest.php`، `ServiceFormVersioningTest.php`، `ServiceManagementTest.php`، `ServiceSubmissionTest.php` |
| `tests/Feature/Tickets` | `TicketBoundariesTest.php`، `TicketWorkflowTest.php` |
| `tests/MariaDb` | `MariaDbTestCase.php`، `ServicesMariaDbIntegrationTest.php`، `TicketConcurrencyTest.php`، `worker.php` |
| `tests/Unit/Tickets` | `TicketStateMachineTest.php` |

## اصلاحات بازبینی پیش از ادغام

شاخهٔ `code`، مبنا `6d34f65b6d09680fefd6df22e9a89cfd83b53e1f`. در آغاز، درخت کاری پاک و شمار فایل‌های ثبت‌نشده صفر بود. خط پایه در SQLite برابر ۲۳۰ تست و ۱۸۶۵ assertion و در MariaDB اختصاصی برابر ۱۸ تست و ۳۰۳ assertion بود.

| بند | وضعیت و شاهد | قدم بعد |
|---|---|---|
| ۱ | موفق. تست پذیرش ابتدا روی کلید غایب validation شکست خورد. اکنون از شناسه‌های پاسخ فرم و جزئیات پروندهٔ آرشیوشده استفاده می‌کند و دو فیلد قدیمی را تا پذیرش پیش می‌برد. | بررسی شکل آپلود |
| ۲ | موفق. ریشهٔ multipart نامعتبر پیش از اصلاح 500 داد. اکنون با کلید و بدون کلید 422 می‌دهد و سهمیه برای ارسال صحیح باقی می‌ماند. | پیوندهای صفحه |
| ۳ | موفق. پیوند قبلی فیلتر صفر را از دست می‌داد. رفت و برگشت روی لینک واقعی مدیر، مشتری و گزارش بدهی گذشت. | تثبیت ساعت |
| ۴ | موفق. آغاز سه‌شنبهٔ ثابت و finally برای بازگرداندن ساعت؛ آزمون دوشنبهٔ تهران نیز گذشت. | تعارض پایان |
| ۵ | پاسخ HTTP در هر دو ترتیب موفق. تعارض قبلی وضعیت نهایی نداشت. آزمون دوپردازه‌ای نیز برای کنترل فیلدها و محرمانگی تقویت شد. | اجرای نهایی MariaDB |

مجموع اجرای متمرکز بندهای ۱ تا ۵ و آزمون‌های گردش پرونده ۹ تست و ۲۱۱ assertion بود. مرحلهٔ بعد اندازه‌گیری تاریخچه، بازیابی فایل و رقابت مجوز روی دو آیتم است.

بند ۶ تکمیل شد. در آزمون `TicketHistorySizeTest` با ۲۰ درخواست، ۶۰ دور و ۱۲۰ فایل، نمای کامل ۲۷۹۵۵ بایت با ۱۰ query و نمای خلاصه ۷۳۲۵ بایت با ۷ query بود. نتیجهٔ ۳۰ نسخه ۱۱۲۱۲ بایت و صفحهٔ پنج‌تایی ۳۱۹۷ بایت بود. دسترسی به صفحات قدیمی مدیر و محدودیت نسخهٔ مشتری گذشتند. قدم بعد ثبت اتمی کار پاک‌سازی است.

بند ۷ تکمیل شد. کار رمزگذاری‌شده پیش از commit در جدول jobs همان تراکنش ثبت می‌شود. در تست MariaDB، اتصال دوم تا commit رکورد را ندید؛ پس از قطع شبیه‌سازی‌شدهٔ callback، همان رکورد بازیابی شد و حذف تکراری گذشت. rollback و شکست ثبت صف، فایل و حساب را حفظ کردند. قدم بعد ثبت نتیجهٔ رقابت مجوز است.

بند ۸ تکمیل شد. آزمون ترتیبی HTTP و دو پردازهٔ MariaDB با دو آیتم و دو کلید متفاوت، یک دور موفق و خطای GRANT_UNAVAILABLE را ثبت کردند. بازپخش برنده، شمار دور و رویداد را تغییر نداد و آیتم بازنده قابل اصلاح ماند. مجموعهٔ MariaDB تا اینجا ۲۰ تست و ۳۶۶ assertion موفق داشت و بند ۵ نیز در همان اجرا گذشت. باقی‌مانده، اجرای نهایی مجموعه‌ها، کنترل کیفیت و مستندسازی است.

راستی‌آزمایی نهایی تکمیل شد. مجموعهٔ کامل SQLite با ۲۳۷ آزمون و ۲۰۲۱ گزاره و MariaDB اختصاصی با ۲۰ آزمون و ۳۶۶ گزاره گذشتند. اجرای متمرکز Tickets برابر ۲۱/۸۲۴ و Services/Profile/Admin برابر ۱۳۲/۹۴۱ بود. بررسی نحوی و Pint روی ۲۱ فایل PHP، ثبت دو مسیر GET دورها، ثبت فرمان بازیابی، کنترل diff و بررسی هفت فایل جدید موفق بود. نمونهٔ موقت MariaDB خاموش شد. گزارش نهایی در `TICKETS_BACKEND_REVIEW_FIXES.fa.md` و قرارداد API و بازیابی در `TICKETS_BACKEND_V1.fa.md` ثبت شدند. کار پیاده‌سازی یا آزمون معوقی باقی نماند. قدم بعد بازبینی مالک برای ادغام شاخهٔ `code` است.
