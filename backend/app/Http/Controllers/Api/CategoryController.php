<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Models\Category;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class CategoryController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $categories = Category::query()
            ->active()
            ->withCount([
                'services as services_count' => fn ($query) => $query
                    ->where('services.is_active', true)
                    ->whereNull('services.deleted_at')
                    ->whereHas('categories', fn ($categories) => $categories->where('categories.is_active', true)),
            ])
            ->latest()
            ->get();

        return CategoryResource::collection($categories);
    }

    public function show(Category $category): CategoryResource
    {
        abort_unless($category->is_active, 404);

        $category->load([
            'services' => fn ($query) => $query
                ->where('services.is_active', true)
                ->whereHas('categories', fn ($categories) => $categories->where('categories.is_active', true))
                ->with(['categories' => fn ($categories) => $categories->where('categories.is_active', true)]),
        ]);

        $category->loadCount([
            'services as services_count' => fn ($query) => $query
                ->where('services.is_active', true)
                ->whereNull('services.deleted_at')
                ->whereHas('categories', fn ($categories) => $categories->where('categories.is_active', true)),
        ]);

        return new CategoryResource($category);
    }
}
