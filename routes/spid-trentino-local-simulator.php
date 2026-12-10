<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;
use OfflineAgency\SpidLaravelTrentino\Http\Controllers\LocalAacController;

/*
| Local AAC simulator. Loaded by SpidTrentinoServiceProvider only when
| local_simulator.enabled is true and the environment is allowed (never in
| production).
*/

$path = Config::string('spid-laravel-trentino.local_simulator.path', '/spid/local-aac/authorize');

Route::middleware('web')->group(function () use ($path): void {
    Route::get($path, [LocalAacController::class, 'show'])->name('spid.local-aac.authorize');
    Route::post($path, [LocalAacController::class, 'respond'])->name('spid.local-aac.respond');
});
