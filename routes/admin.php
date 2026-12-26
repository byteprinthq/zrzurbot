<?php

use Illuminate\Support\Facades\Route;
use ZrzurBot\AccessController;
use ZrzurBot\AdminController;
use ZrzurBot\BotsController;
use ZrzurBot\HomeController;
use ZrzurBot\NoteController;
use ZrzurBot\RuleController;
use ZrzurBot\TextController;
use ZrzurBot\Which;

// /api/admin/extensions/zrzurbot. Administrators only, that is what this area of the panel checks.
Route::get('/bots', [BotsController::class, 'index']);
Route::post('/bots', [BotsController::class, 'store'])->middleware('throttle:10,1,zrzurbot-bots');
Route::put('/bots/{bot}', [BotsController::class, 'update'])->whereNumber('bot');
Route::post('/bots/{bot}/copy', [BotsController::class, 'copy'])->whereNumber('bot');

// The same for all bots, or only for the first.
Route::post('/portal', [AdminController::class, 'portal']);
Route::post('/secret', [AdminController::class, 'secret']);
Route::get('/links', [AdminController::class, 'links']);
Route::delete('/links/{link}', [AdminController::class, 'unlink'])->whereNumber('link');
Route::put('/own', [AdminController::class, 'own']);
Route::put('/owners', [AdminController::class, 'owners']);

// About one bot: the first, or the one named with ?bot=.
Route::middleware(Which::class)->group(function (): void {
    Route::get('/state', [AdminController::class, 'state']);
    Route::get('/home', HomeController::class);
    Route::post('/bot', [AdminController::class, 'bot']);
    Route::post('/server', [AdminController::class, 'server']);
    Route::get('/found', [AdminController::class, 'found']);
    Route::post('/hello', [AdminController::class, 'hello']);
    Route::post('/check', [AdminController::class, 'check']);
    Route::post('/commands', [AdminController::class, 'commands']);
    Route::delete('/bot', [AdminController::class, 'disconnect']);
    Route::put('/limits', [AdminController::class, 'limits']);
    Route::get('/places', [AdminController::class, 'places']);
    Route::get('/servers', [AdminController::class, 'servers']);
    Route::get('/posts', [AdminController::class, 'posts']);
    Route::post('/posts', [AdminController::class, 'addPost']);
    Route::put('/posts/{post}', [AdminController::class, 'changePost'])->whereNumber('post');
    Route::post('/posts/{post}/again', [AdminController::class, 'again'])->whereNumber('post');
    Route::delete('/posts/{post}', [AdminController::class, 'removePost'])->whereNumber('post');
    Route::put('/commandrules', [AccessController::class, 'save']);
    Route::post('/access', [AccessController::class, 'look']);
    Route::put('/look', [AdminController::class, 'look']);
    Route::put('/buyers', [AdminController::class, 'buyers']);
    Route::get('/choices', [RuleController::class, 'choices']);
    Route::get('/rules', [RuleController::class, 'index']);
    Route::post('/rules', [RuleController::class, 'store']);
    Route::put('/rules/{rule}', [RuleController::class, 'update'])->whereNumber('rule');
    Route::delete('/rules/{rule}', [RuleController::class, 'destroy'])->whereNumber('rule');
    Route::post('/rules/{rule}/test', [RuleController::class, 'test'])->whereNumber('rule');
    Route::post('/preview', [RuleController::class, 'preview']);
    Route::get('/log', [RuleController::class, 'log']);
    Route::post('/log/{entry}/again', [RuleController::class, 'again'])->whereNumber('entry');
    Route::delete('/log', [RuleController::class, 'clear']);
    Route::get('/texts', [TextController::class, 'index']);
    Route::put('/texts', [TextController::class, 'save']);
    Route::delete('/texts', [TextController::class, 'clear']);
    Route::post('/texts/test', [TextController::class, 'test']);
    Route::get('/notes', [NoteController::class, 'index']);
    Route::post('/notes', [NoteController::class, 'store']);
    Route::put('/notes/{note}', [NoteController::class, 'update'])->whereNumber('note');
    Route::post('/notes/{note}/again', [NoteController::class, 'again'])->whereNumber('note');
    Route::delete('/notes/{note}', [NoteController::class, 'destroy'])->whereNumber('note');
});
