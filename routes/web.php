<?php

use App\Http\Controllers\AdminAccessController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\IncidentController;
use App\Http\Controllers\OverviewController;
use App\Http\Controllers\SecurityController;
use App\Http\Controllers\ServerComponentController;
use App\Http\Controllers\ServerController;
use App\Http\Middleware\RequireAdmin;
use Illuminate\Support\Facades\Route;

Route::get('/login', [AdminAccessController::class, 'login'])->name('login');
Route::post('/login', [AdminAccessController::class, 'password'])->block(15, 15)->name('admin.password');
Route::get('/two-factor', [AdminAccessController::class, 'challenge'])->block(15, 15)->name('admin.challenge');
Route::post('/two-factor', [AdminAccessController::class, 'confirm'])->block(15, 15)->name('admin.confirm');

Route::middleware(RequireAdmin::class)->group(function (): void {
    Route::get('/', OverviewController::class)->name('home');
    Route::get('/security', [SecurityController::class, 'index'])->name('security.index');
    Route::patch('/security/servers/{server}', [SecurityController::class, 'map'])->name('security.map');
    Route::post('/security/findings/{finding}/close', [SecurityController::class, 'close'])->name('security.close');
    Route::get('/servers', [ServerController::class, 'index'])->name('servers.index');
    Route::get('/servers/{server}', [ServerController::class, 'show'])->name('servers.show');
    Route::post('/servers', [ServerController::class, 'store'])->name('servers.store');
    Route::patch('/servers/{server}', [ServerController::class, 'update'])->name('servers.update');
    Route::post('/servers/{server}/archive', [ServerController::class, 'archive'])->name('servers.archive');
    Route::post('/servers/{server}/services', [ServerComponentController::class, 'store'])->name('services.store');
    Route::patch('/servers/{server}/services/{component}', [ServerComponentController::class, 'update'])->name('services.update');
    Route::delete('/servers/{server}/services/{component}', [ServerComponentController::class, 'destroy'])->name('services.destroy');
    Route::get('/applications', [ApplicationController::class, 'index'])->name('applications.index');
    Route::get('/backups', [BackupController::class, 'index'])->name('backups.index');
    Route::get('/backups/{backup}', [BackupController::class, 'show'])->name('backups.show');
    Route::post('/backups', [BackupController::class, 'store'])->name('backups.store');
    Route::patch('/backups/{backup}', [BackupController::class, 'update'])->name('backups.update');
    Route::post('/backups/{backup}/archive', [BackupController::class, 'archive'])->name('backups.archive');
    Route::get('/applications/{application}', [ApplicationController::class, 'show'])->name('applications.show');
    Route::post('/applications', [ApplicationController::class, 'store'])->name('applications.store');
    Route::patch('/applications/{application}', [ApplicationController::class, 'update'])->name('applications.update');
    Route::post('/applications/{application}/archive', [ApplicationController::class, 'archive'])->name('applications.archive');
    Route::get('/incidents', [IncidentController::class, 'index'])->name('incidents.index');
    Route::get('/incidents/{incident}', [IncidentController::class, 'show'])->name('incidents.show');
    Route::post('/incidents/{incident}/acknowledge', [IncidentController::class, 'acknowledge'])->name('incidents.acknowledge');
    Route::get('/recovery-codes', [AdminAccessController::class, 'recoveryCodes'])->block(15, 15)->name('admin.recovery-codes');
    Route::post('/logout', [AdminAccessController::class, 'logout'])->block(15, 15)->name('logout');
});
