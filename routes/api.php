<?php

use App\Http\Controllers\Api\ConnectedAppController;
use App\Http\Middleware\AuthenticateConnectedApp;
use Illuminate\Support\Facades\Route;

// For connected apps' servers (docs/connected-apps.md). No sessions or cookies.
Route::post('/connect/token', [ConnectedAppController::class, 'token'])->middleware('throttle:20,1')->name('api.connect.token');

Route::middleware(['throttle:120,1', AuthenticateConnectedApp::class])->group(function () {
    Route::post('/events', [ConnectedAppController::class, 'storeEvent'])->name('api.events.store');
    Route::delete('/connection', [ConnectedAppController::class, 'destroy'])->name('api.connection.destroy');
});
