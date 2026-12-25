<?php

use Illuminate\Support\Facades\Route;
use ZrzurBot\OwnController;
use ZrzurBot\OwnerController;

// /api/client/servers/{server}/extensions/zrzurbot. The panel checks that the person may see the server, the controller the right.
Route::get('/here', [OwnerController::class, 'here']);
Route::get('/messages', [OwnerController::class, 'show']);
Route::post('/messages', [OwnerController::class, 'store'])->middleware('throttle:20,1,zrzurbot-owner');
Route::post('/messages/preview', [OwnerController::class, 'preview']);
Route::put('/messages/{rule}', [OwnerController::class, 'update'])->whereNumber('rule');
Route::delete('/messages/{rule}', [OwnerController::class, 'destroy'])->whereNumber('rule');
Route::post('/messages/{rule}/test', [OwnerController::class, 'test'])->whereNumber('rule');

// The server's own bot.
Route::get('/own', [OwnController::class, 'show']);
Route::post('/own/token', [OwnController::class, 'token'])->middleware('throttle:6,1,zrzurbot-token');
Route::get('/own/found', [OwnController::class, 'found'])->middleware('throttle:30,1,zrzurbot-found');
Route::post('/own/chat', [OwnController::class, 'chat'])->middleware('throttle:20,1,zrzurbot-chat');
Route::get('/own/places', [OwnController::class, 'places'])->middleware('throttle:30,1,zrzurbot-places');
Route::put('/own/limits', [OwnController::class, 'limits'])->middleware('throttle:20,1,zrzurbot-limits');
Route::post('/own/check', [OwnController::class, 'check'])->middleware('throttle:10,1,zrzurbot-check');
Route::delete('/own', [OwnController::class, 'destroy']);
Route::get('/own/posts', [OwnController::class, 'posts']);
Route::post('/own/posts', [OwnController::class, 'addPost'])->middleware('throttle:20,1,zrzurbot-cards');
Route::put('/own/posts/{post}', [OwnController::class, 'changePost'])->whereNumber('post')->middleware('throttle:20,1,zrzurbot-cards');
Route::post('/own/posts/{post}/again', [OwnController::class, 'again'])->whereNumber('post')->middleware('throttle:20,1,zrzurbot-cards');
Route::delete('/own/posts/{post}', [OwnController::class, 'removePost'])->whereNumber('post');
