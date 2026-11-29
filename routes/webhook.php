<?php

declare(strict_types=1);

use Core45\Apaczka\Http\Controllers\ApaczkaWebhookController;
use Illuminate\Support\Facades\Route;

/*
| Loaded by ApaczkaServiceProvider outside the 'web' group: no session, no CSRF. The path token
| (derived from APACZKA_APP_SECRET) and the push signature protect it (see the controller).
| Under /webhooks, a path the host reserves (no stored redirect shadows it, no 404 log keeps the token).
*/
Route::post('/webhooks/apaczka/{secret}', ApaczkaWebhookController::class)
    ->where('secret', '[a-f0-9]{40}')
    ->middleware('throttle:apaczka-webhook')
    ->name('apaczka.webhook');
