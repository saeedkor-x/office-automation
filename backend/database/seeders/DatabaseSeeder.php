<?php

namespace Database\Seeders;

use App\Models\Announcement;
use App\Models\Category;
use App\Models\User;
use App\Services\ServiceCatalogManager;
use App\Services\Tickets\DeliveryOptions;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(ServiceCatalogManager $catalog, DeliveryOptions $delivery): void
    {
        // ادمین باید فقط از طریق دستور php artisan app:create-admin ساخته شود.
        // ساخت یک مشتری تستی
        User::create([
            'name' => 'مشتری نمونه',
            'phone' => '09350000000',
            'password' => '12345678', // به خاطر casts در مدل User، خودکار هش می‌شود
        ]);

        // ۳. ثبت دو خدمت پرکاربرد پیشخوان
        $category = Category::create(['title' => 'خدمات پیشخوان', 'is_active' => true]);
        $fields = [[
            'key' => 'applicant_name',
            'label' => 'نام و نام خانوادگی متقاضی',
            'type' => 'text',
            'is_required' => true,
        ]];

        $sejamService = $catalog->create([
            'category_ids' => [$category->id],
            'title' => 'ثبت‌نام و احراز هویت سجام',
            'description' => 'ثبت‌نام کامل در سامانه سجام و دریافت کد بورسی بدون نیاز به مراجعه حضوری.',
            'required_docs' => ['تصویر روی کارت ملی', 'صفحه اول شناسنامه', 'شماره شبای بانکی'], // خودکار به JSON تبدیل می‌شود
            'price' => 150000,
            'is_active' => true,
        ], $fields, null);

        $carService = $catalog->create([
            'category_ids' => [$category->id],
            'title' => 'ثبت‌نام خودرو (ایران‌خودرو و سایپا)',
            'description' => 'وکالتی کردن حساب و ثبت درخواست در طرح‌های فروش فوق‌العاده و پیش‌فروش خودرو.',
            'required_docs' => ['تصویر کارت ملی', 'تصویر گواهینامه رانندگی'],
            'price' => 200000,
            'is_active' => true,
        ], $fields, null);
        $delivery->replace($carService, ['online']);
        $delivery->replace($sejamService, []);

        Announcement::create([
            'title' => 'ساعت پاسخ‌گویی دفتر',
            'content' => 'برای پیگیری درخواست خود در ساعت کاری با دفتر تماس بگیرید.',
            'sort_order' => 1,
        ]);
        Announcement::create([
            'title' => 'مدارک ثبت‌نام خودرو',
            'content' => 'پیش از ثبت درخواست خودرو، مدارک مورد نیاز خدمت را بررسی کنید.',
            'service_id' => $carService->id,
            'sort_order' => 2,
        ]);
        Announcement::create([
            'title' => 'راهنمای احراز هویت سجام',
            'content' => 'برای آشنایی با مدارک احراز هویت، توضیحات خدمت سجام را بخوانید.',
            'service_id' => $sejamService->id,
            'sort_order' => 3,
        ]);
    }
}
