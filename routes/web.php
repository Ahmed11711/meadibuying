<?php

use App\Http\Controllers\AdsController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\InsightsController;
use App\Http\Controllers\SalesController;
use App\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware(['auth', 'auth.session'])->group(function () {
    Route::get('/', [AdsController::class, 'index']);
    Route::get('/videos', [AdsController::class, 'videos']);
    Route::get('/items/{entity}', [AdsController::class, 'show']);
    Route::get('/items/{entity}/preview', [AdsController::class, 'preview'])->middleware('throttle:30,1');
    Route::get('/sales', [SalesController::class, 'index']);
    Route::post('/sales/refresh', [SalesController::class, 'refresh'])->middleware('throttle:10,1');
    Route::post('/sales/link', [SalesController::class, 'link']);
    Route::controller(InsightsController::class)->group(function () {
        Route::get('/alerts', 'alerts');
        Route::get('/reports', 'reports');
        Route::get('/items/{entity}/explain', 'explain');
        Route::get('/compare', 'compare');
        Route::get('/team', 'team');
        Route::post('/team/prices', 'savePrices');
        Route::post('/settings/rules', 'saveRules');
        Route::post('/views', 'saveView');
        Route::delete('/views/{id}', 'deleteView')->whereNumber('id');
        Route::post('/items/{entity}/tags', 'saveTags');
        Route::post('/items/{entity}/notes', 'addNote');
        Route::delete('/notes/{id}', 'deleteNote')->whereNumber('id');
    });
    Route::post('/sync', [AdsController::class, 'sync'])->middleware('throttle:10,1');

    Route::controller(SettingsController::class)->prefix('settings')->group(function () {
        Route::get('/', 'show');
        Route::post('/meta', 'saveMeta');
        Route::post('/meta/test', 'testMeta')->middleware('throttle:10,1');
        Route::delete('/meta', 'deleteMetaToken');
        Route::post('/google', 'saveGoogle');
        Route::post('/google/test', 'testGoogle')->middleware('throttle:10,1');
        Route::delete('/google', 'deleteGoogleKey');
        Route::get('/google/info', 'sheetInfo')->middleware('throttle:60,1');
        Route::post('/mapping', 'saveMapping');
    });
    Route::post('/password', [AuthController::class, 'password']);
    Route::post('/logout', [AuthController::class, 'logout']);
});
