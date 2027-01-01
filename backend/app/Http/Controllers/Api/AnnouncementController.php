<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class AnnouncementController extends Controller
{
    public function index()
    {
        $query = Announcement::with('service:id,title,price');
        if (Schema::hasColumn('announcements', 'is_active')) {
            $query->withCasts(['is_active' => 'boolean'])->where('is_active', true)->latest();
        } else {
            $query->orderBy('sort_order')->orderBy('id');
        }

        return response()->json($query->get());
    }

    // ثبت اطلاعیه یا خبر جدید توسط ادمین
    public function store(Request $request)
    {
        $this->requireCurrentSchema();
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:100'],
            'content' => ['required', 'string'],
            'service_id' => ['nullable', 'exists:services,id'],
            'is_active' => ['prohibited'],
        ]);

        $nextOrder = (int) Announcement::max('sort_order') + 1;
        abort_if($nextOrder > 255, 409, 'جایگاه بعدی در محدودهٔ ستون ترتیب نیست.');
        $announcement = Announcement::create($validated + ['sort_order' => $nextOrder]);

        return response()->json([
            'message' => 'اطلاعیه جدید با موفقیت منتشر شد.',
            'announcement' => $announcement->load('service:id,title,price'),
        ], 201);
    }

    // ویرایش اطلاعیه توسط ادمین
    public function update(Request $request, Announcement $announcement)
    {
        $this->requireCurrentSchema();
        $validated = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:100'],
            'content' => ['sometimes', 'required', 'string'],
            'service_id' => ['nullable', 'exists:services,id'],
            'is_active' => ['prohibited'],
        ]);

        $announcement->update($validated);

        return response()->json([
            'message' => 'اطلاعیه بروزرسانی شد.',
            'announcement' => $announcement->load('service:id,title,price'),
        ]);
    }

    // حذف اطلاعیه توسط ادمین
    public function destroy(Announcement $announcement)
    {
        $this->requireCurrentSchema();
        $announcement->delete();

        return response()->json([
            'message' => 'اطلاعیه حذف شد.',
        ]);
    }

    private function requireCurrentSchema(): void
    {
        abort_if(Schema::hasColumn('announcements', 'is_active'), 503, 'ایجاد، ویرایش و حذف اطلاعیه به شِمای جدید نیاز دارد.');
    }
}
