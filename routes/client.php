<?php

use Illuminate\Support\Facades\Route;
use ZrzurBot\LinkController;
use ZrzurBot\NotifyController;

// /api/client/extensions/zrzurbot. Everybody for the own account only.
Route::get('/', [LinkController::class, 'show']);
Route::post('/look', [LinkController::class, 'look'])->middleware('throttle:20,1,zrzurbot-look');
Route::post('/link', [LinkController::class, 'link'])->middleware('throttle:10,1,zrzurbot-link');
Route::delete('/link', [LinkController::class, 'unlink']);
Route::put('/link', [LinkController::class, 'back']);
Route::post('/start', [NotifyController::class, 'connect'])->middleware('throttle:10,1,zrzurbot-start');
Route::post('/start/yes', [NotifyController::class, 'yes'])->middleware('throttle:10,1,zrzurbot-start-yes');
Route::post('/start/no', [NotifyController::class, 'no']);
Route::post('/test', [NotifyController::class, 'test'])->middleware('throttle:5,1,zrzurbot-test');
Route::get('/notify', [NotifyController::class, 'show']);
Route::put('/notify', [NotifyController::class, 'save'])->middleware('throttle:30,1,zrzurbot-notify');
