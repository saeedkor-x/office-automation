<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Announcement\ReorderAnnouncementRequest;
use App\Http\Requests\Announcement\WriteAnnouncementRequest;
use App\Http\Resources\AdminAnnouncementResource;
use App\Models\Announcement;
use App\Services\AnnouncementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AnnouncementController extends Controller
{
    public function __construct(private readonly AnnouncementService $board) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['sort' => 'sometimes|in:board,published_desc', 'q' => 'nullable|string|max:100']);

        return response()->json(['data' => AdminAnnouncementResource::collection($this->board->listing($filters))]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => new AdminAnnouncementResource(Announcement::findOrFail($id))]);
    }

    public function store(WriteAnnouncementRequest $request): JsonResponse
    {
        return response()->json(['data' => new AdminAnnouncementResource($this->board->save($request->validated()))], 201);
    }

    public function update(WriteAnnouncementRequest $request, string $id): JsonResponse
    {
        return response()->json(['data' => new AdminAnnouncementResource($this->board->save($request->validated(), $id))]);
    }

    public function reorder(ReorderAnnouncementRequest $request): JsonResponse
    {
        return response()->json(['data' => AdminAnnouncementResource::collection(
            $this->board->reorder($request->validated('announcement_ids'))
        )]);
    }

    public function destroy(string $id): Response
    {
        $this->board->delete($id);

        return response()->noContent();
    }
}
