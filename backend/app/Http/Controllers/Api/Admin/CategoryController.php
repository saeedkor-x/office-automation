<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Category\StoreCategoryRequest;
use App\Http\Requests\Category\UpdateCategoryRequest;
use App\Http\Requests\Category\UpdateCategoryStatusRequest;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

final class CategoryController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $categories = Category::query()
            ->withCount([
                // The admin count includes archived services so deletion safety
                // is visible before the admin attempts it.
                'services as services_count' => fn ($query) => $query->withTrashed(),
            ])
            ->latest()
            ->paginate(15);

        return CategoryResource::collection($categories);
    }

    public function store(StoreCategoryRequest $request): JsonResponse
    {
        $category = Category::create($request->validated());

        // is_active has a database default, so Eloquent does not have the
        // persisted value on a freshly created model when the client omitted
        // it. Reload before serializing so the response matches the database.
        $category->refresh();

        return (new CategoryResource($category))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Category $category): CategoryResource
    {
        $category->loadCount([
            'services as services_count' => fn ($query) => $query->withTrashed(),
        ]);

        return new CategoryResource($category);
    }

    public function update(UpdateCategoryRequest $request, Category $category): CategoryResource
    {
        $category->update($request->validated());

        return new CategoryResource($category->fresh());
    }

    public function updateStatus(
        UpdateCategoryStatusRequest $request,
        Category $category,
    ): CategoryResource {
        $category->update(['is_active' => (bool) $request->validated('is_active')]);

        return new CategoryResource($category->fresh());
    }

    public function destroy(Category $category): JsonResponse
    {
        // Removing a category that still classifies a service (including an
        // archived service) would silently lose catalog history. Deleting the
        // category itself never deletes services or submissions. Lock the row
        // and re-check inside a transaction so a service cannot be linked
        // between the guard check and the delete.
        DB::transaction(function () use ($category): void {
            $lockedCategory = Category::query()
                ->whereKey($category->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedCategory->services()->withTrashed()->exists()) {
                abort(409, 'This category is still used by one or more services.');
            }

            $lockedCategory->delete();
        });

        return response()->json([
            'message' => 'Category deleted.',
        ]);
    }
}
