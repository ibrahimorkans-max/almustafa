<?php

use App\Http\Controllers\Api\V1\AgentPairController;
use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuditController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\DocumentController;
use App\Http\Controllers\Api\V1\FileController;
use App\Http\Controllers\Api\V1\GateBarrierController;
use App\Http\Controllers\Api\V1\InventoryController;
use App\Http\Controllers\Api\V1\LeaveController;
use App\Http\Controllers\Api\V1\LiveWeightController;
use App\Http\Controllers\Api\V1\ProductionController;
use App\Http\Controllers\Api\V1\SessionController;
use App\Http\Controllers\Api\V1\SyncController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Middleware\ApplyDataVisibility;
use App\Http\Middleware\EnforceRemoteWipe;
use App\Http\Middleware\VerifyAgentSignature;
use Illuminate\Support\Facades\Route;

/*
| Versioned JSON API used by the PWA, the Flutter app and the gate agent.
| Authenticated routes need `Authorization: Bearer <access token>` and `X-Device-Id`.
*/

// WhatsApp (Meta) webhook: no sign-in; the verify token (GET) and the app secret's signature (POST) protect it.
Route::middleware('throttle:600,1')->group(function (): void {
    Route::get('webhooks/whatsapp/{scope}', [WhatsAppWebhookController::class, 'verify'])->name('whatsapp.webhook');
    Route::post('webhooks/whatsapp/{scope}', [WhatsAppWebhookController::class, 'receive'])->name('whatsapp.webhook.receive');
});

Route::prefix('v1')->name('api.v1.')->group(function (): void {
    Route::middleware('throttle:api-login')->group(function (): void {
        Route::post('auth/login', [AuthController::class, 'login'])->name('auth.login');
        Route::post('auth/refresh', [AuthController::class, 'refresh'])->name('auth.refresh');
    });
    // A weighbridge PC trades its one-time pairing code for its settings (no sign-in; the code is the proof).
    Route::post('agent/pair', [AgentPairController::class, 'pair'])->middleware('throttle:10,1')->name('agent.pair');

    Route::middleware(['auth:api', VerifyAgentSignature::class, EnforceRemoteWipe::class, ApplyDataVisibility::class, 'throttle:api'])->group(function (): void {
        Route::get('sync/bootstrap', [SyncController::class, 'bootstrap'])->name('sync.bootstrap');
        Route::post('sync/push', [SyncController::class, 'push'])->name('sync.push');
        Route::get('sync/pull', [SyncController::class, 'pull'])->name('sync.pull');
        Route::post('sync/wipe-ack', [SyncController::class, 'wipeAck'])->name('sync.wipe-ack');
        Route::post('files', [FileController::class, 'store'])->name('files.store');
        Route::post('gate/barrier', [GateBarrierController::class, 'decide'])->name('gate.barrier');
        // About one reading a second from each weighbridge PC; its own limit so it never eats the sync budget.
        Route::post('gate/live-weight', [LiveWeightController::class, 'store'])->withoutMiddleware('throttle:api')->middleware('throttle:300,1')->name('gate.live_weight');

        Route::get('attendance/me', [AttendanceController::class, 'me'])->name('attendance.me');
        Route::post('attendance/consent', [AttendanceController::class, 'consent'])->name('attendance.consent');
        Route::post('attendance/device', [AttendanceController::class, 'requestDevice'])->name('attendance.device');

        Route::get('documents/me', [DocumentController::class, 'me'])->name('documents.me');
        Route::get('documents/{document}/pdf', [DocumentController::class, 'pdf'])->whereUuid('document')->name('documents.pdf');
        Route::get('leave/me', [LeaveController::class, 'me'])->name('leave.me');
        Route::post('leave/requests', [LeaveController::class, 'store'])->name('leave.store');
        Route::post('leave/requests/{leaveRequest}/withdraw', [LeaveController::class, 'withdraw'])->whereUuid('leaveRequest')->name('leave.withdraw');

        // Godowns, stock, paddy receiving and stock movements (docs/production-godowns.md).
        Route::get('godowns', [InventoryController::class, 'godowns'])->name('godowns.index');
        Route::post('godowns', [InventoryController::class, 'storeGodown'])->name('godowns.store');
        Route::get('godowns/{godown}/stock', [InventoryController::class, 'godownStock'])->whereUuid('godown')->name('godowns.stock');
        Route::get('inventory/godown-stock', [InventoryController::class, 'stock'])->name('inventory.stock');
        Route::get('inventory/ledger', [InventoryController::class, 'ledger'])->name('inventory.ledger');
        Route::post('paddy-receivings', [InventoryController::class, 'receivePaddy'])->name('paddy.receive');
        Route::get('stock-movements', [InventoryController::class, 'movements'])->name('movements.index');
        Route::post('stock-movements', [InventoryController::class, 'storeMovement'])->name('movements.store');
        Route::get('stock-movements/{movement}', [InventoryController::class, 'showMovement'])->whereUuid('movement')->name('movements.show');
        Route::post('stock-movements/{movement}/{action}', [InventoryController::class, 'movementStep'])->whereUuid('movement')->whereAlpha('action')->name('movements.step');
        Route::post('stock-movement-items/{item}/resolve', [InventoryController::class, 'resolveItem'])->whereUuid('item')->name('movements.resolve');
        // Production batches with approval and posting, and production figures.
        Route::get('production/batches', [ProductionController::class, 'index'])->name('production.index');
        Route::post('production/batches', [ProductionController::class, 'store'])->name('production.store');
        Route::get('production/batches/{batch}', [ProductionController::class, 'show'])->whereUuid('batch')->name('production.show');
        Route::post('production/batches/{batch}/{action}', [ProductionController::class, 'step'])->whereUuid('batch')->where('action', '[a-z-]+')->name('production.step');
        Route::get('production/reports/recovery', [ProductionController::class, 'recovery'])->name('production.recovery');
        Route::get('production/reports/summary', [ProductionController::class, 'summary'])->name('production.summary');

        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/switch', [AuthController::class, 'switchAccount'])->name('auth.switch');

        Route::get('sessions', [SessionController::class, 'index'])->name('sessions.index');
        Route::delete('sessions/{session}', [SessionController::class, 'destroy'])->whereUuid('session')->name('sessions.destroy');

        Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
        Route::get('audit/verify', [AuditController::class, 'verify'])->name('audit.verify');
    });
});
