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
