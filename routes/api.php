<?php

use App\Http\Controllers\ApplicationReportController;
use App\Http\Controllers\BackupEventController;
use App\Http\Controllers\ServerReportController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/server-reports', ServerReportController::class)->middleware('throttle:server-reports');
Route::post('/v1/application-reports', ApplicationReportController::class)->middleware('throttle:application-reports');
Route::post('/v1/backup-events', BackupEventController::class)->middleware('throttle:backup-events');
