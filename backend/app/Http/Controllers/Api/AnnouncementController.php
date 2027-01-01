<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Schema;

class AnnouncementController extends Controller
{
    public function index(): JsonResponse
    {
        $query = Announcement::with('service:id,title,price');
        if (Schema::hasColumn('announcements', 'is_active')) {
            return response()->json($query->withCasts(['is_active' => 'boolean'])->where('is_active', true)->latest()->get());
        }

        $board = $query->orderBy('sort_order')->orderBy('id')->get();

        return response()->json($board->count() >= config('announcements.min_count') ? $board : []);
    }
}
