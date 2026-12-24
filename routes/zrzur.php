<?php

use Illuminate\Support\Facades\Route;
use ZrzurBot\Door;
use ZrzurBot\InteractionController;

// /extensions/zrzurbot/interactions. Zrzur calls this, so there is no session and no sign-in: the signature decides.
Route::post('/interactions', InteractionController::class)->withoutMiddleware('web')->name('interactions');
// /extensions/zrzurbot/link#code=… The way from the chat to the page where accounts are connected.
Route::get('/link', Door::class)->withoutMiddleware('web')->name('link');
