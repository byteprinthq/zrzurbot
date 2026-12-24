<?php

use Illuminate\Support\Facades\Route;
use ZrzurBot\OwnerController;

// /api/client/servers/{server}/extensions/zrzurbot. The panel checks that the person may see the server, the controller the right.
Route::get('/messages', [OwnerController::class, 'show']);
Route::post('/messages', [OwnerController::class, 'store'])->middleware('throttle:20,1,zrzurbot-owner');
Route::post('/messages/preview', [OwnerController::class, 'preview']);
Route::put('/messages/{rule}', [OwnerController::class, 'update'])->whereNumber('rule');
Route::delete('/messages/{rule}', [OwnerController::class, 'destroy'])->whereNumber('rule');
Route::post('/messages/{rule}/test', [OwnerController::class, 'test'])->whereNumber('rule');
