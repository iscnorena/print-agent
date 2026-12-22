<?php

use App\Http\Controllers\Admin\BankController;
use App\Http\Controllers\Admin\BankImageController;
use App\Http\Controllers\Admin\BankSearchController;
use App\Http\Controllers\Admin\BankTopicController;
use App\Http\Controllers\Admin\BetaTesterController;
use App\Http\Controllers\Admin\BusinessController;
use App\Http\Controllers\Admin\BusinessUserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\BotPageController;
use App\Http\Controllers\Customer\UploadController;
use App\Http\Controllers\Operator\CashController;
use App\Http\Controllers\Operator\CashierScreenController;
use App\Http\Controllers\Operator\GuestController;
use App\Http\Controllers\Operator\ImageSearchController;
use App\Http\Controllers\Operator\LogoController;
use App\Http\Controllers\Operator\OrderController;
use App\Http\Controllers\Operator\PdfToolController;
use App\Http\Controllers\Operator\PinController;
use App\Http\Controllers\Operator\PrintJobController;
use App\Http\Controllers\Operator\ReportController;
use App\Http\Controllers\Operator\TranslationController;
use App\Http\Controllers\Operator\WasteController;
use App\Http\Controllers\PickupLinkController;
use App\Http\Controllers\QrController;
use App\Models\Business;
use Illuminate\Support\Facades\Route;

// A business's host opens its customer page; the bare domain opens the platform admin.
Route::get('/', fn () => redirect(app()->bound(Business::class) ? '/subir' : '/admin'));

// Public legal pages on every host (Meta links to them from the WhatsApp app).
Route::view('privacidad', 'legal.privacy')->name('legal.privacy');
Route::view('eliminar-datos', 'legal.data-deletion')->name('legal.data-deletion');

Route::middleware('guest')->group(function (): void {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->middleware('throttle:5,1');
});

Route::post('logout', [LoginController::class, 'destroy'])->middleware('auth')->name('logout');

/*
| Pages on a business's own host: <subdomain>.<base domain> or its custom domain.
*/
Route::middleware('business')->group(function (): void {
    // Printed QR codes: short, because it goes inside the code. Never change it, it is on paper.
    Route::get('q/{code}', QrController::class)->where('code', '[a-z]')->middleware('throttle:120,1')->name('qr');
    // A shop's own QR when another shop's bot serves it. Also on paper: never change it.
    Route::get('s/{shop}', PickupLinkController::class)->where('shop', '[a-z0-9-]+')->middleware('throttle:120,1')->name('pickup');

    // The bot's own page, linked from the shop's site.
    Route::get('bot', BotPageController::class)->name('bot');

    Route::get('subir', [UploadController::class, 'create'])->name('customer.uploads.create');
    Route::post('subir', [UploadController::class, 'store'])->middleware('throttle:10,1')->name('customer.uploads.store');

    Route::middleware(['auth', 'operates'])->prefix('print')->name('operator.print-jobs.')->group(function (): void {
        Route::get('/', [PrintJobController::class, 'index'])->name('index');
        Route::get('jobs', [PrintJobController::class, 'list'])->name('list');
        Route::post('jobs', [PrintJobController::class, 'store'])->name('store');
        Route::post('jobs/{printJob}/queue', [PrintJobController::class, 'queue'])->whereNumber('printJob')->name('queue');
        Route::post('jobs/{printJob}/reprint', [PrintJobController::class, 'reprint'])->whereNumber('printJob')->name('reprint');
        Route::get('jobs/{printJob}/download', [PrintJobController::class, 'download'])->whereNumber('printJob')->name('download');
        Route::post('poster', [PrintJobController::class, 'poster'])->middleware('throttle:20,1')->name('poster');
        Route::get('qr.svg', [PrintJobController::class, 'qr'])->name('qr');
        Route::post('telegram/off', [PrintJobController::class, 'telegramOff'])->name('telegram-off');
        Route::post('close-today', [PrintJobController::class, 'closeToday'])->name('close-today');
        Route::post('reopen', [PrintJobController::class, 'reopen'])->name('reopen');
        Route::get('agente', [PrintJobController::class, 'agent'])->name('agent');
        Route::get('waste', [WasteController::class, 'index'])->name('waste');
        Route::get('cash', [CashController::class, 'index'])->name('cash');
        Route::post('cash/cashiers', [CashController::class, 'store'])->name('cash.cashiers.store');
        Route::put('cash/cashiers/{cashier}', [CashController::class, 'update'])->whereNumber('cashier')->name('cash.cashiers.update');
        Route::delete('cash/cashiers/{cashier}', [CashController::class, 'destroy'])->whereNumber('cashier')->name('cash.cashiers.destroy');
        Route::get('pin', [PinController::class, 'edit'])->name('pin');
        Route::put('pin', [PinController::class, 'update'])->middleware('throttle:20,1')->name('pin.update');
        Route::prefix('cashier-screen')->name('cashier-screen.')->controller(CashierScreenController::class)->group(function (): void {
            Route::put('menus', 'menus')->name('menus');
            Route::post('accounts', 'store')->middleware('throttle:20,1')->name('store');
            Route::post('accounts/{user}/pin', 'resetPin')->whereNumber('user')->name('reset-pin');
            Route::delete('accounts/{user}', 'destroy')->whereNumber('user')->name('destroy');
        });
        Route::get('guests', [GuestController::class, 'index'])->name('guests');
        Route::post('guests', [GuestController::class, 'store'])->middleware('throttle:60,1')->name('guests.store');
        Route::post('guests/{guest}/code', [GuestController::class, 'renew'])->whereNumber('guest')->name('guests.renew');
        Route::get('guests/{guest}/card', [GuestController::class, 'card'])->whereNumber('guest')->name('guests.card');
        Route::delete('guests/{guest}', [GuestController::class, 'destroy'])->whereNumber('guest')->name('guests.destroy');
        Route::get('translations', [TranslationController::class, 'index'])->name('translations');
        Route::post('translations', [TranslationController::class, 'store'])->middleware('throttle:20,1')->name('translations.store');
        Route::prefix('translations/{translation}')->whereNumber(['translation', 'file'])->name('translations.')->controller(TranslationController::class)->group(function (): void {
            Route::post('paid', 'paid')->name('paid');
            Route::post('finish', 'finish')->middleware('throttle:20,1')->name('finish');
            Route::post('delivered', 'delivered')->name('delivered');
            Route::post('cancel', 'cancel')->name('cancel');
            Route::get('receipt', 'receipt')->name('receipt');
            Route::get('files/{file}/original', 'original')->name('original');
            Route::get('files/{file}/result', 'result')->name('result');
        });
        Route::get('logos', [LogoController::class, 'index'])->name('logos');
        Route::prefix('logos/{logoOrder}')->whereNumber(['logoOrder', 'render'])->name('logos.')->controller(LogoController::class)->group(function (): void {
            Route::post('approve', 'approve')->name('approve');
            Route::post('reject', 'reject')->name('reject');
            Route::post('remake', 'remake')->name('remake');
            Route::post('paid', 'paid')->name('paid');
            Route::post('delivered', 'delivered')->name('delivered');
            Route::post('cancel', 'cancel')->name('cancel');
            Route::get('receipt', 'receipt')->name('receipt');
            Route::get('original', 'original')->name('original');
            Route::get('videos/{render}/{format}', 'video')->whereIn('format', ['cuadrado', 'vertical'])->name('video');
        });
        Route::get('reports', [ReportController::class, 'index'])->name('reports');
        Route::get('images', [ImageSearchController::class, 'index'])->middleware('throttle:30,1')->name('images');
        Route::get('images/{bankImage}/thumb', [ImageSearchController::class, 'thumb'])->whereNumber('bankImage')->name('images.thumb');
    });

    // PDF tools at the counter: join, split, rotate and number.
    Route::middleware(['auth', 'operates'])->prefix('print/pdf')->name('operator.pdf-tools.')->group(function (): void {
        Route::get('/', [PdfToolController::class, 'index'])->name('index');
        Route::post('merge', [PdfToolController::class, 'merge'])->middleware('throttle:20,1')->name('merge');
        Route::post('split', [PdfToolController::class, 'split'])->middleware('throttle:20,1')->name('split');
        Route::post('rotate', [PdfToolController::class, 'rotateUpload'])->middleware('throttle:20,1')->name('rotate.upload');
        Route::post('number', [PdfToolController::class, 'number'])->middleware('throttle:20,1')->name('number');
        Route::whereUuid('token')->group(function (): void {
            Route::get('rotate/{token}', [PdfToolController::class, 'rotateEdit'])->name('rotate.edit');
            Route::post('rotate/{token}', [PdfToolController::class, 'rotate'])->name('rotate');
            Route::get('{token}/pages/{page}', [PdfToolController::class, 'page'])->whereNumber('page')->name('page');
            Route::get('{token}', [PdfToolController::class, 'show'])->name('show');
            Route::get('{token}/download', [PdfToolController::class, 'download'])->name('download');
        });
    });

    // WhatsApp orders at the counter.
    Route::middleware(['auth', 'operates'])->prefix('print/orders/{order}')->where(['order' => '[0-9]+'])->name('operator.orders.')->group(function (): void {
        Route::post('charge', [OrderController::class, 'charge'])->name('charge');
        Route::post('reprint', [OrderController::class, 'reprint'])->name('reprint');
        Route::get('download', [OrderController::class, 'download'])->name('download');
        Route::get('open', [OrderController::class, 'open'])->name('open');
    });
});

/*
| Platform pages on the bare base domain, superadmin only.
*/
Route::middleware(['central', 'auth', 'superadmin'])->prefix('admin')->name('admin.')->group(function (): void {
    Route::get('/', fn () => redirect()->route('admin.businesses.index'));
    Route::resource('businesses', BusinessController::class)->except(['show', 'destroy']);
    Route::get('businesses/{business}/qr.svg', [BusinessController::class, 'qr'])->name('businesses.qr');
    Route::post('businesses/{business}/users', [BusinessUserController::class, 'store'])->name('businesses.users.store');
    Route::post('businesses/{business}/testers', [BetaTesterController::class, 'store'])->name('businesses.testers.store');
    Route::delete('businesses/{business}/testers/{tester}', [BetaTesterController::class, 'destroy'])->name('businesses.testers.destroy');

    Route::prefix('bank')->name('bank.')->group(function (): void {
        Route::get('/', [BankController::class, 'index'])->name('index');
        Route::post('images', [BankImageController::class, 'store'])->name('images.store');
        Route::patch('images', [BankController::class, 'reviewImages'])->name('images.review');
        Route::get('images/{bankImage}', [BankImageController::class, 'edit'])->name('images.edit');
        Route::put('images/{bankImage}', [BankImageController::class, 'update'])->name('images.update');
        Route::patch('images/{bankImage}', [BankController::class, 'image'])->name('images.mark');
        Route::get('images/{bankImage}/{size}', [BankImageController::class, 'file'])->whereIn('size', ['thumb', 'full'])->name('images.file');
        Route::post('topics', [BankTopicController::class, 'store'])->name('topics.store');
        Route::get('topics/{savedTopic}', [BankTopicController::class, 'edit'])->name('topics.edit');
        Route::put('topics/{savedTopic}', [BankTopicController::class, 'update'])->name('topics.update');
        Route::patch('topics/{savedTopic}', [BankController::class, 'topic'])->name('topics.mark');
        Route::post('topics/{savedTopic}/preview', [BankTopicController::class, 'preview'])->name('topics.preview');
        Route::post('topics/{savedTopic}/refetch', [BankTopicController::class, 'refetch'])->name('topics.refetch');
        Route::get('topics/{savedTopic}/{size}', [BankTopicController::class, 'picture'])->whereIn('size', ['thumb', 'full'])->name('topics.picture');
        Route::post('searches', [BankSearchController::class, 'store'])->name('searches.store');
        Route::get('searches/{imageSearch}', [BankSearchController::class, 'edit'])->name('searches.edit');
        Route::put('searches/{imageSearch}', [BankSearchController::class, 'update'])->name('searches.update');
        Route::delete('searches/{imageSearch}', [BankSearchController::class, 'destroy'])->name('searches.destroy');
    });
});
