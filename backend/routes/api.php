<?php

use App\Http\Controllers\Agent\HeartbeatController;
use App\Http\Controllers\Agent\JobController;
use App\Http\Controllers\Agent\UpdateController;
use App\Http\Controllers\Logos\WorkerController;
use App\Http\Controllers\Payments\MercadoPagoWebhookController;
use App\Http\Controllers\WhatsApp\WebhookController;
use App\Http\Middleware\AuthenticateLogoWorker;
use App\Http\Middleware\AuthenticatePrinter;
use App\Http\Middleware\VerifyWhatsAppSignature;
use Illuminate\Support\Facades\Route;

// Meta's webhook for every print shop's WhatsApp number (configured once in the platform's Meta app).
Route::prefix('webhook/whatsapp')->name('whatsapp.')->controller(WebhookController::class)->group(function (): void {
    Route::get('/', 'verify')->name('verify');
    Route::post('/', 'receive')->middleware(VerifyWhatsAppSignature::class)->name('receive');
});

// Mercado Pago's payment notices.
Route::post('webhook/mercadopago', MercadoPagoWebhookController::class)->middleware('throttle:120,1')->name('mercadopago.webhook');

Route::prefix('agent')
    ->name('agent.')
    ->middleware(AuthenticatePrinter::class)
    ->group(function (): void {
        Route::get('jobs/next', [JobController::class, 'next'])->name('jobs.next');
        Route::get('jobs/{job}/file', [JobController::class, 'file'])->whereNumber('job')->name('jobs.file');
        Route::post('jobs/{job}/status', [JobController::class, 'updateStatus'])->whereNumber('job')->name('jobs.status');
        Route::post('heartbeat', HeartbeatController::class)->name('heartbeat');
        Route::get('update', [UpdateController::class, 'show'])->name('update');
        Route::get('update/package', [UpdateController::class, 'package'])->name('update.package');
    });

// The worker that animates logos.
Route::prefix('logos')
    ->name('logos.')
    ->middleware(['throttle:120,1,logos', AuthenticateLogoWorker::class])
    ->controller(WorkerController::class)
    ->group(function (): void {
        Route::post('siguiente', 'next')->name('next');
        Route::post('aviso', 'notice')->middleware('throttle:10,60,logos-notice')->name('notice');
        Route::get('{render}/logo', 'logo')->whereNumber('render')->name('logo');
        Route::put('{render}/video/{format?}', 'video')->whereNumber('render')->whereIn('format', ['cuadrado', 'vertical'])->name('video');
        Route::post('{render}/estado', 'status')->whereNumber('render')->name('status');
    });
