<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Admin\AnnouncementController as AdminAnnouncementController;
use App\Http\Controllers\Api\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Api\Admin\ServiceController as AdminServiceController;
use App\Http\Controllers\Api\Admin\ServiceFieldController as AdminServiceFieldController;
use App\Http\Controllers\Api\Admin\ServiceSubmissionController as AdminServiceSubmissionController;
use App\Http\Controllers\Api\Admin\UserController as AdminUserController;
use App\Http\Controllers\Api\AnnouncementController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\MyServiceSubmissionController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\ServiceFormController;
use App\Http\Controllers\Api\ServiceSubmissionController;
use App\Http\Controllers\Api\ServiceSubmissionFileController;
use App\Http\Middleware\RequireAnnouncementSchema;
use Illuminate\Support\Facades\Route;

// Public catalog
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/categories/{category}', [CategoryController::class, 'show']);
Route::get('/services', [ServiceController::class, 'index']);
Route::get('/services/{service}/form', [ServiceFormController::class, 'show']);
Route::get('/services/{service}', [ServiceController::class, 'show']);
Route::get('/announcements', [AnnouncementController::class, 'index']);

// Public authentication
Route::post('/register', [AuthController::class, 'register'])
    ->middleware('throttle:registration');
Route::post('/login', [AuthController::class, 'login']);

// Authenticated routes. The active middleware blocks deactivated accounts
// even if an old session somehow survived server-side invalidation.
Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::patch('/profile/name', [ProfileController::class, 'updateName']);
    Route::patch('/profile/phone', [ProfileController::class, 'updatePhone']);
    Route::put('/profile/password', [ProfileController::class, 'changePassword']);
    Route::delete('/profile', [ProfileController::class, 'destroy']);

    // Service form submissions
    Route::post('/services/{service}/submissions', [ServiceSubmissionController::class, 'store'])
        ->withTrashed()->middleware('throttle:service-submissions');
    Route::get('/me/service-submissions', [MyServiceSubmissionController::class, 'index']);
    Route::get('/me/service-submissions/{submission}', [MyServiceSubmissionController::class, 'show']);
    Route::get('/me/service-submissions/{submission}/files/{file}', [ServiceSubmissionFileController::class, 'download'])
        ->name('service-submissions.files.download');

    // Admin catalog, form builder, submissions, and user management.
    Route::prefix('admin')->middleware('admin')->group(function (): void {
        Route::prefix('announcements')->middleware(RequireAnnouncementSchema::class)->group(function (): void {
            Route::get('/', [AdminAnnouncementController::class, 'index']);
            Route::post('/', [AdminAnnouncementController::class, 'store']);
            Route::put('/reorder', [AdminAnnouncementController::class, 'reorder']);
            Route::get('/{id}', [AdminAnnouncementController::class, 'show'])->whereNumber('id');
            Route::put('/{id}', [AdminAnnouncementController::class, 'update'])->whereNumber('id');
            Route::delete('/{id}', [AdminAnnouncementController::class, 'destroy'])->whereNumber('id');
        });

        // Categories
        Route::get('/categories', [AdminCategoryController::class, 'index']);
        Route::post('/categories', [AdminCategoryController::class, 'store']);
        Route::get('/categories/{category}', [AdminCategoryController::class, 'show']);
        Route::put('/categories/{category}', [AdminCategoryController::class, 'update']);
        Route::patch('/categories/{category}', [AdminCategoryController::class, 'update']);
        Route::patch('/categories/{category}/status', [AdminCategoryController::class, 'updateStatus']);
        Route::delete('/categories/{category}', [AdminCategoryController::class, 'destroy']);

        // Services
        Route::get('/services', [AdminServiceController::class, 'index']);
        Route::post('/services', [AdminServiceController::class, 'store']);
        Route::get('/services/{service}', [AdminServiceController::class, 'show'])->withTrashed();
        Route::put('/services/{service}', [AdminServiceController::class, 'update']);
        Route::patch('/services/{service}', [AdminServiceController::class, 'update']);
        Route::patch('/services/{service}/status', [AdminServiceController::class, 'updateStatus']);
        Route::delete('/services/{service}', [AdminServiceController::class, 'destroy']);

        // Dynamic form fields. Reorder is declared before the {field} routes so
        // the literal "reorder" segment is not mistaken for a field ID.
        Route::get('/services/{service}/fields', [AdminServiceFieldController::class, 'index']);
        Route::post('/services/{service}/fields', [AdminServiceFieldController::class, 'store']);
        Route::put('/services/{service}/fields/reorder', [AdminServiceFieldController::class, 'reorder']);
        Route::get('/services/{service}/fields/{field}', [AdminServiceFieldController::class, 'show']);
        Route::put('/services/{service}/fields/{field}', [AdminServiceFieldController::class, 'update']);
        Route::patch('/services/{service}/fields/{field}', [AdminServiceFieldController::class, 'update']);
        Route::delete('/services/{service}/fields/{field}', [AdminServiceFieldController::class, 'destroy']);

        // Service submissions
        Route::get('/service-submissions', [AdminServiceSubmissionController::class, 'index']);
        Route::get('/service-submissions/{submission}', [AdminServiceSubmissionController::class, 'show']);
        Route::get('/service-submissions/{submission}/files/{file}', [ServiceSubmissionFileController::class, 'download'])
            ->name('admin.service-submissions.files.download');

        // User management
        Route::get('/users', [AdminUserController::class, 'index']);
        Route::get('/users/{user}', [AdminUserController::class, 'show']);
        Route::patch('/users/{user}/deactivate', [AdminUserController::class, 'deactivate']);
        Route::patch('/users/{user}/activate', [AdminUserController::class, 'activate']);
        Route::put('/users/{user}/password', [AdminUserController::class, 'resetPassword']);
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy']);
    });
});

require __DIR__.'/tickets.php';
