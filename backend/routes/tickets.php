<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Admin\Tickets\DeliveryOptionsController;
use App\Http\Controllers\Api\Tickets\CommunicationController;
use App\Http\Controllers\Api\Tickets\CorrectionController;
use App\Http\Controllers\Api\Tickets\LifecycleController;
use App\Http\Controllers\Api\Tickets\TicketController;
use App\Http\Middleware\TicketAccess;
use App\Http\Middleware\TicketErrorResponse;
use Illuminate\Support\Facades\Route;

Route::middleware([TicketErrorResponse::class, 'auth:sanctum', 'active'])->group(function (): void {
    Route::middleware(['admin', TicketAccess::class.':admin'])->prefix('admin/services/{service}')->group(function (): void {
        Route::get('delivery-options', [DeliveryOptionsController::class, 'show']);
        Route::put('delivery-options', [DeliveryOptionsController::class, 'update']);
    });
    foreach (['me', 'admin'] as $scope) {
        $admin = $scope === 'admin';
        $middleware = $admin ? ['admin', TicketAccess::class.':admin'] : [TicketAccess::class.':owner'];
        Route::prefix($scope.'/tickets')->middleware($middleware)->group(function () use ($admin): void {
            Route::get('/', [TicketController::class, 'index']);
            if ($admin) {
                Route::get('unpaid-customers', [TicketController::class, 'unpaid']);
            }
            Route::prefix('{ticket}')->where(['ticket' => '[0-9]+', 'correction' => '[0-9]+', 'round' => '[0-9]+', 'grant' => '[0-9]+', 'value' => '[0-9]+'])->group(function () use ($admin): void {
                Route::get('/', [TicketController::class, 'show']);
                Route::get('history', [TicketController::class, 'history']);
                Route::get('messages', [CommunicationController::class, 'messages']);
                Route::post('messages', [CommunicationController::class, 'send']);
                Route::patch('messages/read', [CommunicationController::class, 'read']);
                Route::get('results', [CommunicationController::class, 'results']);
                Route::get('files/{file}', [CommunicationController::class, 'download'])->whereNumber('file');
                Route::get('corrections/{correction}/rounds', [CorrectionController::class, 'rounds']);
                Route::get('corrections', [CorrectionController::class, 'index']);
                if ($admin) {
                    Route::post('results', [CommunicationController::class, 'publish']);
                    Route::post('transitions', [LifecycleController::class, 'transition']);
                    Route::post('close-manually', [LifecycleController::class, 'transition'])->defaults('command', 'close_manually');
                    Route::patch('payment', [LifecycleController::class, 'payment']);
                    Route::post('events', [LifecycleController::class, 'log']);
                    Route::post('corrections', [CorrectionController::class, 'open']);
                    Route::patch('corrections/{correction}/deadline', [CorrectionController::class, 'deadline']);
                    Route::post('corrections/{correction}/grants', [CorrectionController::class, 'grant']);
                    Route::delete('corrections/{correction}/grants/{grant}', [CorrectionController::class, 'revoke']);
                    Route::patch('corrections/{correction}/rounds/{round}/values/{value}', [CorrectionController::class, 'review']);
                } else {
                    Route::post('cancel', [LifecycleController::class, 'transition'])->defaults('command', 'cancel');
                    Route::post('confirm-delivery', [LifecycleController::class, 'transition'])->defaults('command', 'confirm_online');
                    Route::post('corrections/{correction}/rounds', [CorrectionController::class, 'submit']);
                }
            });
        });
    }
});
