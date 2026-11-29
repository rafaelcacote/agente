<?php

use App\Http\Controllers\Portal\AuthController;
use App\Http\Controllers\Portal\HomeController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')->prefix('portal')->name('portal.')->group(function () {
    Route::middleware('portal.guest')->group(function () {
        Route::get('login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [AuthController::class, 'login'])->name('login.submit');
    });

    Route::middleware('portal')->group(function () {
        Route::post('logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/', [HomeController::class, 'home'])->name('home');
        Route::put('/', [HomeController::class, 'update'])->name('update');
        Route::post('api-key', [HomeController::class, 'rotateApiKey'])->name('api-key');
        Route::get('conversations', [HomeController::class, 'conversations'])->name('conversations.index');
        Route::get('conversations/{uuid}', [HomeController::class, 'showConversation'])
            ->name('conversations.show')
            ->whereUuid('uuid');
    });
});
