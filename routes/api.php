<?php

use App\Http\Controllers\Api\NightwatchAgentAuthController;
use App\Http\Controllers\Api\NightwatchIngestController;
use App\Http\Middleware\AuthenticateNightwatchAgent;
use App\Http\Middleware\AuthenticateNightwatchIngest;
use Illuminate\Support\Facades\Route;

Route::post('/agent-auth', NightwatchAgentAuthController::class)
    ->middleware(['throttle:agent-auth', AuthenticateNightwatchAgent::class])
    ->name('api.nightwatch.agent-auth');

Route::post('/nightwatch-ingest', NightwatchIngestController::class)
    ->middleware([AuthenticateNightwatchIngest::class, 'throttle:ingest'])
    ->name('api.nightwatch.ingest');
