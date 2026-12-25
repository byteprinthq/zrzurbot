<?php

use Illuminate\Support\Facades\Route;
use ZrzurBot\AdminController;
use ZrzurBot\RuleController;

// /api/admin/extensions/zrzurbot. Administrators only, that is what this area of the panel checks.
Route::get('/state', [AdminController::class, 'state']);
Route::post('/portal', [AdminController::class, 'portal']);
Route::post('/bot', [AdminController::class, 'bot']);
Route::post('/server', [AdminController::class, 'server']);
Route::get('/found', [AdminController::class, 'found']);
Route::post('/hello', [AdminController::class, 'hello']);
Route::post('/secret', [AdminController::class, 'secret']);
Route::post('/check', [AdminController::class, 'check']);
Route::post('/commands', [AdminController::class, 'commands']);
Route::delete('/bot', [AdminController::class, 'disconnect']);
Route::put('/limits', [AdminController::class, 'limits']);
Route::get('/places', [AdminController::class, 'places']);
Route::get('/servers', [AdminController::class, 'servers']);
Route::get('/links', [AdminController::class, 'links']);
Route::delete('/links/{link}', [AdminController::class, 'unlink'])->whereNumber('link');
Route::get('/posts', [AdminController::class, 'posts']);
Route::post('/posts', [AdminController::class, 'addPost']);
Route::put('/posts/{post}', [AdminController::class, 'changePost'])->whereNumber('post');
Route::post('/posts/{post}/again', [AdminController::class, 'again'])->whereNumber('post');
Route::delete('/posts/{post}', [AdminController::class, 'removePost'])->whereNumber('post');
Route::put('/commandrules', [AdminController::class, 'commandRules']);
Route::put('/own', [AdminController::class, 'own']);
Route::put('/owners', [AdminController::class, 'owners']);
Route::put('/look', [AdminController::class, 'look']);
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
