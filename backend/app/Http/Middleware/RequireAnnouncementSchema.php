<?php

namespace App\Http\Middleware;

use App\Models\Announcement;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

final class RequireAnnouncementSchema
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(Schema::hasColumn('announcements', 'sort_order')
            && ! Schema::hasColumn('announcements', 'is_active'), 503, 'مدیریت تابلو به شِمای جدید اطلاعیه‌ها نیاز دارد.');

        // PUT validates a form request before it enters the controller. Preserve 404 precedence.
        if ($request->isMethod('PUT') && $request->route('id') !== null) {
            abort_unless(Announcement::query()->useWritePdo()->whereKey($request->route('id'))->exists(), 404);
        }

        return $next($request);
    }
}
